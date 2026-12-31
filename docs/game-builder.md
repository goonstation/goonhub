# Game builds

Game builds run on a separate goonstation-builder service, not on the goonhub host. goonhub still orchestrates every build through the Horizon `GameBuild` job: it creates the build record, gathers settings, test merges and secrets, shows the live log, handles cancellation, deploys CDN assets, uploads to Overseer, and sends notifications. The builder does the git work, test merges, DreamMaker compile, tgui/browserassets build and packaging.

The builder's README documents its API, security model and deployment.

## Configuration

| Variable | Purpose |
| --- | --- |
| `GAME_BUILDER_URL` | Builder base URL, e.g. `http://10.0.0.2:8080`. Reach it over a private network; the API has no TLS. |
| `GAME_BUILDER_TOKEN` | The builder's `BUILDER_API_TOKEN`. |
| `GAME_CDN_DRIVER` | `local` (default): goonhub downloads the CDN assets and `rsc.zip` and serves them from `/cdn` as `cdn-<server>.goonhub.com`. `r2`: the builder uploads them to R2 itself. |
| `GAME_CDN_URL` | With `r2`: the CDN base URL (`https://cdn.goonhub.com`). Assets are under `/<server>/` and the rsc preload at `/rsc/<server>/<buildId>.zip`. |

Timeouts and reconnect attempts are under `services.game_builder` in `config/services.php`. After changing them, restart the workers so they load the new configuration:

```sh
php artisan optimize:clear
php artisan horizon:terminate
```

## Warming the builder

A server's first build on a new builder clones the repo and installs node packages, which takes several minutes. After deploying a fresh builder (or adding a server), warm it before a map switch depends on it:

```sh
php artisan gh:warm-game-builder          # every active server with build settings
php artisan gh:warm-game-builder main1 -v # chosen servers, with full build output
```

For each server it runs a full build of the server's current settings on the builder: the mirrors and the server's checkout, `node_modules`, the Python bootstrap venv, BYOND and rust-g all get cached, and the compile and CDN build double as a smoke test. Test merges and secrets are left out, and the artifacts are never used. The builder runs them as its concurrency limit allows; the command waits for all of them and fails if any server wasn't warmed.

Each warm-up reuses one of the server's past `GameBuild` ids (the builder uses goonhub's build ids as its own). goonhub never hands an old id out again, so it can't collide with a real build, and because it's lower than future ids the builder prunes it before real builds. Running it again is safe: it picks a past id the builder hasn't seen.

## How a build runs

1. `Build::start()` creates the `GameBuild` record, then `buildRemote()` checks that the builder speaks API v1 and sends it a build spec (`remoteSpec()`): server, branch, BYOND and rust-g versions, map, RP mode, CDN URLs, timezone, test merges with their pinned commits, the `config.txt` secrets and `.env.build` extras.
2. `RemoteBuild` follows the builder's event stream and relays it to `Build`:
   - log lines go through `Build::log()`, so `GameBuildLog`, Reverb and the build UI work unchanged
   - the built commit is saved on the `GameBuild`
   - test merges are pinned to the commit the builder used (only when not already pinned), and merge conflicts feed the Discord notification
3. If the connection drops, it reconnects and resumes after the last event it received (`services.game_builder.reconnect_attempts` times).
4. When the build succeeds, goonhub downloads and checksums the artifacts:
   - `game.tar.gz` → `storage/app/game-builder/servers/<server>/artifacts/game-<buildId>.tar.gz`
   - with `GAME_CDN_DRIVER=local` only: `rsc.zip` → the build directory and `cdn.tar.gz` (full builds) → extracted to `buildcdn/browserassets/build`, for `deployCdn()`. With `r2` the builder has already uploaded both (log group `CDN Upload`), and goonhub first checks that the builder reports `cdnUpload` in its health.
5. It keeps local copies of the BYOND and rust-g archives (downloaded from the builder only when missing) and refreshes byond-tracy-writer, because `uploadArtifacts()` and `GameBuildArtifactsController` serve them from disk.
6. Deployment (`deployCdn()` with the `local` CDN driver, `uploadArtifacts()`), the map switch notification and the Discord notification run on goonhub. The Discord payload's branch commit, author and message come from the builder's result.

## Cancellation

`Build::cancel()` sets the cancel cache key. The job notices it within about two seconds (the builder sends heartbeats while idle), tells the builder to cancel, and records the build as cancelled. The builder kills the whole process tree.

## Differences from the old local builds

Builds used to run on the goonhub host; the builder changed a few things:

- Map switch builds include the `cdn-manifest.json` from the server's last full build.
- Builds run with the builder's security model: build commands can't read the GitHub token or secrets.

The builder's README lists the remaining behaviour changes.

## Local development

The `builder` compose service is optional (profile `builder`). Build the image from a goonstation-builder checkout, then start it:

```sh
docker build -t goonstation-builder:local ../goonstation-builder
docker compose --profile builder up -d builder
```

Set `GAME_BUILDER_URL=http://builder:8080`, `GAME_BUILDER_TOKEN` (at least 32 characters; the compose service uses it as the builder's API token), and `GAME_BUILDER_GITHUB_TOKEN` (read access to the game repo and `+secret`).

The profile also starts a local CDN in place of R2:
- `cdn`: [RustFS](https://github.com/rustfs/rustfs), an S3-compatible server, with its data in the `goonstation-cdn` volume. The builder uploads to it with fixed dev credentials.
- `cdn-init`: creates the `goonstation-cdn` bucket on every start, readable without credentials and with `Access-Control-Allow-Origin: *`, then exits. Listing and writing still need the credentials.

Files are served at `http://localhost:9000/goonstation-cdn/<key>`. Use `GAME_CDN_DRIVER=r2` and `GAME_CDN_URL=http://localhost:9000/goonstation-cdn`, as in `.env.example`. If port 9000 is taken, set `FORWARD_CDN_PORT` and change the port in `GAME_CDN_URL` to match. The game ignores the CDN when its `env` is `dev`, so this mainly lets builds run the same upload path as production.
