<?php

namespace App\Services\AttendanceApp;

use App\Exceptions\AttendanceAppException;
use App\Models\AttendanceCaptureSession;
use App\Models\AttendanceQrToken;
use App\Models\AttendanceSession;
use App\Models\AttendanceStation;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StationSessionService
{
    public function __construct(
        private readonly QrTokenService $qrTokens,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Start an active QR session on an eligible station.
     *
     * @return array{session: AttendanceSession, qr_payload: string, token: AttendanceQrToken, server_time: CarbonInterface}
     */
    public function startSession(
        AttendanceStation $station,
        User $actor,
        string $punchMode,
        ?Request $request = null,
    ): array {
        $now = Carbon::now();

        return DB::transaction(function () use ($station, $actor, $punchMode, $now, $request): array {
            /** @var AttendanceStation $lockedStation */
            $lockedStation = AttendanceStation::query()
                ->whereKey($station->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedStation->is_active) {
                throw new AttendanceAppException(
                    'STATION_NOT_ALLOWED',
                    'This attendance station is inactive.',
                    403
                );
            }

            if (! $lockedStation->allowsMode($punchMode)) {
                throw new AttendanceAppException(
                    'ATTENDANCE_RULE_REJECTED',
                    "Punch mode {$punchMode} is not permitted on this station.",
                    422
                );
            }

            if ($lockedStation->current_session_id !== null) {
                $existing = AttendanceSession::query()
                    ->whereKey($lockedStation->current_session_id)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null && $existing->isActive()) {
                    if ($this->hasIdleTimedOut($existing, $now)) {
                        $this->expireSessionLocked($lockedStation, $existing, $now, 'Session timed out due to inactivity.');
                    } else {
                        throw new AttendanceAppException(
                            'SESSION_ALREADY_ACTIVE',
                            'An active QR session is already running on this station.',
                            409,
                            ['active_session_id' => $existing->id]
                        );
                    }
                } else {
                    $lockedStation->forceFill(['current_session_id' => null])->save();
                }
            }

            $session = AttendanceSession::create([
                'station_id' => $lockedStation->id,
                'initiated_by' => $actor->id,
                'status' => AttendanceSession::STATUS_ACTIVE,
                'punch_mode' => $punchMode,
                'started_at' => $now,
                'last_activity_at' => $now,
                'sequence' => 0,
            ]);

            $issued = $this->qrTokens->issueForSession($session, $now);

            $lockedStation->forceFill(['current_session_id' => $session->id])->save();

            $this->audit->log('attendance_app.session.started', $session, null, [
                'station_id' => $lockedStation->id,
                'company_id' => $lockedStation->company_id,
                'punch_mode' => $punchMode,
            ], $request);

            return [
                'session' => $session->fresh(['station']),
                'qr_payload' => $issued['payload'],
                'token' => $issued['token'],
                'server_time' => $now,
            ];
        }, 3);
    }

    /**
     * Side-effect-free read of the current QR state for an active session.
     * Signals `needs_refresh = true` if the current QR has expired so the client can POST /refresh.
     *
     * @return array<string, mixed>
     */
    public function readCurrentQr(AttendanceSession $session): array
    {
        $now = Carbon::now();
        $session->refresh()->loadMissing('station', 'currentQrToken');

        if (! $session->isActive() || $this->hasIdleTimedOut($session, $now)) {
            $effectiveStatus = $session->isActive()
                ? AttendanceSession::STATUS_TIMED_OUT
                : $session->status;

            throw new AttendanceAppException(
                'SESSION_STOPPED',
                $effectiveStatus === AttendanceSession::STATUS_TIMED_OUT
                    ? 'This attendance session timed out due to inactivity.'
                    : 'This attendance session is no longer active.',
                410,
                [
                    'status' => $effectiveStatus,
                    'station_id' => $session->station_id,
                ]
            );
        }

        $token = $session->currentQrToken;
        $isExpired = $token === null
            || $token->state !== AttendanceQrToken::STATE_ISSUED
            || $now->gte($token->expires_at);

        $payload = ! $isExpired && $token !== null
            ? $this->qrTokens->decryptDisplayPayload($token)
            : null;

        if ($payload === null) {
            $isExpired = true;
        }

        return [
            'session_id' => $session->id,
            'station_id' => $session->station_id,
            'station_name' => $session->station?->name ?? 'Station',
            'location_label' => $session->station?->location_label,
            'mode' => $session->punch_mode,
            'status' => $session->status,
            'sequence' => (int) ($token?->sequence ?? $session->sequence),
            'qr_payload' => $isExpired ? null : $payload,
            'needs_refresh' => $isExpired,
            'pending_capture' => $this->nextPendingCapture($session, $now),
            'server_time' => $now->copy()->utc()->toIso8601String(),
            'expires_at' => $token?->expires_at?->copy()->utc()->toIso8601String(),
            'poll_interval_ms' => (int) config('attendance_app.poll_interval_ms', 1000),
        ];
    }

    /**
     * Atomically ensure an active session has a valid unexpired QR token and update heartbeat.
     * Multiple concurrent refreshes will never generate duplicate valid QRs.
     *
     * @return array<string, mixed>
     */
    public function refreshQr(AttendanceSession $session, User $actor): array
    {
        $now = Carbon::now();

        return DB::transaction(function () use ($session, $now): array {
            /** @var AttendanceStation $lockedStation */
            $lockedStation = AttendanceStation::query()
                ->whereKey($session->station_id)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var AttendanceSession $lockedSession */
            $lockedSession = AttendanceSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedSession->isActive()) {
                throw new AttendanceAppException(
                    'SESSION_STOPPED',
                    'This attendance session is no longer active.',
                    410,
                    [
                        'status' => $lockedSession->status,
                        'station_id' => $lockedSession->station_id,
                    ]
                );
            }

            if ($this->hasIdleTimedOut($lockedSession, $now)) {
                $this->expireSessionLocked($lockedStation, $lockedSession, $now, 'Session timed out due to inactivity.');

                throw new AttendanceAppException(
                    'SESSION_STOPPED',
                    'This attendance session timed out due to inactivity.',
                    410,
                    [
                        'status' => AttendanceSession::STATUS_TIMED_OUT,
                        'station_id' => $lockedSession->station_id,
                    ]
                );
            }

            $currentToken = $lockedSession->current_qr_token_id !== null
                ? AttendanceQrToken::query()
                    ->whereKey($lockedSession->current_qr_token_id)
                    ->lockForUpdate()
                    ->first()
                : null;

            $payload = null;
            $needsNewToken = true;

            if ($currentToken !== null
                && $currentToken->state === AttendanceQrToken::STATE_ISSUED
                && $now->lt($currentToken->expires_at)) {
                $payload = $this->qrTokens->decryptDisplayPayload($currentToken);
                if ($payload !== null) {
                    $needsNewToken = false;
                }
            }

            if ($needsNewToken) {
                if ($currentToken !== null && $currentToken->state === AttendanceQrToken::STATE_ISSUED) {
                    $currentToken->forceFill([
                        'state' => AttendanceQrToken::STATE_EXPIRED,
                        'encrypted_display_token' => null,
                    ])->save();
                }

                $issued = $this->qrTokens->issueForSession($lockedSession, $now);
                $currentToken = $issued['token'];
                $payload = $issued['payload'];
            }

            $heartbeatSeconds = (int) config('attendance_app.heartbeat_write_interval_seconds', 30);
            if ($needsNewToken || $lockedSession->last_activity_at === null || $lockedSession->last_activity_at->lte($now->copy()->subSeconds($heartbeatSeconds))) {
                $lockedSession->forceFill(['last_activity_at' => $now])->save();
            }

            return [
                'session_id' => $lockedSession->id,
                'station_id' => $lockedSession->station_id,
                'station_name' => $lockedStation->name,
                'location_label' => $lockedStation->location_label,
                'mode' => $lockedSession->punch_mode,
                'status' => $lockedSession->status,
                'sequence' => (int) $currentToken->sequence,
                'qr_payload' => $payload,
                'needs_refresh' => false,
                'pending_capture' => $this->nextPendingCapture($lockedSession, $now),
                'server_time' => $now->copy()->utc()->toIso8601String(),
                'expires_at' => $currentToken->expires_at->copy()->utc()->toIso8601String(),
                'poll_interval_ms' => (int) config('attendance_app.poll_interval_ms', 1000),
            ];
        }, 3);
    }

    /**
     * Stop or security-revoke a station session.
     * Normal stop lets unexpired pending capture grants finish; security revoke invalidates them immediately.
     */
    public function stopSession(
        AttendanceSession $session,
        User $actor,
        ?string $reason = null,
        bool $securityRevoke = false,
        ?Request $request = null,
    ): AttendanceSession {
        $now = Carbon::now();

        return DB::transaction(function () use ($session, $actor, $reason, $securityRevoke, $now, $request): AttendanceSession {
            /** @var AttendanceStation $lockedStation */
            $lockedStation = AttendanceStation::query()
                ->whereKey($session->station_id)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var AttendanceSession $lockedSession */
            $lockedSession = AttendanceSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->firstOrFail();

            $targetStatus = $securityRevoke
                ? AttendanceSession::STATUS_SECURITY_REVOKED
                : AttendanceSession::STATUS_STOPPED;

            if ($lockedSession->isActive() || ($securityRevoke && ! $lockedSession->isSecurityRevoked())) {
                $lockedSession->forceFill([
                    'status' => $targetStatus,
                    'ended_at' => $lockedSession->ended_at ?? $now,
                    'current_qr_token_id' => null,
                    'stopped_by' => $actor->id,
                    'stop_reason' => $reason ?? ($securityRevoke ? 'Security revocation' : 'Stopped by operator'),
                ])->save();
            }

            if ((int) $lockedStation->current_session_id === (int) $lockedSession->id) {
                $lockedStation->forceFill(['current_session_id' => null])->save();
            }

            AttendanceQrToken::query()
                ->where('session_id', $lockedSession->id)
                ->where('state', AttendanceQrToken::STATE_ISSUED)
                ->update([
                    'state' => AttendanceQrToken::STATE_REVOKED,
                    'revoked_at' => $now,
                    'encrypted_display_token' => null,
                    'updated_at' => $now,
                ]);

            if ($securityRevoke) {
                AttendanceCaptureSession::query()
                    ->where('session_id', $lockedSession->id)
                    ->where('status', AttendanceCaptureSession::STATUS_ISSUED)
                    ->update([
                        'status' => AttendanceCaptureSession::STATUS_REVOKED,
                        'encrypted_replay_grant' => null,
                        'updated_at' => $now,
                    ]);
            }

            $this->audit->log(
                $securityRevoke ? 'attendance_app.session.revoked' : 'attendance_app.session.stopped',
                $lockedSession,
                null,
                [
                    'station_id' => $lockedStation->id,
                    'status' => $targetStatus,
                    'reason' => $lockedSession->stop_reason,
                ],
                $request
            );

            return $lockedSession->fresh(['station']);
        }, 3);
    }

    /**
     * Separate counts for accepted scans, awaiting capture, completed attendance, and expired/cancelled/revoked.
     *
     * @return array<string, mixed>
     */
    public function summary(AttendanceSession $session): array
    {
        $now = Carbon::now();
        $session->refresh()->loadMissing('station');

        $captures = AttendanceCaptureSession::query()
            ->where('session_id', $session->id)
            ->get(['status', 'expires_at']);

        $awaiting = 0;
        $completed = 0;
        $expired = 0;
        $cancelled = 0;
        $revoked = 0;

        foreach ($captures as $item) {
            if ($item->status === AttendanceCaptureSession::STATUS_COMPLETED) {
                $completed++;
            } elseif ($item->status === AttendanceCaptureSession::STATUS_CANCELLED) {
                $cancelled++;
            } elseif ($item->status === AttendanceCaptureSession::STATUS_REVOKED) {
                $revoked++;
            } elseif ($item->status === AttendanceCaptureSession::STATUS_EXPIRED
                || ($item->status === AttendanceCaptureSession::STATUS_ISSUED && $now->gte($item->expires_at))) {
                $expired++;
            } else {
                $awaiting++;
            }
        }

        return [
            'session_id' => $session->id,
            'station_id' => $session->station_id,
            'station_name' => $session->station?->name ?? 'Station',
            'mode' => $session->punch_mode,
            'status' => $session->status,
            'started_at' => $session->started_at?->copy()->utc()->toIso8601String(),
            'ended_at' => $session->ended_at?->copy()->utc()->toIso8601String(),
            'counts' => [
                'accepted_scans' => $captures->count(),
                'awaiting_capture' => $awaiting,
                'completed' => $completed,
                'expired' => $expired,
                'cancelled' => $cancelled,
                'revoked' => $revoked,
            ],
            'server_time' => $now->copy()->utc()->toIso8601String(),
        ];
    }

    public function hasIdleTimedOut(AttendanceSession $session, CarbonInterface $now): bool
    {
        $timeoutMinutes = (int) config('attendance_app.session_idle_timeout_minutes', 15);
        if ($timeoutMinutes <= 0) {
            return false;
        }

        $lastActive = $session->last_activity_at ?? $session->started_at;

        return $lastActive !== null && $lastActive->copy()->addMinutes($timeoutMinutes)->lte($now);
    }

    /**
     * Return the oldest unexpired pending capture session awaiting a photo from this station's camera.
     * Exposes only first name + scan_id + timing metadata (no secrets or full PII).
     *
     * @return array<string, mixed>|null
     */
    private function nextPendingCapture(AttendanceSession $session, CarbonInterface $now): ?array
    {
        $pending = AttendanceCaptureSession::query()
            ->with('employee:id,first_name')
            ->where('session_id', $session->id)
            ->where('status', AttendanceCaptureSession::STATUS_ISSUED)
            ->where('expires_at', '>', $now)
            ->orderBy('accepted_at')
            ->orderBy('id')
            ->first();

        if ($pending === null) {
            return null;
        }

        return [
            'scan_id' => $pending->scan_id,
            'employee_first_name' => $pending->employee?->first_name ?? 'Employee',
            'mode' => $pending->punch_mode,
            'accepted_at' => $pending->accepted_at?->copy()->utc()->toIso8601String(),
            'expires_at' => $pending->expires_at?->copy()->utc()->toIso8601String(),
        ];
    }

    private function expireSessionLocked(
        AttendanceStation $lockedStation,
        AttendanceSession $lockedSession,
        CarbonInterface $now,
        string $reason,
    ): void {
        $lockedSession->forceFill([
            'status' => AttendanceSession::STATUS_TIMED_OUT,
            'ended_at' => $now,
            'current_qr_token_id' => null,
            'stop_reason' => $reason,
        ])->save();

        if ((int) $lockedStation->current_session_id === (int) $lockedSession->id) {
            $lockedStation->forceFill(['current_session_id' => null])->save();
        }

        AttendanceQrToken::query()
            ->where('session_id', $lockedSession->id)
            ->where('state', AttendanceQrToken::STATE_ISSUED)
            ->update([
                'state' => AttendanceQrToken::STATE_EXPIRED,
                'encrypted_display_token' => null,
                'updated_at' => $now,
            ]);
    }
}
