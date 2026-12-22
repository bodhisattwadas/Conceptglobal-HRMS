# API Reference — `/api/attendance-app/v1`

All endpoints are served through Laravel's `web` middleware group (same-origin encrypted HttpOnly session cookies + CSRF protection via `X-XSRF-TOKEN` / `X-CSRF-TOKEN`) and emit `Cache-Control: no-store, no-cache, must-revalidate, private` and `X-Content-Type-Options: nosniff`.

## Error Envelope

```json
{
  "error": {
    "code": "QR_USED",
    "message": "This QR was already scanned. Scan the new code."
  },
  "request_id": "uuid"
}
```

Common status codes: `400 QR_FORMAT_INVALID`, `401 AUTH_REQUIRED`, `403 NOT_AUTHORIZED / EMPLOYEE_INACTIVE / STATION_NOT_ALLOWED`, `404 RESOURCE_NOT_FOUND`, `409 QR_USED / SESSION_ALREADY_ACTIVE / DUPLICATE_PUNCH / REQUEST_KEY_CONFLICT`, `410 QR_EXPIRED / CAPTURE_EXPIRED / SESSION_STOPPED`, `413 PHOTO_TOO_LARGE`, `415 PHOTO_TYPE_UNSUPPORTED`, `422 PHOTO_INVALID / ATTENDANCE_RULE_REJECTED / VALIDATION_ERROR`, `429 RATE_LIMITED`, `503 TEMPORARILY_UNAVAILABLE`.

## Endpoints

| Method | Path | Auth / Permission | Rate Limit | Purpose |
|---|---|---|---|---|
| `GET` | `/health` | Public | — | Minimal readiness & feature-flag status |
| `POST` | `/login` | Guest (CSRF) | `attendance-app-login` (10/m) | Existing HRMS login; returns profile + CSRF token |
| `GET` | `/profile` | Authenticated active user | — | Identity, capabilities, today's attendance status, client config |
| `POST` | `/logout` | Authenticated active user | — | Invalidate session & regenerate CSRF token |
| `GET` | `/stations` | `AttendanceStationPolicy::viewAny` | `attendance-app-admin` (60/m) | Scoped station list & live session metadata |
| `POST` | `/stations` | `AttendanceStationPolicy::manage` | `attendance-app-admin` | Create station (`company_id`, `name`, `code`, `location_label`, `allowed_modes`) |
| `PATCH` | `/stations/{station}` | `AttendanceStationPolicy::manage` | `attendance-app-admin` | Update/enable/disable station |
| `POST` | `/stations/{station}/sessions` | `AttendanceStationPolicy::operate` | `attendance-app-admin` | Start QR session (`mode`: `AUTO` default [Entry & Exit], or explicit `CHECK_IN` \| `CHECK_OUT`) |
| `GET` | `/sessions/{session}/current-qr` | `AttendanceSessionPolicy::operate` | `attendance-app-poll` (120/m) | Side-effect-free read of current QR & `needs_refresh` flag |
| `POST` | `/sessions/{session}/refresh` | `AttendanceSessionPolicy::operate` | `attendance-app-poll` | Atomically replace expired QR token (idempotent while unexpired) |
| `POST` | `/sessions/{session}/stop` | `AttendanceSessionPolicy::operate` | `attendance-app-admin` | Normal stop (revokes unused QR; unexpired pending captures may finish) |
| `POST` | `/sessions/{session}/revoke` | `AttendanceSessionPolicy::revoke` | `attendance-app-admin` | Security stop (revokes unused QR AND all pending capture grants) |
| `GET` | `/sessions/{session}/summary` | `AttendanceSessionPolicy::operate` | `attendance-app-admin` | Separated counts: `accepted_scans`, `awaiting_capture`, `completed`, `expired`, `cancelled`, `revoked` |
| `GET` | `/sessions` | `AttendanceStationPolicy::viewAny` | `attendance-app-admin` | Scoped paginated session history (`station_id`, `date`, `per_page`) |
| `GET` | `/sessions/{session}/scans` | `AttendanceSessionPolicy::operate` | `attendance-app-admin` | Paginated per-session scan stages (`awaiting_capture`, `completed`, `expired`, `cancelled`, `revoked`) |
| `GET` | `/admin/summary` | `AttendanceStationPolicy::viewAny` | `attendance-app-admin` | Today's scoped counts (`checked_in_today`, `open_today`, `late_today`, `active_sessions`) |
| `POST` | `/scan` | Active employee | `attendance-app-scan` (30/m) | Validate & consume QR, rotate next QR, issue private 60s capture grant (`qr_payload`, `request_id`) |
| `GET` | `/captures/{scanId}/status` | Own employee | — | Recover capture state or authoritative receipt after network interruption |
| `POST` | `/captures/{scanId}/cancel` | Own employee | — | Cancel own pending capture grant |
| `POST` | `/captures/{scanId}/submit` | Own employee | `attendance-app-submit` (20/m) | Multipart `photo`, `capture_grant`, `request_id`; records attendance & returns minimal receipt |
| `GET` | `/attendance/history` | Active employee | — | Own paginated HRMS attendance history |
| `GET` | `/admin/attendance` | `AttendanceCapturePolicy::viewAny` | `attendance-app-admin` | Scoped paginated HRMS attendance records (`month`, `date`, `search`, `per_page`) |
| `GET` | `/admin/captures/{capture}/photo` | `AttendanceCapturePolicy::viewPhoto` | `attendance-app-admin` | Private streamed JPEG with `no-store` & `nosniff`; admin views are audit-logged |

## Native Mobile Stateless API (`/api/attendance-app/v1/native/*`)

Identical endpoints and response shapes as above, authenticated strictly via `Authorization: Bearer <token>` (issued by `POST /api/attendance-app/v1/native/login` with `email`, `password`, and `device_name`, stored SHA-256 hashed in `attendance_app_tokens`, completely separate from `users.desktop_api_token_hash`). CORS is locked to `ATTENDANCE_APP_NATIVE_ORIGINS` in `config/cors.php` with `supports_credentials = false`.
