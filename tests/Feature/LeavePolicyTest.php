<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeavePolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_paid_leave_request_cannot_exceed_annual_entitlement(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'super_admin']));
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);
        $employee = Employee::create(['first_name' => 'Leave', 'last_name' => 'User', 'email' => 'leave-user@example.test', 'is_active' => true]);
        $type = LeaveType::create(['name' => 'Paid Leave', 'is_paid' => true, 'default_days' => 12]);

        LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $type->id,
            'from_date' => '2026-01-01',
            'to_date' => '2026-01-10',
            'duration_days' => 10,
            'duration_hours' => 80,
            'remaining_legal_leaves' => 2,
            'status' => 'approved',
        ]);

        $this->post(route('leaves.requests.store'), [
            'employee_id' => $employee->id,
            'leave_type_id' => $type->id,
            'from_date' => '2026-02-02',
            'to_date' => '2026-02-04',
        ])->assertInvalid('from_date');
    }

    public function test_approval_updates_remaining_balance(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'super_admin']));
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);
        $employee = Employee::create(['first_name' => 'Approval', 'last_name' => 'User', 'email' => 'approval-user@example.test', 'is_active' => true]);
        $type = LeaveType::create(['name' => 'Paid Leave', 'is_paid' => true, 'default_days' => 12]);

        $request = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $type->id,
            'from_date' => '2026-03-01',
            'to_date' => '2026-03-03',
            'duration_days' => 3,
            'duration_hours' => 24,
            'remaining_legal_leaves' => 12,
            'status' => 'to_approve',
        ]);

        $this->patch(route('leaves.approvals.approve', $request))->assertSessionHas('status', 'Leave request approved.');

        $this->assertDatabaseHas('leave_requests', [
            'id' => $request->id,
            'status' => 'approved',
            'remaining_legal_leaves' => 9,
        ]);
    }

    public function test_employee_cannot_access_leave_approvals(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'employee']));

        $this->getJson(route('leaves.approvals'))->assertForbidden();
    }

    public function test_time_off_type_can_be_updated_and_deleted(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'super_admin']));
        $type = LeaveType::create(['name' => 'Medical', 'approval' => 'Approved by Time Off Officer', 'color' => '#6f5b9a', 'is_paid' => true, 'default_days' => 12]);

        $this->put(route('leaves.types.update', $type), [
            'name' => 'Medical Leave',
            'approval' => 'By Employee Manager',
            'color' => '#123456',
            'is_paid' => '1',
            'default_days' => '10',
        ])->assertRedirect(route('leaves.types'));

        $this->assertDatabaseHas('leave_types', [
            'id' => $type->id,
            'name' => 'Medical Leave',
            'approval' => 'By Employee Manager',
            'color' => '#123456',
            'is_paid' => true,
            'default_days' => 10,
        ]);

        $this->delete(route('leaves.types.destroy', $type))->assertRedirect(route('leaves.types'));

        $this->assertDatabaseMissing('leave_types', ['id' => $type->id]);
    }

    public function test_time_off_type_used_by_requests_cannot_be_deleted(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'super_admin']));
        $employee = Employee::create(['first_name' => 'Used', 'last_name' => 'Type', 'email' => 'used-type@example.test', 'is_active' => true]);
        $type = LeaveType::create(['name' => 'Used Leave', 'approval' => 'By Employee Manager', 'color' => '#6f5b9a', 'is_paid' => true, 'default_days' => 12]);

        LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $type->id,
            'from_date' => '2026-04-01',
            'to_date' => '2026-04-01',
            'duration_days' => 1,
            'duration_hours' => 8,
            'remaining_legal_leaves' => 11,
            'status' => 'to_approve',
        ]);

        $this->delete(route('leaves.types.destroy', $type))
            ->assertSessionHasErrors('type');

        $this->assertDatabaseHas('leave_types', ['id' => $type->id]);
    }

    public function test_leave_application_blocks_weekends_in_calendar_and_counts_only_working_days(): void
    {
        $employeeUser = User::factory()->create(['access_level' => 'employee']);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Weekday',
            'last_name' => 'Applicant',
            'email' => 'weekday-applicant@example.test',
            'is_active' => true,
        ]);
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);
        $type = LeaveType::create(['name' => 'Paid Time Off', 'is_paid' => true, 'default_days' => 12]);

        $this->actingAs($employeeUser);

        $this->get(route('leaves.requests.create'))
            ->assertOk()
            ->assertSee('Saturdays and Sundays are excluded from leave requests.')
            ->assertSee('flatpickr')
            ->assertSee('disableWeekends');

        // Saturday only -> rejected
        $this->post(route('leaves.requests.store'), [
            'leave_type_id' => $type->id,
            'from_date' => '2026-12-19',
            'to_date' => '2026-12-19',
            'description' => 'Saturday leave attempt',
        ])->assertInvalid('from_date');

        // Sunday only -> rejected
        $this->post(route('leaves.requests.store'), [
            'leave_type_id' => $type->id,
            'from_date' => '2026-12-20',
            'to_date' => '2026-12-20',
            'description' => 'Sunday leave attempt',
        ])->assertInvalid('from_date');

        // Saturday to Sunday -> rejected on both from_date and to_date
        $this->post(route('leaves.requests.store'), [
            'leave_type_id' => $type->id,
            'from_date' => '2026-12-19',
            'to_date' => '2026-12-20',
            'description' => 'Weekend range attempt',
        ])->assertInvalid(['from_date', 'to_date']);

        // Friday to Sunday -> rejected on to_date
        $this->post(route('leaves.requests.store'), [
            'leave_type_id' => $type->id,
            'from_date' => '2026-12-18',
            'to_date' => '2026-12-20',
            'description' => 'Ending on Sunday attempt',
        ])->assertInvalid('to_date');

        // Friday Dec 18 to Monday Dec 21 -> allowed, excludes Sat/Sun -> 2 working days (16 hours)
        $response = $this->post(route('leaves.requests.store'), [
            'leave_type_id' => $type->id,
            'from_date' => '2026-12-18',
            'to_date' => '2026-12-21',
            'description' => 'Long weekend leave',
        ]);

        $leave = LeaveRequest::where('employee_id', $employee->id)->firstOrFail();
        $response->assertRedirect(route('leaves.requests.show', $leave));
        $this->assertEquals(2.0, (float) $leave->duration_days);
        $this->assertEquals(16.0, (float) $leave->duration_hours);
    }
}
