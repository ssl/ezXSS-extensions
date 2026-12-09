# Server extensions

Server extensions are small PHP files that run on the ezXSS server, on every request, before routing. They register hooks on events core fires and can add public pages, API routes, database tables and panel scripts without touching core.

They are different from [payload extensions](../payload-extensions/README.md), which are JavaScript merged into the payload that runs in the tested browser.

## Installing

Copy a file into the `extensions/` folder in the ezXSS install root:

- `extensions/name.php` is loaded directly.
- `extensions/name/extension.php` is loaded, for extensions that ship extra files (SQL, assets, helper classes).

Dotfiles are skipped. A fatal error in one extension is logged and does not take the site down. The `extensions/` folder is git-ignored on an install, so these files stay local to that instance.

## Hooks

Register listeners with `Hook::listen($event, $callback, $priority)`. Core dispatches an event in one of three ways:

- `Hook::fire($event, ...$args)` runs an action for its side effects only.
- `Hook::filter($event, $value, ...$ctx)` threads a value through every listener; each returns the new value.
- `Hook::until($event, ...$args)` stops at the first listener that returns a non-null value (middleware or override).

| Event | Type | Where | Use for |
|-------|------|-------|---------|
| `request.before` | fire | start of every public and api request | IP or country blockers, maintenance |
| `route.public` | until | public router, before the payload is served | custom public pages (return true if handled) |
| `route.api` | until | api router, before the 404 | custom `/api/...` endpoints (return true if handled) |
| `auth.signup` | filter | registration | validate or transform signup (CAPTCHA, email); throw to reject |
| `auth.username_rule` | filter | username validation and the signup form | replace the rule (`label`, `type`, `hint`, `pattern`, `message`) |
| `auth.login` | fire | after a successful login | per-role side effects |
| `user.created` | fire | after a user is created | assign a role, send credentials |
| `payload.before_create` | fire | before a payload is created | enforce a quota (throw to block) |
| `payload.validate` | fire | after the identifier is validated (`$identifier`, `$user`) | per-role domain and length rules (throw to block) |
| `payload.collect` | filter | when collect options are saved (`$requested`, `$user`) | forbid or strip an option |
| `payload.config` | filter | payload build, before assembly (`$config`, `$row`) | override the served config |
| `payload.assembled` | filter | payload build, after assembly | edit the served payload (prepend a header, inject code) |
| `report.before_store` | filter | callback ingest, before store | enrich a report, or return null to drop it |
| `report.stored` | fire | after a report is stored | post-store side effects |
| `report.view` | filter | single report fetch | mask fields by role (data retention) |
| `alert.report` | fire | alert dispatch | observe a report before alerts go out |
| `alert.mail` | until | mail alert transport | route mail through an external service (return true to skip the default) |
| `alerts.save` | fire | alert destinations saved (`$userId`, `$body`) | refuse a destination (throw to block) |
| `error.message` | filter | before an API error is sent (`$message`, `$status`) | reword an error |
| `panel.scripts` | filter | panel bundle build | add a client script to the panel |
| `migrate` | fire | migrator run (`$db`) | create your own tables |

## Roles and config

Roles and capabilities are native: make a role in the panel and tick the capabilities it needs. An extension reads `$user['role']` for numeric tiers (quota, retention) that a boolean capability cannot express.

Read config and secrets from `.env` with `Config::get('MY_KEY')`, never hardcode keys. Scripts added through `panel.scripts` are served in the public panel bundle, so keep secrets server-side (in `extension.php`), never in client JS.

## Panel scripts

A script added through `panel.scripts` runs in the panel and can use:

- `EZ.extend.page({ name, label, icon, segs, mount })` adds a screen and a menu link.
- `EZ.events.on(name, fn)` listens to panel events. Core emits `ready` (the signed-in user is loaded) and `payload:create-modal` (the create-payload dialog opens).
- `EZ.router.guard(fn)` runs before every navigation with `(screen, params)`; return another screen name to redirect there.

The bundle URL only changes when a file under `assets/` changes, so touch one (for example `assets/js/boot.js`) after editing a panel script.

## Example Extensions

1. **`cloudflare-geo-report.php`**: Adds the visitor's country to each report (`report.before_store`). Needs Cloudflare proxy.
2. **`cloudflare-panel-country-allowlist.php`**: Blocks `/api` requests from countries not on the list (`request.before`). Needs Cloudflare proxy.
3. **`email-usernames.php`**: Uses email as the username on signup and in the installer (`auth.username_rule`).
4. **[`oidc-login/`](oidc-login/README.md)**: Sign in with Microsoft Entra ID, Google, Keycloak or any OpenID Connect provider, optionally instead of passwords (`route.public`, `route.api`, `panel.scripts`).
