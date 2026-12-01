# Overseer integration

`App\Services\Overseer` is the shared HTTP client for status, restart operations, build checks/uploads, fallback SQLite uploads, and maintenance state. All calls use Bearer authentication, bounded timeouts, and fixed endpoint/status contracts from the Overseer API.

## Configuration and upgrade

Set `OVERSEER_API_TOKEN` in the app environment to Overseer's `API_TOKEN`. The configured token is shared across the Overseer instances referenced by server rows; it is never returned to the browser. Connection and request timeouts are configured under `services.overseer`.

Deploy the server-column rename and refresh cached configuration/routes:

```sh
php artisan migrate
php artisan optimize:clear
php artisan horizon:terminate
```

The migration renames `game_servers.orchestrator` to `game_servers.overseer` without changing URL values. Historical migrations retain their original names/columns. Restart other long-running application processes as part of the normal deployment so they load the new code/configuration. Set credentials before enabling the new workers.

## Requests

| Client method | Overseer request | Expected status |
| --- | --- | --- |
| `status(url, server?)` | `GET /status[?server=...]` | 200 |
| `restart(url, server)` | `POST /restart?server=...` | 202 |
| `operation(url, id)` | `GET /operations/<id>` | 200 |
| `checkBuild(url, parameters)` | `GET /build/check` with `server`, `buildstamp`, `byond`, `rustg` | 200 |
| `uploadBuild(url, server, files)` | `POST /build/upload?server=...`, streamed multipart `build`/`byond`/`rustg` | 200 |
| `uploadFallback(url, server, path)` | `POST /fallback/upload?server=...`, streamed raw SQLite, `application/octet-stream` | 200 |
| `maintenance(url)` | `GET /maintenance` | 200 |

Build archive media types are explicitly `application/gzip` for `.tar.gz` and `application/zip` for `.zip`. Build archives must contain regular files/directories and comply with Overseer's archive rules; the HTTP client does not repackage existing archives. Fallback uploads contain only the SQLite bytes, with no multipart encoding or archive. Each retry reopens upload files from the beginning.

The client retries only explicitly rejected HTTP 503 requests, up to three attempts total. It honors integer/date `Retry-After` values when the delay is at most ten seconds; longer delays fail without retrying early. Other HTTP errors and connection failures propagate to the caller. Mutations with uncertain outcomes are not automatically replayed. Redirects are disabled. Errors omit remote response bodies and credentials.

Normal requests use a 10-second connection timeout and 30-second request timeout. Fallback uploads use 30 seconds; build uploads allow 330 seconds for upload and publication. Higher-level job timeouts still apply. No live service requests are made by tests.

## App routes and dashboard

App API paths/names are now `/overseer/status`, `/overseer/restart`, `/overseer/operations/{id}` (`api.overseer.*`). Admin paths are `/admin/overseer/...` (`admin.overseer.*`). API-host routes retain the existing authentication/authorization middleware. The old route names and paths have been replaced.

Restart endpoints return HTTP 202 with the operation and a `statusUrl`/`Location` pointing to the app's polling endpoint; the polling request includes `server`. The dashboard polls until `state` is `succeeded` or `failed`, and reports success only after completion. A polling timeout or lost operation history does not prove a restart failed; check server status before retrying. Overseer's `succeeded` state confirms the command sequence, while container health continues to come from `/status`.

See [fallback exports](fallback-export.md) for export scheduling and per-server deployment behavior.
