<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanInstallment;
use App\Models\EmployeeWorkInformation;
use App\Models\LoanSetting;
use App\Models\PayrollDeduction;
use App\Models\PayrollPayslip;
use App\Models\PayrollPayslipBatch;
use App\Models\PayrollReimbursement;
use App\Models\PayrollSalaryRule;
use App\Models\PayrollSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollPayslipRegressionChallengeTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $role): User
    {
        return match ($role) {
            'super_admin', 'payroll.view', 'payroll.manage', 'payroll.approve' => User::factory()->create(['access_level' => 'super_admin']),
            'employee' => User::factory()->create(['access_level' => 'employee']),
            default => User::factory()->create([
                'access_level' => 'employee',
                'module_permissions' => [$role],
            ]),
        };
    }

    private function createEmployee(
        string $firstName = 'Test',
        string $lastName = 'Employee',
        ?User $user = null,
        array $additionalInfo = [],
        bool $isActive = true,
    ): Employee {
        $slug = strtolower($firstName.'.'.$lastName.'.'.uniqid());

        return Employee::create([
            'user_id' => $user?->id,
            'badge_id' => 'EMP-'.strtoupper(substr(md5($slug), 0, 6)),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $slug.'@example.test',
            'is_active' => $isActive,
            'additional_info' => $additionalInfo ?: null,
        ]);
    }

    private function seedSettings(bool $withLoanSetting = false, bool $includeTimesheet = false): void
    {
        PayrollSetting::create([
            'default_currency_code' => 'INR',
            'include_attendance_in_payroll' => false,
            'include_leave_in_payroll' => false,
            'include_timesheet_in_payroll' => $includeTimesheet,
            'default_working_days_per_month' => 26,
            'default_working_hours_per_day' => 8,
        ]);

        if ($withLoanSetting) {
            LoanSetting::create([
                'default_currency_code' => 'INR',
                'default_payment_method' => 'salary_deduction',
            ]);
        }
    }

    public function test_form_edge_cases_clearing_all_rows_mixed_case_gross_earning_and_invalid_inputs(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $this->seedSettings();

        $employee = $this->createEmployee('Form', 'Probe', null, ['basic_salary' => 25000]);
        $otherSlip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'EXISTING-REF',
            'name' => 'Existing Slip',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'status' => 'draft',
        ]);

        $slip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'EDIT-TARGET',
            'name' => 'Target Slip',
            'date_from' => '2026-02-01',
            'date_to' => '2026-02-28',
            'status' => 'draft',
        ]);

        // Compute first so snapshot has earnings/deductions/employer_contributions
        $this->actingAs($manager)->post(route('payroll.payslips.compute', $slip))->assertRedirect();
        $slip->refresh();
        $this->assertEquals(25000.00, (float) $slip->gross_earnings);

        // Blank/whitespace reference on update is rejected
        $this->actingAs($manager)
            ->put(route('payroll.payslips.update', $slip), [
                'reference' => '   ',
                'name' => 'Valid Name',
                'date_from' => '2026-02-01',
                'date_to' => '2026-02-28',
            ])
            ->assertSessionHasErrors('reference');

        // Duplicate reference on update is rejected
        $this->actingAs($manager)
            ->put(route('payroll.payslips.update', $slip), [
                'reference' => 'EXISTING-REF',
                'name' => 'Valid Name',
                'date_from' => '2026-02-01',
                'date_to' => '2026-02-28',
            ])
            ->assertSessionHasErrors('reference');

        // Submitting form with components_submitted=1, blank trailing rows, mixed-case Gross Earning,
        // and cleared deductions (omitted key) clears deductions and strips mixed-case Gross Earning
        $this->actingAs($manager)
            ->put(route('payroll.payslips.update', $slip), [
                'reference' => 'EDIT-TARGET',
                'name' => 'Cleared Rows Slip',
                'date_from' => '2026-02-01',
                'date_to' => '2026-02-28',
                'components_submitted' => '1',
                'earnings' => [
                    ['name' => 'BASIC', 'amount' => '10000'],
                    ['name' => '   ', 'amount' => ''],
                ],
                'employer_contributions' => [
                    ['name' => '  Gross Earning ', 'amount' => '88888'],
                    ['name' => 'EPF', 'amount' => '1200'],
                ],
                'action' => 'save',
            ])
            ->assertRedirect(route('payroll.payslips.show', $slip))
            ->assertSessionHasNoErrors();

        $slip->refresh();
        $this->assertEquals(10000.00, (float) $slip->gross_earnings);
        $this->assertEquals(0.00, (float) $slip->total_deductions);
        $this->assertEquals(10000.00, (float) $slip->net_pay);
        $this->assertEquals(1200.00, (float) $slip->employer_contribution);
        $this->assertEquals(11200.00, (float) $slip->total_ctc);
        $this->assertCount(1, $slip->calculation_snapshot['earnings']);
        $this->assertSame([], $slip->calculation_snapshot['deductions']);
        $this->assertCount(2, $slip->calculation_snapshot['employer_contributions']);
        $this->assertSame('GROSS EARNING', $slip->calculation_snapshot['employer_contributions'][0]['name']);
        $this->assertEquals(10000.00, $slip->calculation_snapshot['employer_contributions'][0]['amount']);

        // Clearing ALL component rows (earnings, deductions, employer_contributions all omitted with components_submitted=1)
        $this->actingAs($manager)
            ->put(route('payroll.payslips.update', $slip), [
                'reference' => 'EDIT-TARGET',
                'name' => 'All Cleared Slip',
                'date_from' => '2026-02-01',
                'date_to' => '2026-02-28',
                'components_submitted' => '1',
                'action' => 'save',
            ])
            ->assertRedirect(route('payroll.payslips.show', $slip))
            ->assertSessionHasNoErrors();

        $slip->refresh();
        $this->assertEquals(0.00, (float) $slip->gross_earnings);
        $this->assertEquals(0.00, (float) $slip->total_deductions);
        $this->assertEquals(0.00, (float) $slip->net_pay);
        $this->assertEquals(0.00, (float) $slip->employer_contribution);

        // Negative net pay (deductions > earnings) renders Words & PDF cleanly
        $this->actingAs($manager)
            ->put(route('payroll.payslips.update', $slip), [
                'reference' => 'EDIT-TARGET',
                'name' => 'Negative Net Slip',
                'date_from' => '2026-02-01',
                'date_to' => '2026-02-28',
                'components_submitted' => '1',
                'earnings' => [['name' => 'BASIC', 'amount' => '1000']],
                'deductions' => [['name' => 'ADVANCE', 'amount' => '1500']],
                'action' => 'save',
            ])
            ->assertSessionHasNoErrors();

        $slip->refresh();
        $this->assertEquals(-500.00, (float) $slip->net_pay);
        $this->assertSame('Minus Five Hundred Only', $slip->calculation_snapshot['totals']['net_pay_words']);
        $this->actingAs($manager)->get(route('payroll.payslips.show', $slip))->assertOk();
        $this->actingAs($manager)->get(route('payroll.payslips.download', $slip))->assertOk();

        // Bulk delete validation on non-existent IDs, empty array, and duplicate valid IDs
        $this->actingAs($manager)->post(route('payroll.payslips.bulk-delete'), [])->assertSessionHasErrors('payslip_ids');
        $this->actingAs($manager)->post(route('payroll.payslips.bulk-delete'), ['payslip_ids' => [999999]])->assertSessionHasErrors('payslip_ids.0');
        $this->actingAs($manager)
            ->from(route('payroll.payslips.index'))
            ->post(route('payroll.payslips.bulk-delete'), ['payslip_ids' => [$otherSlip->id, $otherSlip->id]])
            ->assertRedirect(route('payroll.payslips.index'))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('payroll_payslips', ['id' => $otherSlip->id]);
    }

    public function test_removing_reimbursements_and_loan_recovery_prevents_settlement_on_close(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $approver = $this->createUserWithRole('payroll.approve');
        $this->seedSettings(withLoanSetting: true);

        PayrollSalaryRule::create([
            'name' => 'Basic Salary',
            'code' => 'BASIC',
            'sequence' => 10,
            'active' => true,
            'appears_on_payslip' => true,
            'condition_based_on' => 'Always True',
            'component_type' => 'earning',
            'calculation_type' => 'fixed',
            'fixed_amount' => 20000,
        ]);

        $employee = $this->createEmployee('Side', 'Effect');
        $reimbursement = PayrollReimbursement::create([
            'reimbursement_number' => 'RMB-REM-1',
            'employee_id' => $employee->id,
            'title' => 'Meals',
            'category' => 'Meals',
            'expense_date' => '2026-09-10',
            'amount' => 1000,
            'currency_code' => 'INR',
            'status' => 'approved',
        ]);
        $loan = EmployeeLoan::create([
            'loan_number' => 'LN-REM-1',
            'employee_id' => $employee->id,
            'request_date' => '2026-08-01',
            'loan_amount' => 2000,
            'number_of_installments' => 1,
            'payment_start_date' => '2026-09-01',
            'currency_code' => 'INR',
            'status' => 'approved',
            'total_amount' => 2000,
            'total_paid_amount' => 0,
            'balance_amount' => 2000,
        ]);
        $installment = EmployeeLoanInstallment::create([
            'employee_loan_id' => $loan->id,
            'installment_no' => 1,
            'payment_date' => '2026-09-05',
            'amount' => 2000,
            'paid_amount' => 0,
            'remaining_amount' => 2000,
            'status' => 'pending',
        ]);

        $payslip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'SIDE-EFF-1',
            'name' => 'Side Effect Slip',
            'date_from' => '2026-09-01',
            'date_to' => '2026-09-30',
            'status' => 'draft',
        ]);

        $this->actingAs($manager)->post(route('payroll.payslips.compute', $payslip))->assertRedirect();
        $payslip->refresh();
        $this->assertNotEmpty($payslip->calculation_snapshot['integrated']['reimbursement_ids']);
        $this->assertNotEmpty($payslip->calculation_snapshot['integrated']['loan_installment_ids']);

        // Remove REIMBURSEMENTS and LOAN RECOVERY via manual edit
        $this->actingAs($manager)
            ->put(route('payroll.payslips.update', $payslip), [
                'reference' => 'SIDE-EFF-1',
                'name' => 'Side Effect Slip',
                'date_from' => '2026-09-01',
                'date_to' => '2026-09-30',
                'components_submitted' => '1',
                'earnings' => [['name' => 'Basic Salary', 'amount' => '20000']],
                'deductions' => [],
                'action' => 'save',
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($approver)->post(route('payroll.payslips.approve', $payslip))->assertRedirect();
        $this->actingAs($approver)->post(route('payroll.payslips.close', $payslip))->assertRedirect();

        $this->assertSame('done', $payslip->fresh()->status);
        $this->assertSame('approved', $reimbursement->fresh()->status);
        $this->assertNull($reimbursement->fresh()->paid_at);
        $this->assertSame('pending', $installment->fresh()->status);
        $this->assertEquals(2000.00, (float) $loan->fresh()->balance_amount);
    }

    public function test_manual_date_change_unlinks_out_of_range_pending_deduction_and_batch_delete_guards_work(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $this->seedSettings();

        $employee = $this->createEmployee('Batch', 'Guard');
        $batch = PayrollPayslipBatch::create([
            'name' => 'Guard Batch',
            'date_from' => '2026-08-01',
            'date_to' => '2026-09-30',
            'state' => 'computed',
        ]);

        $slip1 = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $batch->id,
            'employee_id' => $employee->id,
            'reference' => 'GUARD-1',
            'name' => 'Guard 1',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'status' => 'computed',
        ]);

        $deduction = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-15',
            'billing_month' => '2026-08',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 500,
            'amount' => 500,
            'currency_code' => 'INR',
            'status' => 'pending',
            'payroll_payslip_id' => $slip1->id,
        ]);

        // Move dates without recompute so August deduction falls outside [2026-09-01, 2026-09-30]
        $this->actingAs($manager)
            ->put(route('payroll.payslips.update', $slip1), [
                'reference' => 'GUARD-1',
                'name' => 'Guard 1 Moved',
                'date_from' => '2026-09-01',
                'date_to' => '2026-09-30',
                'action' => 'save',
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull($deduction->fresh()->payroll_payslip_id);

        // If a batch child payslip has an applied deduction, deleting the batch must be blocked
        $appliedDeduction = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-09-10',
            'billing_month' => '2026-09',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 400,
            'amount' => 400,
            'currency_code' => 'INR',
            'status' => 'applied',
            'payroll_payslip_id' => $slip1->id,
        ]);

        $this->actingAs($manager)
            ->from(route('payroll.batches.show', $batch))
            ->delete(route('payroll.batches.destroy', $batch))
            ->assertSessionHasErrors('batch');

        $this->assertDatabaseHas('payroll_payslip_batches', ['id' => $batch->id]);
        $this->assertDatabaseHas('payroll_payslips', ['id' => $slip1->id]);

        // Clean up applied deduction to test bulk-delete from batch-show
        $appliedDeduction->update(['status' => 'pending']);

        $this->actingAs($manager)
            ->from(route('payroll.batches.show', $batch))
            ->post(route('payroll.payslips.bulk-delete'), [
                'payslip_ids' => [$slip1->id],
            ])
            ->assertRedirect(route('payroll.batches.show', $batch))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('payroll_payslips', ['id' => $slip1->id]);
        $this->assertNull($appliedDeduction->fresh()->payroll_payslip_id);
    }

    public function test_batch_lifecycle_preserves_already_approved_or_done_child_payslips_and_rejects_draft_child_on_approve(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $approver = $this->createUserWithRole('payroll.approve');
        $this->seedSettings(withLoanSetting: true);

        PayrollSalaryRule::create([
            'name' => 'Basic',
            'code' => 'BASIC',
            'sequence' => 10,
            'active' => true,
            'appears_on_payslip' => true,
            'condition_based_on' => 'Always True',
            'component_type' => 'earning',
            'calculation_type' => 'fixed',
            'fixed_amount' => 15000,
        ]);

        $empDone = $this->createEmployee('Already', 'Done');
        $empComputed = $this->createEmployee('Needs', 'Approval');

        $batch = PayrollPayslipBatch::create([
            'name' => 'Mixed Lifecycle Batch',
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-31',
            'state' => 'draft',
        ]);

        $doneSlip = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $batch->id,
            'employee_id' => $empDone->id,
            'reference' => 'MIX-DONE',
            'name' => 'Already Done Slip',
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-31',
            'status' => 'done',
            'gross_earnings' => 9999,
            'net_pay' => 9999,
        ]);

        $draftSlip = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $batch->id,
            'employee_id' => $empComputed->id,
            'reference' => 'MIX-COMP',
            'name' => 'Draft Child Slip',
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-31',
            'status' => 'draft',
        ]);

        // computeBatch must not overwrite or downgrade the already-done child slip
        $this->actingAs($manager)->post(route('payroll.batches.compute', $batch))->assertRedirect();
        $this->assertSame('done', $doneSlip->fresh()->status);
        $this->assertEquals(9999.00, (float) $doneSlip->fresh()->net_pay);
        $this->assertSame('computed', $draftSlip->fresh()->status);

        // Add another draft child slip to a computed batch; approveBatch must reject
        $empDraft = $this->createEmployee('Late', 'Draft');
        $extraDraft = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $batch->id,
            'employee_id' => $empDraft->id,
            'reference' => 'MIX-DRAFT',
            'name' => 'Extra Draft Slip',
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-31',
            'status' => 'draft',
        ]);

        $this->actingAs($approver)
            ->post(route('payroll.batches.approve', $batch))
            ->assertSessionHasErrors('batch');
        $this->assertSame('computed', $batch->fresh()->state);

        // Compute the extra draft slip, then approve & close batch
        $this->actingAs($manager)->post(route('payroll.payslips.compute', $extraDraft))->assertRedirect();
        $this->actingAs($approver)->post(route('payroll.batches.approve', $batch))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('done', $doneSlip->fresh()->status);
        $this->assertSame('approved', $draftSlip->fresh()->status);
        $this->assertSame('approved', $extraDraft->fresh()->status);

        // Cannot close batch if a child is manually still computed/draft; after all approved, closeBatch skips done child
        $this->actingAs($approver)->post(route('payroll.batches.close', $batch))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('closed', $batch->fresh()->state);
        $this->assertSame('done', $draftSlip->fresh()->status);
        $this->assertSame('done', $extraDraft->fresh()->status);
    }

    public function test_views_render_cleanly_including_timesheet_hours_and_employee_portal(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $empUser = $this->createUserWithRole('employee');
        $this->seedSettings(includeTimesheet: true);

        $employee = $this->createEmployee('Portal', 'Viewer', $empUser, ['basic_salary' => 12000]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'is_active' => true,
        ]);

        $slip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'VIEW-CHK-1',
            'name' => 'View Check Slip',
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
            'status' => 'draft',
            'notes' => 'Render check note',
        ]);

        $this->actingAs($manager)->get(route('payroll.payslips.index'))->assertOk();
        $this->actingAs($manager)->get(route('payroll.payslips.create'))->assertOk();
        $this->actingAs($manager)->get(route('payroll.payslips.show', $slip))->assertOk()->assertSee('Timesheet Hours');
        $this->actingAs($manager)->get(route('payroll.payslips.edit', $slip))->assertOk()->assertSee('Timesheet Hours');

        $this->actingAs($manager)->post(route('payroll.payslips.compute', $slip))->assertRedirect();
        $approver = $this->createUserWithRole('payroll.approve');
        $this->actingAs($approver)->post(route('payroll.payslips.approve', $slip))->assertRedirect();

        $this->actingAs($empUser)
            ->get(route('employee.payslips.show', $slip))
            ->assertOk()
            ->assertSee('Timesheet Hours')
            ->assertSee('Render check note');
    }

    public function test_probe_draft_payslip_manual_edit_links_pending_deduction_before_approval(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $approver = $this->createUserWithRole('payroll.approve');
        $this->seedSettings();

        $employee = $this->createEmployee('Draft', 'DeductionProbe', null, ['basic_salary' => 20000]);
        $deduction = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-10',
            'billing_month' => '2026-08',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 1000,
            'amount' => 1000,
            'currency_code' => 'INR',
            'status' => 'pending',
        ]);

        $payslip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'DRAFT-DED-1',
            'name' => 'Draft Deduction Probe',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'status' => 'draft',
        ]);

        // Metadata-only PUT on draft payslip initializes snapshot (which deducts the 1000 pending deduction)
        // and transitions status -> computed.
        $this->actingAs($manager)
            ->put(route('payroll.payslips.update', $payslip), [
                'reference' => 'DRAFT-DED-1',
                'name' => 'Draft Deduction Probe Updated',
                'date_from' => '2026-08-01',
                'date_to' => '2026-08-31',
                'notes' => 'Metadata edit on draft',
                'action' => 'save',
            ])
            ->assertSessionHasNoErrors();

        $payslip->refresh();
        $this->assertSame('computed', $payslip->status);
        $this->assertEquals(1000.00, (float) $payslip->total_deductions);
        $this->assertEquals(19000.00, (float) $payslip->net_pay);

        // Approve the payslip; since the 1000 deduction was included in net_pay, it must become linked & applied!
        $this->actingAs($approver)->post(route('payroll.payslips.approve', $payslip))->assertRedirect();

        $deduction->refresh();
        $this->assertSame($payslip->id, $deduction->payroll_payslip_id);
        $this->assertSame('applied', $deduction->status);
    }

    public function test_probe_removing_salary_debit_deduction_in_edit_unlinks_pending_deduction(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $approver = $this->createUserWithRole('payroll.approve');
        $this->seedSettings();

        $employee = $this->createEmployee('Remove', 'DeductionProbe', null, ['basic_salary' => 20000]);
        $deduction = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-10',
            'billing_month' => '2026-08',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 1000,
            'amount' => 1000,
            'currency_code' => 'INR',
            'status' => 'pending',
        ]);

        $payslip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'REM-DED-1',
            'name' => 'Remove Deduction Probe',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'status' => 'draft',
        ]);

        $this->actingAs($manager)->post(route('payroll.payslips.compute', $payslip))->assertRedirect();
        $this->assertSame($payslip->id, $deduction->fresh()->payroll_payslip_id);

        // Manager removes LEAVE EXHAUSTION / SALARY DEBIT row during manual edit
        $this->actingAs($manager)
            ->put(route('payroll.payslips.update', $payslip), [
                'reference' => 'REM-DED-1',
                'name' => 'Remove Deduction Probe',
                'date_from' => '2026-08-01',
                'date_to' => '2026-08-31',
                'components_submitted' => '1',
                'earnings' => [['name' => 'Basic', 'amount' => '20000']],
                'deductions' => [],
                'action' => 'save',
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($approver)->post(route('payroll.payslips.approve', $payslip))->assertRedirect();

        $deduction->refresh();
        $this->assertNull($deduction->payroll_payslip_id);
        $this->assertSame('pending', $deduction->status);
    }

    public function test_probe_compute_batch_persists_snapshot_for_existing_inactive_employee_draft_payslip(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $this->seedSettings();

        $inactiveEmployee = $this->createEmployee('Inactive', 'Member', null, ['basic_salary' => 22000], isActive: false);
        $batch = PayrollPayslipBatch::create([
            'name' => 'Inactive Child Batch',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'state' => 'draft',
        ]);

        // Manager attaches a draft payslip for inactiveEmployee to the draft batch
        $this->actingAs($manager)
            ->post(route('payroll.payslips.store'), [
                'employee_id' => $inactiveEmployee->id,
                'payroll_payslip_batch_id' => $batch->id,
                'date_from' => '2026-08-01',
                'date_to' => '2026-08-31',
                'action' => 'draft',
            ])
            ->assertSessionHasNoErrors();

        $childSlip = PayrollPayslip::where('payroll_payslip_batch_id', $batch->id)->firstOrFail();
        $this->assertSame('draft', $childSlip->status);

        // Now manager clicks Compute Payslips on the batch
        $this->actingAs($manager)->post(route('payroll.batches.compute', $batch))->assertRedirect();

        $childSlip->refresh();
        $this->assertSame('computed', $childSlip->status);
        $this->assertNotNull($childSlip->calculation_snapshot);
        $this->assertEquals(22000.00, (float) $childSlip->gross_earnings);
    }

    public function test_update_batch_rejects_duplicate_child_period_and_batches_index_gates_locked_children(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $approver = $this->createUserWithRole('payroll.approve');
        $this->seedSettings();

        $employee = $this->createEmployee('Dup', 'BatchPeriod', null, ['basic_salary' => 20000]);

        PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'STANDALONE-MAY',
            'name' => 'Standalone May',
            'date_from' => '2026-05-01',
            'date_to' => '2026-05-31',
            'status' => 'computed',
        ]);

        $batch = PayrollPayslipBatch::create([
            'name' => 'April Move Batch',
            'date_from' => '2026-04-01',
            'date_to' => '2026-04-30',
            'state' => 'computed',
        ]);

        $childSlip = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $batch->id,
            'employee_id' => $employee->id,
            'reference' => 'BATCH-APR-1',
            'name' => 'Salary Slip of Dup BatchPeriod for April-2026',
            'date_from' => '2026-04-01',
            'date_to' => '2026-04-30',
            'status' => 'computed',
        ]);

        // Editing batch dates to May-2026 conflicts with STANDALONE-MAY and must roll back cleanly
        $this->actingAs($manager)
            ->from(route('payroll.batches.edit', $batch))
            ->put(route('payroll.batches.update', $batch), [
                'name' => 'Renamed May Batch',
                'date_from' => '2026-05-01',
                'date_to' => '2026-05-31',
            ])
            ->assertSessionHasErrors('date_from');

        $batch->refresh();
        $childSlip->refresh();
        $this->assertSame('April Move Batch', $batch->name);
        $this->assertSame('2026-04-01', $batch->date_from->toDateString());
        $this->assertSame('2026-04-01', $childSlip->date_from->toDateString());

        // Individually approve the child slip while batch state remains 'computed'
        $this->actingAs($approver)->post(route('payroll.payslips.approve', $childSlip))->assertRedirect();

        $indexHtml = $this->actingAs($manager)
            ->get(route('payroll.batches.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString(route('payroll.batches.edit', $batch), $indexHtml);
        $this->assertStringNotContainsString('>Delete</button>', $indexHtml);
        $this->assertMatchesRegularExpression('/disabled\s+aria-label="Select batch April Move Batch"/', $indexHtml);
    }
}
