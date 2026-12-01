# SQLite fallback snapshots

Generate a complete snapshot for one textual `game_servers.server_id`:

```sh
php artisan gh:export-fallback main1 /srv/fallback/main1.sqlite
```

Both arguments are required. Relative output paths resolve from the current working directory. The parent directory must exist and be writable. Existing regular files are replaced; directory and symlink destinations are rejected. PHP needs `pdo_pgsql` and `pdo_sqlite` (included in the development and deployment images and CI).

The exporter uses the configured `pgsql` connection without changing Laravel's default connection or applying application migrations to SQLite. The source is a single PostgreSQL repeatable-read, read-only transaction, including server group membership. Queries read ascending IDs in batches of 1,000. Snapshot time is captured once from PostgreSQL in UTC, truncated to seconds; timestamp columns without a timezone are treated as UTC, matching the application.

The destination is published only after generation, commit, row-count validation, `integrity_check`, and `foreign_key_check`. It is an owner-only (`0600`) file, using DELETE journaling with no WAL dependency. Publication uses an atomic rename within the destination directory, preserving the previous snapshot on failure. Concurrent exports to the same canonical directory and filename fail immediately. A persistent `<output>.lock` file coordinates writers; do not delete it while exports may be running. Failed runs remove temporary snapshots and journals. After a worker is forcibly terminated, the next export for that destination reclaims its abandoned temporary artifacts under the destination lock, leaving other destinations untouched. Success prints the destination, snapshot UTC time, and counts for the four exported data tables. Failure returns a nonzero exit status without printing or logging player identifiers.

## Version 1 schema

IDs are SQLite integers, booleans are integer `0`/`1`, identifiers and IP addresses are text, and timestamps are nullable UTC text formatted `YYYY-MM-DD HH:MM:SS`. IPv4 and IPv6 addresses are canonical PostgreSQL inet text, omitting host-only `/32` or `/128` suffixes and preserving other prefixes. Computer IDs retain leading zeros.

| Table | Columns |
| --- | --- |
| `bans` | `id`, `round_id`, `game_admin_id`, `server_id`, `server_group`, `reason`, `requires_appeal`, `expires_at`, `created_at`, `updated_at`, `admin_ckey`, `admin_alias` |
| `ban_details` | `id`, `ban_id`, `ckey`, `comp_id`, `ip`, `player_id`, `created_at`, `updated_at`, `player_ckey` |
| `player_mentors` | `id`, `player_id`, `created_at`, `updated_at`, `player_ckey` |
| `player_hos` | `id`, `player_id`, `created_at`, `updated_at`, `player_ckey` |
| `export_metadata` | `schema_version` (1), `server_id`, nullable `server_group_id`, `snapshot_at` |

Each data table preserves its source primary key. Only `ban_details.ban_id → bans.id` is a foreign key; other IDs are reference values. Details have individual indexes on `ban_id`, `ckey`, `comp_id`, `player_id`, and `ip`. Membership lists have unique `player_id` constraints and indexes on their required `player_ckey`. Optional resolved player/admin values are nullable. `reason`, `requires_appeal`, detail `ban_id`, membership `player_id`/`player_ckey`, and metadata fields other than `server_group_id` are required. There is exactly one metadata row. Removal columns and computed active/duration values are omitted.

Selection includes non-deleted bans whose expiry is null or strictly later than snapshot time, and whose scope is global (both scope fields null), matches the requested server, or matches that server's non-null group. Only non-deleted details of those bans are included. Bans without remaining details survive. Admin identities resolve through `player_admins → players`; detail player identities resolve exclusively through `player_id`, independently of the stored `ckey`. Both membership lists are global and complete, including when empty; an unresolved required player makes the export fail.

For direct game-server lookups using DM and SQL, see [DreamMaker fallback guide](sqlite-fallback-api.md).

## Distribution and consumers

