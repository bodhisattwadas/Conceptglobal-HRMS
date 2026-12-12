<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\LeaveDeduction;
use App\Models\PayrollDeduction;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class AbsenceDeductionService
{
    public function __construct(private readonly LeaveBalanceService $leaveBalance) {}

    public function applyLeaveOrSalaryDebit(
        Employee $employee,
        CarbonInterface $date,
        float $daysNeeded,
        string $sourceType,
        string $idempotencyKey,
        string $reason,
        ?int $sourceId = null
    ): array {
        return DB::transaction(function () use ($employee, $date, $daysNeeded, $sourceType, $idempotencyKey, $reason, $sourceId): array {
            $existingLeave = LeaveDeduction::query()->where('idempotency_key', $idempotencyKey)->first();
            $existingPayroll = PayrollDeduction::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existingLeave || $existingPayroll) {
                return [
                    'already_applied' => true,
                    'leave_deduction' => $existingLeave,
                    'payroll_deduction' => $existingPayroll,
                    'leave_days' => (float) ($existingLeave?->days ?? 0),
                    'salary_debit_days' => (float) ($existingPayroll?->salary_debit_days ?? 0),
                    'salary_debit_amount' => (float) ($existingPayroll?->amount ?? 0),
                ];
            }

            $businessDate = $this->toBusinessDate($date);
            $financialYear = $this->leaveBalance->financialYearForDate($businessDate);
            $remaining = $this->leaveBalance->remainingLeaveDays($employee, $financialYear);
            $leavePart = round(min($daysNeeded, $remaining), 2);
            $debitPart = round(max(0.0, $daysNeeded - $leavePart), 2);

            $leaveDeduction = null;
            if ($leavePart > 0) {
                $leaveDeduction = LeaveDeduction::create([
                    'employee_id' => $employee->id,
                    'deduction_date' => $businessDate->toDateString(),
                    'billing_month' => $businessDate->format('Y-m'),
                    'year' => $financialYear,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'days' => $leavePart,
                    'reason' => $reason,
                    'idempotency_key' => $idempotencyKey,
                ]);
            }

            $payrollDeduction = null;
            if ($debitPart > 0) {
                $rate = $this->leaveBalance->dailySalaryRate($employee);
                $employee->loadMissing('workInformation');

                $payrollDeduction = PayrollDeduction::create([
                    'employee_id' => $employee->id,
                    'company_id' => $employee->workInformation?->company_id,
                    'deduction_date' => $businessDate->toDateString(),
                    'billing_month' => $businessDate->format('Y-m'),
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'leave_deduction_days' => $leavePart,
                    'salary_debit_days' => $debitPart,
                    'daily_rate' => $rate['daily_rate'],
                    'amount' => round($debitPart * $rate['daily_rate'], 2),
                    'currency_code' => $rate['currency_code'],
                    'status' => 'pending',
                    'reason' => $reason,
                    'idempotency_key' => $idempotencyKey,
                    'created_by' => auth()->id(),
                ]);
            }

            return [
                'already_applied' => false,
                'leave_deduction' => $leaveDeduction,
                'payroll_deduction' => $payrollDeduction,
                'leave_days' => $leavePart,
                'salary_debit_days' => $debitPart,
                'salary_debit_amount' => (float) ($payrollDeduction?->amount ?? 0),
            ];
        });
    }

    public function syncLateArrivalPenaltiesForMonth(Employee $employee, string $billingMonth): array
    {
        return DB::transaction(function () use ($employee, $billingMonth): array {
            $monthStart = Carbon::createFromFormat('!Y-m', $billingMonth, $this->businessTimezone())->startOfMonth();
            $monthEnd = $monthStart->copy()->endOfMonth();

            $lateDays = AttendanceRecord::query()
                ->where('employee_id', $employee->id)
                ->whereDate('attendance_date', '>=', $monthStart->toDateString())
                ->whereDate('attendance_date', '<=', $monthEnd->toDateString())
                ->where('work_mode', 'office')
                ->where('is_late', true)
                ->where('status', '!=', 'cancelled')
                ->orderBy('attendance_date')
                ->orderBy('id')
                ->get()
                ->unique(fn (AttendanceRecord $record): string => $record->attendance_date->toDateString())
                ->values();

            $expectedPairs = intdiv($lateDays->count(), 2);
            $appliedResults = [];

            for ($pair = 1; $pair <= $expectedPairs; $pair++) {
                $triggerRecord = $lateDays->get(($pair * 2) - 1);
                $appliedResults[] = $this->applyLeaveOrSalaryDebit(
                    $employee,
                    $triggerRecord->attendance_date,
                    1.0,
                    'late_arrival',
                    "late_pair:{$employee->id}:{$billingMonth}:{$pair}",
                    "Late arrival leave deduction (2 late days, pair #{$pair} in {$billingMonth})",
                    $triggerRecord->id
                );
            }

            $removedPairs = $this->reconcileLateArrivalPenalties($employee, $billingMonth, $expectedPairs);

            return [
                'billing_month' => $billingMonth,
                'late_days_count' => $lateDays->count(),
                'expected_pairs' => $expectedPairs,
                'applied_pairs' => $appliedResults,
                'removed_pairs' => $removedPairs,
            ];
        });
    }

    private function reconcileLateArrivalPenalties(Employee $employee, string $billingMonth, int $expectedPairs): int
    {
        $prefix = "late_pair:{$employee->id}:{$billingMonth}:";

        $leaveDeductions = LeaveDeduction::query()
            ->where('employee_id', $employee->id)
            ->where('idempotency_key', 'like', $prefix.'%')
            ->get()
            ->keyBy('idempotency_key');

        $payrollDeductions = PayrollDeduction::query()
            ->where('employee_id', $employee->id)
            ->where('idempotency_key', 'like', $prefix.'%')
            ->get()
            ->keyBy('idempotency_key');

        $allKeys = $leaveDeductions->keys()
            ->concat($payrollDeductions->keys())
            ->unique()
            ->values();

        if ($allKeys->isEmpty()) {
            return 0;
        }

        $slots = [];
        foreach ($allKeys as $key) {
            $pairIndex = (int) substr((string) $key, strlen($prefix));
            $leaveRow = $leaveDeductions->get($key);
            $payrollRow = $payrollDeductions->get($key);
            $isActive = $leaveRow !== null
                || ($payrollRow !== null && ! in_array($payrollRow->status, ['waived', 'cancelled'], true));

            if ($isActive) {
                $slots[$pairIndex] = [
                    'key' => $key,
                    'leave' => $leaveRow,
                    'payroll' => $payrollRow,
                ];
            }
        }

        $activeCount = count($slots);
        if ($activeCount <= $expectedPairs) {
            return 0;
        }

        krsort($slots, SORT_NUMERIC);
        $removed = 0;

        foreach ($slots as $slot) {
            if ($activeCount <= $expectedPairs) {
                break;
            }

            /** @var PayrollDeduction|null $payroll */
            $payroll = $slot['payroll'];
            /** @var LeaveDeduction|null $leave */
            $leave = $slot['leave'];

            if ($payroll !== null && $payroll->status === 'applied') {
                continue;
            }

            $deleted = false;
            if ($leave !== null) {
                $leave->delete();
                $deleted = true;
            }

            if ($payroll !== null && $payroll->status === 'pending') {
                $payroll->delete();
                $deleted = true;
            }

            if ($deleted) {
                $activeCount--;
                $removed++;
            }
        }

        return $removed;
    }

    private function toBusinessDate(CarbonInterface $date): Carbon
    {
        return Carbon::instance($date)->copy()->timezone($this->businessTimezone());
    }

    private function businessTimezone(): string
    {
        $timezone = config('app.timezone', 'Asia/Kolkata');

        return is_string($timezone) && trim($timezone) !== '' ? trim($timezone) : 'Asia/Kolkata';
    }
}
