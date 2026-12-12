<?php

namespace App\Services\Payroll;

use App\Models\Employee;
use App\Models\LeaveDeduction;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\PayrollContract;
use App\Models\PayrollDeduction;
use App\Models\PayrollPayslip;
use App\Models\PayrollSalaryRule;
use App\Models\PayrollSalaryStructure;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PayslipSnapshotService
{
    public function __construct(private readonly AmountInWordsService $words) {}

    public function build(PayrollPayslip $payslip): array
    {
        $employee = $payslip->employee->loadMissing('workInformation.jobPosition', 'workInformation.company', 'bankDetail');
        $from = $payslip->date_from;
        $to = $payslip->date_to;
        $month = $from?->format('M-Y') ?? '';

        $components = $this->salaryRuleComponents($employee, $from, $to, $payslip);
        $earnings = $components['earnings'];
        $deductions = $components['deductions'];
        $employer = $components['employer_contributions'];

        $gross = $this->sum($earnings);
        $deductionTotal = $this->sum($deductions);
        $netPay = $gross - $deductionTotal;
        $employerContribution = $this->sum(array_slice($employer, 1));
        $totalCtc = $gross + $employerContribution;
        $rollingPaid = $this->rollingPaidSummary($payslip, $earnings, $deductions, $from, $to);

        return [
            'company' => $this->companyHeader($employee),
            'employee' => $this->employeeDetails($employee),
            'period' => [
                'title' => 'Pay Slip For the Month of '.$month,
                'from' => $from?->format('d/m/Y') ?? '',
                'to' => $to?->format('d/m/Y') ?? '',
                'fy_heading' => $rollingPaid['heading'],
            ],
            'attendance' => $this->attendance($employee),
            'leave_rows' => $this->leaveRows($employee, $from, $to),
            'earnings' => $earnings,
            'deductions' => $deductions,
            'employer_contributions' => $employer,
            'miscellaneous' => [
                ['label' => 'MONTHLY CTC', 'amount' => $totalCtc],
                ['label' => 'NET PAY OUT', 'amount' => $netPay],
            ],
            'totals' => [
                'gross_earnings' => $gross,
                'total_deductions' => $deductionTotal,
                'net_pay' => $netPay,
                'net_pay_words' => $this->words->convert($netPay),
                'employer_contribution' => $employerContribution,
                'total_ctc' => $totalCtc,
                'total_ctc_words' => $this->words->convert($totalCtc),
            ],
            'ytd_earnings' => $rollingPaid['earnings'],
            'ytd_deductions' => $rollingPaid['deductions'],
            'ytd_totals' => $rollingPaid['totals'],
            'footer' => 'This is a computer generated payslip, does not require signature.',
        ];
    }

    public function persist(PayrollPayslip $payslip): PayrollPayslip
    {
        return DB::transaction(function () use ($payslip): PayrollPayslip {
            $payslip->loadMissing('employee.workInformation.jobPosition', 'employee.bankDetail');
            $snapshot = $this->build($payslip);

            $payslip->forceFill([
                'gross_earnings' => $snapshot['totals']['gross_earnings'],
                'total_deductions' => $snapshot['totals']['total_deductions'],
                'net_pay' => $snapshot['totals']['net_pay'],
                'employer_contribution' => $snapshot['totals']['employer_contribution'],
                'total_ctc' => $snapshot['totals']['total_ctc'],
                'calculation_snapshot' => $snapshot,
                'calculated_at' => now(),
            ])->save();

            $unlinkedDeductions = PayrollDeduction::query()
                ->where('employee_id', $payslip->employee_id)
                ->whereNull('payroll_payslip_id')
                ->where('status', 'pending');

            if ($payslip->date_from && $payslip->date_to) {
                $unlinkedDeductions
                    ->whereDate('deduction_date', '>=', $payslip->date_from->toDateString())
                    ->whereDate('deduction_date', '<=', $payslip->date_to->toDateString());
            }

            $unlinkedDeductions->update([
                'payroll_payslip_id' => $payslip->id,
            ]);

            return $payslip;
        });
    }

    public function companyHeader(Employee $employee): array
    {
        $company = $employee->workInformation?->company;
        $name = $company?->name ?: config('app.name', 'Company');
        $address = $company?->address ?: collect([$company?->city, $company?->state, $company?->country, $company?->zip])->filter()->join(', ');

        return [
            'name' => $name,
            'address' => $address,
            'logo_text' => strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $name) ?: 'CO', 0, 3)),
            'logo_path' => $company?->logo_path,
            'logo_file' => $company?->logo_path ? Storage::disk('public')->path($company->logo_path) : null,
        ];
    }

    private function employeeDetails(Employee $employee): array
    {
        $info = $employee->additional_info ?? [];

        return [
            'left' => [
                'Employee Name' => $employee->full_name,
                "Father's Name" => $info['father_name'] ?? '',
                'PAN' => $info['pan_number'] ?? '',
                'PF A/c No' => $info['pf_account_number'] ?? '',
                'Designation' => $employee->workInformation?->jobPosition?->name ?? '',
                'Gender' => $employee->gender ?? '',
                'Address (Permanent)' => $info['permanent_address'] ?? $employee->address ?? '',
                'E-Mail' => $employee->email ?? '',
                'Aadhaar No.' => $info['aadhaar_number'] ?? '',
            ],
            'right' => [
                'Employee Code' => $employee->badge_id ?? '',
                'DOJ' => $employee->workInformation?->date_joining?->format('d/m/Y') ?? '',
                'Bank A/c No.' => $employee->bankDetail?->account_number ?? '',
                'ESI A/c No' => $info['esi_account_number'] ?? '',
                'Bank Name' => $employee->bankDetail?->bank_name ?? '',
                'Resignation Date' => $info['resignation_date'] ?? '',
                'DOB' => $employee->date_of_birth?->format('d/m/Y') ?? '',
                'UAN' => $info['uan_number'] ?? '',
                'Mobile' => $employee->phone ?? '',
            ],
        ];
    }

    private function attendance(Employee $employee): array
    {
        return $employee->additional_info['payroll_attendance'] ?? [
            'Total Paid Days' => 28,
            'Paid Holidays' => 4,
            'LWP' => 0,
            'Present Days' => 27,
            'Weekly-Off' => 4,
            'Working Days' => 24,
            'Net Paid Days' => 28,
            'Paid Leaves' => 1,
        ];
    }

    private function leaveRows(Employee $employee, ?CarbonInterface $from, ?CarbonInterface $to): array
    {
        $entitlement = $this->annualLeaveEntitlement($employee);
        $carriedForward = (float) ($employee->additional_info['payroll_carried_forward_leaves'] ?? 0);

        if (! $from || ! $to) {
            return [
                ['type' => 'PL', 'eligible' => $entitlement, 'carried_forward' => $carriedForward, 'availed' => 0, 'previous_used' => 0, 'total_availed' => 0, 'closing_balance' => $entitlement + $carriedForward],
            ];
        }

        $leaveYearStart = $from->month >= 4
            ? $from->copy()->startOfYear()->month(4)->day(1)->startOfDay()
            : $from->copy()->subYear()->startOfYear()->month(4)->day(1)->startOfDay();

        $periodStart = $from->copy()->startOfDay();
        $periodEnd = $to->copy()->endOfDay();

        $approvedPaidLeaves = LeaveRequest::query()
            ->notWorkFromHome()
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->whereHas('leaveType', fn ($query) => $query->where('is_paid', true));

        $previousUsedRequests = (clone $approvedPaidLeaves)
            ->whereDate('from_date', '>=', $leaveYearStart->toDateString())
            ->whereDate('from_date', '<', $periodStart->toDateString())
            ->sum('duration_days');

        $availedRequests = (clone $approvedPaidLeaves)
            ->whereDate('from_date', '>=', $periodStart->toDateString())
            ->whereDate('from_date', '<=', $periodEnd->toDateString())
            ->sum('duration_days');

        $leaveDeductions = LeaveDeduction::query()
            ->where('employee_id', $employee->id);

        $previousDeducted = (clone $leaveDeductions)
            ->whereDate('deduction_date', '>=', $leaveYearStart->toDateString())
            ->whereDate('deduction_date', '<', $periodStart->toDateString())
            ->sum('days');

        $availedDeducted = (clone $leaveDeductions)
            ->whereDate('deduction_date', '>=', $periodStart->toDateString())
            ->whereDate('deduction_date', '<=', $periodEnd->toDateString())
            ->sum('days');

        $previousUsed = round((float) $previousUsedRequests + (float) $previousDeducted, 2);
        $availed = round((float) $availedRequests + (float) $availedDeducted, 2);
        $totalAvailed = round($previousUsed + $availed, 2);

        return [
            [
                'type' => 'PL',
                'eligible' => $entitlement,
                'carried_forward' => $carriedForward,
                'availed' => $availed,
                'previous_used' => $previousUsed,
                'total_availed' => $totalAvailed,
                'closing_balance' => max(0, round($entitlement + $carriedForward - $totalAvailed, 2)),
            ],
        ];
    }

    private function annualLeaveEntitlement(Employee $employee): float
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

    private function components(Employee $employee, string $key, array $defaults): array
    {
        $components = $employee->additional_info['payroll_'.$key] ?? $defaults;

        return array_map(fn (array $row): array => [
            'name' => $row['name'] ?? $row[0],
            'amount' => round((float) ($row['amount'] ?? $row[1]), 2),
        ], $components);
    }

    private function salaryRuleComponents(Employee $employee, ?CarbonInterface $from, ?CarbonInterface $to, ?PayrollPayslip $payslip = null): array
    {
        $fallbackEarnings = [
            ['BASIC SALARY', 13750.00],
            ['HRA', 6875.00],
            ['LTA', 1375.00],
            ['CHILDREN EDUCATION ALLOWANCE', 200.00],
            ['OTHERS', 3500.00],
        ];
        $fallbackDeductions = [
            ['PF', 1800.00],
            ['PROFESSION TAX', 150.00],
        ];

        $payrollDebitTotal = round((float) $this->matchingPayrollDeductions($employee, $from, $to, $payslip)->sum('amount'), 2);

        if (isset($employee->additional_info['payroll_earnings']) || isset($employee->additional_info['payroll_deductions'])) {
            $earnings = $this->components($employee, 'earnings', $fallbackEarnings);
            $deductions = $this->components($employee, 'deductions', $fallbackDeductions);
            if ($payrollDebitTotal > 0) {
                $deductions[] = ['name' => 'LEAVE EXHAUSTION / SALARY DEBIT', 'amount' => $payrollDebitTotal];
            }
            $employer = $this->components($employee, 'employer_contributions', [
                ['GROSS EARNING', array_sum(array_column($earnings, 'amount'))],
                ["EMPLOYER'S PROVIDENT FUND", 1800.00],
                ["EMPLOYER'S STATE INSURANCE", 0.00],
            ]);

            return [
                'earnings' => $earnings,
                'deductions' => $deductions,
                'employer_contributions' => $employer,
            ];
        }

        $structure = $this->salaryStructure($employee, $from, $to);
        $rules = $structure
            ? $structure->structureRules()->where('active', true)->get()->map(function ($structureRule) {
                $rule = $structureRule->rule;
                if (! $rule) {
                    return null;
                }
                $rule->calculation_type = $structureRule->calculation_type;
                $rule->fixed_amount = $structureRule->fixed_amount;
                $rule->percentage = $structureRule->percentage;
                $rule->base_rule_code = $structureRule->base_rule_code;
                $rule->sequence = $structureRule->sequence;

                return $rule;
            })->filter()->values()
            : PayrollSalaryRule::query()
                ->where('active', true)
                ->orderBy('sequence')
                ->orderBy('id')
                ->get();

        if ($rules->isEmpty()) {
            $earnings = $this->components($employee, 'earnings', $fallbackEarnings);
            $deductions = $this->components($employee, 'deductions', $fallbackDeductions);
            if ($payrollDebitTotal > 0) {
                $deductions[] = ['name' => 'LEAVE EXHAUSTION / SALARY DEBIT', 'amount' => $payrollDebitTotal];
            }

            return [
                'earnings' => $earnings,
                'deductions' => $deductions,
                'employer_contributions' => [
                    ['name' => 'GROSS EARNING', 'amount' => $this->sum($earnings)],
                    ['name' => "EMPLOYER'S PROVIDENT FUND", 'amount' => 1800.00],
                    ['name' => "EMPLOYER'S STATE INSURANCE", 'amount' => 0.00],
                ],
            ];
        }

        $amountsByCode = [];
        $earnings = [];
        $deductions = [];
        $employerContributions = [];

        foreach ($rules as $rule) {
            $amount = $this->calculateRuleAmount($rule, $amountsByCode);
            $code = strtoupper((string) $rule->code);
            $amountsByCode[$code] = $amount;

            if (! $rule->appears_on_payslip) {
                continue;
            }

            $row = ['name' => strtoupper($rule->name), 'amount' => $amount];

            match ($rule->component_type) {
                'deduction' => $deductions[] = $row,
                'employer_contribution' => $employerContributions[] = $row,
                default => $earnings[] = $row,
            };
        }

        if ($payrollDebitTotal > 0) {
            $deductions[] = ['name' => 'LEAVE EXHAUSTION / SALARY DEBIT', 'amount' => $payrollDebitTotal];
        }

        array_unshift($employerContributions, ['name' => 'GROSS EARNING', 'amount' => $this->sum($earnings)]);

        return [
            'earnings' => $earnings,
            'deductions' => $deductions,
            'employer_contributions' => $employerContributions,
        ];
    }

    private function matchingPayrollDeductions(Employee $employee, ?CarbonInterface $from, ?CarbonInterface $to, ?PayrollPayslip $payslip = null): Collection
    {
        return PayrollDeduction::query()
            ->where('employee_id', $employee->id)
            ->whereNotIn('status', ['waived', 'cancelled'])
            ->where(function ($query) use ($payslip, $from, $to): void {
                if ($payslip && $payslip->exists) {
                    $query->where('payroll_payslip_id', $payslip->id)
                        ->orWhere(function ($unlinked) use ($from, $to): void {
                            $unlinked->whereNull('payroll_payslip_id')
                                ->where('status', 'pending');

                            if ($from && $to) {
                                $unlinked
                                    ->whereDate('deduction_date', '>=', $from->toDateString())
                                    ->whereDate('deduction_date', '<=', $to->toDateString());
                            }
                        });
                } else {
                    $query->whereNull('payroll_payslip_id')
                        ->where('status', 'pending');

                    if ($from && $to) {
                        $query
                            ->whereDate('deduction_date', '>=', $from->toDateString())
                            ->whereDate('deduction_date', '<=', $to->toDateString());
                    }
                }
            })
            ->get();
    }

    private function rollingPaidSummary(PayrollPayslip $payslip, array $currentEarnings, array $currentDeductions, ?CarbonInterface $from, ?CarbonInterface $to): array
    {
        $periodEnd = $to ?? now();
        $windowStart = $periodEnd->copy()->startOfMonth()->subMonths(11);
        $periodStart = $from ?? $periodEnd->copy()->startOfMonth();
        $earningTotals = [];
        $deductionTotals = [];

        $previousPayslips = PayrollPayslip::query()
            ->where('employee_id', $payslip->employee_id)
            ->when($payslip->exists, fn ($query) => $query->where('id', '!=', $payslip->id))
            ->whereNotNull('calculation_snapshot')
            ->whereDate('date_to', '>=', $windowStart->toDateString())
            ->whereDate('date_to', '<', $periodEnd->toDateString())
            ->orderBy('date_from')
            ->get();

        foreach ($previousPayslips as $previousPayslip) {
            $snapshot = $previousPayslip->calculation_snapshot ?? [];
            $this->addRowsToTotals($earningTotals, $snapshot['earnings'] ?? []);
            $this->addRowsToTotals($deductionTotals, $snapshot['deductions'] ?? []);

            if ($previousPayslip->date_from && $previousPayslip->date_from->lt($periodStart)) {
                $periodStart = $previousPayslip->date_from;
            }
        }

        $this->addRowsToTotals($earningTotals, $currentEarnings);
        $this->addRowsToTotals($deductionTotals, $currentDeductions);

        $gross = $this->sum($earningTotals);
        $deductionTotal = $this->sum($deductionTotals);
        $netPay = $gross - $deductionTotal;

        return [
            'heading' => 'Salary Paid From '.$periodStart->format('M/Y').' To '.$periodEnd->format('M/Y'),
            'earnings' => array_values($earningTotals),
            'deductions' => array_values($deductionTotals),
            'totals' => [
                'gross_earnings' => $gross,
                'gross_deductions' => $deductionTotal,
                'net_pay' => $netPay,
                'net_pay_words' => $this->words->convert($netPay),
            ],
        ];
    }

    private function addRowsToTotals(array &$totals, array $rows): void
    {
        foreach ($rows as $row) {
            $name = $row['name'] ?? null;
            if (! $name) {
                continue;
            }

            if (! isset($totals[$name])) {
                $totals[$name] = ['name' => $name, 'amount' => 0.0];
            }

            $totals[$name]['amount'] = round($totals[$name]['amount'] + (float) ($row['amount'] ?? 0), 2);
        }
    }

    private function salaryStructure(Employee $employee, ?CarbonInterface $from, ?CarbonInterface $to): ?PayrollSalaryStructure
    {
        $contract = PayrollContract::query()
            ->where('employee_id', $employee->id)
            ->where(function ($query) use ($to): void {
                $query->whereNull('start_date')
                    ->orWhereDate('start_date', '<=', $to?->toDateString() ?? now()->toDateString());
            })
            ->where(function ($query) use ($from): void {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', $from?->toDateString() ?? now()->toDateString());
            })
            ->whereNotIn('state', ['cancelled', 'expired'])
            ->orderByDesc('start_date')
            ->first();

        $reference = $contract?->salary_structure ?: ($employee->additional_info['salary_structure_reference'] ?? null);

        if ($reference) {
            return PayrollSalaryStructure::with('structureRules.rule')
                ->where(function ($query) use ($reference): void {
                    $query->where('reference', $reference)->orWhere('name', $reference);
                })
                ->first();
        }

        return PayrollSalaryStructure::with('structureRules.rule')
            ->orderByRaw("CASE WHEN reference = 'EYO-STD' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->first();
    }

    private function calculateRuleAmount(PayrollSalaryRule $rule, array $amountsByCode): float
    {
        if ($rule->calculation_type === 'percentage') {
            $base = $amountsByCode[strtoupper((string) $rule->base_rule_code)] ?? 0;

            return round($base * ((float) $rule->percentage / 100), 2);
        }

        return round((float) $rule->fixed_amount, 2);
    }

    private function sum(array $rows): float
    {
        return round(array_sum(array_column($rows, 'amount')), 2);
    }
}
