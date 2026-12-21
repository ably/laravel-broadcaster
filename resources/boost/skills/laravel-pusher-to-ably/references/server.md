# Server steps

Contents: [Facts that change](#facts-that-change) | [Version gate](#version-gate) | [Composer](#composer) | [Env keys](#env-keys) | [Ably connection](#ably-connection) | [Auth route](#auth-route) | [Driver check](#driver-check) | [Tests](#tests) | [Server checklist](#server-checklist)

Released docs for the same steps: [migration steps](https://github.com/ably/laravel-broadcaster/blob/main/UPDATING.md#laravel-built-in-ably-driver), [Setup](https://github.com/ably/laravel-broadcaster/blob/main/README.md#setup), [Laravel 10 and older](https://github.com/ably/laravel-broadcaster/blob/main/README.md#laravel-10-and-older).

## Facts that change

This table is the single source for anything that ages. Other files point here. Confirm the rows marked "live" when the network is available (`composer show -a ably/laravel-broadcaster`, `npm view @ably/laravel-echo dist-tags`); otherwise use the table and say that the live check was skipped.

| Fact | Value (as of 2026-12-21) |
| --- | --- |
| Server target | `composer require ably/laravel-broadcaster:^2.0` (live; 2.0.0 is released) |
| Client target | `npm install @ably/laravel-echo@^2` (live; 2.0.0 is released). CDN pin: exact version `2.0.0` |
| Adapter targets | `@ably/laravel-echo-react@^2`, `@ably/laravel-echo-vue@^2`, `@ably/laravel-echo-svelte@^2`, installed next to `@ably/laravel-echo`; they replace `@laravel/echo-react`, `-vue`, `-svelte` |
| Floors | PHP 8.1 or later, Laravel 8 to 13, PHP extensions curl, json, openssl; Node.js 22 or later and an ES2022 bundler for the client. Laravel 8 supports PHP 8.1 only, so on Laravel 8 the app must run exactly PHP 8.1 |
| Server env keys | `BROADCAST_CONNECTION=ably` (`BROADCAST_DRIVER` on Laravel 10 and older), `ABLY_KEY` (required). Optional, honoured only when the matching `env()` line is in the `ably` connection: `ABLY_DISABLE_PUBLIC_CHANNELS`, `ABLY_TOKEN_EXPIRY`, `ABLY_SYNC_SERVER_TIME`, `ABLY_GUEST_ID_PREFIX`, `ABLY_ENDPOINT` |
| Unused env keys | `ABLY_MAU_ACCOUNT` (removed in 2.x, ignored), `ABLY_PUBLIC_KEY` and `VITE_ABLY_PUBLIC_KEY` (written by the built-in driver installer, unused); removal is in cleanup.md |
| Adapter peers | React adapter: React 16.8 to 19 (`^16.8.0 \|\| ^17.0.0 \|\| ^18.0.0 \|\| ^19.0.0`); Vue adapter: Vue `^3.0.0`; Svelte adapter: Svelte `^5.55.7` (Svelte 4 or an older 5.x: flag, do not migrate silently). All three peer on `@ably/laravel-echo ^2.0.0` and need Node 22 or later |
| Inertia versions | `socketId.resolveUsing` exists in Inertia 3.11 and later (3.8 to 3.10 have no socket-id support: upgrade). `WhenMounted` needs Inertia 3.8 or later, which needs React 19 |
| Client env keys | None required. `VITE_ABLY_ENDPOINT` is app-defined and only for a custom endpoint |
| msgpack | `ably/pubsub-server` 2.0.2 and later allow `rybakit/msgpack >=0.9.1 <0.12`. A fresh `composer require` resolves it, so no workaround is needed. Check after install (see [Composer](#composer)) |
| Laravel 13 built-in driver | `Ably2Broadcaster` exists from Laravel 13.41.0. If this package's provider is not registered, Laravel 13.41.0 and later silently runs the built-in Pusher-protocol driver |
| Laravel 12 installer | `install:broadcasting --ably` runs `composer require ably/ably-php` with no constraint. Composer resolves `^2.0` since 2026-10-28, which breaks the app: boot fails with `Class "Ably\AblyRest" not found` and every artisan command fails while `BROADCAST_CONNECTION=ably` (when `routes/channels.php` calls `Broadcast::channel()`) |
| `ably/ably-php` conflict | The package declares `conflict: ably/ably-php >=2.0`. `ably/ably-php` 2.x and `ably/pubsub-server` 2.x are the same SDK under two names. The package requires `ably/pubsub-server ^2.0`. (pending upstream docs) |
| Egress hosts (server) | `*.realtime.ably.net` and `*.fallback.ably-realtime.com` (see [Network requirements](https://github.com/ably/laravel-broadcaster/blob/main/UPDATING.md#network-requirements)) |

## Version gate

Stop and report when any of these holds; do not fall back to 1.x on your own.

- PHP below 8.1, Laravel 6 or 7: the 2.x line does not install. Point the user to [Staying on 1.x](https://github.com/ably/laravel-broadcaster/blob/main/UPDATING.md#staying-on-1x) and recommend upgrading PHP or Laravel.
- Client build below Node.js 22 (check `.nvmrc`, `.node-version`, `engines` in `package.json`, CI `node-version`, `FROM node:` in Dockerfiles): both the install and the build need 22 or later.
- Bundler without ES2022 support (webpack 4, old Laravel Mix): the user moves to Vite or webpack 5 first. Specific Mix transpile settings are unverified; flag them instead of guessing.
- An app already on `ably/laravel-broadcaster` 1.x: that is an upgrade; send the user to [Upgrading to 2.0](https://github.com/ably/laravel-broadcaster/blob/main/UPDATING.md#upgrading-to-20).

Done when: the gate result is stated with the evidence for PHP, Laravel, Node and bundler.

## Composer

1. Inspect first: `composer show ably/ably-php ably/pubsub-server laravel/reverb pusher/pusher-php-server rybakit/msgpack 2>&1` and `composer why ably/ably-php`.
2. On a Laravel 12 app that uses `'driver' => 'ably'` with `ably/ably-php` 2.x, the app is already broken at boot. Tell the user the migration fixes it, and prefix artisan and Composer commands with `BROADCAST_CONNECTION=null` until the package is registered. If a Composer script still fails, report the output instead of guessing.
3. `ably/ably-php` 2.x must go first. After the user agrees: `composer remove ably/ably-php`. With `ably/ably-php` 1.x there is no conflict; removal is optional (see [cleanup.md](cleanup.md#composer-packages)).
4. If `ably/pubsub-server` is pinned to 1.x (Laravel 13 allows `^1.0|^2.0`), let Composer upgrade it to 2.x.
5. After the user agrees, run `composer require ably/laravel-broadcaster:^2.0` (background, with a timeout). A different existing line (for example `^1.1`) stops the run and goes to the user.
6. Verify: `composer show ably/laravel-broadcaster ably/pubsub-server rybakit/msgpack`. With PHP 8.2 or later, `ably/pubsub-server` is 2.0.2 or later and msgpack is below 0.12. If a stale lock keeps msgpack 0.12 with an older `ably/pubsub-server`, ask before `composer update ably/pubsub-server`. The symptom is `Class "MessagePack\PackOptions" not found` on the first publish; only a real publish exercises msgpack.
7. If Composer ran with `--no-scripts`, run `php artisan package:discover`.

`composer require` and `remove` rewrite `composer.lock`; commit that separately.

## Env keys

1. Read the variable name from `config/broadcasting.php` (`'default' => env('...')`). Laravel 11 and later normally use `BROADCAST_CONNECTION`; Laravel 10 and older use `BROADCAST_DRIVER`; an upgraded app may differ. Hard-coded `'default' => 'pusher'` means editing the config.
2. In `.env.example`, set that variable to `ably` and add `ABLY_KEY=your-ably-api-key` (targeted edits, shown as a diff). Leave `PUSHER_*` and `REVERB_*` until [cleanup](cleanup.md#env-and-config).
3. Unused keys (`ABLY_MAU_ACCOUNT`, `ABLY_PUBLIC_KEY`, `VITE_ABLY_PUBLIC_KEY`, Pusher and Reverb keys) are removed at cleanup ([cleanup.md](cleanup.md#env-and-config)), after rollout.
4. Tell the user to set the real `ABLY_KEY` (the root API key from the Ably dashboard) in every environment, with a separate Ably app and key per environment. `ABLY_KEY` must exist in the real environment when `config:cache` runs, because `env()` returns only OS variables once config is cached.

## Ably connection

The package ships no config file and never calls `env()`; every option needs its `env()` line in the connection.

- **Minimum: no change.** laravel/laravel 8.4.3 and later skeletons (up to Laravel 10) already have an `ably` connection. On Laravel 11 and later the framework default supplies it when the app has no `config/broadcasting.php`. Create or publish the file only to add a package option.
- **File without an `ably` connection** (laravel/laravel skeletons older than 8.4.3, apps upgraded from Laravel 6 or 7): add the block below, otherwise `Broadcast connection [ably] is not defined`.

  ```php
  'ably' => ['driver' => 'ably', 'key' => env('ABLY_KEY')],
  ```
- **Connections that point at Ably's Pusher adapter** (`driver` `pusher` or `reverb` with `realtime-pusher.ably.io` as host): rewrite them to `'driver' => 'ably'`.
- **Every `driver => 'ably'` connection uses the package**, whatever its name. Several Ably keys mean several connections.
- **Options** (add only what the user asked for): `disable_public_channels`, `token_expiry` (default 28800 s), `sync_server_time`, `guest_id_prefix` (default `guest:`), `endpoint` and `fallbackHosts` for a custom domain, cluster or sandbox (see [Connect through a custom domain](https://github.com/ably/laravel-broadcaster/blob/main/README.md#configure-advanced-features), item 6). Remove a leftover `mau_account` line; it is ignored. Other keys go to the Ably client; `environment` and `restHost` are ignored (use `endpoint`), `useTokenAuth` is removed, values must be `config:cache`-safe (no closures).
- Use the same `endpoint` on the client (`VITE_ABLY_ENDPOINT`, see [client.md](client.md#endpoint)).

## Auth route

`/broadcasting/auth` must exist even for an app with public channels only, because the Echo client requests a token from it. Detect first; skip when present.

| Line | Check | Fix |
| --- | --- | --- |
| Laravel 10 and older | `App\Providers\BroadcastServiceProvider::class` commented out in `config/app.php` | Uncomment it; confirm `routes/channels.php` exists. Keep any custom `Broadcast::routes([...])` |
| Laravel 11 and later | `channels:` missing in `->withRouting(...)` in `bootstrap/app.php`, or `routes/channels.php` missing | Create `routes/channels.php`, add `channels: __DIR__.'/../routes/channels.php',` after `commands:` |

Show the diff and confirm before editing `bootstrap/app.php` or `config/app.php`; creating `routes/channels.php` for an app with no private or presence callbacks is a question.

- Keep custom prefix or middleware (`->withBroadcasting($path, ['prefix' => 'api', 'middleware' => [...]])` or `Broadcast::routes([...])`) and tell the client step to match it via `authEndpoint`.
- `auth:sanctum` or any auth middleware on the route rejects guests before the broadcaster runs, so guest tokens fail. Keep `web` and authorize inside channel callbacks when logged-out visitors exist; a separate guest-capable route is not covered by the package, so flag it.
- Channels declared with `['guards' => ['admin']]` need that guard on the route (`Broadcast::routes(['middleware' => ['web', 'auth:admin']])`), because token renewals carry no channel name.
- A stale route cache hides a new route: `php artisan route:clear`. Consider rate limiting on the route.
- Custom PHP that reads `$request->socket_id` in the auth route gets nothing; Echo posts `channel_name` and `token`.
- `/broadcasting/user-auth` and `Broadcast::userRoutes()` have no Ably equivalent ([ecosystem.md](ecosystem.md#what-does-not-carry-over)).

## Driver check

After Composer and env edits: `php artisan config:clear`, then check that the package is the active broadcaster. The check boots the app, so supply a placeholder key in the process environment only:

```bash
ABLY_KEY=xxxxxx.yyyyyy:placeholder-not-a-real-key php artisan tinker --execute="echo get_class(Broadcast::connection('ably'));"
```

Use the real connection name. Expected output: `Ably\LaravelBroadcaster\AblyBroadcaster`. On a very old `laravel/tinker` without `--execute`, ask the user to run the check.

If the output is `Illuminate\Broadcasting\Broadcasters\AblyBroadcaster` or `Ably2Broadcaster`, discovery failed. Look for the package in `extra.laravel.dont-discover` (or `*`), a stale `bootstrap/cache/packages.php` (after `composer install --no-scripts`), or a package provider that resolves the broadcaster before the package boots. Fix with the user's yes (remove it from `dont-discover`, or register `Ably\LaravelBroadcaster\LaravelAblyBroadcasterServiceProvider` in `bootstrap/providers.php` on Laravel 11 and later or in `config/app.php` before the app providers), run `php artisan package:discover`, and repeat the check. See the [discovery note](https://github.com/ably/laravel-broadcaster/blob/main/UPDATING.md#laravel-built-in-ably-driver).

A missing or empty `ABLY_KEY` fails every request and artisan command at boot (Ably error 40103) when `ably` is the default connection and `routes/channels.php` calls `Broadcast::channel()`.

## Tests

- Keep `BROADCAST_CONNECTION=null` (or `BROADCAST_DRIVER`) in `phpunit.xml`; with `null` or `log` the Ably broadcaster is never built.
- Laravel 10 to 13 have no `Broadcast::fake()`; tests use `Event::fake([...])`, `Queue::fake()`, `Bus::fake()`.
- Tests that assert the Pusher auth shape (`auth`, `channel_data`) break. Change them to expect `{token}` (and `info` for presence), and run that test with `BROADCAST_CONNECTION=ably` and a placeholder key. A feature test for the auth route is optional; offer it, do not add it unasked:

```php
$this->actingAs($user)->postJson('/broadcasting/auth', ['channel_name' => 'private:App.Models.User.'.$user->id])
    ->assertOk()->assertJsonStructure(['token']);
```

## Server checklist

Copy into the report, with evidence per line.

- [ ] Version gate result stated
- [ ] `ably/ably-php` 2.x removed, or absent
- [ ] `ably/laravel-broadcaster` required; `ably/pubsub-server` and msgpack versions checked
- [ ] `.env.example`: connection variable is `ably`, `ABLY_KEY` placeholder present, unused keys removed
- [ ] `ably` connection present in config (or framework default relied on)
- [ ] `/broadcasting/auth` registered (`php artisan route:list --path=broadcasting`)
- [ ] Driver check prints `Ably\LaravelBroadcaster\AblyBroadcaster`
- [ ] `phpunit.xml` still uses the null connection; Pusher-shaped auth assertions updated
- [ ] User told where to set the real `ABLY_KEY` in each environment
