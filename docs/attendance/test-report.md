# Test Report — HRMS QR Attendance Extension

**Branch:** `feat/qr-attendance-extension`  
**Date:** 2026-12-21  
**PHP CLI:** `8.5.5` (GD enabled locally; Imagick verified enabled on cPanel PHP `8.4.29`)  
**PHPUnit:** `12.5.48`  

---

## 1. Executed Automated Tests

| Command | Result | Scope |
|---|---|---|
| `php artisan config:clear; php artisan test` | **PASS** — `207 / 207` tests, `2,551` assertions (`19.95s`) | Full HRMS regression suite (193 existing tests) + 14 new Attendance App unit & feature tests |
| `npm run build:attendance` | **PASS** — built in `3.00s` (`316` modules transformed) | Vue 3 + Tailwind CSS v4 + Vite 6 + ZXing + QRCode PWA bundle to `public/attendance-app/` |
| `.\vendor\bin\pint --dirty` | **PASS** | Laravel Pint code style verification on all new/modified PHP files |

---

## 2. Verified Scenario Coverage (Automated)

| Area | Scenarios Verified |
|---|---|
| **Feature Flag & Headers** | `503 TEMPORARILY_UNAVAILABLE` when `ATTENDANCE_APP_ENABLED=false`; `Permissions-Policy: camera=(self)` scoped strictly to `/attendance-app*` while `/login` keeps `camera=()`; `Cache-Control: no-store` on API & SPA HTML; legacy `/attendance/toggle` retired when enabled and preserved when disabled. |
| **Token & Auth Security** | Strict `hrms-att:v1:<opaque>` parser rejecting URLs/malformed/oversized strings; employee denied admin endpoints (`403`); granular non-super-admin `attendance.station.operate` scoped to own company only (denied cross-company & denied `revoke`/station CRUD); native Capacitor Bearer token login, profile, logout revocation, expiry (`SESSION_EXPIRED`), and isolation from `desktop_api_token_hash`; employee deactivated mid-flight after scan blocked on submit (`403`); cross-company station scan denied (`403 STATION_NOT_ALLOWED`) without consuming valid QR; Employee B cannot submit Employee A's capture grant (`403 NOT_AUTHORIZED`); Employee B cannot view Employee A's private selfie (`403`). |
| **QR Lifecycle & Rotation** | Active session duplicate start rejected (`409 SESSION_ALREADY_ACTIVE`); valid scan atomically consumes QR and issues next QR immediately before selfie finishes; concurrent pending captures for Employee 1 and Employee 2; old QR replay rejected (`409 QR_USED`) without rotating current QR; server-clock QR expiry (`410 QR_EXPIRED`) and 15-min idle timeout (`410 SESSION_STOPPED`); side-effect-free `GET /current-qr` + idempotent `POST /refresh`; normal stop lets unexpired pending grant complete; security revoke (`POST /sessions/{id}/revoke`) immediately blocks pending capture (`410 SESSION_STOPPED`); session history (`GET /sessions`), live scan stage feed (`GET /sessions/{session}/scans`), today summary (`GET /admin/summary`), and `attendance-app:stop-all-sessions`. |
| **Idempotency** | Scan retry with same `request_id` + same QR recovers original grant without rotating QR twice; scan retry with different QR fails (`409 REQUEST_KEY_CONFLICT`); photo submit retry with same `request_id` + same bytes returns identical receipt; submit retry with different photo fails (`409 REQUEST_KEY_CONFLICT`); `GET /captures/{scanId}/status` recovers receipt post-commit; explicit cancel (`POST /captures/{scanId}/cancel`) blocks subsequent submit. |
| **Photo Validation & Retention** | Synthetic JPEG & PNG normalized to `<= 720px` JPEG on private `local` disk (`storage/app/private`); oversize upload rejected (`413 PHOTO_TOO_LARGE`); huge dimensions rejected (`422 PHOTO_INVALID`); spoofed SVG & PHP/HTML rejected (`415 PHOTO_TYPE_UNSUPPORTED`) without creating attendance; private photo streamed with `Content-Type: image/jpeg` + `nosniff`; HRMS `attendance.records` view displays clickable private photo link; `attendance-app:prune --dry-run` and live prune purge 30-day expired photos & stale native tokens while keeping `attendance_records` intact. |
| **HRMS Domain Integration** | Check-in uses server scan acceptance timestamp (`accepted_at`) for 10:30 AM cutoff (`LateArrivalService` + `AbsenceDeductionService`); 2nd late QR day triggers `1.0` `LeaveDeduction`; WFH-day QR check-in past 10:30 AM exempt from late arrival; duplicate CHECK_IN rejected (`409 DUPLICATE_PUNCH`) and CHECK_OUT without CHECK_IN rejected (`422`) without consuming valid QR; check-out closes same-day `AttendanceRecord` with `worked_minutes` and attaches both IN & OUT captures cleanly. |

---

## 3. Not Yet Executed (Explicitly Marked Unverified)

| Item | Reason | Next Verification Step |
|---|---|---|
| **Multi-connection InnoDB row-lock concurrency tests (`Q02`, `Q03`, `Q04`, `Q12`)** | Local test DB is SQLite `:memory:` (`mysql`/`mariadb` CLI not installed locally). | Run parallel-request race test against an isolated MariaDB 10.11 test DB before full rollout. |
| **Live HTTPS Browser & Physical Phone QA (`P01`, `P02`, `P03`)** | Requires HTTPS origin + real Android Chrome and iPhone Safari cameras. | Execute 5-minute pilot smoke test on cPanel HTTPS (`docs/attendance/cpanel-deployment.md` §5). |
| **cPanel `Imagick` live upload check** | Local Windows PHP ran the `GD` path; cPanel runs `Imagick` on PHP 8.4. | Verify first pilot selfie upload on cPanel (`storage/app/private/attendance-captures/verified/...`). |
| **Native Android & iOS Capacitor Builds (`P04`, `P05`)** | Deferred to Phase 8 after Web/PWA acceptance; iOS requires macOS + Xcode. | Follow `docs/attendance/mobile-build.md` after web pilot approval. |
