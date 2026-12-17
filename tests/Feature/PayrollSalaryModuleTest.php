<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeWorkInformation;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
use App\Models\PayrollContract;
use App\Models\PayrollPayslip;
use App\Models\PayrollPayslipBatch;
use App\Models\PayrollSalaryRule;
use App\Models\PayrollSalaryStructure;
use App\Models\PayrollSalaryStructureRule;
use App\Models\User;
use App\Services\LeaveBalanceService;
use App\Services\Payroll\AmountInWordsService;
use App\Services\Payroll\PayslipSnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollSalaryModuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_february_2026_payslip_snapshot_matches_supplied_sample_totals(): void
    {
        $employee = Employee::create([
            'badge_id' => 'EYO-001',
            'first_name' => 'Sample',
            'last_name' => 'Employee',
            'email' => 'sample.employee@example.test',
            'gender' => 'Male',
            'additional_info' => [
                'father_name' => 'Sample Father',
                'pan_number' => 'ABCDE1234F',
                'pf_account_number' => 'PF123',
                'uan_number' => '100200300400',
                'esi_account_number' => '',
                'aadhaar_number' => '123412341234',
                'payroll_attendance' => [
                    'Total Paid Days' => 28,
                    'Paid Holidays' => 0,
                    'LWP' => 0,
                    'Present Days' => 27,
                    'Weekly-Off' => 0,
                    'Working Days' => 28,
                    'Net Paid Days' => 28,
                    'Paid Leaves' => 1,
                ],
                'payroll_earnings' => [
                    ['name' => 'BASIC SALARY', 'amount' => 13750],
                    ['name' => 'HRA', 'amount' => 6875],
                    ['name' => 'SPECIAL ALLOWANCE', 'amount' => 5075],
                ],
                'payroll_deductions' => [
                    ['name' => 'PF', 'amount' => 1800],
                    ['name' => 'PT', 'amount' => 150],
                ],
                'payroll_employer_contributions' => [
                    ['name' => 'GROSS EARNING', 'amount' => 25700],
                    ['name' => 'EMPLOYER PF', 'amount' => 1800],
                ],
            ],
        ]);

        $batch = PayrollPayslipBatch::create([
            'name' => 'February 2026 Payroll',
            'date_from' => '2026-02-01',
            'date_to' => '2026-02-28',
            'state' => 'computed',
        ]);

        $payslip = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $batch->id,
            'employee_id' => $employee->id,
            'reference' => 'SLIP0001',
            'name' => 'Salary Slip of Sample Employee for February-2026',
            'date_from' => '2026-02-01',
            'date_to' => '2026-02-28',
            'status' => 'computed',
        ]);

        app(PayslipSnapshotService::class)->persist($payslip);
        $snapshot = $payslip->fresh()->calculation_snapshot;

        $this->assertSame('Pay Slip For the Month of Feb-2026', $snapshot['period']['title']);
        $this->assertSame('Salary Paid From Feb/2026 To Feb/2026', $snapshot['period']['fy_heading']);
        $this->assertSame(28, $snapshot['attendance']['Total Paid Days']);
        $this->assertSame(1, $snapshot['attendance']['Paid Leaves']);
        $this->assertEquals(25700.00, $snapshot['totals']['gross_earnings']);
        $this->assertEquals(1950.00, $snapshot['totals']['total_deductions']);
        $this->assertEquals(23750.00, $snapshot['totals']['net_pay']);
        $this->assertEquals(27500.00, $snapshot['totals']['total_ctc']);
        $this->assertEquals(25700.00, $snapshot['ytd_totals']['gross_earnings']);
        $this->assertEquals(1950.00, $snapshot['ytd_totals']['gross_deductions']);
        $this->assertEquals(23750.00, $snapshot['ytd_totals']['net_pay']);
        $this->assertSame('Twenty Three Thousand Seven Hundred Fifty Only', $snapshot['ytd_totals']['net_pay_words']);
    }

    public function test_amount_in_words_uses_indian_numbering(): void
    {
        $this->assertSame('Twenty Three Thousand Seven Hundred Fifty Only', app(AmountInWordsService::class)->convert(23750));
        $this->assertSame('Two Lakh Sixty Six Thousand Two Hundred Fifty Only', app(AmountInWordsService::class)->convert(266250));
    }

    public function test_payslip_template_renders_required_sections(): void
    {
        $employee = Employee::create([
            'badge_id' => 'EYO-002',
            'first_name' => 'Template',
            'last_name' => 'Employee',
            'email' => 'template.employee@example.test',
        ]);
        $payslip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'SLIP0002',
            'name' => 'Salary Slip of Template Employee for February-2026',
            'date_from' => '2026-02-01',
            'date_to' => '2026-02-28',
            'status' => 'computed',
        ]);

        app(PayslipSnapshotService::class)->persist($payslip);
        $payslip = $payslip->fresh();
        $html = view('payroll.payslip-pdf', [
            'payslip' => $payslip,
            'slip' => $payslip->calculation_snapshot,
        ])->render();

        $this->assertStringContainsString('Pay Slip For the Month of Feb-2026', $html);
        $this->assertStringContainsString('Leave Summary', $html);
        $this->assertStringContainsString("Employer's Contribution (CTC)", $html);
        $this->assertStringContainsString('Miscellaneous Information', $html);
        $this->assertStringContainsString('Salary Paid From Feb/2026 To Feb/2026', $html);
        $this->assertStringContainsString('This is a computer generated payslip, does not require signature.', $html);
    }

    public function test_salary_rule_can_be_edited_with_dynamic_calculation_fields(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'super_admin']));

        $rule = PayrollSalaryRule::create([
            'name' => 'House Rent Allowance',
            'code' => 'HRA',
            'sequence' => 20,
            'active' => true,
            'appears_on_payslip' => true,
            'show_in_ytd' => true,
            'show_in_ctc' => false,
            'condition_based_on' => 'Always True',
            'amount_type' => 'Percentage',
            'component_type' => 'earning',
            'calculation_type' => 'percentage',
            'fixed_amount' => 0,
            'percentage' => 50,
            'base_rule_code' => 'BASIC',
            'python_code' => 'Old notes',
        ]);

        $this->put(route('payroll.rules.update', $rule), [
            'name' => 'House Rent Allowance',
            'code' => 'HRA',
            'sequence' => 25,
            'condition_based_on' => 'Always True',
            'component_type' => 'earning',
            'calculation_type' => 'percentage',
            'fixed_amount' => 0,
            'percentage' => 45,
            'base_rule_code' => 'basic',
            'appears_on_payslip' => '1',
            'show_in_ytd' => '1',
            'python_code' => 'HRA is 45% of BASIC',
        ])->assertRedirect(route('payroll.rules.show', $rule));

        $rule->refresh();

        $this->assertFalse($rule->active);
        $this->assertTrue($rule->appears_on_payslip);
        $this->assertTrue($rule->show_in_ytd);
        $this->assertFalse($rule->show_in_ctc);
        $this->assertSame('Percentage', $rule->amount_type);
        $this->assertSame('percentage', $rule->calculation_type);
        $this->assertSame('BASIC', $rule->base_rule_code);
        $this->assertEquals(45, (float) $rule->percentage);
        $this->assertSame('HRA is 45% of BASIC', $rule->python_code);
    }

    public function test_active_contract_salary_structure_drives_payslip_calculation(): void
    {
        $basic = PayrollSalaryRule::create([
            'name' => 'Basic Salary',
            'code' => 'BASIC',
            'sequence' => 10,
            'active' => true,
            'appears_on_payslip' => true,
            'show_in_ytd' => true,
            'show_in_ctc' => false,
            'condition_based_on' => 'Always True',
            'amount_type' => 'Fixed Amount',
            'component_type' => 'earning',
            'calculation_type' => 'fixed',
            'fixed_amount' => 10000,
        ]);
        $hra = PayrollSalaryRule::create([
            'name' => 'HRA',
            'code' => 'HRA',
            'sequence' => 20,
            'active' => true,
            'appears_on_payslip' => true,
            'show_in_ytd' => true,
            'show_in_ctc' => false,
            'condition_based_on' => 'Always True',
            'amount_type' => 'Percentage',
            'component_type' => 'earning',
            'calculation_type' => 'percentage',
            'percentage' => 50,
            'base_rule_code' => 'BASIC',
        ]);

        $senior = PayrollSalaryStructure::create(['name' => 'Senior Structure', 'reference' => 'SENIOR', 'salary_rules_count' => 0]);
        PayrollSalaryStructureRule::create(['payroll_salary_structure_id' => $senior->id, 'payroll_salary_rule_id' => $basic->id, 'calculation_type' => 'fixed', 'fixed_amount' => 30000, 'sequence' => 10, 'active' => true]);
        PayrollSalaryStructureRule::create(['payroll_salary_structure_id' => $senior->id, 'payroll_salary_rule_id' => $hra->id, 'calculation_type' => 'percentage', 'percentage' => 40, 'base_rule_code' => 'BASIC', 'sequence' => 20, 'active' => true]);
        $senior->refreshRulesCount();

        $employee = Employee::create([
            'first_name' => 'Contract',
            'last_name' => 'Employee',
            'email' => 'contract.employee@example.test',
            'additional_info' => ['salary_structure_reference' => 'MISSING'],
        ]);
        PayrollContract::create([
            'employee_id' => $employee->id,
            'contract_name' => 'Contract Employee - FY 2025-26',
            'start_date' => '2025-04-01',
            'end_date' => '2026-03-31',
            'salary_structure' => 'SENIOR',
            'state' => 'running',
        ]);

        $payslip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'CONTRACT-SLIP',
            'name' => 'Contract driven salary slip',
            'date_from' => '2026-02-01',
            'date_to' => '2026-02-28',
            'status' => 'computed',
        ]);

        app(PayslipSnapshotService::class)->persist($payslip);
        $snapshot = $payslip->fresh()->calculation_snapshot;

        $this->assertEquals(42000.00, $snapshot['totals']['gross_earnings']);
        $this->assertSame('BASIC SALARY', $snapshot['earnings'][0]['name']);
        $this->assertEquals(30000.00, $snapshot['earnings'][0]['amount']);
        $this->assertSame('HRA', $snapshot['earnings'][1]['name']);
        $this->assertEquals(12000.00, $snapshot['earnings'][1]['amount']);
    }

    public function test_payslip_header_uses_employee_company_name_and_address(): void
    {
        $company = Company::create([
            'name' => 'Concept Global Payroll LLP',
            'address' => 'Payroll Tower, Kolkata',
            'city' => 'Kolkata',
            'country' => 'India',
        ]);
        $employee = Employee::create([
            'first_name' => 'Company',
            'last_name' => 'Header',
            'email' => 'company-header@example.test',
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'is_active' => true,
        ]);
        $payslip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'COMPANY-SLIP',
            'name' => 'Company header salary slip',
            'date_from' => '2026-02-01',
            'date_to' => '2026-02-28',
            'status' => 'computed',
        ]);

        app(PayslipSnapshotService::class)->persist($payslip);
        $snapshot = $payslip->fresh()->calculation_snapshot;

        $this->assertSame('Concept Global Payroll LLP', $snapshot['company']['name']);
        $this->assertSame('Payroll Tower, Kolkata', $snapshot['company']['address']);
    }

    public function test_salary_paid_summary_uses_last_available_paid_months(): void
    {
        $employee = Employee::create([
            'first_name' => 'Rolling',
            'last_name' => 'Employee',
            'email' => 'rolling.employee@example.test',
            'additional_info' => [
                'payroll_earnings' => [
                    ['name' => 'BASIC SALARY', 'amount' => 13750],
                    ['name' => 'HRA', 'amount' => 6875],
                    ['name' => 'SPECIAL ALLOWANCE', 'amount' => 5075],
                ],
                'payroll_deductions' => [
                    ['name' => 'PF', 'amount' => 1800],
                    ['name' => 'PT', 'amount' => 150],
                ],
            ],
        ]);

        PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'OLD-SLIP',
            'name' => 'Old salary slip',
            'date_from' => '2025-12-01',
            'date_to' => '2025-12-31',
            'status' => 'done',
            'calculation_snapshot' => [
                'earnings' => [['name' => 'BASIC SALARY', 'amount' => 10000], ['name' => 'HRA', 'amount' => 5000]],
                'deductions' => [['name' => 'PF', 'amount' => 1200]],
            ],
        ]);

        PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'TOO-OLD-SLIP',
            'name' => 'Too old salary slip',
            'date_from' => '2024-12-01',
            'date_to' => '2024-12-31',
            'status' => 'done',
            'calculation_snapshot' => [
                'earnings' => [['name' => 'BASIC SALARY', 'amount' => 99999]],
                'deductions' => [['name' => 'PF', 'amount' => 99999]],
            ],
        ]);

        $payslip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'ROLLING-SLIP',
            'name' => 'Rolling salary slip',
            'date_from' => '2026-02-01',
            'date_to' => '2026-02-28',
            'status' => 'computed',
        ]);

        app(PayslipSnapshotService::class)->persist($payslip);
        $snapshot = $payslip->fresh()->calculation_snapshot;

        $this->assertSame('Salary Paid From Dec/2025 To Feb/2026', $snapshot['period']['fy_heading']);
        $this->assertEquals(40700.00, $snapshot['ytd_totals']['gross_earnings']);
        $this->assertEquals(3150.00, $snapshot['ytd_totals']['gross_deductions']);
        $this->assertEquals(37550.00, $snapshot['ytd_totals']['net_pay']);
        $this->assertEquals(23750.00, $snapshot['ytd_earnings'][0]['amount']);
        $this->assertEquals(11875.00, $snapshot['ytd_earnings'][1]['amount']);
    }

    public function test_payslip_leave_summary_uses_employee_entitlement_and_approved_paid_leaves(): void
    {
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);

        $employee = Employee::create([
            'first_name' => 'Payslip',
            'last_name' => 'Leave',
            'email' => 'payslip.leave@example.test',
            'is_active' => true,
            'additional_info' => ['annual_leave_days' => 7],
        ]);
        $leaveType = LeaveType::create(['name' => 'Medical', 'is_paid' => true]);
        $unpaidType = LeaveType::create(['name' => 'Bereavement', 'is_paid' => false]);

        LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'from_date' => '2026-07-08',
            'to_date' => '2026-07-09',
            'duration_days' => 2,
            'duration_hours' => 16,
            'remaining_legal_leaves' => 5,
            'status' => 'approved',
        ]);
        LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'from_date' => '2026-08-12',
            'to_date' => '2026-08-13',
            'duration_days' => 2,
            'duration_hours' => 16,
            'remaining_legal_leaves' => 3,
            'status' => 'approved',
        ]);
        LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $unpaidType->id,
            'from_date' => '2026-08-14',
            'to_date' => '2026-08-14',
            'duration_days' => 1,
            'duration_hours' => 8,
            'remaining_legal_leaves' => 3,
            'status' => 'approved',
        ]);

        $payslip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'LEAVE-SLIP',
            'name' => 'Leave salary slip',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'status' => 'computed',
        ]);

        app(PayslipSnapshotService::class)->persist($payslip);
        $leaveRow = $payslip->fresh()->calculation_snapshot['leave_rows'][0];

        $this->assertSame('PL', $leaveRow['type']);
        $this->assertEquals(7.00, $leaveRow['eligible']);
        $this->assertEquals(2.00, $leaveRow['previous_used']);
        $this->assertEquals(2.00, $leaveRow['availed']);
        $this->assertEquals(4.00, $leaveRow['total_availed']);
        $this->assertEquals(3.00, $leaveRow['closing_balance']);
    }

    public function test_employee_and_contract_basic_salary_drive_payslip_earnings_and_percentage_rules(): void
    {
        $basic = PayrollSalaryRule::create([
            'name' => 'Basic Salary',
            'code' => 'BASIC',
            'sequence' => 10,
            'active' => true,
            'appears_on_payslip' => true,
            'show_in_ytd' => true,
            'show_in_ctc' => false,
            'condition_based_on' => 'Always True',
            'amount_type' => 'Fixed Amount',
            'component_type' => 'earning',
            'calculation_type' => 'fixed',
            'fixed_amount' => 10000,
        ]);
        $hra = PayrollSalaryRule::create([
            'name' => 'HRA',
            'code' => 'HRA',
            'sequence' => 20,
            'active' => true,
            'appears_on_payslip' => true,
            'show_in_ytd' => true,
            'show_in_ctc' => false,
            'condition_based_on' => 'Always True',
            'amount_type' => 'Percentage',
            'component_type' => 'earning',
            'calculation_type' => 'percentage',
            'percentage' => 50,
            'base_rule_code' => 'BASIC',
        ]);

        $structure = PayrollSalaryStructure::create(['name' => 'Standard', 'reference' => 'STD-BASIC', 'salary_rules_count' => 0]);
        PayrollSalaryStructureRule::create(['payroll_salary_structure_id' => $structure->id, 'payroll_salary_rule_id' => $basic->id, 'calculation_type' => 'fixed', 'fixed_amount' => 10000, 'sequence' => 10, 'active' => true]);
        PayrollSalaryStructureRule::create(['payroll_salary_structure_id' => $structure->id, 'payroll_salary_rule_id' => $hra->id, 'calculation_type' => 'percentage', 'percentage' => 50, 'base_rule_code' => 'BASIC', 'sequence' => 20, 'active' => true]);
        $structure->refreshRulesCount();

        $employeeA = Employee::create([
            'first_name' => 'Alice',
            'last_name' => 'Basic',
            'email' => 'alice.basic@example.test',
            'is_active' => true,
            'additional_info' => [
                'salary_structure_reference' => 'STD-BASIC',
                'basic_salary' => 24000,
            ],
        ]);
        $employeeB = Employee::create([
            'first_name' => 'Bob',
            'last_name' => 'Override',
            'email' => 'bob.override@example.test',
            'is_active' => true,
            'additional_info' => [
                'basic_salary' => 20000,
            ],
        ]);

        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $this->actingAs($admin)->post(route('payroll.contracts.store'), [
            'employee_id' => $employeeB->id,
            'contract_name' => 'Bob Contract',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'salary_structure' => 'STD-BASIC',
            'basic_salary' => 30000,
            'state' => 'running',
        ])->assertRedirect();

        $batch = PayrollPayslipBatch::create([
            'name' => 'Basic Salary Batch',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'state' => 'draft',
        ]);

        $this->actingAs($admin)->post(route('payroll.batches.compute', $batch))->assertRedirect();

        $slipA = PayrollPayslip::where('payroll_payslip_batch_id', $batch->id)->where('employee_id', $employeeA->id)->firstOrFail();
        $this->assertSame('BASIC SALARY', $slipA->calculation_snapshot['earnings'][0]['name']);
        $this->assertEquals(24000.00, $slipA->calculation_snapshot['earnings'][0]['amount']);
        $this->assertSame('HRA', $slipA->calculation_snapshot['earnings'][1]['name']);
        $this->assertEquals(12000.00, $slipA->calculation_snapshot['earnings'][1]['amount']);
        $this->assertEquals(36000.00, (float) $slipA->gross_earnings);

        $slipB = PayrollPayslip::where('payroll_payslip_batch_id', $batch->id)->where('employee_id', $employeeB->id)->firstOrFail();
        $this->assertEquals(30000.00, $slipB->calculation_snapshot['earnings'][0]['amount']);
        $this->assertEquals(15000.00, $slipB->calculation_snapshot['earnings'][1]['amount']);
        $this->assertEquals(45000.00, (float) $slipB->gross_earnings);

        $rateA = app(LeaveBalanceService::class)->dailySalaryRate($employeeA);
        $this->assertEquals(36000.00, $rateA['monthly_gross']);
    }

    public function test_employee_basic_salary_appears_on_payslip_even_without_salary_rules(): void
    {
        $employee = Employee::create([
            'first_name' => 'Solo',
            'last_name' => 'Basic',
            'email' => 'solo.basic@example.test',
            'is_active' => true,
            'additional_info' => ['basic_salary' => 18500],
        ]);

        $payslip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'SOLO-BASIC-1',
            'name' => 'Solo Basic Slip',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'status' => 'computed',
        ]);

        app(PayslipSnapshotService::class)->persist($payslip);
        $payslip->refresh();

        $this->assertFalse($payslip->calculation_snapshot['meta']['configuration_missing']);
        $this->assertSame('BASIC SALARY', $payslip->calculation_snapshot['earnings'][0]['name']);
        $this->assertEquals(18500.00, $payslip->calculation_snapshot['earnings'][0]['amount']);
        $this->assertEquals(18500.00, (float) $payslip->gross_earnings);
        $this->assertEquals(18500.00, (float) $payslip->net_pay);
    }

    public function test_payslip_template_renders_top_logo_without_boundary_border(): void
    {
        $employee = Employee::create([
            'first_name' => 'Borderless',
            'last_name' => 'Logo',
            'email' => 'borderless.logo@example.test',
        ]);
        $payslip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'LOGO-NOBORDER-1',
            'name' => 'Logo Slip',
            'date_from' => '2026-02-01',
            'date_to' => '2026-02-28',
            'status' => 'computed',
        ]);

        app(PayslipSnapshotService::class)->persist($payslip);
        $payslip->refresh();

        $html = view('payroll.payslip-pdf', [
            'payslip' => $payslip,
            'slip' => $payslip->calculation_snapshot,
        ])->render();

        $this->assertDoesNotMatchRegularExpression('/\.logo\s*\{[^}]*border\s*:\s*1px/i', $html);
        $this->assertStringContainsString('border: 0;', $html);
    }
}