In production, the scheduler dispatches `GenerateFallbackExports` every five minutes. The queued job queries `game_servers.active = true` each run and exports those servers sequentially to `storage/app/fallback-exports/<server_id>.sqlite`, creating the directory with owner-only permissions if missing. Unusual characters in server identifiers are URL-encoded in filenames. Existing files for servers later marked inactive are retained but no longer refreshed.

The application scheduler and queue worker must be running. Restart long-running queue workers after code or database configuration changes so they use the current source connection. Duplicate queued jobs and concurrent execution are suppressed using cache locks; use a shared cache when running multiple application nodes. Each job has a five-minute timeout, one attempt, and a six-minute execution lock expiry; dispatch uniqueness lasts ten minutes. A failed server export preserves its previous file and does not prevent the remaining active servers from exporting. The job then fails with a summary; logs identify failed servers without player data, and the next scheduled run tries again. Each server export captures its own source snapshot.

After every active-server export succeeds, the job streams each generated SQLite file separately to that server's configured `game_servers.overseer` URL: `POST <overseer>/fallback/upload?server=<server_id>`. The server ID is URL-encoded as a query parameter named `server`, using the shared `App\Services\Overseer` client. The SQLite file is streamed as the raw request body with `Content-Type: application/octet-stream` and `Authorization: Bearer <OVERSEER_API_TOKEN>`. No archive is created. Servers sharing an overseer still receive separate uploads. Only active servers from the current run are uploaded; stale files and lock files are excluded.

Each upload has a 10-second connection timeout and 30-second overall timeout. HTTP 200 confirms publication. Upload failures do not stop attempts for the remaining servers, but fail the job afterward; the next scheduled run regenerates and retries. Local SQLite files are retained. No upload occurs after a generation failure, with no active servers, or for a server with an empty overseer URL. Set `OVERSEER_API_TOKEN` to the token configured in Overseer. Explicitly rejected HTTP 503 requests are retried up to twice, honoring `Retry-After` delays of at most ten seconds; longer delays and ambiguous connection failures are left to the next scheduled run.

Overseer handles atomic deployment on the receiving machine. File ownership changes and game-server integration remain external responsibilities. The single-server command remains available for manual exports; it does not upload the file.

Consumers must:

1. Open SQLite read-only (for example URI `file:/srv/fallback/main1.sqlite?mode=ro`) and verify the single metadata row has the supported schema version and expected server/group. Apply an appropriate snapshot-age policy using `snapshot_at`.
2. Check `expires_at` against **current UTC time** on each lookup. A ban is eligible only when expiry is null or strictly greater than now.
3. Match supplied ban-detail identifiers using OR, skipping absent identifiers: stored `ckey`, `comp_id`, `ip`, or `player_id`. Preserve identifier types and use appropriate address/prefix matching for IP values. `player_ckey` is separate resolved reference data; it is not automatically another ban-match condition.
4. Choose the highest matching ban ID if multiple eligible bans match. Do not infer an active ban solely from membership or resolved identity fields.
5. Reopen after replacement when ready to adopt a newer snapshot; an already-open SQLite handle can continue reading the old file.

Snapshots cannot learn about newly issued bans, removed bans, edited details, or membership changes until refreshed. Expired bans can be filtered locally, but removals cannot. A detail-less ban is retained for completeness and supplies no matching identifiers on its own.

## Verification

Use a dedicated PostgreSQL database named `testing`; the export tests create and remove an isolated schema in it and write real temporary SQLite files. They do not run application migrations. Ensure no cached application configuration redirects tests to another database:

```sh
APP_CONFIG_CACHE=/tmp/fallback-no-config-cache DB_CONNECTION=pgsql DB_DATABASE=testing php vendor/bin/phpunit tests/Feature/FallbackExportTest.php
```

The suite also exercises concurrent updates using a separate PHP process and a real PostgreSQL table lock. It checks batch boundaries, replacement, validation failures, missing drivers, destination permissions, lock contention, and generation/publication failure cleanup.
