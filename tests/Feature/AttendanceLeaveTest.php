<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceLeaveTest extends TestCase
{
    use RefreshDatabase;

    public function test_attendance_routes_are_hidden(): void
    {
        $this->get('/attendances/check')->assertNotFound();
        $this->post('/attendances/toggle')->assertNotFound();
        $this->get('/attendance/reporting')->assertNotFound();
    }

    public function test_leave_can_be_approved(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'super_admin']));

        $employee = Employee::create([
            'first_name' => 'Ronnie',
            'last_name' => 'Hart',
            'email' => 'ronnie@example.test',
        ]);
        $company = Company::create(['name' => 'My Company']);
        $leaveType = LeaveType::create(['name' => 'Compensatory Days']);
        $leave = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'company_id' => $company->id,
            'from_date' => now()->toDateString(),
            'to_date' => now()->addDay()->toDateString(),
            'duration_days' => 2,
            'duration_hours' => 16,
            'status' => 'to_approve',
        ]);

        $this->patch(route('leaves.approvals.approve', $leave))->assertSessionHas('status', 'Leave request approved.');

        $this->assertSame('approved', $leave->fresh()->status);
    }

    public function test_employee_specific_leave_entitlement_limits_paid_leave(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'super_admin']));

        LeaveSetting::create([
            'annual_leave_days' => 12,
            'approval_required' => true,
        ]);
        $employee = Employee::create([
            'first_name' => 'Midyear',
            'last_name' => 'Joiner',
            'email' => 'midyear@example.test',
            'additional_info' => ['annual_leave_days' => 5],
        ]);
        $leaveType = LeaveType::create(['name' => 'Paid Leave', 'is_paid' => true]);

        $this->post(route('leaves.requests.store'), [
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'from_date' => '2026-08-01',
            'to_date' => '2026-08-06',
        ])->assertInvalid('from_date');

        $response = $this->post(route('leaves.requests.store'), [
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'from_date' => '2026-08-01',
            'to_date' => '2026-08-05',
        ]);

        $leave = LeaveRequest::where('employee_id', $employee->id)->firstOrFail();
        $response->assertRedirect(route('leaves.requests.show', $leave));
        $this->assertSame('to_approve', $leave->status);
    }

    public function test_leave_requests_summary_uses_employee_specific_entitlement(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'super_admin']));

        LeaveSetting::create([
            'annual_leave_days' => 12,
            'approval_required' => true,
        ]);
        $employee = Employee::create([
            'first_name' => 'Custom',
            'last_name' => 'Leave',
            'email' => 'custom-leave@example.test',
            'is_active' => true,
            'additional_info' => ['annual_leave_days' => 10],
        ]);
        Employee::create([
            'first_name' => 'Other',
            'last_name' => 'Employee',
            'email' => 'other-leave@example.test',
            'is_active' => true,
            'additional_info' => ['annual_leave_days' => 21],
        ]);
        $leaveType = LeaveType::create(['name' => 'Medical', 'is_paid' => true]);
        LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'from_date' => '2026-08-07',
            'to_date' => '2026-08-08',
            'duration_days' => 2,
            'duration_hours' => 16,
            'remaining_legal_leaves' => 8,
            'status' => 'approved',
        ]);

        $this->get(route('leaves.requests', ['year' => 2026]))
            ->assertOk()
            ->assertSee('Pending Requests: 0')
            ->assertSee('Approved Requests: 1')
            ->assertSee('Rejected Requests: 0')
            ->assertSeeInOrder(['2.00 Days', '8.00', 'Approved'])
            ->assertDontSee('Allowance:')
            ->assertDontSee('Approved Days:');
    }

    public function test_create_leave_form_shows_selected_employee_remaining_balance(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'super_admin']));

        LeaveSetting::create([
            'annual_leave_days' => 12,
            'approval_required' => true,
        ]);
        $employee = Employee::create([
            'first_name' => 'Balance',
            'last_name' => 'User',
            'email' => 'balance-user@example.test',
            'is_active' => true,
            'additional_info' => ['annual_leave_days' => 8],
        ]);
        $leaveType = LeaveType::create(['name' => 'Paid Leave', 'is_paid' => true]);
        LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'from_date' => '2026-08-01',
            'to_date' => '2026-08-02',
            'duration_days' => 2,
            'duration_hours' => 16,
            'remaining_legal_leaves' => 6,
            'status' => 'approved',
        ]);

        $this->get(route('leaves.requests.create', ['year' => 2026, 'employee_id' => $employee->id]))
            ->assertOk()
            ->assertSee('Entitlement:')
            ->assertSee('8.00')
            ->assertSee('Used:')
            ->assertSee('2.00')
            ->assertSee('Remaining:')
            ->assertSee('6.00')
            ->assertSee('Total Days:')
            ->assertSee('data-date-range-total', false);
    }
}

