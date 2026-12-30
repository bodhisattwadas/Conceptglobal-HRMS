# Simple cPanel Deployment & Rollback Runbook — QR Attendance Extension

**Target Environment (Verified):**
- **PHP:** `8.4.29` (`imagick`, `pdo`, `mbstring`, `curl`, `bcmath`, `intl` verified)
- **Database:** `MariaDB 10.11.20` (CloudLinux LVE, `utf8mb4_unicode_ci`, InnoDB)
- **Node/Composer on cPanel:** **Not required!** Zero new Composer packages were added, and compiled PWA assets are built into `public/attendance-app/`.

---

## 1. Pre-Deployment Checklist (Do Once)

1. **Take a Backup First (Mandatory — no cPanel staging server):**
   - In **cPanel → Backup** (or **phpMyAdmin → Export**), export a full SQL backup of your HRMS database.
   - Keep a copy of your existing `.env` file safely outside `public_html`.
2. **Verify PHP `Options` in cPanel → Account PHP Settings → Options:**
   - `upload_max_filesize` ≥ `4M` (8M+ recommended)
   - `post_max_size` ≥ `8M`
   - `memory_limit` ≥ `128M`
   - Confirm `fileinfo` and `openssl` are enabled alongside `imagick` and `nd_pdo_mysql`.
3. **Confirm HTTPS:**
   - Both your main HRMS domain and (if used) `attendance.<yourdomain>` must have valid SSL/HTTPS certificates (`cPanel → SSL/TLS Status → Run AutoSSL`). Camera access (`getUserMedia`) requires HTTPS in all browsers.

---

## 2. Simple Upload / Deploy Steps

### Option A — Deploy via cPanel Git / Terminal (Simplest)
1. Merge `feat/qr-attendance-extension` into `main` (after your review) and push to GitHub.
2. Open **cPanel → Terminal** (or SSH) in your HRMS root directory:
   ```bash
   git pull origin main
   ```
   *(No `composer install` or `npm run build` needed on cPanel — `vendor/` has no new dependencies and `public/attendance-app/` is already built.)*

### Option B — Manual Upload via cPanel File Manager
Upload the changed PHP files (`app/`, `bootstrap/app.php`, `config/attendance_app.php`, `database/migrations/`, `resources/views/attendance/`, `routes/`) and the entire compiled `public/attendance-app/` folder to matching paths in your HRMS root directory. Never overwrite your live `.env` or `storage/`.

---

## 3. Run Additive Database Migration

In **cPanel → Terminal** (inside your HRMS root directory):

```bash
php -v
php artisan migrate --pretend
```

Confirm it lists only `2026_12_21_000100_create_attendance_app_tables` (strictly additive — touches zero existing HRMS tables), then run:

```bash
php artisan migrate --force
```

Clear and rebuild caches (matching your project's standard deployment flow):

```bash
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

---

## 4. Enable & Configure `.env`

Your existing `.env` keeps working unchanged while `ATTENDANCE_APP_ENABLED=false` (default).
When ready to pilot, add these keys to `.env` (keep `APP_KEY` untouched!):

```ini
ATTENDANCE_APP_ENABLED=true
ATTENDANCE_APP_RETIRE_PORTAL_SELF_CHECKIN=true
ATTENDANCE_APP_SUBDOMAIN=attendance.yourdomain.com
ATTENDANCE_APP_PATH_PREFIX=attendance-app
ATTENDANCE_APP_QR_TTL_SECONDS=20
ATTENDANCE_APP_POLL_INTERVAL_MS=1000
ATTENDANCE_APP_CAPTURE_GRANT_TTL_SECONDS=60
# Set to 0 for an always-on office entrance station (never times out overnight)
ATTENDANCE_APP_SESSION_IDLE_TIMEOUT_MINUTES=0
ATTENDANCE_APP_MIN_CHECKOUT_COOLDOWN_SECONDS=120
ATTENDANCE_APP_PHOTO_DISK=local
ATTENDANCE_APP_PHOTO_RETENTION_DAYS=30
```

Then run `php artisan config:cache` and `php artisan route:cache`.

### Subdomain Setup (`attendance.yourdomain.com`) — Zero CORS Hassle
In **cPanel → Domains → Create A New Domain**:
- Domain: `attendance.yourdomain.com`
- **Document Root:** Point it to the **exact same Laravel `public/` folder** as your main HRMS domain!
- Enable AutoSSL (HTTPS).
- Result: Visiting `https://attendance.yourdomain.com/` loads the QR Attendance PWA and calls `https://attendance.yourdomain.com/api/attendance-app/v1/*` on the **exact same origin** (HttpOnly cookies + CSRF work automatically with zero CORS issues).
- You can also access it at `https://<your-hrms-domain>/attendance-app/`.

---

## 5. First-Time Pilot Smoke Test (5 Minutes)

1. Open `https://attendance.yourdomain.com/` (or `https://<hrms-domain>/attendance-app/`).
2. Log in with an existing **Super Admin** HRMS account.
3. Go to **Stations → + Add Station**, create `"Main Entrance"` for your company, and click **Start Check-In QR**.
4. On a phone (HTTPS), log in as a test **Employee** assigned to that same company, tap **Scan QR to Check In**, scan the screen, capture a live selfie, and confirm the receipt appears.
5. Verify the record appears in both **Records** (with clickable private **In Photo**) and your existing HRMS **Attendances → Attendance Records** screen.
6. Confirm private storage protection: verify `storage/app/private/attendance-captures/` is **not** reachable via public URL.

---

## 6. Optional cPanel Cron (30-Day Photo Retention Cleanup)

QR expiry and capture grant expiry are enforced on every request — **cron is never required for correctness**.
If **cPanel → Cron Jobs** is available, add one standard Laravel scheduler entry (replace `<php-cli>` and `<hrms-path>` with your verified paths from `which php` and `pwd`):

```text
* * * * * <verified-php-cli> <absolute-hrms-path>/artisan schedule:run >> /dev/null 2>&1
```

Without cron, run cleanup manually whenever desired from cPanel Terminal:

```bash
php artisan attendance-app:prune --dry-run
php artisan attendance-app:prune
```

---

## 7. Safe Instant Rollback

1. **Instant Kill Switch (<10 seconds):**
   - Set `ATTENDANCE_APP_ENABLED=false` in `.env` and run `php artisan config:cache`.
   - Run `php artisan attendance-app:stop-all-sessions` (or add `--revoke` for security incidents).
   - Legacy HRMS login, attendance records, reports, and payroll continue unaffected; completed attendance records remain intact.
2. **Code Rollback (if needed):**
   - Revert to the previous git commit (`f06edbe6`) and remove `public/attendance-app/`.
   - **Do NOT run `migrate:fresh`, `db:wipe`, or restore an older database dump** over live payroll/attendance data; leave the additive `attendance_*` tables in place to preserve audit links.
