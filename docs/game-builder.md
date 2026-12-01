# Remote game builds

Game builds can run on a separate goonstation-builder service instead of on the goonhub host. goonhub still orchestrates every build through the Horizon `GameBuild` job: it creates the build record, gathers settings, test merges and secrets, shows the live log, handles cancellation, deploys CDN assets, uploads to Overseer, and sends notifications. The builder does the git work, test merges, DreamMaker compile, tgui/browserassets build and packaging.

The builder's README documents its API, security model and deployment.

## Configuration

| Variable | Purpose |
| --- | --- |
| `GAME_BUILDER_DRIVER` | `local` (default) builds on this host; `remote` uses the builder. |
| `GAME_BUILDER_URL` | Builder base URL, e.g. `http://10.0.0.2:8080`. Reach it over a private network; the API has no TLS. |
| `GAME_BUILDER_TOKEN` | The builder's `BUILDER_API_TOKEN`. |

Timeouts and reconnect attempts are under `services.game_builder` in `config/services.php`. After changing the driver, restart the workers so they load the new configuration:

```sh
php artisan optimize:clear
php artisan horizon:terminate
```

Switching back to `local` is the rollback: the local builder is unchanged.

## How a remote build runs

1. `Build::start()` creates the `GameBuild` record as before, then `buildRemote()` checks that the builder speaks API v1 and sends it a build spec (`remoteSpec()`): server, branch, BYOND and rust-g versions, map, RP mode, CDN URLs, timezone, test merges with their pinned commits, the `config.txt` secrets and `.env.build` extras.
2. `RemoteBuild` follows the builder's event stream and relays it to `Build`:
   - log lines go through `Build::log()`, so `GameBuildLog`, Reverb and the build UI work unchanged
   - the built commit is saved on the `GameBuild`
   - test merges are pinned to the commit the builder used (only when not already pinned), and merge conflicts feed the Discord notification
3. If the connection drops, it reconnects and resumes after the last event it received (`services.game_builder.reconnect_attempts` times).
4. When the build succeeds, goonhub downloads and checksums the artifacts into the same places a local build leaves them:
   - `game.tar.gz` → `storage/app/game-builder/servers/<server>/artifacts/game-<buildId>.tar.gz`
   - `rsc.zip` → the build directory, for `deployCdn()`
   - `cdn.tar.gz` (full builds) → extracted to `buildcdn/browserassets/build`, for `deployCdn()`
5. It keeps local copies of the BYOND and rust-g archives (downloaded from the builder only when missing) and refreshes byond-tracy-writer, because `uploadArtifacts()` and `GameBuildArtifactsController` serve them from disk.
6. Deployment (`deployCdn()`, `uploadArtifacts()`), the map switch notification and the Discord notification run as for a local build. The Discord payload's branch commit, author and message come from the builder's result.

## Cancellation

Cancelling works as before: `Build::cancel()` sets the cancel cache key. The job notices it within about two seconds (the builder sends heartbeats while idle), tells the builder to cancel, and records the build as cancelled. The builder kills the whole process tree.

## Differences from local builds

- Map switch builds include the `cdn-manifest.json` from the server's last full build.
- Builds run with the builder's security model: build commands can't read the GitHub token or secrets.

The builder's README lists the remaining behaviour changes.

## Local development

The `builder` compose service is optional (profile `builder`). Build the image from a goonstation-builder checkout, then start it:

```sh
docker build -t goonstation-builder:local ../goonstation-builder
docker compose --profile builder up -d builder
```

Set `GAME_BUILDER_DRIVER=remote`, `GAME_BUILDER_URL=http://builder:8080`, `GAME_BUILDER_TOKEN` (at least 32 characters; the compose service uses it as the builder's API token), and `GAME_BUILDER_GITHUB_TOKEN` (read access to the game repo and `+secret`).
