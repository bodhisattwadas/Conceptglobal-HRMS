<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeWorkInformation;
use App\Models\JobPosition;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EmployeeAccountProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_new_employee_user_and_work_information_with_generated_strong_password(): void
    {
        $exitCode = Artisan::call('hrms:create-employee', [
            '--first-name' => 'Maya',
            '--last-name' => 'Rao',
            '--email' => 'Maya.Rao@Example.TEST',
            '--badge-id' => 'EMP-1042',
        ]);

        $output = Artisan::output();

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Email: maya.rao@example.test', $output);
        $this->assertMatchesRegularExpression('/Password:\s*\S{16}/', $output);

        preg_match('/Password:\s*(\S+)/', $output, $matches);
        $generatedPassword = $matches[1] ?? '';
        $this->assertSame(16, strlen($generatedPassword));

        $user = User::query()->where('email', 'maya.rao@example.test')->firstOrFail();
        $this->assertSame('Maya Rao', $user->name);
        $this->assertSame('employee', $user->access_level);
        $this->assertSame([], $user->module_permissions);
        $this->assertTrue(Hash::check($generatedPassword, $user->password));

        $employee = Employee::query()->where('email', 'maya.rao@example.test')->firstOrFail();
        $this->assertSame($user->id, $employee->user_id);
        $this->assertSame('EMP-1042', $employee->badge_id);
        $this->assertSame('Maya', $employee->first_name);
        $this->assertSame('Rao', $employee->last_name);
        $this->assertTrue($employee->is_active);

        $workInfo = EmployeeWorkInformation::query()->where('employee_id', $employee->id)->firstOrFail();
        $this->assertSame('maya.rao@example.test', $workInfo->email);
        $this->assertTrue($workInfo->is_active);

        $auditLog = AuditLog::query()
            ->where('event', 'employee.account_provisioned')
            ->where('auditable_type', Employee::class)
            ->where('auditable_id', $employee->id)
            ->firstOrFail();

        $encodedLog = json_encode($auditLog->toArray());
        $this->assertIsString($encodedLog);
        $this->assertStringNotContainsString($generatedPassword, $encodedLog);
        $this->assertSame('employee', $auditLog->new_values['access_level']);
        $this->assertSame([], $auditLog->new_values['module_permissions']);
    }

    public function test_explicit_password_validation_enforces_min_8_non_production_and_min_12_in_production(): void
    {
        $this->artisan('hrms:create-employee', [
            '--first-name' => 'Short',
            '--email' => 'short.nonprod@example.test',
            '--password' => 'Pass123',
        ])->assertFailed();

        $this->assertDatabaseMissing('users', ['email' => 'short.nonprod@example.test']);

        $this->artisan('hrms:create-employee', [
            '--first-name' => 'Valid',
            '--email' => 'valid.nonprod@example.test',
            '--password' => 'Pass1234',
        ])
            ->assertSuccessful()
            ->expectsOutputToContain('Email: valid.nonprod@example.test')
            ->expectsOutputToContain('Password: Pass1234');

        $originalEnv = app()->environment();
        app()->detectEnvironment(fn (): string => 'production');

        try {
            $this->artisan('hrms:create-employee', [
                '--first-name' => 'ProdShort',
                '--email' => 'short.prod@example.test',
                '--password' => 'Pass1234567',
            ])->assertFailed();

            $this->assertDatabaseMissing('users', ['email' => 'short.prod@example.test']);

            $this->artisan('hrms:create-employee', [
                '--first-name' => 'ProdValid',
                '--email' => 'valid.prod@example.test',
                '--password' => 'Pass12345678',
            ])->assertSuccessful();

            $user = User::query()->where('email', 'valid.prod@example.test')->firstOrFail();
            $this->assertTrue(Hash::check('Pass12345678', $user->password));
        } finally {
            app()->detectEnvironment(fn (): string => $originalEnv);
        }
    }

    public function test_links_to_existing_unlinked_active_employee_by_case_insensitive_email(): void
    {
        $existingEmployee = Employee::create([
            'badge_id' => 'EMP-77',
            'first_name' => 'Kiran',
            'last_name' => 'Nair',
            'email' => 'Kiran.Nair@Example.test',
            'is_active' => true,
        ]);

        $this->artisan('hrms:create-employee', [
            '--email' => 'kiran.nair@example.test',
            '--password' => 'StrongPass123!',
        ])->assertSuccessful();

        $existingEmployee->refresh();
        $user = User::query()->where('email', 'kiran.nair@example.test')->firstOrFail();

        $this->assertSame($user->id, $existingEmployee->user_id);
        $this->assertSame('EMP-77', $existingEmployee->badge_id);
        $this->assertSame('Kiran', $existingEmployee->first_name);
        $this->assertSame('Nair', $existingEmployee->last_name);
        $this->assertSame('employee', $user->access_level);
        $this->assertSame([], $user->module_permissions);
        $this->assertDatabaseHas('employee_work_information', [
            'employee_id' => $existingEmployee->id,
            'is_active' => true,
        ]);
    }

    public function test_resolves_organization_records_case_insensitively_and_scopes_job_position_to_department(): void
    {
        $company = Company::create(['name' => 'Concept Global HQ', 'is_active' => true]);
        $engineering = Department::create(['name' => 'Engineering', 'is_active' => true]);
        $finance = Department::create(['name' => 'Finance', 'is_active' => true]);
        $engPosition = JobPosition::create([
            'department_id' => $engineering->id,
            'name' => 'Backend Engineer',
            'is_active' => true,
        ]);
        JobPosition::create([
            'department_id' => $finance->id,
            'name' => 'Accountant',
            'is_active' => true,
        ]);

        $this->artisan('hrms:create-employee', [
            '--first-name' => 'Arjun',
            '--last-name' => 'Menon',
            '--email' => 'arjun.menon@example.test',
            '--company' => 'concept global hq',
            '--department' => 'ENGINEERING',
            '--job-position' => 'backend engineer',
        ])->assertSuccessful();

        $employee = Employee::query()->where('email', 'arjun.menon@example.test')->firstOrFail();
        $this->assertDatabaseHas('employee_work_information', [
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'department_id' => $engineering->id,
            'job_position_id' => $engPosition->id,
        ]);

        // Mismatched department + job position fails without creating rows
        $this->artisan('hrms:create-employee', [
            '--first-name' => 'Mismatch',
            '--email' => 'mismatch@example.test',
            '--department' => 'Engineering',
            '--job-position' => 'Accountant',
        ])->assertFailed();

        $this->assertDatabaseMissing('users', ['email' => 'mismatch@example.test']);
        $this->assertDatabaseMissing('employees', ['email' => 'mismatch@example.test']);
    }

    public function test_fails_cleanly_on_unknown_company_department_or_job_position_without_auto_creating(): void
    {
        Company::create(['name' => 'Known Co', 'is_active' => true]);
        $dept = Department::create(['name' => 'Known Dept', 'is_active' => true]);
        JobPosition::create(['department_id' => $dept->id, 'name' => 'Known Role', 'is_active' => true]);

        $this->artisan('hrms:create-employee', [
            '--first-name' => 'BadCo',
            '--email' => 'badco@example.test',
            '--company' => 'Unknown Co',
        ])->assertFailed();

        $this->artisan('hrms:create-employee', [
            '--first-name' => 'BadDept',
            '--email' => 'baddept@example.test',
            '--department' => 'Unknown Dept',
        ])->assertFailed();

        $this->artisan('hrms:create-employee', [
            '--first-name' => 'BadPos',
            '--email' => 'badpos@example.test',
            '--job-position' => 'Unknown Role',
        ])->assertFailed();

        $this->assertSame(1, Company::count());
        $this->assertSame(1, Department::count());
        $this->assertSame(1, JobPosition::count());
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('employees', 0);
    }

    public function test_refuses_to_downgrade_or_modify_super_admin_account(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin@example.test',
            'password' => Hash::make('AdminSecret123!'),
            'access_level' => 'super_admin',
            'module_permissions' => [],
        ]);

        $this->artisan('hrms:create-employee', [
            '--first-name' => 'Admin',
            '--email' => 'admin@example.test',
            '--password' => 'NewSecret123!',
        ])->assertFailed();

        $this->artisan('hrms:create-employee', [
            '--first-name' => 'Admin',
            '--email' => 'admin@example.test',
            '--password' => 'NewSecret123!',
            '--reset-password' => true,
        ])->assertFailed();

        $admin->refresh();
        $this->assertSame('super_admin', $admin->access_level);
        $this->assertTrue(Hash::check('AdminSecret123!', $admin->password));
    }

    public function test_refuses_to_wipe_non_empty_module_permissions(): void
    {
        $payrollManager = User::factory()->create([
            'email' => 'payroll.mgr@example.test',
            'password' => Hash::make('PayrollSecret123!'),
            'access_level' => 'employee',
            'module_permissions' => ['payroll.view', 'payroll.approve'],
        ]);

        Employee::create([
            'user_id' => $payrollManager->id,
            'first_name' => 'Payroll',
            'last_name' => 'Manager',
            'email' => 'payroll.mgr@example.test',
            'is_active' => true,
        ]);

        $this->artisan('hrms:create-employee', [
            '--email' => 'payroll.mgr@example.test',
            '--password' => 'OverridePass123!',
        ])->assertFailed();

        $this->artisan('hrms:create-employee', [
            '--email' => 'payroll.mgr@example.test',
            '--password' => 'OverridePass123!',
            '--reset-password' => true,
        ])->assertFailed();

        $payrollManager->refresh();
        $this->assertSame(['payroll.view', 'payroll.approve'], $payrollManager->module_permissions);
        $this->assertTrue(Hash::check('PayrollSecret123!', $payrollManager->password));
    }

    public function test_refuses_to_reactivate_inactive_employee(): void
    {
        Employee::create([
            'first_name' => 'Archived',
            'last_name' => 'Worker',
            'email' => 'archived@example.test',
            'is_active' => false,
        ]);

        $this->artisan('hrms:create-employee', [
            '--email' => 'archived@example.test',
            '--password' => 'NewPass1234!',
        ])->assertFailed();

        $this->assertDatabaseMissing('users', ['email' => 'archived@example.test']);
        $this->assertFalse(Employee::where('email', 'archived@example.test')->firstOrFail()->is_active);

        $linkedUser = User::factory()->create([
            'email' => 'archived.linked@example.test',
            'access_level' => 'employee',
            'module_permissions' => [],
        ]);
        Employee::create([
            'user_id' => $linkedUser->id,
            'first_name' => 'Archived',
            'last_name' => 'Linked',
            'email' => 'archived.linked@example.test',
            'is_active' => false,
        ]);

        $this->artisan('hrms:create-employee', [
            '--email' => 'archived.linked@example.test',
            '--password' => 'NewPass1234!',
            '--reset-password' => true,
        ])->assertFailed();

        $this->assertFalse(Employee::where('email', 'archived.linked@example.test')->firstOrFail()->is_active);
    }

    public function test_refuses_to_overwrite_existing_user_password_without_reset_password_flag(): void
    {
        $user = User::factory()->create([
            'email' => 'existing.emp@example.test',
            'password' => Hash::make('OriginalPass123!'),
            'access_level' => 'employee',
            'module_permissions' => [],
            'desktop_api_token_hash' => hash('sha256', 'active-desktop-token'),
            'desktop_api_token_last_used_at' => now(),
        ]);

        Employee::create([
            'user_id' => $user->id,
            'first_name' => 'Existing',
            'last_name' => 'Employee',
            'email' => 'existing.emp@example.test',
            'is_active' => true,
        ]);

        $this->artisan('hrms:create-employee', [
            '--email' => 'existing.emp@example.test',
            '--password' => 'AttemptedOverwrite123!',
        ])->assertFailed();

        $user->refresh();
        $this->assertTrue(Hash::check('OriginalPass123!', $user->password));
        $this->assertNotNull($user->desktop_api_token_hash);
    }

    public function test_reset_password_updates_password_and_revokes_desktop_tokens_and_database_sessions(): void
    {
        config(['session.driver' => 'database', 'session.table' => 'sessions']);

        $otherUser = User::factory()->create([
            'email' => 'peer@example.test',
            'access_level' => 'employee',
        ]);

        $user = User::factory()->create([
            'email' => 'reset.emp@example.test',
            'password' => Hash::make('OldPassword123!'),
            'access_level' => 'employee',
            'module_permissions' => [],
            'remember_token' => 'old-remember-token',
            'desktop_api_token_hash' => hash('sha256', 'old-desktop-token'),
            'desktop_api_token_last_used_at' => now(),
        ]);

        $employee = Employee::create([
            'user_id' => $user->id,
            'first_name' => 'Reset',
            'last_name' => 'Target',
            'email' => 'reset.emp@example.test',
            'is_active' => true,
        ]);

        DB::table('sessions')->insert([
            [
                'id' => 'sess-target-1',
                'user_id' => $user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'TestBrowser',
                'payload' => base64_encode('test'),
                'last_activity' => time(),
            ],
            [
                'id' => 'sess-peer-1',
                'user_id' => $otherUser->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'TestBrowser',
                'payload' => base64_encode('test'),
                'last_activity' => time(),
            ],
        ]);

        $this->artisan('hrms:create-employee', [
            '--email' => 'reset.emp@example.test',
            '--password' => 'BrandNewPass123!',
            '--reset-password' => true,
        ])
            ->assertSuccessful()
            ->expectsOutputToContain('Email: reset.emp@example.test')
            ->expectsOutputToContain('Password: BrandNewPass123!');

        $user->refresh();
        $this->assertTrue(Hash::check('BrandNewPass123!', $user->password));
        $this->assertNull($user->desktop_api_token_hash);
        $this->assertNull($user->desktop_api_token_last_used_at);
        $this->assertNull($user->remember_token);
        $this->assertSame('employee', $user->access_level);
        $this->assertSame([], $user->module_permissions);

        $this->assertDatabaseMissing('sessions', ['id' => 'sess-target-1']);
        $this->assertDatabaseHas('sessions', ['id' => 'sess-peer-1']);

        $auditLog = AuditLog::query()
            ->where('event', 'employee.account_provisioned')
            ->where('auditable_id', $employee->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertTrue($auditLog->new_values['password_reset']);
        $this->assertStringNotContainsString('BrandNewPass123!', json_encode($auditLog->toArray()) ?: '');
    }

    public function test_reset_password_safely_skips_missing_configured_session_table(): void
    {
        config(['session.driver' => 'database', 'session.table' => 'non_existent_sessions_table']);

        $user = User::factory()->create([
            'email' => 'nosess@example.test',
            'password' => Hash::make('OldPassword123!'),
            'access_level' => 'employee',
            'module_permissions' => null,
            'desktop_api_token_hash' => hash('sha256', 'old-token'),
        ]);

        Employee::create([
            'user_id' => $user->id,
            'first_name' => 'NoSess',
            'email' => 'nosess@example.test',
            'is_active' => true,
        ]);

        $this->artisan('hrms:create-employee', [
            '--email' => 'nosess@example.test',
            '--password' => 'UpdatedPass123!',
            '--reset-password' => true,
        ])->assertSuccessful();

        $user->refresh();
        $this->assertTrue(Hash::check('UpdatedPass123!', $user->password));
        $this->assertNull($user->desktop_api_token_hash);
    }

    public function test_fails_cleanly_when_required_email_or_first_name_is_missing(): void
    {
        $this->artisan('hrms:create-employee', [
            '--first-name' => 'NoEmail',
        ])->assertFailed();

        $this->artisan('hrms:create-employee', [
            '--email' => 'missing.firstname@example.test',
        ])->assertFailed();

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('employees', 0);
    }
}
