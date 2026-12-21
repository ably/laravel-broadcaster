# Ecosystem and direct usage

Contents: [Packages around broadcasting](#packages-around-broadcasting) | [What does not carry over](#what-does-not-carry-over) | [Direct Pusher usage in PHP](#direct-pusher-usage-in-php) | [Webhooks](#webhooks) | [Direct Pusher usage in JavaScript](#direct-pusher-usage-in-javascript) | [Other Pusher clients](#other-pusher-clients)

Report direct usage as a table (`file:line`, API, Ably equivalent, effort, action). Rewrite only what the user approved; the default action is `flagged`.

## Packages around broadcasting

| Package | What to do | Status |
| --- | --- | --- |
| Livewire | Keep `window.Echo` global in the bundle Livewire pages load (`window.Echo = new Echo({...})`, not module-local). `#[On('echo:...')]`, `echo-private:`, `echo-presence:` and `echo-notification:` strings stay. Livewire is said to send `X-Socket-ID` from `window.Echo.socketId()` (unverified). `echo-encrypted-private` throws ([gotchas.md](gotchas.md#encrypted-private-channels)). Add a Livewire event, a presence event and a notification to the smoke test | Surface matches; not run end to end. Whether `Echo.leave()` cleanup works with Ably names is unverified: say so |
| Filament | Filament bundles upstream `laravel-echo` and `pusher-js` and emits `window.Echo = new window.EchoFactory(...)` when `filament.broadcasting.echo` is set, so `'broadcaster' => 'ably'` there selects the Pusher-protocol adapter and fails against this package. Never leave `'broadcaster' => 'pusher'` with Ably keys. Options for the user: (a) keep the config non-empty, register an app asset that sets `window.EchoFactory` to `@ably/laravel-echo` after Filament's `echo` asset and before its inline script, with JSON-safe config values only; (b) leave `broadcasting.echo` unset, create `window.Echo` in app JS and dispatch `EchoLoaded`; (c) disable per panel (`->broadcasting(false)`) and poll. Ask which, and say that neither route is documented or tested | Unverified: script order and whether a later `EchoFactory` assignment wins need a real Filament app. Flag, never assert |
| Pulse | Remove `ReverbConnections::class` and `ReverbMessages::class` from `recorders` in `config/pulse.php`, and `<livewire:reverb.connections>` and `<livewire:reverb.messages>` from `resources/views/vendor/pulse/dashboard.blade.php`, before or with removing `laravel/reverb`. No Ably equivalent card; point to the Ably dashboard | Failure mode of a leftover entry (boot failure or only a render error) is unverified |
| Inertia, starter kits | Client init and SSR rules in [client.md](client.md#ssr). React and Vue kits get `configureEcho` from the installer; the Svelte kit does not | Released docs in the adapter READMEs |
| Horizon, Octane, queue workers | Restart after the deploy so workers load the new driver and config. Workers must run for `ShouldBroadcast` events | No other change |
| Telescope, Jetstream | No change | Nothing relevant found in their sources |
| Nova | Grep the app for `Echo`; treat it as no impact unless the app's own tools use it | Nova source was not inspectable: flag as unverified |
| Notifications (`broadcast` channel) | No change; `.notification()` on the client is covered in [client.md](client.md#app-code-changes) | Transparent on the server |
| Model broadcasting, anonymous events (`Broadcast::on()`, Laravel 11 and later), `ShouldBroadcastNow`, `broadcastQueue` | No change | Transparent |

## What does not carry over

The Laravel API (channels, events, `toOthers()`, notifications) carries over. These do not; detect, tell the user, and rewrite only on request:

- Pusher user authentication: `/broadcasting/user-auth`, `Broadcast::userRoutes()`, `resolveAuthenticatedUserUsing`, `sendToUser`, `terminateUserConnections`, watchlist. The package leaves `resolveAuthenticatedUser` alone. Per-user delivery becomes a private channel per user (`private-App.Models.User.{id}`). Ending a user's connections maps to Ably token revocation, which needs a key with revocable tokens (documented by Ably, not tested here).
- `Broadcast::driver()->getPusher()` and `new Pusher(...)` ([below](#direct-pusher-usage-in-php)).
- Pusher webhooks ([below](#webhooks)).
- Reverb server events and multi-app config ([below](#direct-pusher-usage-in-php)).
- `Broadcast::driver('ably')->getAbly()`: the package has no `getAbly()`. Use `\Ably\PubSub\Server::createHttpClient(['key' => config('broadcasting.connections.ably.key')])` directly; create the client through `Server::createHttpClient` so it declares the server side.
- Encrypted private channels ([gotchas.md](gotchas.md#encrypted-private-channels)).
- Native mobile or other non-Echo clients on the same channels ([Other Pusher clients](#other-pusher-clients)).

## Direct Pusher usage in PHP

Detect with the grep set in [detection.md](detection.md#direct-usage-greps). Everything that obtains a Pusher client (`Broadcast::driver('pusher')->getPusher()`, `app(BroadcastManager::class)->pusher(...)`, `new Pusher(...)`) breaks once the driver is Ably.

| Pusher or Reverb usage | Ably equivalent | Effort |
| --- | --- | --- |
| `broadcast()`, events, `Broadcast::on()->send()` | Unchanged | none |
| `$pusher->trigger($ch, $event, $data)` | Prefer `broadcast(new AnonymousEvent ...)` or `Broadcast::on(...)->as(...)->with(...)->send()` (Laravel 11 and later) so the package names the channel. Direct SDK form: `$ably->channels->get('private:x')->publish($event, $data)`; the name must carry the Ably prefix (`public:`, `private:`, `presence:`) | manual, review |
| `trigger` with `socket_id` | The package does it through `X-Socket-ID` and `toOthers()`; direct SDK use needs the message `connectionKey` and `clientId` | manual |
| `triggerBatch`, `triggerAsync` | Loop publishes, or queue with `ShouldBroadcast`. A first-class batch publish was not found in the PHP SDK; unverified | manual |
| `getChannelInfo` | `$ably->channels->get('private:x')->status()`; needs the `channel-metadata` capability. Occupancy field names are unverified | manual |
| `getChannels(['filter_by_prefix' => 'presence-'])` | `$ably->request('GET', '/channels', ['prefix' => 'presence:'])`; heavily rate-limited | manual |
| `getPresenceUsers('presence-x')` | `$ably->channels->get('presence:x')->presence->get()`; `clientId` is the user's `getAuthIdentifierForBroadcasting()` or `getAuthIdentifier()`, `data` is the callback's array | small rewrite |
| `authorizeChannel`, `authorizePresenceChannel`, `socket_auth`, `presence_auth` in custom endpoints | Move to `/broadcasting/auth`; the package issues tokens | flag |
| `getSettings()`, `options['cluster' \| 'host']` | Delete | manual |
| Reverb HTTP API calls (`/apps/{id}/events` and others) through `Pusher\Pusher` | Same rows as above | manual |
| Reverb events `ChannelCreated`, `ChannelRemoved`, `ConnectionPruned`, `MessageReceived`, `MessageSent` (`Event::listen`, `#[AsEventListener]`, `$listen`) | They fire only inside the Reverb server, so listeners silently never fire after migration. `ChannelCreated` and `ChannelRemoved` map to an Ably `channel.lifecycle` integration rule; the others have no direct equivalent (Ably stats or meta channels; not verified) | flag |
| Reverb multi-app (`reverb.apps.apps[]`, per-app limits) | One Ably key per `ably` connection; define one connection per key | flag, ask |
| `REVERB_SCALING_*` (Redis scaling) | Drop at cleanup; Ably is managed | cleanup |

The Ably PHP SDK client is `Ably\PubSub\Server::createHttpClient(['key' => ...])`. Reach it through that factory, not through the broadcaster.

## Webhooks

Webhook handlers (`X-Pusher-Signature`, `X-Pusher-Key`, `channel_occupied`, `member_added`, ...) are manual. List each handler and give the mapping; the skill creates no Ably rules (they live in the Ably dashboard, the Ably CLI or the Control API, so they go on the user's checklist).

| Pusher webhook | Ably integration rule | Note |
| --- | --- | --- |
| `channel_occupied`, `channel_vacated` | `channel.lifecycle` (`channel.opened`, `channel.closed`) or `channel.occupancy` | Ably lifecycle means the channel became active or inactive, not Pusher's "has subscribers" |
| `member_added`, `member_removed` | `channel.presence` (enter and leave inside `presence.message`), filtered to `^presence:` | payload fields unverified |
| `client_event` | `channel.message` filtered to `private:` and `presence:` | the `client-` prefix is an Echo detail |
| `subscription_count` | `channel.occupancy` | payload fields unverified |
| Signature check | Rewrite the controller: base64 HMAC-SHA256 of the raw body with the secret part of `ABLY_KEY` (after the `:`), compared with `X-Ably-Signature`; signing is optional in the rule and `X-Ably-Key` names the key | documented by Ably, not tested |

Webhook routes stay public, signature-verified and outside CSRF. Channel names in payloads change (`private-x` becomes `private:x`, bare becomes `public:x`), so handlers that parse names need updating. Reverb has no webhooks.

## Direct Pusher usage in JavaScript

A standalone `new Pusher(key, ...)`, `pusher.subscribe` or `pusher.bind` in app code cannot be repointed: it would subscribe to a system nothing publishes to. Flag every occurrence and port it, with the user's yes:

```js
// before
const pusher = new Pusher(key, { cluster }); pusher.subscribe('orders').bind('OrderShipped', cb);
// after, Laravel events (exact event name, no App.Events prefix)
Echo.channel('orders').listen('.OrderShipped', cb);
// after, raw Ably with custom channel names
const ch = Echo.connector.ably.channels.get('public:orders'); await ch.subscribe('OrderShipped', (m) => cb(m.data));
```

## Other Pusher clients

Mobile apps (iOS, Android, Flutter), Pusher Beams, Herd or Reverb dashboards, Cypress or Playwright tests that set `window.Pusher`, and other Pusher-protocol consumers do not work against this broadcaster, and the wire names change (`private:orders.1`, not `private-orders.1`). Options for the user: move those clients to Ably SDKs, or keep them on the built-in Pusher-protocol `ably` driver, which means not using this package. Pusher Beams is a separate product (mobile push); never remove it as part of this migration. This cannot be detected from the repo, so it goes in the question batch when one is sent and in the manual checklist always.
