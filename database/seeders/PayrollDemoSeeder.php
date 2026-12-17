<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeBankDetail;
use App\Models\EmployeeWorkInformation;
use App\Models\JobPosition;
use App\Models\PayrollContract;
use App\Models\PayrollContributionRegister;
use App\Models\PayrollPayslip;
use App\Models\PayrollPayslipBatch;
use App\Models\PayrollSalaryRule;
use App\Models\PayrollSalaryStructure;
use App\Models\PayrollSalaryStructureRule;
use App\Models\PayrollSetting;
use App\Services\Payroll\PayslipSnapshotService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class PayrollDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('PayrollDemoSeeder cannot run in production.');
        }

        $company = Company::updateOrCreate(
            ['name' => 'EYO SOLUTIONS INDIA LLP', 'city' => 'Kolkata', 'zip' => '700091'],
            [
                'is_hq' => true,
                'address' => 'Unit 801, Infinity Benchmark, Sector V, Salt Lake, Kolkata, West Bengal 700091',
                'country' => 'India',
                'state' => 'West Bengal',
                'is_active' => true,
            ]
        );

        $department = Department::firstOrCreate(['name' => 'Payroll Demo'], ['is_active' => true]);
        $department->companies()->syncWithoutDetaching([$company->id]);

        $positions = collect(['Software Engineer', 'HR Executive', 'Finance Manager', 'Payroll Associate'])
            ->mapWithKeys(function (string $name) use ($department, $company): array {
                $position = JobPosition::firstOrCreate(
                    ['department_id' => $department->id, 'name' => $name],
                    ['is_active' => true]
                );
                $position->companies()->syncWithoutDetaching([$company->id]);

                return [$name => $position];
            });

        if (Employee::count() === 0) {
            $this->createFallbackEmployees();
        }

        $this->seedPayrollConfiguration();

        $batch = PayrollPayslipBatch::updateOrCreate(
            ['name' => 'EYO February 2026 Payroll'],
            ['date_from' => '2026-02-01', 'date_to' => '2026-02-28', 'credit_note' => false, 'state' => 'computed']
        );

        $snapshots = app(PayslipSnapshotService::class);

        Employee::with('workInformation.jobPosition', 'workInformation.company', 'bankDetail')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get()
            ->values()
            ->each(function (Employee $employee, int $index) use ($company, $department, $positions, $batch, $snapshots): void {
                $profile = $this->payrollProfile($employee, $index);

                $employee->forceFill([
                    'badge_id' => $employee->badge_id ?: 'EYO-'.str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT),
                    'phone' => $employee->phone ?: $profile['phone'],
                    'gender' => $employee->gender ?: $profile['gender'],
                    'date_of_birth' => $employee->date_of_birth ?: $profile['date_of_birth'],
                    'address' => $employee->address ?: 'Demo permanent address, Kolkata, West Bengal',
                    'country' => $employee->country ?: 'India',
                    'state' => $employee->state ?: 'West Bengal',
                    'city' => $employee->city ?: 'Kolkata',
                    'zip' => $employee->zip ?: '700091',
                    'is_active' => true,
                    'card_color' => $employee->card_color ?: '#6f42c1',
                    'additional_info' => array_replace($employee->additional_info ?? [], $this->additionalInfo($employee, $profile)),
                ])->save();

                $position = $employee->workInformation?->jobPosition ?: $positions[$profile['position']];

                EmployeeWorkInformation::updateOrCreate(
                    ['employee_id' => $employee->id],
                    [
                        'company_id' => $employee->workInformation?->company_id ?: $company->id,
                        'department_id' => $employee->workInformation?->department_id ?: $department->id,
                        'job_position_id' => $employee->workInformation?->job_position_id ?: $position->id,
                        'email' => $employee->workInformation?->email ?: $employee->email,
                        'work_mobile' => $employee->workInformation?->work_mobile ?: $employee->phone,
                        'date_joining' => $employee->workInformation?->date_joining ?: $profile['date_joining'],
                        'employment_type' => $employee->workInformation?->employment_type ?: 'Permanent',
                        'work_location' => $employee->workInformation?->work_location ?: 'Kolkata',
                        'working_hours' => $employee->workInformation?->working_hours ?: '09:30 - 18:30',
                        'timezone' => $employee->workInformation?->timezone ?: 'Asia/Kolkata',
                        'is_active' => true,
                    ]
                );

                EmployeeBankDetail::updateOrCreate(
                    ['employee_id' => $employee->id],
                    [
                        'bank_name' => $employee->bankDetail?->bank_name ?: $profile['bank_name'],
                        'account_number' => $employee->bankDetail?->account_number ?: $profile['account_number'],
                        'account_holder_name' => $employee->bankDetail?->account_holder_name ?: $employee->full_name,
                        'ifsc_code' => $employee->bankDetail?->ifsc_code ?: $profile['ifsc_code'],
                        'branch' => $employee->bankDetail?->branch ?: 'Salt Lake',
                    ]
                );

                PayrollContract::updateOrCreate(
                    ['employee_id' => $employee->id, 'contract_name' => $employee->full_name.' - FY 2025-26 Contract'],
                    [
                        'department_id' => $employee->workInformation?->department_id ?: $department->id,
                        'job_position_id' => $employee->workInformation?->job_position_id ?: $positions[$profile['position']]->id,
                        'start_date' => '2025-04-01',
                        'end_date' => '2026-03-31',
                        'notice_period_days' => 30,
                        'employee_category' => $employee->additional_info['employee_category'] ?? 'Permanent',
                        'salary_structure' => $employee->additional_info['salary_structure_reference'] ?? 'EYO-STD',
                        'salary_structure_type' => 'Employee',
                        'working_schedule' => 'Standard 40 Hours/week/Monthly',
                        'hr_responsible' => 'Concept Admin',
                        'state' => 'running',
                        'notes' => 'Demo contract used by payroll calculation.',
                    ]
                );
                $slip = PayrollPayslip::updateOrCreate(
                    ['payroll_payslip_batch_id' => $batch->id, 'employee_id' => $employee->id],
                    [
                        'reference' => 'EYO-FEB26-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                        'name' => 'Salary Slip of '.$employee->full_name.' for February-2026',
                        'date_from' => $batch->date_from,
                        'date_to' => $batch->date_to,
                        'status' => 'computed',
                    ]
                );

                $snapshots->persist($slip->setRelation('employee', $employee->fresh()->load('workInformation.jobPosition', 'workInformation.company', 'bankDetail')));
            });
    }

    private function seedPayrollConfiguration(): void
    {
        foreach ([
            ['name' => 'Provident Fund', 'code' => 'PF'],
            ['name' => 'Employee State Insurance', 'code' => 'ESI'],
            ['name' => 'Professional Tax', 'code' => 'PT'],
            ['name' => 'Tax Deducted at Source', 'code' => 'TDS'],
            ['name' => 'Loan Recovery', 'code' => 'LOAN'],
            ['name' => 'Employer Contributions', 'code' => 'ER_CONTRIB'],
        ] as $register) {
            PayrollContributionRegister::updateOrCreate(
                ['code' => $register['code']],
                ['name' => $register['name'], 'active' => true]
            );
        }

        foreach ([
            ['Basic Salary', 'BASIC', 10, 'earning', 'fixed', 13750, 0, null, true, true, false, 'BASIC = fixed monthly basic salary'],
            ['HRA', 'HRA', 20, 'earning', 'percentage', 0, 50, 'BASIC', true, true, false, 'HRA = 50% of BASIC'],
            ['LTA', 'LTA', 30, 'earning', 'percentage', 0, 10, 'BASIC', true, true, false, 'LTA = 10% of BASIC'],
            ['Children Education Allowance', 'CEA', 40, 'earning', 'fixed', 200, 0, null, true, true, false, 'Fixed monthly allowance'],
            ['Others', 'OTHER', 50, 'earning', 'fixed', 3500, 0, null, true, true, false, 'Fixed balancing allowance'],
            ['Taxable Incentive', 'TAX_INC', 60, 'earning', 'fixed', 5000, 0, null, false, true, false, 'One-time taxable incentive for YTD'],
            ['PF', 'PF_EMP', 110, 'deduction', 'fixed', 1800, 0, null, true, true, false, 'Employee PF fixed at Rs. 1,800 for demo'],
            ['Profession Tax', 'PT', 120, 'deduction', 'fixed', 150, 0, null, true, true, false, 'Professional tax fixed for demo'],
            ['TDS', 'TDS', 130, 'deduction', 'manual', 0, 0, null, false, true, false, 'Manual income tax deduction placeholder'],
            ['Loan Recovery', 'LOAN_REC', 140, 'deduction', 'manual', 0, 0, null, false, true, false, 'Manual loan recovery placeholder'],
            ["Employer's Provident Fund", 'PF_ER', 210, 'employer_contribution', 'fixed', 1800, 0, null, true, false, true, 'Employer PF fixed at Rs. 1,800 for demo'],
            ["Employer's State Insurance", 'ESI_ER', 220, 'employer_contribution', 'fixed', 0, 0, null, true, false, true, 'Employer ESI shown as Nil where zero'],
        ] as [$name, $code, $sequence, $componentType, $calculationType, $fixedAmount, $percentage, $baseRuleCode, $appears, $showYtd, $showCtc, $notes]) {
            PayrollSalaryRule::updateOrCreate(
                ['code' => $code],
                [
                    'name' => $name,
                    'sequence' => $sequence,
                    'active' => true,
                    'appears_on_payslip' => $appears,
                    'show_in_ytd' => $showYtd,
                    'show_in_ctc' => $showCtc,
                    'condition_based_on' => 'Always True',
                    'amount_type' => match ($calculationType) {
                        'percentage' => 'Percentage',
                        'manual' => 'Manual / Employee Override',
                        default => 'Fixed Amount',
                    },
                    'component_type' => $componentType,
                    'calculation_type' => $calculationType,
                    'fixed_amount' => $fixedAmount,
                    'percentage' => $percentage,
                    'base_rule_code' => $baseRuleCode,
                    'python_code' => $notes,
                    'contribution_register' => match ($componentType) {
                        'deduction' => in_array($code, ['PF_EMP'], true) ? 'PF' : ($code === 'PT' ? 'PT' : null),
                        'employer_contribution' => 'ER_CONTRIB',
                        default => null,
                    },
                ]
            );
        }

        foreach ([
            ['name' => 'EYO Standard Salary Structure', 'reference' => 'EYO-STD'],
            ['name' => 'EYO Senior Staff Salary Structure', 'reference' => 'EYO-SR'],
            ['name' => 'EYO Probation Salary Structure', 'reference' => 'EYO-PROB'],
            ['name' => 'EYO Consultant Monthly Structure', 'reference' => 'EYO-CONS'],
        ] as $structureData) {
            $structure = PayrollSalaryStructure::updateOrCreate(
                ['reference' => $structureData['reference']],
                ['name' => $structureData['name']]
            );

            PayrollSalaryRule::where('active', true)->get()->each(function (PayrollSalaryRule $rule) use ($structure): void {
                PayrollSalaryStructureRule::updateOrCreate(
                    ['payroll_salary_structure_id' => $structure->id, 'payroll_salary_rule_id' => $rule->id],
                    [
                        'calculation_type' => $rule->calculation_type ?? 'fixed',
                        'fixed_amount' => $rule->fixed_amount ?? 0,
                        'percentage' => $rule->percentage ?? 0,
                        'base_rule_code' => $rule->base_rule_code,
                        'sequence' => $rule->sequence ?? 10,
                        'active' => ! in_array($rule->code, ['TDS', 'LOAN_REC'], true),
                    ]
                );
            });

            $structure->refreshRulesCount();
        }

        PayrollSetting::query()->updateOrCreate(
            ['id' => PayrollSetting::query()->value('id')],
            [
                'default_currency_code' => 'INR',
                'payroll_approval_required' => true,
                'include_attendance_in_payroll' => true,
                'include_leave_in_payroll' => true,
                'include_timesheet_in_payroll' => false,
                'default_working_days_per_month' => 24,
                'default_working_hours_per_day' => 8,
            ]
        );
    }

    private function createFallbackEmployees(): void
    {
        foreach ([
            ['Ananya', 'Rao', 'ananya.rao@eyo.example'],
            ['Rahul', 'Sen', 'rahul.sen@eyo.example'],
            ['Meera', 'Kapoor', 'meera.kapoor@eyo.example'],
        ] as [$firstName, $lastName, $email]) {
            Employee::firstOrCreate(
                ['email' => $email],
                ['first_name' => $firstName, 'last_name' => $lastName, 'is_active' => true, 'card_color' => '#6f42c1']
            );
        }
    }

    private function payrollProfile(Employee $employee, int $index): array
    {
        $basic = [13750, 18000, 22000, 12000, 25000, 16000][$index % 6];
        $hra = round($basic * 0.5, 2);
        $lta = round($basic * 0.1, 2);
        $education = 200.00;
        $others = [3500, 4500, 5600, 2600, 7000, 3900][$index % 6];
        $gross = $basic + $hra + $lta + $education + $others;
        $pf = min(1800, round($basic * 0.12, 2));
        $pt = $gross >= 40000 ? 200.00 : 150.00;
        $present = 27 - ($index % 3);
        $paidLeaves = $index % 3;
        $lwp = $index % 2;
        $netPaid = max(0, 28 - $lwp);
        $ytdMonths = 11;
        $incentive = ($index + 1) * 2500;

        return [
            'basic' => $basic,
            'phone' => '98765'.str_pad((string) ($index + 10000), 5, '0', STR_PAD_LEFT),
            'gender' => $index % 2 === 0 ? 'Female' : 'Male',
            'date_of_birth' => now()->subYears(24 + ($index % 16))->subMonths($index)->format('Y-m-d'),
            'date_joining' => now()->subMonths(8 + $index)->format('Y-m-d'),
            'position' => ['Software Engineer', 'HR Executive', 'Finance Manager', 'Payroll Associate'][$index % 4],
            'bank_name' => ['HDFC Bank', 'ICICI Bank', 'Axis Bank', 'State Bank of India'][$index % 4],
            'account_number' => '50'.str_pad((string) ($employee->id * 100003 + $index), 12, '0', STR_PAD_LEFT),
            'ifsc_code' => ['HDFC0001234', 'ICIC0000456', 'UTIB0000789', 'SBIN0001122'][$index % 4],
            'pan' => 'EYO'.strtoupper(substr(Str::slug($employee->first_name, ''), 0, 2)).str_pad((string) (($employee->id * 97) % 10000), 4, '0', STR_PAD_LEFT).'F',
            'pf' => 'WB/KOL/12345/'.str_pad((string) $employee->id, 4, '0', STR_PAD_LEFT),
            'uan' => '1002003'.str_pad((string) $employee->id, 5, '0', STR_PAD_LEFT),
            'aadhaar' => '9'.str_pad((string) ($employee->id * 1234567), 11, '0', STR_PAD_LEFT),
            'attendance' => ['Total Paid Days' => 28, 'Paid Holidays' => 4, 'LWP' => $lwp, 'Present Days' => $present, 'Weekly-Off' => 4, 'Working Days' => 24, 'Net Paid Days' => $netPaid, 'Paid Leaves' => $paidLeaves],
            'leave_rows' => [['type' => 'PL', 'eligible' => 24, 'carried_forward' => 0, 'availed' => $paidLeaves, 'previous_used' => 5 + ($index % 4), 'total_availed' => $paidLeaves + 5 + ($index % 4), 'closing_balance' => 24 - ($paidLeaves + 5 + ($index % 4))]],
            'earnings' => [['BASIC SALARY', $basic], ['HRA', $hra], ['LTA', $lta], ['CHILDREN EDUCATION ALLOWANCE', $education], ['OTHERS', $others]],
            'deductions' => [['PF', $pf], ['PROFESSION TAX', $pt]],
            'employer_contributions' => [['GROSS EARNING', $gross], ["EMPLOYER'S PROVIDENT FUND", $pf], ["EMPLOYER'S STATE INSURANCE", 0]],
            'ytd_earnings' => [['BASIC SALARY', $basic * $ytdMonths], ['HRA', $hra * $ytdMonths], ['LTA', $lta * $ytdMonths], ['CHILDREN EDUCATION ALLOWANCE', $education * $ytdMonths], ['TAXABLE INCENTIVE', $incentive], ['OTHERS', $others * $ytdMonths]],
            'ytd_deductions' => [['PF', $pf * $ytdMonths], ['PROFESSION TAX', $pt * $ytdMonths]],
        ];
    }

    private function additionalInfo(Employee $employee, array $profile): array
    {
        return [
            'father_name' => trim($employee->first_name).' Kumar',
            'pan_number' => $profile['pan'],
            'pf_account_number' => $profile['pf'],
            'uan_number' => $profile['uan'],
            'esi_account_number' => '',
            'aadhaar_number' => $profile['aadhaar'],
            'permanent_address' => $employee->address ?: 'Demo permanent address, Kolkata, West Bengal',
            'payroll_attendance' => $profile['attendance'],
            'payroll_leave_rows' => $profile['leave_rows'],
            'payroll_earnings' => $profile['earnings'],
            'payroll_deductions' => $profile['deductions'],
            'payroll_employer_contributions' => $profile['employer_contributions'],
            'payroll_ytd_earnings' => $profile['ytd_earnings'],
            'payroll_ytd_deductions' => $profile['ytd_deductions'],
            'salary_structure_reference' => 'EYO-STD',
            'basic_salary' => $profile['basic'],
        ];
    }
}
