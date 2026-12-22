<?php

namespace App\Console\Commands;

use App\Models\AttendanceCaptureSession;
use App\Models\AttendanceQrToken;
use App\Models\AttendanceSession;
use App\Models\AttendanceStation;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class StopAttendanceSessionsCommand extends Command
{
    protected $signature = 'attendance-app:stop-all-sessions
                            {--revoke : Security-revoke sessions and cancel all pending capture grants}
                            {--reason=Maintenance stop : Reason recorded in session history}';

    protected $description = 'Stop (or security-revoke) all active QR attendance station sessions safely.';

    public function handle(AuditLogger $audit): int
    {
        $revoke = (bool) $this->option('revoke');
        $reason = (string) ($this->option('reason') ?: 'Maintenance stop');
        $now = Carbon::now();

        $count = DB::transaction(function () use ($revoke, $reason, $now, $audit): int {
            $sessions = AttendanceSession::query()
                ->where('status', AttendanceSession::STATUS_ACTIVE)
                ->lockForUpdate()
                ->get();

            foreach ($sessions as $session) {
                $session->forceFill([
                    'status' => $revoke ? AttendanceSession::STATUS_SECURITY_REVOKED : AttendanceSession::STATUS_STOPPED,
                    'ended_at' => $now,
                    'current_qr_token_id' => null,
                    'stop_reason' => $reason,
                ])->save();

                AttendanceStation::query()
                    ->whereKey($session->station_id)
                    ->where('current_session_id', $session->id)
                    ->update(['current_session_id' => null, 'updated_at' => $now]);

                AttendanceQrToken::query()
                    ->where('session_id', $session->id)
                    ->where('state', AttendanceQrToken::STATE_ISSUED)
                    ->update([
                        'state' => AttendanceQrToken::STATE_REVOKED,
                        'revoked_at' => $now,
                        'encrypted_display_token' => null,
                        'updated_at' => $now,
                    ]);

                if ($revoke) {
                    AttendanceCaptureSession::query()
                        ->where('session_id', $session->id)
                        ->where('status', AttendanceCaptureSession::STATUS_ISSUED)
                        ->update([
                            'status' => AttendanceCaptureSession::STATUS_REVOKED,
                            'encrypted_replay_grant' => null,
                            'updated_at' => $now,
                        ]);
                }
            }

            if ($sessions->isNotEmpty()) {
                $audit->log('attendance_app.maintenance.stop_all', 'attendance_app', null, [
                    'sessions_affected' => $sessions->count(),
                    'security_revoked' => $revoke,
                    'reason' => $reason,
                ]);
            }

            return $sessions->count();
        });

        $verb = $revoke ? 'Security-revoked' : 'Stopped';
        $this->info("{$verb} {$count} active attendance session(s).");

        return self::SUCCESS;
    }
}
