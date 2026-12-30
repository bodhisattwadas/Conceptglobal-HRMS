<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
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
use Tests\TestCase;

class PayrollDeleteActionsTest extends TestCase
{
    use RefreshDatabase;

    private function createEmployeeWithUser(string $email, string $firstName = 'Test', string $lastName = 'Employee', ?Company $company = null): array
    {
        $user = User::factory()->create([
            'email' => $email,
            'access_level' => 'employee',
            'module_permissions' => [],
        ]);
        $employee = Employee::create([
            'user_id' => $user->id,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'company_id' => $company?->id,
            'is_active' => true,
        ]);

        return [$user, $employee];
    }

    private function createLoan(Employee $employee, string $status = 'draft', float $amount = 4000, float $paid = 0): EmployeeLoan
    {
        $sequence = EmployeeLoan::withTrashed()->count() + 1;
        $loan = EmployeeLoan::create([
            'loan_number' => 'LO/DEL-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
            'employee_id' => $employee->id,
            'company_id' => $employee->workInformation?->company_id,
            'request_date' => '2026-08-01',
            'loan_amount' => $amount,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-09-01',
            'currency_code' => 'INR',
            'status' => $status,
            'total_amount' => $amount,
            'total_paid_amount' => $paid,
            'balance_amount' => max(0, $amount - $paid),
        ]);

        $loan->installments()->create([
            'installment_no' => 1,
            'payment_date' => '2026-09-01',
            'amount' => $amount / 2,
            'paid_amount' => $paid,
            'remaining_amount' => max(0, ($amount / 2) - $paid),
            'status' => $paid > 0 ? ($paid >= ($amount / 2) ? 'paid' : 'partial') : 'pending',
        ]);

        return $loan;
    }

    private function createReimbursement(Employee $employee, string $status = 'submitted', float $amount = 1200, string $expenseDate = '2026-08-10'): PayrollReimbursement
    {
        $sequence = PayrollReimbursement::withTrashed()->count() + 1;

        return PayrollReimbursement::create([
            'reimbursement_number' => 'RMB/DEL-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
            'employee_id' => $employee->id,
            'company_id' => $employee->workInformation?->company_id,
            'title' => "Claim {$sequence} ({$status})",
            'category' => 'Travel',
            'expense_date' => $expenseDate,
            'amount' => $amount,
            'currency_code' => 'INR',
            'status' => $status,
        ]);
    }

    private function seedPayslipEnvironment(Employee $employee, float $basicAmount = 26000): PayrollPayslipBatch
    {
        PayrollSetting::firstOrCreate([], [
            'default_currency_code' => 'INR',
            'default_working_days_per_month' => 26,
            'default_working_hours_per_day' => 8,
        ]);

        $basic = PayrollSalaryRule::firstOrCreate(
            ['code' => 'BASIC'],
            [
                'name' => 'Basic Salary',
                'sequence' => 10,
                'active' => true,
                'appears_on_payslip' => true,
                'show_in_ytd' => true,
                'show_in_ctc' => false,
                'condition_based_on' => 'Always True',
                'amount_type' => 'Fixed Amount',
                'component_type' => 'earning',
                'calculation_type' => 'fixed',
                'fixed_amount' => $basicAmount,
            ]
        );

        $structure = PayrollSalaryStructure::firstOrCreate(
            ['reference' => 'STD-DEL'],
            ['name' => 'Standard Delete Test', 'salary_rules_count' => 1]
        );

        PayrollSalaryStructureRule::firstOrCreate(
            [
                'payroll_salary_structure_id' => $structure->id,
                'payroll_salary_rule_id' => $basic->id,
            ],
            [
                'calculation_type' => 'fixed',
                'fixed_amount' => $basicAmount,
                'sequence' => 10,
                'active' => true,
            ]
        );

        PayrollContract::create([
            'employee_id' => $employee->id,
            'contract_name' => 'Standard Contract',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'salary_structure' => 'STD-DEL',
            'state' => 'running',
        ]);

        return PayrollPayslipBatch::create([
            'name' => 'August 2026 Batch',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'state' => 'draft',
        ]);
    }

