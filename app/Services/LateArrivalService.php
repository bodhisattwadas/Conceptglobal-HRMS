<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\WorkFromHomeDay;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class LateArrivalService
{
    public const CUTOFF_TIME = '10:30:00';

    public function __construct(private readonly AbsenceDeductionService $absenceDeduction) {}

    public function resolveTimezone(Employee $employee): string
    {
        $employee->loadMissing('workInformation');

        $timezone = $employee->workInformation?->timezone;

        if (is_string($timezone) && trim($timezone) !== '') {
            return trim($timezone);
        }

        $appTimezone = config('app.timezone', 'Asia/Kolkata');

        return is_string($appTimezone) && trim($appTimezone) !== '' ? trim($appTimezone) : 'Asia/Kolkata';
    }

    public function evaluate(CarbonInterface $checkInAt, Employee $employee, string $workMode = 'office'): array
    {
        $timezone = $this->resolveTimezone($employee);
        $localCheckIn = $checkInAt->copy()->timezone($timezone);
        $attendanceDate = $localCheckIn->toDateString();

        if ($workMode === 'wfh') {
            return [
                'attendance_date' => $attendanceDate,
                'is_late' => false,
                'late_minutes' => 0,
                'arrival_status' => 'wfh',
            ];
        }

        $cutoff = $localCheckIn->copy()->startOfDay()->setTimeFromTimeString(self::CUTOFF_TIME);

        if ($localCheckIn->gt($cutoff)) {
            $lateMinutes = max(1, (int) $cutoff->diffInMinutes($localCheckIn));

            return [
                'attendance_date' => $attendanceDate,
                'is_late' => true,
                'late_minutes' => $lateMinutes,
                'arrival_status' => 'late',
            ];
        }

        return [
            'attendance_date' => $attendanceDate,
            'is_late' => false,
            'late_minutes' => 0,
            'arrival_status' => 'on_time',
        ];
    }

    public function recordCheckIn(
        Employee $employee,
        CarbonInterface $checkInAt,
        ?CarbonInterface $checkOutAt = null,
        string $source = 'portal',
        ?string $workMode = null
    ): AttendanceRecord {
        return DB::transaction(function () use ($employee, $checkInAt, $checkOutAt, $source, $workMode): AttendanceRecord {
            $timezone = $this->resolveTimezone($employee);
            $localCheckIn = $checkInAt->copy()->timezone($timezone);
            $attendanceDate = $localCheckIn->toDateString();

            if ($workMode === null) {
                $hasWfh = WorkFromHomeDay::query()
                    ->where('employee_id', $employee->id)
                    ->whereDate('wfh_date', $attendanceDate)
                    ->whereIn('status', ['intimated', 'approved'])
                    ->exists();

                $workMode = $hasWfh ? 'wfh' : 'office';
            }

            $existing = AttendanceRecord::query()
                ->where('employee_id', $employee->id)
                ->whereDate('attendance_date', $attendanceDate)
                ->orderBy('id')
                ->first();

            $isClosingCheckOut = $existing !== null
                && $existing->check_in_at !== null
                && $existing->check_out_at === null
                && $checkOutAt !== null;

            $effectiveCheckIn = $isClosingCheckOut
                ? $existing->check_in_at->copy()
                : $checkInAt->copy();

            $evaluation = $this->evaluate($effectiveCheckIn, $employee, $workMode);

            $workedMinutes = $checkOutAt !== null
                ? max(0, (int) $effectiveCheckIn->diffInMinutes($checkOutAt, false))
                : 0;

            $status = $checkOutAt !== null ? 'closed' : 'open';

            $attributes = [
                'check_in_at' => $effectiveCheckIn,
                'check_out_at' => $checkOutAt,
                'worked_minutes' => $workedMinutes,
                'source' => $existing?->source && $isClosingCheckOut ? $existing->source : $source,
                'work_mode' => $workMode,
                'is_late' => $evaluation['is_late'],
                'late_minutes' => $evaluation['late_minutes'],
                'arrival_status' => $evaluation['arrival_status'],
                'status' => $status,
            ];

            if ($existing !== null) {
                $existing->update($attributes);
                $record = $existing->fresh();
            } else {
                $record = AttendanceRecord::create(array_merge([
                    'employee_id' => $employee->id,
                    'attendance_date' => $attendanceDate,
                ], $attributes));
            }

            $billingMonth = $effectiveCheckIn->copy()->timezone($timezone)->format('Y-m');
            $this->absenceDeduction->syncLateArrivalPenaltiesForMonth($employee, $billingMonth);

            return $record;
        });
    }
}
