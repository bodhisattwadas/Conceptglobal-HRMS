# Security & Privacy Summary — QR Attendance Extension

## 1. Access Control & Scoping
- **Identity:** Derived exclusively from the authenticated Laravel session (`$request->user()->employee`), never from client-supplied employee IDs.
- **Active Account Enforcement:** `EnsureActiveEmployee` plus in-transaction `employee.is_active` re-checks prevent deactivated employees from scanning or completing pending grants.
- **Permissions (`users.module_permissions` + Laravel Policies):**
  - `super_admin` inherits all module permissions.
  - Non-super-admin operators/reviewers require explicit permissions (`attendance.station.operate`, `attendance.station.manage`, `attendance.station.revoke`, `attendance.captures.view`) and are strictly scoped to their own `company_id`.
- **Grant Isolation:** Capture submission verifies ownership (`capture_session.employee_id === auth employee`) and constant-time digest match (`hash_equals`) before decoding uploaded image bytes.

## 2. Transport, Headers & Secrets
- **CSRF & Cookies:** Uses Laravel encrypted HttpOnly session cookies (`SameSite=lax`, `Secure` in production) with CSRF verification on all state-changing routes. Zero credentials or tokens stored in `localStorage`.
- **Camera Permissions-Policy:** `SecurityHeadersMiddleware` restricts `camera=(self)` strictly to `/attendance-app*` (and configured `ATTENDANCE_APP_SUBDOMAIN`), preserving `camera=()` across the rest of the HRMS.
- **No-Store Responses & PWA Cache:** All API responses emit `Cache-Control: no-store`. The service worker (`public/attendance-app/sw.js`) caches only versioned static assets and explicitly bypasses `/api/*`, HTML navigation, QR payloads, and photos.
- **Secret Hygiene:** `AuditLogger::SENSITIVE_KEYS` redacts `qr_payload`, `token`, `capture_grant`, `encrypted_display_token`, `encrypted_replay_grant`, and `photo`. Display and replay secrets are cleared immediately on rotation/completion/revocation.

## 3. Photo Upload & Privacy Controls
- Strict `finfo` byte sniffing (`image/jpeg`, `image/png`, `image/webp` only), dimension cap (`<= 2048x2048`), EXIF stripping, and full JPEG re-encoding via `Imagick` or `GD`.
- Stored privately under `storage/app/private/attendance-captures/verified/` (outside `public/`), served only via authorized controller with `nosniff` and `no-store`.
- Admin photo views are logged to `audit_logs`.
- Photos are never sent to third-party services or AI APIs, and are automatically purged after 30 days (configurable) via `attendance-app:prune`.

## 4. Known Residual Risks (Explicitly Documented)
- **Selfie != Identity/Liveness Proof:** Per MVP scope, face matching and liveness detection are not implemented. A modified client could submit a non-live photo; photos serve as audit evidence for human HR review only.
- **Real-Time Remote QR Sharing:** Short 20s TTL + single-use rotation stops static screenshots, but real-time video-call sharing remains possible without physical geofencing or hardware attendance devices.
- **Fairness Safeguard:** Camera denial, device incompatibility, or network failure never marks an employee absent; employees fall back to existing HR regularization workflows.