    public function test_super_admin_can_delete_and_bulk_delete_eligible_loans_including_approved_unpaid_and_cancelled(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        [, $employee] = $this->createEmployeeWithUser('loan-admin-target@example.test', 'Loan', 'Target');

        foreach (['draft', 'submitted', 'approved', 'refused', 'cancelled'] as $status) {
            $loan = $this->createLoan($employee, $status);

            $this->actingAs($admin)
                ->delete(route('loans.destroy', $loan))
                ->assertRedirect(route('loans.index'))
                ->assertSessionHas('status', 'Loan deleted.');

            $this->assertSoftDeleted('employee_loans', ['id' => $loan->id]);
            $this->assertDatabaseHas('audit_logs', [
                'event' => 'loan.deleted',
                'auditable_type' => EmployeeLoan::class,
                'auditable_id' => $loan->id,
            ]);
        }

        // Bulk delete covers draft, submitted, approved, refused, cancelled with zero repayments
        $bulkLoans = collect(['draft', 'submitted', 'approved', 'refused', 'cancelled'])
            ->map(fn (string $status): EmployeeLoan => $this->createLoan($employee, $status));

        $this->actingAs($admin)
            ->post(route('loans.bulk-delete'), ['loan_ids' => $bulkLoans->pluck('id')->all()])
            ->assertRedirect()
            ->assertSessionHas('status', 'Selected loans deleted.');

        foreach ($bulkLoans as $loan) {
            $this->assertSoftDeleted('employee_loans', ['id' => $loan->id]);
        }

        // Cancelled loan with prior test repayment can also be deleted by super admin
        $cancelledWithPaidInstallment = $this->createLoan($employee, 'cancelled', 4000, 250);

        $this->actingAs($admin)
            ->delete(route('loans.destroy', $cancelledWithPaidInstallment))
            ->assertRedirect(route('loans.index'))
            ->assertSessionHas('status', 'Loan deleted.');
        $this->assertSoftDeleted('employee_loans', ['id' => $cancelledWithPaidInstallment->id]);
    }

    public function test_loans_with_repayments_or_paid_status_are_blocked_from_single_and_bulk_delete(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        [, $employee] = $this->createEmployeeWithUser('loan-blocked@example.test', 'Paid', 'Loan');

        $approvedPartial = $this->createLoan($employee, 'approved', 4000, 500);
        $paidLoan = $this->createLoan($employee, 'paid', 4000, 4000);
        $eligibleDraft = $this->createLoan($employee, 'draft', 2000, 0);

        foreach ([$approvedPartial, $paidLoan] as $blockedLoan) {
            $this->actingAs($admin)
                ->delete(route('loans.destroy', $blockedLoan))
                ->assertSessionHasErrors('loan');
            $this->assertNotSoftDeleted('employee_loans', ['id' => $blockedLoan->id]);

            $this->actingAs($admin)
                ->post(route('loans.bulk-delete'), ['loan_ids' => [$blockedLoan->id, $eligibleDraft->id]])
                ->assertSessionHasErrors('loan_ids');
            $this->assertNotSoftDeleted('employee_loans', ['id' => $eligibleDraft->id]);
        }
    }

    public function test_employee_loan_delete_is_restricted_to_own_unpaid_draft_refused_or_cancelled_and_blocks_idor(): void
    {
        [$employeeUser, $employee] = $this->createEmployeeWithUser('loan-owner@example.test', 'Loan', 'Owner');
        [, $peer] = $this->createEmployeeWithUser('loan-peer@example.test', 'Loan', 'Peer');

        $ownDraft = $this->createLoan($employee, 'draft');
        $ownSubmitted = $this->createLoan($employee, 'submitted');
        $ownApproved = $this->createLoan($employee, 'approved');
        $ownRefused = $this->createLoan($employee, 'refused');
        $ownCancelled = $this->createLoan($employee, 'cancelled');
        $ownCancelledPaid = $this->createLoan($employee, 'cancelled', 4000, 200);
        $peerDraft = $this->createLoan($peer, 'draft');

        $this->actingAs($employeeUser);

        foreach ([$ownSubmitted, $ownApproved, $ownCancelledPaid, $peerDraft] as $forbiddenLoan) {
            $this->delete(route('loans.destroy', $forbiddenLoan))->assertForbidden();
            $this->assertNotSoftDeleted('employee_loans', ['id' => $forbiddenLoan->id]);
        }

        foreach ([$ownDraft, $ownRefused, $ownCancelled] as $deletableLoan) {
            $this->delete(route('loans.destroy', $deletableLoan))
                ->assertRedirect(route('loans.index'))
                ->assertSessionHas('status', 'Loan deleted.');

            $this->assertSoftDeleted('employee_loans', ['id' => $deletableLoan->id]);
        }
    }

