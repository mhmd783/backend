# Backend Architecture Audit — IoT Smart Plug System ("home-hub")

- **Audit type:** Read-only technical audit. No project files were modified except this report.
- **Audit date:** 2026-10-31
- **Method:** Static inspection of the actual source code, configuration, migrations, and runtime logs in this repository. No code was executed, installed, or migrated.
- **Legend used throughout:**
  - ✅ **Verified** — confirmed by reading source code.
  - ❌ **Missing** — explicitly searched for and not found in this codebase.
  - ❓ **Unknown** — cannot be verified from this repository (e.g., external systems, ESP firmware, broker ACLs).

---

## 1. Executive Summary

| Aspect | Finding |
|---|---|
| Framework | ✅ Laravel API backend, **not a bare PHP project**. Laravel **v11.48.0** (locked), PHP requirement **^8.3**. |
| Auth | ✅ Laravel Sanctum **v4.3.0** bearer tokens, two separate token holders: `users` and `admins`, via custom guards `user` / `admin` and custom middleware `EnsureUser` / `EnsureAdmin`. |
| Real-time/MQTT | ✅ Ironically, **MQTT is already partially integrated**: `php-mqtt/client v2.3.1` is a dependency, `config/mqtt.php` exists, `MqttService::publish()` sends the ON/OFF command to an **EMQX Cloud** broker on TLS port 8883 during `DeviceController::toggle()`. Runtime logs show these publishes have been **consistently failing with connection timeouts** since Sep–Oct 2026. |
| What MQTT covers today | ✅ Backend → Broker only (publish, per-request connect/publish/disconnect, QoS 1). ❌ Nothing subscribes: no ESP→backend ingestion, no WebSocket/broadcast, no queue jobs, no Redis, no Reverb/Pusher. |
| Biggest correctness gaps (verified) | 1) `AuthService::changePassword()` resets a password from email alone — **the OTP is never checked**; 2) `GET /test` is a publicly reachable route that runs `migrate:fresh` (wipes/rebuilds the DB); 3) `devices.destroy`, `devices.check`, `devices.show` have **no ownership checks**; 4) `DeviceController::update()` contains a live `dd($device)` and is not reachable by any registered route; 5) `CategoryController` is referenced by `routes/admin.php` **but the class does not exist**, and no `categories` migration exists either; 6) the `works` history table has **no writer** in this codebase. |
| Reliability (verified by logs) | `storage/logs/laravel.log` shows repeated `MQTT publish failed: ... Connection timed out` (Sep 9 → Oct 31, 2026). Because `MqttService` swallows exceptions and `toggle()` then writes `devices.status`, the DB can say "ON" while the command never reached the broker — an **acknowledgement gap by design**. **(rev. 2026-10-31: fixed — `toggle()` now returns HTTP 503 and skips the DB write on publish failure; see Revision log)** |
| Readiness for full MQTT | Mixed: broker, credentials, TLS config, publish path, and topic naming already exist and can be reused. Missing: a persistent subscriber/ingestion process, device ack/status ingestion, `connection` (online/offline) writer, LWT usage, queue-based decoupling, and any push channel to mobile apps. |

---

## REVISION LOG — 2026-10-31 (post-audit code changes)

> The audit above reflects the code as first inspected. Two successive changes to the MQTT publishing flow happened afterward; rather than rewriting the original findings, the affected sections are annotated inline with **"rev. 2026-10-31"** and this section documents the deltas.

### Change 1 — external hardening of `app/Services/MqttService.php`

Occurred *between* this audit and the fix task (observed at the start of the fix task; the commented legacy `publish()` block and the swallow-and-log pattern described in §6/§10 were gone by then):

- Per-request unique client id: `config('mqtt.client_id') . '-' . Str::uuid()` (no longer the bare `laravel_backend` constant — see §9.6/§10.1 clients-row annotations).
- `json_encode($payload, JSON_THROW_ON_ERROR)` on the payload.
- Exceptions are **re-thrown** after logging instead of being swallowed.
- `finally` disconnect guarded by `$client->isConnected()`.

### Change 2 — scoped failure-safe fix for `DeviceController::toggle` (implemented & tested 2026-10-31)

| File | Change |
|---|---|
| `app/Services/MqttService.php` (12–63) | Publish QoS hardcoded to **1** — the task mandates QoS 1 and `config('mqtt.qos')` is 0, so that config key is now inert; `finally` disconnect additionally wrapped in try/catch with a warning log so a disconnect failure can never replace the original publish outcome; re-throw, uuid client id, TLS settings and credential-free logging preserved |
| `app/Http/Controllers/Api/DeviceController.php` — `toggle()` (now lines 79–121; import `Log` added at line 17) | Publish wrapped in try/catch: on any `Throwable` → **HTTP 503** `{"status":false,"message":"Device command could not be delivered. Please try again."}` + error log (context: `device_id`, `device_number`, `topic`, `error` — no internals/credentials leaked) and **no `devices.status` write**; the DB write happens only after a successful publish and stores the last successfully published *desired* state (explicit comment: not relay-confirmed state); payload/status normalized to strict boolean (`(bool)`); success message changed to **`"Command published successfully"`** (same `{status, message}` shape) |
| `phpunit.xml` (25–26) | Uncommented the scaffold's sqlite `:memory:` overrides so feature tests use a throwaway DB instead of the MySQL declared in `.env` |
| `tests/Feature/DeviceToggleTest.php` (new) | 5 focused tests, `MqttService` mocked (broker never contacted): success ON payload `{status:true}`/persist 1; OFF payload `{status:false}`/persist 0; publish failure → 503 + previous status untouched; foreign device → 404 + publish `never()`; missing/invalid `status` → 422 + publish `never()`. **Result: 5 passed (19 assertions)** via `php artisan test --filter=DeviceToggleTest` |

**Corrected current-state semantics (supersedes the pre-fix text where annotated):**

1. Publish failure no longer leads to a DB update or a fake 200 — it returns 503. The *acknowledgement gap by design* is closed on the backend side; what remains is that no device-ack channel exists at all (§8 unchanged), so "successfully published" still ≠ "relay confirmed".
2. QoS is 1 again (was 0 in the intermediate externally-modified file).
3. Client id is unique per request (uuid suffix), not a shared constant.
4. The toggle response's `status` key is still a success flag (unchanged), but the message wording no longer implies execution.
5. Everything **not** in the fix scope remains as audited: ingestion subscriber, `devices.connection`/`works` writers, device identity, IDOR on `show`/`destroy`/`check`, OTP flow gaps, rate limiting, `GET /test`, `CategoryController`, `category` migration — all still open as of 2026-10-31.

---

## 2. Technology Stack

### 2.1 Locked dependencies (`composer.lock`)

| Package | Locked version | Evidence |
|---|---|---|
| `laravel/sanctum` | **v4.3.0** | `composer.lock` line 1331 (its own `"php": "^8.2"` at line 1349) |
| `laravel/framework` | **v11.48.0** | `composer.lock` line 1057 (its `"php": "^8.2"` at line 1094) |
| `php-mqtt/client` | **v2.3.1** (pure PHP client; **not** the `php-mqtt/laravel-client` integration package) | `composer.lock` lines 2649–2704 |
| Core run-time deps pulled by framework | `guzzlehttp/guzzle ^7.8.2`, `monolog/monolog ^3`, `nesbot/carbon`, etc. | `composer.lock` lines 1069–1109 |

### 2.2 Declared requirements (`composer.json`)

- ✅ `composer.json` line 9: `"php": "^8.3"`.
- ✅ Lines 10–13: `laravel/framework ^11.31`, `laravel/sanctum ^4.0`, `laravel/tinker ^2.9`, **`php-mqtt/client ^2.3`**.
- ✅ Dev tooling (lines 16–22): `phpunit ^11`, `laravel/pint`, `laravel/sail`, `laravel/pail`, `mockery`.
- ✅ Composer `dev` script (lines 52–55) runs: `php artisan serve`, **`php artisan queue:listen --tries=1`**, `php artisan pail`, `npm run dev` — i.e., a queue worker exists only as this dev orchestration; nothing in the codebase dispatches jobs (see §8).
- ✅ Node tooling (`package.json` lines 8–16): Vite 5, Tailwind 3, axios — Laravel scaffold only; no SPA frontend ships in this repo.

