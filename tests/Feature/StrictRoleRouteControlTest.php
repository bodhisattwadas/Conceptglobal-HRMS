<?php

namespace Tests\Feature;

use App\Models\AttendanceRegularizationRequest;
use App\Models\AttendanceSession;
use App\Models\AttendanceStation;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeWorkInformation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollReimbursement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StrictRoleRouteControlTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_valid_employee_or_admin_accounts_can_log_in_and_guests_are_blocked(): void
    {
        $this->get('/')->assertRedirect(route('login'));
        $this->get(route('employee.dashboard'))->assertRedirect(route('login'));
        $this->get(route('employees.index'))->assertRedirect(route('login'));
        $this->get(route('work-from-home.approvals'))->assertRedirect(route('login'));
        $this->get(route('payroll.payslips.index'))->assertRedirect(route('login'));

        Config::set('attendance_app.enabled', true);
        $this->getJson('/api/attendance-app/v1/stations')->assertUnauthorized();
        $this->postJson('/api/attendance-app/v1/scan', [])->assertUnauthorized();

        $invalidRoleUser = User::factory()->create([
            'email' => 'invalid.role@conceptglobal.test',
            'password' => Hash::make('Secret123!'),
            'access_level' => 'manager',
            'module_permissions' => ['payroll.manage', 'wfh.approve'],
        ]);

        $this->post(route('login'), [
            'email' => 'invalid.role@conceptglobal.test',
            'password' => 'Secret123!',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->actingAs($invalidRoleUser);
        $this->get('/')->assertForbidden();
        $this->get(route('account.password.edit'))->assertForbidden();
        $this->get(route('employee.dashboard'))->assertForbidden();
        $this->get(route('employees.index'))->assertForbidden();
        $this->get(route('attendance.check'))->assertForbidden();
        $this->get(route('work-from-home.my-requests'))->assertForbidden();
    }

    public function test_admin_login_blocks_employee_portal_routes_and_employee_form_ignores_module_permissions(): void
    {
        $admin = User::factory()->create([
            'email' => 'portal.admin@conceptglobal.test',
            'password' => Hash::make('AdminPass123!'),
            'access_level' => 'super_admin',
        ]);

        $this->post(route('login'), [
            'email' => 'portal.admin@conceptglobal.test',
            'password' => 'AdminPass123!',
        ])->assertRedirect(route('dashboard'));

        $this->get(route('dashboard'))->assertOk();
        $this->get(route('employees.index'))->assertOk();

        // Admin cannot access employee-exclusive portal routes
        $this->get(route('employee.dashboard'))->assertForbidden();
        $this->get(route('employee.profile.edit'))->assertForbidden();
        $this->put(route('employee.profile.update'), [])->assertForbidden();
        $this->get(route('employee.payslips.index'))->assertForbidden();
        $this->get(route('employee.timesheets.index'))->assertForbidden();

        // Employee form does not expose module_permissions[] and strips submitted module_permissions
        $this->get(route('employees.create'))
            ->assertOk()
            ->assertDontSee('name="module_permissions[]"', false);

        $this->post(route('employees.store'), [
            'first_name' => 'Strict',
            'last_name' => 'Employee',
            'email' => 'strict.emp@conceptglobal.test',
            'is_active' => '1',
            'access_level' => 'employee',
            'module_permissions' => ['payroll.manage', 'wfh.approve', 'attendance.station.manage'],
        ])->assertRedirect(route('employees.index'));

        $createdEmployee = Employee::where('email', 'strict.emp@conceptglobal.test')->firstOrFail();
        $this->assertSame('employee', $createdEmployee->user->access_level);
        $this->assertSame([], $createdEmployee->user->module_permissions);
    }

    public function test_employee_even_with_legacy_permissions_and_reporting_reports_cannot_access_any_admin_or_approval_route(): void
    {
        Config::set('attendance_app.enabled', true);

        $company = Company::create(['name' => 'Strict Corp', 'is_active' => true]);
        $wfhType = LeaveType::firstOrCreate(
            ['code' => LeaveType::WORK_FROM_HOME_CODE],
            ['name' => 'Work From Home', 'is_paid' => false]
        );

        $managerEmployeeUser = User::factory()->create([
            'email' => 'emp.manager@conceptglobal.test',
            'password' => Hash::make('EmpPass123!'),
            'access_level' => 'employee',
            'module_permissions' => [
                'payroll.view',
                'payroll.manage',
                'payroll.approve',
                'wfh.request',
                'wfh.team.view',
                'wfh.approve',
                'wfh.manage',
                'wfh.report',
                'attendance.station.operate',
                'attendance.station.manage',
                'attendance.station.revoke',
                'attendance.captures.view',
            ],
        ]);
        $managerEmployee = Employee::create([
            'user_id' => $managerEmployeeUser->id,
            'first_name' => 'Emp',
            'last_name' => 'Manager',
            'email' => 'emp.manager@conceptglobal.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $managerEmployee->id,
            'company_id' => $company->id,
            'is_active' => true,
        ]);

        $subordinateUser = User::factory()->create(['access_level' => 'employee']);
        $subordinate = Employee::create([
            'user_id' => $subordinateUser->id,
            'first_name' => 'Sub',
            'last_name' => 'Worker',
            'email' => 'sub.worker@conceptglobal.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $subordinate->id,
            'company_id' => $company->id,
            'reporting_manager_id' => $managerEmployee->id,
            'is_active' => true,
        ]);

        $regularization = AttendanceRegularizationRequest::create([
            'employee_id' => $subordinate->id,
            'category' => 'Missed Check-in',
            'reason' => 'Gate issue',
            'from_at' => '2026-08-05 09:30:00',
            'to_at' => '2026-08-05 18:30:00',
            'status' => 'requested',
        ]);

        $reimbursement = PayrollReimbursement::create([
            'reimbursement_number' => 'RMB/9001',
            'employee_id' => $subordinate->id,
            'company_id' => $company->id,
            'title' => 'Subordinate Claim',
            'category' => 'Travel',
            'expense_date' => '2026-08-05',
            'amount' => 500,
            'currency_code' => 'INR',
            'status' => 'submitted',
        ]);

        $wfhRequest = LeaveRequest::create([
            'employee_id' => $subordinate->id,
            'leave_type_id' => $wfhType->id,
            'company_id' => $company->id,
            'from_date' => '2026-08-20',
            'to_date' => '2026-08-20',
            'requested_dates' => ['2026-08-20'],
            'duration_days' => 1,
            'duration_hours' => 8,
            'remaining_legal_leaves' => 0,
            'description' => 'WFH pending approval',
            'status' => 'to_approve',
            'wfh_tier' => 'sr_manager_approval',
        ]);

        $station = AttendanceStation::create([
            'company_id' => $company->id,
            'name' => 'HQ Reception',
            'is_active' => true,
            'allowed_modes' => ['CHECK_IN', 'CHECK_OUT'],
        ]);
        $session = AttendanceSession::create([
            'station_id' => $station->id,
            'initiated_by' => $managerEmployeeUser->id,
            'status' => AttendanceSession::STATUS_ACTIVE,
            'punch_mode' => 'CHECK_IN',
            'started_at' => now(),
            'last_activity_at' => now(),
        ]);

        // Employee logs in and lands on employee dashboard without admin navigation links
        $this->post(route('login'), [
            'email' => 'emp.manager@conceptglobal.test',
            'password' => 'EmpPass123!',
        ])->assertRedirect(route('employee.dashboard'));

        $this->get(route('employee.dashboard'))
            ->assertOk()
            ->assertSee('My Dashboard')
            ->assertDontSee('Organization')
            ->assertDontSee('HR Administration')
            ->assertDontSee(route('employees.index'))
            ->assertDontSee(route('payroll.payslips.index'))
            ->assertDontSee(route('work-from-home.approvals'))
            ->assertDontSee(route('leaves.approvals'));

        // All newly locked down approval / admin / reporting routes return 403
        $this->patch(route('attendance.regularization.approve', $regularization))->assertForbidden();
        $this->patch(route('attendance.regularization.reject', $regularization))->assertForbidden();
        $this->get(route('attendance.reporting'))->assertForbidden();

        $this->post(route('payroll.reimbursements.approve', $reimbursement))->assertForbidden();
        $this->post(route('payroll.reimbursements.refuse', $reimbursement))->assertForbidden();
        $this->post(route('payroll.reimbursements.mark-paid', $reimbursement))->assertForbidden();
        $this->get(route('payroll.reimbursements.show', $reimbursement))->assertForbidden();

        $this->get(route('work-from-home.approvals'))->assertForbidden();
        $this->get(route('work-from-home.reporting'))->assertForbidden();
        $this->get(route('work-from-home.reporting.export'))->assertForbidden();
        $this->post(route('work-from-home.excess-absence'), [])->assertForbidden();
        $this->post(route('work-from-home.requests.cancel', $wfhRequest), ['reason' => 'No'])->assertForbidden();
        $this->patch(route('work-from-home.approvals.approve', $wfhRequest))->assertForbidden();
        $this->patch(route('work-from-home.approvals.refuse', $wfhRequest))->assertForbidden();
        $this->patch(route('work-from-home.approvals.draft', $wfhRequest))->assertForbidden();
        $this->get(route('work-from-home.requests.show', $wfhRequest))->assertForbidden();

        // AttendanceApp station & admin endpoints return 403 for employees
        $this->getJson('/api/attendance-app/v1/stations')->assertForbidden();
        $this->postJson('/api/attendance-app/v1/stations', [])->assertForbidden();
        $this->postJson("/api/attendance-app/v1/stations/{$station->id}/sessions", [])->assertForbidden();
        $this->getJson('/api/attendance-app/v1/sessions')->assertForbidden();
        $this->getJson("/api/attendance-app/v1/sessions/{$session->id}/current-qr")->assertForbidden();
        $this->postJson("/api/attendance-app/v1/sessions/{$session->id}/refresh")->assertForbidden();
        $this->getJson('/api/attendance-app/v1/admin/summary')->assertForbidden();
        $this->getJson('/api/attendance-app/v1/admin/attendance')->assertForbidden();

        // Subordinate self-service views work for subordinate, scoped cleanly
        $this->actingAs($subordinateUser);
        $this->get(route('work-from-home.my-requests'))
            ->assertOk()
            ->assertDontSee(route('work-from-home.approvals'))
            ->assertDontSee(route('work-from-home.reporting'));
    }
}
