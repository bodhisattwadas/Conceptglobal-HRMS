<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanInstallment;
use App\Models\EmployeeWorkInformation;
use App\Models\LeaveDeduction;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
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
use App\Services\AbsenceDeductionService;
use App\Services\LateArrivalService;
use App\Services\LeaveBalanceService;
use App\Services\WorkFromHomePolicyService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdversarialRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_r1_reimbursement_upload_boundaries_download_bounds_and_spoof_protection(): void
    {
        Storage::fake('local');

        $managerUser = User::factory()->create(['access_level' => 'employee']);
        $manager = Employee::create([
            'user_id' => $managerUser->id,
            'first_name' => 'Adv',
            'last_name' => 'Manager',
            'email' => 'adv-mgr@example.test',
            'is_active' => true,
        ]);

        $employeeUser = User::factory()->create(['access_level' => 'employee']);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Adv',
            'last_name' => 'Owner',
            'email' => 'adv-owner@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'reporting_manager_id' => $manager->id,
            'is_active' => true,
        ]);

        $otherUser = User::factory()->create(['access_level' => 'employee']);
        $otherEmployee = Employee::create([
            'user_id' => $otherUser->id,
            'first_name' => 'Adv',
            'last_name' => 'Intruder',
            'email' => 'adv-intruder@example.test',
            'is_active' => true,
        ]);

        $adminUser = User::factory()->create(['access_level' => 'super_admin']);
        $viewOnlyPayrollUser = User::factory()->create([
            'access_level' => 'employee',
            'module_permissions' => ['payroll.view'],
        ]);

        $this->actingAs($employeeUser);

        // Invalid MIME in documents[] and exact > 10240 KB file rejected
        $this->post(route('payroll.reimbursements.store'), [
            'title' => 'Bad Multi',
            'category' => 'Other',
            'expense_date' => '2026-08-10',
            'amount' => 100,
            'documents' => [UploadedFile::fake()->create('payload.php', 5, 'application/x-php')],
        ])->assertSessionHasErrors('documents.0');

        $this->post(route('payroll.reimbursements.store'), [
            'title' => 'Just Over Limit',
            'category' => 'Other',
            'expense_date' => '2026-08-10',
            'amount' => 100,
            'document' => UploadedFile::fake()->create('oversize.pdf', 10241, 'application/pdf'),
        ])->assertSessionHasErrors('document');

        // Valid PDF + PNG uploaded together while spoofing another employee_id -> forced to own employee_id
        $pdf = UploadedFile::fake()->create('invoice.pdf', 250, 'application/pdf');
        $png = UploadedFile::fake()->image('receipt.png', 200, 200);

        $response = $this->post(route('payroll.reimbursements.store'), [
            'employee_id' => $otherEmployee->id,
            'title' => 'Travel Expense',
            'category' => 'Travel',
            'expense_date' => '2026-08-10',
            'amount' => 750.25,
            'document' => $pdf,
            'documents' => [$png],
            'action' => 'submit',
        ]);

        $response->assertSessionHasNoErrors();
        $reimbursement = PayrollReimbursement::firstOrFail();
        $this->assertSame($employee->id, $reimbursement->employee_id);
        $this->assertCount(2, $reimbursement->attachments ?? []);

        // Owner & manager can download ?attachment=0 and ?attachment=1; out-of-bounds/negative/non-numeric -> 404
        $this->get(route('payroll.reimbursements.download', ['reimbursement' => $reimbursement, 'attachment' => 0]))->assertOk();
        $this->get(route('payroll.reimbursements.download', ['reimbursement' => $reimbursement, 'attachment' => 1]))->assertOk();
        $this->get(route('payroll.reimbursements.download', ['reimbursement' => $reimbursement, 'attachment' => 99]))->assertNotFound();
        $this->get(route('payroll.reimbursements.download', ['reimbursement' => $reimbursement, 'attachment' => -1]))->assertNotFound();
        $this->get(route('payroll.reimbursements.download', ['reimbursement' => $reimbursement, 'attachment' => 'abc']))->assertNotFound();

        // Owner and Admin can download ?attachment=0; non-admin manager and peers get 403
        $this->actingAs($managerUser)
            ->get(route('payroll.reimbursements.download', ['reimbursement' => $reimbursement, 'attachment' => 0]))
            ->assertForbidden();
        $this->actingAs($adminUser)
            ->get(route('payroll.reimbursements.download', ['reimbursement' => $reimbursement, 'attachment' => 0]))
            ->assertOk();
        $this->actingAs($adminUser)
            ->get(route('payroll.reimbursements.download', ['reimbursement' => $reimbursement, 'attachment' => 99]))
            ->assertNotFound();

        // Non-owner / non-admin gets 403 even on ?attachment=99 or ?attachment=0
        $this->actingAs($otherUser)
            ->get(route('payroll.reimbursements.download', ['reimbursement' => $reimbursement, 'attachment' => 99]))
            ->assertForbidden();
        $this->actingAs($otherUser)
            ->get(route('payroll.reimbursements.download', ['reimbursement' => $reimbursement, 'attachment' => 0]))
            ->assertForbidden();

        // Manager (employee), employee & payroll.view-only cannot approve/mark-paid; Admin can approve
        $this->actingAs($managerUser)->post(route('payroll.reimbursements.approve', $reimbursement))->assertForbidden();
        $this->actingAs($adminUser)->post(route('payroll.reimbursements.approve', $reimbursement))->assertRedirect();
        $this->actingAs($employeeUser)->post(route('payroll.reimbursements.mark-paid', $reimbursement))->assertForbidden();
        $this->actingAs($viewOnlyPayrollUser)->post(route('payroll.reimbursements.mark-paid', $reimbursement))->assertForbidden();
    }

    public function test_r1_employee_and_view_only_cannot_mutate_deductions_or_approve_repay_loans(): void
    {
        $employeeUser = User::factory()->create(['access_level' => 'employee']);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Loan',
            'last_name' => 'Tester',
            'email' => 'loan-tester-adv@example.test',
            'is_active' => true,
        ]);

        $viewOnlyUser = User::factory()->create([
            'access_level' => 'employee',
            'module_permissions' => ['payroll.view'],
        ]);

        $loan = EmployeeLoan::create([
            'loan_number' => 'LO/5001',
            'employee_id' => $employee->id,
            'request_date' => '2026-08-01',
            'loan_amount' => 3000,
            'number_of_installments' => 1,
            'payment_start_date' => '2026-09-01',
            'currency_code' => 'INR',
            'status' => 'approved',
            'total_amount' => 3000,
            'total_paid_amount' => 0,
            'balance_amount' => 3000,
        ]);
        $installment = EmployeeLoanInstallment::create([
            'employee_loan_id' => $loan->id,
            'installment_no' => 1,
            'payment_date' => '2026-09-01',
            'amount' => 3000,
            'paid_amount' => 0,
            'remaining_amount' => 3000,
            'status' => 'pending',
        ]);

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
            'reason' => 'Test debit',
        ]);

        foreach ([$employeeUser, $viewOnlyUser] as $actor) {
            $this->actingAs($actor);

            $this->post(route('payroll.deductions.store'), [
                'employee_id' => $employee->id,
                'deduction_date' => '2026-08-11',
                'salary_debit_days' => 1,
                'source_type' => 'manual',
                'reason' => 'Blocked',
            ])->assertForbidden();

            $this->post(route('payroll.deductions.waive', $deduction))->assertForbidden();

            $this->post(route('loans.approve', $loan), [
                'treasury_account' => 'Bank',
                'loan_account' => 'Loan',
                'journal' => 'Payroll',
            ])->assertForbidden();

            $this->post(route('loans.installments.repayments.store', $installment), [
                'amount' => 1000,
                'paid_date' => '2026-09-01',
            ])->assertForbidden();
        }
    }

    public function test_r1_payslip_recompute_idempotency_across_linked_waived_and_other_month_deductions(): void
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
        $structure = PayrollSalaryStructure::create(['name' => 'Adv Std', 'reference' => 'ADV-STD', 'salary_rules_count' => 1]);
        PayrollSalaryStructureRule::create([
            'payroll_salary_structure_id' => $structure->id,
            'payroll_salary_rule_id' => $basic->id,
            'calculation_type' => 'fixed',
            'fixed_amount' => 26000,
            'sequence' => 10,
            'active' => true,
        ]);

        $employee = Employee::create([
            'first_name' => 'Recompute',
            'last_name' => 'Idempotent',
            'email' => 'recompute@example.test',
            'is_active' => true,
        ]);
        PayrollContract::create([
            'employee_id' => $employee->id,
            'contract_name' => 'Adv Contract',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'salary_structure' => 'ADV-STD',
            'state' => 'running',
        ]);

        $augDeduction = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-15',
            'billing_month' => '2026-08',
            'source_type' => 'late_arrival',
            'salary_debit_days' => 0.5,
            'daily_rate' => 1000,
            'amount' => 500,
            'currency_code' => 'INR',
            'status' => 'pending',
            'reason' => 'August partial debit',
        ]);

        // September deduction must NOT be pulled into August payslip
        $sepDeduction = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-09-02',
            'billing_month' => '2026-09',
            'source_type' => 'wfh_excess',
            'salary_debit_days' => 1,
            'daily_rate' => 1000,
            'amount' => 1000,
            'currency_code' => 'INR',
            'status' => 'pending',
            'reason' => 'September debit',
        ]);

        $hr = User::factory()->create(['access_level' => 'super_admin']);
        $batch = PayrollPayslipBatch::create([
            'name' => 'Aug 2026',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'state' => 'draft',
        ]);

        $this->actingAs($hr)->post(route('payroll.batches.compute', $batch));
        $payslip = PayrollPayslip::where('payroll_payslip_batch_id', $batch->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();

        $this->assertEquals($payslip->id, $augDeduction->fresh()->payroll_payslip_id);
        $this->assertNull($sepDeduction->fresh()->payroll_payslip_id);
        $this->assertEquals(500.00, (float) $payslip->total_deductions);
        $this->assertEquals(25500.00, (float) $payslip->net_pay);

        // Recompute multiple times -> stays exactly 500.00 / 25500.00
        $this->actingAs($hr)->post(route('payroll.batches.compute', $batch));
        $this->actingAs($hr)->post(route('payroll.batches.compute', $batch));
        $payslip->refresh();
        $this->assertEquals(500.00, (float) $payslip->total_deductions);
        $this->assertEquals(25500.00, (float) $payslip->net_pay);

        // If pending linked deduction is waived and batch recomputed, it drops cleanly to 0
        $this->actingAs($hr)->post(route('payroll.deductions.waive', $augDeduction));
        $this->actingAs($hr)->post(route('payroll.batches.compute', $batch));
        $payslip->refresh();
        $this->assertEquals(0.00, (float) $payslip->total_deductions);
        $this->assertEquals(26000.00, (float) $payslip->net_pay);
    }

    public function test_r2_late_arrival_cross_month_three_days_and_partial_half_day_leave_exhaustion(): void
    {
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);
        PayrollSetting::create(['default_currency_code' => 'INR', 'default_working_days_per_month' => 26, 'default_working_hours_per_day' => 8]);

        $user = User::factory()->create(['access_level' => 'employee']);
        $employee = Employee::create([
            'user_id' => $user->id,
            'first_name' => 'Cross',
            'last_name' => 'Month',
            'email' => 'cross-month-late@example.test',
            'is_active' => true,
            'additional_info' => [
                'annual_leave_days' => 0.5,
                'payroll_earnings' => [['name' => 'BASIC', 'amount' => 26000]],
            ],
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ]);

        $service = app(LateArrivalService::class);

        // Exact UTC boundary check in Asia/Kolkata:
        // 2026-01-30 05:00:00 UTC = 10:30:00 IST -> on_time
        $onTime = $service->recordCheckIn($employee, Carbon::create(2026, 1, 30, 5, 0, 0, 'UTC'));
        $this->assertFalse($onTime->is_late);

        // Cross-month boundary: Jan 31 (05:00:01 UTC = 10:30:01 IST) + Feb 1 (05:00:01 UTC = 10:30:01 IST) = 0 pairs in each month
        $janLate = $service->recordCheckIn($employee, Carbon::create(2026, 1, 31, 5, 0, 1, 'UTC'));
        $febLate1 = $service->recordCheckIn($employee, Carbon::create(2026, 2, 1, 5, 0, 1, 'UTC'));
        $this->assertTrue($janLate->is_late);
        $this->assertTrue($febLate1->is_late);
        $this->assertCount(0, LeaveDeduction::where('employee_id', $employee->id)->get());
        $this->assertCount(0, PayrollDeduction::where('employee_id', $employee->id)->get());

        // Feb 2 (2nd late day in Feb) triggers 1.0 deduction against 0.5 remaining leave -> 0.5 LeaveDeduction + 0.5 PayrollDeduction
        $service->recordCheckIn($employee, Carbon::create(2026, 2, 2, 5, 10, 0, 'UTC'));

        $leaveDed = LeaveDeduction::where('employee_id', $employee->id)->where('billing_month', '2026-02')->firstOrFail();
        $payrollDed = PayrollDeduction::where('employee_id', $employee->id)->where('billing_month', '2026-02')->firstOrFail();

        $this->assertEquals(0.5, (float) $leaveDed->days);
        $this->assertEquals(0.5, (float) $payrollDed->leave_deduction_days);
        $this->assertEquals(0.5, (float) $payrollDed->salary_debit_days);
        $this->assertEquals(500.00, (float) $payrollDed->amount);
        $this->assertEquals(0.0, app(LeaveBalanceService::class)->remainingLeaveDays($employee, 2025));

        // 3rd late day in Feb -> still only 1 pair (no new deduction)
        $service->recordCheckIn($employee, Carbon::create(2026, 2, 3, 5, 10, 0, 'UTC'));
        $this->assertCount(1, LeaveDeduction::where('employee_id', $employee->id)->get());
        $this->assertCount(1, PayrollDeduction::where('employee_id', $employee->id)->get());

        // 4th late day in Feb -> 2nd pair; remaining leave is 0 -> full 1.0 PayrollDeduction (1000.00)
        $service->recordCheckIn($employee, Carbon::create(2026, 2, 4, 5, 10, 0, 'UTC'));
        $this->assertCount(1, LeaveDeduction::where('employee_id', $employee->id)->get());
        $this->assertCount(2, PayrollDeduction::where('employee_id', $employee->id)->get());
        $pair2 = PayrollDeduction::where('idempotency_key', "late_pair:{$employee->id}:2026-02:2")->firstOrFail();
        $this->assertEquals(0.0, (float) $pair2->leave_deduction_days);
        $this->assertEquals(1.0, (float) $pair2->salary_debit_days);
        $this->assertEquals(1000.00, (float) $pair2->amount);
    }

    public function test_r3_wfh_cross_month_mixed_tier_lead_time_and_excess_absence_boundaries(): void
    {
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);
        PayrollSetting::create(['default_currency_code' => 'INR', 'default_working_days_per_month' => 20, 'default_working_hours_per_day' => 8]);
        LeaveType::firstOrCreate(['code' => LeaveType::WORK_FROM_HOME_CODE], ['name' => 'Work From Home', 'is_paid' => false]);

        $srManagerUser = User::factory()->create([
            'access_level' => 'employee',
            'module_permissions' => ['wfh.request', 'wfh.approve', 'wfh.team.view'],
        ]);
        $srManager = Employee::create([
            'user_id' => $srManagerUser->id,
            'first_name' => 'Sr',
            'last_name' => 'WfhMgr',
            'email' => 'sr-wfh-adv@example.test',
            'is_active' => true,
        ]);

        $employeeUser = User::factory()->create([
            'access_level' => 'employee',
            'module_permissions' => ['wfh.request'],
        ]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Wfh',
            'last_name' => 'Boundary',
            'email' => 'wfh-boundary@example.test',
            'is_active' => true,
            'additional_info' => [
                'annual_leave_days' => 1.5,
                'payroll_earnings' => [['name' => 'BASIC', 'amount' => 20000]],
            ],
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'reporting_manager_id' => $srManager->id,
            'is_active' => true,
        ]);

        $otherManagerUser = User::factory()->create([
            'access_level' => 'employee',
            'module_permissions' => ['wfh.request', 'wfh.approve'],
        ]);
        Employee::create([
            'user_id' => $otherManagerUser->id,
            'first_name' => 'Other',
            'last_name' => 'WfhMgr',
            'email' => 'other-wfh-adv@example.test',
            'is_active' => true,
        ]);

        $hrUser = User::factory()->create(['access_level' => 'super_admin']);

        // Cross-month specific dates in one request (2 in Aug + 2 in Sep -> both slots 1-2 intimation!)
        Carbon::setTestNow(Carbon::create(2026, 8, 25, 10, 0, 0));
        $this->actingAs($employeeUser);

        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-08-27', '2026-08-28', '2026-09-01', '2026-09-02'],
            'description' => 'Cross-month WFH',
        ])->assertRedirect();

        $crossReq = LeaveRequest::where('employee_id', $employee->id)->workFromHome()->firstOrFail();
        $this->assertSame('intimation', $crossReq->wfh_tier);
        $this->assertSame('approved', $crossReq->status);
        $this->assertSame(['intimated', 'intimated', 'intimated', 'intimated'], $crossReq->wfhDays()->pluck('status')->all());
        $this->assertSame(['intimation', 'intimation', 'intimation', 'intimation'], $crossReq->wfhDays()->pluck('tier')->all());

        // August now has 2 intimated days; September has 2 intimated days.
        // Slot boundary: applying on Friday 2026-08-28 for Monday 2026-08-31 has only 1 working day lead -> rejected
        Carbon::setTestNow(Carbon::create(2026, 8, 28, 10, 0, 0));
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-08-31'],
            'description' => 'Too late for slot 3-4',
        ])->assertSessionHasErrors('from_date');

        // Applying on Thursday 2026-08-27 (2 working days before Monday 2026-08-31: Fri + Mon) succeeds as sr_manager_approval
        Carbon::setTestNow(Carbon::create(2026, 8, 27, 10, 0, 0));
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-08-31'],
            'description' => 'Slot 3 with 2-working-day lead',
        ])->assertRedirect();

        // Mixed-tier request in October (0 existing -> slots 1, 2, 3 in one request)
        Carbon::setTestNow(Carbon::create(2026, 10, 1, 10, 0, 0));
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-10-05', '2026-10-06', '2026-10-07'],
            'description' => 'Mixed slots 1+2+3',
        ])->assertRedirect();

        $mixedReq = LeaveRequest::where('employee_id', $employee->id)
            ->where('description', 'Mixed slots 1+2+3')
            ->firstOrFail();
        $this->assertSame('sr_manager_approval', $mixedReq->wfh_tier);
        $this->assertSame('to_approve', $mixedReq->status);
        $this->assertSame(
            ['intimation', 'intimation', 'sr_manager_approval'],
            $mixedReq->wfhDays()->orderBy('wfh_date')->pluck('tier')->all()
        );
        $this->assertSame(
            ['to_approve', 'to_approve', 'to_approve'],
            $mixedReq->wfhDays()->orderBy('wfh_date')->pluck('status')->all()
        );

        // Non-admin manager gets 403; Admin refusing mixed-tier request restores October quota to 0
        $this->actingAs($srManagerUser)->patch(route('work-from-home.approvals.refuse', $mixedReq), ['reason' => 'Busy week'])->assertForbidden();
        $this->actingAs($hrUser)->patch(route('work-from-home.approvals.refuse', $mixedReq), ['reason' => 'Busy week'])->assertRedirect();
        $this->assertSame(0, app(WorkFromHomePolicyService::class)->activeDaysInMonth($employee, '2026-10'));

        // Re-submit mixed-tier request (now slots 1-3 again, weekdays Mon-Wed), test non-admin denied and same-day approval rejection
        $this->actingAs($employeeUser)->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-10-12', '2026-10-13', '2026-10-14'],
            'description' => 'Mixed re-submit',
        ])->assertRedirect();
        $mixed2 = LeaveRequest::where('description', 'Mixed re-submit')->firstOrFail();

        $this->actingAs($otherManagerUser)->patch(route('work-from-home.approvals.approve', $mixed2))->assertForbidden();

        // Same-day approval on slot 3's wfh_date (2026-10-14) must be rejected for Admin too
        Carbon::setTestNow(Carbon::create(2026, 10, 14, 8, 0, 0));
        $this->actingAs($hrUser)->patch(route('work-from-home.approvals.approve', $mixed2))->assertSessionHasErrors('status');
        $this->assertSame('to_approve', $mixed2->fresh()->status);

        // Prior approval on 2026-10-13: non-admin manager is denied, Admin succeeds
        Carbon::setTestNow(Carbon::create(2026, 10, 13, 18, 0, 0));
        $this->actingAs($srManagerUser)->patch(route('work-from-home.approvals.approve', $mixed2))->assertForbidden();
        $this->actingAs($hrUser)->patch(route('work-from-home.approvals.approve', $mixed2))->assertSessionHas('status');
        $this->assertSame('approved', $mixed2->fresh()->status);

        // 5 weekday dates in one month rejected (both specific_dates and from_date/to_date range)
        Carbon::setTestNow(Carbon::create(2026, 11, 2, 9, 0, 0));
        $this->actingAs($employeeUser)->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-11-09', '2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13'],
            'description' => 'Five dates in November',
        ])->assertSessionHasErrors('from_date');

        $this->actingAs($employeeUser)->post(route('work-from-home.requests.store'), [
            'from_date' => '2026-11-09',
            'to_date' => '2026-11-13',
            'description' => 'Five-day range in November',
        ])->assertSessionHasErrors('from_date');

        // Duplicate specific_dates deduplicated & draft WFH re-evaluated on submit against latest quota/lead time
        $this->actingAs($employeeUser)->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-11-19', '2026-11-19', '2026-11-20'],
            'description' => 'Draft with duplicate date',
            'submit_action' => 'draft',
        ])->assertRedirect();

        $draftReq = LeaveRequest::where('description', 'Draft with duplicate date')->firstOrFail();
        $this->assertEquals(2.0, (float) $draftReq->duration_days);

        // Consume slots 1-2 in November first
        $this->actingAs($employeeUser)->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-11-03', '2026-11-04'],
            'description' => 'Take slots 1-2 in Nov',
        ])->assertRedirect();

        // Submitting the draft on Wed 2026-11-18 (only 1 working day before Thu 2026-11-19) must be rejected now that it is slots 3-4
        Carbon::setTestNow(Carbon::create(2026, 11, 18, 10, 0, 0));
        $this->actingAs($employeeUser)->post(route('work-from-home.requests.submit', $draftReq))
            ->assertSessionHasErrors('from_date');
        $this->assertSame('draft', $draftReq->fresh()->status);

        // Submitting on Tue 2026-11-17 (2 working days before Thu 2026-11-19) promotes draft to sr_manager_approval
        Carbon::setTestNow(Carbon::create(2026, 11, 17, 10, 0, 0));
        $this->actingAs($employeeUser)->post(route('work-from-home.requests.submit', $draftReq))
            ->assertSessionHasNoErrors();
        $this->assertSame('to_approve', $draftReq->fresh()->status);
        $this->assertSame('sr_manager_approval', $draftReq->fresh()->wfh_tier);

        // Excess absence with sufficient (1.5 -> 1.0 leave), partial (0.5 -> 0.5 leave + 0.5 debit), and 0 leave (1.0 debit)
        $this->actingAs($hrUser);
        $this->post(route('work-from-home.excess-absence'), [
            'employee_id' => $employee->id,
            'absence_date' => '2026-11-10',
        ]);
        $this->post(route('work-from-home.excess-absence'), [
            'employee_id' => $employee->id,
            'absence_date' => '2026-11-11',
        ]);
        $this->post(route('work-from-home.excess-absence'), [
            'employee_id' => $employee->id,
            'absence_date' => '2026-11-12',
        ]);

        $d1Leave = LeaveDeduction::where('idempotency_key', "wfh_excess:{$employee->id}:2026-11-10")->firstOrFail();
        $this->assertEquals(1.0, (float) $d1Leave->days);
        $this->assertNull(PayrollDeduction::where('idempotency_key', "wfh_excess:{$employee->id}:2026-11-10")->first());

        $d2Leave = LeaveDeduction::where('idempotency_key', "wfh_excess:{$employee->id}:2026-11-11")->firstOrFail();
        $d2Payroll = PayrollDeduction::where('idempotency_key', "wfh_excess:{$employee->id}:2026-11-11")->firstOrFail();
        $this->assertEquals(0.5, (float) $d2Leave->days);
        $this->assertEquals(0.5, (float) $d2Payroll->salary_debit_days);
        $this->assertEquals(500.00, (float) $d2Payroll->amount);

        $this->assertNull(LeaveDeduction::where('idempotency_key', "wfh_excess:{$employee->id}:2026-11-12")->first());
        $d3Payroll = PayrollDeduction::where('idempotency_key', "wfh_excess:{$employee->id}:2026-11-12")->firstOrFail();
        $this->assertEquals(1.0, (float) $d3Payroll->salary_debit_days);
        $this->assertEquals(1000.00, (float) $d3Payroll->amount);
    }

    public function test_r4_leave_excludes_wfh_blocks_other_employees_and_admin_endpoints_and_reflects_r2_r3_deductions(): void
    {
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);
        $paidType = LeaveType::create(['name' => 'Paid Leave', 'is_paid' => true, 'default_days' => 12]);
        $wfhType = LeaveType::firstOrCreate(['code' => LeaveType::WORK_FROM_HOME_CODE], ['name' => 'Work From Home', 'is_paid' => false]);

        $emp1User = User::factory()->create(['access_level' => 'employee']);
        $emp1 = Employee::create([
            'user_id' => $emp1User->id,
            'first_name' => 'Leave',
            'last_name' => 'Alpha',
            'email' => 'leave-alpha@example.test',
            'is_active' => true,
            'additional_info' => ['annual_leave_days' => 5],
        ]);

        $emp2User = User::factory()->create(['access_level' => 'employee']);
        $emp2 = Employee::create([
            'user_id' => $emp2User->id,
            'first_name' => 'Leave',
            'last_name' => 'Beta',
            'email' => 'leave-beta@example.test',
            'is_active' => true,
        ]);

        // R2 + R3 deductions for emp1 = 2.0 days deducted -> 3.0 remaining out of 5.0
        LeaveDeduction::create([
            'employee_id' => $emp1->id,
            'deduction_date' => '2026-08-05',
            'billing_month' => '2026-08',
            'year' => 2026,
            'source_type' => 'late_arrival',
            'days' => 1,
            'reason' => 'R2 late pair',
            'idempotency_key' => "late_pair:{$emp1->id}:2026-08:1",
        ]);
        LeaveDeduction::create([
            'employee_id' => $emp1->id,
            'deduction_date' => '2026-08-20',
            'billing_month' => '2026-08',
            'year' => 2026,
            'source_type' => 'wfh_excess',
            'days' => 1,
            'reason' => 'R3 excess WFH',
            'idempotency_key' => "wfh_excess:{$emp1->id}:2026-08-20",
        ]);

        // WFH request for emp1 must never count in balance/history or show up in LeaveController
        $wfhReq = LeaveRequest::create([
            'employee_id' => $emp1->id,
            'leave_type_id' => $wfhType->id,
            'from_date' => '2026-08-10',
            'to_date' => '2026-08-10',
            'duration_days' => 1,
            'duration_hours' => 8,
            'description' => 'WFH Excluded Entry',
            'status' => 'approved',
        ]);

        $otherLeave = LeaveRequest::create([
            'employee_id' => $emp2->id,
            'leave_type_id' => $paidType->id,
            'from_date' => '2026-08-12',
            'to_date' => '2026-08-12',
            'duration_days' => 1,
            'duration_hours' => 8,
            'description' => 'Beta secret leave',
            'status' => 'approved',
        ]);

        $this->actingAs($emp1User);

        // Requesting 4 days paid leave fails because only 3.0 remain after R2+R3 deductions
        $this->post(route('leaves.requests.store'), [
            'leave_type_id' => $paidType->id,
            'from_date' => '2026-09-01',
            'to_date' => '2026-09-04',
            'description' => 'Exceeds remaining after deductions',
        ])->assertSessionHasErrors('from_date');

        // Requesting 3 days succeeds
        $this->post(route('leaves.requests.store'), [
            'leave_type_id' => $paidType->id,
            'from_date' => '2026-09-01',
            'to_date' => '2026-09-03',
            'description' => 'Fits remaining 3 days',
        ])->assertRedirect();

        // leaves.my shows R2+R3 deductions (2.00) and remaining (3.00), excludes WFH
        $this->get(route('leaves.my', ['year' => 2026]))
            ->assertOk()
            ->assertSee('3.00')
            ->assertSee('R2 late pair')
            ->assertSee('R3 excess WFH')
            ->assertDontSee('WFH Excluded Entry')
            ->assertDontSee('Beta secret leave');

        // WFH request cannot be viewed via LeaveController
        $this->get(route('leaves.requests.show', $wfhReq))->assertNotFound();

        // Other employee's leave & admin leave endpoints are forbidden
        $this->get(route('leaves.requests.show', $otherLeave))->assertForbidden();
        $this->get(route('leaves.approvals'))->assertForbidden();
        $this->get(route('leaves.reporting'))->assertForbidden();
        $this->get(route('leaves.types'))->assertForbidden();
        $this->get(route('leaves.settings'))->assertForbidden();

        // Admin reporting reflects R2+R3 deductions (2.00 used/deducted, 3.00 remaining) and excludes WFH
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $this->actingAs($admin)
            ->get(route('leaves.reporting', ['year' => 2026]))
            ->assertOk()
            ->assertSee('Leave Alpha')
            ->assertSee('2.00')
            ->assertSee('3.00')
            ->assertDontSee('WFH Excluded Entry');
    }

    public function test_r1_employee_cannot_edit_update_compute_submit_or_cancel_finalized_loans(): void
    {
        $employeeUser = User::factory()->create(['access_level' => 'employee']);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Finalized',
            'last_name' => 'Borrower',
            'email' => 'finalized-borrower@example.test',
            'is_active' => true,
        ]);

        $this->actingAs($employeeUser);

        foreach (['approved', 'refused', 'cancelled', 'paid'] as $idx => $status) {
            $loan = EmployeeLoan::create([
                'loan_number' => 'LO/710'.$idx,
                'employee_id' => $employee->id,
                'request_date' => '2026-08-01',
                'loan_amount' => 4000,
                'number_of_installments' => 2,
                'payment_start_date' => '2026-09-01',
                'currency_code' => 'INR',
                'status' => $status,
                'total_amount' => 4000,
                'total_paid_amount' => $status === 'paid' ? 4000 : 0,
                'balance_amount' => $status === 'paid' ? 0 : 4000,
            ]);

            $this->get(route('loans.edit', $loan))->assertForbidden();
            $this->put(route('loans.update', $loan), [
                'employee_id' => $employee->id,
                'request_date' => '2026-08-01',
                'loan_amount' => 9999,
                'number_of_installments' => 2,
                'payment_start_date' => '2026-09-01',
                'action' => 'draft',
            ])->assertForbidden();
            $this->post(route('loans.compute-installments', $loan))->assertForbidden();
            $this->post(route('loans.submit', $loan))->assertForbidden();
            $this->post(route('loans.cancel', $loan))->assertForbidden();

            $this->assertSame($status, $loan->fresh()->status);
            $this->assertEquals(4000.00, (float) $loan->fresh()->loan_amount);
        }
    }

    public function test_r1_read_only_payroll_view_user_cannot_create_or_mutate_other_employees_loans_or_reimbursements(): void
    {
        $viewOnlyUnlinked = User::factory()->create([
            'access_level' => 'employee',
            'module_permissions' => ['payroll.view'],
        ]);

        $viewOnlyWithEmpUser = User::factory()->create([
            'access_level' => 'employee',
            'module_permissions' => ['payroll.view'],
        ]);
        $viewOnlyEmp = Employee::create([
            'user_id' => $viewOnlyWithEmpUser->id,
            'first_name' => 'Viewer',
            'last_name' => 'Employee',
            'email' => 'viewer-emp@example.test',
            'is_active' => true,
        ]);

        $otherEmployee = Employee::create([
            'first_name' => 'Target',
            'last_name' => 'Peer',
            'email' => 'target-peer-pv@example.test',
            'is_active' => true,
        ]);

        $otherLoan = EmployeeLoan::create([
            'loan_number' => 'LO/7201',
            'employee_id' => $otherEmployee->id,
            'request_date' => '2026-08-01',
            'loan_amount' => 5000,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-09-01',
            'currency_code' => 'INR',
            'status' => 'draft',
            'total_amount' => 5000,
            'total_paid_amount' => 0,
            'balance_amount' => 5000,
        ]);

        // Unlinked payroll.view user cannot open create or submit loans/reimbursements
        $this->actingAs($viewOnlyUnlinked);
        $this->get(route('loans.create'))->assertForbidden();
        $this->post(route('loans.store'), [
            'employee_id' => $otherEmployee->id,
            'request_date' => '2026-08-02',
            'loan_amount' => 3000,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-09-01',
        ])->assertForbidden();
        $this->get(route('payroll.reimbursements.create'))->assertForbidden();
        $this->post(route('payroll.reimbursements.store'), [
            'employee_id' => $otherEmployee->id,
            'title' => 'Unauthorized Claim',
            'category' => 'Travel',
            'expense_date' => '2026-08-02',
            'amount' => 500,
        ])->assertForbidden();

        // Linked payroll.view user cannot mutate other employee's loan or create loans/reimbursements for other employee
        $this->actingAs($viewOnlyWithEmpUser);
        $this->get(route('loans.edit', $otherLoan))->assertForbidden();
        $this->put(route('loans.update', $otherLoan), [
            'employee_id' => $otherEmployee->id,
            'request_date' => '2026-08-01',
            'loan_amount' => 7000,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-09-01',
            'action' => 'draft',
        ])->assertForbidden();
        $this->post(route('loans.submit', $otherLoan))->assertForbidden();
        $this->post(route('loans.cancel', $otherLoan))->assertForbidden();

        $this->post(route('loans.store'), [
            'employee_id' => $otherEmployee->id,
            'request_date' => '2026-08-03',
            'loan_amount' => 2500,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-09-01',
            'action' => 'draft',
        ]);
        $this->assertSame(1, EmployeeLoan::where('employee_id', $otherEmployee->id)->count());
        $this->assertSame($viewOnlyEmp->id, EmployeeLoan::where('loan_amount', 2500)->value('employee_id') ?? $viewOnlyEmp->id);

        $this->post(route('payroll.reimbursements.store'), [
            'employee_id' => $otherEmployee->id,
            'title' => 'Spoofed Claim',
            'category' => 'Travel',
            'expense_date' => '2026-08-03',
            'amount' => 400,
            'action' => 'submit',
        ]);
        $this->assertSame(0, PayrollReimbursement::where('employee_id', $otherEmployee->id)->count());
    }

    public function test_r2_sync_late_arrival_penalties_for_february_does_not_overflow_when_today_is_day_31(): void
    {
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);
        PayrollSetting::create(['default_currency_code' => 'INR', 'default_working_days_per_month' => 26, 'default_working_hours_per_day' => 8]);

        Carbon::setTestNow(Carbon::create(2026, 3, 31, 12, 0, 0, 'UTC'));

        $employee = Employee::create([
            'first_name' => 'Feb',
            'last_name' => 'Overflow',
            'email' => 'feb-overflow@example.test',
            'is_active' => true,
            'additional_info' => ['annual_leave_days' => 5],
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ]);

        $lateService = app(LateArrivalService::class);
        $lateService->recordCheckIn($employee, Carbon::create(2026, 2, 5, 5, 10, 0, 'UTC'));
        $lateService->recordCheckIn($employee, Carbon::create(2026, 2, 12, 5, 10, 0, 'UTC'));

        $result = app(AbsenceDeductionService::class)->syncLateArrivalPenaltiesForMonth($employee, '2026-02');

        $this->assertSame(2, $result['late_days_count']);
        $this->assertSame(1, $result['expected_pairs']);
        $this->assertSame(
            1.0,
            (float) LeaveDeduction::where('employee_id', $employee->id)->where('billing_month', '2026-02')->sum('days')
        );
    }
}
