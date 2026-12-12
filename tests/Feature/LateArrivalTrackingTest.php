<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AttendanceRegularizationRequest;
use App\Models\Employee;
use App\Models\EmployeeWorkInformation;
use App\Models\LeaveDeduction;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
use App\Models\PayrollDeduction;
use App\Models\PayrollSetting;
use App\Models\User;
use App\Models\WorkFromHomeDay;
use App\Services\AbsenceDeductionService;
use App\Services\LateArrivalService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LateArrivalTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_office_check_in_at_10_30_00_is_on_time_and_past_10_30_is_late_in_employee_timezone(): void
    {
        $user = User::factory()->create(['access_level' => 'employee']);
        $employee = Employee::create([
            'user_id' => $user->id,
            'first_name' => 'Timezone',
            'last_name' => 'Checker',
            'email' => 'tz-checker@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        // 10:30:00 IST == 05:00:00 UTC
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 5, 0, 0, 'UTC'));
        $this->post(route('attendance.toggle'))->assertSessionHas('status', 'Checked in.');
        $onTimeRecord = AttendanceRecord::where('employee_id', $employee->id)->whereDate('attendance_date', '2026-08-03')->firstOrFail();
        $this->assertFalse($onTimeRecord->is_late);
        $this->assertSame(0, $onTimeRecord->late_minutes);
        $this->assertSame('on_time', $onTimeRecord->arrival_status);

        // 10:30:01 IST == 05:00:01 UTC -> late (>= 1 min)
        Carbon::setTestNow(Carbon::create(2026, 8, 4, 5, 0, 1, 'UTC'));
        $this->post(route('attendance.toggle'))->assertSessionHas('status', 'Checked in (Late Arrival by 1 min).');
        $lateOneSec = AttendanceRecord::where('employee_id', $employee->id)->whereDate('attendance_date', '2026-08-04')->firstOrFail();
        $this->assertTrue($lateOneSec->is_late);
        $this->assertSame(1, $lateOneSec->late_minutes);
        $this->assertSame('late', $lateOneSec->arrival_status);

        // 10:45:00 IST == 05:15:00 UTC -> late by 15 min
        Carbon::setTestNow(Carbon::create(2026, 8, 5, 5, 15, 0, 'UTC'));
        $this->post(route('attendance.toggle'))->assertSessionHas('status', 'Checked in (Late Arrival by 15 min).');
        $late15 = AttendanceRecord::where('employee_id', $employee->id)->whereDate('attendance_date', '2026-08-05')->firstOrFail();
        $this->assertTrue($late15->is_late);
        $this->assertSame(15, $late15->late_minutes);

        // Same-day check-out / duplicate toggle does not alter check-in late flag or double count
        Carbon::setTestNow(Carbon::create(2026, 8, 5, 12, 0, 0, 'UTC'));
        $this->post(route('attendance.toggle'))->assertSessionHas('status', 'Checked out.');
        $this->assertCount(1, AttendanceRecord::where('employee_id', $employee->id)->whereDate('attendance_date', '2026-08-05')->get());
        $this->assertEquals(1.0, (float) LeaveDeduction::where('employee_id', $employee->id)->sum('days'));
    }

    public function test_wfh_day_check_in_past_10_30_is_exempt_from_late_arrival(): void
    {
        $user = User::factory()->create(['access_level' => 'employee']);
        $employee = Employee::create([
            'user_id' => $user->id,
            'first_name' => 'WFH',
            'last_name' => 'Exempt',
            'email' => 'wfh-exempt@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ]);

        $wfhType = LeaveType::firstOrCreate(
            ['code' => LeaveType::WORK_FROM_HOME_CODE],
            ['name' => 'Work From Home', 'is_paid' => false]
        );
        $leaveRequest = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $wfhType->id,
            'from_date' => '2026-08-06',
            'to_date' => '2026-08-06',
            'duration_days' => 1,
            'duration_hours' => 8,
            'status' => 'approved',
        ]);
        WorkFromHomeDay::create([
            'leave_request_id' => $leaveRequest->id,
            'employee_id' => $employee->id,
            'wfh_date' => '2026-08-06',
            'billing_month' => '2026-08',
            'tier' => 'intimation',
            'status' => 'intimated',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 8, 6, 6, 0, 0, 'UTC')); // 11:30 AM IST
        $this->actingAs($user)
            ->post(route('attendance.toggle'))
            ->assertSessionHas('status', 'Checked in (Work From Home).');

        $record = AttendanceRecord::where('employee_id', $employee->id)->whereDate('attendance_date', '2026-08-06')->firstOrFail();
        $this->assertSame('wfh', $record->work_mode);
        $this->assertFalse($record->is_late);
        $this->assertSame(0, $record->late_minutes);
        $this->assertSame('wfh', $record->arrival_status);
    }

    public function test_two_late_days_deduct_one_leave_four_deduct_two_and_regularization_reverses_pending_only(): void
    {
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);
        PayrollSetting::create(['default_currency_code' => 'INR', 'default_working_days_per_month' => 26, 'default_working_hours_per_day' => 8]);

        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $employee = Employee::create([
            'first_name' => 'Late',
            'last_name' => 'Pair',
            'email' => 'late-pair@example.test',
            'is_active' => true,
            'additional_info' => [
                'annual_leave_days' => 2,
                'payroll_earnings' => [['name' => 'BASIC', 'amount' => 26000]],
            ],
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ]);

        $this->actingAs($admin);

        // 4 late office days -> 2 pairs:
        // Pair 1 deducts 1 leave (1 remaining); Pair 2 deducts 1 leave (0 remaining)
        foreach (['2026-08-03', '2026-08-04', '2026-08-05', '2026-08-06'] as $date) {
            $this->post(route('attendance.records.store'), [
                'employee_id' => $employee->id,
                'attendance_date' => $date,
                'check_in_at' => "{$date} 10:35:00",
                'work_mode' => 'office',
            ])->assertSessionHas('status');
        }

        // Duplicate check-in on same date via service does not double-count
        app(LateArrivalService::class)->recordCheckIn(
            $employee,
            Carbon::parse('2026-08-06 10:40:00', 'Asia/Kolkata'),
            null,
            'biometric',
            'office'
        );

        $this->assertEquals(2.0, (float) LeaveDeduction::where('employee_id', $employee->id)->where('billing_month', '2026-08')->sum('days'));

        // Idempotent re-sync does not create extra rows
        app(AbsenceDeductionService::class)->syncLateArrivalPenaltiesForMonth($employee, '2026-08');
        $this->assertCount(2, LeaveDeduction::where('employee_id', $employee->id)->where('billing_month', '2026-08')->get());

        // Add 5th & 6th late days (leaves are now exhausted -> falls back to PayrollDeduction salary debit)
        foreach (['2026-08-07', '2026-08-10'] as $date) {
            $this->post(route('attendance.records.store'), [
                'employee_id' => $employee->id,
                'attendance_date' => $date,
                'check_in_at' => "{$date} 10:45:00",
                'work_mode' => 'office',
            ]);
        }

        $pair3Payroll = PayrollDeduction::where('employee_id', $employee->id)
            ->where('idempotency_key', "late_pair:{$employee->id}:2026-08:3")
            ->firstOrFail();
        $this->assertSame('pending', $pair3Payroll->status);
        $this->assertEquals(1.0, (float) $pair3Payroll->salary_debit_days);
        $this->assertEquals(1000.00, (float) $pair3Payroll->amount);

        // Regularize 2026-08-10 -> drops late days from 6 to 5 (expected pairs = 2), reversing pending pair #3
        $reg = AttendanceRegularizationRequest::create([
            'employee_id' => $employee->id,
            'category' => 'Forgot Punch',
            'reason' => 'Biometric down',
            'from_at' => Carbon::parse('2026-08-10 09:30:00', 'Asia/Kolkata'),
            'to_at' => Carbon::parse('2026-08-10 18:30:00', 'Asia/Kolkata'),
            'status' => 'requested',
        ]);

        $this->patch(route('attendance.regularization.approve', $reg))
            ->assertSessionHas('status', 'Regularization approved.');

        $this->assertDatabaseMissing('payroll_deductions', ['id' => $pair3Payroll->id]);
        $this->assertCount(2, LeaveDeduction::where('employee_id', $employee->id)->where('billing_month', '2026-08')->get());

        // If a payroll deduction is already 'applied' (approved payslip), regularization preserves it
        $this->post(route('attendance.records.store'), [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-08-11',
            'check_in_at' => '2026-08-11 10:45:00',
            'work_mode' => 'office',
        ]);
        $appliedPair = PayrollDeduction::where('employee_id', $employee->id)
            ->where('idempotency_key', "late_pair:{$employee->id}:2026-08:3")
            ->firstOrFail();
        $appliedPair->update(['status' => 'applied']);

        $reg2 = AttendanceRegularizationRequest::create([
            'employee_id' => $employee->id,
            'category' => 'Client Site',
            'reason' => 'Late entry approved',
            'from_at' => Carbon::parse('2026-08-11 09:30:00', 'Asia/Kolkata'),
            'to_at' => Carbon::parse('2026-08-11 18:30:00', 'Asia/Kolkata'),
            'status' => 'requested',
        ]);
        $this->patch(route('attendance.regularization.approve', $reg2));

        // Applied pair #3 is preserved; reversible pair #2 leave deduction is trimmed to match expectedPairs=2 total active slots
        $this->assertSame('applied', $appliedPair->fresh()->status);
        $this->assertCount(1, LeaveDeduction::where('employee_id', $employee->id)->where('billing_month', '2026-08')->get());
    }

    public function test_employee_attendance_records_are_scoped_and_reporting_is_admin_only(): void
    {
        $emp1User = User::factory()->create(['access_level' => 'employee']);
        $emp1 = Employee::create([
            'user_id' => $emp1User->id,
            'first_name' => 'Scoped',
            'last_name' => 'One',
            'email' => 'scoped1@example.test',
            'is_active' => true,
        ]);
        $emp2 = Employee::create([
            'first_name' => 'Secret',
            'last_name' => 'Two',
            'email' => 'scoped2@example.test',
            'is_active' => true,
        ]);

        AttendanceRecord::create([
            'employee_id' => $emp1->id,
            'attendance_date' => '2026-08-03',
            'check_in_at' => '2026-08-03 10:35:00',
            'work_mode' => 'office',
            'is_late' => true,
            'late_minutes' => 5,
            'arrival_status' => 'late',
            'status' => 'open',
        ]);
        AttendanceRecord::create([
            'employee_id' => $emp2->id,
            'attendance_date' => '2026-08-03',
            'check_in_at' => '2026-08-03 10:40:00',
            'work_mode' => 'office',
            'is_late' => true,
            'late_minutes' => 10,
            'arrival_status' => 'late',
            'status' => 'open',
        ]);

        $this->actingAs($emp1User)
            ->get(route('attendance.records', ['month' => '2026-08']))
            ->assertOk()
            ->assertSee('Scoped One')
            ->assertDontSee('Secret Two');

        $this->actingAs($emp1User)->get(route('attendance.reporting'))->assertForbidden();
        $this->actingAs($emp1User)->post(route('attendance.records.store'), [])->assertForbidden();
    }
}
