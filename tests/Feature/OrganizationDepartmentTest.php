<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeWorkInformation;
use App\Models\JobPosition;
use App\Models\PayrollContract;
use App\Models\Project;
use App\Models\Timesheet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationDepartmentTest extends TestCase
{
    use RefreshDatabase;

    private function createSuperAdmin(): User
    {
        return User::factory()->create(['access_level' => 'super_admin']);
    }

    private function createRegularEmployeeUser(): User
    {
        $user = User::factory()->create(['access_level' => 'employee']);

        Employee::create([
            'user_id' => $user->id,
            'first_name' => 'Regular',
            'last_name' => 'Employee',
            'email' => $user->email,
            'is_active' => true,
        ]);

        return $user;
    }

    public function test_guest_is_redirected_to_login_for_department_management_routes(): void
    {
        $department = Department::create(['name' => 'Engineering', 'is_active' => true]);

        $this->get(route('organization.departments.edit', $department))
            ->assertRedirect(route('login'));

        $this->put(route('organization.departments.update', $department), ['name' => 'Updated'])
            ->assertRedirect(route('login'));

        $this->delete(route('organization.departments.destroy', $department))
            ->assertRedirect(route('login'));
    }

    public function test_non_super_admin_employee_receives_403_for_department_management_routes(): void
    {
        $department = Department::create(['name' => 'Engineering', 'is_active' => true]);
        $this->actingAs($this->createRegularEmployeeUser());

        $this->get(route('organization.departments.edit', $department))
            ->assertForbidden();

        $this->put(route('organization.departments.update', $department), ['name' => 'Updated'])
            ->assertForbidden();

        $this->delete(route('organization.departments.destroy', $department))
            ->assertForbidden();
    }

    public function test_department_edit_page_renders_existing_details(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $companyA = Company::create(['name' => 'Concept Alpha', 'is_active' => true]);
        $companyB = Company::create(['name' => 'Concept Beta', 'is_active' => true]);
        $department = Department::create(['name' => 'Product Engineering', 'is_active' => true]);
        $department->companies()->attach($companyA);

        $response = $this->get(route('organization.departments.edit', $department));

        $response->assertOk()
            ->assertSee('Edit Department')
            ->assertSee('Product Engineering')
            ->assertSee('Concept Alpha')
            ->assertSee('Concept Beta')
            ->assertSee('Update Department')
            ->assertSee(route('organization.departments.update', $department));

        $this->assertSame(
            1,
            preg_match('/<option[^>]*value="'.$companyA->id.'"[^>]*selected/', $response->getContent())
        );
        $this->assertSame(
            1,
            preg_match('/<input[^>]*name="is_active"[^>]*type="checkbox"[^>]*checked|<input[^>]*type="checkbox"[^>]*name="is_active"[^>]*checked/', $response->getContent())
        );
    }

    public function test_department_can_be_updated_with_companies_active_status_and_audit_log(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $oldCompany = Company::create(['name' => 'Old Co', 'is_active' => true]);
        $newCompany = Company::create(['name' => 'New Co', 'is_active' => true]);
        $department = Department::create(['name' => 'Support', 'is_active' => true]);
        $department->companies()->attach($oldCompany);

        $response = $this->put(route('organization.departments.update', $department), [
            'name' => 'Customer Success',
            'company_ids' => [$newCompany->id],
            'is_active' => '0',
        ]);

        $response->assertRedirect(route('organization.index', ['menu' => 'departments']))
            ->assertSessionHas('status', 'Department updated.');

        $department->refresh();

        $this->assertSame('Customer Success', $department->name);
        $this->assertFalse($department->is_active);
        $this->assertSame([$newCompany->id], $department->companies()->pluck('companies.id')->all());
        $this->assertDatabaseMissing('company_department', [
            'company_id' => $oldCompany->id,
            'department_id' => $department->id,
        ]);

        $auditLog = AuditLog::where('event', 'department.updated')
            ->where('auditable_type', Department::class)
            ->where('auditable_id', $department->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditLog);
        $this->assertSame($admin->id, $auditLog->user_id);
        $this->assertSame([
            'name' => 'Support',
            'is_active' => true,
            'company_ids' => [$oldCompany->id],
        ], $auditLog->old_values);
        $this->assertSame([
            'name' => 'Customer Success',
            'is_active' => false,
            'company_ids' => [$newCompany->id],
        ], $auditLog->new_values);
    }

    public function test_department_update_respects_whitelisted_return_to_and_falls_back_on_unwhitelisted(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $department = Department::create(['name' => 'Finance', 'is_active' => true]);

        $this->put(route('organization.departments.update', $department), [
            'name' => 'Finance Ops',
            'is_active' => '1',
            'return_to' => 'hr-admin',
        ])
            ->assertRedirect(route('hr-admin.departments.index'))
            ->assertSessionHas('status', 'Department updated.');

        $this->put(route('organization.departments.update', $department), [
            'name' => 'Finance Global',
            'is_active' => '1',
            'return_to' => 'https://evil.test',
        ])
            ->assertRedirect(route('organization.index', ['menu' => 'departments']))
            ->assertSessionHas('status', 'Department updated.');

        $this->assertDatabaseHas('departments', [
            'id' => $department->id,
            'name' => 'Finance Global',
        ]);
    }

    public function test_department_update_validation_errors_leave_database_unchanged(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $company = Company::create(['name' => 'Concept Co', 'is_active' => true]);
        $department = Department::create(['name' => 'Legal', 'is_active' => true]);
        $department->companies()->attach($company);

        $this->put(route('organization.departments.update', $department), [
            'name' => '',
            'company_ids' => [$company->id],
            'is_active' => '0',
        ])->assertSessionHasErrors('name');

        $this->put(route('organization.departments.update', $department), [
            'name' => str_repeat('A', 101),
            'company_ids' => [$company->id],
            'is_active' => '0',
        ])->assertSessionHasErrors('name');

        $this->put(route('organization.departments.update', $department), [
            'name' => 'Valid Name',
            'company_ids' => [999999],
            'is_active' => '0',
        ])->assertSessionHasErrors('company_ids.0');

        $department->refresh();

        $this->assertSame('Legal', $department->name);
        $this->assertTrue($department->is_active);
        $this->assertSame([$company->id], $department->companies()->pluck('companies.id')->all());
    }

    public function test_unused_department_can_be_deleted_with_pivot_detach_and_audit_log(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $company = Company::create(['name' => 'Concept Co', 'is_active' => true]);
        $department = Department::create(['name' => 'Temporary Dept', 'is_active' => true]);
        $department->companies()->attach($company);
        $departmentId = $department->id;

        $response = $this->delete(route('organization.departments.destroy', $department));

        $response->assertRedirect(route('organization.index', ['menu' => 'departments']))
            ->assertSessionHas('status', 'Department deleted.');

        $this->assertDatabaseMissing('departments', ['id' => $departmentId]);
        $this->assertDatabaseMissing('company_department', ['department_id' => $departmentId]);

        $auditLog = AuditLog::where('event', 'department.deleted')
            ->where('auditable_type', Department::class)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditLog);
        $this->assertSame($admin->id, $auditLog->user_id);
        $this->assertNull($auditLog->auditable_id);
        $this->assertSame([
            'id' => $departmentId,
            'name' => 'Temporary Dept',
            'is_active' => true,
            'company_ids' => [$company->id],
        ], $auditLog->old_values);
        $this->assertNull($auditLog->new_values);
    }

    public function test_department_deletion_is_blocked_when_employees_are_assigned(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $company = Company::create(['name' => 'Concept Co', 'is_active' => true]);
        $department = Department::create(['name' => 'Operations', 'is_active' => true]);
        $department->companies()->attach($company);

        $employee = Employee::create([
            'first_name' => 'Asha',
            'last_name' => 'Menon',
            'email' => 'asha@example.test',
            'is_active' => true,
        ]);

        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'department_id' => $department->id,
        ]);

        $response = $this->delete(route('organization.departments.destroy', $department));

        $response->assertRedirect(route('organization.index', ['menu' => 'departments']))
            ->assertSessionHasErrors('department');

        $this->assertDatabaseHas('departments', ['id' => $department->id]);
        $this->assertDatabaseHas('company_department', [
            'company_id' => $company->id,
            'department_id' => $department->id,
        ]);
    }

    public function test_department_deletion_is_blocked_when_job_positions_exist(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $department = Department::create(['name' => 'Design', 'is_active' => true]);
        $position = JobPosition::create([
            'department_id' => $department->id,
            'name' => 'UI Designer',
            'is_active' => true,
        ]);

        $response = $this->delete(route('organization.departments.destroy', $department));

        $response->assertRedirect(route('organization.index', ['menu' => 'departments']))
            ->assertSessionHasErrors('department');

        $this->assertDatabaseHas('departments', ['id' => $department->id]);
        $this->assertDatabaseHas('job_positions', ['id' => $position->id]);
    }

    public function test_department_deletion_is_blocked_when_both_employees_and_job_positions_exist(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $department = Department::create(['name' => 'Sales', 'is_active' => true]);
        $position = JobPosition::create([
            'department_id' => $department->id,
            'name' => 'Account Executive',
            'is_active' => true,
        ]);
        $employee = Employee::create([
            'first_name' => 'Rohan',
            'last_name' => 'Das',
            'email' => 'rohan@example.test',
            'is_active' => true,
        ]);

        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'department_id' => $department->id,
            'job_position_id' => $position->id,
        ]);

        $response = $this->delete(route('organization.departments.destroy', $department), [
            'return_to' => 'hr-admin',
        ]);

        $response->assertRedirect(route('hr-admin.departments.index'))
            ->assertSessionHasErrors('department');

        $this->assertDatabaseHas('departments', ['id' => $department->id]);
        $this->assertDatabaseHas('job_positions', ['id' => $position->id]);
    }

    public function test_department_with_only_historical_contracts_loans_and_timesheets_can_be_deleted_and_nullifies_references(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $department = Department::create(['name' => 'Legacy Advisory', 'is_active' => false]);
        $employee = Employee::create([
            'first_name' => 'Kabir',
            'last_name' => 'Sen',
            'email' => 'kabir@example.test',
            'is_active' => true,
        ]);

        $contract = PayrollContract::create([
            'employee_id' => $employee->id,
            'department_id' => $department->id,
            'contract_name' => 'Advisory Contract',
            'state' => 'close',
        ]);

        $loan = EmployeeLoan::create([
            'loan_number' => 'LN-HIST-001',
            'employee_id' => $employee->id,
            'department_id' => $department->id,
            'request_date' => '2026-01-15',
            'loan_amount' => 5000,
            'number_of_installments' => 5,
            'status' => 'approved',
        ]);

        $project = Project::create(['name' => 'Historical Audit', 'status' => 'active']);
        $timesheet = Timesheet::create([
            'employee_id' => $employee->id,
            'department_id' => $department->id,
            'project_id' => $project->id,
            'date' => '2026-01-20',
            'hours_spent' => 6.50,
            'status' => 'approved',
        ]);

        $response = $this->delete(route('organization.departments.destroy', $department));

        $response->assertRedirect(route('organization.index', ['menu' => 'departments']))
            ->assertSessionHas('status', 'Department deleted.');

        $this->assertDatabaseMissing('departments', ['id' => $department->id]);
        $this->assertNull($contract->fresh()->department_id);
        $this->assertNull($loan->fresh()->department_id);
        $this->assertNull($timesheet->fresh()->department_id);
    }

    public function test_organization_and_hr_admin_departments_views_render_edit_delete_and_status_badges(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $activeDepartment = Department::create(['name' => 'Active Operations', 'is_active' => true]);
        $inactiveDepartment = Department::create(['name' => 'Archived Division', 'is_active' => false]);

        $this->get(route('organization.index', ['menu' => 'departments']))
            ->assertOk()
            ->assertSee('Active Operations')
            ->assertSee('Archived Division')
            ->assertSee('Active')
            ->assertSee('Inactive')
            ->assertSee(route('organization.departments.edit', $activeDepartment))
            ->assertSee(route('organization.departments.destroy', $activeDepartment))
            ->assertSee(route('organization.departments.edit', $inactiveDepartment))
            ->assertSee(route('organization.departments.destroy', $inactiveDepartment));

        $this->get(route('hr-admin.departments.index'))
            ->assertOk()
            ->assertSee('Active Operations')
            ->assertSee('Archived Division')
            ->assertSee('Inactive')
            ->assertSee(route('organization.departments.edit', ['department' => $activeDepartment->id, 'return_to' => 'hr-admin']))
            ->assertSee(route('organization.departments.destroy', $activeDepartment->id))
            ->assertSee(route('organization.departments.edit', ['department' => $inactiveDepartment->id, 'return_to' => 'hr-admin']))
            ->assertSee(route('organization.departments.destroy', $inactiveDepartment->id));
    }

    public function test_employee_edit_preserves_and_labels_inactive_department_while_create_excludes_inactive_departments(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $activeDepartment = Department::create(['name' => 'Active Delivery', 'is_active' => true]);
        $inactiveDepartment = Department::create(['name' => 'Retired Delivery', 'is_active' => false]);

        $employee = Employee::create([
            'first_name' => 'Neha',
            'last_name' => 'Kapoor',
            'email' => 'neha@example.test',
            'is_active' => true,
        ]);

        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'department_id' => $inactiveDepartment->id,
        ]);

        $this->get(route('employees.create'))
            ->assertOk()
            ->assertSee('Active Delivery')
            ->assertDontSee('Retired Delivery');

        $editResponse = $this->get(route('employees.edit', $employee));

        $editResponse->assertOk()
            ->assertSee('Active Delivery')
            ->assertSee('Retired Delivery (Inactive)');

        $this->assertSame(
            1,
            preg_match(
                '/<option[^>]*value="'.$inactiveDepartment->id.'"[^>]*selected[^>]*>\s*Retired Delivery \(Inactive\)\s*<\/option>/',
                $editResponse->getContent()
            )
        );
    }

    public function test_department_boundary_inputs_xss_escaping_and_404_behavior(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $company = Company::create(['name' => 'Boundary Co', 'is_active' => true]);

        // Max length 100 succeeds on store and update; 101 fails; whitespace-only fails
        $exactHundred = str_repeat('D', 100);
        $this->from(route('organization.index', ['menu' => 'departments']))
            ->post(route('organization.departments.store'), [
                'name' => $exactHundred,
                'company_ids' => [$company->id],
            ])
            ->assertRedirect(route('organization.index', ['menu' => 'departments']))
            ->assertSessionHas('status', 'Department created.');

        $department = Department::where('name', $exactHundred)->firstOrFail();
        $this->assertTrue($department->is_active);

        $this->from(route('organization.index', ['menu' => 'departments']))
            ->post(route('organization.departments.store'), ['name' => '   '])
            ->assertSessionHasErrors('name');

        $this->from(route('organization.index', ['menu' => 'departments']))
            ->post(route('organization.departments.store'), ['name' => str_repeat('X', 101)])
            ->assertSessionHasErrors('name');

        // Special HTML / XSS characters are escaped across views
        $xssName = '<script>alert("xss")</script> & "Ops"';
        $this->put(route('organization.departments.update', $department), [
            'name' => $xssName,
            'company_ids' => [],
            'is_active' => '1',
        ])->assertRedirect(route('organization.index', ['menu' => 'departments']));

        $department->refresh();
        $this->assertSame($xssName, $department->name);
        $this->assertSame([], $department->companies()->pluck('companies.id')->all());

        $this->get(route('organization.index', ['menu' => 'departments']))
            ->assertOk()
            ->assertSee($xssName)
            ->assertDontSee('<script>alert("xss")</script>', false);

        $this->get(route('organization.departments.edit', $department))
            ->assertOk()
            ->assertSee($xssName)
            ->assertDontSee('<script>alert("xss")</script>', false);

        $this->get(route('hr-admin.departments.index'))
            ->assertOk()
            ->assertSee($xssName)
            ->assertDontSee('<script>alert("xss")</script>', false);

        // Whitespace-only, invalid company_ids, and invalid is_active fail on update and keep DB unchanged
        $this->put(route('organization.departments.update', $department), [
            'name' => '   ',
        ])->assertSessionHasErrors('name');

        $this->put(route('organization.departments.update', $department), [
            'name' => 'Valid',
            'company_ids' => 'not-an-array',
        ])->assertSessionHasErrors('company_ids');

        $this->put(route('organization.departments.update', $department), [
            'name' => 'Valid',
            'company_ids' => ['abc'],
        ])->assertSessionHasErrors('company_ids.0');

        $this->put(route('organization.departments.update', $department), [
            'name' => 'Valid',
            'is_active' => 'invalid-bool',
        ])->assertSessionHasErrors('is_active');

        $department->refresh();
        $this->assertSame($xssName, $department->name);
        $this->assertTrue($department->is_active);

        // Nonexistent department ID returns 404
        $this->get('/organization/departments/999999/edit')->assertNotFound();
        $this->put('/organization/departments/999999', ['name' => 'Nope'])->assertNotFound();
        $this->delete('/organization/departments/999999')->assertNotFound();
        $this->get('/organization/departments/nonexistent/edit')->assertNotFound();
    }

    public function test_department_is_active_omitted_and_validation_old_input_behavior(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $company = Company::create(['name' => 'Status Co', 'is_active' => true]);

        // Store with is_active explicitly '0' vs omitted
        $this->post(route('organization.departments.store'), [
            'name' => 'Initially Inactive',
            'is_active' => '0',
        ])->assertSessionHas('status', 'Department created.');

        $inactiveDept = Department::where('name', 'Initially Inactive')->firstOrFail();
        $this->assertFalse($inactiveDept->is_active);

        // Update omitting is_active preserves existing false value and omitting company_ids detaches companies
        $inactiveDept->companies()->attach($company);
        $this->put(route('organization.departments.update', $inactiveDept), [
            'name' => 'Still Inactive',
        ])->assertSessionHas('status', 'Department updated.');

        $inactiveDept->refresh();
        $this->assertSame('Still Inactive', $inactiveDept->name);
        $this->assertFalse($inactiveDept->is_active);
        $this->assertSame([], $inactiveDept->companies()->pluck('companies.id')->all());

        // Validation error after unchecking is_active preserves unchecked checkbox via old input
        $activeDept = Department::create(['name' => 'Active Dept', 'is_active' => true]);
        $failedResponse = $this->followingRedirects()
            ->from(route('organization.departments.edit', $activeDept))
            ->put(route('organization.departments.update', $activeDept), [
                'name' => str_repeat('Z', 101),
                'is_active' => '0',
            ]);

        $failedResponse->assertOk();
        $this->assertSame(
            0,
            preg_match('/<input[^>]*name="is_active"[^>]*type="checkbox"[^>]*checked|<input[^>]*type="checkbox"[^>]*name="is_active"[^>]*checked/', $failedResponse->getContent())
        );

        // return_to query parameter is whitelisted in department-edit view
        $this->get(route('organization.departments.edit', ['department' => $activeDept, 'return_to' => 'hr-admin']))
            ->assertOk()
            ->assertSee('<input type="hidden" name="return_to" value="hr-admin">', false)
            ->assertSee(route('hr-admin.departments.index'));

        $this->get(route('organization.departments.edit', ['department' => $activeDept, 'return_to' => 'https://evil.test']))
            ->assertOk()
            ->assertDontSee('https://evil.test')
            ->assertDontSee('name="return_to"', false)
            ->assertSee(route('organization.index', ['menu' => 'departments']));
    }

    public function test_employee_update_round_trip_retains_inactive_department_and_hr_admin_filter_works(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $inactiveDepartment = Department::create(['name' => 'Sunset Division', 'is_active' => false]);

        $employee = Employee::create([
            'first_name' => 'Priya',
            'last_name' => 'Nair',
            'email' => 'priya@example.test',
            'is_active' => true,
        ]);

        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'department_id' => $inactiveDepartment->id,
        ]);

        $this->put(route('employees.update', $employee), [
            'first_name' => 'Priya',
            'last_name' => 'Sharma',
            'email' => 'priya@example.test',
            'department_id' => $inactiveDepartment->id,
            'access_level' => 'employee',
        ])->assertRedirect(route('employees.index'))
            ->assertSessionHas('status', 'Employee updated.');

        $employee->refresh();
        $this->assertSame('Sharma', $employee->last_name);
        $this->assertSame($inactiveDepartment->id, $employee->workInformation->department_id);

        $this->get(route('hr-admin.employees.index', ['department_id' => $inactiveDepartment->id]))
            ->assertOk()
            ->assertSee('Priya Sharma')
            ->assertSee('Sunset Division');
    }

    public function test_department_deletion_blocked_for_archived_employee_and_end_to_end_lifecycle(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $companyA = Company::create(['name' => 'Lifecycle Co A', 'is_active' => true]);
        $companyB = Company::create(['name' => 'Lifecycle Co B', 'is_active' => true]);

        // Archived employee assigned to department still blocks deletion
        $blockedDept = Department::create(['name' => 'Archived Staff Dept', 'is_active' => true]);
        $archivedEmployee = Employee::create([
            'first_name' => 'Vikram',
            'last_name' => 'Rao',
            'email' => 'vikram@example.test',
            'is_active' => false,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $archivedEmployee->id,
            'department_id' => $blockedDept->id,
        ]);

        $this->delete(route('organization.departments.destroy', $blockedDept), [
            'return_to' => 'https://evil.test',
        ])
            ->assertRedirect(route('organization.index', ['menu' => 'departments']))
            ->assertSessionHasErrors('department');
        $this->assertDatabaseHas('departments', ['id' => $blockedDept->id]);

        // Full create -> edit -> update -> delete end-to-end flow
        $this->from(route('organization.index', ['menu' => 'departments']))
            ->post(route('organization.departments.store'), [
                'name' => 'New Lifecycle Dept',
                'company_ids' => [$companyA->id],
            ])
            ->assertRedirect(route('organization.index', ['menu' => 'departments']))
            ->assertSessionHas('status', 'Department created.');

        $dept = Department::where('name', 'New Lifecycle Dept')->firstOrFail();
        $this->assertSame($admin->id, $dept->created_by_id);

        $this->get(route('organization.departments.edit', $dept))
            ->assertOk()
            ->assertSee('New Lifecycle Dept');

        $this->put(route('organization.departments.update', $dept), [
            'name' => 'Updated Lifecycle Dept',
            'company_ids' => [$companyB->id],
            'is_active' => '0',
        ])
            ->assertRedirect(route('organization.index', ['menu' => 'departments']))
            ->assertSessionHas('status', 'Department updated.');

        $dept->refresh();
        $this->assertSame('Updated Lifecycle Dept', $dept->name);
        $this->assertFalse($dept->is_active);
        $this->assertSame([$companyB->id], $dept->companies()->pluck('companies.id')->all());
        $this->assertSame($admin->id, $dept->modified_by_id);

        $this->delete(route('organization.departments.destroy', $dept), [
            'return_to' => 'https://evil.test',
        ])
            ->assertRedirect(route('organization.index', ['menu' => 'departments']))
            ->assertSessionHas('status', 'Department deleted.');

        $this->assertDatabaseMissing('departments', ['id' => $dept->id]);
        $this->assertDatabaseMissing('company_department', ['department_id' => $dept->id]);
    }
}
