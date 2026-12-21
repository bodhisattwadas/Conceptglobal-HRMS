# Phase 0 Discovery Report — HRMS QR Attendance Extension

**Date:** 2026-12-21  
**Repository:** `Conceptglobal-HRMS`  
**Baseline Commit:** `f06edbe6` on branch `main` (synced with `origin/main`, clean working tree)  
**Scope:** Read-only repository, attendance pipeline, and cPanel hosting audit prior to Phase 1 implementation.

---

## 1. Repository & Toolchain Inventory

### 1.1 Git & Documentation Baseline
- **Branch:** `main` at `f06edbe6` (`feat: Support full payslip snapshot editing and company header resolution`).
- **Repository guidelines:** Root `AGENTS.md` defines PSR-4 Laravel 13 conventions, 4-space indentation, LF line endings, PHPUnit 12 tests (Feature vs Unit), Laravel Pint formatting (`./vendor/bin/pint`), and prohibition against committing `.env`, local databases, or secrets.
- **Module docs:** `docs/AGENTS_attendance_and_leaves_module.md` documents the existing Attendance & Leaves module, along with module notes for employee DB, HR administration, loans, payroll, timesheets, and WFH.

### 1.2 Runtime, Packages & Build System
| Component | Verified Value | Source |
|---|---|---|
| Framework | `laravel/framework` `13.46.0` (`^13.8`) | `composer.json` / `composer show` |
| Required PHP | `^8.3` | `composer.json` |
| Local PHP CLI | `8.5.5` (NTS x64) | `php -v` |
| Local PHP Extensions | `bcmath`, `ctype`, `curl`, `exif`, `fileinfo`, `gd`, `intl`, `mbstring`, `mysqli`, `openssl`, `PDO`, `pdo_mysql`, `pdo_sqlite`, `session`, `xml`, `zip`, `zlib` (`imagick` **not** installed locally) | `php -m` |
| Other Composer Direct Deps | `barryvdh/laravel-dompdf` `3.1.2`, `laravel/tinker` `3.2.0` (`laravel/sanctum` **not** installed) | `composer show --direct` |
| Dev / Test Tools | `phpunit/phpunit` `12.5.48`, `laravel/pint` `1.32.3`, `mockery/mockery` `1.6.15`, `laravel/pao` `1.1.6` | `composer show --direct` |
| Node / npm (local) | Node `v24.14.1`, npm `9.8.1` | `node -v`, `npm -v` |
| Frontend Build | Vite `8.0.0`, `laravel-vite-plugin` `3.1`, Tailwind CSS `4.0.0` (Blade views; no Vue/React/Ionic currently installed) | `package.json`, `vite.config.js` |

