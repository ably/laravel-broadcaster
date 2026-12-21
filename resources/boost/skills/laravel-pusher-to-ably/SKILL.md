---
name: laravel-pusher-to-ably
description: Migrates an existing Laravel app from a Pusher-protocol broadcaster to Ably with ably/laravel-broadcaster (server) and @ably/laravel-echo (client, plus the React, Vue or Svelte adapter). Use when (a) moving realtime off Pusher, Laravel Reverb or Soketi, (b) replacing Laravel's built-in Pusher-protocol `ably` driver, or (c) swapping an `@laravel/echo-react`, `-vue` or `-svelte` adapter for its Ably counterpart. Scope: existing apps that already broadcast; new broadcasting setups and Reverb upgrades belong elsewhere.
license: Apache-2.0
compatibility: Laravel 8 to 13 (PHP 8.1 or later; Laravel 8 needs exactly 8.1), Composer 2, Node.js 22 or later with npm, pnpm or yarn, and an ES2022-capable bundler (Vite, webpack 5, esbuild). Needs a git repository with a clean working tree. No Ably key and no network access to Ably are needed; registry lookups are optional.
metadata:
  author: ably
  version: "0.1.0"
  repository: https://github.com/ably/laravel-broadcaster
---

# Migrate a Laravel app from Pusher or Reverb to Ably

The app's PHP broadcasting API stays as it is: `routes/channels.php`, events, `toOthers()`, notifications, queues. The migration swaps the server driver, rewrites the Echo client, and finds every place that touches Pusher or Reverb directly.