### 2.3 Runtime environment (`.env`)

| Setting | Value | Evidence | Note |
|---|---|---|---|
| `APP_ENV` | `local`, `APP_DEBUG=true` | `.env` lines 2–4 | Debug-mode posture |
| `APP_TIMEZONE` | `Africa/Cairo` | `.env` line 5 | Matches hardcoded analytics timezone (§4.4) |
| `DB_CONNECTION` | `mysql` @ `127.0.0.1`, guarded DB name `u885344300_home_hub` | `.env` lines 24–29 | **While `.env.example` ships `sqlite`** (line 24). Production DB is MySQL. |
| `BROADCAST_CONNECTION` | `log` | `.env` line 37 | Broadcasting falls back to log driver |
| `QUEUE_CONNECTION` | `database` | `.env` line 39 | Jobs tables exist; no jobs dispatched |
| `CACHE_STORE` / `SESSION_DRIVER` | `database` / `database` | `.env` lines 31, 41 | No Redis usage (`REDIS_*` unset beyond defaults) |
| `MAIL_MAILER` | `log` | `.env` line 51 | OTP emails cannot actually be delivered |
| **MQTT broker** | `MQTT_HOST="d7f01c14.ala.eu-central-1.emqxsl.com"` (EMQX Cloud TLS), `MQTT_PORT=8883`, `MQTT_USERNAME`/`MQTT_PASSWORD` set, `MQTT_CLIENT_ID=laravel_backend` | `.env` lines 68–72 | Live credentials in plaintext in the working tree. Values deliberately **not reproduced** in this report. ⚠️ Line 69 contains an inline comment `# 1883` inside the value — see §11. |

> ⚠️ **Secret handling:** `.env` (project root) contains a production-looking MySQL password and MQTT username/password in plaintext. `.gitignore` line 9 ignores `.env`, but the working directory here is explicitly *not a Git repo* and the file is present with live credentials. Treat them as exposed; **rotation is advisable** (stated as environment observation, not a code change).

### 2.4 Directory / project structure

```
home-hub/
├─ app/
│  ├─ Http/
│  │  ├─ Controllers/Controller.php                    (abstract base, empty)
│  │  ├─ Controllers/Api/{AuthUserController, AuthAdminController,
│  │  │                  DeviceController, WorkController}.php
│  │  ├─ Middleware/{EnsureUser, EnsureAdmin}.php
│  │  ├─ Requests/{DeviceRequest, UpdateDeviceRequest, UserRegisterRequest,
│  │  │             UserUpdateRequest, AdminRegisterRequest, AdminUpdateRequest}.php
│  │  └─ Resources/{DeviceResource, UserResource, WorkResource, AdminResource}.php
│  ├─ Models/{User, Admin, Device, Category, Work}.php
│  ├─ Providers/AppServiceProvider.php                 (empty boot)
│  ├─ Rules/ValidatePasswordUpdate.php                 (defined, never used)
│  ├─ Services/{AuthService, MqttService, DeviceAnalyticsService, UploadFileService}.php
│  ├─ Mail/AuthMail.php
│  └─ Trait/ApiResponse.php
├─ bootstrap/app.php        (Laravel 11 slim bootstrap: routing + exception JSON rendering)
├─ config/                  (app, auth, sanctum, database, mqtt, cache, queue, mail, …)
├─ database/
│  ├─ migrations/  (7 files: users/password_reset_tokens/sessions, cache, jobs,
│  │                devices, works, personal_access_tokens, admins)
│  ├─ factories/UserFactory.php, seeders/DatabaseSeeder.php
├─ routes/  {web.php, api.php, admin.php, console.php}
├─ public/index.php         (single HTTP entry point)
├─ resources/views/welcome.blade.php   (only blade; `mail.index` view used by AuthMail does NOT exist)
├─ storage/logs/laravel.log (runtime evidence)
└─ .env / .env.example
```

- ❌ No `app/Jobs`, `app/Events`, `app/Listeners`, `app/Notifications`, `app/Policies` directories exist (glob search returned nothing). ❌ No test coverage beyond Laravel skeleton `tests/{Unit,Feature}/ExampleTest.php`. ✅ Seeders contain only the standard framework `Test User` (factory-based).

---

## 3. Architecture Overview

### 3.1 Style

A **monolithic Laravel HTTP API** with:

- **Routes:** registered directly on controllers (no resource/service separation for devices beyond `AuthService` for auth).
- **Application bootstrap:** Laravel 11 style — `bootstrap/app.php:13-25` wires `routes/web.php` (web), `routes/api.php` (API, implicit `/api` prefix), `routes/console.php` (commands), plus a `then:` hook that loads `routes/admin.php` under `Route::middleware(['api'])->prefix('api/admin/')->name('api.admin.')` **(bootstrap/app.php lines 19–24)**.
- **Global JSON normalization:** all exceptions → JSON `{status, message}` with status 422 / 404 / 500 (`bootstrap/app.php:28-48`). `ApiResponse` trait (`app/Trait/ApiResponse.php`) provides the send/error envelope `{status, message, data}`.
- **Entry points:**
  1. ✅ `public/index.php:18-19` — single HTTP front controller (handleRequest).
  2. ✅ `php artisan` console (Laravel 11 `Application::configure`); the only custom web route is `GET /test` (`routes/web.php:11-13`) and the only registered artisan command is the scaffolded `inspire` (`routes/console.php:8-10`).
  3. ✅ Health check `GET /up` (declared in `bootstrap/app.php` line 18).

### 3.2 Module map

| Domain | Route file | Controller | Service | Model | Resource |
|---|---|---|---|---|---|
| User auth (OTP flow) | `routes/api.php:12-23` | `Api\AuthUserController` | `AuthService` (generic, model-class-parameter) | `User` | `UserResource` |
| Admin auth (OTP flow) | `routes/admin.php:12-23` | `Api\AuthAdminController` | `AuthService` | `Admin` | `AdminResource` |
| Devices | `routes/api.php:26-31`, `routes/admin.php:29-31` | `Api\DeviceController` | `MqttService` (publish), `DeviceAnalyticsService` (daily "works" stats) | `Device`, `Work` | `DeviceResource`, `WorkResource` |
| Categories | `routes/admin.php:26` | **`CategoryController` — does not exist** (import at `routes/admin.php:9`) | — | `Category` (model exists; **no migration**) | — |
| Works listing | — | `Api\WorkController` (**never referenced by any route** — dead code; `routes/api.php:7` imports but never calls it) | — | `Work` | `WorkResource` |
| OTP mail | — | — | `Mail\AuthMail` (mailable exists; **all `Mail::to()` calls are commented out** in both auth controllers, and the `mail.index` view is absent) | — | — |

### 3.3 Distinguishing feature

`AuthService` is a **single shared, model-agnostic service**: every method takes a model class string (`User::class` / `Admin::class`) and branches with `User::class === $modelClass` (e.g., verification checks only apply to users: `app/Services/AuthService.php:18-19`, `63-64`, `101`). Admins have **no `is_verify` gating** and **no `fcm_token` usage** (`Admin.php:24` commented out).

---

## 4. Smart Plug / Device Management & Device Identity

### 4.1 Models & relations

| Model | File | Fillables | Relations | Notes |
|---|---|---|---|---|
| `Device` | `app/Models/Device.php` | `user_id, name, device_number, status, connection` (lines 11–17) | `belongsTo(User)` (19–22), `hasMany(Work)` (23–26) | — | No `$casts`; both booleans will arrive as PDO integers |
| `User` | `app/Models/User.php` | incl. `otp`, `is_verify`, `fcm_token` (26–36) | `hasMany(Device)` (56–59) | `HasApiTokens` (Sanctum) line 19 |
| `Work` | `app/Models/Work.php` | `device_id, timer, status` (lines 11–15) | `belongsTo(Device)` (17–20) | `timer` column is type `time` |
| `Admin` | `app/Models/Admin.php` | no device/category relations | `HasApiTokens` (line 14) | |
| `Category` | `app/Models/Category.php` | `name, icon` | none | No migration for its table |