    public function test_loans_index_and_show_render_delete_buttons_according_to_role_status_and_repayment_state(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        [$employeeUser, $employee] = $this->createEmployeeWithUser('loan-ui@example.test', 'Loan', 'Ui');

        $draftLoan = $this->createLoan($employee, 'draft');
        $submittedLoan = $this->createLoan($employee, 'submitted');
        $approvedLoan = $this->createLoan($employee, 'approved');
        $approvedPaidLoan = $this->createLoan($employee, 'approved', 4000, 500);
        $cancelledLoan = $this->createLoan($employee, 'cancelled');

        $adminIndex = $this->actingAs($admin)->get(route('loans.index'))->assertOk();
        $adminIndex
            ->assertSee('action="'.route('loans.destroy', $draftLoan).'"', false)
            ->assertSee('action="'.route('loans.destroy', $submittedLoan).'"', false)
            ->assertSee('action="'.route('loans.destroy', $approvedLoan).'"', false)
            ->assertSee('action="'.route('loans.destroy', $cancelledLoan).'"', false)
            ->assertDontSee('action="'.route('loans.destroy', $approvedPaidLoan).'"', false)
            ->assertSee('id="loan-bulk-delete-btn"', false);

        $this->actingAs($admin)->get(route('loans.show', $submittedLoan))
            ->assertOk()
            ->assertSee('action="'.route('loans.destroy', $submittedLoan).'"', false);

        $this->actingAs($admin)->get(route('loans.show', $approvedLoan))
            ->assertOk()
            ->assertSee('action="'.route('loans.destroy', $approvedLoan).'"', false);

        $this->actingAs($admin)->get(route('loans.show', $approvedPaidLoan))
            ->assertOk()
            ->assertDontSee('action="'.route('loans.destroy', $approvedPaidLoan).'"', false);

        $employeeIndex = $this->actingAs($employeeUser)->get(route('loans.index'))->assertOk();
        $employeeIndex
            ->assertSee('action="'.route('loans.destroy', $draftLoan).'"', false)
            ->assertSee('action="'.route('loans.destroy', $cancelledLoan).'"', false)
            ->assertDontSee('action="'.route('loans.destroy', $submittedLoan).'"', false)
            ->assertDontSee('action="'.route('loans.destroy', $approvedLoan).'"', false)
            ->assertDontSee('id="loan-bulk-delete-btn"', false);

        $this->actingAs($employeeUser)->get(route('loans.show', $draftLoan))
            ->assertOk()
            ->assertSee('action="'.route('loans.destroy', $draftLoan).'"', false);

        $this->actingAs($employeeUser)->get(route('loans.show', $cancelledLoan))
            ->assertOk()
            ->assertSee('action="'.route('loans.destroy', $cancelledLoan).'"', false);

        $this->actingAs($employeeUser)->get(route('loans.show', $submittedLoan))
            ->assertOk()
            ->assertDontSee('action="'.route('loans.destroy', $submittedLoan).'"', false);
    }

    public function test_super_admin_can_delete_non_paid_standalone_reimbursements_and_is_blocked_on_paid(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        [, $employee] = $this->createEmployeeWithUser('rmb-admin@example.test', 'Claim', 'Admin');

        foreach (['draft', 'submitted', 'refused', 'approved'] as $status) {
            $claim = $this->createReimbursement($employee, $status);

            $this->actingAs($admin)
                ->delete(route('payroll.reimbursements.destroy', $claim))
                ->assertRedirect(route('payroll.reimbursements.index'))
                ->assertSessionHas('status', 'Reimbursement deleted.');

            $this->assertSoftDeleted('payroll_reimbursements', ['id' => $claim->id]);
            $this->assertDatabaseHas('audit_logs', [
                'event' => 'payroll.reimbursement.deleted',
                'auditable_type' => PayrollReimbursement::class,
                'auditable_id' => $claim->id,
            ]);
        }

        $paidClaim = $this->createReimbursement($employee, 'paid');
        $this->actingAs($admin)
            ->delete(route('payroll.reimbursements.destroy', $paidClaim))
            ->assertSessionHasErrors('status');
        $this->assertNotSoftDeleted('payroll_reimbursements', ['id' => $paidClaim->id]);
    }

