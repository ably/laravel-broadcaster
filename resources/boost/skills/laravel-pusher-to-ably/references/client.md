# Client steps

Contents: [Order and packages](#order-and-packages) | [Echo init](#echo-init) | [Options](#options) | [Endpoint](#endpoint) | [Framework adapters](#framework-adapters) | [CDN script tags](#cdn-script-tags) | [pusher-js](#pusher-js) | [Env variables](#env-variables) | [App code changes](#app-code-changes) | [SSR](#ssr) | [Client checklist](#client-checklist)

Target versions: [server.md](server.md#facts-that-change). Released docs: [Migrating from Pusher or Reverb](https://github.com/ably-forks/laravel-echo/blob/2.x/UPDATING.md#migrating-from-pusher-or-reverb), [Echo options](https://github.com/ably-forks/laravel-echo/blob/2.x/UPDATING.md#echo-options-in-200), [Pusher-only options](https://github.com/ably-forks/laravel-echo/blob/2.x/UPDATING.md#pusher-only-options).

## Order and packages

The server step comes first: Echo for Ably fails against a Pusher-protocol auth response (`{"auth": "key:signature"}`). Server and client ship in one release.

Client and adapter targets (names and version ranges) are in [server.md](server.md#facts-that-change). Use the package manager that owns the lockfile (npm, pnpm, yarn, bun). Do not keep `laravel-echo` and `@ably/laravel-echo` together: two `window.Echo` globals mean double connections. Leave the `ably` package and a global `Ably` out: Echo 2 reads neither, so remove `import * as Ably from 'ably'; window.Ably = Ably` and the `ably` dependency from a 1.0-style setup. After the swap, `npm ls laravel-echo` shows no upstream copy outside an alias or a user-kept dependency.

| App uses | Remove (after the user's yes) | Install |
| --- | --- | --- |
| Plain Echo | `laravel-echo`; `pusher-js` unless [still used](#pusher-js) | The client target |
| React | `@laravel/echo-react`, `laravel-echo`, `pusher-js` | The client target and the React adapter |
| Vue | `@laravel/echo-vue`, `laravel-echo`, `pusher-js` | The client target and the Vue adapter |
| Svelte | `@laravel/echo-svelte`, `laravel-echo`, `pusher-js` | The client target and the Svelte adapter |

`@ably/laravel-echo` is a peer of each adapter, so install it explicitly. Never pair an upstream `@laravel/echo-*` adapter with `@ably/laravel-echo`: the upstream helper creates its own Echo with a Pusher default. Run installs in the background with a timeout. The user's npm may set `ignore-scripts=true`; that is fine, rebuild explicitly with the build command.

## Echo init

Replace the whole old block, usually `resources/js/echo.js` (Laravel 11 and later) or `resources/js/bootstrap.js`, and keep the file's place in the import chain:

```js
import Echo from '@ably/laravel-echo';

window.Echo = new Echo({
    broadcaster: 'ably', // optional on 2.x: it is the default
    // authEndpoint, auth, csrfToken, bearerToken, namespace, endpoint: only if the old config set them
});
```

Delete `import Pusher from 'pusher-js'` and `window.Pusher = Pusher`. Create Echo once per page (a singleton, never inside component code); each `new Echo` opens a connection. Keep `window.axios = axios` defined before `new Echo` when Echo init moves out of `bootstrap.js`; the `X-Socket-Id` interceptor reads it.

Rewrite by source:

| Before | Action |
| --- | --- |
| `broadcaster: 'reverb'` or `'pusher'` | `'ably'` |
| `key`, `cluster`, `wsHost`, `wsPort`, `wssPort`, `forceTLS`, `enabledTransports`, `encrypted`, `disableStats`, `activityTimeout`, `pongTimeout`, `wsPath`, `httpHost`, `Pusher`, `host` | Drop. `forceTLS` has no Ably mapping: Ably uses TLS by default, so never translate it to `tls` |
| `authEndpoint`, `auth.headers`, `csrfToken`, `bearerToken`, `namespace` | Keep unchanged |
| `channelAuthorization: { endpoint, headers, customHandler }` | `endpoint` to `authEndpoint`, `headers` to `auth.headers`, `customHandler` to `requestTokenFn`; review the diff |
| `authorizer` | `requestTokenFn` ([below](#app-code-changes)) |
| `userAuthentication` | No equivalent; flag ([ecosystem.md](ecosystem.md#what-does-not-carry-over)) |
| `key: import.meta.env.VITE_ABLY_PUBLIC_KEY`, `wsHost: 'realtime-pusher.ably.io'` (built-in driver) | Drop; the native connector needs neither |

## Options

Keep these Echo options: `authEndpoint` (default `/broadcasting/auth`), `auth.headers`, `csrfToken`, `bearerToken`, `namespace` (default `App.Events`, `false` for none), `withoutInterceptors`, `requestTokenFn`, `endpoint`. Any other option goes to Ably as a client option (`logLevel`, `echoMessages`, `disconnectedRetryTimeout`, ...). Never set Ably auth options (`authUrl`, `authCallback`, `key`): Echo gets tokens from the Laravel server, and a Pusher `key` is parsed as an Ably key and fails with 40400. `environment`, `realtimeHost` and `restHost` still map to `endpoint` with a console warning. Full table: [Echo options in 2.0.0](https://github.com/ably-forks/laravel-echo/blob/2.x/UPDATING.md#echo-options-in-200).

### Endpoint

Set `endpoint` only for a custom domain, dedicated cluster or sandbox (`nonprod:<name>`). Echo reads no env variable itself:

```js
window.Echo = new Echo({ endpoint: import.meta.env.VITE_ABLY_ENDPOINT }); // undefined or empty keeps the default
```

The server must use the same endpoint ([server.md](server.md#ably-connection)).

## Framework adapters

Same function and hook names; only the import path changes (`configureEcho`, `useEcho`, `useEchoPublic`, `useEchoPresence`, `useEchoNotification`, `useEchoModel`, `useChannel`, `useConnectionStatus`, `useSocketId`, `echo()`, `echoIsConfigured()`).

```ts
// before: import { configureEcho } from '@laravel/echo-react';  configureEcho({ broadcaster: 'reverb' });
import { configureEcho } from '@ably/laravel-echo-react'; // or -vue, -svelte
configureEcho({});  // { broadcaster: 'ably' } is identical
```

- Replace every `@laravel/echo-(react|vue|svelte)` import, including tests and the SSR entry (`resources/js/ssr.*`): `rg -n "@laravel/echo-(react|vue|svelte)" resources tests`.
- Keep `authEndpoint`, `auth.headers`, `csrfToken`, `bearerToken`; drop the Pusher-only set. No `VITE_*` variable is needed.
- The adapters do not import `pusher-js`. Laravel 12 and 13 apps installed with `--ably` already have `configureEcho({ broadcaster: 'ably' })` from `@laravel/echo-*`; that is the Pusher-adapter shape, so replace the import.
- The Svelte starter kit is not handled by `install:broadcasting`: it leaves an `echo.js` that nothing imports. Add `configureEcho` to `resources/js/app.ts` by hand; leave or delete the orphan file after asking.
- An npm alias (mapping `@laravel/echo-vue` to the Vue adapter target) is untested against the published packages; rewrite imports instead.
- Starter-kit steps: [React](https://github.com/ably-forks/laravel-echo/blob/2.x/packages/react/README.md#laravel-starter-kits-inertia), [Vue](https://github.com/ably-forks/laravel-echo/blob/2.x/packages/vue/README.md#laravel-starter-kits-inertia), [Svelte](https://github.com/ably-forks/laravel-echo/blob/2.x/packages/svelte/README.md#laravel-starter-kits-inertia).
- Hooks leave a channel by name and visibility, and keep always-on hooks in the app layout (the kits redirect to `/` on logout, which unmounts them). Logout without a page reload needs `window.Echo.connect()` after the logout request when no hooks are used; mention it in the report when the app has an in-page logout.
- On React Native or Expo the react package has a `react-native` export condition that was not checked; ask before migrating such an app.

## CDN script tags

Replace the Pusher and old Echo tags. Pin an exact version (the current one is in [server.md](server.md#facts-that-change)); SRI `integrity` needs an exact version too:

```html
<script src="https://cdn.jsdelivr.net/npm/@ably/laravel-echo@2.0.0/dist/echo.iife.js"></script>
<script>window.Echo = new Echo({});</script>
```

Remove `pusher.min.js` and any `ably.min.js`; the build includes `@ably/pubsub-device`. Adapters have their own IIFE builds, loaded after the core build and the framework; see the adapter READMEs ([React](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/react/README.md#script-tag-iife), [Vue](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/vue/README.md#script-tag-iife), [Svelte](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/svelte/README.md#script-tag-iife)). Allow the CDN host in a CSP `script-src` or self-host the file. More: [Script tag (IIFE)](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/laravel-echo/README.md#script-tag-iife).

## pusher-js

Check `rg -n -e "pusher-js" -e "new Pusher\(" -e "window\.Pusher" resources app package.json`. Keep `pusher-js` when the app uses it directly (Beams, `new Pusher(...)`, a second Echo for a separate service); list those files for the user. It is an optional peer of `@ably/laravel-echo`, so leaving it costs only weight. With `skipLibCheck: false` in `tsconfig.json`, keep `pusher-js` (its types are referenced) and add `@types/node` with `"node"` in `compilerOptions.types`; run `tsc` before removing it. Remove `optimizeDeps` and `resolve.alias` entries for `pusher-js` or `laravel-echo` in Vite config. Standalone `pusher-js` clients cannot be repointed at Ably: port each one ([ecosystem.md](ecosystem.md#direct-pusher-usage-in-javascript)).

## Env variables

The env lines that fed removed options go at cleanup ([cleanup.md](cleanup.md#env-and-config)); remove them from `ImportMetaEnv` typings in `env.d.ts` with the code change. Add no `VITE_ABLY_*` variable except the app-defined `VITE_ABLY_ENDPOINT` for a custom endpoint. Never derive a `VITE_*` or `MIX_*` variable from `ABLY_KEY`. Tell the user to drop the same keys in every real environment; Vite bakes `VITE_*` values into the bundle, so rebuild after any change.

## App code changes

Grep each pattern in `resources app tests`; edit as diffs.

**Connection access** (`connector\.pusher`, `\.connection\.bind\(`, `socket_id`, `state_change`, `\.subscription\b`, `members\.`). `Echo.connector.pusher` is undefined, so `.connection` throws a `TypeError`. Mapping ([Migrating from Pusher: connection code](https://github.com/ably-forks/laravel-echo/blob/2.x/packages/laravel-echo/README.md#migrating-from-pusher-connection-code)):

```js
// before
Echo.connector.pusher.connection.bind('state_change', ({ previous, current }) => { /* ... */ });
const id = Echo.connector.pusher.connection.socket_id;
// after
const stop = Echo.onConnectionChange((status) => { /* 'connected' | 'connecting' | 'reconnecting' | 'disconnected' | 'failed' */ });
const id = Echo.socketId();            // undefined until connected: test for falsy
const status = Echo.connectionStatus();
```

`onConnectionChange` receives every new status and no `{ previous, current }`: bind to a state with `if (status === 'connected')`, and keep the previous status in a variable when needed. It is not called on subscribe; check `Echo.connectionStatus()` once for the current state. Raw Ably events (`previous`, `current`, `reason`): `Echo.connector.ably.connection.on(cb)`. Offline banners keyed on `failed || disconnected` also need `reconnecting`. `channel.subscription` becomes `channel.channel` (the Ably channel); members come from `here`, `joining`, `leaving`.

**Leaving channels** (`leaveChannel\(`, `['"]private-`, `['"]presence-`). `leaveChannel('private-orders.1')` and bare names throw `Error leaving ..., name should be prefixed with either "public:", "private:" or "presence:"`. Use `Echo.leaveChannel('orders.1', 'private')`, `Echo.leaveChannel(channel.name)`, or `Echo.leave('orders.1')`. Direct comparisons of `channel.name` use the Ably form (`private:orders.1`). `Echo.connectorChannelName('orders.1', 'private')` helps during a phased migration. Names in `routes/channels.php` do not change. Background: [Channel names on Ably](https://github.com/ably-forks/laravel-echo/blob/2.x/packages/laravel-echo/README.md#channel-names-on-ably).

**Errors** (`\.error\(`, `subscription_error`, `pusher:error`, `error\.status`, `error\.type`). `channel.error(cb)` keeps its name, but the payload is an Ably `ErrorInfo` (`{ code, statusCode, message }`) or a state change whose `.reason` is the `ErrorInfo`:

```js
channel.error((e) => { const err = e?.reason ?? e; if (err?.statusCode === 403) { /* denied */ } });
```

`pusher:subscription_error` becomes `.error()`; Pusher 4000-range codes become Ably codes. 40300 and statusCode 403 mean the server denied the channel; 40142 (token expired) and 40160 (capability) are handled by Echo; 40102 during a login or user switch is expected. `.error()` is per channel; connection errors come through `onConnectionChange` or `connector.ably.connection.on('failed', ...)`.

**Authorizer** (`authorizer`, `channelAuthorization`, `/api/broadcasting/auth`). A custom `authorizer` is ignored without any message and Echo falls back to `/broadcasting/auth`. Rewrite to `requestTokenFn` (shown to the user as a diff, then confirmed):

```js
requestTokenFn: async (channelName, existingToken) => {
    const res = await axios.post('/api/broadcasting/auth', { channel_name: channelName, token: existingToken });
    return res.data; // { token, info? }; no try/catch, Echo handles errors
},
```

`channelName` is `null` for the connection token and `private:x` or `presence:x` for a channel. The server must answer `{ token, info? }`; a Pusher-shaped `{auth, channel_data}` response fails. A custom PHP auth controller that built `{auth: ...}` calls `Broadcast::auth($request)` instead. For a cross-origin SPA with cookie sessions, use `withCredentials` inside `requestTokenFn`. See [`requestTokenFn`](https://github.com/ably-forks/laravel-echo/blob/2.x/UPDATING.md#requesttokenfn) and [Sanctum](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/laravel-echo/README.md#authorizing-channels-with-your-own-request-sanctum).

**Socket id** (`socketId\(`, `X-Socket-I[dD]`, `toOthers`, `fetch\(`, `axios\.create\(`, `from ['"]ky['"]`). The id has a new opaque format, so never parse it. Echo's interceptors cover axios (the global `window.axios`), jQuery, Vue Resource and Turbo. Native `fetch`, ky, and privately imported axios instances need the header by hand, shown as a diff: `+ headers: { 'X-Socket-Id': Echo.socketId() }` (read `Echo.socketId()`, never `connector.pusher...socket_id`). Livewire sets its own header from `Echo.socketId()`. Requests fired before the connection is up carry no header, so `toOthers()` excludes nothing for them. Remove code that tests for a `null` guest client id. (The `fetch` recipe is pending upstream docs.)

**Whispers** (`\.whisper\(`, `listenForWhisper`). Same API, nothing to enable in a dashboard. Private and presence channels allow them by default; public channels never do (they are subscribe-only), so a whisper on `Echo.channel()` fails. A channel callback that returns `['ably-capability' => ['subscribe', 'history']]` forbids whispers. `whisper(name, data, cb)` takes an optional callback. Sender does not receive its own whisper. Debounce keystroke whispers; Ably rate limits differ from Pusher's and are [unverified](gotchas.md#unverified).

**Presence** (`\.here\(`, `\.joining\(`, `\.leaving\(`, `user_info`). Member data is the array the `Broadcast::channel` callback returns; a callback that returns `true` or a model yields `undefined` member data, and there is no separate `user_id`, so put the id in the array. Presence is per connection: `here()` fires on every change with the full list, `joining()` and `leaving()` fire per connection and for your own client, so one user with two tabs appears twice. Replace the member list instead of pushing into it, compare ids to skip yourself, and de-duplicate by member id. Details and the per-user recipe: [Unchanged from 1.1](https://github.com/ably-forks/laravel-echo/blob/2.x/UPDATING.md#unchanged-from-11). Per-user semantics are an open upstream issue; flag presence code in the report.

**Notifications and listeners.** `.notification(cb)`, `listen`, `listenToAll`, `stopListening` keep their API (event-name formatting and the leading dot for `broadcastAs` are unchanged). Callbacks get an extra metadata argument; one-argument callbacks are unaffected. `.notification()` has not been run end to end: include it in the smoke test.

**Encrypted channels** (`encryptedPrivate\(`, `private-encrypted-`, `echo-encrypted-private`). `Echo.encryptedPrivate()` throws `Encrypted private channels are not supported with the Ably broadcaster`. Change nothing; the decision (drop, encrypt payload yourself, keep on Pusher) is the user's ([gotchas.md](gotchas.md#encrypted-private-channels)).

**User authentication** (`signin`, `pusher.user`, `userAuthentication`, watchlist). No Ably counterpart; flag. A user-targeted event becomes a private channel such as `App.Models.User.{id}` with `.notification()`.

**Logging.** `Pusher.logToConsole` becomes the Ably `logLevel` option (`new Echo({ logLevel: 4 })`); default browser builds strip most logs below error level.

**TypeScript** (`interface Window`, `Echo<`, `Pusher: typeof Pusher`). Declare `window.Echo` as `Echo<'ably'>` (or plain `Echo`) imported from `@ably/laravel-echo`, and drop `Pusher` from the `Window` type; `Echo<'reverb'>` makes `new Echo({})` a compile error. A typed `connector.pusher` use fails at compile time, which finds the connection-access sites. `socketId()` is `string | undefined`, `whisper` takes an object. Echo ships no `Window` augmentation. Hook packages augment a global `Events` interface that apps extend.

**Tests.** Mocks of `laravel-echo` (`vi.mock`, jest) move to `@ably/laravel-echo`: `rg -n "laravel-echo" tests resources/js`.

## SSR

Inertia apps with SSR (the starter-kit default) create Echo in the browser only: guard `configureEcho` and any module-level `new Echo` with `typeof window !== 'undefined'`, keep Echo out of `ssr.*` entries, render hook components after mount, and never call `echo()` on the server (it would open a connection from the server). Adapter specifics: [React](https://github.com/ably-forks/laravel-echo/blob/2.x/packages/react/README.md#server-side-rendering), [Vue](https://github.com/ably-forks/laravel-echo/blob/2.x/packages/vue/README.md#server-side-rendering), [Svelte](https://github.com/ably-forks/laravel-echo/blob/2.x/packages/svelte/README.md#server-side-rendering). Verify with the SSR build ([verification.md](verification.md#after-run)).

## Client checklist

- [ ] Packages swapped per the table; no stray upstream `laravel-echo` or `@laravel/echo-*`
- [ ] Echo init replaced; Pusher-only options, `window.Pusher` and their env lines gone
- [ ] `authorizer` / `channelAuthorization` rewritten, or reported
- [ ] Connection access, `leaveChannel`, error handlers, socket-id code, whisper and presence code reviewed
- [ ] SSR guarded where the app server-renders
- [ ] Client grep set from [detection.md](detection.md#client-stack) returns only listed leftovers
