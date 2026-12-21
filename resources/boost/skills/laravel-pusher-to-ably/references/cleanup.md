# Cleanup

Contents: [Gate](#gate) | [Composer packages](#composer-packages) | [Env and config](#env-and-config) | [Processes and infrastructure](#processes-and-infrastructure) | [Keep](#keep)

## Gate

Start only when verification passed and the user confirms that the staged rollout no longer needs the old broadcaster ([verification.md](verification.md#rollout-and-rollback)). Rollback needs the old packages and credentials, so cleanup is a separate, later commit. Every item is proposed with its evidence and waits for a yes; the answer is recorded as `removed`, `kept` or `later`. Tracked files go with `git rm`; commit `composer.lock` changes separately.

## Composer packages

Run `composer show` and `composer why <package>` first; remove nothing that another package still needs.

| Package | Detect | Remove when | Keep when |
| --- | --- | --- | --- |
| `laravel/reverb` | `composer show laravel/reverb`; `rg "Laravel\\\\Reverb"` | No `Laravel\Reverb\` references, no Pulse Reverb cards or recorders ([ecosystem.md](ecosystem.md#packages-around-broadcasting)), no Reverb process left | Pulse cards use it, listeners use `Laravel\Reverb\Events\*`, or a phased rollout still runs Reverb |
| `pusher/pusher-php-server` | `composer why pusher/pusher-php-server` | `composer why` shows only the root requirement or only `laravel/reverb`, and `rg "Pusher\\\\Pusher"` finds nothing | Other code or packages use it (`beyondcode/laravel-websockets`) |
| `ably/ably-php` | `composer show ably/ably-php` | 2.x: required, already handled in [server.md](server.md#composer). 1.x: optional when nothing uses `Ably\AblyRest` | `Ably\AblyRest` is used directly on a non-MAU account |
| `beyondcode/laravel-websockets` | `composer show`; `config/websockets.php`; `websockets:serve` | After cutover | Anything still imports it |
| `pusher/pusher-push-notifications`, `laravel-notification-channels/pusher-push-notifications` | `composer show 'pusher/*'`; `rg PusherPushNotifications` | Never as part of a Channels migration | Beams is a separate Pusher product; flag only |

Order: `laravel/reverb` first (it requires `pusher/pusher-php-server`), then re-check `composer why pusher/pusher-php-server`, then remove that. The framework only suggests these packages, so removal does not break it.

## Env and config

| Item | Action |
| --- | --- |
| `PUSHER_*`, `REVERB_*`, `VITE_PUSHER_*`, `VITE_REVERB_*`, `MIX_PUSHER_*` | Remove from `.env.example`, CI config, `compose.yaml`, deploy scripts; tell the user to remove them from real environments. Rebuild assets afterwards (Vite bakes `VITE_*` in) |
| `ABLY_PUBLIC_KEY`, `VITE_ABLY_PUBLIC_KEY`, `ABLY_MAU_ACCOUNT` | Remove (unused by 2.x) |
| `config/reverb.php`, `config/websockets.php` | Delete after the package is removed; harmless if left |
| `pusher` and `reverb` blocks in `config/broadcasting.php` | Harmless to keep: drivers resolve lazily. Remove only when nothing calls `Broadcast::connection('pusher')`, no event's `broadcastConnections()` returns them, and the default points at `ably` |
| `phpunit.xml` | `BROADCAST_CONNECTION=null` stays |
| Vite config entries for `pusher-js` and `laravel-echo` | Remove |

Never open real `.env` files; propose `.env.example` and `config/` diffs and list what the user removes by hand.

## Processes and infrastructure

| Item | Detect | Action |
| --- | --- | --- |
| Reverb server | `reverb:start` in Procfile, supervisor, systemd, Forge daemon, Dockerfile, compose | Propose removal of the program |
| `reverb:restart` in deploy scripts | `rg reverb:restart` | Remove; keep `queue:restart` or Horizon terminate |
| Supervisor `minfds=10000` for Reverb | supervisor block | Optional revert |
| Nginx proxy to Reverb | `proxy_pass` to the Reverb port, `location /app`, `/apps` | Remove those locations |
| Soketi service in Sail or compose | `soketi:` service; `PUSHER_PORT`, `PUSHER_METRICS_PORT` | Remove the service and variables |
| Redis scaling for Reverb | `REVERB_SCALING_ENABLED` | Drop; Redis may still serve queues and cache |
| Forge Reverb, Laravel Cloud WebSocket cluster, Pusher dashboard (webhooks, client events), Ably "Pusher protocol support" | dashboards | Manual checklist. Disable "Pusher protocol support" only after every old client (cached bundles, mobile) has moved |

## Keep

- Pusher Beams packages and anything that is push notifications, not Channels.
- Any package that `composer why` shows is required by another.
- `pusher-js` while other code uses it.
- Old broadcaster credentials in secret stores until verification passed and rollback is no longer wanted.
- Queue workers: `ShouldBroadcast` events still need them.
