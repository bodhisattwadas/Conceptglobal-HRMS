<?php

namespace Tests\Feature;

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
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkFromHomePolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedWfhEnvironment(): array
    {
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);
        PayrollSetting::create(['default_currency_code' => 'INR', 'default_working_days_per_month' => 26, 'default_working_hours_per_day' => 8]);
        $wfhType = LeaveType::firstOrCreate(
            ['code' => LeaveType::WORK_FROM_HOME_CODE],
            ['name' => 'Work From Home', 'is_paid' => false]
        );
        $paidLeaveType = LeaveType::create(['name' => 'Paid Leave', 'is_paid' => true, 'default_days' => 12]);

        $srManagerUser = User::factory()->create([
            'access_level' => 'employee',
            'module_permissions' => ['wfh.request', 'wfh.approve', 'wfh.team.view'],
        ]);
        $srManager = Employee::create([
            'user_id' => $srManagerUser->id,
            'first_name' => 'Sr',
            'last_name' => 'Manager',
            'email' => 'sr-mgr-wfh@example.test',
            'is_active' => true,
        ]);

        $employeeUser = User::factory()->create([
            'access_level' => 'employee',
            'module_permissions' => ['wfh.request'],
        ]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Remote',
            'last_name' => 'Dev',
            'email' => 'remote-dev@example.test',
            'is_active' => true,
            'additional_info' => [
                'annual_leave_days' => 2,
                'payroll_earnings' => [['name' => 'BASIC', 'amount' => 26000]],
            ],
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'reporting_manager_id' => $srManager->id,
            'is_active' => true,
        ]);

        $otherUser = User::factory()->create([
            'access_level' => 'employee',
            'module_permissions' => ['wfh.request', 'wfh.approve'],
        ]);
        $otherManager = Employee::create([
            'user_id' => $otherUser->id,
            'first_name' => 'Other',
            'last_name' => 'Manager',
            'email' => 'other-mgr-wfh@example.test',
            'is_active' => true,
        ]);

        $hrUser = User::factory()->create(['access_level' => 'super_admin']);

        return compact('wfhType', 'paidLeaveType', 'srManagerUser', 'srManager', 'employeeUser', 'employee', 'otherUser', 'otherManager', 'hrUser');
    }

    public function test_specific_non_contiguous_dates_intimation_and_per_date_overlap_check(): void
    {
        $env = $this->seedWfhEnvironment();
        Carbon::setTestNow(Carbon::create(2026, 8, 1, 9, 0, 0));

        // Existing approved leave on 2026-08-06 (inside bounding box 2026-08-03..2026-08-10, but NOT in specific_dates)
        LeaveRequest::create([
            'employee_id' => $env['employee']->id,
            'leave_type_id' => $env['paidLeaveType']->id,
            'from_date' => '2026-08-06',
            'to_date' => '2026-08-06',
            'duration_days' => 1,
            'duration_hours' => 8,
            'status' => 'approved',
        ]);

        $this->actingAs($env['employeeUser']);

        // First 2 specific non-contiguous dates -> auto-entertained via intimation to Sr. Manager
        $resp = $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-08-03', '2026-08-10'],
            'description' => 'Non-contiguous WFH days',
        ]);

        $wfh = LeaveRequest::where('employee_id', $env['employee']->id)->workFromHome()->firstOrFail();
        $resp->assertRedirect(route('work-from-home.requests.show', $wfh));

        $this->assertSame('intimation', $wfh->wfh_tier);
        $this->assertSame('approved', $wfh->status);
        $this->assertSame($env['srManager']->id, $wfh->intimated_to_employee_id);
        $this->assertSame(['2026-08-03', '2026-08-10'], $wfh->requested_dates);
        $this->assertEquals(2.0, (float) $wfh->duration_days);

        $days = WorkFromHomeDay::where('leave_request_id', $wfh->id)->orderBy('wfh_date')->get();
        $this->assertCount(2, $days);
        $this->assertSame(['intimated', 'intimated'], $days->pluck('status')->all());
        $this->assertSame(['intimation', 'intimation'], $days->pluck('tier')->all());

        // Overlapping a specific date with an existing leave is rejected
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-08-06'],
            'description' => 'Overlap with leave',
        ])->assertSessionHasErrors('from_date');
    }

    public function test_days_three_and_four_require_reporting_manager_and_two_days_lead_time_and_prior_approval(): void
    {
        $env = $this->seedWfhEnvironment();
        Carbon::setTestNow(Carbon::create(2026, 8, 10, 9, 0, 0));

        $this->actingAs($env['employeeUser']);

        // Use first 2 intimation days
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-08-10', '2026-08-11'],
            'description' => 'First two intimation days',
        ])->assertRedirect();

        // Day 3 with < 2 days lead time (applied Aug 10 for Aug 11 or Aug 11 for Aug 12) -> rejected
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-08-11'], // overlap or lead time
            'description' => 'Overlap test',
        ])->assertSessionHasErrors('from_date');

        Carbon::setTestNow(Carbon::create(2026, 8, 11, 9, 0, 0));
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-08-12'], // only 1 day lead time
            'description' => 'Insufficient lead time',
        ])->assertSessionHasErrors('from_date');

        // Days 3 & 4 with >= 2 days advance lead time (Aug 11 -> Aug 13, Aug 14)
        $resp = $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-08-13', '2026-08-14'],
            'description' => 'Days 3 and 4 with advance notice',
        ]);
        $pendingWfh = LeaveRequest::where('employee_id', $env['employee']->id)
            ->where('wfh_tier', 'sr_manager_approval')
            ->firstOrFail();
        $resp->assertRedirect(route('work-from-home.requests.show', $pendingWfh));
        $this->assertSame('to_approve', $pendingWfh->status);
        $this->assertSame(
            ['to_approve', 'to_approve'],
            WorkFromHomeDay::where('leave_request_id', $pendingWfh->id)->pluck('status')->all()
        );

        // Non-admin employees (including reporting manager with legacy permissions) cannot approve
        $this->actingAs($env['employeeUser'])
            ->patch(route('work-from-home.approvals.approve', $pendingWfh))
            ->assertForbidden();
        $this->actingAs($env['srManagerUser'])
            ->patch(route('work-from-home.approvals.approve', $pendingWfh))
            ->assertForbidden();
        $this->actingAs($env['otherUser'])
            ->patch(route('work-from-home.approvals.approve', $pendingWfh))
            ->assertForbidden();

        // Same-day approval on 2026-08-13 is rejected (must be strictly prior to WFH date)
        Carbon::setTestNow(Carbon::create(2026, 8, 13, 8, 0, 0));
        $this->actingAs($env['hrUser'])
            ->patch(route('work-from-home.approvals.approve', $pendingWfh))
            ->assertSessionHasErrors('status');
        $this->assertSame('to_approve', $pendingWfh->fresh()->status);

        // Prior-day approval by Admin on 2026-08-12 succeeds
        Carbon::setTestNow(Carbon::create(2026, 8, 12, 16, 0, 0));
        $this->actingAs($env['hrUser'])
            ->patch(route('work-from-home.approvals.approve', $pendingWfh))
            ->assertSessionHas('status', 'Work from home request approved.');

        $this->assertSame('approved', $pendingWfh->fresh()->status);
        $this->assertSame(
            ['approved', 'approved'],
            WorkFromHomeDay::where('leave_request_id', $pendingWfh->id)->pluck('status')->all()
        );
    }

    public function test_days_three_and_four_require_assigned_reporting_manager(): void
    {
        $env = $this->seedWfhEnvironment();
        $env['employee']->workInformation()->update(['reporting_manager_id' => null]);

        Carbon::setTestNow(Carbon::create(2026, 8, 1, 9, 0, 0));
        $this->actingAs($env['employeeUser']);

        // 3 days in one request without reporting manager -> rejected
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-08-05', '2026-08-06', '2026-08-07'],
            'description' => 'No manager assigned',
        ])->assertSessionHasErrors('employee_id');
    }

    public function test_more_than_four_wfh_days_rejected_refusal_restores_quota_and_excess_absence_deducts_leave_then_salary(): void
    {
        $env = $this->seedWfhEnvironment();
        Carbon::setTestNow(Carbon::create(2026, 8, 1, 9, 0, 0));

        $this->actingAs($env['employeeUser']);

        // Apply for 5 days in a month -> rejected
        $this->post(route('work-from-home.requests.store'), [
            'from_date' => '2026-08-10',
            'to_date' => '2026-08-14',
            'description' => '5 days attempt',
        ])->assertSessionHasErrors('from_date');

        // Apply 2 intimation days + 2 approval-tier days
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-08-03', '2026-08-04'],
            'description' => 'Days 1-2',
        ])->assertRedirect();

        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-08-10', '2026-08-11'],
            'description' => 'Days 3-4',
        ])->assertRedirect();

        $pending = LeaveRequest::where('employee_id', $env['employee']->id)
            ->where('wfh_tier', 'sr_manager_approval')
            ->firstOrFail();

        // 5th day in same month is rejected while 4 slots are active
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-08-18'],
            'description' => '5th day blocked',
        ])->assertSessionHasErrors('from_date');

        // Non-admin Sr. Manager gets 403; Admin refuses days 3-4 -> restores monthly quota
        $this->actingAs($env['srManagerUser'])
            ->patch(route('work-from-home.approvals.refuse', $pending), ['reason' => 'Reschedule'])
            ->assertForbidden();

        $this->actingAs($env['hrUser'])
            ->patch(route('work-from-home.approvals.refuse', $pending), ['reason' => 'Reschedule'])
            ->assertSessionHas('status', 'Work from home request refused.');

        $this->actingAs($env['employeeUser'])
            ->post(route('work-from-home.requests.store'), [
                'specific_dates' => ['2026-08-18', '2026-08-19'],
                'description' => 'Re-applied days 3-4',
            ])->assertRedirect();

        // Employee cannot record excess absence; only HR / wfh.manage can
        $this->actingAs($env['employeeUser'])
            ->post(route('work-from-home.excess-absence'), [
                'employee_id' => $env['employee']->id,
                'absence_date' => '2026-08-24',
            ])->assertForbidden();

        // HR records 3 extra unapproved WFH absence days (employee has 2 annual leaves):
        // Day 1 & Day 2 deduct 1 leave each; Day 3 (post-exhaustion) creates 1-day PayrollDeduction (INR 1000)
        $this->actingAs($env['hrUser']);
        $this->post(route('work-from-home.excess-absence'), [
            'employee_id' => $env['employee']->id,
            'absence_date' => '2026-08-24',
            'reason' => 'Unapproved WFH day 5',
        ])->assertSessionHas('status');

        $this->post(route('work-from-home.excess-absence'), [
            'employee_id' => $env['employee']->id,
            'absence_date' => '2026-08-25',
            'reason' => 'Unapproved WFH day 6',
        ])->assertSessionHas('status');

        $this->post(route('work-from-home.excess-absence'), [
            'employee_id' => $env['employee']->id,
            'absence_date' => '2026-08-26',
            'reason' => 'Unapproved WFH day 7',
        ])->assertSessionHas('status');

        // Duplicate call for same date is idempotent
        $this->post(route('work-from-home.excess-absence'), [
            'employee_id' => $env['employee']->id,
            'absence_date' => '2026-08-26',
        ])->assertSessionHas('status');

        $this->assertEquals(2.0, (float) LeaveDeduction::where('employee_id', $env['employee']->id)->where('source_type', 'wfh_excess')->sum('days'));
        $payrollDebits = PayrollDeduction::where('employee_id', $env['employee']->id)->where('source_type', 'wfh_excess')->get();
        $this->assertCount(1, $payrollDebits);
        $this->assertEquals(1.0, (float) $payrollDebits->first()->salary_debit_days);
        $this->assertEquals(1000.00, (float) $payrollDebits->first()->amount);
    }

    public function test_wfh_excludes_weekends_enforces_two_working_days_lead_time_and_shows_updated_quota_instruction(): void
    {
        $env = $this->seedWfhEnvironment();
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10, 0, 0, 'Asia/Kolkata')); // Monday

        $this->actingAs($env['employeeUser']);

        // Create view displays the updated approval instruction and weekend-blocking calendar
        $this->get(route('work-from-home.requests.create'))
            ->assertOk()
            ->assertSee('Sr.Manager approval must be requested at least 2 working days before the WFH date.')
            ->assertSee('flatpickr')
            ->assertSee('disableWeekends');

        // Specific Saturday/Sunday dates are rejected
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-12-19', '2026-12-20'], // Sat, Sun
            'description' => 'Weekend specific dates',
        ])->assertSessionHasErrors('from_date');

        // Weekend-only date range is rejected
        $this->post(route('work-from-home.requests.store'), [
            'from_date' => '2026-12-19', // Saturday
            'to_date' => '2026-12-20', // Sunday
            'description' => 'Weekend-only range',
        ])->assertSessionHasErrors('from_date');

        // Range spanning a weekend (Fri Dec 18 -> Mon Dec 21) excludes Sat/Sun and counts 2 working days (slots 1-2 intimation)
        $rangeResp = $this->post(route('work-from-home.requests.store'), [
            'from_date' => '2026-12-18', // Friday
            'to_date' => '2026-12-21', // Monday
            'description' => 'Range across weekend',
        ]);
        $rangeWfh = LeaveRequest::where('employee_id', $env['employee']->id)
            ->where('description', 'Range across weekend')
            ->firstOrFail();
        $rangeResp->assertRedirect(route('work-from-home.requests.show', $rangeWfh));
        $this->assertSame(['2026-12-18', '2026-12-21'], $rangeWfh->requested_dates);
        $this->assertEquals(2.0, (float) $rangeWfh->duration_days);
        $this->assertSame('intimation', $rangeWfh->wfh_tier);
        $this->assertSame(['2026-12-18', '2026-12-21'], WorkFromHomeDay::where('leave_request_id', $rangeWfh->id)->orderBy('wfh_date')->pluck('wfh_date')->map->toDateString()->all());

        // Edit view on a draft also shows the updated approval instruction
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-12-29'],
            'description' => 'Draft for edit instruction check',
            'submit_action' => 'draft',
        ])->assertRedirect();
        $draftForEdit = LeaveRequest::where('description', 'Draft for edit instruction check')->firstOrFail();
        $this->get(route('work-from-home.requests.edit', $draftForEdit))
            ->assertOk()
            ->assertSee('Sr.Manager approval must be requested at least 2 working days before the WFH date.')
            ->assertSee('flatpickr')
            ->assertSee('disableWeekends');
        $draftForEdit->wfhDays()->delete();
        $draftForEdit->delete();

        // Now slots 1-2 in Dec are used; slot 3 requires at least 2 WORKING days lead time:
        // Applying on Friday Dec 25 for Monday Dec 28 -> 3 calendar days, but only 1 working day (Mon) -> REJECTED
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 10, 0, 0, 'Asia/Kolkata')); // Friday
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-12-28'], // Monday
            'description' => 'Friday for Monday only 1 working day',
        ])->assertSessionHasErrors('from_date');

        // Applying on Friday Dec 25 for Tuesday Dec 29 -> 2 working days (Mon, Tue) -> ACCEPTED
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-12-29'], // Tuesday
            'description' => 'Friday for Tuesday 2 working days',
        ])->assertSessionHasNoErrors()->assertRedirect();

        // Applying on Thursday Dec 24 for Monday Dec 28 -> 2 working days (Fri, Mon) -> ACCEPTED
        Carbon::setTestNow(Carbon::create(2026, 12, 24, 10, 0, 0, 'Asia/Kolkata')); // Thursday
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-12-28'], // Monday
            'description' => 'Thursday for Monday 2 working days',
        ])->assertSessionHasNoErrors()->assertRedirect();
    }
}
