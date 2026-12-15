
![Ably Laravel Broadcaster Header](/images/Laravel-broadcaster-SDK-github.png)

[![Latest Stable Version](https://poser.pugx.org/ably/laravel-broadcaster/v/stable)](https://packagist.org/packages/ably/laravel-broadcaster)
[![Total Downloads](https://poser.pugx.org/ably/laravel-broadcaster/downloads)](https://packagist.org/packages/ably/laravel-broadcaster)
[![License](https://poser.pugx.org/ably/laravel-broadcaster/license)](https://packagist.org/packages/ably/laravel-broadcaster)

# Ably Pub/Sub Laravel Broadcaster SDK 

_[Ably](https://ably.com) is the platform that powers synchronized digital experiences in realtime. Whether attending an event in a virtual venue, receiving realtime financial information, or monitoring live car performance data – consumers simply expect realtime digital experiences as standard. Ably provides a suite of APIs to build, extend, and deliver powerful digital experiences in realtime for more than 250 million devices across 80 countries each month. Organizations like Bloomberg, HubSpot, Verizon, and Hopin depend on Ably’s platform to offload the growing complexity of business-critical realtime data synchronization at global scale. For more information, see the [Ably documentation](https://ably.com/docs)._

This implements ably broadcaster as a independent service provider library for [Laravel](https://laravel.com/) using the [Ably Pub/Sub PHP SDK](https://github.com/ably/ably-pubsub-php) (`ably/pubsub-server`). This library works with the [ably-js](https://github.com/ably/ably-js) based [ably-laravel-echo](https://github.com/ably-forks/laravel-echo) client framework with enhanced features. This project is the successor to the [pusher-client based ably broadcaster](https://laravel.com/docs/9.x/broadcasting#client-ably).

## Features
- Native ably-js support.
- Low latency for client-events.
- Update channel permissions for each user.
- Update token expiry.
- Disable public channels.
- Fully compatible with Pusher and Reverb at the Laravel API level, see the [migrating section](#migrating-from-pusherpusher-compatible-broadcasters). After migration the client must be [`@ably/laravel-echo`](https://github.com/ably-forks/laravel-echo), not a Pusher-protocol client.

## Bug Fixes
- Fixes [broadcasting events to others](https://faqs.ably.com/why-isnt-the-broadcast-only-to-others-functionality-working-in-laravel-with-the-ably-broadcaster).
- Fixes intermittent presence leave issue for channel members.

## Requirements
1. PHP version >= 8.1
2. Laravel version >= 8.0
- On PHP 7.2 – 8.0 or Laravel 6 / 7, use `ably/laravel-broadcaster` 1.0.x, see [UPDATING.md](UPDATING.md#staying-on-10x).

## Installation

You can install the package via composer

```
composer require ably/laravel-broadcaster
```

> **Upgrading from 1.0.x?** See [UPDATING.md](UPDATING.md#10x--11).

## Setup

Update the `.env` file, set `BROADCAST_CONNECTION` as `ably` and specify `ABLY_KEY`.
```dotenv
BROADCAST_CONNECTION=ably # For laravel <= 10, set `BROADCAST_DRIVER` instead
ABLY_KEY=ROOT_API_KEY_COPIED_FROM_ABLY_WEB_DASHBOARD
```
> **Warning** - Do not expose **ABLY_KEY** to client code.

On an MAU-billed Ably account, also set `mau_account` (see [Configure advanced features](#configure-advanced-features) / [UPDATING.md](UPDATING.md#mau-billed-ably-accounts)).

On Laravel 10 and older, follow [Laravel 10 and older](#laravel-10-and-older) instead of the steps below.

### Laravel 11 or later

#### 1. Create `config/broadcasting.php` configuration file if it doesn't exists.
```bash
php artisan config:publish broadcasting
```
-  `config/broadcasting.php` contains `ably` config, where `ably/laravel-broadcaster` specific options (see [Configure advanced features](#configure-advanced-features)) can be configured.

#### 2. Register the `/broadcasting/auth` route if it's not registered. It's responsible for issuing auth tokens to given channels.

**Option A: use the installer.**

```bash
php artisan install:broadcasting
```

It also writes a Pusher-style client (`resources/js/echo.js`, `laravel-echo` and `pusher-js`). Installing `ably/laravel-broadcaster` overrides Laravel's built-in `ably` driver on the server, so you only need to replace the `pusher` client in `resources/js/echo.js` with `@ably/laravel-echo`, see [Using Laravel Echo on client-side](#using-laravel-echo-on-client-side).

**Option B: register it by hand.** Create `routes/channels.php`, then add this line to `->withRouting(...)` in `bootstrap/app.php`. The route is only registered if the file exists.

```php
channels: __DIR__.'/../routes/channels.php',
```

**Private and presence channels** also need an authorization callback in `routes/channels.php`, see the [Laravel docs](https://laravel.com/docs/broadcasting#defining-authorization-callbacks):

```php
Broadcast::channel('orders.{orderId}', fn ($user, int $orderId) => $user->id === \App\Models\Order::findOrNew($orderId)->user_id);
```

### Laravel 10 and older

- Uncomment `App\Providers\BroadcastServiceProvider::class` in the `providers` array of `config/app.php`. It registers `/broadcasting/auth` and loads `routes/channels.php`, where you add your channel authorization callbacks (see the example above).
<pre>
        App\Providers\AuthServiceProvider::class,
        <b>App\Providers\BroadcastServiceProvider::class,</b>
        App\Providers\EventServiceProvider::class,
</pre>

- If your `config/broadcasting.php` has no `ably` connection (skeletons before v8.4.3, or apps upgraded from Laravel 6 or 7), add it to the `connections` array. See the [Laravel docs](https://laravel.com/docs/broadcasting#configuration).

  ```php
  'ably' => [
      'driver' => 'ably',
      'key' => env('ABLY_KEY')
  ],
  ```

Finally, you are ready to install and configure [Ably Laravel Echo](https://github.com/ably-forks/laravel-echo), which will receive the broadcast events on the client-side.

<a id="built-in-ably-driver"></a>

> [!NOTE]
> Installing `ably/laravel-broadcaster` automatically overrides Laravel's built-in `ably` driver for every `driver => 'ably'` connection, so we should install `@ably/laravel-echo` at client side. See [Using Laravel Echo on client-side](#using-laravel-echo-on-client-side) for `@ably/laravel-echo` installation and usage. Check [UPDATING.md](UPDATING.md#laravel-built-in-ably-driver) for additional information.

## Using Laravel Echo on client-side

[Ably Laravel Echo](https://github.com/ably-forks/echo/) is a JavaScript library that makes it painless to subscribe to channels and listen for events broadcast by your server-side broadcasting driver. Ably is maintaining a fork of the official laravel-echo module which uses the official Ably device SDK, [`@ably/pubsub-device`](https://github.com/ably/ably-js), and brings it as its own dependency when you install it:
```
npm install @ably/laravel-echo@^1.1
```
`@ably/laravel-echo` >= 1.1 is required on MAU-billed Ably accounts and when `ABLY_MAU_ACCOUNT=true`; otherwise the 1.0.x setup keeps working. See [UPDATING.md](UPDATING.md#mau-billed-ably-accounts).

Once Echo is installed, you are ready to create a fresh Echo instance in your applications JavaScript. A great place to do this is at the bottom of the `resources/js/bootstrap.js` file that is included with the Laravel framework. By default, an example Echo configuration is already included in this file; however, the default configuration in the `bootstrap.js` file is intended for Pusher. You may copy the configuration below to transition your configuration to Ably.

```js
import Echo from '@ably/laravel-echo';

window.Echo = new Echo({
    broadcaster: 'ably',
});

window.Echo.connector.ably.connection.on(stateChange => {
    if (stateChange.current === 'connected') {
        console.log('connected to ably server');
    }
});

```
Please take a look at the [**Ably Laravel Echo Docs**](https://github.com/ably-forks/laravel-echo#readme) for more information related to configuring ably-specific client options and implementing additional features.

Once you have uncommented and adjusted the Echo configuration according to your needs, you may compile your application's assets:

```shell
npm run dev
```

## Configure advanced features

**1. Modify private/presence channel capability. Default: Full capability**
- Channel access control rights are granted for each individual user separately using `ably-capability`. It defines list of access claims as per [Channel Capabilities](https://ably.com/docs/auth/capabilities#capability-operations).

```php
  // file - routes/channels.php
  // User authentication is allowed for private/presence channel returning truthy values and denied for falsy values.
  
  // for private channel
  Broadcast::channel('channel1', function ($user) {
      return ['ably-capability' => ["subscribe", "history"]];
  });
  
  // for presence channel
  Broadcast::channel('channel2', function ($user) {
      return ['id' => $user->id, 'name' => $user->name, 'ably-capability' => ["subscribe", "presence"]];
  });
```

**2. Disable public channels. Default: false**
- Set `ABLY_DISABLE_PUBLIC_CHANNELS` as **true** in **.env** file.
```dotenv
    ABLY_DISABLE_PUBLIC_CHANNELS=true
```
- Update ably section under `config/broadcasting.php` with
```php
        'ably' => [
            'driver' => 'ably',
            'key' => env('ABLY_KEY'),
            'disable_public_channels' => env('ABLY_DISABLE_PUBLIC_CHANNELS', false)
        ],
```

**3. Update token expiry. Default: 28800 seconds (8 hrs)**
- Default expiry set to 8 hrs in order to reduce CPU workload for auth requests. You can update the same based on your requirement.
- Set `ABLY_TOKEN_EXPIRY` in **.env** file.
```dotenv
    ABLY_TOKEN_EXPIRY=43200
```
- Update ably section under `config/broadcasting.php` with
```php
        'ably' => [
            'driver' => 'ably',
            'key' => env('ABLY_KEY'),
            'token_expiry' => env('ABLY_TOKEN_EXPIRY', 28800)
        ],
```

**4. Use internet time for issued token expiry. Default: false**
- If this option is enabled, internet time in UTC format is fetched from the Ably service and cached every 6 hrs. 
- This option is useful when using laravel-broadcaster on a server where, for some reason, the server clock cannot be kept synchronized through normal means.
- Set `ABLY_SYNC_SERVER_TIME` as **true** in **.env** file.
```dotenv
    ABLY_SYNC_SERVER_TIME=true
```
- Update ably section under `config/broadcasting.php` with
```php
        'ably' => [
            'driver' => 'ably',
            'key' => env('ABLY_KEY'),
            'sync_server_time' => env('ABLY_SYNC_SERVER_TIME', false)
        ],
```

**5. Issue guest clientIds to unauthenticated users. Default: false**
- Required on Ably accounts with monthly-active-user (MAU) pricing, which reject connections without a clientId. Other accounts may enable it too, for example to give guests a stable per-session identity. Enabling it needs `@ably/laravel-echo` >= 1.1 (in-page login and logout). See [UPDATING.md](UPDATING.md#mau-billed-ably-accounts) before enabling it.
- Set `ABLY_MAU_ACCOUNT` as **true** in **.env** file. Optionally set `ABLY_GUEST_ID_PREFIX`.
```dotenv
    ABLY_MAU_ACCOUNT=true
```
- Update ably section under `config/broadcasting.php` with
```php
        'ably' => [
            'driver' => 'ably',
            'key' => env('ABLY_KEY'),
            // Give guests a random clientId instead of null (required on MAU-billed accounts). Default: false
            'mau_account' => env('ABLY_MAU_ACCOUNT', false),
            // Cosmetic prefix of guest clientIds, used only when mau_account is true. Default: 'guest:'
            'guest_id_prefix' => env('ABLY_GUEST_ID_PREFIX', 'guest:'),
        ],
```

**6. Connect through a custom domain, a dedicated cluster or the sandbox. Default: the `main` endpoint**
- Use the Ably `endpoint` client option to connect through a custom domain (CNAME) or a dedicated or regional cluster set up by Ably for your account, or to use the Ably sandbox in tests. See [Ably platform customization](https://ably.com/docs/platform-customization).
- Set `ABLY_ENDPOINT` in **.env** file. An unset or empty value uses the default `main` endpoint.
```dotenv
    # Only set this when Ably has given you a custom domain or cluster. Pick one:
    # A cluster routing policy id (placeholder, use the id Ably gave you)
    # ABLY_ENDPOINT=your-routing-policy-id
    # A custom domain, together with the fallback hosts Ably gives you
    # ABLY_ENDPOINT=realtime.example.com
    # The Ably sandbox
    # ABLY_ENDPOINT=nonprod:sandbox
    # Give the browser the same value, for Laravel Echo (see below)
    # VITE_ABLY_ENDPOINT="${ABLY_ENDPOINT}"
```
- Update ably section under `config/broadcasting.php` with
```php
        'ably' => [
            'driver' => 'ably',
            'key' => env('ABLY_KEY'),
            'endpoint' => env('ABLY_ENDPOINT'),
            // Only for a custom domain: the fallback hosts supplied by Ably
            // 'fallbackHosts' => ['a.example.com', 'b.example.com'],
        ],
```
- Other keys of the `ably` connection are passed through to the Ably client as client options. The legacy `environment`, `restHost` and `realtimeHost` options are ignored by the Ably PHP SDK this package uses, so use `endpoint` instead (see [UPDATING.md](UPDATING.md#requirements-and-client-options)).
- Use the same `endpoint` (and `fallbackHosts`, if any) on both sides: the server publishes to the endpoint in `config/broadcasting.php`, and the browser connects to the endpoint in the options of [Laravel Echo on the client side](#using-laravel-echo-on-client-side). If they differ, both can authenticate but reach different Ably endpoints, and messages published by the server may not reach the browser. Pass it to Echo from the `VITE_ABLY_ENDPOINT` variable above:
```js
window.Echo = new Echo({
    broadcaster: 'ably',
    endpoint: import.meta.env.VITE_ABLY_ENDPOINT, // unset or empty uses the default endpoint
    // Only for a custom domain: the same fallback hosts as on the server
    // fallbackHosts: ['a.example.com', 'b.example.com'],
});
```
- After changing `ABLY_ENDPOINT` or a `VITE_*` variable, rebuild the assets (`npm run build`, or restart `npm run dev`), as Vite inlines `VITE_*` values at build time, and run `php artisan config:clear` if your configuration is cached.
- Firewall and proxy rules must allow the domains of the endpoint in use, not only the defaults listed under [Network requirements](UPDATING.md#network-requirements).


<a name="migrate-pusher-to-ably"></a>
## Migrating from pusher/pusher-compatible broadcasters
The Ably Laravel broadcaster works with Laravel's broadcasting API, so you keep your channel authorization callbacks when you migrate from other broadcasters, such as [Pusher](https://laravel.com/docs/9.x/broadcasting#pusher-channels), [Ably with the Pusher adapter](https://laravel.com/docs/9.x/broadcasting#ably), and all [Pusher compatible open source broadcasters](https://laravel.com/docs/9.x/broadcasting#open-source-alternatives). Switch the client to `@ably/laravel-echo` (see [UPDATING.md](UPDATING.md#laravel-built-in-ably-driver)), then follow the steps below.

**1. Leaving a channel**

To leave channel on the client side, use [Ably Channel Namespaces](https://ably.com/docs/general/channel-rules-namespaces) conventions, instead of [Pusher Channel Conventions](https://pusher.com/docs/channels/using_channels/channels/#channel-types).

```js
 // public channel
Echo.channel('channel1'); // subscribe to a public channel
// use this 
Echo.leaveChannel("public:channel1"); // ably convention for leaving public channel
// instead of 
Echo.leaveChannel("channel1"); // pusher convention for leaving public channel

// private channel
Echo.private('channel2'); // subscribe to a private channel
// use this 
Echo.leaveChannel("private:channel2"); // ably convention for leaving private channel
// instead of 
Echo.leaveChannel("private-channel2"); // pusher convention for leaving private channel

// presence channel
Echo.join('channel3');  // subscribe to a presence channel
// use this
Echo.leaveChannel("presence:channel3"); // ably convention for leaving presence channel
// instead of 
Echo.leaveChannel("presence-channel3"); // pusher convention for leaving presence channel
```

**2. Error handling**
- Please note that the [Ably laravel-echo client](https://github.com/ably-forks/laravel-echo) emits [Ably specific error codes](https://github.com/ably/ably-common/blob/main/protocol/errors.json) instead of [Pusher error codes](https://pusher.com/docs/channels/library_auth_reference/pusher-websockets-protocol/#error-codes).
- Ably emitted errors are descriptive and easy to understand, so it's more effective to take a corrective action.
- Ably errors are provided as an [ErrorInfo object](https://ably.com/docs/api/realtime-sdk/types#error-info) with full error context.
- If you are interacting with pusher errors in your project, be sure to update your code accordingly.
i.e. update from [pusher error codes](https://pusher.com/docs/channels/library_auth_reference/pusher-websockets-protocol/#error-codes) to [ably error codes](https://github.com/ably/ably-common/blob/main/protocol/errors.json).

```js
    channel.error(error => {
        if (error && error.code === 40142) { // ably token expired
            console.error(error);
            // take corrective action on UI
        }
    })
```

## Addtional Documentation
- Current README covers basic ably broadcaster+echo configuration for setting up laravel app and getting it running.
- Please take a look at [Laravel Broadcasting Doc](https://laravel.com/docs/broadcasting) for more information on broadcasting and receiving events.

## Example 
- We have created a demo web-chat app using Ably Broadcaster+Echo based on laravel.
- Visit https://github.com/ably-labs/laravel-broadcast-app for detailed information.

<img src="https://github.com/ably-labs/laravel-broadcast-app/raw/main/docs/images/private_room.png" alt="Public room example">

</br>

## Testing
- To run tests use 

``` bash
composer test
```
- Integration tested using [ably sandbox](https://ably.com/docs/client-lib-development-guide/test-api).
- Integration tests available at [ably-laravel-echo](https://github.com/ably-forks/laravel-echo/tree/master/tests/ably) repository.


## Changelog
Please see [CHANGELOG](CHANGELOG.md) for more information what has changed recently.

## Contributing
1. Fork it
2. Create your feature branch (`git checkout -b my-new-feature`)
3. Commit your changes (`git commit -am 'Add some feature'`)
4. Ensure you have added suitable tests and the test suite is passing (run `vendor/bin/phpunit`)
4. Push to the branch (`git push origin my-new-feature`)
5. Create a new Pull Request

## Release Process
This library uses [semantic versioning](http://semver.org/). For each release, the following needs to be done:

1. Create a new branch for the release, named like `release/1.1.0` (where `1.1.0` is what you're releasing, being the new version). Critical fixes for 1.0.x go to the `1.0.x` branch.
2. Update the lib version in `src/AblyBroadcaster.php`.
3. Run [`github_changelog_generator`](https://github.com/github-changelog-generator/github-changelog-generator) to automate the update of the [CHANGELOG.md](CHANGELOG.md). This may require some manual intervention, both in terms of how the command is run and how the change log file is modified. Your mileage may vary:
  - The command you will need to run will look something like this: `github_changelog_generator -u ably -p laravel-broadcaster --since-tag v1.0.6 --output delta.md --token $GITHUB_TOKEN_WITH_REPO_ACCESS`. Generate token [here](https://github.com/settings/tokens/new?description=GitHub%20Changelog%20Generator%20token).
  - Using the command above, `--output delta.md` writes changes made after `--since-tag` to a new file.
  - The contents of that new file (`delta.md`) then need to be manually inserted at the top of the `CHANGELOG.md`, changing the "Unreleased" heading and linking with the current version numbers.
  - Also ensure that the "Full Changelog" link points to the new version tag instead of the `HEAD`.
4. Commit generated [CHANGELOG.md](./CHANGELOG.md) file.
5. Make a PR against `main`.
6. Once the PR is approved, merge it into `main`.
7. Add a tag and push it to origin - e.g.: `git tag v1.0.6 && git push origin v1.0.6`. For 1.1, publish `@ably/laravel-echo` 1.1 first (or together with this release).
8. Visit https://github.com/ably/laravel-broadcaster/tags and add release notes for the release including links to the changelog entry.
9. Visit https://packagist.org/packages/ably/laravel-broadcaster, log in to Packagist, and click the "Update" button.
10. Create the entry on the [Ably Changelog](https://changelog.ably.com/) (via [headwayapp](https://headwayapp.co/))
