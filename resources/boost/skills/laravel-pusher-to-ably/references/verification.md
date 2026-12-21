# Verification, rollout, rollback and report

Contents: [Baseline run](#baseline-run) | [After run](#after-run) | [Auth response](#auth-response) | [Browser smoke test](#browser-smoke-test) | [Publish smoke test](#publish-smoke-test) | [Common failures](#common-failures) | [Rollout and rollback](#rollout-and-rollback) | [Final report](#final-report)

Budget: one baseline run, one after-run, the full PHP suite once at the end, no repeat loops. Long commands run in the background with a timeout and a bounded poll. Nothing here touches production, and no step needs a real Ably key: the placeholder `ABLY_KEY=xxxxxx.yyyyyy:placeholder-not-a-real-key` in the process environment is enough for boot-time checks.

## Baseline run

Before the first edit, once, and write down the output lines:

| Check | Command | Records |
| --- | --- | --- |
| Driver | `php artisan tinker --execute="echo get_class(Broadcast::connection());"` (the default connection; supply the placeholder key only when the default is already `ably`); on an app that fails at boot, prefix `BROADCAST_CONNECTION=null` and note the failure | class name or the error |
| Auth route | `php artisan route:list --path=broadcasting` | route present or missing |
| JS build | the project's build (`npm run build`, plus `build:ssr` when the app server-renders) | exit status |

On an app that fails at boot, the baseline run records that failure as evidence the migration fixes it.

## After run

After the last edit, run each of these once (Auth route, Driver and JS build repeat the baseline):

| Check | Command | Expected |
| --- | --- | --- |
| Caches | `php artisan config:clear` and `php artisan route:clear` (`optimize:clear` locally) | no errors |
| Auth route | `php artisan route:list --path=broadcasting` | `broadcasting/auth` (GET and POST). Missing means `channels:` is not in `bootstrap/app.php`, `routes/channels.php` is absent, `BroadcastServiceProvider` is still commented out, or the route cache is stale |
| Driver | tinker class check | `Ably\LaravelBroadcaster\AblyBroadcaster` |
| JS build | build command, plus `build:ssr` and `tsc` where the app has them | exit 0 |
| Greps | the client grep set ([detection.md](detection.md#client-stack)) and `rg -n "pusher-js\|window\.Pusher\|VITE_PUSHER\|VITE_REVERB\|broadcaster: 'pusher'\|broadcaster: 'reverb'\|connector\.pusher\|leaveChannel\(" resources config vite.config.* package.json` | only listed leftovers |
| Full PHP suite | `php artisan test` (or `vendor/bin/pest`, `vendor/bin/phpunit`), once, in the background | pass counts reported |

If the full suite fails, list the failing tests and say which touch broadcasting or the auth response; tests that fail for unrelated reasons are reported as such without a baseline claim. One fix and one re-run of the failing command is the limit; then report.

Fill this table in the report (command and result per cell; "not run" plus reason where skipped):

| Check | Before | After |
| --- | --- | --- |
| Driver class | | |
| `broadcasting/auth` route | | |
| JS build | | |
| Full PHP suite | not run | |

## Auth response

The package answers `/broadcasting/auth` with `{"token": "<JWT>"}`, plus `"info"` for presence when the callback returned metadata. A Pusher-shaped body (`{"auth": ...}`) means the package is not registered ([server.md](server.md#driver-check)). The JWT carries `x-ably-clientId` and `x-ably-capability`; it must not be pasted into chat. Test with Ably-prefixed names: a hand-typed `channel_name=private-x` is treated as public. Private and presence requests need a session or bearer token.

## Browser smoke test

The user runs this; it needs real keys the skill never handles. Put the list in the report:

1. Open a page that creates Echo, DevTools Network, filter WS: a WebSocket to the Ably realtime host (default `main.realtime.ably.net`; a custom `endpoint` changes it), and none to `ws-*.pusher.com`, `realtime-pusher.ably.io` or a Reverb host.
2. `POST /broadcasting/auth` without `channel_name` (connection token) returns 200 with `{"token": ...}`; private and presence subscriptions trigger further POSTs with `channel_name`.
3. In the console: `window.Echo.connectionStatus()` is `"connected"`, `window.Echo.socketId()` is non-empty, `window.Echo.connector.ably.connection.state === 'connected'`, and no `@ably/laravel-echo:` hint is logged.
4. Receive an event: `Echo.channel('test').listen('.ping', console.log)` (or the app's own channel), then `broadcast(...)` from tinker or the app (a queue worker must run for queued events). Check `toOthers()`: the sending tab does not receive.
5. Log in; private auth returns 200; `Echo.join(...).here(cb)` lists members; a notification (`.notification()`) arrives; a whisper arrives on a private or presence channel.
6. Livewire or Filament users trigger one `echo:` event or one broadcast notification.
7. Reload after login and logout: no console errors.

Channel names in the Ably dashboard Dev Console are `public:x`, `private:x`, `presence:x`.

## Publish smoke test

The user runs this with a real `ABLY_KEY` in their environment (never in chat or in a file):

```bash
php artisan tinker --execute="app(Illuminate\Contracts\Broadcasting\Factory::class)->connection('ably')->broadcast(['smoke-test'], 'ping', ['hello' => 'world']);"
```

It returns without output and publishes to `public:smoke-test`; a failure throws `Illuminate\Broadcasting\BroadcastException: Ably error: ...`. This is the only check that exercises msgpack. On Laravel 11 and later, `Broadcast::on('smoke-test')->as('ping')->with(['hello' => 'world'])->sendNow();` does the same (`send()` is queued). Watch the channel in the Ably dashboard Dev Console; Ably CLI subscribe syntax is unverified here, so use the `ably-cli` skill if the user wants the CLI.

## Common failures

| Symptom | Cause and fix |
| --- | --- |
| Every request or artisan command dies at boot with `requires the key config (ABLY_KEY)` (40103), or `Failed to create broadcaster for connection "ably"` | `ABLY_KEY` missing or empty, or config cached empty. Set it in the real environment, `config:clear`. Beware CI and Docker builds where Composer scripts boot the app |
| `Broadcast connection [ably] is not defined` | No `ably` connection in config ([server.md](server.md#ably-connection)) |
| Pusher-shaped `{auth}` bodies, `Driver [x] is not supported`, or 403 on the connection token request | Package provider not registered ([driver check](server.md#driver-check)) |
| 404 on `/broadcasting/auth` | Route not registered or stale route cache |
| Behaviour ignores `.env` changes | Config cached; the package reads no `env()`; keep `env()` inside `config/*.php` |
| Auth 403 | Callback returns false, non-default guard not on the route, or no session on the route |
| Events never reach clients | Worker not running or `failed_jobs` holds a `BroadcastException`; egress to Ably blocked |
| `Class "MessagePack\PackOptions" not found` on publish | `rybakit/msgpack` 0.12 with an old `ably/pubsub-server` ([server.md](server.md#composer)) |
| `BroadcastException: Ably error: Base64 decoding failed...` (40000) | A Pusher-format `X-Socket-ID` from a stale client bundle or a job queued before cutover: drain queues, redeploy the client |
| Tokens "expired" or "not yet valid" with correct config | Server clock skew: fix NTP, or `ABLY_SYNC_SERVER_TIME=true` (needs the `file` cache store and egress for `GET /time`) |
| Each publish hangs about 16 s | Egress packets dropped: allow the Ably hosts ([server.md](server.md#facts-that-change)) |
| 419 on auth | Stale CSRF token: refresh it before creating Echo, or reload |
| 40160, 40142, 40102 | Handled by Echo; repeated 40160 means the callback does not authorize the channel |
| MAU or clientId errors (401xx) | [gotchas.md](gotchas.md#billing-guests-and-error-codes) |
| Echo hints, `window is not defined`, `Error leaving private-x` | [Echo troubleshooting](https://github.com/ably-forks/laravel-echo/blob/2.x/packages/laravel-echo/README.md#troubleshooting) and [client.md](client.md#app-code-changes) |

## Rollout and rollback

There is no dual run of auth: `/broadcasting/auth` is served by the single default driver, and one event cannot go to Pusher and Ably through the package without custom dispatch (dual publishing via `broadcastConnections()` is unverified; offer it only as an advanced option).

Rollout plan for the report:

1. Verify on the branch, then deploy to staging with its own Ably app and key.
2. Before production, drain queued broadcast jobs or accept their failure: jobs for events broadcast with `toOthers()` carry a Pusher-format socket id that the Ably broadcaster rejects with `BroadcastException` (40000). (pending upstream docs)
3. Deploy server and client in the same release; an old Pusher-protocol bundle cannot authorize private or presence channels against this broadcaster. Rebuild assets, then restart queue workers, Horizon and Octane. Cached bundles stop receiving until reloaded; hashed asset names and a version-check reload help.
4. Keep the old broadcaster's packages and credentials until verification passed and old clients (cached bundles, mobile apps) are gone; then run [cleanup.md](cleanup.md).

Rollback (also for the report):

1. Revert the migration commit (package, config, `bootstrap/app.php`, JS), restore `BROADCAST_CONNECTION` (`BROADCAST_DRIVER` on Laravel 10 and older) to its old value in every environment, run `composer install` and `npm ci` (or the package manager's install) so the old packages return, rebuild assets, `php artisan optimize:clear`, and restart workers, Horizon and Octane.
2. Drain the queue again: `toOthers()` jobs queued after the cutover carry Ably-format socket ids, which the Pusher library rejects (`PusherException: Invalid socket ID`).
3. Server and client roll back together. Rolling back within Ably (2.x to 1.x) is a different matter: [Staying on 1.x](https://github.com/ably/laravel-broadcaster/blob/main/UPDATING.md#staying-on-1x).

## Final report

Sections, in this order. Each claim carries a command output line or `file:line`.

1. **Verdict and branch.** From detection; branch name; baseline noted.
2. **Changes.** `git diff --stat` output, grouped: server, client, tests. Steps skipped as "already done", each with its evidence.
3. **Evidence table.** The before and after table from [After run](#after-run).
4. **Decisions taken.** Each question from the batch and the answer.
5. **Flagged, not changed.** The direct-usage table (encrypted channels, user auth, webhooks, Reverb events, Pulse, Filament, mobile clients) with the action left for the user, and every unverified fact that applies, labelled unverified.
6. **Rollout and rollback.** From the sections above, adapted to this app (queues, workers, Octane, SSR).
7. **Manual checklist** (the user does these):
   - [ ] Create Ably apps and keys per environment; set `ABLY_KEY` in local `.env`, CI secrets, host environment, compose or Kubernetes secrets; the key stays out of `VITE_*`
   - [ ] Remove old `PUSHER_*`, `REVERB_*`, `VITE_PUSHER_*`, `VITE_REVERB_*`, `ABLY_PUBLIC_KEY`, `VITE_ABLY_PUBLIC_KEY`, `ABLY_MAU_ACCOUNT` from real environments after rollout
   - [ ] Run the [publish smoke test](#publish-smoke-test) and the [browser smoke test](#browser-smoke-test)
   - [ ] Allow Ably hosts in server egress and, if a CSP exists, in `connect-src` ([gotchas.md](gotchas.md#csp-and-network))
   - [ ] Confirm no mobile app, Pusher Beams, webhook or other Pusher-protocol client reads these channels
   - [ ] Recreate Pusher webhooks as Ably integration rules where needed; delete Pusher webhooks after cutover
   - [ ] Stop the Reverb, Soketi or websockets process and remove its infra after cleanup is approved
   - [ ] Deploy server and client together after staging passes
