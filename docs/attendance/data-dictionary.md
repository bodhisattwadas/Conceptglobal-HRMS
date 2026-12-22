# Data Dictionary — QR Attendance Extension

Migration: `database/migrations/2026_12_21_000100_create_attendance_app_tables.php` (additive, reversible, MariaDB 10.11 & SQLite compatible).

## 1. `attendance_stations`
| Column | Type | Notes |
|---|---|---|
| `id` | `bigint unsigned` PK | Auto-increment |
| `company_id` | `bigint unsigned` FK → `companies.id` | `restrictOnDelete` |
| `name` | `varchar(120)` | Display name (e.g., Main Entrance) |
| `code` | `varchar(40)` nullable | Unique per `company_id` |
| `location_label` | `varchar(160)` nullable | Optional floor/entrance label |
| `is_active` | `boolean` default `1` | Inactive stations cannot start sessions or accept scans |
| `allowed_modes` | `json` nullable | Subset of `["CHECK_IN","CHECK_OUT"]` |
| `current_session_id` | `bigint unsigned` nullable indexed | Single active session pointer updated under station row lock |
| `created_by` | `bigint unsigned` nullable FK → `users.id` | `nullOnDelete` |

## 2. `attendance_sessions`
| Column | Type | Notes |
|---|---|---|
| `id` | `bigint unsigned` PK | Auto-increment |
| `station_id` | `bigint unsigned` FK → `attendance_stations.id` | `restrictOnDelete` |
| `initiated_by` | `bigint unsigned` FK → `users.id` | Operator who started the session |
| `status` | `varchar(30)` | `active`, `stopped`, `timed_out`, `security_revoked` |
| `punch_mode` | `varchar(20)` | `CHECK_IN` or `CHECK_OUT` |
| `started_at` / `ended_at` / `last_activity_at` | `datetime` | App timezone; idle timeout after 15 min |
| `current_qr_token_id` | `bigint unsigned` nullable indexed | Pointer to the single active QR token |
| `sequence` | `int unsigned` | Monotonic per-session QR counter |
| `stopped_by` / `stop_reason` | FK / `varchar(255)` | Audit metadata |

## 3. `attendance_qr_tokens`
| Column | Type | Notes |
|---|---|---|
| `id` | `bigint unsigned` PK | Auto-increment |
| `session_id` | `bigint unsigned` FK → `attendance_sessions.id` | `cascadeOnDelete` |
| `token_digest` | `char(64)` UNIQUE | SHA-256 of full `hrms-att:v1:<secret>` payload |
| `encrypted_display_token` | `text` nullable | Laravel-encrypted payload for operator display; cleared immediately on consume/expire/revoke |
| `sequence` | `int unsigned` | Unique with `session_id` |
| `state` | `varchar(20)` | `issued`, `consumed`, `expired`, `revoked` |
| `issued_at`, `expires_at`, `consumed_at`, `revoked_at` | `datetime` | Server timestamps |
| `consumed_by_employee_id` | `bigint unsigned` nullable FK → `employees.id` | `nullOnDelete` |

## 4. `attendance_capture_sessions`
| Column | Type | Notes |
|---|---|---|
| `id` | `bigint unsigned` PK | Internal ID |
| `scan_id` | `char(36)` UNIQUE | Opaque UUID returned to employee client |
| `employee_id`, `user_id`, `station_id`, `session_id` | FKs | `restrictOnDelete` |
| `qr_token_id` | `bigint unsigned` UNIQUE FK | Guarantees at most one capture session per QR token |
| `grant_digest` | `char(64)` UNIQUE | SHA-256 digest of 32-byte private capture grant |
| `encrypted_replay_grant` | `text` nullable | Encrypted grant for idempotent retry recovery; cleared on terminal state |
| `scan_request_id` | `varchar(100)` | Unique with `employee_id` |
| `payload_fingerprint` | `char(64)` | Prevents reusing same `scan_request_id` for a different QR payload |
| `punch_mode`, `status` | `varchar(20)` | `issued`, `completed`, `expired`, `cancelled`, `revoked` |
| `accepted_at`, `expires_at`, `completed_at`, `cancelled_at` | `datetime` | `accepted_at` is the authoritative punch time |
| `attendance_record_id` | `bigint unsigned` nullable FK → `attendance_records.id` | `nullOnDelete` |

## 5. `attendance_captures`
| Column | Type | Notes |
|---|---|---|
| `id` | `bigint unsigned` PK | Auto-increment |
| `capture_session_id` | `bigint unsigned` UNIQUE FK | 1:1 with completed capture session |
| `employee_id`, `attendance_record_id` | FKs | `restrictOnDelete` |
| `punch_type` | `varchar(20)` | Unique with `attendance_record_id` (1 IN + 1 OUT photo per daily record) |
| `storage_disk`, `storage_key` | `varchar(40)` / `varchar(255)` UNIQUE | Private disk path outside `public/` (never exposed to clients) |
| `sha256`, `mime`, `bytes`, `width`, `height` | metadata | Normalized JPEG metadata |
| `uploaded_at`, `retain_until`, `purged_at` | `datetime` | 30-day retention default; `purged_at` marks file deletion while preserving attendance record |
| `capture_request_key`, `request_fingerprint` | `varchar(100)` / `char(64)` | Unique `(employee_id, capture_request_key)` for idempotent submit |

## 6. `attendance_app_tokens`
| Column | Type | Notes |
|---|---|---|
| `id` | `bigint unsigned` PK | Auto-increment |
| `user_id` | `bigint unsigned` FK → `users.id` | `cascadeOnDelete` |
| `device_name` | `varchar(120)` | Human-readable device label for native Capacitor sessions |
| `token_digest` | `char(64)` UNIQUE | SHA-256 hash of 64-byte opaque Bearer token |
| `abilities` | `json` nullable | Scoped token abilities (`["attendance-app"]`) |
| `last_used_at`, `expires_at`, `revoked_at` | `datetime` | Rolling audit & 14-day default expiry; pruned 7 days after expiry/revocation |
