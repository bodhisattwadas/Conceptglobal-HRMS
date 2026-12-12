<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveDeduction;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\PayrollContract;
use App\Models\PayrollSalaryRule;
use App\Models\PayrollSalaryStructure;
use App\Models\PayrollSetting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;

class LeaveBalanceService
{
    public function annualEntitlement(Employee $employee): float
    {
        $employeeEntitlement = $employee->additional_info['annual_leave_days'] ?? null;

        if ($employeeEntitlement !== null && $employeeEntitlement !== '') {
            return (float) $employeeEntitlement;
        }

        return (float) LeaveSetting::firstOrCreate([], [
            'annual_leave_days' => 12,
            'approval_required' => true,
        ])->annual_leave_days;
    }

    public function approvedPaidLeaveDays(Employee $employee, int $year, ?LeaveRequest $excluding = null): float
    {
        $days = LeaveRequest::query()
            ->notWorkFromHome()
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->whereYear('from_date', $year)
            ->when($excluding, fn ($query) => $query->whereKeyNot($excluding->id))
            ->whereHas('leaveType', fn ($query) => $query->where('is_paid', true))
            ->sum('duration_days');

        return round((float) $days, 2);
    }

    public function systemDeductedLeaveDays(Employee $employee, int $year): float
    {
        $days = LeaveDeduction::query()
            ->where('employee_id', $employee->id)
            ->where('year', $year)
            ->sum('days');

        return round((float) $days, 2);
    }

    public function usedLeaveDays(Employee $employee, int $year, ?LeaveRequest $excluding = null): float
    {
        return round(
            $this->approvedPaidLeaveDays($employee, $year, $excluding) + $this->systemDeductedLeaveDays($employee, $year),
            2
        );
    }

    public function remainingLeaveDays(Employee $employee, int $year, ?LeaveRequest $excluding = null): float
    {
        return max(0.0, round($this->annualEntitlement($employee) - $this->usedLeaveDays($employee, $year, $excluding), 2));
    }

    public function balanceSummary(Employee $employee, int $year, ?LeaveRequest $excluding = null): array
    {
        $entitlement = round($this->annualEntitlement($employee), 2);
        $approvedLeaveDays = $this->approvedPaidLeaveDays($employee, $year, $excluding);
        $deductedLeaveDays = $this->systemDeductedLeaveDays($employee, $year);
        $used = round($approvedLeaveDays + $deductedLeaveDays, 2);
        $remaining = max(0.0, round($entitlement - $used, 2));

        return [
            'employee' => $employee,
            'year' => $year,
            'entitlement' => $entitlement,
            'approved_leave_days' => $approvedLeaveDays,
            'deducted_leave_days' => $deductedLeaveDays,
            'used' => $used,
            'remaining' => $remaining,
        ];
    }

    public function leaveHistory(Employee $employee, ?int $year = null): Collection
    {
        $hasShowRoute = Route::has('leaves.requests.show');

        $leaveRequests = LeaveRequest::query()
            ->with('leaveType')
            ->notWorkFromHome()
            ->where('employee_id', $employee->id)
            ->whereIn('status', ['approved', 'to_approve', 'refused', 'draft'])
            ->when($year !== null, fn ($query) => $query->whereYear('from_date', $year))
            ->orderByDesc('from_date')
            ->orderByDesc('id')
            ->get()
            ->map(function (LeaveRequest $leaveRequest) use ($hasShowRoute): array {
                $typeName = $leaveRequest->leaveType?->name ?? 'Leave';

                return [
                    'date' => $leaveRequest->from_date?->toDateString(),
                    'end_date' => $leaveRequest->to_date?->toDateString(),
                    'category' => 'leave_request',
                    'type_label' => $typeName,
                    'days' => round((float) $leaveRequest->duration_days, 2),
                    'is_paid' => (bool) ($leaveRequest->leaveType?->is_paid ?? true),
                    'status' => (string) $leaveRequest->status,
                    'source' => 'leave_request',
                    'description' => $leaveRequest->description ?: $typeName,
                    'reference_url' => $hasShowRoute ? route('leaves.requests.show', $leaveRequest) : null,
                ];
            });

        $deductions = LeaveDeduction::query()
            ->where('employee_id', $employee->id)
            ->when($year !== null, fn ($query) => $query->where('year', $year))
            ->orderByDesc('deduction_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (LeaveDeduction $deduction): array => [
                'date' => $deduction->deduction_date?->toDateString(),
                'end_date' => $deduction->deduction_date?->toDateString(),
                'category' => 'deduction',
                'type_label' => match ($deduction->source_type) {
                    'late_arrival' => 'Late Arrival Deduction',
                    'wfh_excess' => 'Excess WFH Deduction',
                    default => 'Leave Deduction',
                },
                'days' => round((float) $deduction->days, 2),
                'is_paid' => true,
                'status' => 'deducted',
                'source' => (string) $deduction->source_type,
                'description' => (string) $deduction->reason,
                'reference_url' => null,
            ]);

