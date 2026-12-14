<?php

namespace Tests\Unit;

use App\Models\Employee;
use App\Models\EmployeeWorkInformation;
use App\Models\LeaveDeduction;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
use App\Models\PayrollDeduction;
use App\Models\PayrollSetting;
use App\Models\WorkFromHomeDay;
use App\Services\AbsenceDeductionService;
use App\Services\LateArrivalService;
use App\Services\LeaveBalanceService;
use App\Services\WorkFromHomePolicyService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AbsenceAndBalanceServicesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, string, string, bool, int, string}>
     */
    public static function lateEvaluationProvider(): array
    {
        return [
            'exact_10_30_00_ist_on_time' => ['Asia/Kolkata', '2026-08-10 10:30:00', 'office', false, 0, 'on_time'],
            'one_second_past_10_30_ist_late' => ['Asia/Kolkata', '2026-08-10 10:30:01', 'office', true, 1, 'late'],
            'one_minute_past_10_30_ist_late' => ['Asia/Kolkata', '2026-08-10 10:31:00', 'office', true, 1, 'late'],
            'twelve_minutes_past_10_30_ny_late' => ['America/New_York', '2026-08-10 10:42:00', 'office', true, 12, 'late'],
            'wfh_mode_exempt_even_at_noon' => ['Asia/Kolkata', '2026-08-10 12:00:00', 'wfh', false, 0, 'wfh'],
        ];
    }

    #[DataProvider('lateEvaluationProvider')]
    public function test_late_arrival_evaluation_boundaries(
        string $timezone,
        string $localCheckIn,
        string $workMode,
        bool $expectedLate,
        int $expectedMinutes,
        string $expectedStatus
    ): void {
        $employee = Employee::create([
            'first_name' => 'Unit',
            'last_name' => 'Tester',
            'email' => 'unit-late-'.md5($timezone.$localCheckIn.$workMode).'@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'timezone' => $timezone,
            'is_active' => true,
        ]);

        $checkInUtc = Carbon::parse($localCheckIn, $timezone)->utc();
        $result = app(LateArrivalService::class)->evaluate($checkInUtc, $employee, $workMode);

        $this->assertSame('2026-08-10', $result['attendance_date']);
        $this->assertSame($expectedLate, $result['is_late']);
        $this->assertSame($expectedMinutes, $result['late_minutes']);
        $this->assertSame($expectedStatus, $result['arrival_status']);
    }

    public function test_absence_deduction_splits_remaining_leave_and_salary_debit_and_is_idempotent(): void
    {
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);
        PayrollSetting::create(['default_currency_code' => 'INR', 'default_working_days_per_month' => 20, 'default_working_hours_per_day' => 8]);

        $employee = Employee::create([
            'first_name' => 'Split',
            'last_name' => 'Deduction',
            'email' => 'split-ded@example.test',
            'is_active' => true,
            'additional_info' => [
                'annual_leave_days' => 1,
                'payroll_earnings' => [['name' => 'BASIC', 'amount' => 20000]],
            ],
        ]);

        $service = app(AbsenceDeductionService::class);
        $date = Carbon::parse('2026-08-15');

        $first = $service->applyLeaveOrSalaryDebit(
            $employee,
            $date,
            2.0,
            'wfh_excess',
            'unit-split-key',
            '2 days excess absence'
        );

        $this->assertFalse($first['already_applied']);
        $this->assertEquals(1.0, $first['leave_days']);
        $this->assertEquals(1.0, $first['salary_debit_days']);
        $this->assertEquals(1000.0, $first['salary_debit_amount']);

        $repeat = $service->applyLeaveOrSalaryDebit(
            $employee,
            $date,
            2.0,
            'wfh_excess',
            'unit-split-key',
            '2 days excess absence'
        );

        $this->assertTrue($repeat['already_applied']);
        $this->assertCount(1, LeaveDeduction::where('idempotency_key', 'unit-split-key')->get());
        $this->assertCount(1, PayrollDeduction::where('idempotency_key', 'unit-split-key')->get());
        $this->assertEquals(0.0, app(LeaveBalanceService::class)->remainingLeaveDays($employee, 2026));
    }

    public function test_wfh_policy_service_date_expansion_quota_and_lead_time_boundaries(): void
    {
        $manager = Employee::create(['first_name' => 'Mgr', 'last_name' => 'Unit', 'email' => 'mgr-unit@example.test', 'is_active' => true]);
        $employee = Employee::create(['first_name' => 'Emp', 'last_name' => 'Unit', 'email' => 'emp-unit@example.test', 'is_active' => true]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'reporting_manager_id' => $manager->id,
            'is_active' => true,
        ]);
        $wfhType = LeaveType::firstOrCreate(
            ['code' => LeaveType::WORK_FROM_HOME_CODE],
            ['name' => 'Work From Home', 'is_paid' => false]
        );

        $policy = app(WorkFromHomePolicyService::class);

        $this->assertSame(
            ['2026-08-03', '2026-08-05', '2026-08-10'],
            $policy->expandDates(['2026-08-10', '2026-08-03', '2026-08-05', '2026-08-03'], null, null)
        );
        $this->assertSame(
            ['2026-08-03', '2026-08-04', '2026-08-05'],
            $policy->expandDates(null, '2026-08-01', '2026-08-05')
        );
        $this->assertSame(1, $policy->workingDaysBetween(Carbon::parse('2026-08-14'), Carbon::parse('2026-08-17')));
        $this->assertSame(2, $policy->workingDaysBetween(Carbon::parse('2026-08-13'), Carbon::parse('2026-08-17')));
        $this->assertSame(2, $policy->workingDaysBetween(Carbon::parse('2026-08-14'), Carbon::parse('2026-08-18')));

        // Existing 2 intimation days in 2026-08
        $existingReq = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $wfhType->id,
            'from_date' => '2026-08-01',
            'to_date' => '2026-08-02',
            'duration_days' => 2,
            'duration_hours' => 16,
            'status' => 'approved',
            'wfh_tier' => 'intimation',
        ]);
        foreach (['2026-08-01', '2026-08-02'] as $d) {
            WorkFromHomeDay::create([
                'leave_request_id' => $existingReq->id,
                'employee_id' => $employee->id,
                'wfh_date' => $d,
                'billing_month' => '2026-08',
                'tier' => 'intimation',
                'status' => 'intimated',
            ]);
        }

        $quota = $policy->quotaSummary($employee, '2026-08');
        $this->assertSame(2, $quota['used_total']);
        $this->assertSame(0, $quota['intimation_remaining']);
        $this->assertSame(2, $quota['approval_remaining']);

        // Exactly 2 days lead time (applied Aug 10 for Aug 12) succeeds for day 3
        $eval = $policy->evaluateForSubmission($employee, ['2026-08-12'], Carbon::parse('2026-08-10 23:00:00'));
        $this->assertSame('sr_manager_approval', $eval['wfh_tier']);
        $this->assertSame('to_approve', $eval['request_status']);

        // 1 day lead time (applied Aug 11 for Aug 12) throws ValidationException
        $this->expectException(ValidationException::class);
        $policy->evaluateForSubmission($employee, ['2026-08-12'], Carbon::parse('2026-08-11 09:00:00'));
    }
}
