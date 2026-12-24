# Client steps

Contents: [Order and packages](#order-and-packages) | [Echo init](#echo-init) | [Options](#options) | [Endpoint](#endpoint) | [Framework adapters](#framework-adapters) | [CDN script tags](#cdn-script-tags) | [pusher-js](#pusher-js) | [Env variables](#env-variables) | [App code changes](#app-code-changes) | [SSR](#ssr) | [Client checklist](#client-checklist)

Target versions: [server.md](server.md#facts-that-change). Released docs: [Migrating from Pusher or Reverb](https://github.com/ably-forks/laravel-echo/blob/2.x/UPDATING.md#migrating-from-pusher-or-reverb), [Echo options](https://github.com/ably-forks/laravel-echo/blob/2.x/UPDATING.md#echo-options-in-200), [Pusher-only options](https://github.com/ably-forks/laravel-echo/blob/2.x/UPDATING.md#pusher-only-options).

## Order and packages

The server step comes first: Echo for Ably fails against a Pusher-protocol auth response (`{"auth": "key:signature"}`). Server and client ship in one release.

Client and adapter targets (names and version ranges) are in [server.md](server.md#facts-that-change). Use the package manager that owns the lockfile (npm, pnpm, yarn, bun). Do not keep `laravel-echo` and `@ably/laravel-echo` together: two `window.Echo` globals mean double connections. Leave the `ably` package and a global `Ably` out: Echo 2 reads neither, so remove `import * as Ably from 'ably'; window.Ably = Ably` and the `ably` dependency from a 1.0-style setup. After the swap, `npm ls laravel-echo` shows no upstream copy outside an alias or a user-kept dependency. Check `npm ls @ably/laravel-echo` too: a 1.x copy is a client upgrade, not a migration ([1.x to 2.0.0](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/UPDATING.md#1x--200)); the server must be on 2.x first.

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
| `authEndpoint`, `auth.headers`, `csrfToken`, `bearerToken`, `namespace` | Keep unchanged (the first four are ignored once `requestTokenFn` or `client` is set) |
| `auth: { params }` | Echo 2.0.0 drops `auth.params` silently and never sends it. Move static values into `auth.headers`; for per-request or body values use `requestTokenFn` and send them in its own request body. Flag every hit in the report |
| `channelAuthorization: { endpoint, headers, customHandler }` | `endpoint` to `authEndpoint`, `headers` to `auth.headers`, `customHandler` to `requestTokenFn` (signature differs, see [Authorizer](#app-code-changes)); mapped `headers` and `authEndpoint` are not applied once `requestTokenFn` is set |
| `authorizer` | `requestTokenFn` ([below](#app-code-changes)) |
| `userAuthentication` | No equivalent; flag ([ecosystem.md](ecosystem.md#what-does-not-carry-over)) |
| `key: import.meta.env.VITE_ABLY_PUBLIC_KEY`, `wsHost: 'realtime-pusher.ably.io'` (built-in driver) | Drop; the native connector needs neither |

## Options

Keep these Echo options: `authEndpoint` (default `/broadcasting/auth`), `auth.headers`, `csrfToken`, `bearerToken`, `namespace` (default `App.Events`, `false` for none), `withoutInterceptors`, `requestTokenFn`, `endpoint`, `client`, `token`, `httpRequestTimeout`, `autoConnect`. Any other option goes to Ably as a client option (`logLevel`, `echoMessages`, `disconnectedRetryTimeout`, ...). Echo sets `echoMessages: false`; a user value overrides, and `true` makes the sender receive its own messages and whispers. Never set Ably auth options (`authUrl`, `authCallback`, `key`): Echo gets tokens from the Laravel server, and a Pusher `key` is parsed as an Ably key and fails with 40400. `environment`, `realtimeHost` and `restHost` still map to `endpoint` with a console warning. Full table: [Echo options in 2.0.0](https://github.com/ably-forks/laravel-echo/blob/2.x/UPDATING.md#echo-options-in-200).

### Endpoint

Set `endpoint` only for a custom domain, dedicated cluster or sandbox (`nonprod:<name>`). Echo reads no env variable itself:

```js
window.Echo = new Echo({ endpoint: import.meta.env.VITE_ABLY_ENDPOINT }); // undefined or empty keeps the default
```

The server must use the same endpoint ([server.md](server.md#ably-connection)).

## Framework adapters

Same function and hook names; only the import path changes (`configureEcho`, `useEcho`, `useEchoPublic`, `useEchoPresence`, `useEchoNotification`, `useEchoModel`, `useChannel`, `usePublicChannel`, `usePresenceChannel`, `useConnectionStatus`, `useSocketId`, `echo()`, `echoIsConfigured()`).

```ts
// before: import { configureEcho } from '@laravel/echo-react';  configureEcho({ broadcaster: 'reverb' });
import { configureEcho } from '@ably/laravel-echo-react'; // or -vue, -svelte
configureEcho({});  // { broadcaster: 'ably' } is identical
```

- Replace every `@laravel/echo-(react|vue|svelte)` import, including tests and the SSR entry (`resources/js/ssr.*`): `rg -n "@laravel/echo-(react|vue|svelte)" resources tests`.
- Keep `authEndpoint`, `auth.headers`, `csrfToken`, `bearerToken` (ignored once `requestTokenFn` or `client` is set); drop the Pusher-only set. No `VITE_*` variable is needed.
- Hook return shapes: `useEcho*` and `useChannel` return `{ leaveChannel, leave, channel }` (plus `listen` and `stopListening` on the listening hooks), and `channel` is a function. In React it returns `null` before mount, so call `.here()` or `.joining()` in an effect or after mount. `useConnectionStatus` returns a plain value in React, a `Ref` in Vue and a getter function in Svelte; `useSocketId` follows the same shapes. Peer ranges of the adapters: [server.md](server.md#facts-that-change).
- The adapters do not import `pusher-js`. Laravel 12 and 13 apps installed with `--ably` already have `configureEcho({ broadcaster: 'ably' })` from `@laravel/echo-*`; that is the Pusher-adapter shape, so replace the import.
- The Svelte starter kit is not handled by `install:broadcasting`: it leaves an `echo.js` that nothing imports. Add `configureEcho` to `resources/js/app.ts` by hand; leave or delete the orphan file after asking.
- An npm alias (mapping `@laravel/echo-vue` to the Vue adapter target) is untested against the published packages; rewrite imports instead.
- Starter-kit steps: [React](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/react/README.md#laravel-starter-kits-inertia), [Vue](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/vue/README.md#laravel-starter-kits-inertia), [Svelte](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/svelte/README.md#laravel-starter-kits-inertia).
- Hooks leave a channel by name and visibility, and keep always-on hooks in the app layout (the kits redirect to `/` on logout, which unmounts them). Logout without a page reload needs `window.Echo.connect()` after the logout request when no hooks are used, with `token`, `bearerToken` and any `Authorization` header in `auth.headers` cleared first, and never while channel hooks are mounted; mention it in the report when the app has an in-page logout.
- On React Native or Expo the react package has a `react-native` export condition that was not checked; ask before migrating such an app.

## CDN script tags

Replace the Pusher and old Echo tags. Pin an exact version (the CDN pin in [server.md](server.md#facts-that-change); the snippet's `@2.0.0` is that version); SRI `integrity` needs an exact version too:

```html
<script src="https://cdn.jsdelivr.net/npm/@ably/laravel-echo@2.0.0/dist/echo.iife.js"></script>
<script>window.Echo = new Echo({});</script>
```

Remove `pusher.min.js` and any `ably.min.js`; the build includes `@ably/pubsub-device`. Adapters have their own IIFE builds, loaded after the core build and the framework. Globals: `Echo`, `EchoReact`, `EchoVue`, `EchoSvelte`. With an adapter IIFE do not assign `window.Echo = new Echo()` (the adapter reads the global `Echo` as the class); call `EchoReact.configureEcho({})` (or `EchoVue`, `EchoSvelte`) after the adapter script. The Svelte IIFE does not support the runes (they throw `effect_orphan` in compiled components): use the ESM build. See the adapter READMEs ([React](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/react/README.md#script-tag-iife), [Vue](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/vue/README.md#script-tag-iife), [Svelte](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/svelte/README.md#script-tag-iife)). Allow the CDN host in a CSP `script-src` or self-host the file. More: [Script tag (IIFE)](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/laravel-echo/README.md#script-tag-iife).

## pusher-js

Check `rg -n -e "pusher-js" -e "new Pusher\(" -e "window\.Pusher" resources app package.json`. Keep `pusher-js` when the app uses it directly (Beams, `new Pusher(...)`, a second Echo for a separate service); list those files for the user. It is an optional peer of `@ably/laravel-echo`, so leaving it costs only weight. With `skipLibCheck: false` in `tsconfig.json`, keep `pusher-js` (its types are referenced) and add `@types/node` with `"node"` in `compilerOptions.types`; run `tsc` before removing it. Remove `optimizeDeps` and `resolve.alias` entries for `pusher-js` or `laravel-echo` in Vite config. Standalone `pusher-js` clients cannot be repointed at Ably: port each one ([ecosystem.md](ecosystem.md#direct-pusher-usage-in-javascript)).

## Env variables

The env lines that fed removed options go at cleanup ([cleanup.md](cleanup.md#env-and-config)); remove them from `ImportMetaEnv` typings in `env.d.ts` with the code change. Add no `VITE_ABLY_*` variable except the app-defined `VITE_ABLY_ENDPOINT` for a custom endpoint; it is an allowed leftover, and every other `VITE_ABLY_*` hit is a built-in-driver leftover. Never derive a `VITE_*` or `MIX_*` variable from `ABLY_KEY`. Tell the user to drop the same keys in every real environment; Vite bakes `VITE_*` values into the bundle, so rebuild after any change.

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

`onConnectionChange` receives every new status and no `{ previous, current }`: bind to a state with `if (status === 'connected')`, and keep the previous status in a variable when needed. It can fire twice with the same status when only the socket id changes: de-duplicate if the callback has side effects. It is not called on subscribe; check `Echo.connectionStatus()` once for the current state. Inside a raw `connection.on` listener read the status from the event, not from `connectionStatus()`, which can still show `failed` during a 40102 switch. Raw Ably events (`previous`, `current`, `reason`): `Echo.connector.ably.connection.on(cb)`. Offline banners keyed on `failed || disconnected` also need `reconnecting`. `channel.subscription` becomes `channel.channel` (the Ably channel); members come from `here`, `joining`, `leaving`.

**Leaving channels** (`leaveChannel\(`, `['"]private-`, `['"]presence-`). `leaveChannel('private-orders.1')` and bare names throw `Error leaving ..., name should be prefixed with either "public:", "private:" or "presence:"`. Use `Echo.leaveChannel('orders.1', 'private')`, `Echo.leaveChannel(channel.name)`, or `Echo.leave('orders.1')`. Direct comparisons of `channel.name` use the Ably form (`private:orders.1`). `Echo.connectorChannelName('orders.1', 'private')` helps during a phased migration. Names in `routes/channels.php` do not change. Background: [Channel names on Ably](https://github.com/ably-forks/laravel-echo/blob/2.x/packages/laravel-echo/README.md#channel-names-on-ably).

**Errors** (`\.error\(`, `subscription_error`, `pusher:error`, `error\.status`, `error\.type`). `channel.error(cb)` keeps its name, but the payload is an Ably `ErrorInfo` (`{ code, statusCode, message }`) or a state change whose `.reason` is the `ErrorInfo`:

```js
channel.error((e) => { const err = e?.reason ?? e; if (err?.statusCode === 403) { /* denied */ } });
```

`pusher:subscription_error` becomes `.error()`; Pusher 4000-range codes become Ably codes. 40300 and statusCode 403 mean the server denied the channel. Token expiry (40142) is renewed by ably-js through Echo's auth callback, not by an Echo 40142 handler; Echo re-authorizes a channel after 40160 (capability); during an Echo-started login or user switch the first 40102 per channel is not passed to `error()`, any other 40102 is. `.error()` is per channel; connection errors come through `onConnectionChange` or `connector.ably.connection.on('failed', ...)`.

**Authorizer** (`authorizer`, `channelAuthorization`, `/api/broadcasting/auth`). A custom `authorizer` is ignored without any message and Echo falls back to `/broadcasting/auth`. Rewrite to `requestTokenFn` (shown to the user as a diff, then confirmed):

```js
requestTokenFn: async (channelName, existingToken) => {
    const res = await axios.post('/api/broadcasting/auth', { channel_name: channelName, token: existingToken });
    return res.data; // { token, info? }; no try/catch, Echo handles errors
},
```

`requestTokenFn` replaces the request to `authEndpoint`: `authEndpoint`, `auth.headers`, `csrfToken` and `bearerToken` are then ignored. Put the Bearer token or CSRF header (or `withCredentials`) into the function's own request and drop those options from the init block. A Pusher `customHandler({ socketId, channelName }, cb)` becomes this function: it takes two positional arguments and no `socketId`, returns a promise of `{ token, info? }` and never calls a callback; map the old `{auth, channel_data}` handling to the server's Ably token response, and apply the old `headers` and `endpoint` in the request it sends.

`channelName` is `null` for the connection token and `private:x` or `presence:x` for a channel (Ably names, not `private-x`). The server must answer `{ token, info? }`; a Pusher-shaped `{auth, channel_data}` response fails. A custom PHP auth controller that built `{auth: ...}` calls `Broadcast::auth($request)` instead. For a cross-origin SPA with cookie sessions, use `withCredentials` inside `requestTokenFn`. See [`requestTokenFn`](https://github.com/ably-forks/laravel-echo/blob/2.x/UPDATING.md#requesttokenfn) and [Sanctum](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/laravel-echo/README.md#authorizing-channels-with-your-own-request-sanctum).

**Socket id** (`socketId\(`, `X-Socket-I[dD]`, `toOthers`, `fetch\(`, `axios\.create\(`, `from ['"]ky['"]`). The id has a new opaque format, so never parse it. Echo's interceptors cover axios (the global `window.axios`), jQuery, Vue Resource and Turbo. Native `fetch`, ky, and privately imported axios instances need the header by hand, shown as a diff (read `Echo.socketId()`, never `connector.pusher...socket_id`):

```js
const socketId = Echo.socketId(); // undefined until connected
+ headers: { ...(socketId ? { 'X-Socket-Id': socketId } : {}) },
```

Never pass `Echo.socketId()` unguarded to `fetch` or `Headers`: `undefined` becomes the string `undefined`, which the server rejects with 40000. Requests fired before the connection is up carry no header, so `toOthers()` excludes nothing for them. Livewire is said to send its own header from `Echo.socketId()` (unverified, see [gotchas.md](gotchas.md#unverified)). Remove code that tests for a `null` guest client id.

**Inertia 3** (starter kits) does not use axios, so Echo adds no header to Inertia visits or forms and `toOthers()` excludes nothing. Inertia releases with `socketId` support are listed in [server.md](server.md#facts-that-change); older ones send no `X-Socket-Id`, so upgrade Inertia or flag it (upgrade Inertia 3.8 to 3.10 first). Register once in the app entry, inside the `typeof window !== 'undefined'` guard: `import { socketId } from '@inertiajs/react'` (or `/vue3`, `/svelte`), `import { echo } from '@ably/laravel-echo-react'` (or `-vue`, `-svelte`), then `socketId.resolveUsing(() => echo().socketId());`. Check it in the smoke test ([verification.md](verification.md#browser-smoke-test)). (pending upstream docs: the recipe and the version fact are in Echo PR 120, not in released docs.)

**Whispers** (`\.whisper\(`, `listenForWhisper`). Same API, nothing to enable in a dashboard. Private and presence channels allow them by default; public channels never do (they are subscribe-only), so a whisper on `Echo.channel()` fails. A channel callback that returns `['ably-capability' => ['subscribe', 'history']]` forbids whispers: they need `publish` on both private and presence channels, and a presence channel also needs `presence` to enter and `subscribe` to receive. `whisper(name, data, cb)` takes an optional callback. With the default `echoMessages: false` the sender does not receive its own whisper; `echoMessages: true` changes that. Debounce keystroke whispers; Ably rate limits differ from Pusher's and are [unverified](gotchas.md#unverified).

**Presence** (`\.here\(`, `\.joining\(`, `\.leaving\(`, `user_info`). Member data is the array the `Broadcast::channel` callback returns; a callback that returns `true` or a model yields `undefined` member data, and there is no separate `user_id`, so put the id in the array. Presence is per connection: `here()` fires on every change with the full list, `joining()` and `leaving()` fire per connection and for your own client, so one user with two tabs appears twice; `joining()` also fires when a member updates their data. `here(cb)` receives `(members, err)`; the second argument of `joining()` and `leaving()` carries `clientId` and `connectionId`, so use `metaData.clientId` to skip your own connections. Replace the member list instead of pushing into it, compare ids to skip yourself, and de-duplicate by member id. Details and the per-user recipe: [Unchanged from 1.1](https://github.com/ably-forks/laravel-echo/blob/2.x/UPDATING.md#unchanged-from-11). Per-user semantics are an open upstream issue; flag presence code in the report.

**Notifications and listeners.** `.notification(cb)`, `listen`, `listenToAll`, `stopListening` keep their API (event-name formatting and the leading dot for `broadcastAs` are unchanged). Callbacks get an extra metadata argument; one-argument callbacks are unaffected. `.notification()` has not been run end to end: include it in the smoke test.

**Encrypted channels** (`encryptedPrivate\(`, `private-encrypted-`, `echo-encrypted-private`). `Echo.encryptedPrivate()` throws `Encrypted private channels are not supported with the Ably broadcaster`. Change nothing; the decision (drop, encrypt payload yourself, keep on Pusher) is the user's ([gotchas.md](gotchas.md#encrypted-private-channels)).

**User authentication** (`signin`, `pusher.user`, `userAuthentication`, watchlist). No Ably counterpart; flag. A user-targeted event becomes a private channel such as `App.Models.User.{id}` with `.notification()`.

**Logging.** `Pusher.logToConsole` becomes the Ably `logLevel` option (`new Echo({ logLevel: 4 })`); `logLevel` and `logHandler` pass through to the Ably client, and the verbosity numbers are Ably's (unverified here).

**TypeScript** (`interface Window`, `Echo<`, `Pusher: typeof Pusher`). Declare `window.Echo` as `Echo<'ably'>` (or plain `Echo`) imported from `@ably/laravel-echo`, and drop `Pusher` from the `Window` type. A `Window` typed `Echo<'reverb'>` may no longer accept `new Echo({})` (inferred `Echo<'ably'>`): retype it as `Echo<'ably'>` or `Echo` (not compiled here, so confirm with `tsc`). A typed `connector.pusher` use fails at compile time, which finds the connection-access sites. `socketId()` is `string | undefined`, `whisper` takes an object. Echo ships no `Window` augmentation. Hook packages augment a global `Events` interface that apps extend.

**Tests.** Mocks of `laravel-echo` (`vi.mock`, jest) move to `@ably/laravel-echo`: `rg -n "laravel-echo" tests resources/js`. `window.Pusher` stubs are not needed with `broadcaster: 'ably'`; delete them. Mocks of `Echo.connector.pusher` break. `new Echo({})` opens a real connection, so in unit tests mock `@ably/laravel-echo`, or pass `broadcaster: 'null'` or your own `client`.

## SSR

Inertia apps with SSR (the starter-kit default) create Echo in the browser only. The app entry is also the SSR entry, so guard `configureEcho` and any module-level `new Echo` with `typeof window !== 'undefined'`. Render components that read `useConnectionStatus` or `useSocketId` inside Inertia's `WhenMounted` (minimum Inertia and React versions: [server.md](server.md#facts-that-change)) or a `ClientOnly` wrapper on React 18; `useEcho` in a page subscribes in an effect and needs neither. To skip SSR for some routes or the app use `Inertia::withoutSsr([...])`, `$withoutSsr` or `ssr.enabled=false` (`ssr.throw_on_error` makes a failed render throw). Never call `echo()` on the server (it would open a connection from the server). Adapter specifics: [React](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/react/README.md#server-side-rendering), [Vue](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/vue/README.md#server-side-rendering), [Svelte](https://github.com/ably-forks/laravel-echo/blob/ably-echo-2.0.0/packages/svelte/README.md#server-side-rendering). Verify with the SSR build ([verification.md](verification.md#after-run)).

## Client checklist

- [ ] Packages swapped per the table; no stray upstream `laravel-echo` or `@laravel/echo-*`
- [ ] Echo init replaced; Pusher-only options and window.Pusher gone (their env lines stay until the cleanup gate)
- [ ] `authorizer` / `channelAuthorization` rewritten, or reported
- [ ] Connection access, `leaveChannel`, error handlers, socket-id code, whisper and presence code reviewed
- [ ] SSR guarded where the app server-renders
- [ ] Client grep set from [detection.md](detection.md#client-stack) returns only listed leftovers
