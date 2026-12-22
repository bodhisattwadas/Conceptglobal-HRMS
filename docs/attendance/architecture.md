# Architecture — HRMS QR Attendance Extension

## 1. High-Level Architecture

- **Single Backend:** Existing Laravel 13 HRMS (`app/Http/Controllers/AttendanceApp/`, `app/Services/AttendanceApp/`, `app/Policies/`). No second backend, Redis, WebSockets, or queue workers.
- **Single Authoritative Attendance Ledger:** `AttendanceWriter` wraps existing `LateArrivalService` and `AbsenceDeductionService`, writing directly into `attendance_records` inside InnoDB transactions.
- **Frontend PWA (`attendance-app/`):** Standalone Vue 3 + Tailwind CSS v4 + Vite 6 bundle outputting static files to `public/attendance-app/`, served by Laravel `SpaController` under `/attendance-app` and optionally a dedicated subdomain pointing to the same `public/` directory.
- **QR Display & Scanning:** Local bundled `qrcode` library (admin fullscreen kiosk) and `@zxing/browser` + `@zxing/library` (cross-browser employee camera scanner, not dependent on `BarcodeDetector`).
- **Private Photo Storage:** Laravel `local` disk (`storage/app/private/attendance-captures/verified/YYYY/MM/{uuid}.jpg`) outside the public web root, streamed only through authorized `GET /api/attendance-app/v1/admin/captures/{capture}/photo` with `Cache-Control: no-store` and `X-Content-Type-Options: nosniff`.
- **Dual Image Normalization:** `CaptureStorageService` uses `Imagick` (verified on cPanel PHP 8.4) with `GD` fallback (local development), checking MIME via `finfo`, enforcing `<= 2048x2048` dimensions before decoding, stripping EXIF metadata, and re-encoding to `<= 720px` JPEG.

## 2. State Machines

```text
Station Session:  active -> stopped | timed_out | security_revoked
QR Token:         issued -> consumed | expired | revoked
Capture Session:  issued -> completed | expired | cancelled | revoked
AttendanceRecord: existing HRMS states only (open -> closed | regularized)
```

Expiration is always derived dynamically from server timestamps (`Carbon::now()` in `config('app.timezone')`, serialized as UTC ISO-8601) even if cleanup commands have not run.

## 3. Concurrency & Locking Order

To prevent deadlocks and race conditions on MariaDB 10.11 InnoDB:
- **Start/Refresh/Stop Session:** Lock `attendance_stations` → `attendance_sessions` → `attendance_qr_tokens`.
- **Employee Scan (`ScanService::scan`):** Lock `attendance_stations` → `attendance_sessions` → `attendance_qr_tokens` → `employees`.
  - Rejections (inactive, wrong company, expired, used, already checked in) abort **before** modifying the current QR token.
  - Accepted scan marks the QR token `consumed`, clears `encrypted_display_token`, immediately issues the next QR token (incrementing `sequence`), updates `current_qr_token_id`, and creates an `AttendanceCaptureSession` in one atomic transaction.
- **Selfie Submit (`CaptureService::submit`):**
  1. Validates grant digest & grant state before image decoding.
  2. Normalizes and promotes private photo file before DB transaction.
  3. Locks `attendance_sessions` → `attendance_capture_sessions` → `employees` → `attendance_records`.
  4. Writes authoritative attendance via `AttendanceWriter::recordPunch()`, creates `attendance_captures`, marks capture session `completed`, clears `encrypted_replay_grant`.
  5. On any DB exception/rollback, deletes the unreferenced photo file safely.

## 4. Effective Time & Punch Policy

- **Daily Policy:** One `CHECK_IN` and one `CHECK_OUT` per employee per business date (matching existing HRMS schema and payroll/late-arrival rules).
- **Effective Timestamp:** Authoritative punch time is `attendance_capture_sessions.accepted_at` (server QR scan acceptance time) provided the selfie is submitted within the 60-second grant window. Both `accepted_at` and `completed_at` are retained.
- **Late Arrival & Payroll:** `LateArrivalService` evaluates `accepted_at` against the `10:30:00` cutoff in the employee's timezone, honors `WorkFromHomeDay` exemptions, and calls `AbsenceDeductionService::syncLateArrivalPenaltiesForMonth()`.
