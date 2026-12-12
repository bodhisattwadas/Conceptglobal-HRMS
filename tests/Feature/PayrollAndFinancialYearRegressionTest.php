<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanInstallment;
use App\Models\EmployeeWorkInformation;
use App\Models\LeaveDeduction;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
use App\Models\LoanSetting;
use App\Models\PayrollPayslip;
use App\Models\PayrollPayslipBatch;
use App\Models\PayrollReimbursement;
use App\Models\PayrollSalaryRule;
use App\Models\PayrollSetting;
use App\Models\User;
use App\Services\AbsenceDeductionService;
use App\Services\LeaveBalanceService;
use App\Services\Payroll\PayslipSnapshotService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollAndFinancialYearRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_p0_06_compute_batch_eligibility_locked_states_real_attendance_and_no_fake_salary(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);
        PayrollSetting::create([
            'default_currency_code' => 'INR',
            'include_attendance_in_payroll' => true,
            'include_leave_in_payroll' => true,
            'default_working_days_per_month' => 26,
            'default_working_hours_per_day' => 8,
        ]);

        // Active employee with NO workInformation and NO salary rules -> still eligible, flagged configuration_missing, 0 fake pay
        $activeNoRules = Employee::create([
            'first_name' => 'Active',
            'last_name' => 'NoRules',
            'email' => 'active.norules@example.test',
            'is_active' => true,
        ]);
        AttendanceRecord::create([
            'employee_id' => $activeNoRules->id,
            'attendance_date' => '2026-08-10',
            'check_in_at' => '2026-08-10 09:30:00',
            'work_mode' => 'office',
            'status' => 'present',
        ]);
        $unpaidType = LeaveType::create(['name' => 'Unpaid Leave', 'is_paid' => false]);
        LeaveRequest::create([
            'employee_id' => $activeNoRules->id,
            'leave_type_id' => $unpaidType->id,
            'from_date' => '2026-08-12',
            'to_date' => '2026-08-13',
            'duration_days' => 2,
            'status' => 'approved',
        ]);

        // Archived employee WITHOUT resignation_date in period -> skipped
        $archived = Employee::create([
            'first_name' => 'Archived',
            'last_name' => 'Old',
            'email' => 'archived.old@example.test',
            'is_active' => false,
        ]);

        // Resigned in period (inactive with resignation_date >= date_from) -> included
        $resignedInPeriod = Employee::create([
            'first_name' => 'Resigned',
            'last_name' => 'InPeriod',
            'email' => 'resigned.inperiod@example.test',
            'is_active' => false,
            'additional_info' => ['resignation_date' => '2026-08-15'],
        ]);

        // Future joiner (date_joining > date_to) -> skipped
        $futureJoiner = Employee::create([
            'first_name' => 'Future',
            'last_name' => 'Joiner',
            'email' => 'future.joiner@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $futureJoiner->id,
            'date_joining' => '2026-09-05',
            'is_active' => true,
        ]);

        $batch = PayrollPayslipBatch::create([
            'name' => 'August 2026 Batch',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'state' => 'draft',
        ]);

        $this->actingAs($admin)->post(route('payroll.batches.compute', $batch))
            ->assertRedirect()
            ->assertSessionHas('status', 'Payslips computed.');

        $this->assertDatabaseHas('payroll_payslips', [
            'payroll_payslip_batch_id' => $batch->id,
            'employee_id' => $activeNoRules->id,
        ]);
        $this->assertDatabaseHas('payroll_payslips', [
            'payroll_payslip_batch_id' => $batch->id,
            'employee_id' => $resignedInPeriod->id,
        ]);
        $this->assertDatabaseMissing('payroll_payslips', [
            'payroll_payslip_batch_id' => $batch->id,
            'employee_id' => $archived->id,
        ]);
        $this->assertDatabaseMissing('payroll_payslips', [
            'payroll_payslip_batch_id' => $batch->id,
            'employee_id' => $futureJoiner->id,
        ]);

        // Verify real attendance, real unpaid leave LWP, and zero invented salary
        $slip = PayrollPayslip::where('payroll_payslip_batch_id', $batch->id)
            ->where('employee_id', $activeNoRules->id)
            ->firstOrFail();
        $snap = $slip->calculation_snapshot;

        $this->assertTrue($snap['meta']['configuration_missing']);
        $this->assertTrue($snap['warnings']['configuration_missing']);
        $this->assertEquals(0.0, (float) $slip->gross_earnings);
        $this->assertEquals(0.0, (float) $slip->net_pay);
        $this->assertEquals(31, $snap['attendance']['Total Paid Days']);
        $this->assertEquals(1, $snap['attendance']['Present Days']);
        $this->assertEquals(2, $snap['attendance']['LWP']);
        $this->assertEquals(29, $snap['attendance']['Net Paid Days']);

        // Approved / closed batches cannot be recomputed
        $this->actingAs($admin)->post(route('payroll.batches.approve', $batch))->assertRedirect();
        $this->actingAs($admin)->post(route('payroll.batches.compute', $batch))
            ->assertSessionHasErrors('batch');

        $this->actingAs($admin)->post(route('payroll.batches.close', $batch))->assertRedirect();
        $this->actingAs($admin)->post(route('payroll.batches.compute', $batch))
            ->assertSessionHasErrors('batch');
    }

    public function test_r2_indian_financial_year_april_to_march_across_services_and_controllers(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);
        $paidType = LeaveType::create(['name' => 'Privilege Leave', 'is_paid' => true]);

        $employee = Employee::create([
            'first_name' => 'Financial',
            'last_name' => 'Year',
            'email' => 'fy.alignment@example.test',
            'is_active' => true,
            'additional_info' => ['annual_leave_days' => 12],
        ]);

        // Jan 2026 belongs to FY 2025-26 (April 2025 - March 2026); Apr 2026 belongs to FY 2026-27
        $balanceService = app(LeaveBalanceService::class);
        $this->assertSame(2025, $balanceService->financialYearForDate(Carbon::parse('2026-01-15')));
        $this->assertSame(2025, $balanceService->financialYearForDate(Carbon::parse('2026-03-31')));
        $this->assertSame(2026, $balanceService->financialYearForDate(Carbon::parse('2026-04-01')));
        $this->assertSame('FY 2025-26', $balanceService->financialYearLabel(2025));

        // 2 days leave in March 2026 + 1 day deduction via AbsenceDeductionService in Feb 2026 = 3 used in FY 2025, 0 used in FY 2026
        LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $paidType->id,
            'from_date' => '2026-03-20',
            'to_date' => '2026-03-21',
            'duration_days' => 2,
            'status' => 'approved',
        ]);
        app(AbsenceDeductionService::class)->applyLeaveOrSalaryDebit(
            $employee,
            Carbon::parse('2026-02-10'),
            1.0,
            'late_arrival',
            'fy-test-1',
            'Late pair in Feb 2026'
        );

        $this->assertDatabaseHas('leave_deductions', [
            'employee_id' => $employee->id,
            'year' => 2025,
        ]);
        $this->assertEquals(9.0, $balanceService->remainingLeaveDays($employee, 2025));
        $this->assertEquals(12.0, $balanceService->remainingLeaveDays($employee, 2026));

        // 1 day leave in April 2026 affects ONLY FY 2026
        LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $paidType->id,
            'from_date' => '2026-04-05',
            'to_date' => '2026-04-05',
            'duration_days' => 1,
            'status' => 'approved',
        ]);
        $this->assertEquals(9.0, $balanceService->remainingLeaveDays($employee, 2025));
        $this->assertEquals(11.0, $balanceService->remainingLeaveDays($employee, 2026));

        // PayslipSnapshotService leaveRows for March 2026 sees FY 2025-26 (3.0 total_availed), not April 2026
        $marSlip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'FY-MAR-2026',
            'name' => 'March 2026 Slip',
            'date_from' => '2026-03-01',
            'date_to' => '2026-03-31',
            'status' => 'computed',
        ]);
        $marSnap = app(PayslipSnapshotService::class)->build($marSlip);
        $this->assertEquals(2.0, $marSnap['leave_rows'][0]['availed']);
        $this->assertEquals(1.0, $marSnap['leave_rows'][0]['previous_used']);
        $this->assertEquals(3.0, $marSnap['leave_rows'][0]['total_availed']);
        $this->assertEquals(9.0, $marSnap['leave_rows'][0]['closing_balance']);

        // LeaveController requests filter by Indian FY bounds
        $this->actingAs($admin)
            ->get(route('leaves.requests', ['year' => 2025]))
            ->assertOk()
            ->assertSee('20/03/2026')
            ->assertDontSee('05/04/2026');

        // UTC timestamp crossing midnight into Asia/Kolkata FY boundary (2026-03-31 19:00 UTC = 2026-04-01 00:30 IST -> FY 2026)
        app(AbsenceDeductionService::class)->applyLeaveOrSalaryDebit(
            $employee,
            Carbon::create(2026, 3, 31, 19, 0, 0, 'UTC'),
            1.0,
            'late_arrival',
            'fy-utc-ist-boundary-1',
            'UTC->IST FY boundary test'
        );

        $boundaryDeduction = LeaveDeduction::where('idempotency_key', 'fy-utc-ist-boundary-1')->firstOrFail();
        $this->assertSame(2026, (int) $boundaryDeduction->year);
        $this->assertSame('2026-04-01', $boundaryDeduction->deduction_date->toDateString());
        $this->assertSame('2026-04', $boundaryDeduction->billing_month);
        $this->assertEquals(9.0, $balanceService->remainingLeaveDays($employee, 2025));
        $this->assertEquals(10.0, $balanceService->remainingLeaveDays($employee, 2026));
    }

    public function test_p1_09_dynamic_currency_and_reimbursement_plus_loan_settlement_on_batch_close(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        PayrollSetting::create([
            'default_currency_code' => 'USD',
            'include_attendance_in_payroll' => false,
            'include_leave_in_payroll' => false,
            'default_working_days_per_month' => 26,
        ]);
        LoanSetting::create([
            'default_currency_code' => 'USD',
            'default_payment_method' => 'salary_deduction',
        ]);
        PayrollSalaryRule::create([
            'name' => 'Basic Salary',
            'code' => 'BASIC',
            'sequence' => 10,
            'active' => true,
            'appears_on_payslip' => true,
            'condition_based_on' => 'Always True',
            'component_type' => 'earning',
            'calculation_type' => 'fixed',
            'fixed_amount' => 5000,
        ]);

        $employee = Employee::create([
            'first_name' => 'Dollar',
            'last_name' => 'Settled',
            'email' => 'dollar.settled@example.test',
            'is_active' => true,
        ]);

        $reimb = PayrollReimbursement::create([
            'reimbursement_number' => 'REIMB-USD-1',
            'employee_id' => $employee->id,
            'title' => 'Client Dinner',
            'category' => 'meals',
            'expense_date' => '2026-09-12',
            'amount' => 250,
            'currency_code' => 'USD',
            'status' => 'approved',
        ]);

        $loan = EmployeeLoan::create([
            'loan_number' => 'LN-USD-1',
            'employee_id' => $employee->id,
            'request_date' => '2026-08-01',
            'loan_amount' => 1000,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-09-01',
            'currency_code' => 'USD',
            'status' => 'approved',
            'total_amount' => 1000,
            'total_paid_amount' => 0,
            'balance_amount' => 1000,
        ]);
        $inst = EmployeeLoanInstallment::create([
            'employee_loan_id' => $loan->id,
            'installment_no' => 1,
            'payment_date' => '2026-09-01',
            'amount' => 500,
            'paid_amount' => 0,
            'remaining_amount' => 500,
            'status' => 'pending',
        ]);
        EmployeeLoanInstallment::create([
            'employee_loan_id' => $loan->id,
            'installment_no' => 2,
            'payment_date' => '2026-10-01',
            'amount' => 500,
            'paid_amount' => 0,
            'remaining_amount' => 500,
            'status' => 'pending',
        ]);

        $batch = PayrollPayslipBatch::create([
            'name' => 'September 2026 USD',
            'date_from' => '2026-09-01',
            'date_to' => '2026-09-30',
            'state' => 'draft',
        ]);

        $this->actingAs($admin)->post(route('payroll.batches.compute', $batch))->assertRedirect();

        $slip = PayrollPayslip::where('payroll_payslip_batch_id', $batch->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();

        $this->assertSame('USD', $slip->calculation_snapshot['currency']['code']);
        $this->assertSame('$', $slip->calculation_snapshot['currency']['symbol']);
        $this->assertEquals(5250.00, (float) $slip->gross_earnings);
        $this->assertEquals(500.00, (float) $slip->total_deductions);
        $this->assertEquals(4750.00, (float) $slip->net_pay);

        $html = view('payroll.payslip-pdf', [
            'payslip' => $slip,
            'slip' => $slip->calculation_snapshot,
        ])->render();
        $this->assertStringContainsString('$', $html);

        // Approve & Close settles reimbursement -> paid and loan installment -> paid
        $this->actingAs($admin)->post(route('payroll.batches.approve', $batch))->assertRedirect();
        $this->actingAs($admin)->post(route('payroll.batches.close', $batch))->assertRedirect();

        $this->assertSame('paid', $reimb->fresh()->status);
        $this->assertNotNull($reimb->fresh()->paid_at);

        $inst->refresh();
        $loan->refresh();
        $this->assertSame('paid', $inst->status);
        $this->assertSame('salary_deduction', $inst->payment_method);
        $this->assertEquals(500.00, (float) $inst->paid_amount);
        $this->assertEquals(0.00, (float) $inst->remaining_amount);
        $this->assertEquals(500.00, (float) $loan->total_paid_amount);
        $this->assertEquals(500.00, (float) $loan->balance_amount);
    }
}
