<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeWorkInformation;
use App\Models\PayrollContract;
use App\Models\PayrollDeduction;
use App\Models\PayrollPayslip;
use App\Models\PayrollPayslipBatch;
use App\Models\PayrollReimbursement;
use App\Models\PayrollSalaryRule;
use App\Models\PayrollSalaryStructure;
use App\Models\PayrollSalaryStructureRule;
use App\Models\PayrollSetting;
use App\Models\User;
use App\Services\Payroll\PayslipSnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PayrollReimbursementAndDeductionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_can_submit_reimbursement_with_private_attachment_and_authorized_download(): void
    {
        Storage::fake('local');

        $managerUser = User::factory()->create(['access_level' => 'employee']);
        $manager = Employee::create([
            'user_id' => $managerUser->id,
            'first_name' => 'Senior',
            'last_name' => 'Manager',
            'email' => 'sr-mgr-rmb@example.test',
            'is_active' => true,
        ]);

        $employeeUser = User::factory()->create(['access_level' => 'employee']);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Claim',
            'last_name' => 'Owner',
            'email' => 'claim-owner@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'reporting_manager_id' => $manager->id,
            'is_active' => true,
        ]);

        $otherUser = User::factory()->create(['access_level' => 'employee']);
        Employee::create([
            'user_id' => $otherUser->id,
            'first_name' => 'Other',
            'last_name' => 'Peer',
            'email' => 'other-peer-rmb@example.test',
            'is_active' => true,
        ]);

        $hrUser = User::factory()->create([
            'access_level' => 'super_admin',
        ]);
        $legacyDelegatedUser = User::factory()->create([
            'access_level' => 'employee',
            'module_permissions' => ['payroll.approve'],
        ]);

        $this->actingAs($employeeUser);

        $file = UploadedFile::fake()->create('receipt.pdf', 120, 'application/pdf');
        $response = $this->post(route('payroll.reimbursements.store'), [
            'title' => 'Client Travel Cab',
            'category' => 'Travel',
            'expense_date' => '2026-08-10',
            'amount' => '1450.50',
            'description' => 'Airport cab receipt',
            'document' => $file,
            'action' => 'submit',
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect();
        $reimbursement = PayrollReimbursement::firstOrFail();
        $response->assertRedirect(route('payroll.reimbursements.show', $reimbursement));
        $this->assertSame($employee->id, $reimbursement->employee_id);
        $this->assertSame('submitted', $reimbursement->status);
        $this->assertNotNull($reimbursement->document_path);
        $this->assertStringStartsWith("reimbursements/{$employee->id}/", $reimbursement->document_path);
        Storage::disk('local')->assertExists($reimbursement->document_path);

        // Owner and admin can download; non-admin manager, legacy delegated user, and peer get 403
        $this->get(route('payroll.reimbursements.download', $reimbursement))->assertOk();
        $this->actingAs($managerUser)->get(route('payroll.reimbursements.download', $reimbursement))->assertForbidden();
        $this->actingAs($legacyDelegatedUser)->get(route('payroll.reimbursements.download', $reimbursement))->assertForbidden();
        $this->actingAs($otherUser)->get(route('payroll.reimbursements.download', $reimbursement))->assertForbidden();
        $this->actingAs($otherUser)->get(route('payroll.reimbursements.show', $reimbursement))->assertForbidden();
        $this->actingAs($hrUser)->get(route('payroll.reimbursements.download', $reimbursement))->assertOk();
    }

    public function test_reimbursement_upload_validates_mime_and_max_size(): void
    {
        Storage::fake('local');

        $user = User::factory()->create(['access_level' => 'employee']);
        Employee::create([
            'user_id' => $user->id,
            'first_name' => 'Invalid',
            'last_name' => 'Upload',
            'email' => 'invalid-upload@example.test',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        $this->post(route('payroll.reimbursements.store'), [
            'title' => 'Bad MIME',
            'category' => 'Other',
            'expense_date' => '2026-08-10',
            'amount' => 100,
            'document' => UploadedFile::fake()->create('script.exe', 10, 'application/octet-stream'),
        ])->assertSessionHasErrors('document');

        $this->post(route('payroll.reimbursements.store'), [
            'title' => 'Too Large',
            'category' => 'Other',
            'expense_date' => '2026-08-10',
            'amount' => 100,
            'document' => UploadedFile::fake()->create('huge.pdf', 11000, 'application/pdf'),
        ])->assertSessionHasErrors('document');
    }

    public function test_reporting_manager_and_hr_can_approve_refuse_and_mark_reimbursement_paid(): void
    {
        $managerUser = User::factory()->create(['access_level' => 'employee']);
        $manager = Employee::create([
            'user_id' => $managerUser->id,
            'first_name' => 'Approver',
            'last_name' => 'Manager',
            'email' => 'approver-mgr@example.test',
            'is_active' => true,
        ]);

        $employeeUser = User::factory()->create(['access_level' => 'employee']);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Report',
            'last_name' => 'Employee',
            'email' => 'report-emp@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'reporting_manager_id' => $manager->id,
            'is_active' => true,
        ]);

        $unrelatedUser = User::factory()->create(['access_level' => 'employee']);
        Employee::create([
            'user_id' => $unrelatedUser->id,
            'first_name' => 'Unrelated',
            'last_name' => 'Employee',
            'email' => 'unrelated-emp@example.test',
            'is_active' => true,
        ]);

        $hrUser = User::factory()->create(['access_level' => 'super_admin']);

        $first = PayrollReimbursement::create([
            'reimbursement_number' => 'RMB/0001',
            'employee_id' => $employee->id,
            'title' => 'Internet Bill',
            'category' => 'Internet',
            'expense_date' => '2026-08-05',
            'amount' => 999,
            'currency_code' => 'INR',
            'status' => 'submitted',
        ]);
        $second = PayrollReimbursement::create([
            'reimbursement_number' => 'RMB/0002',
            'employee_id' => $employee->id,
            'title' => 'Team Meal',
            'category' => 'Meals',
            'expense_date' => '2026-08-06',
            'amount' => 500,
            'currency_code' => 'INR',
            'status' => 'submitted',
        ]);

        // Employees (including non-admin reporting manager) cannot approve/refuse/mark-paid
        $this->actingAs($employeeUser)->post(route('payroll.reimbursements.approve', $first))->assertForbidden();
        $this->actingAs($unrelatedUser)->post(route('payroll.reimbursements.refuse', $second))->assertForbidden();
        $this->actingAs($managerUser)->post(route('payroll.reimbursements.approve', $first))->assertForbidden();
        $this->actingAs($managerUser)->post(route('payroll.reimbursements.refuse', $second))->assertForbidden();
        $this->actingAs($managerUser)->post(route('payroll.reimbursements.mark-paid', $first))->assertForbidden();

        // Admin approves first, refuses second, and marks first as paid
        $this->actingAs($hrUser)->post(route('payroll.reimbursements.approve', $first))
            ->assertSessionHas('status', 'Reimbursement approved.');
        $this->assertSame('approved', $first->fresh()->status);

        $this->actingAs($hrUser)->post(route('payroll.reimbursements.refuse', $second), [
            'refusal_reason' => 'Missing itemized bill',
        ])->assertSessionHas('status', 'Reimbursement refused.');
        $this->assertSame('refused', $second->fresh()->status);
        $this->assertSame('Missing itemized bill', $second->fresh()->refusal_reason);

        $this->actingAs($hrUser)->post(route('payroll.reimbursements.mark-paid', $first))
            ->assertSessionHas('status', 'Reimbursement marked as paid.');
        $this->assertSame('paid', $first->fresh()->status);
        $this->assertNotNull($first->fresh()->paid_at);
    }

    public function test_payroll_nav_and_sidebar_gating_for_employee_vs_admin(): void
    {
        $employeeUser = User::factory()->create(['access_level' => 'employee']);
        Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Plain',
            'last_name' => 'Staff',
            'email' => 'plain-staff@example.test',
            'is_active' => true,
        ]);

        $this->actingAs($employeeUser)
            ->get(route('payroll.reimbursements.index'))
            ->assertOk()
            ->assertSee('Reimbursement')
            ->assertSee('Loans / Advance against Salary')
            ->assertSee('Deductions')
            ->assertDontSee('Payslips Batches')
            ->assertDontSee('Salary Rules')
            ->assertDontSee('Contribution Registers')
            ->assertDontSee('Payroll Settings');

        $admin = User::factory()->create(['access_level' => 'super_admin']);

        $this->actingAs($admin)
            ->get(route('payroll.reimbursements.index'))
            ->assertOk()
            ->assertSee('Payslips Batches')
            ->assertSee('Salary Rules')
            ->assertSee('Reimbursement')
            ->assertSee('Loans / Advance against Salary')
            ->assertSee('Deductions');
    }

    public function test_loans_renamed_under_payroll_and_scoped_for_employee_self_service(): void
    {
        $employeeUser = User::factory()->create(['access_level' => 'employee']);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Loan',
            'last_name' => 'Self',
            'email' => 'loan-self@example.test',
            'is_active' => true,
        ]);

        $otherUser = User::factory()->create(['access_level' => 'employee']);
        $otherEmployee = Employee::create([
            'user_id' => $otherUser->id,
            'first_name' => 'Other',
            'last_name' => 'Borrower',
            'email' => 'other-borrower@example.test',
            'is_active' => true,
        ]);

        $otherLoan = EmployeeLoan::create([
            'loan_number' => 'LO/9001',
            'employee_id' => $otherEmployee->id,
            'request_date' => '2026-08-01',
            'loan_amount' => 5000,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-09-01',
            'currency_code' => 'INR',
            'status' => 'submitted',
            'total_amount' => 5000,
            'total_paid_amount' => 0,
            'balance_amount' => 5000,
        ]);

        $this->actingAs($employeeUser);

        $this->get(route('payroll.loans.index'))
            ->assertOk()
            ->assertSee('Loans / Advance against Salary')
            ->assertDontSee('LO/9001');

        // Employee creates own loan (even if spoofing another employee_id)
        $createResp = $this->post(route('loans.store'), [
            'employee_id' => $otherEmployee->id,
            'request_date' => '2026-08-05',
            'loan_amount' => 2000,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-09-01',
            'action' => 'submit',
        ]);

        $createResp->assertSessionHasNoErrors();
        $createResp->assertRedirect();
        $ownLoan = EmployeeLoan::where('employee_id', $employee->id)->firstOrFail();
        $createResp->assertRedirect(route('loans.show', $ownLoan));
        $this->get(route('loans.show', $ownLoan))->assertOk()->assertSee('Loans / Advance against Salary');

        // Cannot view other employee's loan or trigger HR-only loan actions
        $this->get(route('loans.show', $otherLoan))->assertForbidden();
        $this->post(route('loans.approve', $ownLoan), [
            'treasury_account' => 'Bank',
            'loan_account' => 'Loan',
            'journal' => 'Payroll',
        ])->assertForbidden();
        $this->post(route('loans.refuse', $ownLoan))->assertForbidden();
        $this->get(route('loans.repayments.index'))->assertForbidden();
        $this->get(route('loans.configuration.edit'))->assertForbidden();
    }

    public function test_deductions_visibility_manual_recording_waive_and_payslip_batch_lifecycle(): void
    {
        PayrollSetting::create([
            'default_currency_code' => 'INR',
            'default_working_days_per_month' => 26,
            'default_working_hours_per_day' => 8,
        ]);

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
            'fixed_amount' => 26000,
        ]);
        $structure = PayrollSalaryStructure::create(['name' => 'Standard', 'reference' => 'STD-DED', 'salary_rules_count' => 1]);
        PayrollSalaryStructureRule::create([
            'payroll_salary_structure_id' => $structure->id,
            'payroll_salary_rule_id' => $basic->id,
            'calculation_type' => 'fixed',
            'fixed_amount' => 26000,
            'sequence' => 10,
            'active' => true,
        ]);

        $employeeUser = User::factory()->create(['access_level' => 'employee']);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Deduction',
            'last_name' => 'Target',
            'email' => 'deduction-target@example.test',
            'is_active' => true,
        ]);
        PayrollContract::create([
            'employee_id' => $employee->id,
            'contract_name' => 'Standard Contract',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'salary_structure' => 'STD-DED',
            'state' => 'running',
        ]);

        $otherEmployee = Employee::create([
            'first_name' => 'Hidden',
            'last_name' => 'Peer',
            'email' => 'hidden-peer-ded@example.test',
            'is_active' => true,
        ]);

        $hrUser = User::factory()->create(['access_level' => 'super_admin']);

        // Non-HR employee cannot store or waive deductions
        $this->actingAs($employeeUser)->post(route('payroll.deductions.store'), [
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-12',
            'salary_debit_days' => 1,
            'source_type' => 'manual',
            'reason' => 'Unauthorized',
        ])->assertForbidden();

        // HR records two deductions: one to keep pending, one to waive, plus one for another employee
        $this->actingAs($hrUser)->post(route('payroll.deductions.store'), [
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-12',
            'salary_debit_days' => 1,
            'source_type' => 'leave_exhaustion',
            'reason' => 'August leave exhaustion debit',
        ])->assertRedirect(route('payroll.deductions.index'));

        $this->actingAs($hrUser)->post(route('payroll.deductions.store'), [
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-15',
            'salary_debit_days' => 1,
            'source_type' => 'manual',
            'reason' => 'Waived penalty',
        ])->assertRedirect(route('payroll.deductions.index'));

        $this->actingAs($hrUser)->post(route('payroll.deductions.store'), [
            'employee_id' => $otherEmployee->id,
            'deduction_date' => '2026-08-16',
            'salary_debit_days' => 1,
            'source_type' => 'manual',
            'reason' => 'Other peer confidential debit',
        ])->assertRedirect(route('payroll.deductions.index'));

        $kept = PayrollDeduction::where('reason', 'August leave exhaustion debit')->firstOrFail();
        $waived = PayrollDeduction::where('reason', 'Waived penalty')->firstOrFail();

        $this->assertEquals(1000.00, (float) $kept->daily_rate);
        $this->assertEquals(1000.00, (float) $kept->amount);
        $this->assertSame('pending', $kept->status);

        $this->actingAs($hrUser)->post(route('payroll.deductions.waive', $waived))
            ->assertSessionHas('status', 'Payroll deduction waived.');
        $this->assertSame('waived', $waived->fresh()->status);

        // Employee only sees own deductions
        $this->actingAs($employeeUser)
            ->get(route('payroll.deductions.index'))
            ->assertOk()
            ->assertSee('August leave exhaustion debit')
            ->assertDontSee('Other peer confidential debit');

        // Payslip batch computation links pending deduction and stays idempotent on recompute
        $batch = PayrollPayslipBatch::create([
            'name' => 'August 2026 Batch',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'state' => 'draft',
        ]);

        $this->actingAs($hrUser)->post(route('payroll.batches.compute', $batch))
            ->assertSessionHas('status', 'Payslips computed.');

        $payslip = PayrollPayslip::where('payroll_payslip_batch_id', $batch->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();

        $this->assertEquals($payslip->id, $kept->fresh()->payroll_payslip_id);
        $this->assertEquals(1000.00, (float) $payslip->total_deductions);
        $this->assertEquals(25000.00, (float) $payslip->net_pay);

        // Recomputing batch keeps the deduction linked and does not double-count
        $this->actingAs($hrUser)->post(route('payroll.batches.compute', $batch));
        $payslip->refresh();
        $this->assertEquals(1000.00, (float) $payslip->total_deductions);
        $this->assertEquals(25000.00, (float) $payslip->net_pay);

        // Approving batch transitions linked pending deductions to applied
        $this->actingAs($hrUser)->post(route('payroll.batches.approve', $batch))
            ->assertSessionHas('status', 'All payslips approved.');
        $this->assertSame('applied', $kept->fresh()->status);

        // Applied deduction cannot be waived
        $this->actingAs($hrUser)->post(route('payroll.deductions.waive', $kept))
            ->assertSessionHasErrors(['status' => 'Applied deductions cannot be waived.']);
        $this->assertSame('applied', $kept->fresh()->status);

        // Snapshot service directly preserves the applied deduction line
        $snapshot = app(PayslipSnapshotService::class)->build($payslip->fresh());
        $this->assertEquals(1000.00, $snapshot['totals']['total_deductions']);
    }

    public function test_reimbursement_placeholder_number_fits_varchar_40_limit_for_mysql_strict_mode(): void
    {
        Storage::fake('local');

        $employeeUser = User::factory()->create(['access_level' => 'employee']);
        Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Strict',
            'last_name' => 'Mysql',
            'email' => 'strict-mysql@example.test',
            'is_active' => true,
        ]);

        $capturedCreatingNumbers = [];
        PayrollReimbursement::creating(function (PayrollReimbursement $model) use (&$capturedCreatingNumbers): void {
            $capturedCreatingNumbers[] = (string) $model->reimbursement_number;
        });

        try {
            $response = $this->actingAs($employeeUser)->post(route('payroll.reimbursements.store'), [
                'title' => 'Headphone purchase',
                'category' => 'Other',
                'expense_date' => '2026-12-14',
                'amount' => 399,
                'currency_code' => 'INR',
                'document' => UploadedFile::fake()->create('receipt.pdf', 48, 'application/pdf'),
            ]);

            $response->assertSessionHasNoErrors();
            $response->assertRedirect();
            $this->assertNotEmpty($capturedCreatingNumbers);
            $this->assertLessThanOrEqual(40, strlen($capturedCreatingNumbers[0]));
        } finally {
            PayrollReimbursement::flushEventListeners();
        }
    }
}
