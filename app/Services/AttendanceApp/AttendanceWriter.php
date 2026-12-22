<?php

namespace App\Services\AttendanceApp;

use App\Exceptions\AttendanceAppException;
use App\Models\AttendanceCapture;
use App\Models\AttendanceCaptureSession;
use App\Models\AttendanceRecord;
use App\Models\AttendanceStation;
use App\Models\Employee;
use App\Models\User;
use App\Services\AbsenceDeductionService;
use App\Services\AuditLogger;
use App\Services\LateArrivalService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceWriter
{
    public function __construct(
        private readonly LateArrivalService $lateArrival,
        private readonly AbsenceDeductionService $absenceDeduction,
        private readonly CaptureStorageService $captureStorage,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Validate whether an employee is eligible to punch in the given mode at $effectiveAt.
     *
     * @return array{punch_type: string, attendance_date: string, timezone: string}
     */
    public function assertEligible(Employee $employee, string $punchMode, CarbonInterface $effectiveAt): array
    {
        if (! $employee->is_active) {
            throw new AttendanceAppException(
                'EMPLOYEE_INACTIVE',
                'Your employee account is inactive or archived.',
                403
            );
        }

        if (! in_array($punchMode, AttendanceStation::VALID_MODES, true)) {
            throw new AttendanceAppException(
                'ATTENDANCE_RULE_REJECTED',
                'Unsupported punch mode.',
                422
            );
        }

        $timezone = $this->lateArrival->resolveTimezone($employee);
        $attendanceDate = $effectiveAt->copy()->timezone($timezone)->toDateString();

        $existing = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', $attendanceDate)
            ->orderBy('id')
            ->first();

        if ($punchMode === AttendanceStation::MODE_AUTO) {
            if ($existing === null || $existing->status === 'cancelled' || $existing->check_in_at === null) {
                $punchMode = AttendanceStation::MODE_CHECK_IN;
            } elseif ($existing->check_out_at === null) {
                $cooldownSeconds = max(0, (int) config('attendance_app.min_checkout_cooldown_seconds', 120));
                if ($cooldownSeconds > 0 && $existing->check_in_at->copy()->addSeconds($cooldownSeconds)->gt($effectiveAt)) {
                    throw new AttendanceAppException(
                        'DUPLICATE_PUNCH',
                        'You just checked in. Please wait before scanning again to check out.',
                        409
                    );
                }

                $punchMode = AttendanceStation::MODE_CHECK_OUT;
            } else {
                throw new AttendanceAppException(
                    'DUPLICATE_PUNCH',
                    'Attendance for today is already closed.',
                    409
                );
            }
        } elseif ($punchMode === AttendanceStation::MODE_CHECK_IN) {
            if ($existing !== null && $existing->status !== 'cancelled') {
                throw new AttendanceAppException(
                    'DUPLICATE_PUNCH',
                    $existing->check_out_at !== null
                        ? 'Attendance for today is already closed.'
                        : 'You have already checked in today.',
                    409
                );
            }
        } else {
            if ($existing === null || $existing->check_in_at === null || $existing->status === 'cancelled') {
                throw new AttendanceAppException(
                    'ATTENDANCE_RULE_REJECTED',
                    'You must check in before checking out.',
                    422
                );
            }

            if ($existing->check_out_at !== null) {
                throw new AttendanceAppException(
                    'DUPLICATE_PUNCH',
                    'You have already checked out today.',
                    409
                );
            }

            if ($effectiveAt->lt($existing->check_in_at)) {
                throw new AttendanceAppException(
                    'ATTENDANCE_RULE_REJECTED',
                    'Check-out time cannot be earlier than check-in time.',
                    422
                );
            }
        }

        if ($punchMode === AttendanceStation::MODE_CHECK_OUT && $existing !== null && $effectiveAt->lt($existing->check_in_at)) {
            throw new AttendanceAppException(
                'ATTENDANCE_RULE_REJECTED',
                'Check-out time cannot be earlier than check-in time.',
                422
            );
        }

        return [
            'punch_type' => $punchMode,
            'attendance_date' => $attendanceDate,
            'timezone' => $timezone,
        ];
    }

    /**
     * Authoritatively record a QR check-in or check-out through the existing HRMS attendance ledger.
     * Caller may invoke inside an existing DB transaction or standalone.
     */
    public function recordPunch(
        Employee $employee,
        string $punchMode,
        CarbonInterface $effectiveAt,
        string $source = 'qr_app',
    ): AttendanceRecord {
        return DB::transaction(function () use ($employee, $punchMode, $effectiveAt, $source): AttendanceRecord {
            /** @var Employee $lockedEmployee */
            $lockedEmployee = Employee::query()
                ->with('workInformation')
                ->whereKey($employee->id)
                ->lockForUpdate()
                ->firstOrFail();

            $meta = $this->assertEligible($lockedEmployee, $punchMode, $effectiveAt);
            $resolvedPunchMode = $meta['punch_type'];
            $attendanceDate = $meta['attendance_date'];

            if ($resolvedPunchMode === AttendanceStation::MODE_CHECK_IN) {
                return $this->lateArrival->recordCheckIn(
                    $lockedEmployee,
                    $effectiveAt,
                    null,
                    $source,
                    null
                );
            }

            /** @var AttendanceRecord $existing */
            $existing = AttendanceRecord::query()
                ->where('employee_id', $lockedEmployee->id)
                ->whereDate('attendance_date', $attendanceDate)
                ->orderBy('id')
                ->lockForUpdate()
                ->firstOrFail();

            if ($existing->check_out_at !== null) {
                throw new AttendanceAppException(
                    'DUPLICATE_PUNCH',
                    'You have already checked out today.',
                    409
                );
            }

            $minutes = max(0, (int) Carbon::parse($existing->check_in_at)->diffInMinutes($effectiveAt, false));

            $existing->update([
                'check_out_at' => $effectiveAt,
                'worked_minutes' => $minutes,
                'status' => 'closed',
            ]);

            return $existing->fresh();
        });
    }

    /**
     * Legacy portal toggle adapter using the same locked transaction path.
     *
     * @return array{action: string, record: AttendanceRecord|null, message: string}
     */
    public function toggleForPortal(Employee $employee, CarbonInterface $now): array
    {
        return DB::transaction(function () use ($employee, $now): array {
            /** @var Employee $lockedEmployee */
            $lockedEmployee = Employee::query()
                ->with('workInformation')
                ->whereKey($employee->id)
                ->lockForUpdate()
                ->firstOrFail();

            $timezone = $this->lateArrival->resolveTimezone($lockedEmployee);
            $today = $now->copy()->timezone($timezone)->toDateString();

            $record = AttendanceRecord::query()
                ->where('employee_id', $lockedEmployee->id)
                ->whereDate('attendance_date', $today)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($record && $record->check_out_at) {
                return [
                    'action' => 'already_closed',
                    'record' => $record,
                    'message' => 'Attendance for today is already closed.',
                ];
            }

            if ($record && $record->check_in_at && ! $record->check_out_at) {
                $minutes = max(0, (int) Carbon::parse($record->check_in_at)->diffInMinutes($now, false));
                $record->update([
                    'check_out_at' => $now,
                    'worked_minutes' => $minutes,
                    'status' => 'closed',
                ]);

                return [
                    'action' => 'checked_out',
                    'record' => $record->fresh(),
                    'message' => 'Checked out.',
                ];
            }

            $recorded = $this->lateArrival->recordCheckIn($lockedEmployee, $now, null, 'portal');

            $message = match (true) {
                $recorded->is_late => "Checked in (Late Arrival by {$recorded->late_minutes} min).",
                $recorded->work_mode === 'wfh' => 'Checked in (Work From Home).',
                default => 'Checked in.',
            };

            return [
                'action' => 'checked_in',
                'record' => $recorded,
                'message' => $message,
            ];
        });
    }

    /**
     * Safely delete an attendance record (Super Admin only), removing linked capture records/files,
     * preserving audit history, and reconciling monthly late-arrival penalties.
     */
    public function deleteRecord(AttendanceRecord $record, User $actor, ?Request $request = null): void
    {
        $filesToDelete = [];

        DB::transaction(function () use ($record, $actor, $request, &$filesToDelete): void {
            /** @var AttendanceRecord $locked */
            $locked = AttendanceRecord::query()
                ->with(['employee.workInformation', 'captures'])
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            $employee = $locked->employee;
            $timezone = $employee
                ? $this->lateArrival->resolveTimezone($employee)
                : (string) config('app.timezone', 'Asia/Kolkata');
            $billingMonth = ($locked->check_in_at ?? $locked->attendance_date)
                ?->copy()
                ->timezone($timezone)
                ->format('Y-m');

            $deletedCapturesCount = 0;
            foreach ($locked->captures as $capture) {
                /** @var AttendanceCapture $capture */
                if ($capture->purged_at === null && is_string($capture->storage_key) && $capture->storage_key !== '') {
                    $filesToDelete[] = [
                        'disk' => $capture->storage_disk,
                        'key' => $capture->storage_key,
                    ];
                }
                $capture->delete();
                $deletedCapturesCount++;
            }

            AttendanceCaptureSession::query()
                ->where('attendance_record_id', $locked->id)
                ->update(['attendance_record_id' => null]);

            $snapshot = [
                'attendance_record_id' => $locked->id,
                'employee_id' => $locked->employee_id,
                'attendance_date' => $locked->attendance_date?->toDateString(),
                'check_in_at' => $locked->check_in_at?->toIso8601String(),
                'check_out_at' => $locked->check_out_at?->toIso8601String(),
                'source' => $locked->source,
                'status' => $locked->status,
                'deleted_captures_count' => $deletedCapturesCount,
                'deleted_by_user_id' => $actor->id,
            ];

            $locked->delete();

            if ($employee !== null && is_string($billingMonth) && $billingMonth !== '') {
                $this->absenceDeduction->syncLateArrivalPenaltiesForMonth($employee, $billingMonth);
            }

            $this->audit->log('attendance.record.deleted', 'attendance_record', $snapshot, null, $request);
        }, 3);

        // Delete private capture files only AFTER DB transaction commits cleanly.
        foreach ($filesToDelete as $file) {
            $this->captureStorage->deleteSafely($file['disk'], $file['key']);
        }
    }
}