### 1.3 Baseline Test Suite
- **Command executed:** `php artisan config:clear; php artisan test`
- **Result:** **Passed** — `193` tests, `193` passed, `0` failed, `2,337` assertions, duration `23,796 ms`.
- **Test DB config:** `phpunit.xml` uses `DB_CONNECTION=sqlite` (`:memory:`), `SESSION_DRIVER=array`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`.
- **Concurrency testing note:** SQLite `:memory:` does **not** verify InnoDB `SELECT ... FOR UPDATE` row-locking semantics across concurrent connections. Neither `mysql` nor `mariadb` CLI is currently on PATH locally; a local/Docker MySQL or MariaDB instance (or dedicated isolated MariaDB test schema) must be used to validate Phase 2/3 race tests (`Q02`, `Q03`, `Q04`, `Q12`).

---

## 2. Authentication, Authorization & Organization Model

### 2.1 Authentication & Sessions
- **Guard & Provider:** Default `web` guard (`session` driver, `eloquent` provider using `App\Models\User`) in `config/auth.php`.
- **Login Identifier & Hashing:** `email` + `password` (`bcrypt`, `BCRYPT_ROUNDS=12`, `'password' => 'hashed'` cast on `User`). No MFA or SSO is currently configured.
- **Session Configuration (`config/session.php`, `.env.example`):**
  - `SESSION_DRIVER=database`, `SESSION_LIFETIME=120`, `SESSION_ENCRYPT=true`, `SESSION_HTTP_ONLY=true`, `SESSION_SAME_SITE=lax`, `SESSION_SECURE_COOKIE=true` in production.
  - `AppServiceProvider` enforces `URL::forceScheme('https')` in production.
  - `config/trustedproxy.php` reads `TRUSTED_PROXIES` (`*` in `.env.example`).
- **Rate Limiting (`AppServiceProvider`):**
  - `login`: 5/min by `email|ip`
  - `desktop-login`: 5/min by `email|ip`
  - `desktop-api`: 60/min by hashed bearer token or IP
- **Account Active/Disabled Enforcement:**
  - `SessionController::store()` checks `$user->employee !== null && ! $user->employee->is_active` at login and logs out/invalidates if inactive.
  - `App\Http\Middleware\EnsureActiveEmployee` re-checks `employee.is_active` on every authenticated request; invalidates session and returns HTTP `403` JSON when `$request->expectsJson()` is true.
- **Existing Non-Browser API Auth (`routes/api.php`):**
  - `App\Http\Controllers\Api\DesktopTimesheetController` uses a single SHA-256 hashed bearer token stored on `users.desktop_api_token_hash` (30-day rolling TTL).
  - **Constraint:** The QR attendance extension must **never** reuse `desktop_api_token_hash`, as doing so would invalidate active Python desktop timesheet sessions. Same-origin web/PWA will use the `web` session guard + CSRF; Phase 8 Capacitor native apps will use dedicated multi-device tokens (Sanctum or a dedicated `attendance_app_tokens` table with abilities, expiry, device labels, and revocation).

### 2.2 User ↔ Employee Mapping & Roles
- **Identity Mapping:** `employees.user_id` is a nullable `unique` foreign key to `users.id` (`nullOnDelete()`). `User::employee()` is `HasOne`. A `super_admin` user may exist **without** a linked `Employee` record (`AttendanceController::resolveOptionalEmployee()` returns `null` for such admins).
- **Access Levels (`users.access_level`):** Two values: `super_admin` and `employee`.
- **Granular Permissions (`users.module_permissions`):** Nullable JSON array on `users`, checked via `User::hasModulePermission(string $permission)` (returns `true` automatically for `super_admin`) and `User::hasAnyModulePermission(array $permissions)`. Currently used in `EnsureAccessLevel` for `payroll.*` and `loans.*`.
- **Policies:** `app/Policies/` does not currently exist; authorization is enforced via middleware (`access:super_admin`, `access:employee`) and controller checks (plus `reporting_manager_id` check for attendance regularization approval).
- **Planned Permission Extensions (Additive):**
  - Reuse `users.module_permissions` with explicit attendance-app capabilities:
    - `attendance.station.operate` (start/stop assigned station, display/poll QR, view live counts)
    - `attendance.station.revoke` (security-revoke active session and pending capture grants)
    - `attendance.station.manage` (create/edit/disable stations)
    - `attendance.captures.view` (view private captured selfies for authorized scope)
  - Enforce server-side Laravel Policies (`app/Policies/`) on every attendance-app endpoint, station, session, capture, and image read.

### 2.3 Organization & Scope Hierarchy
- **Tables:** `companies`, `departments`, `company_department`, `job_positions`, `company_job_position`, `employees`, `employee_work_information`.
- **No `branches` table exists:** `employee_work_information` links each employee (1:1 unique FK) to `company_id`, `department_id`, `job_position_id`, `reporting_manager_id`, plus free-text `work_location`, `timezone`, and `is_active`.
- **Scoping Decision:** `attendance_stations` will scope by `company_id` (FK to `companies.id`) with an optional `location_label` string. Employees may only scan active stations matching their active `employee_work_information.company_id` (or explicitly configured company scope).

---

## 3. Existing Attendance Write Path & Business Rules

### 3.1 Existing Routes (`routes/web.php`)
- **Super Admin (`access:super_admin`):**
  - `POST /attendance/records` → `AttendanceController@storeRecord` (manual HR entry)
  - `GET /attendance/devices/{device}` → `AttendanceController@device`
  - `GET /attendance/reporting` → `AttendanceController@reporting`
- **Authenticated Active Users:**
  - `GET /attendance/check` → `AttendanceController@checkInOut`
  - `POST /attendance/toggle` → `AttendanceController@toggle` (self check-in / check-out)
  - `GET /attendance/records` → `AttendanceController@records` (scoped to self for employees, all for super admin)
  - `GET /attendance/regularizations/{regularization}` → `AttendanceController@regularization`
  - `PATCH /attendance/regularizations/{regularization}/approve` → `AttendanceController@approveRegularization`
  - `PATCH /attendance/regularizations/{regularization}/reject` → `AttendanceController@rejectRegularization`

### 3.2 Existing Domain Flow & Payroll Coupling
1. **Check-In:** `LateArrivalService::recordCheckIn(Employee $employee, CarbonInterface $checkInAt, ?CarbonInterface $checkOutAt, string $source, ?string $workMode)`:
   - Runs inside `DB::transaction()`.
   - Resolves employee timezone (`employee_work_information.timezone` → `config('app.timezone')`, default `Asia/Kolkata`) and derives `attendance_date = $localCheckIn->toDateString()`.
   - Auto-detects `work_mode = 'wfh'` if an `intimated` or `approved` `WorkFromHomeDay` exists for `(employee_id, attendance_date)`; otherwise `'office'`.
   - Looks up existing `AttendanceRecord` for `(employee_id, attendance_date)` (`orderBy('id')->first()`).
   - Evaluates late arrival against hardcoded `LateArrivalService::CUTOFF_TIME = '10:30:00'` in employee local timezone (WFH days are exempt).
   - Creates or updates `attendance_records` (`check_in_at`, `check_out_at`, `worked_minutes`, `source`, `work_mode`, `is_late`, `late_minutes`, `arrival_status`, `status` = `'open'` or `'closed'`).
   - Calls `AbsenceDeductionService::syncLateArrivalPenaltiesForMonth($employee, $billingMonth)`:
     - Counts unique late office `attendance_date` rows (`status != 'cancelled'`).
     - Every 2 late days deducts `1.0` leave day (`leave_deductions`, idempotent key `late_pair:{employee_id}:{YYYY-MM}:{pair}`), falling back to a `pending` salary debit in `payroll_deductions` when annual leave is exhausted.
2. **Check-Out:** Currently implemented **inline** in `AttendanceController::toggle()` (`worked_minutes = max(0, diffInMinutes(check_in_at, now))`, `status = 'closed'`). Does **not** call a service and does **not** use row-level locking.
3. **Regularization:** `AttendanceController::approveRegularization()` locks the regularization request (`lockForUpdate()`), updates matching `AttendanceRecord` rows (`is_late = false`, `late_minutes = 0`, `status = 'regularized'`), and re-syncs monthly late penalties (reversing `pending` deductions while preserving `applied` payslip deductions).
4. **Rules Not Present in Current HRMS:** There is no shift schedule table, overnight shift splitter, break tracking, or holiday calendar in the attendance write path. Attendance is strictly **1 `AttendanceRecord` per employee per calendar business date**.

### 3.3 Integration Findings & Required Codebase Adaptations
1. **Global `Permissions-Policy: camera=()` Header Blocker:**
   - `App\Http\Middleware\SecurityHeadersMiddleware` globally sets `Permissions-Policy: camera=(), microphone=(), geolocation=()` on every response.
   - **Required fix (Phase 1):** Emit `Permissions-Policy: camera=(self), microphone=(), geolocation=()` only for the attendance app UI routes, keeping `camera=()` everywhere else.
2. **Shared Authoritative `AttendanceWriter` Adapter:**
   - `LateArrivalService::recordCheckIn()` currently lacks `lockForUpdate()` on the employee/record row, and check-out lives inside `AttendanceController::toggle()`.
   - **Required design (Phase 1/4):** Introduce `App\Services\AttendanceApp\AttendanceWriter` (and/or a shared check-in/check-out method backed by `LateArrivalService` with InnoDB row locking on the `employees` row or `attendance_records` row) so QR check-in, QR check-out, and HR manual/regularization flows cannot race or create duplicate daily records.
   - Preserve `LateArrivalService` and `AbsenceDeductionService` as the single source of truth for late cutoff, WFH detection, and monthly leave/payroll deductions.
3. **1-Row-Per-Day Capture Linkage:**
   - Because `attendance_records` stores both `check_in_at` and `check_out_at` on a single row, `attendance_captures` must link by `(attendance_record_id, punch_type)` (unique per record + punch type `CHECK_IN` / `CHECK_OUT`), allowing both the check-in selfie and check-out selfie to attach to the same authoritative `AttendanceRecord`.
4. **Retiring Portal Self Check-In:**
   - Per owner decision, once the QR attendance feature flag is enabled, self check-in via `/attendance/toggle` will be retired/blocked for browser self-punching (keeping `/attendance/records`, HR manual entry `/attendance/records` POST, and regularization workflows fully operational). Legacy `/attendance/toggle` behavior stays intact while the feature flag is disabled so existing regression tests pass without disruption.

---

## 4. Storage, Security & Audit Infrastructure

- **Private Storage Disk:** `config/filesystems.php` already defines `local` rooted at `storage_path('app/private')` (outside `public/`). We will store selfie captures under a dedicated private prefix (e.g., `attendance-captures/staging/...` and `attendance-captures/verified/YYYY/MM/{uuid}.jpg`) on the `local` disk (or dedicated `attendance_private` disk rooted in `storage/app/private/attendance-captures`).
- **Audit Logging:** `App\Services\AuditLogger` writes to `audit_logs` (`user_id`, `event` varchar(50), `auditable_type`, `auditable_id`, `old_values` JSON, `new_values` JSON, `ip_address`, timestamps). We will reuse `AuditLogger` and extend `SENSITIVE_KEYS` to redact `qr_payload`, `token`, `capture_grant`, `encrypted_display_token`, and `photo`.
- **CORS:** `config/cors.php` is not currently published. If `attendance.<domain>` is pointed to the same Laravel `public/` directory (recommended below), Web/PWA API requests stay **same-origin** and require no browser CORS relaxation; CORS will only be configured strictly for Capacitor native origins in Phase 8.
- **Scheduled Maintenance (`routes/console.php`):** No scheduled Artisan tasks are currently registered. All QR/grant expirations will be enforced on-request from server timestamps; cleanup commands (`attendance-app:prune-expired`, `attendance-app:purge-captures`) will support `--dry-run`, batch limits, and safe execution via cPanel cron or manual run.

---

## 5. cPanel Hosting Audit

### 5.1 Verified Hosting Facts
| Item | Verified Status | Evidence |
|---|---|---|
| PHP Version (Web) | **PHP 8.4.29** (`8.4 (current)`) | cPanel Account PHP Settings & phpMyAdmin |
| Database Engine | **MariaDB 10.11.20** (`10.11.20-MariaDB-cll-lve`, CloudLinux LVE, `utf8mb4_unicode_ci`) | phpMyAdmin Server Panel |
| DB Client Driver | `mysqlnd 8.4.29` (`mysqli`, `pdo` enabled; `nd_pdo_mysql` presumed via CloudLinux PHP Selector) | cPanel PHP Settings & phpMyAdmin |
| Server Image Extension | **`imagick` enabled** on cPanel (`gd` available locally on Windows) | cPanel Account PHP Settings |
| Other Verified Extensions | `bcmath`, `ctype`, `curl`, `iconv`, `intl`, `mbstring`, `pdo`, `pdo_sqlite`, `sqlite3` | cPanel PHP Settings & phpMyAdmin |
| PHP Upload / Memory Limits | Standard cPanel defaults (`>= 8M` upload/post, `>= 128M` memory) and adjustable via MultiPHP INI Editor | Owner confirmed |
| Server Access | cPanel Terminal/SSH + File Manager / Git Version Control | Owner confirmed |
| Deployment Domain Strategy | Separate subdomain planned (e.g. `attendance.<domain>`) | Owner confirmed |
| Staging Environment | **None on cPanel** — local development/testing only prior to production rollout | Owner confirmed |
| Expected Scale | **≤ 100 employees**, **1–2 simultaneous active QR stations** | Owner confirmed |

### 5.2 Unverified Hosting Items (Verify via Read-Only cPanel Check Before Phase 6)
- [ ] Exact production HRMS domain, attendance subdomain hostname, and SSL/HTTPS certificate status on both hosts.
- [ ] Document root mapping for the attendance subdomain (confirm it can point directly to the existing Laravel `public/` directory for same-origin serving).
- [ ] Exact PHP CLI path and version (`which php; php -v; php -m`) to confirm CLI matches web PHP 8.4 and includes `imagick` / `fileinfo` / `openssl` / `nd_pdo_mysql`.
- [ ] Exact values in cPanel PHP **Options** tab (`upload_max_filesize`, `post_max_size`, `memory_limit`, `max_execution_time`).
- [ ] Availability of **cPanel Cron Jobs** and server-side **Composer**.
- [ ] Available disk quota, inode quota, backup tool/schedule, and ModSecurity/WAF behavior with multipart image uploads and 1–2s polling.

### 5.3 Hosting Architecture & Capacity Implications
1. **MariaDB 10.11 Compatibility:** Use standard InnoDB `SELECT ... FOR UPDATE`, unique constraints, and composite indexes. Avoid MySQL-8-only DDL features (such as functional/expression unique indexes).
2. **Dual Image Engine (`Imagick` + `GD`):** Build `CaptureStorageService` to use `Imagick` (production cPanel) with clean `GD` fallback (local Windows dev/test), enforcing max dimension caps (`2048 × 2048`), strict MIME/content decoding, EXIF stripping, and JPEG normalization (`480–720 px` longest edge).
3. **Subdomain Same-Origin Strategy (`attendance.<domain>`):**
   - Pointing the attendance subdomain's cPanel Document Root directly to the **existing Laravel `public/` folder** lets Laravel serve both the Vue PWA shell and `/api/attendance-app/v1/*` on the **exact same origin** (`https://attendance.<domain>`).
   - This eliminates cross-origin cookie/CORS fragility, preserves HttpOnly encrypted session cookies + CSRF protection, and avoids exposing tokens in `localStorage`.
4. **Projected cPanel Load & Storage (≤100 employees, 1–2 stations):**
   - **Polling load:** 1–2 active stations × 1 req/sec = **60–120 req/min** (configurable 1–3s interval), well within CloudLinux LVE limits.
   - **30-day photo storage:** `100 employees × 2 punches/day × 26 working days × ~150 KB ≈ 780 MB` (~5,200 private files/inodes).

---

## 6. Locked Owner Business Decisions

1. **Legacy Portal Self Check-In:** Retire browser self check-in (`/attendance/toggle`) once QR attendance is enabled (HR manual entry and regularization remain unchanged).
2. **Daily Punch Policy:** One Check-In and one Check-Out per employee per business day (matching existing `AttendanceRecord` & payroll/late-arrival rules).
3. **Effective Punch Timestamp:** Server QR scan acceptance timestamp (`accepted_at`), provided selfie capture completes within the valid 60-second capture grant window (both `accepted_at` and `completed_at` are stored).
4. **Station Scoping:** Scoped per `Company` (`companies.id`) with an optional `location_label` on each station.
5. **Photo Retention:** 30 days default (configurable via `config/attendance_app.php` / env); authoritative attendance records are retained permanently after photo purge.
6. **Frontend Stack:** Vue 3 + Tailwind CSS + Vite PWA (bundled static assets, Capacitor-ready for Phase 8 Android/iOS).
7. **Deployment Mode:** Dedicated subdomain (`attendance.<domain>`), feature-flagged disabled by default (`ATTENDANCE_APP_ENABLED=false`) until owner approves production rollout.

---

## 7. Migration & Rollback Strategy

### 7.1 Additive Schema Strategy
All new migrations will be strictly **additive** and reversible without altering or dropping existing HRMS tables or rows:
- `attendance_stations` (scoped to `companies.id`, `current_session_id` nullable pointer, `is_active`, `allowed_modes`)
- `attendance_sessions` (station session lifecycle, `current_qr_token_id`, monotonic `sequence`, `status`, `last_activity_at`, `stopped_by`, `stop_reason`)
- `attendance_qr_tokens` (`token_digest` unique SHA-256, `encrypted_display_token` cleared upon rotation/expiry, `sequence`, `state`, timestamps)
- `attendance_capture_sessions` (opaque `scan_id` unique, `grant_digest` unique, `qr_token_id` unique, `employee_id`, `scan_request_id` scoped unique per employee, `payload_fingerprint`, encrypted replay envelope, `punch_type`, `accepted_at`, `expires_at`, `status`, `attendance_record_id` nullable FK with `nullOnDelete()`)
- `attendance_captures` (`capture_session_id` unique, `attendance_record_id`, `punch_type` with unique `(attendance_record_id, punch_type)`, `storage_disk`, `storage_key` unique, `sha256`, `mime`, `bytes`, `width`, `height`, `uploaded_at`, `retain_until`, `purged_at`, `capture_request_key` scoped unique)

Foreign keys referencing `attendance_records` or `employees` will avoid cascading deletion of payroll/attendance history (`restrictOnDelete` / `nullOnDelete` as appropriate).

### 7.2 Safe Rollback Plan (No Staging Server Safeguard)
1. **Instant Kill Switch:** Set `ATTENDANCE_APP_ENABLED=false` in `.env` (and recache config if cached). All QR/capture endpoints immediately return `503` / disabled, and legacy portal attendance remains untouched if needed.
2. **Stop Active Sessions:** Run `php artisan attendance-app:stop-all-sessions` (or revoke active sessions) while keeping completed `attendance_records` intact.
3. **Code Rollback:** Revert to pre-release git commit (`f06edbe6` or prior release tag) and remove compiled static assets from `public/attendance-app/`.
4. **Database Rollback:** Retain additive `attendance_*` extension tables by default so no captured audit trail or attendance references are lost. Never run `migrate:fresh`, `db:wipe`, or restore an older DB dump over newer payroll/attendance records.

---

## 8. Discovery Exit Criteria & Phase 1 Proposal

### Exit Criteria Check
- [x] Existing HRMS attendance integration point identified (`LateArrivalService` + `AbsenceDeductionService` + `AttendanceRecord`).
- [x] Existing authentication and authorization mechanism identified (`web` session guard, `EnsureActiveEmployee`, `users.access_level` + `users.module_permissions`).
- [x] Hosting constraints documented (PHP 8.4.29, MariaDB 10.11.20 CloudLinux LVE, `imagick` confirmed; remaining cPanel items explicitly tracked as unverified).
- [x] Migration and rollback strategy documented.
- [x] Business decisions confirmed with owner.
- [x] Baseline test suite verified passing (`193/193`).
- [ ] **Known non-blocking gaps tracked for later phases:** Local MariaDB/MySQL instance for concurrency tests (Phase 2), cPanel Options/Cron/CLI verification (Phase 6), and macOS/Xcode access for iOS builds (Phase 8).

### Proposed Next Step — Phase 1 (Foundation)
1. Add `config/attendance_app.php` (feature flag `enabled=false`, TTLs, photo limits, retention days, polling defaults) and update `.env.example` with non-secret defaults.
2. Scope `SecurityHeadersMiddleware` so `/attendance-app*` permits `camera=(self)` while keeping `camera=()` everywhere else.
3. Extend `AuditLogger::SENSITIVE_KEYS` with QR/grant secret keys.
4. Create additive migrations + Eloquent models (`AttendanceStation`, `AttendanceSession`, `AttendanceQrToken`, `AttendanceCaptureSession`, `AttendanceCapture`).
5. Add Laravel Policies (`AttendanceStationPolicy`, `AttendanceSessionPolicy`, `AttendanceCapturePolicy`) and register `attendance.*` module permissions.
6. Build `AttendanceWriter` adapter service (wrapping `LateArrivalService` + locked check-in/check-out + `AbsenceDeductionService`) and wire `AttendanceController::toggle()` to respect the feature flag and shared writer.
7. Run full PHPUnit regression suite + new Phase 1 unit/feature tests.
