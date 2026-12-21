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

class PayrollPayslipManagementTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $role): User
    {
        return match ($role) {
            'super_admin' => User::factory()->create(['access_level' => 'super_admin']),
            'employee' => User::factory()->create(['access_level' => 'employee']),
            default => User::factory()->create([
                'access_level' => 'employee',
                'module_permissions' => [$role],
            ]),
        };
    }

    private function createEmployee(
        string $firstName = 'Jane',
        string $lastName = 'Doe',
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

    private function seedPayrollSettings(string $currency = 'INR', bool $withLoanSetting = false): void
    {
        PayrollSetting::create([
            'default_currency_code' => $currency,
            'include_attendance_in_payroll' => false,
            'include_leave_in_payroll' => false,
            'default_working_days_per_month' => 26,
            'default_working_hours_per_day' => 8,
        ]);

        if ($withLoanSetting) {
            LoanSetting::create([
                'default_currency_code' => $currency,
                'default_payment_method' => 'salary_deduction',
            ]);
        }
    }

    public function test_admin_payslips_index_supports_filters_and_computes_summary_totals_across_all_filtered_rows(): void
    {
        $admin = $this->createUserWithRole('payroll.manage');
        $targetEmployee = $this->createEmployee('Aarav', 'Sharma');
        $otherEmployee = $this->createEmployee('Meera', 'Nair');

        $batchA = PayrollPayslipBatch::create([
            'name' => 'Filter Batch A',
            'date_from' => '2025-01-01',
            'date_to' => '2026-12-31',
            'state' => 'computed',
        ]);
        $batchB = PayrollPayslipBatch::create([
            'name' => 'Filter Batch B',
            'date_from' => '2026-06-01',
            'date_to' => '2026-06-30',
            'state' => 'draft',
        ]);

        for ($i = 1; $i <= 21; $i++) {
            $month = (($i - 1) % 12) + 1;
            $year = $i <= 12 ? 2025 : 2026;
            $dateFrom = sprintf('%04d-%02d-01', $year, $month);
            $dateTo = sprintf('%04d-%02d-28', $year, $month);

            PayrollPayslip::create([
                'payroll_payslip_batch_id' => $batchA->id,
                'employee_id' => $targetEmployee->id,
                'reference' => sprintf('SLIP-%04d', $i),
                'name' => sprintf('Aarav Salary %02d/%04d', $month, $year),
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'status' => 'computed',
                'gross_earnings' => 1000.00,
                'total_deductions' => 100.00,
                'net_pay' => 900.00,
                'employer_contribution' => 0.00,
                'total_ctc' => 1000.00,
            ]);
        }

        PayrollPayslip::create([
            'payroll_payslip_batch_id' => $batchB->id,
            'employee_id' => $otherEmployee->id,
            'reference' => 'SLIP-9999',
            'name' => 'Meera June Slip',
            'date_from' => '2026-06-01',
            'date_to' => '2026-06-30',
            'status' => 'draft',
            'gross_earnings' => 5000.00,
            'total_deductions' => 500.00,
            'net_pay' => 4500.00,
            'employer_contribution' => 0.00,
            'total_ctc' => 5000.00,
        ]);

        // Paginated (20/page) yet summary totals reflect all 21 matching rows (not just 20)
        $this->actingAs($admin)
            ->get(route('payroll.payslips.index', [
                'employee_id' => $targetEmployee->id,
                'status' => 'computed',
                'payroll_payslip_batch_id' => $batchA->id,
            ]))
            ->assertOk()
            ->assertSee('21,000.00')
            ->assertSee('2,100.00')
            ->assertSee('18,900.00')
            ->assertDontSee('SLIP-9999');

        // Search and date_from / date_to filtering narrows to Meera's slip
        $this->actingAs($admin)
            ->get(route('payroll.payslips.index', [
                'search' => 'SLIP-9999',
                'status' => 'draft',
                'date_from' => '2026-06-01',
                'date_to' => '2026-06-30',
            ]))
            ->assertOk()
            ->assertSee('SLIP-9999')
            ->assertSee('5,000.00')
            ->assertDontSee('SLIP-0001');
    }

    public function test_admin_can_create_standalone_and_batch_payslips_and_duplicate_or_locked_batch_is_rejected(): void
    {
        $admin = $this->createUserWithRole('payroll.manage');
        $this->seedPayrollSettings();
        $employee = $this->createEmployee('Kavya', 'Rao', null, ['basic_salary' => 30000]);

        $this->actingAs($admin)->get(route('payroll.payslips.create'))->assertOk();

        // Blank/whitespace reference auto-generates unique SLIP* reference and computes when action=compute
        $response = $this->actingAs($admin)->post(route('payroll.payslips.store'), [
            'employee_id' => $employee->id,
            'reference' => '   ',
            'name' => '',
            'date_from' => '2026-07-01',
            'date_to' => '2026-07-31',
            'notes' => 'July standalone payout',
            'action' => 'compute',
        ]);

        $standalone = PayrollPayslip::where('employee_id', $employee->id)->firstOrFail();
        $response->assertRedirect(route('payroll.payslips.show', $standalone));
        $this->assertMatchesRegularExpression('/^SLIP\d+$/', $standalone->reference);
        $this->assertSame('Salary Slip of Kavya Rao for July-2026', $standalone->name);
        $this->assertSame('computed', $standalone->status);
        $this->assertSame('July standalone payout', $standalone->notes);
        $this->assertEquals(30000.00, (float) $standalone->gross_earnings);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'payroll.payslip.created',
            'auditable_id' => $standalone->id,
        ]);

        // Duplicate standalone period for same employee is rejected
        $this->actingAs($admin)->post(route('payroll.payslips.store'), [
            'employee_id' => $employee->id,
            'date_from' => '2026-07-01',
            'date_to' => '2026-07-31',
            'action' => 'draft',
        ])->assertSessionHasErrors();

        // Attaching to a draft/computed batch within batch dates succeeds as draft
        $draftBatch = PayrollPayslipBatch::create([
            'name' => 'August 2026 Batch',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'state' => 'draft',
        ]);

        $this->actingAs($admin)->post(route('payroll.payslips.store'), [
            'employee_id' => $employee->id,
            'payroll_payslip_batch_id' => $draftBatch->id,
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'action' => 'draft',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $batchSlip = PayrollPayslip::where('payroll_payslip_batch_id', $draftBatch->id)->firstOrFail();
        $this->assertSame('draft', $batchSlip->status);
        $this->assertNotSame($standalone->reference, $batchSlip->reference);

        // Duplicate employee within same batch is rejected
        $this->actingAs($admin)->post(route('payroll.payslips.store'), [
            'employee_id' => $employee->id,
            'payroll_payslip_batch_id' => $draftBatch->id,
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-30',
            'action' => 'draft',
        ])->assertSessionHasErrors();

        // Dates outside batch range are rejected
        $otherEmployee = $this->createEmployee('Vikram', 'Sen');
        $this->actingAs($admin)->post(route('payroll.payslips.store'), [
            'employee_id' => $otherEmployee->id,
            'payroll_payslip_batch_id' => $draftBatch->id,
            'date_from' => '2026-09-01',
            'date_to' => '2026-09-30',
            'action' => 'draft',
        ])->assertSessionHasErrors();

        // Approved or closed batches cannot accept new payslips
        foreach (['approved', 'closed'] as $lockedState) {
            $lockedBatch = PayrollPayslipBatch::create([
                'name' => ucfirst($lockedState).' Batch',
                'date_from' => '2026-10-01',
                'date_to' => '2026-10-31',
                'state' => $lockedState,
            ]);

            $this->actingAs($admin)->post(route('payroll.payslips.store'), [
                'employee_id' => $otherEmployee->id,
                'payroll_payslip_batch_id' => $lockedBatch->id,
                'date_from' => '2026-10-01',
                'date_to' => '2026-10-31',
                'action' => 'draft',
            ])->assertSessionHasErrors();
        }
    }

    public function test_single_payslip_lifecycle_compute_approve_close_and_pdf_download(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $approver = $this->createUserWithRole('payroll.approve');
        $this->seedPayrollSettings('INR', true);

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

        $employee = $this->createEmployee('Rohan', 'Kapoor');

        $deduction = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-09-10',
            'billing_month' => '2026-09',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 1000,
            'amount' => 1000,
            'currency_code' => 'INR',
            'status' => 'pending',
            'reason' => 'Late penalty',
        ]);

        $reimbursement = PayrollReimbursement::create([
            'reimbursement_number' => 'RMB-LIFE-1',
            'employee_id' => $employee->id,
            'title' => 'Client Travel',
            'category' => 'Travel',
            'expense_date' => '2026-09-15',
            'amount' => 1500,
            'currency_code' => 'INR',
            'status' => 'approved',
        ]);

        $loan = EmployeeLoan::create([
            'loan_number' => 'LN-LIFE-1',
            'employee_id' => $employee->id,
            'request_date' => '2026-08-01',
            'loan_amount' => 4000,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-09-01',
            'currency_code' => 'INR',
            'status' => 'approved',
            'total_amount' => 4000,
            'total_paid_amount' => 0,
            'balance_amount' => 4000,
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
        EmployeeLoanInstallment::create([
            'employee_loan_id' => $loan->id,
            'installment_no' => 2,
            'payment_date' => '2026-10-05',
            'amount' => 2000,
            'paid_amount' => 0,
            'remaining_amount' => 2000,
            'status' => 'pending',
        ]);

        $payslip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'SLIP-LIFE-1',
            'name' => 'Salary Slip of Rohan Kapoor for September-2026',
            'date_from' => '2026-09-01',
            'date_to' => '2026-09-30',
            'status' => 'draft',
        ]);

        // Show page renders
        $this->actingAs($manager)
            ->get(route('payroll.payslips.show', $payslip))
            ->assertOk()
            ->assertSee('SLIP-LIFE-1')
            ->assertSee('Rohan Kapoor');

        // Cannot approve a draft payslip directly
        $this->actingAs($approver)
            ->post(route('payroll.payslips.approve', $payslip))
            ->assertSessionHasErrors();
        $this->assertSame('draft', $payslip->fresh()->status);

        // Compute links pending deduction and builds snapshot
        $this->actingAs($manager)
            ->post(route('payroll.payslips.compute', $payslip))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $payslip->refresh();
        $this->assertSame('computed', $payslip->status);
        $this->assertEquals(21500.00, (float) $payslip->gross_earnings);
        $this->assertEquals(3000.00, (float) $payslip->total_deductions);
        $this->assertEquals(18500.00, (float) $payslip->net_pay);
        $this->assertSame($payslip->id, $deduction->fresh()->payroll_payslip_id);
        $this->assertSame('pending', $deduction->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'payroll.payslip.computed',
            'auditable_id' => $payslip->id,
        ]);

        // Cannot close before approval
        $this->actingAs($approver)
            ->post(route('payroll.payslips.close', $payslip))
            ->assertSessionHasErrors();
        $this->assertSame('computed', $payslip->fresh()->status);

        // Approve transitions status -> approved and linked pending deductions -> applied
        $this->actingAs($approver)
            ->post(route('payroll.payslips.approve', $payslip))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('approved', $payslip->fresh()->status);
        $this->assertSame('applied', $deduction->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'payroll.payslip.approved',
            'auditable_id' => $payslip->id,
        ]);

        // Finalize / close settles approved reimbursement & loan installment via salary_deduction
        $this->actingAs($approver)
            ->post(route('payroll.payslips.close', $payslip))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('done', $payslip->fresh()->status);
        $this->assertSame('paid', $reimbursement->fresh()->status);
        $this->assertNotNull($reimbursement->fresh()->paid_at);

        $installment->refresh();
        $loan->refresh();
        $this->assertSame('paid', $installment->status);
        $this->assertSame('salary_deduction', $installment->payment_method);
        $this->assertStringContainsString('Settled via payslip SLIP-LIFE-1', (string) $installment->repayment_notes);
        $this->assertEquals(2000.00, (float) $loan->total_paid_amount);
        $this->assertEquals(2000.00, (float) $loan->balance_amount);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'payroll.payslip.closed',
            'auditable_id' => $payslip->id,
        ]);

        // PDF download works
        $pdfResponse = $this->actingAs($manager)->get(route('payroll.payslips.download', $payslip));
        $pdfResponse->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfResponse->headers->get('content-type'));
    }

    public function test_employee_portal_payslip_show_enforces_ownership_and_released_status(): void
    {
        $ownerUser = $this->createUserWithRole('employee');
        $owner = $this->createEmployee('Self', 'Employee', $ownerUser);
        $peerUser = $this->createUserWithRole('employee');
        $peer = $this->createEmployee('Peer', 'Employee', $peerUser);

        $draftSlip = PayrollPayslip::create([
            'employee_id' => $owner->id,
            'reference' => 'PORTAL-DRAFT',
            'name' => 'Draft Portal Slip',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'status' => 'draft',
        ]);
        $computedSlip = PayrollPayslip::create([
            'employee_id' => $owner->id,
            'reference' => 'PORTAL-COMPUTED',
            'name' => 'Computed Portal Slip',
            'date_from' => '2026-02-01',
            'date_to' => '2026-02-28',
            'status' => 'computed',
        ]);
        $approvedSlip = PayrollPayslip::create([
            'employee_id' => $owner->id,
            'reference' => 'PORTAL-APPROVED',
            'name' => 'Approved Portal Slip',
            'date_from' => '2026-03-01',
            'date_to' => '2026-03-31',
            'status' => 'approved',
        ]);
        $doneSlip = PayrollPayslip::create([
            'employee_id' => $owner->id,
            'reference' => 'PORTAL-DONE',
            'name' => 'Done Portal Slip',
            'date_from' => '2026-04-01',
            'date_to' => '2026-04-30',
            'status' => 'done',
        ]);
        $peerDoneSlip = PayrollPayslip::create([
            'employee_id' => $peer->id,
            'reference' => 'PORTAL-PEER',
            'name' => 'Peer Done Slip',
            'date_from' => '2026-04-01',
            'date_to' => '2026-04-30',
            'status' => 'done',
        ]);

        $this->actingAs($ownerUser);

        $this->get(route('employee.payslips.index'))
            ->assertOk()
            ->assertSee('PORTAL-APPROVED')
            ->assertSee('PORTAL-DONE')
            ->assertDontSee('PORTAL-DRAFT')
            ->assertDontSee('PORTAL-COMPUTED')
            ->assertDontSee('PORTAL-PEER');

        $this->get(route('employee.payslips.show', $approvedSlip))
            ->assertOk()
            ->assertSee('PORTAL-APPROVED');
        $this->get(route('employee.payslips.show', $doneSlip))
            ->assertOk()
            ->assertSee('PORTAL-DONE');

        $this->get(route('employee.payslips.show', $draftSlip))->assertForbidden();
        $this->get(route('employee.payslips.show', $computedSlip))->assertForbidden();
        $this->get(route('employee.payslips.show', $peerDoneSlip))->assertForbidden();
    }

    public function test_payslip_single_and_bulk_delete_unlink_pending_deductions_and_rollback_all_or_nothing_on_locked_items(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $employee = $this->createEmployee('Delete', 'Target');

        $draftSlip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'DEL-SINGLE',
            'name' => 'Single Delete Slip',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'status' => 'draft',
            'net_pay' => 12000,
        ]);
        $pendingSingle = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-01-10',
            'billing_month' => '2026-01',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 500,
            'amount' => 500,
            'currency_code' => 'INR',
            'status' => 'pending',
            'payroll_payslip_id' => $draftSlip->id,
        ]);

        // Single delete redirects to index, unlinks pending deduction, and logs audit event
        $this->actingAs($manager)
            ->delete(route('payroll.payslips.destroy', $draftSlip))
            ->assertRedirect(route('payroll.payslips.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('payroll_payslips', ['id' => $draftSlip->id]);
        $this->assertSame('pending', $pendingSingle->fresh()->status);
        $this->assertNull($pendingSingle->fresh()->payroll_payslip_id);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'payroll.payslip.deleted',
            'auditable_id' => $draftSlip->id,
        ]);

        // Bulk delete succeeds on multiple draft/computed payslips
        $bulkA = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'BULK-A',
            'name' => 'Bulk A',
            'date_from' => '2026-02-01',
            'date_to' => '2026-02-28',
            'status' => 'draft',
        ]);
        $bulkB = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'BULK-B',
            'name' => 'Bulk B',
            'date_from' => '2026-03-01',
            'date_to' => '2026-03-31',
            'status' => 'computed',
        ]);
        $pendingBulk = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-03-12',
            'billing_month' => '2026-03',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 400,
            'amount' => 400,
            'currency_code' => 'INR',
            'status' => 'pending',
            'payroll_payslip_id' => $bulkB->id,
        ]);

        $this->actingAs($manager)
            ->from(route('payroll.payslips.index'))
            ->post(route('payroll.payslips.bulk-delete'), [
                'payslip_ids' => [$bulkA->id, $bulkB->id],
            ])
            ->assertRedirect(route('payroll.payslips.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('payroll_payslips', ['id' => $bulkA->id]);
        $this->assertDatabaseMissing('payroll_payslips', ['id' => $bulkB->id]);
        $this->assertSame('pending', $pendingBulk->fresh()->status);
        $this->assertNull($pendingBulk->fresh()->payroll_payslip_id);

        // All-or-nothing rollback when any selected payslip is locked
        $deletable = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'ROLLBACK-KEEP',
            'name' => 'Should Not Delete',
            'date_from' => '2026-04-01',
            'date_to' => '2026-04-30',
            'status' => 'computed',
        ]);
        $approvedSlip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'LOCKED-APPROVED',
            'name' => 'Approved Slip',
            'date_from' => '2026-05-01',
            'date_to' => '2026-05-31',
            'status' => 'approved',
        ]);
        $doneSlip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'LOCKED-DONE',
            'name' => 'Done Slip',
            'date_from' => '2026-06-01',
            'date_to' => '2026-06-30',
            'status' => 'done',
        ]);
        $approvedBatch = PayrollPayslipBatch::create([
            'name' => 'Locked Approved Batch',
            'date_from' => '2026-07-01',
            'date_to' => '2026-07-31',
            'state' => 'approved',
        ]);
        $inApprovedBatch = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $approvedBatch->id,
            'employee_id' => $employee->id,
            'reference' => 'LOCKED-BATCH-SLIP',
            'name' => 'In Approved Batch',
            'date_from' => '2026-07-01',
            'date_to' => '2026-07-31',
            'status' => 'computed',
        ]);
        $appliedDeductionSlip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'LOCKED-APPLIED-DED',
            'name' => 'Has Applied Deduction',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'status' => 'computed',
        ]);
        PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-10',
            'billing_month' => '2026-08',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 300,
            'amount' => 300,
            'currency_code' => 'INR',
            'status' => 'applied',
            'payroll_payslip_id' => $appliedDeductionSlip->id,
        ]);

        foreach ([$approvedSlip, $doneSlip, $inApprovedBatch, $appliedDeductionSlip] as $blockedSlip) {
            $this->actingAs($manager)
                ->post(route('payroll.payslips.bulk-delete'), [
                    'payslip_ids' => [$deletable->id, $blockedSlip->id],
                ])
                ->assertSessionHasErrors();

            $this->assertDatabaseHas('payroll_payslips', ['id' => $deletable->id]);
            $this->assertDatabaseHas('payroll_payslips', ['id' => $blockedSlip->id]);
        }
    }

    public function test_batch_single_and_bulk_delete_remove_child_payslips_and_rollback_when_locked(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $employee = $this->createEmployee('Batch', 'Delete');

        $singleBatch = PayrollPayslipBatch::create([
            'name' => 'Single Delete Batch',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'state' => 'computed',
        ]);
        $singleChild = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $singleBatch->id,
            'employee_id' => $employee->id,
            'reference' => 'BDEL-1',
            'name' => 'Child 1',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'status' => 'computed',
        ]);
        $pendingOnChild = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-01-12',
            'billing_month' => '2026-01',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 250,
            'amount' => 250,
            'currency_code' => 'INR',
            'status' => 'pending',
            'payroll_payslip_id' => $singleChild->id,
        ]);

        // Single batch destroy redirects to batches.index, deletes child payslips (no orphans), unlinks pending deductions, logs audit
        $this->actingAs($manager)
            ->delete(route('payroll.batches.destroy', $singleBatch))
            ->assertRedirect(route('payroll.batches.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('payroll_payslip_batches', ['id' => $singleBatch->id]);
        $this->assertDatabaseMissing('payroll_payslips', ['id' => $singleChild->id]);
        $this->assertNull($pendingOnChild->fresh()->payroll_payslip_id);
        $this->assertSame('pending', $pendingOnChild->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'payroll.batch.deleted',
            'auditable_id' => $singleBatch->id,
        ]);

        // Bulk delete multiple draft/computed batches + child payslips
        $batch1 = PayrollPayslipBatch::create([
            'name' => 'Bulk Batch 1',
            'date_from' => '2026-02-01',
            'date_to' => '2026-02-28',
            'state' => 'draft',
        ]);
        $child1 = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $batch1->id,
            'employee_id' => $employee->id,
            'reference' => 'BB-1',
            'name' => 'BB Child 1',
            'date_from' => '2026-02-01',
            'date_to' => '2026-02-28',
            'status' => 'draft',
        ]);
        $batch2 = PayrollPayslipBatch::create([
            'name' => 'Bulk Batch 2',
            'date_from' => '2026-03-01',
            'date_to' => '2026-03-31',
            'state' => 'computed',
        ]);
        $child2 = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $batch2->id,
            'employee_id' => $employee->id,
            'reference' => 'BB-2',
            'name' => 'BB Child 2',
            'date_from' => '2026-03-01',
            'date_to' => '2026-03-31',
            'status' => 'computed',
        ]);

        $this->actingAs($manager)
            ->from(route('payroll.batches.index'))
            ->post(route('payroll.batches.bulk-delete'), [
                'batch_ids' => [$batch1->id, $batch2->id],
            ])
            ->assertRedirect(route('payroll.batches.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('payroll_payslip_batches', ['id' => $batch1->id]);
        $this->assertDatabaseMissing('payroll_payslip_batches', ['id' => $batch2->id]);
        $this->assertDatabaseMissing('payroll_payslips', ['id' => $child1->id]);
        $this->assertDatabaseMissing('payroll_payslips', ['id' => $child2->id]);

        // All-or-nothing rollback when any batch is approved, closed, or contains an approved/done child payslip
        $keepBatch = PayrollPayslipBatch::create([
            'name' => 'Keep Draft Batch',
            'date_from' => '2026-04-01',
            'date_to' => '2026-04-30',
            'state' => 'draft',
        ]);
        $keepChild = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $keepBatch->id,
            'employee_id' => $employee->id,
            'reference' => 'KEEP-CHILD',
            'name' => 'Keep Child',
            'date_from' => '2026-04-01',
            'date_to' => '2026-04-30',
            'status' => 'draft',
        ]);

        $approvedBatch = PayrollPayslipBatch::create([
            'name' => 'Approved Batch',
            'date_from' => '2026-05-01',
            'date_to' => '2026-05-31',
            'state' => 'approved',
        ]);
        $closedBatch = PayrollPayslipBatch::create([
            'name' => 'Closed Batch',
            'date_from' => '2026-06-01',
            'date_to' => '2026-06-30',
            'state' => 'closed',
        ]);
        $mixedBatch = PayrollPayslipBatch::create([
            'name' => 'Computed Batch With Approved Child',
            'date_from' => '2026-07-01',
            'date_to' => '2026-07-31',
            'state' => 'computed',
        ]);
        PayrollPayslip::create([
            'payroll_payslip_batch_id' => $mixedBatch->id,
            'employee_id' => $employee->id,
            'reference' => 'MIXED-APPROVED-CHILD',
            'name' => 'Approved Child',
            'date_from' => '2026-07-01',
            'date_to' => '2026-07-31',
            'status' => 'approved',
        ]);

        foreach ([$approvedBatch, $closedBatch, $mixedBatch] as $blockedBatch) {
            $this->actingAs($manager)
                ->post(route('payroll.batches.bulk-delete'), [
                    'batch_ids' => [$keepBatch->id, $blockedBatch->id],
                ])
                ->assertSessionHasErrors();

            $this->assertDatabaseHas('payroll_payslip_batches', ['id' => $keepBatch->id]);
            $this->assertDatabaseHas('payroll_payslips', ['id' => $keepChild->id]);
            $this->assertDatabaseHas('payroll_payslip_batches', ['id' => $blockedBatch->id]);
        }
    }

    public function test_payslip_edit_recalculates_totals_without_double_counting_and_supports_metadata_only_and_recompute(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $this->seedPayrollSettings();

        PayrollSalaryRule::create([
            'name' => 'Basic Salary',
            'code' => 'BASIC',
            'sequence' => 10,
            'active' => true,
            'appears_on_payslip' => true,
            'condition_based_on' => 'Always True',
            'component_type' => 'earning',
            'calculation_type' => 'fixed',
            'fixed_amount' => 30000,
        ]);

        $employee = $this->createEmployee('Edit', 'Target');
        $outOfRangeDeduction = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-05',
            'billing_month' => '2026-08',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 500,
            'amount' => 500,
            'currency_code' => 'INR',
            'status' => 'pending',
        ]);
        $septemberDeduction = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-09-12',
            'billing_month' => '2026-09',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 1200,
            'amount' => 1200,
            'currency_code' => 'INR',
            'status' => 'pending',
        ]);

        $payslip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'EDIT-SLIP-1',
            'name' => 'Initial Slip Name',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'status' => 'draft',
        ]);
        $outOfRangeDeduction->update(['payroll_payslip_id' => $payslip->id]);

        $this->actingAs($manager)->get(route('payroll.payslips.edit', $payslip))->assertOk();

        // Manual edit updates metadata, components (without double-counting GROSS EARNING), attendance, words, YTD, and audit log
        $this->actingAs($manager)
            ->put(route('payroll.payslips.update', $payslip), [
                'reference' => 'EDIT-SLIP-1A',
                'name' => 'Updated August Slip',
                'date_from' => '2026-08-01',
                'date_to' => '2026-08-31',
                'notes' => 'Adjusted bonus and PF',
                'components_submitted' => '1',
                'earnings' => [
                    ['name' => 'BASIC SALARY', 'amount' => '20000'],
                    ['name' => 'BONUS', 'amount' => '5000'],
                ],
                'deductions' => [
                    ['name' => 'PF', 'amount' => '1800'],
                ],
                'employer_contributions' => [
                    ['name' => 'GROSS EARNING', 'amount' => '99999'],
                    ['name' => 'EMPLOYER PF', 'amount' => '1800'],
                ],
                'attendance' => [
                    'Total Paid Days' => '31',
                    'Present Days' => '29',
                    'LWP' => '2',
                ],
                'action' => 'save',
            ])
            ->assertRedirect(route('payroll.payslips.show', $payslip))
            ->assertSessionHasNoErrors();

        $payslip->refresh();
        $snap = $payslip->calculation_snapshot;

        $this->assertSame('EDIT-SLIP-1A', $payslip->reference);
        $this->assertSame('Updated August Slip', $payslip->name);
        $this->assertSame('Adjusted bonus and PF', $payslip->notes);
        $this->assertSame('computed', $payslip->status);
        $this->assertEquals(25000.00, (float) $payslip->gross_earnings);
        $this->assertEquals(1800.00, (float) $payslip->total_deductions);
        $this->assertEquals(23200.00, (float) $payslip->net_pay);
        $this->assertEquals(1800.00, (float) $payslip->employer_contribution);
        $this->assertEquals(26800.00, (float) $payslip->total_ctc);
        $this->assertSame('GROSS EARNING', $snap['employer_contributions'][0]['name']);
        $this->assertEquals(25000.00, $snap['employer_contributions'][0]['amount']);
        $this->assertSame('Twenty Three Thousand Two Hundred Only', $snap['totals']['net_pay_words']);
        $this->assertSame('Twenty Six Thousand Eight Hundred Only', $snap['totals']['total_ctc_words']);
        $this->assertEquals(25000.00, $snap['ytd_totals']['gross_earnings']);
        $this->assertEquals(1800.00, $snap['ytd_totals']['gross_deductions']);
        $this->assertEquals(23200.00, $snap['ytd_totals']['net_pay']);
        $this->assertEquals(29, $snap['attendance']['Present Days']);
        $this->assertTrue($snap['meta']['manual_override']);
        $this->assertSame('Adjusted bonus and PF', $snap['meta']['notes']);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'payroll.payslip.updated',
            'auditable_id' => $payslip->id,
        ]);

        // Metadata-only PUT preserves existing snapshot components
        $this->actingAs($manager)
            ->put(route('payroll.payslips.update', $payslip), [
                'reference' => 'EDIT-SLIP-1A',
                'name' => 'Metadata Only Renamed',
                'date_from' => '2026-08-01',
                'date_to' => '2026-08-31',
                'notes' => 'Metadata note only',
            ])
            ->assertRedirect(route('payroll.payslips.show', $payslip))
            ->assertSessionHasNoErrors();

        $payslip->refresh();
        $this->assertSame('Metadata Only Renamed', $payslip->name);
        $this->assertSame('Metadata note only', $payslip->notes);
        $this->assertEquals(25000.00, (float) $payslip->gross_earnings);
        $this->assertEquals(1800.00, (float) $payslip->total_deductions);
        $this->assertEquals(23200.00, (float) $payslip->net_pay);

        // Recompute from rules with changed period unlinks August deduction and links September deduction
        $this->actingAs($manager)
            ->put(route('payroll.payslips.update', $payslip), [
                'reference' => 'EDIT-SLIP-1A',
                'name' => 'Recomputed September Slip',
                'date_from' => '2026-09-01',
                'date_to' => '2026-09-30',
                'notes' => 'Recomputed for September',
                'recompute_from_rules' => '1',
                'action' => 'recompute',
            ])
            ->assertRedirect(route('payroll.payslips.show', $payslip))
            ->assertSessionHasNoErrors();

        $payslip->refresh();
        $this->assertSame('computed', $payslip->status);
        $this->assertEquals(30000.00, (float) $payslip->gross_earnings);
        $this->assertEquals(1200.00, (float) $payslip->total_deductions);
        $this->assertEquals(28800.00, (float) $payslip->net_pay);
        $this->assertNull($outOfRangeDeduction->fresh()->payroll_payslip_id);
        $this->assertSame($payslip->id, $septemberDeduction->fresh()->payroll_payslip_id);
    }

    public function test_payslip_edit_is_blocked_for_approved_done_or_locked_batch_payslips(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $employee = $this->createEmployee('Locked', 'Edit');

        $approvedSlip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'LOCK-EDIT-APP',
            'name' => 'Locked Approved',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'status' => 'approved',
            'gross_earnings' => 10000,
            'net_pay' => 10000,
        ]);
        $doneSlip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'LOCK-EDIT-DONE',
            'name' => 'Locked Done',
            'date_from' => '2026-02-01',
            'date_to' => '2026-02-28',
            'status' => 'done',
            'gross_earnings' => 15000,
            'net_pay' => 15000,
        ]);
        $closedBatch = PayrollPayslipBatch::create([
            'name' => 'Closed Batch',
            'date_from' => '2026-03-01',
            'date_to' => '2026-03-31',
            'state' => 'closed',
        ]);
        $inClosedBatch = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $closedBatch->id,
            'employee_id' => $employee->id,
            'reference' => 'LOCK-EDIT-BATCH',
            'name' => 'In Closed Batch',
            'date_from' => '2026-03-01',
            'date_to' => '2026-03-31',
            'status' => 'computed',
            'gross_earnings' => 20000,
            'net_pay' => 20000,
        ]);

        foreach ([$approvedSlip, $doneSlip, $inClosedBatch] as $lockedSlip) {
            $originalName = $lockedSlip->name;
            $originalNet = (float) $lockedSlip->net_pay;

            $this->actingAs($manager)
                ->get(route('payroll.payslips.edit', $lockedSlip))
                ->assertRedirect(route('payroll.payslips.show', $lockedSlip))
                ->assertSessionHasErrors('payslip');

            $this->actingAs($manager)
                ->put(route('payroll.payslips.update', $lockedSlip), [
                    'reference' => $lockedSlip->reference,
                    'name' => 'Tampered Name',
                    'date_from' => $lockedSlip->date_from->toDateString(),
                    'date_to' => $lockedSlip->date_to->toDateString(),
                    'components_submitted' => '1',
                    'earnings' => [['name' => 'BASIC SALARY', 'amount' => '999999']],
                ])
                ->assertSessionHasErrors('payslip');

            $lockedSlip->refresh();
            $this->assertSame($originalName, $lockedSlip->name);
            $this->assertEquals($originalNet, (float) $lockedSlip->net_pay);
        }
    }

    public function test_batch_edit_syncs_dates_to_computed_children_without_prematurely_computing_drafts_and_blocks_locked_batches(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $this->seedPayrollSettings();

        PayrollSalaryRule::create([
            'name' => 'Basic Salary',
            'code' => 'BASIC',
            'sequence' => 10,
            'active' => true,
            'appears_on_payslip' => true,
            'condition_based_on' => 'Always True',
            'component_type' => 'earning',
            'calculation_type' => 'fixed',
            'fixed_amount' => 18000,
        ]);

        $draftEmployee = $this->createEmployee('DraftBatch', 'Sync');
        $computedEmployee = $this->createEmployee('ComputedBatch', 'Sync');

        // Draft batch with draft child slip: dates sync, status stays draft, no premature calculation/deduction linking
        $draftBatch = PayrollPayslipBatch::create([
            'name' => 'Draft Batch',
            'date_from' => '2026-04-01',
            'date_to' => '2026-04-30',
            'credit_note' => false,
            'state' => 'draft',
        ]);
        $draftChild = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $draftBatch->id,
            'employee_id' => $draftEmployee->id,
            'reference' => 'BATCH-SYNC-DRAFT',
            'name' => 'Salary Slip of DraftBatch Sync for April-2026',
            'date_from' => '2026-04-01',
            'date_to' => '2026-04-30',
            'status' => 'draft',
        ]);
        $mayDeductionDraft = PayrollDeduction::create([
            'employee_id' => $draftEmployee->id,
            'deduction_date' => '2026-05-10',
            'billing_month' => '2026-05',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 700,
            'amount' => 700,
            'currency_code' => 'INR',
            'status' => 'pending',
        ]);
        $mayDeductionComputed = PayrollDeduction::create([
            'employee_id' => $computedEmployee->id,
            'deduction_date' => '2026-05-10',
            'billing_month' => '2026-05',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 700,
            'amount' => 700,
            'currency_code' => 'INR',
            'status' => 'pending',
        ]);

        $this->actingAs($manager)->get(route('payroll.batches.edit', $draftBatch))->assertOk();

        $this->actingAs($manager)
            ->put(route('payroll.batches.update', $draftBatch), [
                'name' => 'May Draft Batch',
                'date_from' => '2026-05-01',
                'date_to' => '2026-05-31',
                'credit_note' => '1',
            ])
            ->assertRedirect(route('payroll.batches.show', $draftBatch))
            ->assertSessionHasNoErrors();

        $draftBatch->refresh();
        $draftChild->refresh();
        $this->assertSame('May Draft Batch', $draftBatch->name);
        $this->assertTrue($draftBatch->credit_note);
        $this->assertSame('2026-05-01', $draftChild->date_from->toDateString());
        $this->assertSame('2026-05-31', $draftChild->date_to->toDateString());
        $this->assertSame('draft', $draftChild->status);
        $this->assertNull($draftChild->calculated_at);
        $this->assertNull($mayDeductionDraft->fresh()->payroll_payslip_id);

        // Computed batch with computed child slip: dates sync and snapshot recomputes
        $computedBatch = PayrollPayslipBatch::create([
            'name' => 'Computed June Batch',
            'date_from' => '2026-06-01',
            'date_to' => '2026-06-30',
            'state' => 'computed',
        ]);
        $computedChild = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $computedBatch->id,
            'employee_id' => $computedEmployee->id,
            'reference' => 'BATCH-SYNC-COMP',
            'name' => 'Salary Slip of ComputedBatch Sync for June-2026',
            'date_from' => '2026-06-01',
            'date_to' => '2026-06-30',
            'status' => 'computed',
        ]);

        $this->actingAs($manager)
            ->put(route('payroll.batches.update', $computedBatch), [
                'name' => 'Computed May Batch',
                'date_from' => '2026-05-01',
                'date_to' => '2026-05-31',
            ])
            ->assertRedirect(route('payroll.batches.show', $computedBatch))
            ->assertSessionHasNoErrors();

        $computedChild->refresh();
        $this->assertSame('2026-05-01', $computedChild->date_from->toDateString());
        $this->assertSame('2026-05-31', $computedChild->date_to->toDateString());
        $this->assertEquals(18000.00, (float) $computedChild->gross_earnings);
        $this->assertEquals(700.00, (float) $computedChild->total_deductions);
        $this->assertEquals(17300.00, (float) $computedChild->net_pay);
        $this->assertSame($computedChild->id, $mayDeductionComputed->fresh()->payroll_payslip_id);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'payroll.batch.updated',
            'auditable_id' => $computedBatch->id,
        ]);

        // Approved and closed batches cannot be edited
        foreach (['approved', 'closed'] as $lockedState) {
            $lockedBatch = PayrollPayslipBatch::create([
                'name' => ucfirst($lockedState).' Batch',
                'date_from' => '2026-07-01',
                'date_to' => '2026-07-31',
                'state' => $lockedState,
            ]);

            $this->actingAs($manager)
                ->get(route('payroll.batches.edit', $lockedBatch))
                ->assertRedirect(route('payroll.batches.show', $lockedBatch))
                ->assertSessionHasErrors('batch');

            $this->actingAs($manager)
                ->put(route('payroll.batches.update', $lockedBatch), [
                    'name' => 'Tampered Batch',
                    'date_from' => '2026-07-01',
                    'date_to' => '2026-07-31',
                ])
                ->assertSessionHasErrors('batch');

            $this->assertSame(ucfirst($lockedState).' Batch', $lockedBatch->fresh()->name);
        }
    }

    public function test_rbac_enforcement_for_employee_payroll_view_manage_and_approve(): void
    {
        $employeeUser = $this->createUserWithRole('employee');
        $viewUser = $this->createUserWithRole('payroll.view');
        $manageUser = $this->createUserWithRole('payroll.manage');
        $approveUser = $this->createUserWithRole('payroll.approve');

        $employee = $this->createEmployee('Rbac', 'Subject', $employeeUser);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'is_active' => true,
        ]);

        $batch = PayrollPayslipBatch::create([
            'name' => 'RBAC Batch',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'state' => 'computed',
        ]);
        $computedSlip = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $batch->id,
            'employee_id' => $employee->id,
            'reference' => 'RBAC-COMP',
            'name' => 'RBAC Computed Slip',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'status' => 'computed',
        ]);
        $secondEmployee = $this->createEmployee('RbacTwo', 'Subject');
        $batchComputedSlip = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $batch->id,
            'employee_id' => $secondEmployee->id,
            'reference' => 'RBAC-BATCH-COMP',
            'name' => 'RBAC Batch Computed Slip',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'status' => 'computed',
        ]);
        $approvedSlip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'RBAC-APP',
            'name' => 'RBAC Approved Slip',
            'date_from' => '2026-07-01',
            'date_to' => '2026-07-31',
            'status' => 'approved',
        ]);

        // 1. Plain employee gets 403 on all admin payslip & batch routes
        $this->actingAs($employeeUser);
        $this->get(route('payroll.payslips.index'))->assertForbidden();
        $this->get(route('payroll.payslips.create'))->assertForbidden();
        $this->post(route('payroll.payslips.store'), [])->assertForbidden();
        $this->get(route('payroll.payslips.show', $computedSlip))->assertForbidden();
        $this->get(route('payroll.payslips.edit', $computedSlip))->assertForbidden();
        $this->put(route('payroll.payslips.update', $computedSlip), [])->assertForbidden();
        $this->delete(route('payroll.payslips.destroy', $computedSlip))->assertForbidden();
        $this->post(route('payroll.payslips.bulk-delete'), [])->assertForbidden();
        $this->post(route('payroll.payslips.compute', $computedSlip))->assertForbidden();
        $this->post(route('payroll.payslips.approve', $computedSlip))->assertForbidden();
        $this->post(route('payroll.payslips.close', $approvedSlip))->assertForbidden();
        $this->get(route('payroll.payslips.download', $computedSlip))->assertForbidden();
        $this->get(route('payroll.batches.index'))->assertForbidden();
        $this->get(route('payroll.batches.edit', $batch))->assertForbidden();
        $this->put(route('payroll.batches.update', $batch), [])->assertForbidden();
        $this->delete(route('payroll.batches.destroy', $batch))->assertForbidden();
        $this->post(route('payroll.batches.bulk-delete'), [])->assertForbidden();

        // 2. payroll.view can read index/show/download, gets 403 on create/edit/compute/approve/close/delete
        $this->actingAs($viewUser);
        $this->get(route('payroll.payslips.index'))->assertOk();
        $this->get(route('payroll.payslips.show', $computedSlip))->assertOk();
        $this->get(route('payroll.payslips.download', $computedSlip))->assertOk();
        $this->get(route('payroll.batches.index'))->assertOk();
        $this->get(route('payroll.batches.show', $batch))->assertOk();

        $this->get(route('payroll.payslips.create'))->assertForbidden();
        $this->post(route('payroll.payslips.store'), [])->assertForbidden();
        $this->get(route('payroll.payslips.edit', $computedSlip))->assertForbidden();
        $this->put(route('payroll.payslips.update', $computedSlip), [])->assertForbidden();
        $this->post(route('payroll.payslips.compute', $computedSlip))->assertForbidden();
        $this->post(route('payroll.payslips.approve', $computedSlip))->assertForbidden();
        $this->post(route('payroll.payslips.close', $approvedSlip))->assertForbidden();
        $this->delete(route('payroll.payslips.destroy', $computedSlip))->assertForbidden();
        $this->post(route('payroll.payslips.bulk-delete'), [])->assertForbidden();
        $this->get(route('payroll.batches.edit', $batch))->assertForbidden();
        $this->put(route('payroll.batches.update', $batch), [])->assertForbidden();
        $this->delete(route('payroll.batches.destroy', $batch))->assertForbidden();
        $this->post(route('payroll.batches.bulk-delete'), [])->assertForbidden();

        // 3. payroll.manage can create/edit/compute/delete, gets 403 on approve/close
        $this->actingAs($manageUser);
        $this->get(route('payroll.payslips.create'))->assertOk();
        $this->get(route('payroll.payslips.edit', $computedSlip))->assertOk();
        $this->get(route('payroll.batches.edit', $batch))->assertOk();
        $this->post(route('payroll.payslips.compute', $computedSlip))->assertRedirect();
        $this->post(route('payroll.payslips.approve', $computedSlip))->assertForbidden();
        $this->post(route('payroll.payslips.close', $approvedSlip))->assertForbidden();
        $this->post(route('payroll.batches.approve', $batch))->assertForbidden();
        $this->post(route('payroll.batches.close', $batch))->assertForbidden();

        // 4. payroll.approve can approve/close, gets 403 on create/edit/compute/delete/bulk-delete
        $this->actingAs($approveUser);
        $this->get(route('payroll.payslips.create'))->assertForbidden();
        $this->post(route('payroll.payslips.store'), [])->assertForbidden();
        $this->get(route('payroll.payslips.edit', $computedSlip))->assertForbidden();
        $this->put(route('payroll.payslips.update', $computedSlip), [])->assertForbidden();
        $this->post(route('payroll.payslips.compute', $computedSlip))->assertForbidden();
        $this->delete(route('payroll.payslips.destroy', $computedSlip))->assertForbidden();
        $this->post(route('payroll.payslips.bulk-delete'), [])->assertForbidden();
        $this->get(route('payroll.batches.edit', $batch))->assertForbidden();
        $this->put(route('payroll.batches.update', $batch), [])->assertForbidden();
        $this->delete(route('payroll.batches.destroy', $batch))->assertForbidden();
        $this->post(route('payroll.batches.bulk-delete'), [])->assertForbidden();

        $this->post(route('payroll.payslips.approve', $computedSlip))->assertRedirect();
        $this->assertSame('approved', $computedSlip->fresh()->status);

        $this->post(route('payroll.payslips.close', $computedSlip))->assertRedirect();
        $this->assertSame('done', $computedSlip->fresh()->status);

        $this->post(route('payroll.batches.approve', $batch))->assertRedirect();
        $this->assertSame('approved', $batch->fresh()->state);
        $this->assertSame('approved', $batchComputedSlip->fresh()->status);
        $this->assertSame('done', $computedSlip->fresh()->status);

        $this->post(route('payroll.batches.close', $batch))->assertRedirect();
        $this->assertSame('closed', $batch->fresh()->state);
        $this->assertSame('done', $batchComputedSlip->fresh()->status);
    }

    public function test_payslip_edit_allows_editing_every_field_including_header_employee_details_leave_totals_misc_ytd_and_footer(): void
    {
        $manager = $this->createUserWithRole('payroll.manage');
        $approver = $this->createUserWithRole('payroll.approve');
        $employeeUser = $this->createUserWithRole('employee');
        $this->seedPayrollSettings();

        $originalEmployee = $this->createEmployee('Original', 'Person', null, ['basic_salary' => 25000]);
        $targetEmployee = $this->createEmployee('Target', 'Person', $employeeUser, ['basic_salary' => 30000]);
        $duplicateOwner = $this->createEmployee('Duplicate', 'Owner', null, ['basic_salary' => 20000]);

        PayrollPayslip::create([
            'employee_id' => $duplicateOwner->id,
            'reference' => 'DUP-PERIOD-REF',
            'name' => 'Duplicate Owner Slip',
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
            'status' => 'draft',
        ]);

        $draftBatch = PayrollPayslipBatch::create([
            'name' => 'Editable November Batch',
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
            'state' => 'draft',
        ]);
        $lockedBatch = PayrollPayslipBatch::create([
            'name' => 'Closed November Batch',
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
            'state' => 'closed',
        ]);

        // Create with action=compute_edit redirects straight to edit screen
        $createResponse = $this->actingAs($manager)->post(route('payroll.payslips.store'), [
            'employee_id' => $originalEmployee->id,
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
            'action' => 'compute_edit',
        ]);

        $payslip = PayrollPayslip::where('employee_id', $originalEmployee->id)->firstOrFail();
        $createResponse->assertRedirect(route('payroll.payslips.edit', $payslip));

        // Edit page renders all 8 editable sections
        $this->actingAs($manager)
            ->get(route('payroll.payslips.edit', $payslip))
            ->assertOk()
            ->assertSee('1. Payslip Record')
            ->assertSee('2. Company Header')
            ->assertSee('3. Employee Details')
            ->assertSee('4. Attendance Summary')
            ->assertSee('5. Leave Summary')
            ->assertSee('6. Earnings, Deductions')
            ->assertSee('7. Employer Contributions')
            ->assertSee('8. Year-to-Date (YTD) Summary')
            ->assertSee('Timesheet Hours')
            ->assertSee('Footer Notice');

        // Reassigning employee to one that already has a slip in same period is rejected
        $this->actingAs($manager)
            ->put(route('payroll.payslips.update', $payslip), [
                'employee_id' => $duplicateOwner->id,
                'reference' => $payslip->reference,
                'name' => $payslip->name,
                'date_from' => '2026-11-01',
                'date_to' => '2026-11-30',
            ])
            ->assertSessionHasErrors('date_from');

        // Attaching to a closed batch is rejected
        $this->actingAs($manager)
            ->put(route('payroll.payslips.update', $payslip), [
                'employee_id' => $targetEmployee->id,
                'payroll_payslip_batch_id' => $lockedBatch->id,
                'batch_submitted' => '1',
                'reference' => $payslip->reference,
                'name' => $payslip->name,
                'date_from' => '2026-11-01',
                'date_to' => '2026-11-30',
            ])
            ->assertSessionHasErrors('payroll_payslip_batch_id');

        // Full update editing every single payslip section & field
        $this->actingAs($manager)
            ->put(route('payroll.payslips.update', $payslip), [
                'employee_id' => $targetEmployee->id,
                'payroll_payslip_batch_id' => $draftBatch->id,
                'batch_submitted' => '1',
                'reference' => 'FULL-EDIT-99',
                'name' => 'Custom Full Edit Payslip',
                'date_from' => '2026-11-01',
                'date_to' => '2026-11-30',
                'notes' => 'Custom full override note',
                'company' => [
                    'name' => 'Custom Override Corp',
                    'address' => '42 Custom Street, Bengaluru',
                    'logo_text' => 'COC',
                    'use_text_logo' => '1',
                ],
                'currency' => [
                    'code' => 'USD',
                    'symbol' => '$',
                ],
                'period' => [
                    'title' => 'Special November 2026 Payout',
                    'from' => '01-Nov-2026',
                    'to' => '30-Nov-2026',
                    'fy_heading' => 'YTD Custom Heading FY26',
                ],
                'footer' => 'Custom approved footer statement.',
                'employee_details_manual' => '1',
                'employee_details' => [
                    'left' => [
                        'Employee Name' => 'Target Person Edited',
                        "Father's Name" => 'Senior Person',
                        'PAN' => 'ABCDE1234F',
                        'PF A/c No' => 'PF-9988',
                        'Designation' => 'Principal Engineer',
                        'Gender' => 'Female',
                        'Address (Permanent)' => '100 Residency Road',
                        'E-Mail' => 'target.edited@example.test',
                        'Aadhaar No.' => '1234-5678-9012',
                    ],
                    'right' => [
                        'Employee Code' => 'EMP-999',
                        'DOJ' => '01/04/2023',
                        'Bank A/c No.' => '9876543210',
                        'ESI A/c No' => 'ESI-4455',
                        'Bank Name' => 'HDFC Bank',
                        'Resignation Date' => '31/12/2026',
                        'DOB' => '15/08/1995',
                        'UAN' => '100200300400',
                        'Mobile' => '+91-9999999999',
                    ],
                ],
                'attendance' => [
                    'Total Paid Days' => '30',
                    'Paid Holidays' => '2',
                    'LWP' => '1',
                    'Present Days' => '22',
                    'Weekly-Off' => '4',
                    'Working Days' => '26',
                    'Net Paid Days' => '29',
                    'Paid Leaves' => '1',
                    'Timesheet Hours' => '176.5',
                ],
                'leave_rows_submitted' => '1',
                'leave_rows' => [
                    [
                        'type' => 'PL',
                        'eligible' => '18',
                        'carried_forward' => '3',
                        'availed' => '2',
                        'previous_used' => '4',
                        'total_availed' => '6',
                        'closing_balance' => '15',
                    ],
                    [
                        'type' => 'SL',
                        'eligible' => '6',
                        'carried_forward' => '0',
                        'availed' => '1',
                        'previous_used' => '0',
                        'total_availed' => '1',
                        'closing_balance' => '5',
                    ],
                ],
                'components_submitted' => '1',
                'earnings' => [
                    ['name' => 'BASIC', 'amount' => '35000'],
                    ['name' => 'HRA', 'amount' => '15000'],
                ],
                'deductions' => [
                    ['name' => 'TDS', 'amount' => '2500'],
                ],
                'employer_contributions' => [
                    ['name' => 'EMPLOYER EPF', 'amount' => '1800'],
                ],
                'totals_manual' => [
                    'gross_earnings' => '0',
                    'total_deductions' => '0',
                    'net_pay' => '1',
                    'net_pay_words' => '1',
                    'employer_contribution' => '0',
                    'total_ctc' => '1',
                    'total_ctc_words' => '1',
                ],
                'totals_baseline' => [
                    'gross_earnings' => '25000.00',
                    'total_deductions' => '0.00',
                    'net_pay' => '25000.00',
                    'net_pay_words' => 'Twenty Five Thousand Only',
                    'employer_contribution' => '0.00',
                    'total_ctc' => '25000.00',
                    'total_ctc_words' => 'Twenty Five Thousand Only',
                ],
                'totals' => [
                    'gross_earnings' => '25000.00',
                    'total_deductions' => '0.00',
                    'net_pay' => '47000.00',
                    'net_pay_words' => 'Forty Seven Thousand Dollars Manual',
                    'employer_contribution' => '0.00',
                    'total_ctc' => '52000.00',
                    'total_ctc_words' => 'Fifty Two Thousand Dollars Manual',
                ],
                'miscellaneous_submitted' => '1',
                'miscellaneous_manual' => '1',
                'miscellaneous' => [
                    ['label' => 'MONTHLY CTC', 'amount' => '52000'],
                    ['label' => 'CUSTOM PERK', 'amount' => '1250'],
                ],
                'ytd_submitted' => '1',
                'ytd_manual' => '1',
                'ytd_earnings' => [
                    ['name' => 'BASIC', 'amount' => '280000'],
                ],
                'ytd_deductions' => [
                    ['name' => 'TDS', 'amount' => '20000'],
                ],
                'ytd_totals_manual' => [
                    'gross_earnings' => '0',
                    'gross_deductions' => '0',
                    'net_pay' => '1',
                    'net_pay_words' => '1',
                ],
                'ytd_totals_baseline' => [
                    'gross_earnings' => '0.00',
                    'gross_deductions' => '0.00',
                    'net_pay' => '0.00',
                    'net_pay_words' => '',
                ],
                'ytd_totals' => [
                    'gross_earnings' => '0.00',
                    'gross_deductions' => '0.00',
                    'net_pay' => '259500.00',
                    'net_pay_words' => 'Two Lakh Fifty Nine Thousand Five Hundred Manual',
                ],
                'action' => 'save',
            ])
            ->assertRedirect(route('payroll.payslips.show', $payslip))
            ->assertSessionHasNoErrors();

        $payslip->refresh();
        $snap = $payslip->calculation_snapshot;

        $this->assertSame($targetEmployee->id, $payslip->employee_id);
        $this->assertSame($draftBatch->id, $payslip->payroll_payslip_batch_id);
        $this->assertSame('FULL-EDIT-99', $payslip->reference);
        $this->assertSame('Custom Full Edit Payslip', $payslip->name);
        $this->assertSame('Custom full override note', $payslip->notes);

        $this->assertSame('Custom Override Corp', $snap['company']['name']);
        $this->assertSame('42 Custom Street, Bengaluru', $snap['company']['address']);
        $this->assertSame('COC', $snap['company']['logo_text']);
        $this->assertTrue($snap['company']['use_text_logo']);
        $this->assertSame('USD', $snap['currency']['code']);
        $this->assertSame('$', $snap['currency']['symbol']);
        $this->assertSame('Special November 2026 Payout', $snap['period']['title']);
        $this->assertSame('01-Nov-2026', $snap['period']['from']);
        $this->assertSame('30-Nov-2026', $snap['period']['to']);
        $this->assertSame('YTD Custom Heading FY26', $snap['period']['fy_heading']);
        $this->assertSame('Custom approved footer statement.', $snap['footer']);

        $this->assertSame('Target Person Edited', $snap['employee']['left']['Employee Name']);
        $this->assertSame('ABCDE1234F', $snap['employee']['left']['PAN']);
        $this->assertSame('EMP-999', $snap['employee']['right']['Employee Code']);
        $this->assertSame('HDFC Bank', $snap['employee']['right']['Bank Name']);

        $this->assertEquals(176.5, $snap['attendance']['Timesheet Hours']);
        $this->assertEquals(22, $snap['attendance']['Present Days']);
        $this->assertCount(2, $snap['leave_rows']);
        $this->assertSame('SL', $snap['leave_rows'][1]['type']);
        $this->assertEquals(15, $snap['leave_rows'][0]['closing_balance']);

        $this->assertEquals(50000.00, (float) $payslip->gross_earnings);
        $this->assertEquals(2500.00, (float) $payslip->total_deductions);
        $this->assertEquals(47000.00, (float) $payslip->net_pay);
        $this->assertEquals(1800.00, (float) $payslip->employer_contribution);
        $this->assertEquals(52000.00, (float) $payslip->total_ctc);
        $this->assertSame('Forty Seven Thousand Dollars Manual', $snap['totals']['net_pay_words']);
        $this->assertSame('Fifty Two Thousand Dollars Manual', $snap['totals']['total_ctc_words']);

        $this->assertSame('CUSTOM PERK', $snap['miscellaneous'][1]['label']);
        $this->assertEquals(1250.00, $snap['miscellaneous'][1]['amount']);

        $this->assertEquals(280000.00, $snap['ytd_totals']['gross_earnings']);
        $this->assertEquals(20000.00, $snap['ytd_totals']['gross_deductions']);
        $this->assertEquals(259500.00, $snap['ytd_totals']['net_pay']);
        $this->assertSame('Two Lakh Fifty Nine Thousand Five Hundred Manual', $snap['ytd_totals']['net_pay_words']);

        // Show page, employee portal, and PDF downloads preserve all custom edits
        $this->actingAs($manager)
            ->get(route('payroll.payslips.show', $payslip))
            ->assertOk()
            ->assertSee('Custom Override Corp')
            ->assertSee('Special November 2026 Payout')
            ->assertSee('Target Person Edited')
            ->assertSee('ABCDE1234F')
            ->assertSee('CUSTOM PERK')
            ->assertSee('YTD Custom Heading FY26')
            ->assertSee('Custom approved footer statement.');

        $this->actingAs($manager)
            ->get(route('payroll.payslips.download', $payslip))
            ->assertOk();

        $this->actingAs($approver)->post(route('payroll.payslips.approve', $payslip))->assertRedirect();

        $this->actingAs($employeeUser)
            ->get(route('employee.payslips.show', $payslip))
            ->assertOk()
            ->assertSee('Custom Override Corp')
            ->assertSee('Target Person Edited')
            ->assertSee('Custom approved footer statement.');

        $this->actingAs($employeeUser)
            ->get(route('employee.payslips.download', $payslip))
            ->assertOk();
    }
}
