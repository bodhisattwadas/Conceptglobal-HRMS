# Operations & Maintenance Guide — QR Attendance Extension

## 1. Daily Operator Workflow
1. Open the QR Attendance app (`https://attendance.<yourdomain>/` or `/attendance-app/`) and sign in with your HRMS credentials.
2. Go to **Stations**, select your office entrance station, and click **Start Check-In QR** (morning) or **Start Check-Out QR** (evening).
3. Keep the fullscreen QR screen visible at the entrance. Every employee scan automatically rotates the QR within ~1 second; idle codes rotate every 20 seconds.
4. At shift end, click **Stop Session**.
   - **Normal Stop:** Revokes the current QR code immediately while allowing employees who already scanned to finish their selfie within their 60-second window.
   - **Security Revoke:** Immediately cancels both the QR code AND all pending employee selfie grants (use if a QR screen was left unattended or compromised).

## 2. Employee Workflow & Fallback
1. Sign in with existing HRMS email/password, tap **Scan QR to Check In / Check Out**, scan the entrance QR with the rear camera, then capture and submit a live front-camera selfie within 60 seconds.
2. If camera permission is denied or a phone has no working camera, the employee is **not** penalized automatically—HR can record attendance manually via **Attendances → Attendance Records** or approve a regularization request.

## 3. Maintenance Commands
Run from cPanel Terminal (inside the HRMS root directory):

```bash
# Preview what would be cleaned/purged (safe read-only dry run)
php artisan attendance-app:prune --dry-run

# Clean expired QR secrets, stale sessions/grants, old staging files, and 30-day expired photos
php artisan attendance-app:prune

# Emergency: stop all active QR sessions cleanly
php artisan attendance-app:stop-all-sessions

# Emergency security incident: stop all active sessions AND revoke pending selfie grants
php artisan attendance-app:stop-all-sessions --revoke --reason="Security incident"
```

## 4. Troubleshooting
- **Camera blocked in browser:** Verify the site is loaded over `https://`, check browser site camera permission, and confirm `Permissions-Policy: camera=(self)` is returned on `/attendance-app`.
- **Upload rejected (`413 PHOTO_TOO_LARGE`):** Check cPanel PHP `Options` (`upload_max_filesize >= 4M`, `post_max_size >= 8M`).
- **403 `STATION_NOT_ALLOWED`:** Verify the employee's `Work Information → Company` matches the station's `Company` and both the employee and station are active.
- **No `gd` / `imagick` error:** Confirm `imagick` is checked in cPanel → Account PHP Settings for PHP 8.4.
