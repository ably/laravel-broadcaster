# Detection

Contents: [Search rules](#search-rules) | [Detection table](#detection-table) | [Laravel line](#laravel-line) | [Which broadcaster](#which-broadcaster) | [Already migrated](#already-migrated) | [Client stack](#client-stack) | [Direct usage greps](#direct-usage-greps) | [Verdict](#verdict)

## Search rules

- Use `rg -n`; fall back to `grep -rnE` when `rg` is missing.
- Name search roots: `app routes config database tests resources bootstrap` and root files `composer.json composer.lock package.json phpunit.xml vite.config.* compose.yaml docker-compose.yml Procfile .env.example`. Add `src frontend` when they exist.
- Exclude `vendor`, `node_modules`, `public/build`, `dist`. Skip a root file that does not exist.
- For compose, docker-compose and Procfile hits, print key names only and redact values (for example `rg -o` with a pattern that stops at the key name).
- Env facts come from `.env.example`, config, lock files and the user. Never open another `.env` file.

## Detection table

Fill every row with a value and its evidence (command output or `file:line`).

| Row | How |
| --- | --- |
| Laravel version and line | [Laravel line](#laravel-line) |
| PHP version | `php -v` first line; `composer.json` `require.php` |
| Node, package manager, bundler | `node -v`; lockfile (`package-lock.json`, `pnpm-lock.yaml`, `yarn.lock`, `bun.lock`); `vite.config.*` or `webpack.mix.js`; Node pins from [server.md](server.md#version-gate) |
| Current broadcaster | [Which broadcaster](#which-broadcaster) |
| Connection variable name | `rg -n "'default'\s*=>" config/broadcasting.php`; `rg -n "BROADCAST_(CONNECTION\|DRIVER)" config .env.example phpunit.xml` |
| Auth route wired | `rg -n "BroadcastServiceProvider" config/app.php app/Providers`; `rg -n "channels:\|withBroadcasting" bootstrap/app.php`; `ls routes/channels.php` |
| Client stack | [Client stack](#client-stack) |
| Ecosystem | Filament, Livewire, Pulse, Inertia/SSR, Horizon, Octane, Nova, Jetstream: see [ecosystem.md](ecosystem.md) |
| Direct usage | [Direct usage greps](#direct-usage-greps) |
| Queue and process facts | `QUEUE_CONNECTION` in `.env.example`; `reverb:start`, `soketi`, `websockets:serve` in Procfile, supervisor, compose, deploy scripts |

## Laravel line

Authority in order: `composer.lock` (`rg -n '"name": "laravel/framework"' -A2 composer.lock`), then `composer.json` constraint, then `php artisan --version` (needs a bootable app, so it can fail on a broken broadcaster; prefix `BROADCAST_CONNECTION=null`). Structure also tells the line:

| Aspect | Laravel 8 to 10 | Laravel 11 to 13 |
| --- | --- | --- |
| Default connection variable | `BROADCAST_DRIVER` | `BROADCAST_CONNECTION` |
| Routing wiring | `App\Providers\BroadcastServiceProvider`, usually commented out in `config/app.php` | `channels:` in `->withRouting(...)` in `bootstrap/app.php`; `bootstrap/providers.php` exists |
| `config/broadcasting.php` | usually in the skeleton | usually absent; the framework default is merged in |
| Echo client | Laravel Mix (`MIX_PUSHER_*`, Laravel 8 and early 9) or Vite (`VITE_PUSHER_*`); commented Echo block in `resources/js/bootstrap.js` | none by default; `install:broadcasting` writes `resources/js/echo.js` or, for React and Vue starter kits, `configureEcho(...)` in the app entry. Laravel 13 has no `bootstrap.js` |

An app upgraded across lines can mix the two columns: trust the config over the skeleton.

## Which broadcaster

Read the variable name in `config/broadcasting.php`, then the `driver` of the resolved connection.

| Signal | Conclusion | Next |
| --- | --- | --- |
| `ably/laravel-broadcaster` in composer, tinker class check prints `Ably\LaravelBroadcaster\AblyBroadcaster`, JS imports `@ably/laravel-echo` | Already migrated | [Already migrated](#already-migrated) |
| `ably/laravel-broadcaster` present, class check prints `Illuminate\Broadcasting\Broadcasters\AblyBroadcaster` or `Ably2Broadcaster` | Installed, not registered | Discovery fix in [server.md](server.md#driver-check) |
| `ably/laravel-broadcaster` present, JS still on `pusher-js` or `broadcaster: 'pusher'` | Half-migrated server | Finish the client |
| `'driver' => 'ably'` with package options (`disable_public_channels`, `token_expiry`, `sync_server_time`, `guest_id_prefix`) or `resolveGuestClientIdUsing(`, and `composer show` reports `ably/laravel-broadcaster` 2.x | Already on this package | Already migrated |
| `ably/ably-php` or `ably/pubsub-server` without `ably/laravel-broadcaster`; `'driver' => 'ably'`; `ABLY_PUBLIC_KEY` or `VITE_ABLY_PUBLIC_KEY`; client `wsHost: 'realtime-pusher.ably.io'` | Laravel built-in `ably` driver (Pusher protocol) | Migrate. On Laravel 12 with `ably/ably-php` 2.x the app is currently broken ([server.md](server.md#facts-that-change)) |
| `laravel/reverb`, `config/reverb.php`, `driver => 'reverb'`, `REVERB_*`, `reverb:start` process | Reverb | Migrate; remove `laravel/reverb` before `pusher/pusher-php-server` ([cleanup.md](cleanup.md#composer-packages)) |
| `driver => 'pusher'` with a host other than `api-<cluster>.pusher.com`, `PUSHER_PORT` other than 443, `PUSHER_SCHEME=http`, `soketi` in compose or Procfile, `config/websockets.php`, `beyondcode/laravel-websockets` | Soketi, laravel-websockets or another Pusher-compatible server | Migrate; stop those processes at cleanup |
| `driver => 'pusher'`, `PUSHER_APP_*`, host `api-<cluster>.pusher.com` | Hosted Pusher | Migrate |
| `driver => 'redis'` with a socket.io client, or `driver => 'mercure'` | Not Pusher-compatible | Out of scope |
| `BROADCAST_*` is `log` or `null` and nothing is wired | No broadcasting | Out of scope |

## Already migrated

Strongest evidence first; each hit is quoted in the report.

1. Tinker class check prints `Ably\LaravelBroadcaster\AblyBroadcaster` ([server.md](server.md#driver-check)).
2. `composer.lock` lists `ably/laravel-broadcaster`, and the app's `extra.laravel.dont-discover` names neither it nor `*`.
3. `.env.example` and config show the Ably connection and `ABLY_KEY`.
4. JS imports `@ably/laravel-echo` `^2` (or an `@ably/laravel-echo-*` adapter), with no `pusher-js`, `window.Pusher` or Pusher-only options left. An `@ably/laravel-echo` 1.x import is a client upgrade, not a migration: see [1.x to 2.0.0](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/UPDATING.md#1x--200); it is blocked until the broadcaster is on 2.x.

A `composer show` that reports `ably/laravel-broadcaster` 1.x is an upgrade, not a migration: verdict `blocked`, pointing to [Upgrading to 2.0](https://github.com/ably/laravel-broadcaster/blob/main/UPDATING.md#upgrading-to-20).

All four hold: verdict `already migrated`, run only [verification.md](verification.md). Some hold: `half-migrated`; each workflow step reports "already done" for what holds and does the rest. Never stack a second `^2.0` require over a different existing line without asking.

## Client stack

```bash
rg -n -e "from ['\"]laravel-echo['\"]" -e "require\(['\"]laravel-echo['\"]\)" -e "new Echo\(" -e "window\.Echo\s*=" -e "window\.Pusher\s*=" -e "from ['\"]pusher-js['\"]" -e "@laravel/echo-(react|vue|svelte)" -e "configureEcho\(" -e "VITE_(PUSHER|REVERB|ABLY|SOKETI)_" -e "MIX_PUSHER_" -e "realtime-pusher\.ably\.io" -e "ws-[a-z0-9]+\.pusher\.com" -e "broadcaster:\s*['\"](pusher|reverb|ably)['\"]" resources app routes tests cypress playwright e2e package.json vite.config.* src frontend
```

`VITE_ABLY_ENDPOINT` is an allowed leftover; every other `VITE_ABLY_*` hit is a built-in-driver leftover. Check the installed `@ably/laravel-echo` version (`npm ls @ably/laravel-echo`) and the framework against the adapter peer ranges in [server.md](server.md#facts-that-change); flag an unsupported framework version and do not migrate it silently.

Echo is sometimes built in `resources/js/lib/echo.ts`, a Vue plugin, Inertia `setup()` or a React context. Grep `new Echo(`; do not assume `bootstrap.js`. Also check `package.json` for `laravel-echo`, `pusher-js`, `@laravel/echo-*`, `ably`; Blade layouts for CDN use (`rg -n "cdn.*(laravel-echo|pusher)|echo\.iife|pusher\.min\.js|window\.Echo" resources/views public`); import sites of `echo.js` (`rg -n "import ['\"]\./echo['\"]" resources`); `env.d.ts` typings; tests that mock `laravel-echo`; CSP config (`rg -n "Content-Security-Policy|connect-src|spatie/laravel-csp" config app bootstrap routes`).

| Signature | Source |
| --- | --- |
| `broadcaster: 'reverb'` | Reverb |
| `broadcaster: 'pusher'` with `cluster`, no custom `wsHost` | Hosted Pusher |
| `broadcaster: 'pusher'` with custom `wsHost`, `wsPort` (often `forceTLS: false`) | Soketi or compatible |
| `broadcaster: 'pusher'` with `wsHost: 'realtime-pusher.ably.io'` or `VITE_ABLY_PUBLIC_KEY`; or `broadcaster: 'ably'` together with `pusher-js` | Built-in Ably driver (Pusher protocol); rewrite, do not keep |
| `configureEcho({...})` from `@laravel/echo-*` | Upstream framework helpers (Laravel 12 and 13 `--ably` installs have `broadcaster: 'ably'` here, also Pusher-protocol) |
| `<script>` tags for `echo.iife.js` and `pusher.min.js` | CDN |
| `@ably/laravel-echo` `^2` import, no `pusher-js` | Already migrated client |
| `@ably/laravel-echo` 1.x import | Client upgrade, blocked until the broadcaster is on 2.x |
| Livewire attributes `echo:`, `echo-private:`, `echo-presence:`, `echo-notification:` | Livewire consumes `window.Echo` |

## Direct usage greps

Run over `app routes config tests database resources bootstrap`. Each hit becomes a row in the ecosystem table (file:line, API, action).

```bash
rg -n "Pusher\\\\Pusher|new Pusher\(|app\('pusher'\)|Broadcast::(driver|connection)\('?(pusher|reverb|ably)|getPusher\(|getAbly\(|->pusher\(" app routes config tests database
rg -n "->(trigger|triggerAsync|triggerBatch|getChannelInfo|getChannels|getPresenceUsers|authorizeChannel|authorizePresenceChannel|socket_auth|presence_auth|authenticateUser|sendToUser|terminateUserConnections|webhook|verifySignature)\(" app routes
rg -n "X-Pusher-Signature|X-Pusher-Key|channel_occupied|channel_vacated|member_added|member_removed|client_event|subscription_count|cache_miss" app routes
rg -n "Laravel\\\\Reverb|MessageReceived|ChannelCreated|ChannelRemoved|ConnectionPruned|ReverbConnections|ReverbMessages" app config resources routes
rg -n "encryption_master_key_base64|EncryptedPrivateChannel|encryptedPrivate|private-encrypted-|echo-encrypted-private" app config resources
rg -n "resolveAuthenticatedUserUsing|userRoutes|user-auth|Broadcast::routes" app routes bootstrap
rg -n "broadcastConnections|BroadcastManager" app
rg -n "PusherPushNotifications|Pusher\\\\PushNotifications|Beams" app config
rg -n "whisper|client-" resources app
rg -n "broadcasting" -A8 config/filament.php; rg -n "hasBroadcasting|->broadcasting\(" app
rg -n "ReverbConnections|ReverbMessages|reverb\." config/pulse.php resources/views/vendor/pulse
rg -n "Broadcast::fake|Event::fake|BROADCAST_CONNECTION|BROADCAST_DRIVER" tests phpunit.xml
```

## Verdict

State one of `migrate`, `half-migrated`, `already migrated`, `out of scope`, `blocked`, with the table. A `blocked` verdict names the failed gate and its evidence.
