<?php

namespace App\Console\Commands;

use App\Models\AttendanceAppToken;
use App\Models\AttendanceCapture;
use App\Models\AttendanceCaptureSession;
use App\Models\AttendanceQrToken;
use App\Models\AttendanceSession;
use App\Models\AttendanceStation;
use App\Services\AttendanceApp\CaptureStorageService;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneAttendanceAppCommand extends Command
{
    protected $signature = 'attendance-app:prune
                            {--dry-run : Report counts without modifying records or deleting files}
                            {--batch=200 : Maximum capture files to purge per run}';

    protected $description = 'Clean up expired QR display secrets, stale sessions/grants, staging files, and retention-expired attendance photos.';

    public function handle(CaptureStorageService $storage, AuditLogger $audit): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $batch = max(1, min(1000, (int) $this->option('batch')));
        $now = Carbon::now();

        $idleMinutes = (int) config('attendance_app.session_idle_timeout_minutes', 15);

        // 1. Idle-timed-out active sessions (skipped when idle timeout is disabled via 0)
        $staleSessions = $idleMinutes > 0
            ? AttendanceSession::query()
                ->where('status', AttendanceSession::STATUS_ACTIVE)
                ->where('last_activity_at', '<=', $now->copy()->subMinutes($idleMinutes))
                ->get()
            : collect();

        $timedOutCount = $staleSessions->count();
        if (! $dryRun && $timedOutCount > 0) {
            foreach ($staleSessions as $session) {
                $session->forceFill([
                    'status' => AttendanceSession::STATUS_TIMED_OUT,
                    'ended_at' => $now,
                    'current_qr_token_id' => null,
                    'stop_reason' => 'Timed out by maintenance prune',
                ])->save();

                AttendanceStation::query()
                    ->whereKey($session->station_id)
                    ->where('current_session_id', $session->id)
                    ->update(['current_session_id' => null, 'updated_at' => $now]);
            }
        }

        // 2. Expired QR tokens (clear encrypted display secrets early)
        $expiredQrQuery = AttendanceQrToken::query()
            ->where(function ($q) use ($now): void {
                $q->where('state', AttendanceQrToken::STATE_ISSUED)->where('expires_at', '<=', $now);
            })
            ->orWhere(function ($q): void {
                $q->where('state', '!=', AttendanceQrToken::STATE_ISSUED)->whereNotNull('encrypted_display_token');
            });

        $expiredQrCount = $expiredQrQuery->count();
        if (! $dryRun && $expiredQrCount > 0) {
            AttendanceQrToken::query()
                ->where('state', AttendanceQrToken::STATE_ISSUED)
                ->where('expires_at', '<=', $now)
                ->update([
                    'state' => AttendanceQrToken::STATE_EXPIRED,
                    'encrypted_display_token' => null,
                    'updated_at' => $now,
                ]);

            AttendanceQrToken::query()
                ->where('state', '!=', AttendanceQrToken::STATE_ISSUED)
                ->whereNotNull('encrypted_display_token')
                ->update([
                    'encrypted_display_token' => null,
                    'updated_at' => $now,
                ]);
        }

        // 3. Expired pending capture sessions (clear encrypted replay grants)
        $expiredGrantsCount = AttendanceCaptureSession::query()
            ->where('status', AttendanceCaptureSession::STATUS_ISSUED)
            ->where('expires_at', '<=', $now)
            ->count();

        if (! $dryRun && $expiredGrantsCount > 0) {
            AttendanceCaptureSession::query()
                ->where('status', AttendanceCaptureSession::STATUS_ISSUED)
                ->where('expires_at', '<=', $now)
                ->update([
                    'status' => AttendanceCaptureSession::STATUS_EXPIRED,
                    'encrypted_replay_grant' => null,
                    'updated_at' => $now,
                ]);
        }

        // 4. Stale staging files older than 1 hour
        $disk = (string) config('attendance_app.photo.disk', 'local');
        $stagingPrefix = trim((string) config('attendance_app.photo.base_path', 'attendance-captures'), '/').'/staging';
        $stagingDeleted = 0;
        $fs = Storage::disk($disk);

        if ($fs->exists($stagingPrefix)) {
            $cutoffTs = $now->copy()->subHour()->timestamp;
            foreach ($fs->files($stagingPrefix) as $filePath) {
                if ($fs->lastModified($filePath) <= $cutoffTs) {
                    $stagingDeleted++;
                    if (! $dryRun) {
                        $storage->deleteSafely($disk, $filePath);
                    }
                }
            }
        }

        // 5. Retention-expired capture photos (attendance_records remain intact)
        $dueCaptures = AttendanceCapture::query()
            ->whereNull('purged_at')
            ->where('retain_until', '<=', $now)
            ->orderBy('retain_until')
            ->limit($batch)
            ->get();

        $purgedPhotos = 0;
        $failedPurges = 0;

        foreach ($dueCaptures as $capture) {
            if ($dryRun) {
                $purgedPhotos++;

                continue;
            }

            if ($storage->deleteSafely($capture->storage_disk, $capture->storage_key)) {
                $capture->forceFill(['purged_at' => $now])->save();
                $purgedPhotos++;
            } else {
                $failedPurges++;
            }
        }

        // 6. Expired or revoked native mobile tokens older than 7 days
        $tokenCutoff = $now->copy()->subDays(7);
        $expiredTokensQuery = AttendanceAppToken::query()
            ->where(function ($q) use ($tokenCutoff): void {
                $q->where('expires_at', '<=', $tokenCutoff)
                    ->orWhere(fn ($r) => $r->whereNotNull('revoked_at')->where('revoked_at', '<=', $tokenCutoff));
            });
        $expiredTokensCount = $expiredTokensQuery->count();
        if (! $dryRun && $expiredTokensCount > 0) {
            $expiredTokensQuery->delete();
        }

        if (! $dryRun && ($timedOutCount > 0 || $expiredGrantsCount > 0 || $purgedPhotos > 0 || $expiredTokensCount > 0)) {
            $audit->log('attendance_app.maintenance.pruned', 'attendance_app', null, [
                'timed_out_sessions' => $timedOutCount,
                'expired_qr_tokens' => $expiredQrCount,
                'expired_capture_grants' => $expiredGrantsCount,
                'staging_files_cleaned' => $stagingDeleted,
                'photos_purged' => $purgedPhotos,
                'photo_purge_failures' => $failedPurges,
                'native_tokens_pruned' => $expiredTokensCount,
            ]);
        }

        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        $this->info("{$prefix}Sessions timed out: {$timedOutCount}");
        $this->info("{$prefix}Expired QR tokens cleaned: {$expiredQrCount}");
        $this->info("{$prefix}Expired capture grants cleaned: {$expiredGrantsCount}");
        $this->info("{$prefix}Stale staging files cleaned: {$stagingDeleted}");
        $this->info("{$prefix}Retention-expired photos purged: {$purgedPhotos} (failures: {$failedPurges})");
        $this->info("{$prefix}Expired native tokens pruned: {$expiredTokensCount}");

        return $failedPurges > 0 ? self::FAILURE : self::SUCCESS;
    }
}
