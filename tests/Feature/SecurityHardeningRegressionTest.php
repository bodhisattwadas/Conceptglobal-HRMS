<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeWorkInformation;
use App\Models\PayrollPayslip;
use App\Models\PayrollPayslipBatch;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Payroll\PayslipSnapshotService;
use Database\Seeders\AccountingEmployeesSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PayrollDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityHardeningRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_p0_01_dompdf_config_is_hardened_and_company_logo_uses_safe_data_uri(): void
    {
        $options = config('dompdf.options');

        $this->assertFalse($options['enable_remote']);
        $this->assertFalse($options['enable_php']);
        $this->assertSame(
            realpath(storage_path('app/public')) ?: storage_path('app/public'),
            $options['chroot']
        );
        $this->assertArrayNotHasKey('http://', $options['allowed_protocols']);
        $this->assertArrayNotHasKey('https://', $options['allowed_protocols']);
        $this->assertArrayHasKey('data://', $options['allowed_protocols']);
        $this->assertArrayHasKey('file://', $options['allowed_protocols']);

        Storage::fake('public');
        $logoFile = UploadedFile::fake()->image('logo.png', 120, 40);
        $storedPath = $logoFile->store('companies', 'public');

        $company = Company::create([
            'name' => 'Conceptglobal Services',
            'logo_path' => $storedPath,
            'is_active' => true,
        ]);
        $employee = Employee::create([
            'first_name' => 'Logo',
            'last_name' => 'Tester',
            'email' => 'logo.tester@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'is_active' => true,
        ]);

        $header = app(PayslipSnapshotService::class)->companyHeader($employee);
        $this->assertNotNull($header['logo_data_uri']);
        $this->assertStringStartsWith('data:image/', $header['logo_data_uri']);
        $this->assertNotSame('EYO', $header['logo_text']);

        // Path traversal attempt must never produce a logo file or data URI
        $company->update(['logo_path' => '../../.env']);
        $traversalHeader = app(PayslipSnapshotService::class)->companyHeader($employee->fresh('workInformation.company'));
        $this->assertNull($traversalHeader['logo_file']);
        $this->assertNull($traversalHeader['logo_data_uri']);
    }

    public function test_p0_02_cv_and_hr_documents_use_private_local_disk_and_enforce_ownership(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $admin = User::factory()->create(['access_level' => 'super_admin']);

        $userA = User::factory()->create(['access_level' => 'employee']);
        $empA = Employee::create([
            'user_id' => $userA->id,
            'first_name' => 'Priya',
            'last_name' => 'Sharma',
            'email' => 'priya.p002@example.test',
            'is_active' => true,
        ]);

        $userB = User::factory()->create(['access_level' => 'employee']);
        $empB = Employee::create([
            'user_id' => $userB->id,
            'first_name' => 'Rohan',
            'last_name' => 'Verma',
            'email' => 'rohan.p002@example.test',
            'is_active' => true,
        ]);

        // Employee A uploads CV and a related document via self-service
        $this->actingAs($userA)->put(route('employee.profile.update'), [
            'first_name' => 'Priya',
            'last_name' => 'Sharma',
            'cv_file' => UploadedFile::fake()->create('priya-cv.pdf', 120, 'application/pdf'),
            'related_document_types' => ['PAN Card'],
            'related_documents' => [
                UploadedFile::fake()->create('priya-pan.pdf', 80, 'application/pdf'),
            ],
        ])->assertRedirect(route('employee.dashboard'));

        $empA->refresh();
        Storage::disk('local')->assertExists($empA->cv_file_path);
        Storage::disk('public')->assertMissing($empA->cv_file_path);
        Storage::disk('local')->assertExists($empA->related_document_paths[0]['path']);
        Storage::disk('public')->assertMissing($empA->related_document_paths[0]['path']);

        // Owner can download own CV and document; missing index returns 404
        $this->actingAs($userA)->get(route('employee.cv.download'))->assertOk();
        $this->actingAs($userA)->get(route('employee.documents.download', 0))->assertOk();
        $this->actingAs($userA)->get(route('employee.documents.download', 99))->assertNotFound();

        // Employee B has no CV/doc of their own and cannot access Employee A's files via self-service
        $this->actingAs($userB)->get(route('employee.cv.download'))->assertNotFound();
        $this->actingAs($userB)->get(route('employee.documents.download', 0))->assertNotFound();

        // P1-06: HR storeDocument persists to DB & local disk (with and without attachment)
        $this->actingAs($admin)->post(route('employees.documents.store', $empB), [
            'document_number' => 'DOC-001',
            'document_type' => 'Offer Letter',
            'issue_date' => '2026-06-01',
            'attachment' => UploadedFile::fake()->create('offer.pdf', 100, 'application/pdf'),
        ])->assertRedirect(route('employees.show', $empB));

        $this->actingAs($admin)->post(route('employees.documents.store', $empB), [
            'document_number' => 'DOC-002',
            'document_type' => 'Address Proof',
            'description' => 'Physical Copy Verified',
        ])->assertRedirect(route('employees.show', $empB));

        // Omitting document_type while uploading an attachment must safely default to 'Document'
        $this->actingAs($admin)->post(route('employees.documents.store', $empB), [
            'document_number' => 'DOC-003',
            'attachment' => UploadedFile::fake()->create('untitled.pdf', 50, 'application/pdf'),
        ])->assertRedirect(route('employees.show', $empB));

        $empB->refresh();
        $this->assertCount(3, $empB->related_document_paths);
        Storage::disk('local')->assertExists($empB->related_document_paths[0]['path']);
        $this->assertNull($empB->related_document_paths[1]['path']);
        $this->assertSame('Document', $empB->related_document_paths[2]['type']);
        Storage::disk('local')->assertExists($empB->related_document_paths[2]['path']);

        // Admin delete cleans up private local files
        $cvPath = $empA->cv_file_path;
        $this->actingAs($admin)->delete(route('employees.destroy', $empA))
            ->assertRedirect(route('employees.index'));
        Storage::disk('local')->assertMissing($cvPath);
    }

    public function test_p0_03_no_default_password_login_throttling_and_inactive_employee_revocation(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);

        // Creating employee without login_password must NOT provision 'password'
        $this->actingAs($admin)->post(route('employees.store'), [
            'first_name' => 'Random',
            'last_name' => 'Secret',
            'email' => 'random.secret@example.test',
        ])->assertRedirect(route('employees.index'));

        $createdUser = User::where('email', 'random.secret@example.test')->firstOrFail();
        $this->assertFalse(Hash::check('password', $createdUser->password));

        // Rate limiter on POST /login returns 429 after 5 failed attempts
        auth()->logout();
        $throttleEmail = 'throttle.test@example.test';
        RateLimiter::clear(strtolower($throttleEmail).'|127.0.0.1');
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $throttleEmail, 'password' => 'wrong-pass'])
                ->assertSessionHasErrors('email');
        }
        $this->post('/login', ['email' => $throttleEmail, 'password' => 'wrong-pass'])
            ->assertStatus(429);

        // Inactive employee is rejected on login and forced out by EnsureActiveEmployee
        $empUser = User::factory()->create([
            'email' => 'inactive.emp@example.test',
            'password' => Hash::make('ValidPass123!'),
            'access_level' => 'employee',
            'desktop_api_token_hash' => hash('sha256', 'desktop-tok-1'),
        ]);
        $employee = Employee::create([
            'user_id' => $empUser->id,
            'first_name' => 'Inactive',
            'last_name' => 'User',
            'email' => 'inactive.emp@example.test',
            'is_active' => false,
        ]);

        $this->post('/login', [
            'email' => 'inactive.emp@example.test',
            'password' => 'ValidPass123!',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        // Simulate existing authenticated session before archive -> EnsureActiveEmployee logs out
        $employee->update(['is_active' => true]);
        if (Schema::hasTable(config('session.table', 'sessions'))) {
            DB::table(config('session.table', 'sessions'))->insert([
                'id' => 'sess-to-revoke-1',
                'user_id' => $empUser->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'phpunit',
                'payload' => base64_encode('test'),
                'last_activity' => time(),
            ]);
        }

        $this->actingAs($admin)->patch(route('employees.archive', $employee))
            ->assertRedirect();

        $this->assertFalse($employee->fresh()->is_active);
        $this->assertNull($empUser->fresh()->desktop_api_token_hash);
        if (Schema::hasTable(config('session.table', 'sessions'))) {
            $this->assertDatabaseMissing(config('session.table', 'sessions'), ['user_id' => $empUser->id]);
        }

        $this->actingAs($empUser->fresh())
            ->get(route('employee.dashboard'))
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_p0_04_production_infra_and_root_exposure_hardening(): void
    {
        $this->assertFileDoesNotExist(base_path('index.php'));
        $this->assertFileExists(storage_path('fonts/.gitkeep'));
        $this->assertFileExists(base_path('package-lock.json'));

        $htaccess = file_get_contents(base_path('.htaccess'));
        $this->assertIsString($htaccess);
        $this->assertStringContainsString('^(?!public/)', $htaccess);
        $this->assertStringNotContainsString('REQUEST_FILENAME} -f', $htaccess);

        $dockerfile = file_get_contents(base_path('Dockerfile'));
        $this->assertIsString($dockerfile);
        $this->assertStringContainsString('php:8.3-fpm-alpine', $dockerfile);
        $this->assertStringContainsString('nginx', $dockerfile);
        $this->assertStringContainsString('supervisord', $dockerfile);
        $this->assertStringNotContainsString('artisan serve', $dockerfile);

        $phpIni = file_get_contents(base_path('docker/php.ini'));
        $this->assertStringContainsString('upload_max_filesize = 20M', (string) $phpIni);
        $this->assertStringContainsString('post_max_size = 25M', (string) $phpIni);
        $this->assertStringContainsString('expose_php = Off', (string) $phpIni);

        $nginxConf = file_get_contents(base_path('docker/nginx.conf'));
        $this->assertStringContainsString('root /var/www/html/public;', (string) $nginxConf);

        $dockerignore = file_get_contents(base_path('.dockerignore'));
        $this->assertStringContainsString('database/database.sqlite', (string) $dockerignore);
        $this->assertStringContainsString('timesheet_desktop', (string) $dockerignore);
    }

    public function test_p0_05_seeders_are_safe_scrubbed_and_super_admin_command_works(): void
    {
        // AccountingEmployeesSeeder must contain zero real company PII
        $seederContent = (string) file_get_contents(database_path('seeders/AccountingEmployeesSeeder.php'));
        $this->assertStringNotContainsString('@conceptglobal.co.in', $seederContent);

        // DatabaseSeeder runs cleanly without PayrollDemoSeeder or hardcoded 'password'
        $this->seed(DatabaseSeeder::class);
        $seededAdmin = User::where('email', 'admin@horilla.test')->firstOrFail();
        $this->assertFalse(Hash::check('password', $seededAdmin->password));
        $this->assertSame(0, PayrollPayslipBatch::count());

        // PayrollDemoSeeder & AccountingEmployeesSeeder throw in production
        $originalEnv = app()->environment();
        app()->detectEnvironment(fn () => 'production');
        try {
            $this->expectException(\RuntimeException::class);
            (new PayrollDemoSeeder)->run();
        } finally {
            app()->detectEnvironment(fn () => $originalEnv);
        }
    }

    public function test_p0_05_accounting_seeder_throws_in_production_and_create_super_admin_command_creates_user(): void
    {
        $originalEnv = app()->environment();
        app()->detectEnvironment(fn () => 'production');
        try {
            $caught = false;
            try {
                (new AccountingEmployeesSeeder)->run();
            } catch (\RuntimeException) {
                $caught = true;
            }
            $this->assertTrue($caught);
        } finally {
            app()->detectEnvironment(fn () => $originalEnv);
        }

        $this->artisan('hrms:create-super-admin', [
            '--name' => 'Ops Bootstrap',
            '--email' => 'ops.bootstrap@example.test',
            '--password' => 'Str0ngPass!1234',
        ])->assertSuccessful();

        $created = User::where('email', 'ops.bootstrap@example.test')->firstOrFail();
        $this->assertSame('super_admin', $created->access_level);
        $this->assertTrue(Hash::check('Str0ngPass!1234', $created->password));
    }

    public function test_p1_01_security_headers_and_session_config(): void
    {
        $response = $this->get('/login');
        $response->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        $httpsResponse = $this->get('https://localhost/login');
        $httpsResponse->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_p1_10_change_password_employee_payslip_portal_and_audit_log_redaction(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('OldSecret123!'),
            'access_level' => 'employee',
        ]);
        $employee = Employee::create([
            'user_id' => $user->id,
            'first_name' => 'Self',
            'last_name' => 'Service',
            'email' => 'self.service@example.test',
            'is_active' => true,
        ]);

        // Password change validation & success + AuditLog
        $this->actingAs($user)
            ->get(route('account.password.edit'))
            ->assertOk();

        $this->actingAs($user)
            ->put(route('account.password.update'), [
                'current_password' => 'WrongPassword!',
                'password' => 'NewSecret123!',
                'password_confirmation' => 'NewSecret123!',
            ])
            ->assertSessionHasErrors('current_password');

        $this->actingAs($user)
            ->put(route('account.password.update'), [
                'current_password' => 'OldSecret123!',
                'password' => 'NewSecret123!',
                'password_confirmation' => 'NewSecret123!',
            ])
            ->assertRedirect();

        $this->assertTrue(Hash::check('NewSecret123!', $user->fresh()->password));
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'event' => 'password.changed',
        ]);

        // Employee payslips self-service: only own approved/done payslips downloadable
        $draftSlip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'SLIP-DRAFT-1',
            'name' => 'Draft Slip',
            'date_from' => '2026-05-01',
            'date_to' => '2026-05-31',
            'status' => 'computed',
        ]);
        $approvedSlip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'SLIP-APP-1',
            'name' => 'Approved Slip',
            'date_from' => '2026-06-01',
            'date_to' => '2026-06-30',
            'status' => 'approved',
        ]);
        $otherEmp = Employee::create([
            'first_name' => 'Other',
            'last_name' => 'Person',
            'email' => 'other.person@example.test',
            'is_active' => true,
        ]);
        $otherSlip = PayrollPayslip::create([
            'employee_id' => $otherEmp->id,
            'reference' => 'SLIP-OTHER-1',
            'name' => 'Other Slip',
            'date_from' => '2026-06-01',
            'date_to' => '2026-06-30',
            'status' => 'approved',
        ]);

        $this->actingAs($user)
            ->get(route('employee.payslips.index'))
            ->assertOk()
            ->assertSee('SLIP-APP-1')
            ->assertDontSee('SLIP-DRAFT-1')
            ->assertDontSee('SLIP-OTHER-1');

        $this->actingAs($user)->get(route('employee.payslips.download', $draftSlip))->assertForbidden();
        $this->actingAs($user)->get(route('employee.payslips.download', $otherSlip))->assertForbidden();
        $this->actingAs($user)->get(route('employee.payslips.download', $approvedSlip))->assertOk();

        // AuditLogger redacts sensitive keys
        $log = app(AuditLogger::class)->log(
            'security.test',
            $user,
            ['password' => 'secret-old', 'desktop_api_token_hash' => 'hash-old', 'name' => 'Old'],
            ['password' => 'secret-new', 'remember_token' => 'tok', 'name' => 'New'],
        );
        $this->assertInstanceOf(AuditLog::class, $log);
        $this->assertSame('[REDACTED]', $log->old_values['password']);
        $this->assertSame('[REDACTED]', $log->old_values['desktop_api_token_hash']);
        $this->assertSame('[REDACTED]', $log->new_values['password']);
        $this->assertSame('[REDACTED]', $log->new_values['remember_token']);
        $this->assertSame('New', $log->new_values['name']);
    }
}