    public function test_reimbursement_delete_recomputes_draft_and_computed_payslips_and_blocks_approved_done_or_manual_override_payslips(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        [, $employee] = $this->createEmployeeWithUser('rmb-payslip@example.test', 'Claim', 'Payslip');
        $batch = $this->seedPayslipEnvironment($employee, 26000);
        $snapshots = app(PayslipSnapshotService::class);

        // 1. Approved reimbursement included in a computed payslip -> deleting claim recomputes payslip
        $claimForComputed = $this->createReimbursement($employee, 'approved', 1500, '2026-08-10');
        $this->actingAs($admin)->post(route('payroll.batches.compute', $batch))
            ->assertSessionHas('status', 'Payslips computed.');

        $payslip = PayrollPayslip::where('payroll_payslip_batch_id', $batch->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();

        $this->assertEquals(27500.00, (float) $payslip->gross_earnings);
        $this->assertContains($claimForComputed->id, $payslip->calculation_snapshot['integrated']['reimbursement_ids'] ?? []);

        $this->actingAs($admin)
            ->delete(route('payroll.reimbursements.destroy', $claimForComputed))
            ->assertRedirect(route('payroll.reimbursements.index'))
            ->assertSessionHas('status', 'Reimbursement deleted.');

        $this->assertSoftDeleted('payroll_reimbursements', ['id' => $claimForComputed->id]);
        $payslip->refresh();
        $this->assertEquals(26000.00, (float) $payslip->gross_earnings);
        $this->assertEquals(26000.00, (float) $payslip->net_pay);
        $this->assertSame([], $payslip->calculation_snapshot['integrated']['reimbursement_ids'] ?? []);

        // Also works for a draft payslip with calculation_snapshot
        $claimForDraft = $this->createReimbursement($employee, 'approved', 800, '2026-08-12');
        $payslip->update(['status' => 'draft']);
        $snapshots->persist($payslip->fresh());
        $this->assertEquals(26800.00, (float) $payslip->fresh()->gross_earnings);

        $this->actingAs($admin)
            ->delete(route('payroll.reimbursements.destroy', $claimForDraft))
            ->assertRedirect(route('payroll.reimbursements.index'));

        $this->assertSoftDeleted('payroll_reimbursements', ['id' => $claimForDraft->id]);
        $this->assertEquals(26000.00, (float) $payslip->fresh()->gross_earnings);

        // Deleted approved reimbursement is excluded from newly computed payslips
        $deletedApproved = $this->createReimbursement($employee, 'approved', 900, '2026-08-15');
        $this->actingAs($admin)->delete(route('payroll.reimbursements.destroy', $deletedApproved))->assertRedirect();

        $freshBatch = PayrollPayslipBatch::create([
            'name' => 'August 2026 Re-Run',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'state' => 'draft',
        ]);
        $this->actingAs($admin)->post(route('payroll.batches.compute', $freshBatch));
        $freshSlip = PayrollPayslip::where('payroll_payslip_batch_id', $freshBatch->id)->firstOrFail();
        $this->assertEquals(26000.00, (float) $freshSlip->gross_earnings);
        $this->assertSame([], $freshSlip->calculation_snapshot['integrated']['reimbursement_ids'] ?? []);

        // 2. Manual override payslip blocks deletion
        $claimForManual = $this->createReimbursement($employee, 'approved', 700, '2026-08-18');
        $snapshots->persist($payslip->fresh());
        $snapshot = $payslip->fresh()->calculation_snapshot;
        $snapshot['meta']['manual_override'] = true;
        $payslip->update(['status' => 'computed', 'calculation_snapshot' => $snapshot]);

        $this->actingAs($admin)
            ->delete(route('payroll.reimbursements.destroy', $claimForManual))
            ->assertSessionHasErrors('status');
        $this->assertNotSoftDeleted('payroll_reimbursements', ['id' => $claimForManual->id]);

        // 3. Approved and done payslips block deletion
        $snapshot['meta']['manual_override'] = false;
        $payslip->update(['status' => 'approved', 'calculation_snapshot' => $snapshot]);
        $this->actingAs($admin)
            ->delete(route('payroll.reimbursements.destroy', $claimForManual))
            ->assertSessionHasErrors('status');
        $this->assertNotSoftDeleted('payroll_reimbursements', ['id' => $claimForManual->id]);

        $payslip->update(['status' => 'done']);
        $this->actingAs($admin)
            ->delete(route('payroll.reimbursements.destroy', $claimForManual))
            ->assertSessionHasErrors('status');
        $this->assertNotSoftDeleted('payroll_reimbursements', ['id' => $claimForManual->id]);
    }

    public function test_employee_reimbursement_delete_rules_idor_and_ui_buttons(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        [$employeeUser, $employee] = $this->createEmployeeWithUser('rmb-owner@example.test', 'Claim', 'Owner');
        [, $peer] = $this->createEmployeeWithUser('rmb-peer@example.test', 'Claim', 'Peer');

        $ownDraft = $this->createReimbursement($employee, 'draft');
        $ownSubmitted = $this->createReimbursement($employee, 'submitted');
        $ownApproved = $this->createReimbursement($employee, 'approved');
        $ownRefused = $this->createReimbursement($employee, 'refused');
        $ownPaid = $this->createReimbursement($employee, 'paid');
        $peerSubmitted = $this->createReimbursement($peer, 'submitted');

        // UI checks before deletion
        $empIndex = $this->actingAs($employeeUser)->get(route('payroll.reimbursements.index'))->assertOk();
        $empIndex
            ->assertSee('action="'.route('payroll.reimbursements.destroy', $ownDraft).'"', false)
            ->assertSee('action="'.route('payroll.reimbursements.destroy', $ownSubmitted).'"', false)
            ->assertDontSee('action="'.route('payroll.reimbursements.destroy', $ownApproved).'"', false)
            ->assertDontSee('action="'.route('payroll.reimbursements.destroy', $ownRefused).'"', false)
            ->assertDontSee('action="'.route('payroll.reimbursements.destroy', $ownPaid).'"', false);

        $this->actingAs($employeeUser)->get(route('payroll.reimbursements.show', $ownSubmitted))
            ->assertOk()
            ->assertSee('action="'.route('payroll.reimbursements.destroy', $ownSubmitted).'"', false);

        $this->actingAs($employeeUser)->get(route('payroll.reimbursements.show', $ownApproved))
            ->assertOk()
            ->assertDontSee('action="'.route('payroll.reimbursements.destroy', $ownApproved).'"', false);

        $adminIndex = $this->actingAs($admin)->get(route('payroll.reimbursements.index'))->assertOk();
        $adminIndex
            ->assertSee('action="'.route('payroll.reimbursements.destroy', $ownApproved).'"', false)
            ->assertDontSee('action="'.route('payroll.reimbursements.destroy', $ownPaid).'"', false);

        $this->actingAs($admin)->get(route('payroll.reimbursements.show', $ownApproved))
            ->assertOk()
            ->assertSee('action="'.route('payroll.reimbursements.destroy', $ownApproved).'"', false);

        $this->actingAs($admin)->get(route('payroll.reimbursements.show', $ownPaid))
            ->assertOk()
            ->assertDontSee('action="'.route('payroll.reimbursements.destroy', $ownPaid).'"', false);

        // Role/status authorization checks
        $this->actingAs($employeeUser);
        foreach ([$ownApproved, $ownRefused, $ownPaid, $peerSubmitted] as $forbiddenClaim) {
            $this->delete(route('payroll.reimbursements.destroy', $forbiddenClaim))->assertForbidden();
            $this->assertNotSoftDeleted('payroll_reimbursements', ['id' => $forbiddenClaim->id]);
        }

        foreach ([$ownDraft, $ownSubmitted] as $deletableClaim) {
            $this->delete(route('payroll.reimbursements.destroy', $deletableClaim))
                ->assertRedirect(route('payroll.reimbursements.index'))
                ->assertSessionHas('status', 'Reimbursement deleted.');
            $this->assertSoftDeleted('payroll_reimbursements', ['id' => $deletableClaim->id]);
        }
    }

    public function test_deduction_delete_rules_payslip_recomputation_audit_logs_and_ui(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        [$employeeUser, $employee] = $this->createEmployeeWithUser('ded-owner@example.test', 'Ded', 'Owner');
        $batch = $this->seedPayslipEnvironment($employee, 26000);

        $pending = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-10',
            'billing_month' => '2026-08',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 1000,
            'amount' => 1000,
            'currency_code' => 'INR',
            'status' => 'pending',
            'reason' => 'Pending test deduction',
        ]);
        $waived = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-11',
            'billing_month' => '2026-08',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 1000,
            'amount' => 1000,
            'currency_code' => 'INR',
            'status' => 'waived',
            'reason' => 'Waived test deduction',
        ]);
        $cancelled = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-12',
            'billing_month' => '2026-08',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 1000,
            'amount' => 1000,
            'currency_code' => 'INR',
            'status' => 'cancelled',
            'reason' => 'Cancelled test deduction',
        ]);
        $applied = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-13',
            'billing_month' => '2026-08',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 1000,
            'amount' => 1000,
            'currency_code' => 'INR',
            'status' => 'applied',
            'reason' => 'Applied test deduction',
        ]);

        // Employee gets 403 and sees no Delete button in index
        $this->actingAs($employeeUser)->delete(route('payroll.deductions.destroy', $pending))->assertForbidden();
        $this->actingAs($employeeUser)->get(route('payroll.deductions.index'))
            ->assertOk()
            ->assertDontSee('action="'.route('payroll.deductions.destroy', $pending).'"', false);

        // Super admin sees Delete on pending/waived/cancelled and NOT on applied
        $this->actingAs($admin)->get(route('payroll.deductions.index'))
            ->assertOk()
            ->assertSee('action="'.route('payroll.deductions.destroy', $pending).'"', false)
            ->assertSee('action="'.route('payroll.deductions.destroy', $waived).'"', false)
            ->assertSee('action="'.route('payroll.deductions.destroy', $cancelled).'"', false)
            ->assertDontSee('action="'.route('payroll.deductions.destroy', $applied).'"', false);

        // Compute batch -> links $pending to computed payslip ($applied without payroll_payslip_id is not included)
        $this->actingAs($admin)->post(route('payroll.batches.compute', $batch))
            ->assertSessionHas('status', 'Payslips computed.');

        $payslip = PayrollPayslip::where('payroll_payslip_batch_id', $batch->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();

        $this->assertSame($payslip->id, $pending->fresh()->payroll_payslip_id);
        $this->assertEquals(1000.00, (float) $payslip->total_deductions);
        $this->assertEquals(25000.00, (float) $payslip->net_pay);

        // Deleting $pending hard-deletes it and recomputes the linked payslip
        $pendingId = $pending->id;
        $this->actingAs($admin)
            ->delete(route('payroll.deductions.destroy', $pending))
            ->assertRedirect(route('payroll.deductions.index'))
            ->assertSessionHas('status', 'Payroll deduction deleted.');

        $this->assertDatabaseMissing('payroll_deductions', ['id' => $pendingId]);
        $this->assertSame(1, AuditLog::where('event', 'payroll.deduction.deleted')->where('auditable_id', $pendingId)->count());

        $payslip->refresh();
        $this->assertEquals(0.00, (float) $payslip->total_deductions);
        $this->assertEquals(26000.00, (float) $payslip->net_pay);

        // Waived and cancelled deductions can be deleted
        foreach ([$waived, $cancelled] as $deletable) {
            $id = $deletable->id;
            $this->actingAs($admin)
                ->delete(route('payroll.deductions.destroy', $deletable))
                ->assertRedirect(route('payroll.deductions.index'));
            $this->assertDatabaseMissing('payroll_deductions', ['id' => $id]);
        }

        // Applied deduction is blocked
        $this->actingAs($admin)
            ->delete(route('payroll.deductions.destroy', $applied))
            ->assertSessionHasErrors('status');
        $this->assertDatabaseHas('payroll_deductions', ['id' => $applied->id]);

        // Pending deduction linked to manual_override or approved/done payslip is blocked
        $linkedBlocked = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-14',
            'billing_month' => '2026-08',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 1000,
            'amount' => 1000,
            'currency_code' => 'INR',
            'status' => 'pending',
            'payroll_payslip_id' => $payslip->id,
            'reason' => 'Linked to locked payslip',
        ]);

        $snapshot = $payslip->calculation_snapshot;
        $snapshot['meta']['manual_override'] = true;
        $payslip->update(['calculation_snapshot' => $snapshot]);

        $this->actingAs($admin)
            ->delete(route('payroll.deductions.destroy', $linkedBlocked))
            ->assertSessionHasErrors('status');
        $this->assertDatabaseHas('payroll_deductions', ['id' => $linkedBlocked->id]);

        $snapshot['meta']['manual_override'] = false;
        $payslip->update(['status' => 'approved', 'calculation_snapshot' => $snapshot]);

        $this->actingAs($admin)
            ->delete(route('payroll.deductions.destroy', $linkedBlocked))
            ->assertSessionHasErrors('status');
        $this->assertDatabaseHas('payroll_deductions', ['id' => $linkedBlocked->id]);

        $payslip->update(['status' => 'done']);
        $this->actingAs($admin)
            ->delete(route('payroll.deductions.destroy', $linkedBlocked))
            ->assertSessionHasErrors('status');
        $this->assertDatabaseHas('payroll_deductions', ['id' => $linkedBlocked->id]);
    }
}
