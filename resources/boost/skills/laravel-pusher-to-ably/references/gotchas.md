# Gotchas

Contents: [Built-in driver versus the package](#built-in-driver-versus-the-package) | [Channel names](#channel-names) | [Events and payloads](#events-and-payloads) | [Whispers and capabilities](#whispers-and-capabilities) | [Presence and client ids](#presence-and-client-ids) | [Encrypted private channels](#encrypted-private-channels) | [Message size and rates](#message-size-and-rates) | [Socket id and toOthers](#socket-id-and-toothers) | [Billing, guests and error codes](#billing-guests-and-error-codes) | [CSP and network](#csp-and-network) | [Composer advisories on old Laravel](#composer-advisories-on-old-laravel) | [Unverified](#unverified)

## Built-in driver versus the package

Laravel's built-in `ably` driver speaks the Pusher protocol: it answers `/broadcasting/auth` with `{"auth": "key:signature"}`, sends no client id, and pairs with stock `laravel-echo`, `pusher-js` and `wsHost: 'realtime-pusher.ably.io'`. `ably/laravel-broadcaster` replaces it for every connection with `'driver' => 'ably'` and issues Ably tokens; the client must be `@ably/laravel-echo`. Channel names are identical on the server. Version-specific traps (Laravel 12 boot failure, Laravel 13.41.0 silent fallback, the `ably/ably-php` conflict) are in [server.md](server.md#facts-that-change). In upstream `laravel-echo`, `broadcaster: 'ably'` means the Pusher-protocol adapter; in `@ably/laravel-echo` it is the native connector. Keep the two apart. Background: [built-in driver](https://github.com/ably-forks/laravel-echo/blob/2.x/packages/laravel-echo/README.md#not-supported-laravels-built-in-ably-broadcaster).

## Channel names

| Laravel | Pusher or Reverb wire | Ably wire |
| --- | --- | --- |
| `Channel('x')` | `x` | `public:x` |
| `PrivateChannel('x')` | `private-x` | `private:x` |
| `PresenceChannel('x')` | `presence-x` | `presence:x` |
| `EncryptedPrivateChannel('x')` | `private-encrypted-x` | `private:encrypted-x`, not encrypted |

PHP code and `routes/channels.php` do not change; the package maps prefixes on the server and strips them before matching callbacks. Anything outside Echo sees Ably names: direct SDK calls, dashboard rules, webhooks, native clients, log filters. Ably "namespaces" (`public`, `private`, `presence`) are where channel rules live. Callback `{param}` patterns match `*` and `:`, so constrain parameters in `routes/channels.php`.

## Events and payloads

Event names are identical (FQCN or `broadcastAs()`); the payload is the same; `socket` is removed before delivery. Listeners keep the leading dot for `broadcastAs`. Nothing to change. Fan-out changes: one HTTP publish per channel, so a failure part-way leaves earlier channels delivered, and only Ably errors are wrapped in `BroadcastException`.

## Whispers and capabilities

No dashboard toggle exists on Ably; the token capability decides. Private and presence channels get `*` by default. A callback returning `['ably-capability' => ['subscribe', 'history']]` forbids whispers (whispers need `publish` on both private and presence channels; a presence channel also needs `presence` to enter and `subscribe` to receive). Public channels are subscribe-only, so a whisper on `Echo.channel()` fails; report such code. Ask about per-user capabilities only when the app asked for restricted whispers.

## Presence and client ids

The token clientId is `getAuthIdentifierForBroadcasting()` or else `getAuthIdentifier()`; presence member data is the callback's array minus `ably-capability`. Guests have a clientId but cannot join private or presence channels. One user in several tabs is one clientId with several connections; `here`, `joining`, `leaving` report per connection ([client.md](client.md#app-code-changes)).

## Encrypted private channels

Encryption does not survive the move. A server event on `EncryptedPrivateChannel` is published on `private:encrypted-x` with its payload unencrypted (the package has no encryption code), and `Echo.encryptedPrivate()` throws on the client; Laravel 13's installer also offers end-to-end encrypted channels. Detect (`EncryptedPrivateChannel`, `encryptedPrivate`, `private-encrypted-`, `encryption_master_key_base64`, `echo-encrypted-private`), tell the user plainly that those events would go out unencrypted, and let them choose: drop encryption (plain `private()` is TLS in transit and authorized per channel, not end to end), encrypt payloads in app code, or keep that feature on Pusher. Whether Ably channel-level message encryption works with this broadcaster is unverified; claim no parity. Released notes: [Encrypted private channels](https://github.com/ably-forks/laravel-echo/blob/2.x/packages/laravel-echo/README.md#encrypted-private-channels). Server half: (pending upstream docs).

## Message size and rates

Pusher limits event data to about 10 kB and Reverb defaults to 10,000 bytes; Ably's per-message limit is larger on most plans and its rates are per channel and per connection, but the numbers depend on the account's plan and are unverified here. State no number; tell the user to check the limits page in the Ably docs for their plan. The package performs no size check. Warn about large payloads, many-channel fan-out (N channels is N requests) and queue job timeouts (blocked egress can take about 16 s per publish). Pusher's 10 per second client-event cap does not carry over; Ably's differs (unverified).

## Socket id and toOthers

The Pusher socket id (`123456.7890123`) becomes an opaque base64url value that encodes the connection key and client id. The server decodes it; a Pusher-format id throws 40000 as a `BroadcastException`. This hits stale client bundles and jobs queued before the cutover ([verification.md](verification.md#rollout-and-rollback)). Echo needs no change in the PHP `toOthers()` call. Absent or not-yet-connected ids exclude nothing.

## Billing, guests and error codes

Ask about the billing model only when public channels or logged-out pages exist. On accounts billed by monthly active users (MAU), every connection needs a clientId, and with 2.x each guest gets one and counts as one MAU; on accounts billed by connections nothing changes. Logging out without a page reload needs the app to call `window.Echo.connect()` after the logout request completes, with `token`, `bearerToken` and any `Authorization` header in `auth.headers` cleared first and never while channel hooks are mounted ([login and logout notes](https://github.com/ably-forks/laravel-echo/blob/2.x/packages/laravel-echo/README.md#setup)); see [Guest client ids](https://github.com/ably/laravel-broadcaster/blob/main/UPDATING.md#guest-client-ids).

Per Ably's error registry (ably-common `errors.json`), 40169 means MAU pricing requires a client ID for end-user devices (a connection with no clientId), and 40161 means a channel with the "Identified" rule refused a client without a clientId. Echo 2.0.0's docs and console hints follow this; the broadcaster v2.0.0 UPDATING.md still says 40161 for the MAU case (stale, being fixed separately). Quote the code Ably returned in the user's console, and treat the missing-clientId case as one symptom: the token did not come from `ably/laravel-broadcaster` 2.x (for example a custom `requestTokenFn` endpoint). 40167 (server token without the signed server claim) and 40168 (SDK version not compatible with MAU pricing, for example a plain `ably` package) point at a hand-built client; use `@ably/laravel-echo` and `Server::createHttpClient`. 40102 (clientId mismatch) appears with mixed 1.x and 2.x versions, or briefly during a login or user switch.

## CSP and network

- **Server egress:** allow `*.realtime.ably.net` and `*.fallback.ably-realtime.com` ([Network requirements](https://github.com/ably/laravel-broadcaster/blob/main/UPDATING.md#network-requirements)). A custom `endpoint` changes the hosts: allow those of the endpoint in use ([Connect through a custom domain](https://github.com/ably/laravel-broadcaster/blob/main/README.md#configure-advanced-features), item 6).
- **Browser CSP `connect-src`:** if the app has a CSP (`Content-Security-Policy`, `connect-src`, `spatie/laravel-csp`), tell the user to allow Ably in `connect-src` and to remove the Pusher or Reverb hosts after cutover. The host list is not verified against Ably's docs, so state no list as fact: have the user confirm the hosts in the DevTools Network tab (the realtime WebSocket and the REST fallback requests) and in the Ably docs. Flag; edit no CSP without confirmation. IIFE users also need the CDN host in `script-src`.

## Composer advisories on old Laravel

Composer 2 refuses to resolve some end-of-life Laravel lines (10, 11) because of security advisories. Report the refusal and the exact message. The user decides whether to run that single command with `COMPOSER_NO_SECURITY_BLOCKING=1`; never set it for them, and never write `audit.block-insecure: false` into `composer.json`.

## Unverified

Say "unverified" and ask or flag; never assert these.

- Filament with `@ably/laravel-echo` (the `window.EchoFactory` override and script order), and any Filament recipe.
- Livewire end to end, including that it sends `X-Socket-ID` from `window.Echo.socketId()`, `Echo.leave()` cleanup, `echo-notification:` and presence events.
- Nova's Echo usage and notification transport.
- Pulse's failure mode when `laravel/reverb` is removed but its recorder entries stay.
- Browser CSP host list, and any Ably message-size or rate numbers.
- Ably webhook payload fields for `channel.lifecycle`, `channel.occupancy`, `channel.presence`, occupancy metric names, a first-class batch publish in the PHP SDK, Ably CLI subscribe syntax.
- `ably/ably-php` 1.x installed next to this package (no conflict is declared; the combination is not covered by the package's CI).
- Whisper rate limits, Ably message encryption as a substitute for encrypted channels, dual publishing to Pusher and Ably during a transition.
- `.notification()` end to end, the npm alias approach for `@laravel/echo-*`, webpack 4 or old Laravel Mix transpile settings, React Native or Expo behaviour.
- Laravel 8 and 9 skeleton details (provider path, `config/app.php`), and the Soketi and CDN client signatures, which are representative only.
- The adapter SSR, Nuxt and Inertia 3 notes, the raw `connector.ably.connection.on` timing and the 40102 suppression: read from docs and code, not run.
- Per-user presence semantics (presence is per connection; an upstream issue is open).
- `tinker --execute` on very old `laravel/tinker`.
- The TypeScript claim about `Echo<'reverb'>` on a `Window` type (not compiled), and Ably's log verbosity numbers for `logLevel`.