Targets, versions, env keys and other facts that change live in [references/server.md](references/server.md#facts-that-change). Every other file points there.

## Hard rules

1. **Secrets.** Treat every `.env*` file except `.env.example` as off-limits: no read, grep, cat, diff or commit. Edit named keys in `.env.example` with placeholders (`ABLY_KEY=your-ably-api-key`). Real keys stay with the user: tell them where to set each one in every environment (local `.env`, CI secrets, host environment, compose or Kubernetes secrets). `ABLY_KEY` stays server-side: never in `VITE_*` or `MIX_*` variables, Blade, or client JS. Skip commands that print secrets (`config:show`, `env`, tinker dumps of the connection array, `git diff` of secret files).
2. **Clean tree on a branch.** Require an empty `git status --porcelain` and recommend a new branch. Git is the backup; make no `.bak` files.
3. **Hands off the installer.** On an app that already broadcasts, wire the auth route by hand ([server.md](references/server.md#auth-route)); `php artisan install:broadcasting` is for greenfield only, because it overwrites `BROADCAST_CONNECTION` on Laravel 12 and 13, installs `laravel-echo` and `pusher-js`, and may write a Pusher-style client.
4. **Ask before removal.** Show the diff or command, then wait for a yes before every `composer remove`, `npm uninstall`, file deletion (`git rm`), config block removal, env key removal and infra edit. A yes in the step 3 batch covers the removals that batch lists.
5. **Local only.** Work on the local checkout; deploys, `migrate`, production commands, queue operations, pushes and pull requests belong to the user. Dashboard and infra work goes to the manual checklist.
6. **Idempotent.** Detect the done state per step, skip it and report "already done" with evidence. A second run changes nothing.
7. **Flag unverified facts.** Where [gotchas.md](references/gotchas.md#unverified) lists a fact as unverified, tell the user it is unverified and ask; assert nothing.
8. **Automate the obvious, ask the important.** Apply mechanical edits as diffs. Ask only what step 3 triggers, in one batch.
9. **Finish with a report.** End every run with a summary and a manual checklist ([step 9](#9-report)).

## Proof and pacing

- **Evidence rule.** Every claim in your summary carries evidence: a command with its output line, or `file:line`. A check you did not run is reported as "not run", with the reason.
- **Proof budget.** One baseline run before the first edit (driver check, `route:list`, JS build) and one run of the same checks after the last edit. The full PHP test suite runs once, at the end. Single-command checks that finish a step are fine; loops are not. A failing check gets one fix and one re-run of that command only; if it still fails, report it.
- **Waits.** Give every command that can hang a timeout. Run commands expected to exceed two minutes (`composer install` or `update`, `npm install`, builds, the full suite) in the background and poll with a bounded wait.
- **Safe forms.** Use `git rm` for tracked files and `composer remove` or `npm uninstall` for packages. Keep `rm -rf`, `git reset --hard`, `git clean` and `git checkout .` out of the plan.
- **Search roots.** Every grep follows the search rules in [detection.md](references/detection.md#search-rules).

## Workflow

### 1. Preflight

Run `git rev-parse --show-toplevel`, `git status --porcelain` and `git branch --show-current`. Check that `composer.json` has `laravel/framework`. Offer `git switch -c ably-migration`; use the current branch only if the user says so.

Then run the baseline checks once ([verification.md](references/verification.md#baseline-run)), in the background with a timeout.

Done when: `git status --porcelain` printed nothing, the branch name is stated, and the baseline output lines are recorded. A dirty tree stops the run until the user commits or stashes.

### 2. Detect

Follow [references/detection.md](references/detection.md). Record the detection table (Laravel line, PHP, Node, broadcaster, client stack, ecosystem, direct usage) and one verdict.

Done when: every table row holds a value with evidence, and the verdict is one of `migrate`, `half-migrated`, `already migrated`, `out of scope` or `blocked`.

- `already migrated`: skip to step 7 and run verification only.
- `half-migrated`: continue; steps that are already done report "already done".
- `out of scope` (socket.io with Redis, Mercure, or no broadcasting): say so in one sentence and stop; offer to set up broadcasting only if the user asks.
- `blocked` (version gate in [server.md](references/server.md#version-gate) fails): stop and report what must be upgraded first.

### 3. Decide

Compare the detection table with the triggers below. When none fired, say "no decisions needed" and send only the standard package-swap confirmation. Otherwise send one message with every triggered question, each with your recommended default, and record the answers. The standard package swap always goes out as one confirmation, so a single yes covers it: removing `laravel-echo`, `@laravel/echo-*` and `pusher-js` (when unused). Old env keys stay until the cleanup gate, so a rollback still works. When a batch goes out anyway, add the undetectable questions: mobile or other non-Echo clients on the same channels, Pusher webhooks pointed at the app, and whether a custom endpoint is needed (custom domain, dedicated cluster or `nonprod:sandbox`; default: none).

| Trigger found | Question |
| --- | --- |
| `ably/ably-php` 2.x in `composer.lock` | May I `composer remove ably/ably-php` (required, it conflicts with the package)? |
| `EncryptedPrivateChannel`, `encryptedPrivate`, `private-encrypted-`, `echo-encrypted-private` | Decision per [gotchas.md](references/gotchas.md#encrypted-private-channels). Default: flag, change nothing. |
| Direct Pusher or Reverb API, webhooks, user authentication, Reverb event listeners | Per item: port now or leave flagged? Default: leave flagged and list. |
| Public channels or logged-out pages | Is the Ably account billed by monthly active users? Each guest counts as one MAU there. |
| `config/filament.php` with `broadcasting.echo` set | Try the Echo override, switch to polling, or skip? No recipe is verified. |
| `pusher-js` used outside Echo | Keep the dependency? Default: keep. |
| `window.Pusher` or `new Pusher(` in `tests`, Cypress or Playwright support files | Update or flag? Default: flag. (Stubs are not needed with `broadcaster: 'ably'`.) |
| `react-native` or `expo` in `package.json` | Migrate or skip? Default: skip and flag. |
| Several Pusher apps or Reverb multi-app | Which Ably key goes with which connection? |
| Custom `authorizer` or `channelAuthorization` | Show the `requestTokenFn` diff for review (always confirm; contracts differ). |
| `environment`, `restHost`, `realtimeHost` on an Ably client | Rewrite to `endpoint` (Echo 2.0.0 maps the old keys itself and logs a warning, so the app works but warns). Which endpoint? Use the same `endpoint`, and `fallbackHosts` if set, on the server. |
| Composer refuses to resolve because of security advisories (EOL Laravel) | The user decides whether to run that one command with `COMPOSER_NO_SECURITY_BLOCKING=1`. Never persist `audit.block-insecure: false`. |

Done when: no trigger fired and you said so, or every triggered question has an answer.

### 4. Server

Follow [references/server.md](references/server.md). Order: version gate, Composer, env placeholders, `ably` connection, auth route, driver check, test updates.

Done when: each line of the server checklist at the end of server.md is "done" or "already done" with evidence, and the driver check prints `Ably\LaravelBroadcaster\AblyBroadcaster`.

### 5. Client

Follow [references/client.md](references/client.md): packages (plus the React, Vue or Svelte adapter when the app uses one), Echo init, env variables, then the API changes in app code. Ask nothing here that step 3 did not trigger, except the orphan `echo.js` of the Svelte kit (default: leave it and report). Inertia 3 apps also need the socket-id step in client.md.

Done when: the client grep set in [detection.md](references/detection.md#client-stack) returns only leftovers the user chose to keep, each listed in the report.

### 6. Ecosystem and direct usage

Follow [references/ecosystem.md](references/ecosystem.md) for Filament, Livewire, Pulse, Inertia and starter kits, Horizon, Octane, Nova, and for direct Pusher or Reverb calls in PHP. Report direct usage as a table; rewrite nothing the user did not approve.

Done when: every grep hit is in the table with an action (`rewritten`, `flagged`, `user decision`).

### 7. Verify

Follow [references/verification.md](references/verification.md): after-run of the baseline checks, the full test suite once, the JS build (and SSR build when the app has one), and the browser smoke test as a user checklist.

Done when: the baseline-versus-after table is filled with commands and results, and anything not run is labelled "not run" with the reason.

### 8. Clean up

Follow [references/cleanup.md](references/cleanup.md). Cleanup waits for a passing step 7 and for the rollout plan to say the old broadcaster is no longer needed. Propose each removal and wait for the answer; keep old credentials and packages until the user confirms the rollout.

Done when: every candidate has an answer (`removed`, `kept`, `later`) and each removal has evidence.

### 9. Report

Use the template in [verification.md](references/verification.md#final-report): what changed (`git diff --stat`), evidence per claim, items the user must do, staged-rollout and rollback notes, open flags. Close with the manual checklist. A step you skipped as already done is listed as such.

Done when: the report contains no claim without evidence and ends with the manual checklist.

## References

Read a file when its step starts; do not preload them.

- [detection.md](references/detection.md): version, broadcaster, client stack, already-migrated checks, grep set.
- [server.md](references/server.md): facts that change, Composer, env, config, auth route, driver check.
- [client.md](references/client.md): npm packages, Echo init, option table, API changes, SSR.
- [ecosystem.md](references/ecosystem.md): Filament, Livewire, Pulse, Inertia, direct Pusher usage, webhooks.
- [cleanup.md](references/cleanup.md): removals by package, config, env and process.
- [verification.md](references/verification.md): checks, smoke test, failures, rollout, rollback, report template.
- [gotchas.md](references/gotchas.md): semantics that differ, billing and guests, limits, CSP, the unverified list.

Released docs this skill follows: the broadcaster [migration steps](https://github.com/ably/laravel-broadcaster/blob/main/UPDATING.md#laravel-built-in-ably-driver) and [README](https://github.com/ably/laravel-broadcaster/blob/main/README.md), and Echo's [Migrating from Pusher or Reverb](https://github.com/ably-forks/laravel-echo/blob/2.x/UPDATING.md#migrating-from-pusher-or-reverb).