### 4.2 Device identifiers / credentials

- ✅ **`device_number`** (`devices` migration, `2026_02_02_133819_create_devices_table.php:17`, `->string('device_number')->unique()`) is **the only device identifier that exists**. It is user-supplied (`DeviceRequest` line 38: `required|string|unique:devices,device_number`) — the value carries no format constraint (could be an ESP MAC/serial, but **that is not enforced or documented in code**). The active MQTT topic is keyed on it (`DeviceController::toggle` line 88).
- ❌ **No device token, secret, or API key exists.** Verified: no token columns in the `devices` migration; no device-auth middleware; no ESP-facing endpoint in any route file (see §9). Device "authentication" is effectively **broker credentials** (shared), which is unknown to this repo.
- ✅ The auto-increment `id` (PK) is the only other device identifier exposed to clients (`app/Http/Resources/DeviceResource.php:19,23` uses `$this->id` and `device_number`).

### 4.3 Device registration / association (human flow)

1. **Client claim:** any *authenticated* user `POST /api/devices` with `{device_number, name?}` (`routes/api.php:28` → `DeviceController::store` lines 206–212) → `$data['user_id'] = Auth::id();` then `Device::create($data)` (lines 209–210). Ownership = *whoever claims the number first* (unique index prevents double-claims; there is **no verification that a physical device exists** with that number → ❓ device-provisioning truth lives outside this codebase).
2. **Admin adds devices:** `POST /api/admin/devices` (`routes/admin.php:31`, same `store()`). ⚠️ **Cross-guard defect (code-verified):** under `EnsureAdmin` the middleware runs `Auth::shouldUse('admin')` (`app/Http/Middleware/EnsureAdmin.php:22`), so in `store()` `Auth::id()` returns the **admin's** ID and it is written into `devices.user_id`, a FK to `users` (`create_devices_table.php:16`). Consequences: either a wrong-user association (if an ID collides in `users`) or an FK violation. No admin-safe code path exists for user-gluing devices.
3. **Unassign:** `DELETE /api/devices/{device}` (`routes/api.php:30` → `DeviceController::destroy` lines 225–233) sets `user_id=null, name=null` — a “release/claim-reset” operation **without any ownership check** (see §9.3).

### 4.4 Device status storage & retrieval

| Field | Meaning | Writer(s) in code | Reader(s) |
|---|---|---|---|
| `devices.status` (bool, default false) | Intended plug ON/OFF state | ✅ `toggle()` (`DeviceController:93-96`, post-fix 113–115) — written **after a successful publish attempt** (rev. 2026-10-31: skipped entirely when publishing fails), *not* on device acknowledgment | `index`, `show`, `check`, `allDevices` via `DeviceResource` (`status ? true : false`) |
| `devices.connection` (bool, default false) | Presumably wifi/online flag | ❌ **No writer anywhere.** `UpdateDeviceRequest` validates `connection` (`UpdateDeviceRequest.php:25`) but no route ever calls `DeviceController::update()` (it is not attached to any route, §9.4); the `connection` update inside `toggle()` is commented out (`DeviceController.php:95`) | `DeviceResource` (`connection ? true : false`) |
| `works` rows (`device_id`, `timer` time, `status` bool, `created_at`) | Intended ON/OFF event log / history | ❌ **No writer in this codebase.** `Work::create` / `works` inserts appear nowhere (grep across `app/`); Work model, listing (`WorkController` — not routed) and analytics read it only | `DeviceController::show` lines 196–201 (whereDate), `WorkController`, `DeviceAnalyticsService::daily` |

- `show()` aggregates per-day analytics: `DeviceAnalyticsService::daily()` (`app/Services/DeviceAnalyticsService.php:9-50`) computes `on_count`, `off_count` and a delta-between-status-transitions "working minutes" in **hardcoded `'Africa/Cairo'`** (function default arg, line 9), assuming `created_at` ordering and counting "up to now()" when the device is still ON.
- ⚠️ DTO asymmetry: `DeviceController::show` attaches the computed map **before** the resource reads it (`DeviceResource.php:26` `'daily_analysis'` appears only when set), but the eager-load in lines 196–201 loads `works` filtered by date while analytics already returned `works` — double loading; cosmetic.

### 4.5 ER diagram (as created by migrations)

```mermaid
erDiagram
    users ||--o{ devices : "owns (user_id, nullable, nullOnDelete)"
    devices ||--o{ works : "history (device_id, cascadeOnDelete)"
    users ||--o{ personal_access_tokens : "tokenable_type=user (morph)"
    admins ||--o{ personal_access_tokens : "tokenable_type=admin (morph)"

    users {
        bigint PK id
        string name
        string email
        string phone
        string image nullable
        integer otp nullable
        string address nullable
        boolean is_verify default false
        string password
        boolean status default true
        string fcm_token nullable
        remember_token
        timestamps
    }
    admins {
        bigint PK id
        string name
        string email
        string phone
        string image nullable
        integer otp nullable
        string address nullable
        boolean is_verify default false
        string password
        remember_token
        timestamps
    }
    devices {
        bigint PK id
        bigint FK user_id nullable
        string device_number unique
        string name nullable
        boolean status default false
        boolean connection default false
        timestamps
    }
    works {
        bigint PK id
        bigint FK device_id
        time timer
        boolean status default false
        timestamps
    }
    personal_access_tokens {
        bigint PK id
        morphs tokenable
        text name
        string token unique
        text abilities nullable
        timestamp last_used_at nullable
        timestamp expires_at nullable indexed
    }
    password_reset_tokens {
        string PK email
        string token
        timestamp created_at
    }
    sessions {
        string PK id
        bigint user_id nullable indexed
        string ip_address nullable
        text user_agent nullable
        longText payload
        integer last_activity indexed
    }
    cache {
        string PK key indexed
        text value
    }
```

- FKs & indexes **verified**: `devices.user_id` `foreignId(...)->constrained('users')->nullOnDelete()` + unique on `device_number`; `works.device_id` `constrained('devices')->cascadeOnDelete()`; Sanctum token table per standard `morphs('tokenable')` + unique `token` + indexed `expires_at` (`2026_02_02_142202_…:17-23`).
- ❌ **No SQL indexes** exist beyond PKs/unique/FK conventions — no composite index for `devices.user_id` besides the FK, none on `works.created_at` (used by every analytics whereDate query).
- ⚠️ `Category` model exists but **no `create_categories_table` migration exists** (glob of `database/migrations` listed all 7 files; none is categories).

---

## 5. Authentication & Authorization Flow

### 5.1 Guards & providers (`config/auth.php`)

- ✅ Three guards (lines 39–52): `web` (session — default), `user` (driver `sanctum`, provider `users`), `admin` (driver `sanctum`, provider `admins`).
- ✅ Providers lines 71–84 are Eloquent: `App\Models\User`, `App\Models\Admin`.
- ✅ `config/sanctum.php`: `guard` fallback list is `['web']` (line 38) → a Bearer token resolves through Sanctum's guard logic against the *current* guard's provider. `expiration => null` (line 51) → tokens never expire.

### 5.2 Middleware

- ✅ `EnsureUser` (`app/Http/Middleware/EnsureUser.php:21-28`): checks `Auth::guard('user')->check()` then `Auth::shouldUse('user')`; on failure returns `ApiResponse::errorResponse('Unauthenticated')` with **default HTTP code 403** (`app/Trait/ApiResponse.php:38`) — note: 403, not 401.
- ✅ `EnsureAdmin` identical for `admin`.
- ❌ Middleware aliases are never registered in `bootstrap/app.php` `withMiddleware` (lines 26–27 are empty) — both are invoked as class references, which works in Laravel 11 (no alias needed).
- ⚠️ Cross-auth potential: Sanctum token table is shared (`morphs`). A user token resolves only under guard `user`, an admin token only under guard `admin` (token collections are per model). Both middlewares check only their own guard → separation is enforced **by guard isolation**, ✅ verified.

### 5.3 Token lifecycle (`AuthService`)

All in `app/Services/AuthService.php`:

