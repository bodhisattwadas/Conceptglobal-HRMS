<?php

namespace App\Services\Payroll;

use App\Models\Employee;
use App\Models\PayrollContract;
use App\Models\PayrollSalaryRule;
use App\Models\PayrollSalaryStructure;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class EmployeeSalaryResolver
{
    /**
     * Resolve the latest active payroll contract overlapping the given period.
     */
    public function activeContract(Employee $employee, ?CarbonInterface $from, ?CarbonInterface $to): ?PayrollContract
    {
        $fromDate = $from?->toDateString() ?? now()->toDateString();
        $toDate = $to?->toDateString() ?? now()->toDateString();

        return PayrollContract::query()
            ->where('employee_id', $employee->id)
            ->where(function ($query) use ($toDate): void {
                $query->whereNull('start_date')
                    ->orWhereDate('start_date', '<=', $toDate);
            })
            ->where(function ($query) use ($fromDate): void {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', $fromDate);
            })
            ->whereNotIn('state', ['cancelled', 'expired'])
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Resolve the employee's configured basic salary (contract override first, then employee profile).
     */
    public function resolveBasicSalary(Employee $employee, ?PayrollContract $contract): ?float
    {
        if ($contract && $contract->basic_salary !== null) {
            return round((float) $contract->basic_salary, 2);
        }

        $employeeBasic = $employee->additional_info['basic_salary'] ?? null;

        if ($employeeBasic !== null && $employeeBasic !== '' && is_numeric($employeeBasic)) {
            return round((float) $employeeBasic, 2);
        }

        return null;
    }

    /**
     * Find a salary structure matching the given reference or name.
     */
    public function findStructure(?string $reference): ?PayrollSalaryStructure
    {
        if (! $reference) {
            return null;
        }

        return PayrollSalaryStructure::with('structureRules.rule')
            ->where(function ($query) use ($reference): void {
                $query->where('reference', $reference)->orWhere('name', $reference);
            })
            ->first();
    }

    /**
     * Build ordered salary rules from a structure, or active global rules when no structure is assigned.
     *
     * @return Collection<int, PayrollSalaryRule>
     */
    public function effectiveRules(?PayrollSalaryStructure $structure): Collection
    {
        if (! $structure) {
            return PayrollSalaryRule::query()
                ->where('active', true)
                ->orderBy('sequence')
                ->orderBy('id')
                ->get();
        }

        return $structure->structureRules()
            ->where('active', true)
            ->get()
            ->map(function ($structureRule): ?PayrollSalaryRule {
                $rule = $structureRule->rule;
                if (! $rule) {
                    return null;
                }

                $cloned = clone $rule;
                $cloned->calculation_type = $structureRule->calculation_type ?? $rule->calculation_type;
                $cloned->fixed_amount = $structureRule->fixed_amount ?? $rule->fixed_amount;
                $cloned->percentage = $structureRule->percentage ?? $rule->percentage;
                $cloned->base_rule_code = $structureRule->base_rule_code ?? $rule->base_rule_code;
                $cloned->sequence = $structureRule->sequence ?? $rule->sequence;

                return $cloned;
            })
            ->filter()
            ->sortBy('sequence')
            ->values();
    }

    public function isBasicRule(PayrollSalaryRule $rule): bool
    {
        $code = strtoupper(trim((string) $rule->code));
        $name = strtoupper(trim((string) $rule->name));

        return $code === 'BASIC' || $name === 'BASIC SALARY';
    }

    public function calculateRuleAmount(PayrollSalaryRule $rule, array $amountsByCode, ?float $basicSalary = null): float
    {
        if ($basicSalary !== null && $this->isBasicRule($rule)) {
            return $basicSalary;
        }

        if ($rule->calculation_type === 'percentage') {
            $base = $amountsByCode[strtoupper((string) $rule->base_rule_code)] ?? 0.0;

            return round($base * ((float) $rule->percentage / 100), 2);
        }

        return round((float) $rule->fixed_amount, 2);
    }

    /**
     * Evaluate ordered salary rules into categorized payslip component rows.
     *
     * @param  Collection<int, PayrollSalaryRule>  $rules
     * @return array{
     *     earnings: array<int, array{name: string, amount: float}>,
     *     deductions: array<int, array{name: string, amount: float}>,
     *     employer_contributions: array<int, array{name: string, amount: float}>
     * }
     */
    public function evaluateRules(Collection $rules, ?float $basicSalary = null): array
    {
        $earnings = [];
        $deductions = [];
        $employerContributions = [];
        $amountsByCode = [];

        if ($basicSalary !== null) {
            $amountsByCode['BASIC'] = $basicSalary;
        }

        $basicIncludedInEarnings = false;

        foreach ($rules as $rule) {
            $isBasic = $this->isBasicRule($rule);
            $amount = $this->calculateRuleAmount($rule, $amountsByCode, $basicSalary);
            $code = strtoupper((string) $rule->code);

            if ($code !== '') {
                $amountsByCode[$code] = $amount;
            }
            if ($isBasic) {
                $amountsByCode['BASIC'] = $amount;
            }

            if (! $rule->appears_on_payslip && ! ($isBasic && $basicSalary !== null)) {
                continue;
            }

            $row = ['name' => strtoupper((string) $rule->name), 'amount' => $amount];

            match ($rule->component_type) {
                'deduction' => $deductions[] = $row,
                'employer_contribution' => $employerContributions[] = $row,
                default => $earnings[] = $row,
            };

            if ($isBasic && ! in_array($rule->component_type, ['deduction', 'employer_contribution'], true)) {
                $basicIncludedInEarnings = true;
            }
        }

        if ($basicSalary !== null && ! $basicIncludedInEarnings) {
            array_unshift($earnings, ['name' => 'BASIC SALARY', 'amount' => $basicSalary]);
        }

        return [
            'earnings' => $earnings,
            'deductions' => $deductions,
            'employer_contributions' => $employerContributions,
        ];
    }

    /**
     * Ensure an employee-configured basic salary is reflected in explicit earnings arrays.
     *
     * @param  array<int, array{name: string, amount: float}>  $earnings
     * @return array<int, array{name: string, amount: float}>
     */
    public function applyBasicSalaryToEarnings(array $earnings, ?float $basicSalary): array
    {
        if ($basicSalary === null) {
            return $earnings;
        }

        foreach ($earnings as $index => $row) {
            $name = strtoupper(trim((string) ($row['name'] ?? '')));
            if (in_array($name, ['BASIC SALARY', 'BASIC'], true)) {
                $earnings[$index]['amount'] = $basicSalary;

                return $earnings;
            }
        }

        array_unshift($earnings, ['name' => 'BASIC SALARY', 'amount' => $basicSalary]);

        return $earnings;
    }
}