        return collect()
            ->concat($leaveRequests)
            ->concat($deductions)
            ->sort(fn (array $a, array $b): int => ($b['date'] ?? '') <=> ($a['date'] ?? '')
                ?: ($b['category'] ?? '') <=> ($a['category'] ?? ''))
            ->values();
    }

    public function dailySalaryRate(Employee $employee): array
    {
        $monthlyGross = $this->resolveMonthlyGross($employee);
        $settings = PayrollSetting::firstOrCreate([], [
            'default_currency_code' => 'INR',
            'default_working_days_per_month' => 26,
            'default_working_hours_per_day' => 8,
        ]);

        $workingDays = max(1.0, (float) ($settings->default_working_days_per_month ?: 26));
        $currencyCode = $settings->default_currency_code ?: 'INR';

        return [
            'monthly_gross' => $monthlyGross,
            'working_days' => $workingDays,
            'daily_rate' => round($monthlyGross / $workingDays, 2),
            'currency_code' => $currencyCode,
        ];
    }

    private function resolveMonthlyGross(Employee $employee): float
    {
        $payrollEarnings = $employee->additional_info['payroll_earnings'] ?? null;

        if (is_array($payrollEarnings) && $payrollEarnings !== []) {
            $sum = 0.0;

            foreach ($payrollEarnings as $row) {
                if (is_array($row)) {
                    $sum += (float) ($row['amount'] ?? $row[1] ?? 0);
                }
            }

            return round($sum, 2);
        }

        $today = now()->toDateString();

        $contract = PayrollContract::query()
            ->where('employee_id', $employee->id)
            ->where(function ($query) use ($today): void {
                $query->whereNull('start_date')
                    ->orWhereDate('start_date', '<=', $today);
            })
            ->where(function ($query) use ($today): void {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', $today);
            })
            ->whereNotIn('state', ['cancelled', 'expired'])
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->first();

        $reference = $contract?->salary_structure ?: ($employee->additional_info['salary_structure_reference'] ?? null);

        $structure = $reference
            ? PayrollSalaryStructure::with('structureRules.rule')
                ->where(function ($query) use ($reference): void {
                    $query->where('reference', $reference)->orWhere('name', $reference);
                })
                ->first()
            : PayrollSalaryStructure::with('structureRules.rule')
                ->orderByRaw("CASE WHEN reference = 'EYO-STD' THEN 0 ELSE 1 END")
                ->orderBy('id')
                ->first();

        $amountsByCode = [];
        $monthlyGross = 0.0;

        if ($structure) {
            $structureRules = $structure->structureRules()->where('active', true)->get();

            foreach ($structureRules as $structureRule) {
                $rule = $structureRule->rule;
                if (! $rule) {
                    continue;
                }

                $calculationType = $structureRule->calculation_type ?? $rule->calculation_type;
                $fixedAmount = $structureRule->fixed_amount ?? $rule->fixed_amount;
                $percentage = $structureRule->percentage ?? $rule->percentage;
                $baseRuleCode = $structureRule->base_rule_code ?? $rule->base_rule_code;

                $amount = $calculationType === 'percentage'
                    ? round(($amountsByCode[strtoupper((string) $baseRuleCode)] ?? 0.0) * ((float) $percentage / 100), 2)
                    : round((float) $fixedAmount, 2);

                $amountsByCode[strtoupper((string) $rule->code)] = $amount;

                if ($rule->appears_on_payslip && ! in_array($rule->component_type, ['deduction', 'employer_contribution'], true)) {
                    $monthlyGross += $amount;
                }
            }

            return round($monthlyGross, 2);
        }

        $rules = PayrollSalaryRule::query()
            ->where('active', true)
            ->orderBy('sequence')
            ->orderBy('id')
            ->get();

        foreach ($rules as $rule) {
            $amount = $rule->calculation_type === 'percentage'
                ? round(($amountsByCode[strtoupper((string) $rule->base_rule_code)] ?? 0.0) * ((float) $rule->percentage / 100), 2)
                : round((float) $rule->fixed_amount, 2);

            $amountsByCode[strtoupper((string) $rule->code)] = $amount;

            if ($rule->appears_on_payslip && ! in_array($rule->component_type, ['deduction', 'employer_contribution'], true)) {
                $monthlyGross += $amount;
            }
        }

        return round($monthlyGross, 2);
    }
}
