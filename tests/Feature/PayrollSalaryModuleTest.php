<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollPayslip;
use App\Models\PayrollPayslipBatch;
use App\Models\PayrollSalaryRule;
use App\Models\User;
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
        $this->assertSame('Salary Paid From Apr/2025 To Feb/2026', $snapshot['period']['fy_heading']);
        $this->assertSame(28, $snapshot['attendance']['Total Paid Days']);
        $this->assertSame(1, $snapshot['attendance']['Paid Leaves']);
        $this->assertEquals(25700.00, $snapshot['totals']['gross_earnings']);
        $this->assertEquals(1950.00, $snapshot['totals']['total_deductions']);
        $this->assertEquals(23750.00, $snapshot['totals']['net_pay']);
        $this->assertEquals(27500.00, $snapshot['totals']['total_ctc']);
        $this->assertEquals(287700.00, $snapshot['ytd_totals']['gross_earnings']);
        $this->assertEquals(21450.00, $snapshot['ytd_totals']['gross_deductions']);
        $this->assertEquals(266250.00, $snapshot['ytd_totals']['net_pay']);
        $this->assertSame('Two Lakh Sixty Six Thousand Two Hundred Fifty Only', $snapshot['ytd_totals']['net_pay_words']);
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
        $this->assertStringContainsString('Salary Paid From Apr/2025 To Feb/2026', $html);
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
}





