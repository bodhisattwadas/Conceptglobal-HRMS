<?php

namespace App\Services\Payroll;

use App\Models\Employee;
use App\Models\PayrollPayslip;
use App\Models\PayrollContract;
use App\Models\PayrollSalaryRule;
use App\Models\PayrollSalaryStructure;
use Carbon\CarbonInterface;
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
        $fyStartYear = $to && (int) $to->format('n') < 4 ? (int) $to->format('Y') - 1 : (int) ($to?->format('Y') ?? now()->year);

        $components = $this->salaryRuleComponents($employee, $from, $to);
        $earnings = $components['earnings'];
        $deductions = $components['deductions'];
        $employer = $components['employer_contributions'];

        $gross = $this->sum($earnings);
        $deductionTotal = $this->sum($deductions);
        $netPay = $gross - $deductionTotal;
        $employerContribution = $this->sum(array_slice($employer, 1));
        $totalCtc = $gross + $employerContribution;

        $ytdMonths = $this->financialYearMonths($from, $to);
        $ytdEarnings = $this->ytdComponents($employee, 'ytd_earnings', $components['ytd_earnings'], $ytdMonths);
        $ytdDeductions = $this->ytdComponents($employee, 'ytd_deductions', $components['ytd_deductions'], $ytdMonths);
        $ytdGross = $this->sum($ytdEarnings);
        $ytdDeductionTotal = $this->sum($ytdDeductions);
        $ytdNet = $ytdGross - $ytdDeductionTotal;

        return [
            'company' => $this->companyHeader($employee),
            'employee' => $this->employeeDetails($employee),
            'period' => [
                'title' => 'Pay Slip For the Month of '.$month,
                'from' => $from?->format('d/m/Y') ?? '',
                'to' => $to?->format('d/m/Y') ?? '',
                'fy_heading' => 'Salary Paid From Apr/'.$fyStartYear.' To '.($to?->format('M/Y') ?? ''),
            ],
            'attendance' => $this->attendance($employee),
            'leave_rows' => $this->leaveRows($employee),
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
            'ytd_earnings' => $ytdEarnings,
            'ytd_deductions' => $ytdDeductions,
            'ytd_totals' => [
                'gross_earnings' => $ytdGross,
                'gross_deductions' => $ytdDeductionTotal,
                'net_pay' => $ytdNet,
                'net_pay_words' => $this->words->convert($ytdNet),
            ],
            'footer' => 'This is a computer generated payslip, does not require signature.',
        ];
    }

    public function persist(PayrollPayslip $payslip): PayrollPayslip
    {
        $snapshot = $this->build($payslip->loadMissing('employee.workInformation.jobPosition', 'employee.bankDetail'));
        $payslip->forceFill([
            'gross_earnings' => $snapshot['totals']['gross_earnings'],
            'total_deductions' => $snapshot['totals']['total_deductions'],
            'net_pay' => $snapshot['totals']['net_pay'],
            'employer_contribution' => $snapshot['totals']['employer_contribution'],
            'total_ctc' => $snapshot['totals']['total_ctc'],
            'calculation_snapshot' => $snapshot,
            'calculated_at' => now(),
        ])->save();

        return $payslip;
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

    private function leaveRows(Employee $employee): array
    {
        return $employee->additional_info['payroll_leave_rows'] ?? [
            ['type' => 'PL', 'eligible' => 24, 'carried_forward' => 0, 'availed' => 1, 'previous_used' => 5, 'total_availed' => 6, 'closing_balance' => 18],
        ];
    }

    private function components(Employee $employee, string $key, array $defaults): array
    {
        $components = $employee->additional_info['payroll_'.$key] ?? $defaults;

        return array_map(fn (array $row): array => [
            'name' => $row['name'] ?? $row[0],
            'amount' => round((float) ($row['amount'] ?? $row[1]), 2),
        ], $components);
    }

    private function ytdComponents(Employee $employee, string $key, array $defaults, int $months): array
    {
        if (isset($employee->additional_info['payroll_'.$key])) {
            return $this->components($employee, $key, $defaults);
        }

        return array_map(fn (array $row): array => [
            'name' => $row['name'],
            'amount' => round((float) $row['amount'] * ($row['monthly_multiplier'] ?? $months), 2),
        ], $defaults);
    }

    private function salaryRuleComponents(Employee $employee, ?CarbonInterface $from, ?CarbonInterface $to): array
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

        if (isset($employee->additional_info['payroll_earnings']) || isset($employee->additional_info['payroll_deductions'])) {
            $earnings = $this->components($employee, 'earnings', $fallbackEarnings);
            $deductions = $this->components($employee, 'deductions', $fallbackDeductions);
            $employer = $this->components($employee, 'employer_contributions', [
                ["GROSS EARNING", array_sum(array_column($earnings, 'amount'))],
                ["EMPLOYER'S PROVIDENT FUND", 1800.00],
                ["EMPLOYER'S STATE INSURANCE", 0.00],
            ]);

            return [
                'earnings' => $earnings,
                'deductions' => $deductions,
                'employer_contributions' => $employer,
                'ytd_earnings' => $this->components($employee, 'ytd_earnings', [
                    ['BASIC SALARY', 13750.00],
                    ['HRA', 6875.00],
                    ['LTA', 1375.00],
                    ['CHILDREN EDUCATION ALLOWANCE', 200.00],
                    ['TAXABLE INCENTIVE', 5000.00 / 11],
                    ['OTHERS', 3500.00],
                ]),
                'ytd_deductions' => $this->components($employee, 'ytd_deductions', $fallbackDeductions),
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

            return [
                'earnings' => $earnings,
                'deductions' => $deductions,
                'employer_contributions' => [
                    ['name' => 'GROSS EARNING', 'amount' => $this->sum($earnings)],
                    ['name' => "EMPLOYER'S PROVIDENT FUND", 'amount' => 1800.00],
                    ['name' => "EMPLOYER'S STATE INSURANCE", 'amount' => 0.00],
                ],
                'ytd_earnings' => array_merge(array_map(fn ($row) => ['name' => $row[0], 'amount' => $row[1]], $fallbackEarnings), [['name' => 'TAXABLE INCENTIVE', 'amount' => 5000.00, 'monthly_multiplier' => 1]]),
                'ytd_deductions' => array_map(fn ($row) => ['name' => $row[0], 'amount' => $row[1]], $fallbackDeductions),
            ];
        }

        $amountsByCode = [];
        $earnings = [];
        $deductions = [];
        $employerContributions = [];
        $ytdEarnings = [];
        $ytdDeductions = [];

        foreach ($rules as $rule) {
            $amount = $this->calculateRuleAmount($rule, $amountsByCode);
            $code = strtoupper((string) $rule->code);
            $amountsByCode[$code] = $amount;

            if (! $rule->appears_on_payslip) {
                if ($rule->show_in_ytd && $rule->component_type === 'earning') {
                    $ytdEarnings[] = ['name' => strtoupper($rule->name), 'amount' => $amount, 'monthly_multiplier' => $code === 'TAX_INC' ? 1 : null];
                }
                continue;
            }

            $row = ['name' => strtoupper($rule->name), 'amount' => $amount];

            match ($rule->component_type) {
                'deduction' => $deductions[] = $row,
                'employer_contribution' => $employerContributions[] = $row,
                default => $earnings[] = $row,
            };

            if ($rule->show_in_ytd) {
                if ($rule->component_type === 'deduction') {
                    $ytdDeductions[] = $row;
                } elseif ($rule->component_type === 'earning') {
                    $ytdEarnings[] = $row;
                }
            }
        }

        array_unshift($employerContributions, ['name' => 'GROSS EARNING', 'amount' => $this->sum($earnings)]);

        return [
            'earnings' => $earnings,
            'deductions' => $deductions,
            'employer_contributions' => $employerContributions,
            'ytd_earnings' => $ytdEarnings,
            'ytd_deductions' => $ytdDeductions,
        ];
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

    private function financialYearMonths(?CarbonInterface $from, ?CarbonInterface $to): int
    {
        if (! $to) {
            return 1;
        }

        $start = $to->copy()->month < 4 ? $to->copy()->subYear()->month(4)->startOfMonth() : $to->copy()->month(4)->startOfMonth();
        $end = ($from ?? $to)->copy()->startOfMonth();

        return max(1, $start->diffInMonths($end) + 1);
    }

    private function sum(array $rows): float
    {
        return round(array_sum(array_column($rows, 'amount')), 2);
    }
}

