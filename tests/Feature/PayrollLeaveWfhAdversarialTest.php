<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanInstallment;
use App\Models\EmployeeWorkInformation;
use App\Models\LeaveDeduction;
use App\Models\LeavePendingWork;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
use App\Models\LoanSetting;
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
use App\Models\WorkFromHomeDay;
use App\Services\LeaveBalanceService;
use App\Services\Payroll\PayslipSettlementService;
use App\Services\Payroll\PayslipSnapshotService;
use App\Services\WorkFromHomePolicyService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PayrollLeaveWfhAdversarialTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createEmployeeWithUser(
        string $email,
        string $firstName,
        string $lastName,
        ?Company $company = null,
        ?Employee $reportingManager = null,
        array $modulePermissions = [],
        float $annualLeaveDays = 5,
    ): array {
        $user = User::factory()->create([
            'email' => $email,
            'access_level' => 'employee',
            'module_permissions' => $modulePermissions,
        ]);

        $employee = Employee::create([
            'user_id' => $user->id,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'is_active' => true,
            'additional_info' => ['annual_leave_days' => $annualLeaveDays],
        ]);

        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'company_id' => $company?->id,
            'reporting_manager_id' => $reportingManager?->id,
            'is_active' => true,
        ]);

        return [$user, $employee];
    }

    private function seedPayslipInfrastructure(Employee $employee, float $basicAmount = 26000): void
    {
        PayrollSetting::firstOrCreate([], [
            'default_currency_code' => 'INR',
            'default_working_days_per_month' => 26,
            'default_working_hours_per_day' => 8,
        ]);

        LoanSetting::firstOrCreate([], [
            'default_currency_code' => 'INR',
            'default_loan_amount' => 6000,
            'minimum_loan_amount' => 1,
            'default_installments' => 3,
            'approval_required' => true,
            'default_payment_method' => 'salary_deduction',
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
            ['reference' => 'ADV-STD'],
            ['name' => 'Adversarial Test Structure', 'salary_rules_count' => 1]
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
            'contract_name' => 'Adv Contract',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'salary_structure' => 'ADV-STD',
            'state' => 'running',
        ]);
    }

    public function test_leave_super_admin_reassigns_employee_crosses_financial_year_and_toggles_paid_unpaid(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 9, 0, 0, 'Asia/Kolkata'));
        LeaveSetting::firstOrCreate([], ['annual_leave_days' => 12, 'approval_required' => true]);

        $paidType = LeaveType::firstOrCreate(
            ['name' => 'Casual Leave'],
            ['approval' => 'By Employee Manager', 'color' => '#6f5b9a', 'is_paid' => true, 'default_days' => 12]
        );
        $unpaidType = LeaveType::firstOrCreate(
            ['name' => 'Unpaid Leave'],
            ['approval' => 'By Employee Manager', 'color' => '#64748b', 'is_paid' => false, 'default_days' => 0]
        );

        $company = Company::create(['name' => 'Adv Co', 'is_active' => true]);
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        [, $empA] = $this->createEmployeeWithUser('adv-emp-a@example.test', 'Emp', 'A', $company, null, [], 5);
        [, $empB] = $this->createEmployeeWithUser('adv-emp-b@example.test', 'Emp', 'B', $company, null, [], 2);

        $balanceService = app(LeaveBalanceService::class);

        // Give Emp B an existing 1-day approved leave in FY 2026 (leaving 1 day remaining)
        LeaveRequest::create([
            'employee_id' => $empB->id,
            'leave_type_id' => $paidType->id,
            'company_id' => $company->id,
            'from_date' => '2026-08-03',
            'to_date' => '2026-08-03',
            'duration_days' => 1,
            'duration_hours' => 8,
            'remaining_legal_leaves' => 1,
            'status' => 'approved',
        ]);

        // Emp A has a 3-day approved paid leave (leaving 2 days remaining)
        $leave = LeaveRequest::create([
            'employee_id' => $empA->id,
            'leave_type_id' => $paidType->id,
            'company_id' => $company->id,
            'from_date' => '2026-08-10',
            'to_date' => '2026-08-12',
            'duration_days' => 3,
            'duration_hours' => 24,
            'remaining_legal_leaves' => 2,
            'description' => 'Emp A leave',
            'status' => 'approved',
        ]);

        LeavePendingWork::create([
            'leave_request_id' => $leave->id,
            'task' => 'Deploy',
            'project' => 'HRMS',
            'description' => 'Handover',
        ]);

        $this->actingAs($admin);

        // Reassigning 3-day approved paid leave to Emp B (who only has 1 day remaining) fails
        $this->put(route('leaves.requests.update', $leave), [
            'employee_id' => $empB->id,
            'leave_type_id' => $paidType->id,
            'company_id' => $company->id,
            'from_date' => '2026-08-10',
            'to_date' => '2026-08-12',
            'description' => 'Too many days for Emp B',
        ])->assertSessionHasErrors('from_date');
        $this->assertSame($empA->id, $leave->fresh()->employee_id);

        // Reassigning shortened 1-day approved paid leave to Emp B succeeds -> Emp A restored to 5.0, Emp B drops to 0.0
        $this->put(route('leaves.requests.update', $leave), [
            'employee_id' => $empB->id,
            'leave_type_id' => $paidType->id,
            'company_id' => $company->id,
            'from_date' => '2026-08-10',
            'to_date' => '2026-08-10',
            'description' => 'Reassigned 1 day to Emp B',
        ])->assertRedirect(route('leaves.requests.show', $leave));

        $this->assertSame($empB->id, $leave->fresh()->employee_id);
        $this->assertSame(5.0, $balanceService->remainingLeaveDays($empA, 2026));
        $this->assertSame(0.0, $balanceService->remainingLeaveDays($empB, 2026));

        // Convert Emp B's reassigned approved leave from paid -> unpaid -> Emp B restored to 1.0
        $this->put(route('leaves.requests.update', $leave), [
            'employee_id' => $empB->id,
            'leave_type_id' => $unpaidType->id,
            'company_id' => $company->id,
            'from_date' => '2026-08-10',
            'to_date' => '2026-08-12',
            'description' => 'Converted to unpaid',
        ])->assertRedirect(route('leaves.requests.show', $leave));

        $this->assertSame(1.0, $balanceService->remainingLeaveDays($empB, 2026));

        // Convert back unpaid -> paid & move across FY boundary into FY 2027 (2027-04-05..2027-04-06 = 2 days)
        // Emp B has 2.0 days available in FY 2027 while FY 2026 stays at 1.0
        $this->put(route('leaves.requests.update', $leave), [
            'employee_id' => $empB->id,
            'leave_type_id' => $paidType->id,
            'company_id' => $company->id,
            'from_date' => '2027-04-05',
            'to_date' => '2027-04-06',
            'description' => 'Moved to FY 2027 as paid',
        ])->assertRedirect(route('leaves.requests.show', $leave));

        $this->assertSame(1.0, $balanceService->remainingLeaveDays($empB, 2026));
        $this->assertSame(0.0, $balanceService->remainingLeaveDays($empB, 2027));

        // Delete approved leave with PendingWork & AuditLog -> cleans pending works, logs leave.deleted, restores FY 2027 balance
        $leaveId = $leave->id;
        $this->delete(route('leaves.requests.destroy', $leave))
            ->assertRedirect(route('leaves.requests'));

        $this->assertDatabaseMissing('leave_requests', ['id' => $leaveId]);
        $this->assertDatabaseMissing('leave_pending_works', ['leave_request_id' => $leaveId]);
        $this->assertSame(2.0, $balanceService->remainingLeaveDays($empB, 2027));
        $this->assertSame(1, AuditLog::where('event', 'leave.deleted')->where('auditable_id', $leaveId)->count());
    }

    public function test_leave_submit_auto_approves_when_approval_not_required(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 9, 0, 0, 'Asia/Kolkata'));
        LeaveSetting::query()->delete();
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => false]);

        $paidType = LeaveType::firstOrCreate(
            ['name' => 'Casual Leave'],
            ['approval' => 'By Employee Manager', 'color' => '#6f5b9a', 'is_paid' => true, 'default_days' => 12]
        );
        $company = Company::create(['name' => 'Auto Co', 'is_active' => true]);
        [$empUser, $employee] = $this->createEmployeeWithUser('auto-leave@example.test', 'Auto', 'Leave', $company, null, [], 5);

        $draft = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $paidType->id,
            'company_id' => $company->id,
            'from_date' => '2026-08-10',
            'to_date' => '2026-08-11',
            'duration_days' => 2,
            'duration_hours' => 16,
            'remaining_legal_leaves' => 5,
            'status' => 'draft',
        ]);

        $this->actingAs($empUser)
            ->post(route('leaves.requests.submit', $draft))
            ->assertRedirect(route('leaves.requests.show', $draft));

        $draft->refresh();
        $this->assertSame('approved', $draft->status);
        $this->assertNotNull($draft->approved_at);
        $this->assertEquals(3.0, (float) $draft->remaining_legal_leaves);
        $this->assertSame(3.0, app(LeaveBalanceService::class)->remainingLeaveDays($employee, 2026));
    }

    public function test_payroll_reimbursement_delete_with_attachment_and_multiple_payslips(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $company = Company::create(['name' => 'Rmb Co', 'is_active' => true]);
        [$empUser, $employee] = $this->createEmployeeWithUser('rmb-multi@example.test', 'Multi', 'Claim', $company);
        $this->seedPayslipInfrastructure($employee, 26000);

        // 1. Upload reimbursement with attachment file, then employee deletes it -> 404 on download
        $file = UploadedFile::fake()->create('receipt.pdf', 120, 'application/pdf');
        $this->actingAs($empUser)->post(route('payroll.reimbursements.store'), [
            'title' => 'Client Travel',
            'category' => 'Travel',
            'expense_date' => '2026-08-05',
            'amount' => 950,
            'document' => $file,
        ])->assertRedirect();

        $uploadedClaim = PayrollReimbursement::firstOrFail();
        Storage::disk('local')->assertExists($uploadedClaim->document_path);

        $this->actingAs($empUser)
            ->delete(route('payroll.reimbursements.destroy', $uploadedClaim))
            ->assertRedirect(route('payroll.reimbursements.index'));
        $this->assertSoftDeleted('payroll_reimbursements', ['id' => $uploadedClaim->id]);

        $this->actingAs($admin)
            ->get(route('payroll.reimbursements.download', $uploadedClaim))
            ->assertNotFound();

        // 2. Approved August reimbursement included in TWO computed August payslips -> deleting recomputes BOTH
        $augClaim = PayrollReimbursement::create([
            'reimbursement_number' => 'RMB/ADV-001',
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'title' => 'August Internet',
            'category' => 'Internet',
            'expense_date' => '2026-08-12',
            'amount' => 1500,
            'currency_code' => 'INR',
            'status' => 'approved',
        ]);

        // Also an unrelated July approved payslip (must NOT block August claim deletion)
        $julyBatch = PayrollPayslipBatch::create(['name' => 'July Batch', 'date_from' => '2026-07-01', 'date_to' => '2026-07-31', 'state' => 'draft']);
        $this->actingAs($admin)->post(route('payroll.batches.compute', $julyBatch));
        $julySlip = PayrollPayslip::where('payroll_payslip_batch_id', $julyBatch->id)->firstOrFail();
        $julySlip->update(['status' => 'approved']);

        $augBatch1 = PayrollPayslipBatch::create(['name' => 'Aug Batch 1', 'date_from' => '2026-08-01', 'date_to' => '2026-08-31', 'state' => 'draft']);
        $augBatch2 = PayrollPayslipBatch::create(['name' => 'Aug Batch 2', 'date_from' => '2026-08-01', 'date_to' => '2026-08-31', 'state' => 'draft']);
        $this->actingAs($admin)->post(route('payroll.batches.compute', $augBatch1));
        $this->actingAs($admin)->post(route('payroll.batches.compute', $augBatch2));

        $slip1 = PayrollPayslip::where('payroll_payslip_batch_id', $augBatch1->id)->firstOrFail();
        $slip2 = PayrollPayslip::where('payroll_payslip_batch_id', $augBatch2->id)->firstOrFail();
        $this->assertEquals(27500.00, (float) $slip1->gross_earnings);
        $this->assertEquals(27500.00, (float) $slip2->gross_earnings);

        $this->actingAs($admin)
            ->delete(route('payroll.reimbursements.destroy', $augClaim))
            ->assertRedirect(route('payroll.reimbursements.index'));

        $this->assertSoftDeleted('payroll_reimbursements', ['id' => $augClaim->id]);
        $this->assertEquals(26000.00, (float) $slip1->fresh()->gross_earnings);
        $this->assertEquals(26000.00, (float) $slip2->fresh()->gross_earnings);

        // 3. Approved reimbursement in one computed payslip AND one approved payslip -> blocked, computed untouched
        $lockedClaim = PayrollReimbursement::create([
            'reimbursement_number' => 'RMB/ADV-002',
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'title' => 'Meals',
            'category' => 'Meals',
            'expense_date' => '2026-08-18',
            'amount' => 600,
            'currency_code' => 'INR',
            'status' => 'approved',
        ]);

        $snapshots = app(PayslipSnapshotService::class);
        $snapshots->persist($slip1->fresh());
        $snapshots->persist($slip2->fresh());
        $slip2->update(['status' => 'approved']);

        $this->actingAs($admin)
            ->delete(route('payroll.reimbursements.destroy', $lockedClaim))
            ->assertSessionHasErrors('status');

        $this->assertNotSoftDeleted('payroll_reimbursements', ['id' => $lockedClaim->id]);
        $this->assertEquals(26600.00, (float) $slip1->fresh()->gross_earnings);
    }

    public function test_payroll_deduction_waived_linked_to_payslip_and_unlinked_sibling_recomputation(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $company = Company::create(['name' => 'Ded Co', 'is_active' => true]);
        [, $employee] = $this->createEmployeeWithUser('ded-multi@example.test', 'Ded', 'Multi', $company);
        $this->seedPayslipInfrastructure($employee, 26000);

        $d1 = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'deduction_date' => '2026-08-05',
            'billing_month' => '2026-08',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 1000,
            'amount' => 1000,
            'currency_code' => 'INR',
            'status' => 'pending',
            'reason' => 'D1',
        ]);

        $batch = PayrollPayslipBatch::create(['name' => 'Aug Ded Batch', 'date_from' => '2026-08-01', 'date_to' => '2026-08-31', 'state' => 'draft']);
        $this->actingAs($admin)->post(route('payroll.batches.compute', $batch));
        $payslip = PayrollPayslip::where('payroll_payslip_batch_id', $batch->id)->firstOrFail();

        $this->assertSame($payslip->id, $d1->fresh()->payroll_payslip_id);
        $this->assertEquals(25000.00, (float) $payslip->net_pay);

        // Waiving D1 preserves payroll_payslip_id; if payslip is approved, deleting waived D1 is blocked
        $this->actingAs($admin)->post(route('payroll.deductions.waive', $d1));
        $this->assertSame('waived', $d1->fresh()->status);
        $this->assertSame($payslip->id, $d1->fresh()->payroll_payslip_id);

        $payslip->update(['status' => 'approved']);
        $this->actingAs($admin)
            ->delete(route('payroll.deductions.destroy', $d1))
            ->assertSessionHasErrors('status');
        $this->assertDatabaseHas('payroll_deductions', ['id' => $d1->id]);

        // Revert payslip to computed; deleting waived D1 succeeds and links/computes any newly added pending D2 cleanly
        $payslip->update(['status' => 'computed']);
        $d2 = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'deduction_date' => '2026-08-15',
            'billing_month' => '2026-08',
            'source_type' => 'wfh_excess',
            'salary_debit_days' => 1,
            'daily_rate' => 500,
            'amount' => 500,
            'currency_code' => 'INR',
            'status' => 'pending',
            'reason' => 'D2',
        ]);

        $this->actingAs($admin)
            ->delete(route('payroll.deductions.destroy', $d1))
            ->assertRedirect(route('payroll.deductions.index'));

        $this->assertDatabaseMissing('payroll_deductions', ['id' => $d1->id]);
        $this->assertSame($payslip->id, $d2->fresh()->payroll_payslip_id);
        $this->assertEquals(500.00, (float) $payslip->fresh()->total_deductions);
        $this->assertEquals(25500.00, (float) $payslip->fresh()->net_pay);
    }

    public function test_deleting_loan_with_pending_installments_excludes_installments_from_repayments_and_payslip_settlement(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $company = Company::create(['name' => 'Loan Co', 'is_active' => true]);
        [, $employee] = $this->createEmployeeWithUser('loan-pending-inst@example.test', 'Loan', 'Inst', $company);
        $this->seedPayslipInfrastructure($employee, 26000);

        $loan = EmployeeLoan::create([
            'loan_number' => 'LO/PEND-0001',
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'request_date' => '2026-08-01',
            'loan_amount' => 4000,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-08-15',
            'currency_code' => 'INR',
            'status' => 'approved',
            'total_amount' => 4000,
            'total_paid_amount' => 0,
            'balance_amount' => 4000,
        ]);

        $inst1 = EmployeeLoanInstallment::create([
            'employee_loan_id' => $loan->id,
            'installment_no' => 1,
            'payment_date' => '2026-08-15',
            'amount' => 2000,
            'paid_amount' => 0,
            'remaining_amount' => 2000,
            'status' => 'pending',
        ]);
        $inst2 = EmployeeLoanInstallment::create([
            'employee_loan_id' => $loan->id,
            'installment_no' => 2,
            'payment_date' => '2026-09-15',
            'amount' => 2000,
            'paid_amount' => 0,
            'remaining_amount' => 2000,
            'status' => 'pending',
        ]);

        // Compute August payslip while loan is approved (picks up $inst1)
        $batch = PayrollPayslipBatch::create(['name' => 'Aug Loan Batch', 'date_from' => '2026-08-01', 'date_to' => '2026-08-31', 'state' => 'draft']);
        $this->actingAs($admin)->post(route('payroll.batches.compute', $batch));
        $payslip = PayrollPayslip::where('payroll_payslip_batch_id', $batch->id)->firstOrFail();
        $this->assertContains($inst1->id, $payslip->calculation_snapshot['integrated']['loan_installment_ids'] ?? []);

        // Cancel then delete the unpaid loan (which still has 2 pending installment rows)
        $this->actingAs($admin)->post(route('loans.cancel', $loan))->assertSessionHas('status', 'Loan cancelled.');
        $this->actingAs($admin)->delete(route('loans.destroy', $loan))->assertRedirect(route('loans.index'));

        $this->assertSoftDeleted('employee_loans', ['id' => $loan->id]);

        // Repayments listing excludes soft-deleted loan installments, and repayment endpoint returns 404
        $this->actingAs($admin)->get(route('loans.repayments.index'))
            ->assertOk()
            ->assertDontSee('LO/PEND-0001');

        $this->actingAs($admin)->post(route('loans.installments.repayments.store', $inst1), [
            'amount' => 100,
            'paid_date' => '2026-08-20',
        ])->assertNotFound();

        // Settling the pre-computed payslip safely skips the deleted loan installment without crashing or marking it paid
        app(PayslipSettlementService::class)->settlePayslip($payslip->fresh(), $admin);
        $this->assertSame('pending', $inst1->fresh()->status);
        $this->assertEquals(0.0, (float) $inst1->fresh()->paid_amount);
        $this->assertSame('pending', $inst2->fresh()->status);

        // Freshly computed batch does not include deleted loan installments
        $batch2 = PayrollPayslipBatch::create(['name' => 'Aug Loan Batch 2', 'date_from' => '2026-08-01', 'date_to' => '2026-08-31', 'state' => 'draft']);
        $this->actingAs($admin)->post(route('payroll.batches.compute', $batch2));
        $payslip2 = PayrollPayslip::where('payroll_payslip_batch_id', $batch2->id)->firstOrFail();
        $this->assertSame([], $payslip2->calculation_snapshot['integrated']['loan_installment_ids'] ?? []);
        $this->assertEquals(26000.00, (float) $payslip2->net_pay);
    }

    public function test_wfh_month_boundary_4_to_2_and_2_to_4_refused_edits_and_excess_deduction_attendance_interactions(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 9, 0, 0, 'Asia/Kolkata')); // Monday
        LeaveSetting::firstOrCreate([], ['annual_leave_days' => 12, 'approval_required' => true]);
        $wfhType = LeaveType::firstOrCreate(
            ['code' => LeaveType::WORK_FROM_HOME_CODE],
            ['name' => 'Work From Home', 'is_paid' => false]
        );

        $company = Company::create(['name' => 'WFH Adv Co', 'is_active' => true]);
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        [, $srManager] = $this->createEmployeeWithUser('wfh-adv-mgr@example.test', 'Sr', 'Mgr', $company);
        [$empUser, $employee] = $this->createEmployeeWithUser('wfh-adv-emp@example.test', 'Wfh', 'Emp', $company, $srManager);

        // Existing 2 approved intimation days in August (Aug 03, Aug 04)
        $augInitial = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $wfhType->id,
            'company_id' => $company->id,
            'from_date' => '2026-08-03',
            'to_date' => '2026-08-04',
            'requested_dates' => ['2026-08-03', '2026-08-04'],
            'duration_days' => 2,
            'duration_hours' => 16,
            'status' => 'approved',
            'wfh_tier' => 'intimation',
            'intimated_to_employee_id' => $srManager->id,
            'intimated_at' => now(),
            'requested_at' => now(),
            'approved_at' => now(),
            'approved_by' => 'Admin',
        ]);
        foreach (['2026-08-03', '2026-08-04'] as $d) {
            WorkFromHomeDay::create([
                'leave_request_id' => $augInitial->id,
                'employee_id' => $employee->id,
                'wfh_date' => $d,
                'billing_month' => '2026-08',
                'tier' => 'intimation',
                'status' => 'intimated',
                'sr_manager_id' => $srManager->id,
                'applied_at' => now(),
            ]);
        }

        // Approved second request edited by super_admin across month boundary (Aug 31, Sep 01, Sep 02)
        // Aug 31 is day 3 in August -> sr_manager_approval/approved; Sep 01 & Sep 02 are days 1-2 in Sept -> intimation/intimated
        $crossMonth = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $wfhType->id,
            'company_id' => $company->id,
            'from_date' => '2026-09-01',
            'to_date' => '2026-09-02',
            'requested_dates' => ['2026-09-01', '2026-09-02'],
            'duration_days' => 2,
            'duration_hours' => 16,
            'status' => 'approved',
            'wfh_tier' => 'intimation',
            'intimated_to_employee_id' => $srManager->id,
            'intimated_at' => now(),
            'requested_at' => now(),
            'approved_at' => now(),
            'approved_by' => 'Admin',
        ]);
        WorkFromHomeDay::create([
            'leave_request_id' => $crossMonth->id,
            'employee_id' => $employee->id,
            'wfh_date' => '2026-09-01',
            'billing_month' => '2026-09',
            'tier' => 'intimation',
            'status' => 'intimated',
            'sr_manager_id' => $srManager->id,
        ]);

        $this->actingAs($admin)
            ->put(route('work-from-home.requests.update', $crossMonth), [
                'employee_id' => $employee->id,
                'company_id' => $company->id,
                'specific_dates' => ['2026-08-31', '2026-09-01', '2026-09-02'],
                'description' => 'Cross month boundary edit',
            ])->assertRedirect(route('work-from-home.requests.show', $crossMonth));

        $crossMonth->refresh();
        $this->assertSame('sr_manager_approval', $crossMonth->wfh_tier);
        $this->assertNull($crossMonth->intimated_to_employee_id);
        $days = $crossMonth->wfhDays()->orderBy('wfh_date')->get();
        $this->assertSame(['2026-08-31', '2026-09-01', '2026-09-02'], $days->pluck('wfh_date')->map->toDateString()->all());
        $this->assertSame(['sr_manager_approval', 'intimation', 'intimation'], $days->pluck('tier')->all());
        $this->assertSame(['approved', 'intimated', 'intimated'], $days->pluck('status')->all());

        // Edit September standalone request from 2 days -> 4 days (exceeds 4 because Sep 01-02 already used = 2+4=6 -> rejected!)
        // Wait: 2 more days in September (Sep 03, Sep 04) + Sep 01, Sep 02 = 4 total in Sept -> allowed, then 4 -> 2
        $sepRequest = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $wfhType->id,
            'company_id' => $company->id,
            'from_date' => '2026-09-03',
            'to_date' => '2026-09-04',
            'requested_dates' => ['2026-09-03', '2026-09-04'],
            'duration_days' => 2,
            'duration_hours' => 16,
            'status' => 'approved',
            'wfh_tier' => 'sr_manager_approval',
            'requested_at' => now(),
            'approved_at' => now(),
            'approved_by' => 'Admin',
        ]);
        // Shrink crossMonth back to Aug 31 only (1 day) -> September now has 0 other days
        $this->actingAs($admin)->put(route('work-from-home.requests.update', $crossMonth), [
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'specific_dates' => ['2026-08-31'],
            'description' => 'Aug 31 only',
        ])->assertRedirect();

        // Expand sepRequest from 2 days -> 4 days in Sept (Sep 07, 08, 09, 10)
        $this->actingAs($admin)->put(route('work-from-home.requests.update', $sepRequest), [
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'specific_dates' => ['2026-09-07', '2026-09-08', '2026-09-09', '2026-09-10'],
            'description' => 'Expanded 2 to 4',
        ])->assertRedirect();

        $sepRequest->refresh();
        $this->assertSame('sr_manager_approval', $sepRequest->wfh_tier);
        $this->assertSame(['intimated', 'intimated', 'approved', 'approved'], $sepRequest->wfhDays()->orderBy('wfh_date')->pluck('status')->all());

        // Shrink sepRequest from 4 days -> 2 days in Sept
        $this->actingAs($admin)->put(route('work-from-home.requests.update', $sepRequest), [
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'specific_dates' => ['2026-09-07', '2026-09-08'],
            'description' => 'Shrunk 4 to 2',
        ])->assertRedirect();

        $sepRequest->refresh();
        $this->assertSame('intimation', $sepRequest->wfh_tier);
        $this->assertSame($srManager->id, $sepRequest->intimated_to_employee_id);
        $this->assertSame(['intimated', 'intimated'], $sepRequest->wfhDays()->orderBy('wfh_date')->pluck('status')->all());

        // Employee edits a refused WFH request -> WorkFromHomeDay rows remain 'refused' and do NOT consume monthly quota
        $refused = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $wfhType->id,
            'company_id' => $company->id,
            'from_date' => '2026-09-14',
            'to_date' => '2026-09-14',
            'requested_dates' => ['2026-09-14'],
            'duration_days' => 1,
            'duration_hours' => 8,
            'status' => 'refused',
            'wfh_tier' => 'sr_manager_approval',
        ]);
        $this->actingAs($empUser)->put(route('work-from-home.requests.update', $refused), [
            'specific_dates' => ['2026-09-15', '2026-09-16'],
            'description' => 'Edited refused WFH',
        ])->assertRedirect(route('work-from-home.requests.show', $refused));

        $this->assertSame('refused', $refused->fresh()->status);
        $this->assertSame(['refused', 'refused'], $refused->wfhDays()->orderBy('wfh_date')->pluck('status')->all());
        $this->assertSame(2, app(WorkFromHomePolicyService::class)->activeDaysInMonth($employee, '2026-09'));

        // Attendance conflict check on WFH update
        AttendanceRecord::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-09-17',
            'work_mode' => 'office',
            'status' => 'present',
        ]);
        $this->actingAs($empUser)->put(route('work-from-home.requests.update', $refused), [
            'specific_dates' => ['2026-09-17'],
            'description' => 'Conflicts with attendance',
        ])->assertSessionHasErrors('from_date');

        // Deleting an approved WFH request when wfh_excess PayrollDeduction/LeaveDeduction & AttendanceRecord exist succeeds cleanly
        $excessPayroll = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'deduction_date' => '2026-09-07',
            'billing_month' => '2026-09',
            'source_type' => 'wfh_excess',
            'salary_debit_days' => 1,
            'daily_rate' => 1000,
            'amount' => 1000,
            'currency_code' => 'INR',
            'status' => 'pending',
            'reason' => 'Excess WFH test',
            'idempotency_key' => "wfh_excess:{$employee->id}:2026-09-07",
        ]);
        $excessLeave = LeaveDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-09-08',
            'billing_month' => '2026-09',
            'year' => 2026,
            'source_type' => 'wfh_excess',
            'days' => 1,
            'reason' => 'Excess WFH leave test',
            'idempotency_key' => "wfh_excess:{$employee->id}:2026-09-08",
        ]);

        $sepId = $sepRequest->id;
        $this->actingAs($admin)
            ->delete(route('work-from-home.requests.destroy', $sepRequest))
            ->assertRedirect(route('work-from-home.requests'));

        $this->assertDatabaseMissing('leave_requests', ['id' => $sepId]);
        $this->assertDatabaseMissing('work_from_home_days', ['leave_request_id' => $sepId]);
        $this->assertDatabaseHas('payroll_deductions', ['id' => $excessPayroll->id]);
        $this->assertDatabaseHas('leave_deductions', ['id' => $excessLeave->id]);
    }

    public function test_employee_with_legacy_module_permissions_and_subordinates_is_blocked_from_admin_and_subordinate_mutations(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 9, 0, 0, 'Asia/Kolkata'));
        LeaveSetting::firstOrCreate([], ['annual_leave_days' => 12, 'approval_required' => true]);
        $paidType = LeaveType::firstOrCreate(
            ['name' => 'Casual Leave'],
            ['approval' => 'By Employee Manager', 'color' => '#6f5b9a', 'is_paid' => true, 'default_days' => 12]
        );
        $wfhType = LeaveType::firstOrCreate(
            ['code' => LeaveType::WORK_FROM_HOME_CODE],
            ['name' => 'Work From Home', 'is_paid' => false]
        );

        $company = Company::create(['name' => 'Sec Co', 'is_active' => true]);
        [$managerUser, $manager] = $this->createEmployeeWithUser(
            'legacy-mgr@example.test',
            'Legacy',
            'Manager',
            $company,
            null,
            ['loans', 'payroll', 'leaves', 'work_from_home', 'employees', 'admin']
        );
        [, $subordinate] = $this->createEmployeeWithUser(
            'subordinate@example.test',
            'Sub',
            'Ordinate',
            $company,
            $manager
        );

        $subLoan = EmployeeLoan::create([
            'loan_number' => 'LO/SEC-0001',
            'employee_id' => $subordinate->id,
            'company_id' => $company->id,
            'request_date' => '2026-08-01',
            'loan_amount' => 3000,
            'number_of_installments' => 1,
            'payment_start_date' => '2026-09-01',
            'currency_code' => 'INR',
            'status' => 'draft',
            'total_amount' => 3000,
            'total_paid_amount' => 0,
            'balance_amount' => 3000,
        ]);

        $subClaim = PayrollReimbursement::create([
            'reimbursement_number' => 'RMB/SEC-001',
            'employee_id' => $subordinate->id,
            'company_id' => $company->id,
            'title' => 'Sub Claim',
            'category' => 'Travel',
            'expense_date' => '2026-08-05',
            'amount' => 500,
            'currency_code' => 'INR',
            'status' => 'submitted',
        ]);

        $mgrDeduction = PayrollDeduction::create([
            'employee_id' => $manager->id,
            'company_id' => $company->id,
            'deduction_date' => '2026-08-05',
            'billing_month' => '2026-08',
            'source_type' => 'manual',
            'salary_debit_days' => 1,
            'daily_rate' => 500,
            'amount' => 500,
            'currency_code' => 'INR',
            'status' => 'pending',
            'reason' => 'Own pending deduction',
        ]);

        $subLeave = LeaveRequest::create([
            'employee_id' => $subordinate->id,
            'leave_type_id' => $paidType->id,
            'company_id' => $company->id,
            'from_date' => '2026-08-10',
            'to_date' => '2026-08-10',
            'duration_days' => 1,
            'duration_hours' => 8,
            'status' => 'draft',
        ]);

        $subWfh = LeaveRequest::create([
            'employee_id' => $subordinate->id,
            'leave_type_id' => $wfhType->id,
            'company_id' => $company->id,
            'from_date' => '2026-08-12',
            'to_date' => '2026-08-12',
            'requested_dates' => ['2026-08-12'],
            'duration_days' => 1,
            'duration_hours' => 8,
            'status' => 'to_approve',
            'wfh_tier' => 'sr_manager_approval',
        ]);

        $this->actingAs($managerUser);

        // Payroll admin & subordinate blocks
        $this->post(route('loans.bulk-delete'), ['loan_ids' => [$subLoan->id]])->assertForbidden();
        $this->delete(route('loans.destroy', $subLoan))->assertForbidden();
        $this->delete(route('payroll.reimbursements.destroy', $subClaim))->assertForbidden();
        $this->delete(route('payroll.deductions.destroy', $mgrDeduction))->assertForbidden();

        // Subordinate Leave blocks
        $this->get(route('leaves.requests.edit', $subLeave))->assertForbidden();
        $this->put(route('leaves.requests.update', $subLeave), [
            'leave_type_id' => $paidType->id,
            'from_date' => '2026-08-10',
            'to_date' => '2026-08-10',
        ])->assertForbidden();
        $this->post(route('leaves.requests.submit', $subLeave))->assertForbidden();
        $this->delete(route('leaves.requests.destroy', $subLeave))->assertForbidden();

        // Subordinate WFH blocks
        $this->get(route('work-from-home.requests.edit', $subWfh))->assertForbidden();
        $this->put(route('work-from-home.requests.update', $subWfh), [
            'specific_dates' => ['2026-08-13'],
            'description' => 'Unauthorized',
        ])->assertForbidden();
        $this->delete(route('work-from-home.requests.destroy', $subWfh))->assertForbidden();

        // Ensure nothing was deleted or mutated
        $this->assertNotSoftDeleted('employee_loans', ['id' => $subLoan->id]);
        $this->assertNotSoftDeleted('payroll_reimbursements', ['id' => $subClaim->id]);
        $this->assertDatabaseHas('payroll_deductions', ['id' => $mgrDeduction->id]);
        $this->assertDatabaseHas('leave_requests', ['id' => $subLeave->id]);
        $this->assertDatabaseHas('leave_requests', ['id' => $subWfh->id]);
    }
}
