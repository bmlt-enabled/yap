---
title: Upgrading from Yap 4.x to Yap 5.x
sidebar_position: 6
---

**BACK UP YOUR DATABASE before upgrading.**

Yap 5.0 is a major release for self-hosted operators. It upgrades Laravel 10 → 12, requires PHP 8.3+, replaces the legacy admin UI with a React SPA, and makes `TrustProxies` opt-in. Follow the checklist below, then use the rest of this page for Upgrade Advisor details and reference notes.

## What you actually need to do

1. Confirm **PHP 8.3+** (`pdo_mysql`, `fileinfo`) and **MySQL 8.0+** / **MariaDB 10.3+**. See [PHP requirements](../general/php-requirements).
2. **Back up your database.**
3. Deploy Yap 5.0 into a **new folder**, copy `config.php`, and verify `twilio_auth_token` (and `TRUSTED_PROXIES` if behind a reverse proxy/load balancer, and that `SESSION_DRIVER` is not `database`).
4. Point a **staging URL** or maintenance window at the new folder, run the Upgrade Advisor (`/api/v1/upgrade` or `/admin` → **System Health**), resolve any `FAIL` checks, then switch live traffic.
5. *(Optional, pre-4.0 databases only)* At a quiet time after deploy, click **Upgrade database** on **System Health** if the Database Upgrade card appears.

See also [Upgrading](./upgrading.md) for the shorter step-by-step checklist.

## Upgrade Advisor checks

From the **new** Yap 5.0 folder, with your existing `config.php` pointing at your production database:

1. Point a staging URL or temporary vhost at the new folder so you can reach it over HTTPS without live Twilio traffic.
2. Open the Upgrade Advisor in your browser:

```
https://your-staging-host/api/v1/upgrade
```

Or log in to `/admin` and open **System Health** (the **Dashboard** shows a summary only).

The Upgrade Advisor validates your environment and database over HTTP. It lists each check with status `pass`, `warn`, `fail`, or `skip`, plus remediation text for failures.

