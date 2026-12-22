<?php

namespace App\Services\AttendanceApp;

use App\Exceptions\AttendanceAppException;
use App\Models\AttendanceCapture;
use App\Models\AttendanceCaptureSession;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\LateArrivalService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

class CaptureService
{
    public function __construct(
        private readonly CaptureStorageService $storage,
        private readonly AttendanceWriter $attendanceWriter,
        private readonly LateArrivalService $lateArrival,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Validate capture grant + live selfie, store privately, and commit authoritative attendance.
     *
     * @return array<string, mixed>
     */
    public function submit(
        User $user,
        string $scanId,
        string $plainGrant,
        string $requestId,
        UploadedFile $photo,
        ?Request $request = null,
    ): array {
        $now = Carbon::now();

        $employee = $user->employee()->with('workInformation')->first();
        if (! $employee || ! $employee->is_active) {
            throw new AttendanceAppException(
                'EMPLOYEE_INACTIVE',
                'An active employee profile is required to submit attendance.',
                403
            );
        }

        $captureSession = AttendanceCaptureSession::query()
            ->with(['station', 'session', 'attendanceRecord', 'capture'])
            ->where('scan_id', $scanId)
            ->first();

        if ($captureSession === null) {
            throw new AttendanceAppException('RESOURCE_NOT_FOUND', 'Capture session not found.', 404);
        }

        if ((int) $captureSession->employee_id !== (int) $employee->id) {
            throw new AttendanceAppException(
                'NOT_AUTHORIZED',
                'You are not authorized to submit this capture session.',
                403
            );
        }

        if (! hash_equals($captureSession->grant_digest, hash('sha256', $plainGrant))) {
            throw new AttendanceAppException(
                'NOT_AUTHORIZED',
                'Invalid capture grant.',
                403
            );
        }

        $realPath = $photo->getRealPath();
        $rawHash = (is_string($realPath) && is_file($realPath))
            ? (hash_file('sha256', $realPath) ?: '')
            : '';
        $requestFingerprint = hash('sha256', $scanId.'|'.$rawHash);

        // Idempotent retry recovery (even if original grant has since expired).
        $existingCapture = AttendanceCapture::query()
            ->with(['captureSession.station', 'attendanceRecord'])
            ->where('employee_id', $employee->id)
            ->where('capture_request_key', $requestId)
            ->first();

        if ($existingCapture !== null) {
            return $this->resolveIdempotentCapture($existingCapture, $requestFingerprint, $employee);
        }

        // Fast-fail grant state before decoding uploaded image bytes.
        $this->assertCaptureSessionSubmittable($captureSession, $captureSession->session, $now);

        // Validate, strip EXIF, re-encode JPEG, and promote to private disk BEFORE DB write.
        $stored = $this->storage->storeNormalized($photo);

        try {
            return DB::transaction(function () use (
                $captureSession,
                $employee,
                $requestId,
                $requestFingerprint,
                $stored,
                $now,
                $request
            ): array {
                // Consistent lock order: session -> capture_session -> employee
                /** @var AttendanceSession $lockedSession */
                $lockedSession = AttendanceSession::query()
                    ->whereKey($captureSession->session_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                /** @var AttendanceCaptureSession $lockedCaptureSession */
                $lockedCaptureSession = AttendanceCaptureSession::query()
                    ->with('station')
                    ->whereKey($captureSession->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                /** @var Employee $lockedEmployee */
                $lockedEmployee = Employee::query()
                    ->with('workInformation')
                    ->whereKey($employee->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Re-check idempotency under lock for concurrent double-submit protection.
                $lockedExisting = AttendanceCapture::query()
                    ->with(['captureSession.station', 'attendanceRecord'])
                    ->where('employee_id', $lockedEmployee->id)
                    ->where('capture_request_key', $requestId)
                    ->first();

                if ($lockedExisting !== null) {
                    $this->storage->deleteSafely($stored['disk'], $stored['storage_key']);

                    return $this->resolveIdempotentCapture($lockedExisting, $requestFingerprint, $lockedEmployee);
                }

                if (! $lockedEmployee->is_active) {
                    throw new AttendanceAppException(
                        'EMPLOYEE_INACTIVE',
                        'Your employee account is inactive or archived.',
                        403
                    );
                }

                $this->assertCaptureSessionSubmittable($lockedCaptureSession, $lockedSession, $now);

                // Commit authoritative attendance using server QR scan acceptance timestamp.
                $record = $this->attendanceWriter->recordPunch(
                    $lockedEmployee,
                    $lockedCaptureSession->punch_mode,
                    $lockedCaptureSession->accepted_at,
                    'qr_app'
                );

                $retentionDays = max(1, (int) config('attendance_app.photo.retention_days', 30));

                $capture = AttendanceCapture::create([
                    'capture_session_id' => $lockedCaptureSession->id,
                    'employee_id' => $lockedEmployee->id,
                    'attendance_record_id' => $record->id,
                    'punch_type' => $lockedCaptureSession->punch_mode,
                    'storage_disk' => $stored['disk'],
                    'storage_key' => $stored['storage_key'],
                    'sha256' => $stored['sha256'],
                    'mime' => $stored['mime'],
                    'bytes' => $stored['bytes'],
                    'width' => $stored['width'],
                    'height' => $stored['height'],
                    'uploaded_at' => $now,
                    'retain_until' => $now->copy()->addDays($retentionDays),
                    'capture_request_key' => $requestId,
                    'request_fingerprint' => $requestFingerprint,
                ]);

                $lockedCaptureSession->forceFill([
                    'status' => AttendanceCaptureSession::STATUS_COMPLETED,
                    'completed_at' => $now,
                    'attendance_record_id' => $record->id,
                    'encrypted_replay_grant' => null,
                ])->save();

                $this->audit->log('attendance_app.capture.completed', $capture, null, [
                    'employee_id' => $lockedEmployee->id,
                    'attendance_record_id' => $record->id,
                    'punch_type' => $lockedCaptureSession->punch_mode,
                    'scan_id' => $lockedCaptureSession->scan_id,
                    'bytes' => $stored['bytes'],
                ], $request);

                return $this->receiptPayload($lockedCaptureSession, $record, $lockedEmployee);
            }, 3);
        } catch (Throwable $e) {
            // Rollback safeguard: remove unreferenced private photo file.
            $this->storage->deleteSafely($stored['disk'], $stored['storage_key']);

            throw $e;
        }
    }

    /**
     * Check status or recover authoritative receipt for the employee's own scan_id.
     *
     * @return array<string, mixed>
     */
    public function status(User $user, string $scanId): array
    {
        $now = Carbon::now();
        $employee = $user->employee;

        if (! $employee) {
            throw new AttendanceAppException('EMPLOYEE_INACTIVE', 'Employee profile required.', 403);
        }

        $captureSession = AttendanceCaptureSession::query()
            ->with(['station', 'session', 'attendanceRecord'])
            ->where('scan_id', $scanId)
            ->first();

        if ($captureSession === null) {
            throw new AttendanceAppException('RESOURCE_NOT_FOUND', 'Capture session not found.', 404);
        }

        if ((int) $captureSession->employee_id !== (int) $employee->id) {
            throw new AttendanceAppException('NOT_AUTHORIZED', 'Access denied.', 403);
        }

        $effectiveStatus = $captureSession->status;
        if ($effectiveStatus === AttendanceCaptureSession::STATUS_ISSUED) {
            if ($captureSession->session?->isSecurityRevoked()) {
                $effectiveStatus = AttendanceCaptureSession::STATUS_REVOKED;
            } elseif ($now->gte($captureSession->expires_at)) {
                $effectiveStatus = AttendanceCaptureSession::STATUS_EXPIRED;
            }
        }

        $response = [
            'scan_id' => $captureSession->scan_id,
            'status' => $effectiveStatus,
            'mode' => $captureSession->punch_mode,
            'station_name' => $captureSession->station?->name ?? 'Station',
            'accepted_at' => $captureSession->accepted_at?->copy()->utc()->toIso8601String(),
            'expires_at' => $captureSession->expires_at?->copy()->utc()->toIso8601String(),
            'server_time' => $now->copy()->utc()->toIso8601String(),
        ];

        if ($effectiveStatus === AttendanceCaptureSession::STATUS_COMPLETED && $captureSession->attendanceRecord !== null) {
            $response['receipt'] = $this->receiptPayload($captureSession, $captureSession->attendanceRecord, $employee);
        }

        return $response;
    }

    /**
     * Cancel an employee's own pending capture grant.
     *
     * @return array<string, mixed>
     */
    public function cancel(User $user, string $scanId, ?Request $request = null): array
    {
        $now = Carbon::now();
        $employee = $user->employee;

        if (! $employee) {
            throw new AttendanceAppException('EMPLOYEE_INACTIVE', 'Employee profile required.', 403);
        }

        return DB::transaction(function () use ($employee, $scanId, $now, $request): array {
            $captureSession = AttendanceCaptureSession::query()
                ->where('scan_id', $scanId)
                ->lockForUpdate()
                ->first();

            if ($captureSession === null) {
                throw new AttendanceAppException('RESOURCE_NOT_FOUND', 'Capture session not found.', 404);
            }

            if ((int) $captureSession->employee_id !== (int) $employee->id) {
                throw new AttendanceAppException('NOT_AUTHORIZED', 'Access denied.', 403);
            }

            if ($captureSession->status === AttendanceCaptureSession::STATUS_COMPLETED) {
                throw new AttendanceAppException(
                    'DUPLICATE_PUNCH',
                    'Attendance has already been recorded for this scan.',
                    409
                );
            }

            if ($captureSession->status === AttendanceCaptureSession::STATUS_ISSUED) {
                $captureSession->forceFill([
                    'status' => AttendanceCaptureSession::STATUS_CANCELLED,
                    'cancelled_at' => $now,
                    'encrypted_replay_grant' => null,
                ])->save();

                $this->audit->log('attendance_app.capture.cancelled', $captureSession, null, [
                    'employee_id' => $employee->id,
                    'scan_id' => $captureSession->scan_id,
                ], $request);
            }

            return [
                'scan_id' => $captureSession->scan_id,
                'status' => $captureSession->status,
                'server_time' => $now->copy()->utc()->toIso8601String(),
            ];
        }, 3);
    }

    /**
     * Submit a live photo captured by the trusted station kiosk's front camera.
     * Authorized by the station operator's policy for $session; bound strictly to $session->id + $scanId.
     *
     * @return array<string, mixed>
     */
    public function submitFromStation(
        User $operator,
        AttendanceSession $session,
        string $scanId,
        string $requestId,
        UploadedFile $photo,
        ?Request $request = null,
    ): array {
        $now = Carbon::now();

        $captureSession = AttendanceCaptureSession::query()
            ->with(['station', 'session', 'employee.workInformation', 'attendanceRecord'])
            ->where('scan_id', $scanId)
            ->first();

        if ($captureSession === null || (int) $captureSession->session_id !== (int) $session->id) {
            throw new AttendanceAppException(
                'RESOURCE_NOT_FOUND',
                'Pending capture session not found for this station session.',
                404
            );
        }

        $employee = $captureSession->employee;
        if (! $employee || ! $employee->is_active) {
            throw new AttendanceAppException(
                'EMPLOYEE_INACTIVE',
                'Employee account is inactive or archived.',
                403
            );
        }

        $realPath = $photo->getRealPath();
        $rawHash = (is_string($realPath) && is_file($realPath))
            ? (hash_file('sha256', $realPath) ?: '')
            : '';
        $requestFingerprint = hash('sha256', $scanId.'|'.$rawHash);

        $existingCapture = AttendanceCapture::query()
            ->with(['captureSession.station', 'attendanceRecord'])
            ->where('employee_id', $employee->id)
            ->where('capture_request_key', $requestId)
            ->first();

        if ($existingCapture !== null) {
            return $this->resolveIdempotentCapture($existingCapture, $requestFingerprint, $employee);
        }

        $this->assertCaptureSessionSubmittable($captureSession, $session->fresh(), $now);

        $stored = $this->storage->storeNormalized($photo);

        try {
            return DB::transaction(function () use (
                $operator,
                $captureSession,
                $employee,
                $requestId,
                $requestFingerprint,
                $stored,
                $now,
                $request
            ): array {
                /** @var AttendanceSession $lockedSession */
                $lockedSession = AttendanceSession::query()
                    ->whereKey($captureSession->session_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                /** @var AttendanceCaptureSession $lockedCaptureSession */
                $lockedCaptureSession = AttendanceCaptureSession::query()
                    ->with('station')
                    ->whereKey($captureSession->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                /** @var Employee $lockedEmployee */
                $lockedEmployee = Employee::query()
                    ->with('workInformation')
                    ->whereKey($employee->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedExisting = AttendanceCapture::query()
                    ->with(['captureSession.station', 'attendanceRecord'])
                    ->where('employee_id', $lockedEmployee->id)
                    ->where('capture_request_key', $requestId)
                    ->first();

                if ($lockedExisting !== null) {
                    $this->storage->deleteSafely($stored['disk'], $stored['storage_key']);

                    return $this->resolveIdempotentCapture($lockedExisting, $requestFingerprint, $lockedEmployee);
                }

                if (! $lockedEmployee->is_active) {
                    throw new AttendanceAppException(
                        'EMPLOYEE_INACTIVE',
                        'Employee account is inactive or archived.',
                        403
                    );
                }

                $this->assertCaptureSessionSubmittable($lockedCaptureSession, $lockedSession, $now);

                $record = $this->attendanceWriter->recordPunch(
                    $lockedEmployee,
                    $lockedCaptureSession->punch_mode,
                    $lockedCaptureSession->accepted_at,
                    'qr_app'
                );

                $retentionDays = max(1, (int) config('attendance_app.photo.retention_days', 30));

                $capture = AttendanceCapture::create([
                    'capture_session_id' => $lockedCaptureSession->id,
                    'employee_id' => $lockedEmployee->id,
                    'attendance_record_id' => $record->id,
                    'punch_type' => $lockedCaptureSession->punch_mode,
                    'storage_disk' => $stored['disk'],
                    'storage_key' => $stored['storage_key'],
                    'sha256' => $stored['sha256'],
                    'mime' => $stored['mime'],
                    'bytes' => $stored['bytes'],
                    'width' => $stored['width'],
                    'height' => $stored['height'],
                    'uploaded_at' => $now,
                    'retain_until' => $now->copy()->addDays($retentionDays),
                    'capture_request_key' => $requestId,
                    'request_fingerprint' => $requestFingerprint,
                ]);

                $lockedCaptureSession->forceFill([
                    'status' => AttendanceCaptureSession::STATUS_COMPLETED,
                    'completed_at' => $now,
                    'attendance_record_id' => $record->id,
                    'encrypted_replay_grant' => null,
                ])->save();

                $lockedSession->forceFill(['last_activity_at' => $now])->save();

                $this->audit->log('attendance_app.capture.completed_by_station', $capture, null, [
                    'employee_id' => $lockedEmployee->id,
                    'operator_user_id' => $operator->id,
                    'attendance_record_id' => $record->id,
                    'punch_type' => $lockedCaptureSession->punch_mode,
                    'scan_id' => $lockedCaptureSession->scan_id,
                    'bytes' => $stored['bytes'],
                ], $request);

                return array_merge(
                    $this->receiptPayload($lockedCaptureSession, $record, $lockedEmployee),
                    ['employee_first_name' => $lockedEmployee->first_name]
                );
            }, 3);
        } catch (Throwable $e) {
            $this->storage->deleteSafely($stored['disk'], $stored['storage_key']);

            throw $e;
        }
    }

    /**
     * Cancel a pending capture session from the station kiosk (e.g. employee walked away).
     *
     * @return array<string, mixed>
     */
    public function cancelFromStation(
        User $operator,
        AttendanceSession $session,
        string $scanId,
        ?Request $request = null,
    ): array {
        $now = Carbon::now();

        return DB::transaction(function () use ($operator, $session, $scanId, $now, $request): array {
            $captureSession = AttendanceCaptureSession::query()
                ->where('scan_id', $scanId)
                ->where('session_id', $session->id)
                ->lockForUpdate()
                ->first();

            if ($captureSession === null) {
                throw new AttendanceAppException('RESOURCE_NOT_FOUND', 'Capture session not found.', 404);
            }

            if ($captureSession->status === AttendanceCaptureSession::STATUS_ISSUED) {
                $captureSession->forceFill([
                    'status' => AttendanceCaptureSession::STATUS_CANCELLED,
                    'cancelled_at' => $now,
                    'encrypted_replay_grant' => null,
                ])->save();

                $this->audit->log('attendance_app.capture.cancelled_by_station', $captureSession, null, [
                    'operator_user_id' => $operator->id,
                    'employee_id' => $captureSession->employee_id,
                    'scan_id' => $captureSession->scan_id,
                ], $request);
            }

            return [
                'scan_id' => $captureSession->scan_id,
                'status' => $captureSession->status,
                'server_time' => $now->copy()->utc()->toIso8601String(),
            ];
        }, 3);
    }

    private function assertCaptureSessionSubmittable(
        AttendanceCaptureSession $captureSession,
        ?AttendanceSession $stationSession,
        Carbon $now,
    ): void {
        if ($captureSession->status === AttendanceCaptureSession::STATUS_COMPLETED) {
            throw new AttendanceAppException(
                'DUPLICATE_PUNCH',
                'Attendance was already recorded for this scan.',
                409
            );
        }

        if ($captureSession->status === AttendanceCaptureSession::STATUS_REVOKED
            || $stationSession?->isSecurityRevoked()) {
            throw new AttendanceAppException(
                'SESSION_STOPPED',
                'This capture session was revoked by security controls. Please scan a new QR code.',
                410
            );
        }

        if ($captureSession->status === AttendanceCaptureSession::STATUS_CANCELLED) {
            throw new AttendanceAppException(
                'CAPTURE_EXPIRED',
                'This capture session was cancelled. Please scan a new QR code.',
                410
            );
        }

        if ($captureSession->status !== AttendanceCaptureSession::STATUS_ISSUED
            || $now->gte($captureSession->expires_at)) {
            throw new AttendanceAppException(
                'CAPTURE_EXPIRED',
                'Your capture window expired. Please scan a fresh QR code.',
                410
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveIdempotentCapture(
        AttendanceCapture $existing,
        string $requestFingerprint,
        Employee $employee,
    ): array {
        if (! hash_equals($existing->request_fingerprint, $requestFingerprint)) {
            throw new AttendanceAppException(
                'REQUEST_KEY_CONFLICT',
                'This request ID was already used for a different capture submission.',
                409
            );
        }

        return $this->receiptPayload($existing->captureSession, $existing->attendanceRecord, $employee);
    }

    /**
     * Minimal authoritative receipt — never exposes private storage paths.
     *
     * @return array<string, mixed>
     */
    private function receiptPayload(
        AttendanceCaptureSession $captureSession,
        AttendanceRecord $record,
        Employee $employee,
    ): array {
        $timezone = $this->lateArrival->resolveTimezone($employee);
        $effective = $captureSession->punch_mode === 'CHECK_OUT'
            ? ($record->check_out_at ?? $captureSession->accepted_at)
            : ($record->check_in_at ?? $captureSession->accepted_at);

        return [
            'scan_id' => $captureSession->scan_id,
            'attendance_record_id' => $record->id,
            'mode' => $captureSession->punch_mode,
            'status' => $record->status,
            'work_mode' => $record->work_mode,
            'arrival_status' => $record->arrival_status,
            'is_late' => (bool) $record->is_late,
            'late_minutes' => (int) $record->late_minutes,
            'worked_minutes' => (int) $record->worked_minutes,
            'effective_at' => $effective?->copy()->utc()->toIso8601String(),
            'effective_local' => $effective?->copy()->timezone($timezone)->format('Y-m-d H:i:s'),
            'timezone' => $timezone,
            'business_date' => $record->attendance_date?->toDateString(),
            'station_name' => $captureSession->station?->name ?? 'Station',
            'recorded_at' => ($captureSession->completed_at ?? Carbon::now('UTC'))->copy()->utc()->toIso8601String(),
        ];
    }
}