1. **Register (users or admins)** lines 35–53: if email exists → if verified reject ("already registered"), else **refresh OTP**; else create with `Hash::make($data['password'])` + OTP `random_int(100000, 999999)` (lines 30–33).
2. **Login** lines 55–71: locate row by email (not-found → 403 via `ApiResponse::errorResponse` line 24), password `Hash::check` (59–61), `is_verify` gate **only for users** (63–65), then `$user->tokens()->delete()` (line 67) → **any new login revokes all previous tokens** for the account, then `createToken('Bearer', ['app:all'])` (line 68) with ability `app:all`. ⚠️ Note: single-session semantics, and the record name is "Bearer".
3. **OTP verification** lines 80–89: `$user->otp != $otp` (loose comparison) then `is_verify=true`. ⚠️ OTP string `"123"` vs int `123` passes; no expiry, no attempt counter, **the OTP value is never cleared** after verification.
4. **`forgetPassword`** lines 99–106: requires verified for users; generates a new OTP.
5. **`changePassword` (route `/reset-password`)** lines 91–97: `findUser($modelClass, $email)` then sets the new password — **NO OTP check at all**. Combined with 4, knowing a user's email is sufficient to take the account over (verified code; assessed in §9.5).

### 5.4 OTP delivery (broken chain — verified)