| Check | Blocking? | What it means |
|---|---|---|
| **Required settings** | FAIL | A value from `minimalRequiredSettings()` is missing or empty in `config.php`. Set each required key before upgrading. |
| **Twilio auth token** | FAIL | `twilio_auth_token` is missing or empty. Every inbound Twilio webhook returns HTTP 403 (see [Twilio signatures and reverse proxies](#twilio-signatures-and-reverse-proxies)). |
| **Twilio signature bypass** | WARN | `TWILIO_DISABLE_SIGNATURE_VALIDATION` is enabled outside production. Do not use this on a live helpline. |
| **Trusted proxies** | — | `TRUSTED_PROXIES` unset is fine for direct connections; required behind a reverse proxy (see [Twilio signatures and reverse proxies](#twilio-signatures-and-reverse-proxies)). |
| **Session driver** | FAIL | `SESSION_DRIVER=database` with the default `sessions` table. Conflicts with Yap's call-PIN `sessions` table (see [SESSION_DRIVER=database](#session_driverdatabase)). |
| **APP_ENV** | WARN | Not exactly `production`. Several security guards only apply strict behavior when `APP_ENV=production`. |
| **PHP version** | FAIL | FAIL below PHP 8.3 (`composer.json` minimum). |
| **Database connection** | FAIL | Cannot connect with your `config.php` MySQL settings. |
| **MySQL version** | FAIL | Below MySQL 8.0 or MariaDB 10.3 (Laravel 12 requirement). |
| **Duplicate usernames** | FAIL | Two or more `users` rows share a username. Resolve duplicates — usernames are the stable key for local admin accounts. |
| **Empty usernames** | FAIL | One or more `users` rows have NULL or empty `username`. |
| **Users table schema** | FAIL | `users.id` is not an integer (see [`users.id` stays an integer](#usersid-stays-an-integer)) or lacks a primary key, or `users.username` lacks a unique index. |

Fix every `fail` result before continuing. After deploy, `GET /api/v1/upgrade` and the admin **System Health** page return the same `checks` array plus root-server, Google Maps or BMLT Geo, Twilio webhook, and Twilio compliance validations (US voice geo permissions, Trust Hub, A2P SMS registration, toll-free verification).

## Twilio signatures and reverse proxies

Yap 4.5.2 and later already enforce Twilio webhook signature validation on inbound routes. Yap 5.0 still validates `X-Twilio-Signature` on every Twilio-facing route — the full IVR, SMS gateway, voicemail, dialback, status callbacks, and experimental WebRTC/WebChat webhooks.

What changes for operators:

- **4.5.2–4.5.4:** signature validation is already in place. The main new change is that `TrustProxies` is now opt-in (`TRUSTED_PROXIES`). If Yap sits behind a reverse proxy or load balancer and `TRUSTED_PROXIES` is unset, every inbound call returns HTTP 403.
- **4.5.1 or earlier:** those releases did not validate Twilio request signatures. Set `twilio_auth_token` to the Auth Token for the Twilio account that owns your phone numbers, and set `TRUSTED_PROXIES` if you are behind a reverse proxy.

`ValidateTwilioSignature` **fails closed**:

- An empty `twilio_auth_token` → HTTP **403** on every inbound call.
- A missing or invalid signature → HTTP **403**.
- A URL mismatch (proxy/host/scheme) → HTTP **403**.

Confirm `twilio_auth_token` is present in the Upgrade Advisor before you deploy.

### Reverse proxies and `TRUSTED_PROXIES`

Twilio signs the **public** URL it calls. Yap validates against the request URL the framework resolved, which only honors `X-Forwarded-Host`, `X-Forwarded-Proto`, `X-Forwarded-Port`, and `X-Forwarded-Prefix` from **trusted** proxies (`TrustProxies` middleware).

| Deployment | `TRUSTED_PROXIES` |
|---|---|
| Direct Apache/nginx to PHP (no proxy) | leave unset |
| ngrok, Cloudflare, single-hop load balancer | `*` |
| Known proxy IPs | comma-separated list |

If Yap sits behind a reverse proxy but `TRUSTED_PROXIES` is unset, signature validation compares against the internal host/scheme (for example `http://localhost`) and **every call 403s**.

If your proxy strips a URL path prefix (public URL `https://example.org/yap/index.php`, app sees `/index.php`), the proxy must send `X-Forwarded-Prefix: /yap` and `TRUSTED_PROXIES` must be set.

### Per-service-body Twilio subaccounts

Service-body overrides for `twilio_auth_token` apply to signature validation **only on the first webhook of a call**, and only when `override_service_body_id` (or `service_body_id`) is present so `CallSession` can load the override before `call_state` is set. Mid-call webhooks keep the token established at call start.

Helplines that resolve the service body later in the IVR (without `override_service_body_id` on the initial webhook) must use the global `config.php` auth token for the Twilio account that owns the phone number.

### Development only

`TWILIO_DISABLE_SIGNATURE_VALIDATION=true` bypasses validation **only outside production**. Do not enable it on a live helpline.

## What changed (informational & edge cases)

Most 4.5.x installs do not need to act on the items below after the checklist. They are here for scripts, older databases, custom extensions, and other edge cases.

### Migrations on the first HTTP request

Yap runs database migrations from the web middleware on incoming requests. Schema additions, indexes, and new tables are applied automatically on the first request that reaches the new code. Do not let Twilio webhooks or operators hit the new folder until Upgrade Advisor checks pass.

### `users.id` stays an integer

Yap 5.0 keeps the same integer auto-increment `users.id` primary key as 4.5.x. Sanctum API tokens reference that integer in `personal_access_tokens.tokenable_id`. **Usernames** are the stable identifier for local admin accounts in the UI and API — not numeric ids.

If you store Yap user ids anywhere outside Yap, they continue to work after upgrade.

**5.0.0-beta note:** Early betas included a destructive UUID migration for `users.id`. If you upgraded a beta and ran that migration, restore from your pre-beta backup before installing the final 5.0.0 release. The Upgrade Advisor's **Users table schema** check fails on such a database and names the column type it found, for example `char(36)`.

### `SESSION_DRIVER=database`

Laravel's `config/session.php` defaults to the `file` driver, which masks a naming collision:

- Laravel expects a `sessions` table for `SESSION_DRIVER=database`.
- Yap's `sessions` table stores **call PINs** (`callsid`, `timestamp`, `pin`) for dialback — not Laravel admin sessions.

If you set `SESSION_DRIVER=database` with the default table, Laravel will read and write the wrong table. Use `file` (default), `redis`, or another driver. To keep sessions in MySQL, set `SESSION_DRIVER=database` **and** `SESSION_TABLE=laravel_sessions`. Upgrade Advisor fails if `SESSION_DRIVER=database` and the table is still `sessions`.

### Removed and moved routes

Update bookmarks, monitoring probes, and automation that hit legacy URLs.

| 4.5.x route | 5.0.0 status |
|---|---|
| `/callWidget` | **Removed** |
| `/v1/session/delete` | **Removed** |
| `/admin/auth/rights` | **Removed** (admin auth is API-driven; see [Sanctum API auth](#sanctum-api-auth)) |
| `/admin/auth/logout` | **Removed** |
| `/admin/auth/timeout` | **Removed** |
| `/admin/auth/invalid` | **Removed** |
| `/adminv2{page}` | **Removed** — use `/admin{page}` (React SPA) |
| `DELETE /admin/cache` | **Removed** — use authenticated `POST /api/v1/cache` |
| `/upgrade-advisor` | **Moved** → `GET /api/v1/upgrade` |
| `/version` | **Moved** → `GET /api/v1/version` |

Twilio call-flow `.php` endpoints (`/index.php`, `/helpline-search.php`, etc.) are unchanged.

### Sanctum API auth

The custom `AdminAuthenticator` and session-cookie admin API from 4.5.x are gone. The admin React SPA and any scripted admin access must authenticate through the REST API:

1. `POST /api/v1/login` with JSON `{"username":"...","password":"..."}`.
2. Use the returned bearer token on subsequent requests: `Authorization: Bearer <token>`.
3. Protected routes are under `/api/v1/*` with `auth:sanctum` middleware.

BMLT-based and database-local admin accounts both flow through this endpoint. The browser UI uses the same bearer token, and permissions come only from the token's user, not from the session cookie. Each BMLT login is checked with the BMLT root server, and a BMLT login whose username matches a local Yap account is refused.

For scripted access, token logout, and examples, see [Sanctum API access](./sanctum-api-access).

### React SPA, custom CSS, and CSP

Yap 5.0 serves the admin portal as a single-page application at `/admin` (and sub-paths). The legacy server-rendered admin pages are gone.

**Reverse-proxy path rewriting:** The SPA loads assets from `/public/js/...` relative to your web root. If Yap is mounted under a sub-path, your proxy must forward the full path consistently and set `X-Forwarded-Prefix` so API calls and asset URLs resolve correctly.

**Theming:** Dark mode and Material UI theming are built into the React app (`resources/js/theme/`). Custom CSS injection from 4.5.x admin pages is not carried forward — revisit any operator-specific styling.

**Content-Security-Policy:** If your reverse proxy or web server injects a strict CSP, ensure it allows the compiled JS bundle, inline bootstrapping in `admin.blade.php`, and API calls to your own origin. A CSP that blocks inline scripts or `eval` may prevent the admin UI from loading.

### WebChat and WebRTC

`webchat_enabled` and `webrtc_enabled` default to `false` in 5.0.0. While disabled:

- Their routes are **not registered** — every WebChat/WebRTC endpoint returns **404**.
- Do not enable them on a production helpline in 5.0.0; they ship without test coverage and behavior may change.

On typical shared-hosting deployments, route changes take effect on the next request. If your server administrator uses Laravel route caching, they must clear the route cache after toggling these settings.

### Custom extensions: volunteer data shape change

In 4.5.x, `ConfigData::getVolunteers()`, `getVolunteersRecursively()`, and `getGroupVolunteers()` returned rows whose `data` field was a **raw JSON string** with base64-encoded shift schedules inside.

In 5.0.0, these methods return **decoded** objects:

- `data` is a parsed PHP array/object, not a JSON string.
- Each volunteer's `volunteer_shift_schedule` is base64-decoded and expanded to an array of shift objects (with `day_name` populated).

Custom extensions or external scripts that read volunteer config directly from the database or these APIs must expect decoded objects, not raw JSON strings.

### PHP and Laravel requirements

| Component | Requirement |
|---|---|
| **PHP** | `^8.3` per `composer.json`; **PHP 8.5** in the official `docker/Dockerfile` image |
| **Laravel** | 12.x |
| **MySQL** | 8.0+ (or MariaDB 10.3+) |

PHP 8.1 and 8.2 are no longer supported. If you run the official Docker image, you get PHP 8.5 on Apache. Bare-metal and shared-hosting installs must provide PHP 8.3+ with all [required PHP extensions](https://yap.bmlt.app/general/php-requirements) enabled — especially `pdo_mysql` and `fileinfo` (a missing `fileinfo` extension causes `Class 'finfo' not found`).

### One-time database upgrade for older installs

Databases that started before Yap 4.0 (or were created by hand) can have tables in the `latin1` character set, the MyISAM engine, a different `utf8mb4` collation, or missing indexes. Fresh installs never do. Joins between such tables can't use their indexes, so the voicemail list, **Restore hidden voicemails** and reports can be slow enough to time out, and two different `utf8mb4` collations can fail with "Illegal mix of collations".

The automatic migrations don't convert those tables, because converting a table rewrites all of it and blocks writes to it while it runs. Upgrades from pre-Laravel databases do automatically add missing columns (including `records_events.type` and `records.type`) on the first HTTP request. Yap keeps working on the old tables until you upgrade them:

1. After the upgrade, sign in as a top-level admin and open **System Health**. The Upgrade Advisor shows a **Database schema** warning and the **Database Upgrade** card lists the tables that need it, with their approximate size.
2. Pick a quiet time for the helpline. While a table is rewritten, calls that write to it (call records, voicemail, reports events) wait.
3. Click **Upgrade database** and keep the page open. It upgrades one table at a time and shows progress.

How long it takes depends on the server. In testing, 240,000 call events (`records_events`, about 30 MB) took 2 seconds on a fast server, and all tables together under 3 seconds; allow a minute or two on slow shared hosting. A second run does nothing. Developers can run the same step with `php artisan migrate`.

## After upgrading

Open the Upgrade Advisor:

```
https://your-yap-host/api/v1/upgrade
```

Or review **System Health** in the admin portal after login. If it shows a **Database Upgrade** card with tables to upgrade, run it at a quiet time (see [One-time database upgrade for older installs](#one-time-database-upgrade-for-older-installs)).

Confirm all Upgrade Advisor checks pass, Twilio webhooks validate, and the admin UI loads. Place a test call through your full IVR path (including gender routing, if enabled) before reopening traffic.
