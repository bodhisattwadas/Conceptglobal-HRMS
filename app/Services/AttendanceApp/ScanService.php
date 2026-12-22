<?php

namespace App\Services\AttendanceApp;

use App\Exceptions\AttendanceAppException;
use App\Models\AttendanceCaptureSession;
use App\Models\AttendanceQrToken;
use App\Models\AttendanceSession;
use App\Models\AttendanceStation;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ScanService
{
    public function __construct(
        private readonly QrTokenService $qrTokens,
        private readonly StationSessionService $stationSessions,
        private readonly AttendanceWriter $attendanceWriter,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Atomically validate, consume the current QR token, generate the next QR token,
     * and issue a private short-lived capture grant bound to the authenticated employee.
     *
     * @return array<string, mixed>
     */
    public function scan(
        User $user,
        string $qrPayload,
        string $requestId,
        ?Request $request = null,
    ): array {
        $now = Carbon::now();

        $employee = $user->employee()->with('workInformation')->first();
        if (! $employee || ! $employee->is_active) {
            throw new AttendanceAppException(
                'EMPLOYEE_INACTIVE',
                'An active employee profile is required to scan attendance.',
                403
            );
        }

        $parsed = $this->qrTokens->parseAndDigest($qrPayload);
        $payloadFingerprint = hash('sha256', $parsed['digest']);

        // Recover idempotent retries before rejecting already-consumed tokens.
        $existingRetry = AttendanceCaptureSession::query()
            ->with(['station', 'session', 'attendanceRecord'])
            ->where('employee_id', $employee->id)
            ->where('scan_request_id', $requestId)
            ->first();

        if ($existingRetry !== null) {
            return $this->resolveIdempotentRetry($existingRetry, $payloadFingerprint, $now);
        }

        $tokenMeta = AttendanceQrToken::query()
            ->with('session.station')
            ->where('token_digest', $parsed['digest'])
            ->first();

        if ($tokenMeta === null || $tokenMeta->session === null || $tokenMeta->session->station === null) {
            throw new AttendanceAppException(
                'RESOURCE_NOT_FOUND',
                'Unrecognized QR code. Please scan the current code on the station screen.',
                404
            );
        }

        $stationId = $tokenMeta->session->station_id;
        $sessionId = $tokenMeta->session_id;
        $tokenId = $tokenMeta->id;

        return DB::transaction(function () use (
            $user,
            $employee,
            $stationId,
            $sessionId,
            $tokenId,
            $requestId,
            $payloadFingerprint,
            $now,
            $request
        ): array {
            // Strict global lock order: station -> session -> token -> employee
            /** @var AttendanceStation $lockedStation */
            $lockedStation = AttendanceStation::query()
                ->whereKey($stationId)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var AttendanceSession $lockedSession */
            $lockedSession = AttendanceSession::query()
                ->whereKey($sessionId)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var AttendanceQrToken $lockedToken */
            $lockedToken = AttendanceQrToken::query()
                ->whereKey($tokenId)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var Employee $lockedEmployee */
            $lockedEmployee = Employee::query()
                ->with('workInformation')
                ->whereKey($employee->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Re-check idempotency under row lock in case of concurrent duplicate requests.
            $lockedRetry = AttendanceCaptureSession::query()
                ->with(['station', 'session', 'attendanceRecord'])
                ->where('employee_id', $lockedEmployee->id)
                ->where('scan_request_id', $requestId)
                ->first();

            if ($lockedRetry !== null) {
                return $this->resolveIdempotentRetry($lockedRetry, $payloadFingerprint, $now);
            }

            if (! $lockedEmployee->is_active) {
                throw new AttendanceAppException(
                    'EMPLOYEE_INACTIVE',
                    'Your employee account is inactive or archived.',
                    403
                );
            }

            if (! $lockedStation->is_active) {
                throw new AttendanceAppException(
                    'STATION_NOT_ALLOWED',
                    'This attendance station is inactive.',
                    403
                );
            }

            $employeeCompanyId = $lockedEmployee->workInformation?->company_id;
            if ($employeeCompanyId !== null) {
                if ((int) $employeeCompanyId !== (int) $lockedStation->company_id) {
                    throw new AttendanceAppException(
                        'STATION_NOT_ALLOWED',
                        'You are not assigned to this station\'s company.',
                        403
                    );
                }
            } elseif (Company::query()->count() > 1) {
                throw new AttendanceAppException(
                    'STATION_NOT_ALLOWED',
                    'Your employee profile must be assigned to a company before scanning this station.',
                    403
                );
            }

            if (! $lockedSession->isActive()
                || (int) $lockedStation->current_session_id !== (int) $lockedSession->id
                || $this->stationSessions->hasIdleTimedOut($lockedSession, $now)) {
                throw new AttendanceAppException(
                    'SESSION_STOPPED',
                    'This attendance station session is no longer active.',
                    410
                );
            }

            if ($lockedToken->state === AttendanceQrToken::STATE_CONSUMED) {
                throw new AttendanceAppException(
                    'QR_USED',
                    'This QR was already scanned. Scan the new code.',
                    409
                );
            }

            if ($lockedToken->state === AttendanceQrToken::STATE_REVOKED) {
                throw new AttendanceAppException(
                    'SESSION_STOPPED',
                    'This QR code was revoked. Scan the current code on the station screen.',
                    410
                );
            }

            if ($lockedToken->state === AttendanceQrToken::STATE_EXPIRED
                || $now->gte($lockedToken->expires_at)
                || (int) $lockedSession->current_qr_token_id !== (int) $lockedToken->id) {
                throw new AttendanceAppException(
                    'QR_EXPIRED',
                    'This QR code has expired. Scan the new code.',
                    410
                );
            }

            // Validate HRMS punch rules (and resolve AUTO -> CHECK_IN or CHECK_OUT) BEFORE consuming or rotating the valid QR.
            $eligibility = $this->attendanceWriter->assertEligible($lockedEmployee, $lockedSession->punch_mode, $now);
            $resolvedPunchMode = $eligibility['punch_type'];

            // Supersede any abandoned pending capture grant for the same employee so only one live grant exists.
            AttendanceCaptureSession::query()
                ->where('employee_id', $lockedEmployee->id)
                ->where('status', AttendanceCaptureSession::STATUS_ISSUED)
                ->update([
                    'status' => AttendanceCaptureSession::STATUS_CANCELLED,
                    'cancelled_at' => $now,
                    'encrypted_replay_grant' => null,
                    'updated_at' => $now,
                ]);

            // Consume current QR (single winner) and clear encrypted display secret.
            $lockedToken->forceFill([
                'state' => AttendanceQrToken::STATE_CONSUMED,
                'consumed_at' => $now,
                'consumed_by_employee_id' => $lockedEmployee->id,
                'encrypted_display_token' => null,
            ])->save();

            // Immediately rotate to next QR in the same transaction (before selfie capture finishes).
            $this->qrTokens->issueForSession($lockedSession, $now);
            $lockedSession->forceFill(['last_activity_at' => $now])->save();

            $grantTtl = max(15, (int) config('attendance_app.capture_grant_ttl_seconds', 60));
            $grantBundle = $this->qrTokens->generateCaptureGrant();
            $expiresAt = $now->copy()->addSeconds($grantTtl);

            $captureSession = AttendanceCaptureSession::create([
                'scan_id' => (string) Str::uuid(),
                'employee_id' => $lockedEmployee->id,
                'user_id' => $user->id,
                'station_id' => $lockedStation->id,
                'session_id' => $lockedSession->id,
                'qr_token_id' => $lockedToken->id,
                'grant_digest' => $grantBundle['digest'],
                'encrypted_replay_grant' => Crypt::encryptString($grantBundle['grant']),
                'scan_request_id' => $requestId,
                'payload_fingerprint' => $payloadFingerprint,
                'punch_mode' => $resolvedPunchMode,
                'status' => AttendanceCaptureSession::STATUS_ISSUED,
                'accepted_at' => $now,
                'expires_at' => $expiresAt,
            ]);

            $this->audit->log('attendance_app.scan.accepted', $captureSession, null, [
                'employee_id' => $lockedEmployee->id,
                'station_id' => $lockedStation->id,
                'session_id' => $lockedSession->id,
                'punch_mode' => $resolvedPunchMode,
                'scan_id' => $captureSession->scan_id,
            ], $request);

            return [
                'status' => 'capture_required',
                'scan_id' => $captureSession->scan_id,
                'capture_grant' => $grantBundle['grant'],
                'expires_at' => $expiresAt->copy()->utc()->toIso8601String(),
                'station_name' => $lockedStation->name,
                'mode' => $resolvedPunchMode,
                'server_time' => $now->copy()->utc()->toIso8601String(),
            ];
        }, 3);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveIdempotentRetry(
        AttendanceCaptureSession $existing,
        string $payloadFingerprint,
        CarbonInterface $now,
    ): array {
        if (! hash_equals($existing->payload_fingerprint, $payloadFingerprint)) {
            throw new AttendanceAppException(
                'REQUEST_KEY_CONFLICT',
                'This request ID was already used for a different QR payload.',
                409
            );
        }

        if ($existing->status === AttendanceCaptureSession::STATUS_COMPLETED) {
            return [
                'status' => 'completed',
                'scan_id' => $existing->scan_id,
                'attendance_record_id' => $existing->attendance_record_id,
                'station_name' => $existing->station?->name ?? 'Station',
                'mode' => $existing->punch_mode,
                'server_time' => $now->copy()->utc()->toIso8601String(),
            ];
        }

        if ($existing->status === AttendanceCaptureSession::STATUS_REVOKED
            || $existing->session?->isSecurityRevoked()) {
            throw new AttendanceAppException(
                'SESSION_STOPPED',
                'This capture session was revoked. Please scan a new QR code.',
                410
            );
        }

        if ($existing->status !== AttendanceCaptureSession::STATUS_ISSUED
            || $now->gte($existing->expires_at)
            || ! is_string($existing->encrypted_replay_grant)) {
            throw new AttendanceAppException(
                'CAPTURE_EXPIRED',
                'Your capture grant expired or was cancelled. Please scan a new QR code.',
                410
            );
        }

        try {
            $grant = Crypt::decryptString($existing->encrypted_replay_grant);
        } catch (Throwable) {
            throw new AttendanceAppException(
                'CAPTURE_EXPIRED',
                'Your capture grant could not be recovered. Please scan a new QR code.',
                410
            );
        }

        return [
            'status' => 'capture_required',
            'scan_id' => $existing->scan_id,
            'capture_grant' => $grant,
            'expires_at' => $existing->expires_at->copy()->utc()->toIso8601String(),
            'station_name' => $existing->station?->name ?? 'Station',
            'mode' => $existing->punch_mode,
            'server_time' => $now->copy()->utc()->toIso8601String(),
        ];
    }
}
