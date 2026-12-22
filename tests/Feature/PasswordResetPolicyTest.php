<?php

namespace Tests\Feature;

use App\Models\AttendanceAppToken;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordResetPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_direct_forgot_password_or_self_reset_links_exist(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Contact your administrator')
            ->assertDontSee('forgot-password')
            ->assertDontSee('Forgot password');

        $this->get('/forgot-password')->assertNotFound();
        $this->post('/forgot-password', ['email' => 'anyone@example.test'])->assertNotFound();
        $this->get('/reset-password/some-token')->assertNotFound();
    }

    public function test_only_admin_can_reset_employee_password_which_revokes_tokens_and_forces_reset_on_login(): void
    {
        Config::set('attendance_app.enabled', true);

        $admin = User::factory()->create(['access_level' => 'super_admin']);

        $employeeUser = User::factory()->create([
            'email' => 'emp.reset@conceptglobal.test',
            'password' => Hash::make('OldPass@2026'),
            'access_level' => 'employee',
            'desktop_api_token_hash' => hash('sha256', 'desktop-old-token'),
            'desktop_api_token_last_used_at' => now(),
        ]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Reset',
            'last_name' => 'Target',
            'email' => 'emp.reset@conceptglobal.test',
            'is_active' => true,
        ]);

        AttendanceAppToken::create([
            'user_id' => $employeeUser->id,
            'device_name' => 'Android',
            'token_digest' => hash('sha256', 'native-old-token'),
            'expires_at' => now()->addDays(7),
        ]);

        // Employee cannot reset another or own password via admin route
        $this->actingAs($employeeUser)
            ->post(route('employees.password.reset', $employee), [
                'password' => 'TempPass99',
                'password_confirmation' => 'TempPass99',
            ])
            ->assertForbidden();

        // Admin sets temporary password manually via dedicated route
        $this->actingAs($admin)
            ->post(route('employees.password.reset', $employee), [
                'password' => 'AdminTemp99',
                'password_confirmation' => 'AdminTemp99',
            ])
            ->assertRedirect();

        $employeeUser->refresh();
        $this->assertTrue($employeeUser->must_change_password);
        $this->assertTrue($employeeUser->requiresPasswordReset());
        $this->assertTrue(Hash::check('AdminTemp99', $employeeUser->password));
        $this->assertNull($employeeUser->desktop_api_token_hash);
        $this->assertDatabaseMissing('attendance_app_tokens', [
            'user_id' => $employeeUser->id,
            'revoked_at' => null,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'employee.password_reset_by_admin',
            'user_id' => $admin->id,
        ]);

        // Employee cannot use desktop or attendance-app APIs before resetting temporary password
        $this->postJson('/api/desktop/login', [
            'email' => 'emp.reset@conceptglobal.test',
            'password' => 'AdminTemp99',
        ])->assertStatus(422);

        $this->postJson('/api/attendance-app/v1/login', [
            'email' => 'emp.reset@conceptglobal.test',
            'password' => 'AdminTemp99',
        ])->assertForbidden();

        // Logging into web portal with admin-set password forces redirect to password reset screen
        auth()->logout();
        $this->post(route('login'), [
            'email' => 'emp.reset@conceptglobal.test',
            'password' => 'AdminTemp99',
        ])->assertRedirect(route('employee.password.edit'));

        // All portal modules are blocked until temporary password is changed
        $this->get(route('employee.dashboard'))->assertRedirect(route('employee.password.edit'));
        $this->get(route('attendance.check'))->assertRedirect(route('employee.password.edit'));
        $this->get(route('work-from-home.my-requests'))->assertRedirect(route('employee.password.edit'));
        $this->get(route('employee.payslips.index'))->assertRedirect(route('employee.password.edit'));

        // Weak / reused passwords are rejected on forced reset
        foreach (['Short1!', 'lowercaseonly1!', 'UPPERCASEONLY1!', 'NoNumberHere!', 'NoSymbol123', 'AdminTemp99'] as $weak) {
            $this->put(route('employee.password.update'), [
                'current_password' => 'AdminTemp99',
                'password' => $weak,
                'password_confirmation' => $weak,
            ])->assertSessionHasErrors('password');
        }

        // Compliant new password clears must_change_password and grants portal access
        $this->put(route('employee.password.update'), [
            'current_password' => 'AdminTemp99',
            'password' => 'StrongPass#2026',
            'password_confirmation' => 'StrongPass#2026',
        ])->assertRedirect(route('employee.dashboard'));

        $employeeUser->refresh();
        $this->assertFalse($employeeUser->must_change_password);
        $this->assertNotNull($employeeUser->password_changed_at);
        $this->assertTrue(Hash::check('StrongPass#2026', $employeeUser->password));

        $this->get(route('employee.dashboard'))->assertOk();
    }

    public function test_employee_portal_provides_dedicated_change_password_option_and_enforces_requirements(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);

        $employeeUser = User::factory()->create([
            'email' => 'portal.pass@conceptglobal.test',
            'password' => Hash::make('Initial!2026'),
            'access_level' => 'employee',
        ]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Portal',
            'last_name' => 'User',
            'email' => 'portal.pass@conceptglobal.test',
            'is_active' => true,
        ]);

        // Admin cannot access employee-only password route
        $this->actingAs($admin)->get(route('employee.password.edit'))->assertForbidden();

        // Dashboard and Edit Profile expose the Employee Portal Change Password option
        $this->actingAs($employeeUser);
        $this->get(route('employee.dashboard'))
            ->assertOk()
            ->assertSee(route('employee.password.edit'));

        $this->get(route('employee.profile.edit'))
            ->assertOk()
            ->assertSee(route('employee.password.edit'));

        $this->get(route('employee.password.edit'))
            ->assertOk()
            ->assertSee('Change Password');

        // Rejects missing symbol or number
        $this->put(route('employee.password.update'), [
            'current_password' => 'Initial!2026',
            'password' => 'WeakPassword99',
            'password_confirmation' => 'WeakPassword99',
        ])->assertSessionHasErrors('password');

        // Accepts compliant password update cleanly
        $this->put(route('employee.password.update'), [
            'current_password' => 'Initial!2026',
            'password' => 'UpdatedPass@2026',
            'password_confirmation' => 'UpdatedPass@2026',
        ])->assertRedirect();

        $this->assertTrue(Hash::check('UpdatedPass@2026', $employeeUser->fresh()->password));
        $this->assertFalse($employeeUser->fresh()->must_change_password);
    }

    public function test_updating_employee_login_password_in_admin_edit_form_also_forces_reset_on_next_login(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $employeeUser = User::factory()->create([
            'email' => 'editform.pass@conceptglobal.test',
            'password' => Hash::make('OldEmp!2026'),
            'access_level' => 'employee',
        ]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Edit',
            'last_name' => 'Form',
            'email' => 'editform.pass@conceptglobal.test',
            'is_active' => true,
        ]);

        $this->actingAs($admin)->put(route('employees.update', $employee), [
            'first_name' => 'Edit',
            'last_name' => 'Form',
            'email' => 'editform.pass@conceptglobal.test',
            'is_active' => '1',
            'access_level' => 'employee',
            'login_password' => 'TempAdminPass1',
            'login_password_confirmation' => 'TempAdminPass1',
        ])->assertRedirect(route('employees.index'));

        $this->assertTrue($employeeUser->fresh()->must_change_password);
    }
}