- ✅ `AuthUserController::register` (line 31), `forgetPassword` (53), `resendCode` (89) each have `Mail::to(...)->send(new AuthMail(...))` **commented out**. `AuthAdminController` likewise (lines 92).
- ✅ `AuthMail` is a valid mailable whose view `` `mail.index` `` **does not exist** (`resources/views` contains only `welcome.blade.php`) — even uncommented, sending would fail.
- ✅ `MAIL_MAILER=log` (`.env` line 51) — mail would go to logs.
- ✅ Worse: **OTP values leak into API responses** — `UserResource` always includes `otp` (`app/Http/Resources/UserResource.php:24`) and is returned by register/login; `AuthAdminController::forgetPassword` and `resendCode` return `['OTP' => $user->otp]` in the response body (`AuthAdminController.php:51`, `93`). OTP is returned to whoever requested it. The auth system's only real-world protection currently is possession of the email.
- ✅ `AuthFeature: fcm_token` exists on `users` (migration line 26 + fillable) but **no notification usage** (`Notification` classes ❌ none; `Admin::routeNotificationForFcm` returns `$this->fcm_token` which is not in admin's fillable — always null).

### 5.5 Ownership & access control (permission model)

| Check | Where | Status |
|---|---|---|
| Rows filtered by `user_id = auth()->id()` when listing devices | `DeviceController::index` lines 143–148 | ✅ Verified |
| Toggle: ownership join into the WHERE (`where('user_id', auth()->id())`) + `firstOrFail` | `DeviceController::toggle` lines 84–86 | ✅ Verified — pattern ``firstOrFail` maps to 404 through the global handler |
| Admin list-all (no loop) | `DeviceController::allDevices` 138–141 | ✅ Intended for admins; reachable only under `EnsureAdmin` |
| `destroy`, `check`, `show` ownership check | — | ❌ **Absent.** `destroy(Device $device)` mutates any device (routes/api.php:30), `check` (routes/api.php:31) leaks any device's status+existence (lines 103–108), `show` (routes/api.php:27) exposes any device incl. user name/email in `DeviceResource::userData` (DeviceResource.php:30-38) to any authenticated user |
| Policies / Gates | — | ❌ None exist (no `app/Policies`, no `Gate` usage — grep verified) |
| Sanctum abilities | created as `['app:all']` (`AuthService.php:68`) | ❌ Never checked anywhere (`tokenCan` grep: none) — abilities are decorative |

**Device↔user association model summary:** a device row is a *claim record* (`user_id` nullable) + the `device_number`. Ownership is enforced only in `toggle`/`index`. There is no invite/share/secondary-user concept.

---

## 6. Current HTTP Communication Flow (end-to-end trace of actual code)

### 6.1 Mobile app → backend: toggle device ON (primary flow — ✅ fully traceable)

```mermaid
sequenceDiagram
    autonumber
    participant App as Mobile App
    participant API as Laravel API
    participant MW as EnsureUser (guard user)
    participant DC as DeviceController::toggle
    participant MQ as MqttService::publish
    participant EMQX as EMQX Cloud broker (d7f01c14.ala.eu-central-1.emqxsl.com:8883, TLS)
    participant DB as MySQL devices/works
    App->>API: PUT /api/devices/{id}  body {status: 1|0} + Bearer token (Sanctum)
    API->>MW: resolve token (personal_access_tokens, tokenable=user)
    MW->>DC: forward (guard user)
    DC->>DC: validate [status => required|boolean] (DeviceController.php:80-82)
    DC->>DB: Device::where(id)->where(user_id=auth()->id())->firstOrFail() (84-86)
    DC->>MQ: app(MqttService)->publish("devices/{device_number}/command", {status}) (88-91)
    MQ->>EMQX: new MqttClient(...) connect(publish(json, QoS1)) disconnect (MqttService.php:38-57)
    alt publish fails (log evidence: socket timeouts)
        EMQX-->>MQ: connect timeout, no broker reply
        MQ-->>DC: silently swallowed, \Log::error only (MqttService.php:64-66)
    end
    DC->>DB: $device->update([status => $request->status]) (93-96)
    DC->>App: 200 {status:true, message:"Command sent successfully"} (98-101)
```
> **rev. 2026-10-31:** the diagram above is the pre-fix trace. Post-fix, a broker publish failure short-circuits at step 5 → **503 response, no DB write**; step 6 only runs after a successful publish, and the message is now `"Command published successfully"`.

**File references (active code):**
- Route: `PUT api/devices/{device}` → `DeviceController@toggle` (`routes/api.php:29`; note it maps PUT to `toggle`, while `update()` at `DeviceController.php:215-223` is **not routed** and contains a live `dd($device)`).
- Yes, validation inline in controller: `'status' => 'required|boolean'` (`DeviceController.php:80-82`).
- Ownership: lines 84–86.
- Publish topic: `` devices/{$device->device_number}/command `` with payload `{"status": $request->status}` (lines 88–91). Connection config: `config/mqtt.php` (host/port/clientId creds from `.env`; `qos = 0`, `retain = false` keys exist but are **not used** in the active codepath — QoS is hardcoded `1` at `MqttService.php:55`, retain is not set).
- DB write (rev. 2026-10-31: post-fix lines 113–115): previously `lines 93–96` written unconditionally after the publish attempt (`connection` commented out), producing a **"fire-and-forget" write-ahead** of the device actuator — **this is now conditioned on a successful publish**.
- Response (rev. 2026-10-31: post-fix message is `'Command published successfully'`, same `{status, message}` shape): previously raw `response()->json(['status' => true, 'message' => 'Command sent successfully'])` (lines 98–101) — *the `status` field here is a boolean success flag, **not** the device state* — an API-contract trap (wording fixed, semantics still "published/accepted", not "relay confirmed").
- Failure semantics (rev. 2026-10-31: **fixed**): `MqttService` used to catch every `Throwable`, log it and return void (`MqttService.php:64-66`), so `toggle` **always reported success to the client** — confirmed by log history: while `storage/logs/laravel.log` records 40+ `MQTT publish failed ... Connection timed out` entries (timestamps 2026-09-09 → 2026-10-31), the corresponding toggles still wrote "ON/OFF" to `devices.status` and returned 200. Post-fix, `MqttService` re-throws and `toggle` returns **503 + no DB write** (also note: the externally-hardened file re-throws before this fix task; the pre-fix audit text describes the original swallow version).

### 6.2 ESP receiving or polling commands

- ❓ **Not implemented in this repo.** There is **no ESP/device-facing HTTP endpoint**: no route accepts device identity instead of a Sanctum token, no `X-Device-*` header handling, no device-token issuance (§4.2). The only inferred device contract is **broker-specific**: the ESP is expected to *subscribe to `devices/{device_number}/command`* on the EMQX Cloud broker and act on payload `{"status": bool}` — topic naming is defined by `DeviceController::toggle` line 88 and payload by lines 89–91. **Whether ESP firmware actually does this cannot be verified from this repository** (no Arduino/ESP files exist anywhere in the project). A legacy naming scheme visible only in commented-out code differs (`DeviceController.php:41-52`: topics ` device/{id}/set ` and ` device/{id}/status `) — treated as dead history, not an active contract.
- ❓ Message schema: only `{"status": bool}` is published today; no other payload keys (verified from active code).

### 6.3 ESP → backend status / telemetry reporting

- ❌ **No path exists** (HTTP or MQTT). No HTTP ingestion route, and `MqttService` contains **no `subscribe()` call anywhere** (the only match for `->subscribe(` is a commented-out sketch inside `DeviceController` lines 54–67 that calls a forever-blocking `$this->mqtt->loop(true)` — impossible to serve over a PHP-FPM request cycle). Verified by repo-wide grep.
- Consequently: `devices.connection` has **no writer** and `works` has **no writer** in this codebase (§4.4) — the analytics features read data that is currently only producible externally (manual SQL or an unknown external process — ❓ unknown).
- ❌ There is no retained flags / LWT wiring in `MqttService` (active publish call passes QoS only).

### 6.4 Mobile app retrieving a device's status (✅ traceable)

- `GET /api/devices` — own list w/ `user` eager-loaded (`DeviceController::index` 143–154 → `DeviceResource`). Response envelope via `ApiResponse::sendResponse`.
- `GET /api/devices/{device}` — device + per-day analytics (`show` 177–202). ACL gap: works for any authenticated user on any device id.
- `GET /api/devices/check/{device_number}` — returns just `data.status` bool (`check` 103–108). ⚠️ When no device matches, `$device` is `null` and reading `$device->status` throws `Attempt to read property on null`, surfacing as **HTTP 500** (caught by the generic handler `bootstrap/app.php:29-48`). Also reachable by any authenticated user, regardless of ownership (§9.3).

---

## 7. API Documentation (verified as registered)

Route base: API prefix `/api` (Laravel 11 automatic, `bootstrap/app.php:16`); admin routes additionally prefixed `api/admin/` + names `api.admin.*` (`bootstrap/app.php:20-24`). Auth fail code = 403 (`ApiResponse::errorResponse` default). Generic response envelope = `{"status": bool, "message": string, "data": mixed}` (`app/Trait/ApiResponse.php`).

### 7.1 `routes/api.php` (15 routes)

| # | Method | Route | Controller@action | Middleware | Params / validation | Response data |
|---|---|---|---|---|---|---|
| 1 | POST | `/api/register` | `AuthUserController@register` | none (public) | `UserRegisterRequest`: name required, email, password min:8 confirmed, phone min:11, address | `UserResource` (includes `otp`!, token absent) |
| 2 | POST | `/api/login` | `AuthUserController@login` | none | **Unvalidated** `$request->all()` (`AuthUserController:37`) | `UserResource` incl. `token` (`AuthService.php:68`), `otp` |
| 3 | POST | `/api/verify-otp` | `AuthUserController@verifyOTP` | none | Unvalidated `email`, `otp` supplied as args (lines 42-47) | message only |
| 4 | POST | `/api/forget-password` | `AuthUserController@forgetPassword` | none | Unvalidated `email` | message |
| 5 | POST | `/api/reset-password` | `AuthUserController@changePassword` | none | Unvalidated `email`, `password` (`AuthService:91-97` — **no OTP verification**) | message |
| 6 | POST | `/api/resend-code` | `AuthUserController@resendCode` | none | Unvalidated `email` | message |
| 7 | GET | `/api/profile` | `AuthUserController@profile` | `EnsureUser` | — | `UserResource` |
| 8 | PUT | `/api/profile` | `AuthUserController@updateProfile` | `EnsureUser` | `UserUpdateRequest` (name/email unique/phone/address/password confirmed/image ≤2KB) | message; image via `UploadFileService` → `public` disk paths `uploads/images/users` (`AuthService:113-145`) |
| 9 | POST | `/api/logout` | `AuthUserController@logout` | `EnsureUser` | deletes current access token (`AuthService:72-78`) | message |
| 10 | GET | `/api/devices` | `DeviceController@index` | `EnsureUser` | — | `DeviceResource[]` (own devices + loaded `user`) |
| 11 | GET | `/api/devices/{device}` | `DeviceController@show` | `EnsureUser` | `date` optional query (`Y-m-d`, unrestricted format) | `DeviceResource` with `works` filtered by date + computed `daily_analysis` |
| 12 | POST | `/api/devices` | `DeviceController@store` | `EnsureUser` | `DeviceRequest` (`device_number` required unique, `name` sometimes) | message |
| 13 | PUT | `/api/devices/{device}` | `DeviceController@toggle` | `EnsureUser` | inline `status required|boolean` | `{"status":true,"message":"Command published successfully"}` (rev. 2026-10-31; failure path: 503 `{"status":false,"message":"Device command could not be delivered. Please try again."}`) |
| 14 | DELETE | `/api/devices/{device}` | `DeviceController@destroy` | `EnsureUser` | — | message («unassign» only, does not delete row) |
| 15 | GET | `/api/devices/check/{device_number}` | `DeviceController@check` | `EnsureUser` | path string | `data.status` bool; 500 if unknown number (§6.4) |

(`routes/api.php:12-33`; commented-out legacy line 32 `POST /devices/{deviceId}/control`.)

### 7.2 `routes/admin.php` (mounted at `/api/admin/`, names `api.admin.*`)

| # | Method | Route | Controller@action | Middleware | Notes |
|---|---|---|---|---|---|
| 16 | POST | `register` | `AuthAdminController@register` | none | `AdminRegisterRequest`; **no admin model verification gate** (§3.3) |
| 17 | POST | `login` | `AuthAdminController@login` | none | `AdminResource` on success |
| 18 | POST | `verify-otp` | `AuthAdminController@verifyOTP` | none | same generic service |
| 19 | POST | `forget-password` | `AuthAdminController@forgetPassword` | none | **returns the OTP in the response** (line 51) |
| 20 | POST | `/api/reset-password` | `AuthAdminController@changePassword` | none | same no-OTP issue |
| 21 | POST | `resend-code` | `AuthAdminController@resendCode` | none | inline email validation (84–89); returns OTP (93) |
| 22 | GET/PUT | `profile` | `AuthAdminController@profile/@updateProfile` | `EnsureAdmin` | updateProfile unvalidated `$request->all()` |
| 23 | POST | `logout` | `AuthAdminController@logout` | `EnsureAdmin` | |
| 24 | GET/… | `categories` apiResource (6 verbs) | **`CategoryController`** | `EnsureAdmin` | ❌ **Fatal: class does not exist** in codebase → any access → `Target class does not exist` (Laravel container error → 500 via global handler). Additionally, **no `categories` migration exists** (`Category` model → table is absent) |
| 25 | GET | `devices` | `DeviceController@allDevices` | `EnsureAdmin` | All devices incl. `user` |
| 26 | POST | `devices` | `DeviceController@store` | `EnsureAdmin` | Writes `user_id = Auth::id()` → **Admin↔user FK corruption** risk (§4.3) |

(`routes/admin.php:1-33`.)

### 7.3 `routes/web.php`

| Method | Route | Action | Note |
|---|---|---|---|
| GET | `/` | view `welcome` | static blade |
| **GET** | **`/test`** | `Artisan::call('migrate:fresh')` (lines 11–13) | ⚠️ **Publicly reachable destructive endpoint** — wipes/recreates the whole DB on a GET. No auth. Verified. |
| GET | `/up` | framework health route | declared in `bootstrap/app.php:18` |
| (commented) | `storage:link` | line 13 commented | |

---

## 8. Real-time Readiness / Existing Technologies (explicitly verified)

| Candidate | Present? | Evidence |
|---|---|---|
| MQTT pub (broker client) | ✅ **Yes, in active code** | `php-mqtt/client v2.3.1` (`composer.lock:2649`); `config/mqtt.php`; `app/Services/MqttService.php`(rev. 2026-10-31: lines 1–64, QoS 1 enforced); invoked by `DeviceController::toggle` (line 89 pre-fix; 93 post-fix) |
| MQTT subscribe / long-running ingestion | ❌ | No `subscribe()` in active code (only commented sketch `DeviceController.php:54-67`); no artisan command for it (`routes/console.php` only has `inspire`) |
| `php-mqtt/laravel-client` integration package | ❌ | Not in `composer.json`/`composer.lock`; the raw `PhpMqtt\Client` is instantiated ad hoc |
| WebSocket / Reverb / Pusher | ❌ | No packages (`composer.json` lines 8–22); no `ShouldBroadcast`/Broadcast/Reverb/Pusher strings anywhere in `app/` (grep verified). `BROADCAST_CONNECTION=log` (`.env:37`) is Laravel default, unused |
| Laravel broadcasting events | ❌ | Zero `ShouldBroadcast`, no `app/Events` classes, no `Broadcast::channel` in `routes/channels.*` (config absent) |
| Redis | ❌ | Default `.env.example` Redis block exists but unused: `CACHE_STORE=database`, `REDIS_PASSWORD=null`; no Redis client usage in code |
| Queue usage | ⚠️ **Infrastructure exists, unused** | `QUEUE_CONNECTION=database` (`.env:39`); `jobs/job_batches/failed_jobs` migrations exist (`0001_01_01_000002_create_jobs_table.php`); ❌ no `app/Jobs`, no `dispatch()` anywhere (grep verified). The queue worker only runs via the composer `dev` script (`composer.json:54`) |
| Scheduler / scheduled tasks | ❌ | `routes/console.php:8-10` only registers `inspire` (with `->hourly()` decoration). Nothing scheduled. No Kernel file (Laravel 11) |
| Existing polling mechanisms | ⚠️ **Client-driven only** | Pull endpoints `GET /api/devices` / `show` / `check` regressively serve state; no cache/precompute; no `Cache` usage in `app/` |
| Background workers | ⚠️ `queue:listen` dev script only | see Queue row |
| Message broker records/config | ✅ EMQX Cloud TLS creds exist in `.env:68-72` | Broker connectivity **currently failing** per logs (§6.1) |
| FCM/push to mobile | ⚠️ schema only | `users.fcm_token` column + `fcm_token` fillable; no notification classes; never updated by any endpoint |
| SSE / long-poll on Laravel side | ❌ | none |

**Runtime evidence (`storage/logs/laravel.log`):** dozens of identical entries between `2026-09-09` and `2026-10-31 09:43:26`: `local.ERROR: MQTT publish failed: [1000] Establishing a connection to the MQTT broker failed: Socket error [110]: Connection timed out`. Conclusion: the MQTT publish path is exercised in the live environment **and currently cannot reach the broker** (causes: ❓ unknown from repo — network/firewall/host capability, broker spec, etc.).

---

## 9. Security & Reliability Findings

### 9.1 API authentication

| Item | Verdict | Evidence / notes |
|---|---|---|
| Token scheme | ✅ Sanctum bearer tokens, `personal_access_tokens` unique `token`, hashed by framework | `AuthService.php:68`; tokens not stored in plaintext by Sanctum internals |
| Token expiration | ❌ `expiration => null` (`config/sanctum.php:51`) — tokens live forever |
| Forced single-session on login | ✅ `tokens()->delete()` before create (`AuthService.php:67`). Side effect: **any concurrent session is killed by every login** |
| Abilities | ❌ Not enforced (`['app:all']` never checked) |
| `/logout` | ✅ deletes only the current token (`AuthService.php:75`) |
| Transport | ❓ HTTPS termination/`APP_URL=http://localhost` (`.env:6`) — deployment concern unknowable here |

### 9.2 Device authentication

| Item | Verdict | Notes |
|---|---|---|
| Device-unique credential | ❌ None. Only `device_number` (public-ish identifier) | §4.2 |
| Device-protected endpoints | ❌ No device-scope endpoints/auth at all | all routes require human guard or nothing |
| Broker ACLs (per-device topics) | ❓ | EMQX Cloud-side; can't be inspected from here. Shared `MQTT_USERNAME` in `.env` suggests **all devices may use the same broker identity** (❓ unknown; no ESP artifacts in repo) |

### 9.3 Authorization / ownership

| Endpoint | Ownership enforced? | Evidence |
|---|---|---|
| `GET /api/devices` | ✅ | `index` filters by `auth()->id()` |
| `PUT /api/devices/{id}` (toggle) | ✅ | `toggle` where-user_id + firstOrFail |
| `GET /api/devices/{id}` (show) | ❌ **IDOR** | `show` has no filter; exposes `DeviceResource.userData` (owner name/email/phone → IDOR to PII) |
| `DELETE /api/devices/{id}` | ❌ **IDOR** | Any authed user can detach ANY device (`destroy` lines 225–233) |
| `GET /api/devices/check/{device_number}` | ❌ | Any authed user can probe/learn any device's status/existence; plus 500 on unknown |
| Admin devices | ✅ intended admin scope | `allDevices` |
| Admin `POST /api/admin/devices` | ⚠️ FK logic bug | stores `Auth::id()` (admin id) into `user_id` FK→users (§4.3) |
| Role model | ❌ | users and admins split by table; no roles/permissions/abilities |

### 9.4 Input validation & mass assignment

| Item | Verdict | Notes |
|---|---|---|
| Login/verify-otp/forget/reset/resend (user + admin) | ❌ unvalidated | controllers pass `$request->all()` / raw args; missing keys cause engine-level warnings/500s |
| `DeviceRequest` | ✅ but weak | `device_number` `required|string` unique — no `min:`/pattern; `name` no max |
| `UpdateDeviceRequest` | ✅ but dead-routed | validated shape never reached by a route |
| `show` `date` query param | ❌ | `date` parsed by Carbon with no format rule → arbitrary strings → Carbon exceptions → 500 |
| `Device::create($validated)` | ✅ low risk | device table only; fillable constrained; `user_id` overwritten post-validation in controller (`store` lines 207-210) |
| Mass assignment risk generally | ✅ low | `fillable` arrays all present; hidden `password`/`remember_token` |
| Image upload | ✅ validated (`image|max:2048`), `UploadFileService` stores on `public` disk |

### 9.5 Rate limiting / abuse controls — ❌ **All missing**

- No `RateLimiter::for`, no `throttle:` middleware in routes (verified by grep).
- OTP endpoints (`resend-code`, `verify-otp`, `login`) are unthrottled; no OTP expiry/attempt counters (`AuthService` has none; verification by equality only).
- Password resets unthrottled (`Auth & passwords` config exists in `config/auth.php:106-113` but is unused by the implemented flow — it uses the OTP column instead).
- **Password reset is effectively authentication bypass:** `/api/reset-password` needs only email (`AuthService:91-97`). ❗ Critical.

### 9.6 Concurrency / race conditions

| Item | Verdict |
|---|---|
| Toggle read-then-write without any DB lock/transaction | ✅ **Verified as unserialized** — no `lockForUpdate`, no `transaction`, no compare-and-swap in `DeviceController::toggle` (two concurrent toggles can interleave reads/writes; last write wins) |
| No dedupe key / idempotency / ack behind QoS-1 publish | ❌ Each toggle is a fresh publish; double-taps produce concurrent publishes with no ordering guarantee. Every request used the same constant client id `laravel_backend` (`config/mqtt.php:8`) — **(rev. 2026-10-31: the client id now gets a `-<uuid>` suffix per call, so the shared-constant concern at the PHP layer is resolved; broker-side identity still shared, ❓)** |
| Device claim (`device_number` unique + create) | Unique collision → `QueryException` (SQLSTATE message) surfaces as generic **500** via the global handler, not a friendly 409 |
| Register/OTP path (concurrent `register`/`resend-code` for one email) | ⚠️ Same unserialized pattern — last writer wins on `otp` |

### 9.7 Error handling, logging, monitoring

| Item | Verdict | Evidence |
|---|---|---|
| Central handler → JSON `{status, message}` | ✅ | `bootstrap/app.php:29-48`; Validation → 422 (message joined from fullBag in FormRequests), NotFound binds → 404, all else → **500 with `$exception->getMessage()`** |
| Detail leakage | ⚠️ | 500 messages include DB/config text; `APP_DEBUG=true` in `.env:4`; `APP_ENV=local` (line 2) |
| Logging | ⚠️ Basic | Single Laravel `stack/single` file; only MQTT failures observed in `storage/logs/laravel.log`; no structured per-request logs, no metric/alerting system in repo |
| Connectivity monitoring | ❌ | No check jobs, no heartbeat, no broker health probe; publish failures are only visible in a log file |
| `GET /test` route | ❗ | publicly destructive `migrate:fresh` (§7.3) |

### 9.8 Initialization & destructive ops

- `routes/web.php:11-13` is a **public one-liner database wipe** (`Artisan::call('migrate:fresh')`). Verified. Highest-priority removal candidate (flag only).

---

## 10 MQTT Integration Assessment (grounded strictly in the current architecture)

> Context: the backend **already publishes** to an EMQX Cloud broker during `toggle`. The target state would be a closed loop: app ↔ backend ↔ devices, plus status ingestion. Everything below maps onto existing seams.

### 10.1 What already exists and is reusable

| Asset | Location | Role in a full MQTT loop |
|---|---|---|
| Broker connection (host, TLS port 8883, username/password, clientId) | `config/mqtt.php` + `.env:68-72` | Reuse as-is. The `ConnectionSettings` block in `MqttService` (lines 44–51) already enables TLS with peer verification, 60 s keepalive, 10 s connect timeout. Give **each process a distinct clientId** — the static one is currently reused per request **(rev. 2026-10-31: each call now appends `-<uuid>`, satisfying the distinct-clientId demand)** |
| Publish service | `app/Services/MqttService.php:35-67` | Keep as the single publish entry point, but make it return success/failure instead of swallowing exceptions (lines 64–66) **(rev. 2026-10-31: done — errors are re-thrown; toggle maps them to 503)** |
| Topic convention | `devices/{device_number}/command` with payload `{status: 0|1}` (`DeviceController:88-91`) | Keep, and add companion topics (e.g. `devices/{number}/status`, `devices/{number}/connection`) derived from the same naming scheme |
| State columns | `devices.status`, `devices.connection` + `DeviceResource` mapping | The MQTT ingestion path would write exactly these columns — the mobile read/poll API needs **no data-model change** |
| History table | `works` (`device_id, timer, status, created_at`) | Natural store for ingested state transitions; adding ingestion finally gives this table the writer it lacks |
| Analytics | `DeviceAnalyticsService::daily` | Benefits automatically once `works` receives rows |
| Queue infrastructure | `database` queue driver, jobs tables, `queue:listen` in the composer `dev` script | Ready to decouple publishes (and ingestion persistence) from HTTP request cycles; currently unused by any code |
| Device/manual status field | `devices.status` (immediate write in `toggle`) | Would become the *expected* state, while ingested `devices/{#}/status` reflects the *actual* state |
| Sanctum token infra | `personal_access_tokens` | ❌ **NOT reusable for the ESP** — devices have no identity (no token/secret columns, no endpoints). A device-authentication layer (per-device credential, provisioning flow, or broker-ACL identity) is entirely new work |

### 10.2 Integration points for an MQTT client in the PHP backend

1. **Command publishing — `MqttService` (existing):** `DeviceController::toggle` is the only publisher today. It must surface success/failure (currently lines 64–66 swallow all errors); persisting `devices.status` should follow a *successful* publish (or move behind the queue) so the DB never claims an unexecuted command. **(rev. 2026-10-31: partially implemented as specified here — re-throw + write-after-success + 503 are in place; queue-decoupled publishing is not (out of scope))**
2. **Persistent subscriber process (new):** a long-running Artisan command (e.g. an `app/Console/Command` calling `MqttClient->subscribe(...)`) for ` devices/+/status ` and ` devices/+/connection `, running `$client->loop(true)` — the commented-out sketch at `DeviceController.php:54-67` already shows the intended shape in code. Handlers would: (a) resolve `Device` by unique `device_number`; (b) update `devices.status`/`devices.connection`; (c) insert `works` rows on transitions (finally giving the analytics its data source); (d) log anomalies. Since this runs outside HTTP request cycles, it needs a supervisor/worker process — ❓ deployment target unknown from this repo.
3. **Device-side status & LWT:** the ESP (not part of this repo) would publish its state and be configured with an MQTT Last Will on the connection topic so `devices.connection` turns false on ungraceful disconnects — configuration lives broker-side, ❓ not verifiable here.
4. **Queue decoupling (optional first step):** `MqttService::publish` is synchronous inside HTTP today; moving it into a queued job (tables and worker script already exist; `QUEUE_CONNECTION=database`) keeps toggle latency stable and allows QoS-1 retries.
5. **Push to mobile (optional later step):** none of the broadcasting stack exists (§8) — `BROADCAST_CONNECTION=log` is inert, no Pusher/Reverb/Redis. `users.fcm_token` is schema-ready but has zero notification code today. Until then the mobile app must keep polling `GET /api/devices` / `show` / `check`.

### 10.3 Publisher / subscriber mapping (proposed, derived from existing code seams)

| Message | Direction | Who writes it | Mechanism | Status today |
|---|---|---|---|---|
| `devices/{#}/command` `{"status": 0|1}` | Backend → device | `DeviceController::toggle` via `MqttService::publish` | HTTP PUT → per-request MQTT session | ✅ **Exists** (currently failing at connect, per logs) |
| `devices/{#}/status` | Device → backend | ESP firmware (❓ not in this repo) | subscription → update `devices.status`, insert `works` | ❌ No subscriber exists |
| `devices/{#}/connection` (or MQTT Last Will) | Device → backend | ESP / broker LWT config (❓) | subscription → update `devices.connection` | ❌ No writer exists |
| Optional broadcast to app | Backend → app | backend (would need Reverb/Pusher or FCM) | ❌ nothing installed; purely future work | ❌ |

### 10.4 What must change (code-level list — for planning only; NOT implemented)

1. `MqttService::publish` must surface success/failure (return a boolean or throw); `toggle` must **not** persist `devices.status` when the publish fails (the log evidence shows this happening now). **(rev. 2026-10-31: ✅ IMPLEMENTED — service re-throws; toggle returns 503 and skips the status write; see Revision log)**
2. Add a subscriber command (e.g. `mqtt:listen`) with `$client->loop(true)` + per-topic handlers; update `devices` keyed by the unique `device_number`, and insert `works` rows on transitions.
3. New device provisioning/identity scheme (per-device credentials or broker ACL tokens) — the widest gap, since **no device identity exists**.
4. Rate limiting + OTP-flow corrections + device tokens stay outside MQTT scope but intersect the device-auth design.
5. Persist `connection` via the subscriber; define the semantics of the two booleans (`status` = commanded/intended, `connection` = alive) since `UpdateDeviceRequest` already anticipates both but nothing writes them today.
6. Decide the fate of the `check` endpoint: it remains the HTTP polling fallback, but becomes redundant once status flows are real-time.
7. Add `works` ingestion — analytics currently read a table with no code-driven writer (§4.4).

### 10.5 Mermaid diagram of proposed full-loop MQTT flow (**proposal — not present in code**)

```mermaid
flowchart TB
    subgraph M["Mobile App"]
        A1["toggle: PUT /api/devices/{id}"]
        A2["poll or subscribe"]
    end
    subgraph L["Laravel backend — existing + proposed additions"]
        S1["DeviceController::toggle (exists)"]
        S2["MqttService::publish (exists, publish-only)"]
        S3["NEW: mqtt:listen artisan command with loop(true)"]
        S4[("devices", "works" tables)]
    end
    subgraph B["EMQX Cloud broker — TLS :8883"]
        T1{{"devices/+/command"}}
        T2{{"retained: devices/+/status"}}
        T3{{"devices/+/connection (LWT)"}}
    end
    subgraph E["ESP smart plug — firmware NOT in this repo"]
        D1["subscribe command"]
        D2["apply relay state"]
        D3["publish status + LWT"]
    end
    A1 --> S1 -->|"publish (QoS1)"| S2 --> T1 --> D1 --> D2 --> D3 --> T2 --> S3 --> S4
    D3 --> T3 --> S3
    A2 -. "current fallback: GET /api/devices" .-> S4
    S3 -. "needs push layer (none installed)" .-> A2
```

---

## 11. Missing Information & Unresolved Questions

1. **ESP firmware / model:** No hardware code lives here. The ESP model, its MQTT (whether it exists as a subscriber to `devices/{device_number}/command`), its reporting cadence, and its template are ❓ entirely unknown (repository contains no Arduino/C++ and no firmware docs). The only contract hint is the active publish topic/payload.
2. **How `works` rows are created today:** No code writes them. Possibly manual seeding/SQL from an external process; ❓ unknown.
3. **Who writes `devices.connection`:** Same as above; no writer in code (only validation scaffolding), and no subscriber — ❓ unknown.
4. **Broker access-control/ACL design:** EMQX Cloud side not in this repo: whether devices use per-device credentials and whether the shared `MQTT_USERNAME` is scoped; whether clients can publish to each others' topics — ❓ unknown.
5. **Deployment target / hosts**: `.env` DB host points to localhost `127.0.0.1` while the DB name/username look like a shared-hosting account (`u885344300_home_hub`); Laravel serving environment (PHP-FPM? Docker?), where the persistent subscriber would run, and whether outbound TLS 8883 is permitted (the timeouts suggest an egress/policy issue) are ❓ unknown.
6. **`MQTT_PORT=8883  # 1883` inline comment:** env-parser behavior around that trailing comment may or may not strip — flag as ❓ uncertain parsing hazard worth validating.
7. **Mobile app contract:** endpoints exist, but the app's interpretation of `status` (boolean vs the `status` success flag on `toggle`) and whether the app polls `check` are ❓ unknown.
8. **CORS deployment value:** not configured (Laravel 11 default CORS middleware handling applies); ❓ what the actual production domain list is, unknown.
9. **Admin FCM intent:** `Admin::routeNotificationForFcm()` (`app/Models/Admin.php:27-30`) returns `$this->fcm_token`, but the column is not in the `admins` migration (nor fillable — line 24 commented out), so admin push is intrinsically non-functional — ❓ intent unclear.
10. **Sanctum stateful-spa usage:** whether any SPA cookie flow was planned; the `guard: ['web']` default is standard — ❓ intent.

---

## 12. Exact File Reference Index (all findings)

**Framework / boot / routing**
- `composer.json` (§2.2, esp. lines 9–13, 52–55)
- `composer.lock` (laravel/framework v11.48.0 -> line 1057; laravel/sanctum v4.3.0 -> 1331; php-mqtt/client v2.3.1 -> 2649–2704)
- `bootstrap/app.php` 13–25 routing incl. admin prefix mount; 28–48 exception → JSON
- `bootstrap/providers.php` — only `AppServiceProvider`
- `public/index.php` 18–19 — front controller
- `config/auth.php` 39–52 guards; 71–84 providers; 106–113 default password broker (unused flow)
- `config/sanctum.php` 38 guard list; 51 expiration
- `config/mqtt.php` (whole, incl. qos/retain keys unused)
- `config/database.php` 20 defaults; 34–43 sqlite; 45–63 mysql
- `config/services.php`, `.env` 24–29 DB; 37 broadcast; 39 queue; 51 mail; 68–72 MQTT
- `.env.example` 24 sqlite default
- `package.json`, dev-only UI scaffolding

**Auth (features verified)**
- `routes/api.php` 12–33 (all user routes + groups)
- `routes/admin.php` 1–33 (all admin routes, categories resource 26)
- `routes/web.php` 8 `welcome`; 11–13 destructive `migrate:fresh` route
- `routes/console.php` 8–10
- `app/Http/Middleware/EnsureUser.php` 19–28
- `app/Http/Middleware/EnsureAdmin.php` 19–28
- `app/Http/Controllers/Api/AuthUserController.php` 22–91 (uses `AuthService`, commented mail 31/53/89)
- `app/Http/Controllers/Api/AuthAdminController.php` 26–94 (OTP exposure 51, 93)
- `app/Services/AuthService.php` 15–33 helpers & OTP; 35–53 register; 55–73 login/logout; 80–89 verifyOTP (**loose compare; no expiry**); 91–97 changePassword (**no OTP check**); 99–106 forget; 108–145 profile/image upload
- `app/Http/Requests/*` (validation rule sets; `AdminUpdateRequest::authorize` hard-coded `false` → 403 whenever it would run; `UpdateDeviceRequest` dead-routed)
- `app/Models/User.php` (incl. fcm_token fillable), `app/Models/Admin.php` 26–30 push helper

**Devices & MQTT**
- `app/Models/Device.php` (relationship map; missing casts)
- `app/Models/Work.php`, `app/Models/Category.php`
- `database/migrations/2026_02_02_133819_create_devices_table.php` 14–22 (schema)
- `database/migrations/2026_02_02_142706_create_works_table.php` 15–21
- `database/migrations/0001_01_01_000000_create_users_table.php` 15–45 (users + password_resets + sessions)
- `database/migrations/2026_02_03_122959_create_admins_table.php` 15–27
- `database/migrations/2026_02_02_142202_create_personal_access_tokens_table.php` 15–25
- `database/migrations/0001_01_01_000002_create_jobs_table.php`, `0001_01_01_000001_create_cache_table.php` (queue/cache infra present)
- `app/Http/Controllers/Api/DeviceController.php` — commented constructor & toggle/listening 25–76; **`toggle` 78–102** (publish + DB state) — rev. 2026-10-31: `toggle` is now lines 79–121 with the 503/write-after-success flow, downstream methods shifted (+16 lines); `check` 103–108; `allDevices` 138–141; `index` 143–154; `show` (non-ownership legacy & active) 156–202; `store` 206–212; `update` (un-routed `dd()`) 215–223; `destroy` 225–233
- `app/Services/MqttService.php` — now lines 1–64: TLS connect/publish(QoS 1)/disconnect in `finally` with re-throw (rev. 2026-10-31; earlier audit text described the swallowed-exception version)
- `app/Services/DeviceAnalyticsService.php` 9–50 daily logic, hardcoded Africa/Cairo
- `app/Services/UploadFileService.php`
- `app/Http/Resources/DeviceResource.php` (mapping incl `daily_analysis` key)
- `app/Http/Resources/UserResource.php` (leaks `otp`)
- `app/Http/Resources/WorkResource.php`
- `routes/api.php` line 32 legacy comment; `DeviceController` 41–67 comments: ` device/{id}/set ` legacy topics
- `storage/logs/laravel.log` (evidence MQTT publish timeouts 2026-09-09 → 2026-10-31)
- `.env` 68–72 broker identity

**Analytics / history**
- `app/Http/Controllers/Api/WorkController.php` 20–31 (un-routed, `Auth::user()->devices()->first()->id` → null-crash if user owns none)
- `app/Models/Work.php`

**Misc dead/missing pieces**
- ❌ `App\Http\Controllers\Api\CategoryController` — imported by `routes/api.php:10` (unused) and `routes/admin.php:9` (routed) but **does not exist**
- ❌ `mail.index` blade required by `app/Mail/AuthMail.php:49`
- ❌ `ValidatePasswordUpdate` rule (`app/Rules/ValidatePasswordUpdate.php`) — no usage found (clipboard-guard helper)
- ✅ seeders/factories/data — only scaffold (`database/seeders/DatabaseSeeder.php` builds Test User; `UserFactory` standard)

---

### Appendix A — Audit scope statement (read-only; no remediation applied)

None applied. This audit is read-only; the report's purpose is architectural understanding and readiness mapping, not remediation.

---

## Final Note on Verification Discipline

- Everything above labeled ✅/❌/⚠️ maps to specific files & line numbers in this workspace.
- External in this audit: the actual ESP firmware, broker ACL/session configuration, mobile app behavior, and hosting/network topology. All flagged ❓ in §11.
- The codebase was not run, linted, migrated, or modified in any way.
