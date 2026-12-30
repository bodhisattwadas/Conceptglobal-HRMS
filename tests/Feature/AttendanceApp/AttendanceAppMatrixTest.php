<?php

namespace Tests\Feature\AttendanceApp;

use App\Models\AttendanceAppToken;
use App\Models\AttendanceCapture;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\AttendanceStation;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeWorkInformation;
use App\Models\LeaveDeduction;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
use App\Models\User;
use App\Models\WorkFromHomeDay;
use App\Services\AbsenceDeductionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttendanceAppMatrixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config()->set('attendance_app.enabled', true);
        config()->set('attendance_app.photo.disk', 'local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_native_bearer_token_lifecycle_does_not_affect_desktop_timesheet_token(): void
    {
        $company = Company::create(['name' => 'Mobile Corp', 'is_active' => true]);
        $user = User::factory()->create([
            'email' => 'native@example.test',
            'password' => Hash::make('StrongPass123!'),
            'access_level' => 'employee',
            'desktop_api_token_hash' => hash('sha256', 'existing-desktop-token'),
        ]);
        $employee = Employee::create([
            'user_id' => $user->id,
            'first_name' => 'Native',
            'last_name' => 'User',
            'email' => 'native@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ]);

        // Wrong credentials rejected (A03)
        $this->postJson('/api/attendance-app/v1/native/login', [
            'email' => 'native@example.test',
            'password' => 'wrong',
            'device_name' => 'Pixel 9',
        ])->assertStatus(401)->assertJsonPath('error.code', 'AUTH_REQUIRED');

        // Valid native login issues Bearer token without disturbing desktop_api_token_hash
        $login = $this->postJson('/api/attendance-app/v1/native/login', [
            'email' => 'native@example.test',
            'password' => 'StrongPass123!',
            'device_name' => 'Pixel 9',
        ])->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('profile.employee.id', $employee->id);

        $token = $login->json('access_token');
        $this->assertSame(hash('sha256', 'existing-desktop-token'), $user->fresh()->desktop_api_token_hash);

        // Authenticated profile call succeeds
        $this->withToken($token)
            ->getJson('/api/attendance-app/v1/native/profile')
            ->assertOk()
            ->assertJsonPath('profile.capabilities.can_scan', true);

        // Logout revokes only this native token (A09)
        $this->withToken($token)
            ->postJson('/api/attendance-app/v1/native/logout')
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/attendance-app/v1/native/profile')
            ->assertStatus(401);

        // Desktop token remains untouched
        $this->assertSame(hash('sha256', 'existing-desktop-token'), $user->fresh()->desktop_api_token_hash);

        // Expired token rejected with SESSION_EXPIRED
        $login2 = $this->postJson('/api/attendance-app/v1/native/login', [
            'email' => 'native@example.test',
            'password' => 'StrongPass123!',
            'device_name' => 'iPhone 16',
        ])->assertOk();

        AttendanceAppToken::query()->latest('id')->first()->update([
            'expires_at' => Carbon::now()->subMinute(),
        ]);

        $this->withToken($login2->json('access_token'))
            ->getJson('/api/attendance-app/v1/native/profile')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'SESSION_EXPIRED');
    }

    public function test_granular_operator_permissions_scoping_and_session_history_endpoints(): void
    {
        $companyA = Company::create(['name' => 'Alpha Co', 'is_active' => true]);
        $companyB = Company::create(['name' => 'Beta Co', 'is_active' => true]);

        $operatorUser = User::factory()->create([
            'access_level' => 'employee',
            'module_permissions' => ['attendance.station.operate'],
        ]);
        $operatorEmp = Employee::create([
            'user_id' => $operatorUser->id,
            'first_name' => 'Desk',
            'last_name' => 'Operator',
            'email' => 'desk@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $operatorEmp->id,
            'company_id' => $companyA->id,
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ]);

        $stationA = AttendanceStation::create([
            'company_id' => $companyA->id,
            'name' => 'Alpha Front Desk',
            'is_active' => true,
            'allowed_modes' => ['CHECK_IN', 'CHECK_OUT'],
        ]);
        $stationB = AttendanceStation::create([
            'company_id' => $companyB->id,
            'name' => 'Beta Front Desk',
            'is_active' => true,
            'allowed_modes' => ['CHECK_IN'],
        ]);

        // Employee even with legacy module_permissions is denied all station/session/admin endpoints
        $this->actingAs($operatorUser)
            ->getJson('/api/attendance-app/v1/stations')
            ->assertForbidden();

        $this->actingAs($operatorUser)
            ->postJson('/api/attendance-app/v1/stations', [
                'company_id' => $companyA->id,
                'name' => 'Unauthorized',
            ])
            ->assertForbidden();

        $this->actingAs($operatorUser)
            ->postJson("/api/attendance-app/v1/stations/{$stationB->id}/sessions", ['mode' => 'CHECK_IN'])
            ->assertForbidden();

        $this->actingAs($operatorUser)
            ->getJson('/api/attendance-app/v1/sessions')
            ->assertForbidden();

        $this->actingAs($operatorUser)
            ->getJson('/api/attendance-app/v1/admin/summary')
            ->assertForbidden();

        // Admin (super_admin) can list all stations, start/revoke sessions, view scans feed, and view today summary
        $admin = User::factory()->create(['access_level' => 'super_admin']);

        $this->actingAs($admin)
            ->getJson('/api/attendance-app/v1/stations')
            ->assertOk()
            ->assertJsonCount(2, 'stations');

        $started = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/stations/{$stationA->id}/sessions", ['mode' => 'CHECK_IN'])
            ->assertCreated();
        $sessionId = $started->json('session_id');

        $this->actingAs($admin)
            ->getJson('/api/attendance-app/v1/sessions')
            ->assertOk()
            ->assertJsonCount(1, 'sessions');

        $this->actingAs($admin)
            ->getJson("/api/attendance-app/v1/sessions/{$sessionId}/scans")
            ->assertOk()
            ->assertJsonCount(0, 'scans');

        $this->actingAs($admin)
            ->getJson('/api/attendance-app/v1/admin/summary')
            ->assertOk()
            ->assertJsonPath('active_sessions', 1);

        $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/sessions/{$sessionId}/revoke")
            ->assertOk();
    }

    public function test_employee_deactivated_after_scan_cancel_expiry_status_recovery_and_hrms_rules(): void
    {
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);

        $company = Company::create(['name' => 'Rules Co', 'is_active' => true]);
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $empUser = User::factory()->create(['access_level' => 'employee']);
        $emp = Employee::create([
            'user_id' => $empUser->id,
            'first_name' => 'Riya',
            'last_name' => 'Rules',
            'email' => 'riya@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $emp->id,
            'company_id' => $company->id,
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ]);

        $station = AttendanceStation::create([
            'company_id' => $company->id,
            'name' => 'Gate 1',
            'is_active' => true,
            'allowed_modes' => ['CHECK_IN', 'CHECK_OUT'],
        ]);

        // 1) CHECK_OUT without CHECK_IN rejected (422) WITHOUT consuming QR (H01 + Q08)
        Carbon::setTestNow(Carbon::create(2026, 8, 10, 5, 10, 0, 'UTC')); // 10:40 IST (late!)
        $outStart = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/stations/{$station->id}/sessions", ['mode' => 'CHECK_OUT'])
            ->assertCreated();

        $this->actingAs($empUser)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $outStart->json('qr_payload'),
                'request_id' => (string) Str::uuid(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ATTENDANCE_RULE_REJECTED');
        $this->assertSame(1, AttendanceSession::find($outStart->json('session_id'))->sequence);

        // Stop CHECK_OUT via Artisan command
        $this->artisan('attendance-app:stop-all-sessions')->assertSuccessful();

        // 2) Cancel capture flow (C10)
        $inStart = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/stations/{$station->id}/sessions", ['mode' => 'CHECK_IN'])
            ->assertCreated();

        $scanCancel = $this->actingAs($empUser)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $inStart->json('qr_payload'),
                'request_id' => (string) Str::uuid(),
            ])
            ->assertOk();

        $this->actingAs($empUser)
            ->postJson("/api/attendance-app/v1/captures/{$scanCancel->json('scan_id')}/cancel")
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');

        $this->actingAs($empUser)
            ->post("/api/attendance-app/v1/captures/{$scanCancel->json('scan_id')}/submit", [
                'capture_grant' => $scanCancel->json('capture_grant'),
                'request_id' => (string) Str::uuid(),
                'photo' => $this->fakeJpeg(),
            ], ['Accept' => 'application/json'])
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'CAPTURE_EXPIRED');

        // 3) Day 1 late check-in + status recovery (C06) + HRMS records photo link
        $qrDay1 = $this->actingAs($admin)
            ->getJson("/api/attendance-app/v1/sessions/{$inStart->json('session_id')}/current-qr")
            ->json('qr_payload');

        $scanDay1 = $this->actingAs($empUser)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $qrDay1,
                'request_id' => (string) Str::uuid(),
            ])
            ->assertOk();

        $this->actingAs($empUser)
            ->post("/api/attendance-app/v1/captures/{$scanDay1->json('scan_id')}/submit", [
                'capture_grant' => $scanDay1->json('capture_grant'),
                'request_id' => (string) Str::uuid(),
                'photo' => $this->fakeJpeg(),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('receipt.is_late', true);

        $this->actingAs($empUser)
            ->getJson("/api/attendance-app/v1/captures/{$scanDay1->json('scan_id')}/status")
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('receipt.mode', 'CHECK_IN');

        // HRMS Attendance Records table shows private photo badge
        $this->actingAs($admin)
            ->get(route('attendance.records', ['month' => '2026-08']))
            ->assertOk()
            ->assertSee('In Photo');

        // Duplicate same-day CHECK_IN rejected (409 DUPLICATE_PUNCH) without consuming QR (H02)
        $qrAfterDay1 = $this->actingAs($admin)
            ->getJson("/api/attendance-app/v1/sessions/{$inStart->json('session_id')}/current-qr")
            ->json('qr_payload');
        $seqBeforeDup = AttendanceSession::find($inStart->json('session_id'))->sequence;

        $this->actingAs($empUser)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $qrAfterDay1,
                'request_id' => (string) Str::uuid(),
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'DUPLICATE_PUNCH');
        $this->assertSame($seqBeforeDup, AttendanceSession::find($inStart->json('session_id'))->sequence);

        // 4) Day 2 late check-in triggers 1.0 leave deduction via AbsenceDeductionService (H04)
        $this->artisan('attendance-app:stop-all-sessions')->assertSuccessful();
        Carbon::setTestNow(Carbon::create(2026, 8, 11, 5, 15, 0, 'UTC')); // 10:45 IST
        $day2Session = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/stations/{$station->id}/sessions", ['mode' => 'CHECK_IN'])
            ->assertCreated();
        $day2Scan = $this->actingAs($empUser)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $day2Session->json('qr_payload'),
                'request_id' => (string) Str::uuid(),
            ])
            ->assertOk();
        $this->actingAs($empUser)
            ->post("/api/attendance-app/v1/captures/{$day2Scan->json('scan_id')}/submit", [
                'capture_grant' => $day2Scan->json('capture_grant'),
                'request_id' => (string) Str::uuid(),
                'photo' => $this->fakeJpeg(),
            ], ['Accept' => 'application/json'])
            ->assertCreated();

        $this->assertEquals(1.0, (float) LeaveDeduction::where('employee_id', $emp->id)->sum('days'));

        // 5) Day 3 WFH day past 10:30 AM is exempt from late arrival (H03)
        $this->artisan('attendance-app:stop-all-sessions')->assertSuccessful();
        $wfhType = LeaveType::firstOrCreate(['code' => LeaveType::WORK_FROM_HOME_CODE], ['name' => 'Work From Home', 'is_paid' => false]);
        $wfhReq = LeaveRequest::create([
            'employee_id' => $emp->id,
            'leave_type_id' => $wfhType->id,
            'from_date' => '2026-08-12',
            'to_date' => '2026-08-12',
            'duration_days' => 1,
            'duration_hours' => 8,
            'status' => 'approved',
        ]);
        WorkFromHomeDay::create([
            'leave_request_id' => $wfhReq->id,
            'employee_id' => $emp->id,
            'wfh_date' => '2026-08-12',
            'billing_month' => '2026-08',
            'tier' => 'intimation',
            'status' => 'approved',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 8, 12, 6, 0, 0, 'UTC')); // 11:30 IST
        $day3Session = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/stations/{$station->id}/sessions", ['mode' => 'CHECK_IN'])
            ->assertCreated();
        $day3Scan = $this->actingAs($empUser)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $day3Session->json('qr_payload'),
                'request_id' => (string) Str::uuid(),
            ])
            ->assertOk();
        $this->actingAs($empUser)
            ->post("/api/attendance-app/v1/captures/{$day3Scan->json('scan_id')}/submit", [
                'capture_grant' => $day3Scan->json('capture_grant'),
                'request_id' => (string) Str::uuid(),
                'photo' => $this->fakeJpeg(),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('receipt.work_mode', 'wfh')
            ->assertJsonPath('receipt.is_late', false);

        // 6) Employee deactivated mid-flight AFTER scan is blocked on submit (A04)
        $this->artisan('attendance-app:stop-all-sessions')->assertSuccessful();
        Carbon::setTestNow(Carbon::create(2026, 8, 13, 4, 30, 0, 'UTC'));
        $day4Session = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/stations/{$station->id}/sessions", ['mode' => 'CHECK_IN'])
            ->assertCreated();
        $day4Scan = $this->actingAs($empUser)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $day4Session->json('qr_payload'),
                'request_id' => (string) Str::uuid(),
            ])
            ->assertOk();

        $emp->update(['is_active' => false]);

        $this->actingAs($empUser->fresh())
            ->post("/api/attendance-app/v1/captures/{$day4Scan->json('scan_id')}/submit", [
                'capture_grant' => $day4Scan->json('capture_grant'),
                'request_id' => (string) Str::uuid(),
                'photo' => $this->fakeJpeg(),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->assertSame(3, AttendanceRecord::where('employee_id', $emp->id)->count());

        // 7) Session idle timeout after 15 minutes (Q16)
        Carbon::setTestNow(Carbon::create(2026, 8, 13, 4, 50, 0, 'UTC'));
        $this->actingAs($admin)
            ->getJson("/api/attendance-app/v1/sessions/{$day4Session->json('session_id')}/current-qr")
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'SESSION_STOPPED');
    }

    public function test_super_admin_can_create_station_without_preexisting_company_and_single_company_employee_can_scan(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $empUser = User::factory()->create(['access_level' => 'employee']);
        Employee::create([
            'user_id' => $empUser->id,
            'first_name' => 'Solo',
            'last_name' => 'Staff',
            'email' => 'solo@example.test',
            'is_active' => true,
        ]);

        // Zero companies exist -> creating a station auto-provisions the primary company
        $created = $this->actingAs($admin)
            ->postJson('/api/attendance-app/v1/stations', [
                'name' => 'Main Gate',
                'location_label' => 'Main Gate',
            ])
            ->assertCreated();

        $stationId = $created->json('station.id');
        $this->assertDatabaseCount('companies', 1);

        $session = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/stations/{$stationId}/sessions", ['mode' => 'CHECK_IN'])
            ->assertCreated();

        // Employee without explicit company_id can scan when HRMS has only 1 company
        $scan = $this->actingAs($empUser)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $session->json('qr_payload'),
                'request_id' => (string) Str::uuid(),
            ])
            ->assertOk()
            ->assertJsonPath('status', 'capture_required');

        $sessionId = $session->json('session_id');
        $scanId = $scan->json('scan_id');

        // Station poll receives pending_capture with employee first name (no capture_grant secret exposed)
        $poll = $this->actingAs($admin)
            ->getJson("/api/attendance-app/v1/sessions/{$sessionId}/current-qr")
            ->assertOk()
            ->assertJsonPath('pending_capture.scan_id', $scanId)
            ->assertJsonPath('pending_capture.employee_first_name', 'Solo');
        $this->assertArrayNotHasKey('capture_grant', $poll->json('pending_capture'));

        // Ordinary employee cannot call station capture submit endpoint
        $this->actingAs($empUser)
            ->post("/api/attendance-app/v1/sessions/{$sessionId}/captures/{$scanId}/submit", [
                'request_id' => (string) Str::uuid(),
                'photo' => $this->fakeJpeg(),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        // Station operator submits photo captured by the station front camera
        $stationSubmit = $this->actingAs($admin)
            ->post("/api/attendance-app/v1/sessions/{$sessionId}/captures/{$scanId}/submit", [
                'request_id' => (string) Str::uuid(),
                'photo' => $this->fakeJpeg(),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('status', 'recorded')
            ->assertJsonPath('receipt.employee_first_name', 'Solo');

        // Station queue is now empty and employee's phone status poll immediately gets the receipt
        $this->actingAs($admin)
            ->getJson("/api/attendance-app/v1/sessions/{$sessionId}/current-qr")
            ->assertOk()
            ->assertJsonPath('pending_capture', null);

        $this->actingAs($empUser)
            ->getJson("/api/attendance-app/v1/captures/{$scanId}/status")
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('receipt.attendance_record_id', $stationSubmit->json('receipt.attendance_record_id'));

        $recordId = (int) $stationSubmit->json('receipt.attendance_record_id');
        $capture = AttendanceCapture::where('attendance_record_id', $recordId)->firstOrFail();
        Storage::disk('local')->assertExists($capture->storage_key);

        // Employee cannot delete attendance record via API or Web
        $this->actingAs($empUser)
            ->deleteJson("/api/attendance-app/v1/admin/attendance/{$recordId}")
            ->assertForbidden();
        $this->actingAs($empUser)
            ->delete(route('attendance.records.destroy', $recordId))
            ->assertForbidden();

        // Super Admin deletes record via API -> cleans linked capture row + private JPEG file cleanly
        $this->actingAs($admin)
            ->deleteJson("/api/attendance-app/v1/admin/attendance/{$recordId}")
            ->assertOk()
            ->assertJsonPath('deleted_id', $recordId);

        $this->assertDatabaseMissing('attendance_records', ['id' => $recordId]);
        $this->assertDatabaseMissing('attendance_captures', ['id' => $capture->id]);
        Storage::disk('local')->assertMissing($capture->storage_key);

        // Super Admin can also delete via HRMS web route
        $manualRecord = AttendanceRecord::create([
            'employee_id' => $empUser->employee->id,
            'attendance_date' => '2026-08-20',
            'check_in_at' => '2026-08-20 09:30:00',
            'source' => 'manual',
            'status' => 'open',
        ]);
        $this->actingAs($admin)
            ->delete(route('attendance.records.destroy', $manualRecord))
            ->assertSessionHas('status');
        $this->assertDatabaseMissing('attendance_records', ['id' => $manualRecord->id]);
    }

    public function test_unified_auto_session_handles_check_in_cooldown_check_out_and_duplicate_third_punch(): void
    {
        $company = Company::create(['name' => 'Auto Flow Co', 'is_active' => true]);
        $admin = User::factory()->create(['access_level' => 'super_admin']);

        $emp1User = User::factory()->create(['access_level' => 'employee']);
        $emp1 = Employee::create([
            'user_id' => $emp1User->id,
            'first_name' => 'Kiran',
            'last_name' => 'Auto',
            'email' => 'kiran@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $emp1->id,
            'company_id' => $company->id,
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ]);

        $emp2User = User::factory()->create(['access_level' => 'employee']);
        $emp2 = Employee::create([
            'user_id' => $emp2User->id,
            'first_name' => 'Meera',
            'last_name' => 'Auto',
            'email' => 'meera@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $emp2->id,
            'company_id' => $company->id,
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ]);

        // Legacy station storing only CHECK_IN/CHECK_OUT still allows AUTO without migration
        $station = AttendanceStation::create([
            'company_id' => $company->id,
            'name' => 'Unified Gate',
            'is_active' => true,
            'allowed_modes' => ['CHECK_IN', 'CHECK_OUT'],
        ]);

        config()->set('attendance_app.min_checkout_cooldown_seconds', 120);

        // Start ONE unified session (defaults to AUTO when mode omitted)
        Carbon::setTestNow(Carbon::create(2026, 8, 25, 4, 0, 0, 'UTC')); // 09:30:00 IST
        $session = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/stations/{$station->id}/sessions")
            ->assertCreated()
            ->assertJsonPath('mode', 'AUTO');
        $sessionId = $session->json('session_id');

        // 1) Employee 1 first punch -> automatically CHECK_IN
        $scan1 = $this->actingAs($emp1User)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $session->json('qr_payload'),
                'request_id' => (string) Str::uuid(),
            ])
            ->assertOk()
            ->assertJsonPath('mode', 'CHECK_IN');

        $poll1 = $this->actingAs($admin)
            ->getJson("/api/attendance-app/v1/sessions/{$sessionId}/current-qr")
            ->assertOk()
            ->assertJsonPath('pending_capture.mode', 'CHECK_IN')
            ->assertJsonPath('pending_capture.employee_first_name', 'Kiran');

        $inSubmit = $this->actingAs($admin)
            ->post("/api/attendance-app/v1/sessions/{$sessionId}/captures/{$scan1->json('scan_id')}/submit", [
                'request_id' => (string) Str::uuid(),
                'photo' => $this->fakeJpeg(),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('receipt.mode', 'CHECK_IN');
        $recordId = $inSubmit->json('receipt.attendance_record_id');

        // 2) Accidental second scan 30s later (within 120s cooldown) -> 409 DUPLICATE_PUNCH, QR NOT consumed
        Carbon::setTestNow(Carbon::create(2026, 8, 25, 4, 0, 30, 'UTC'));
        $qrFresh = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/sessions/{$sessionId}/refresh")
            ->assertOk()
            ->json('qr_payload');
        $seqBeforeCooldown = AttendanceSession::find($sessionId)->sequence;

        $this->actingAs($emp1User)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $qrFresh,
                'request_id' => (string) Str::uuid(),
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'DUPLICATE_PUNCH');
        $this->assertSame($seqBeforeCooldown, AttendanceSession::find($sessionId)->sequence);

        // 3) Advance 3 minutes -> Employee 1 scans the SAME session -> automatically CHECK_OUT
        Carbon::setTestNow(Carbon::create(2026, 8, 25, 4, 3, 0, 'UTC'));
        $qrForOut = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/sessions/{$sessionId}/refresh")
            ->assertOk()
            ->json('qr_payload');

        $scan2 = $this->actingAs($emp1User)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $qrForOut,
                'request_id' => (string) Str::uuid(),
            ])
            ->assertOk()
            ->assertJsonPath('mode', 'CHECK_OUT');

        $this->actingAs($admin)
            ->post("/api/attendance-app/v1/sessions/{$sessionId}/captures/{$scan2->json('scan_id')}/submit", [
                'request_id' => (string) Str::uuid(),
                'photo' => $this->fakeJpeg(),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('receipt.attendance_record_id', $recordId)
            ->assertJsonPath('receipt.mode', 'CHECK_OUT')
            ->assertJsonPath('receipt.status', 'closed');

        // 4) Employee 1 3rd scan same day -> 409 DUPLICATE_PUNCH (closed), QR NOT consumed
        $qrAfterOut = $this->actingAs($admin)
            ->getJson("/api/attendance-app/v1/sessions/{$sessionId}/current-qr")
            ->assertOk()
            ->json('qr_payload');
        $seqBeforeThird = AttendanceSession::find($sessionId)->sequence;

        $this->actingAs($emp1User)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $qrAfterOut,
                'request_id' => (string) Str::uuid(),
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'DUPLICATE_PUNCH');
        $this->assertSame($seqBeforeThird, AttendanceSession::find($sessionId)->sequence);

        // 5) Meanwhile Employee 2 scans the EXACT SAME session for their 1st punch -> CHECK_IN!
        $this->actingAs($emp2User)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $qrAfterOut,
                'request_id' => (string) Str::uuid(),
            ])
            ->assertOk()
            ->assertJsonPath('mode', 'CHECK_IN');

        // Verify Employee 1's AttendanceRecord has both IN and OUT captures attached
        $record = AttendanceRecord::with('captures')->findOrFail($recordId);
        $this->assertSame('closed', $record->status);
        $this->assertCount(2, $record->captures);
    }

    public function test_persistent_remember_me_login_and_zero_idle_timeout_for_always_on_station(): void
    {
        $company = Company::create(['name' => 'Always On Co', 'is_active' => true]);
        $admin = User::factory()->create([
            'email' => 'kiosk-admin@example.test',
            'password' => Hash::make('StrongPass123!'),
            'access_level' => 'super_admin',
            'remember_token' => null,
        ]);

        // 1) Web login with remember=true persists remember_token and issues HttpOnly remember cookie
        $loginResponse = $this->postJson('/api/attendance-app/v1/login', [
            'email' => 'kiosk-admin@example.test',
            'password' => 'StrongPass123!',
            'remember' => true,
        ])->assertOk();

        $this->assertNotNull($admin->fresh()->remember_token);
        $hasRememberCookie = collect($loginResponse->headers->getCookies())
            ->contains(fn ($cookie): bool => str_starts_with($cookie->getName(), 'remember_web_'));
        $this->assertTrue($hasRememberCookie, 'Expected Laravel remember_web_* cookie to be issued.');

        // 2) With session_idle_timeout_minutes=0, station stays active across 24+ hours and prune does not stop it
        $station = AttendanceStation::create([
            'company_id' => $company->id,
            'name' => '24x7 Gate',
            'is_active' => true,
            'allowed_modes' => ['AUTO', 'CHECK_IN', 'CHECK_OUT'],
        ]);

        config()->set('attendance_app.session_idle_timeout_minutes', 0);
        Carbon::setTestNow(Carbon::create(2026, 8, 26, 4, 0, 0, 'UTC'));

        $started = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/stations/{$station->id}/sessions")
            ->assertCreated();
        $sessionId = $started->json('session_id');

        // Advance 26 hours overnight
        Carbon::setTestNow(Carbon::create(2026, 8, 27, 6, 0, 0, 'UTC'));
        $this->artisan('attendance-app:prune')->assertSuccessful();

        $this->actingAs($admin)
            ->getJson("/api/attendance-app/v1/sessions/{$sessionId}/current-qr")
            ->assertOk()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('needs_refresh', true);

        $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/sessions/{$sessionId}/refresh")
            ->assertOk()
            ->assertJsonPath('status', 'active');

        // 3) When idle timeout IS enabled (>0), expired session reports meta.status='timed_out' and station_id for auto-resume
        config()->set('attendance_app.session_idle_timeout_minutes', 15);
        Carbon::setTestNow(Carbon::create(2026, 8, 27, 6, 30, 0, 'UTC'));

        $this->actingAs($admin)
            ->getJson("/api/attendance-app/v1/sessions/{$sessionId}/current-qr")
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'SESSION_STOPPED')
            ->assertJsonPath('error.meta.status', 'timed_out')
            ->assertJsonPath('error.meta.station_id', $station->id);
    }

    public function test_super_admin_can_edit_attendance_records_via_api_and_web_with_late_penalty_resync(): void
    {
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);

        $company = Company::create(['name' => 'Edit Co', 'is_active' => true]);
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $empUser = User::factory()->create(['access_level' => 'employee']);
        $emp = Employee::create([
            'user_id' => $empUser->id,
            'first_name' => 'Neha',
            'last_name' => 'Editor',
            'email' => 'neha@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $emp->id,
            'company_id' => $company->id,
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ]);

        // Create 2 late days so 1.0 leave deduction is triggered
        $rec1 = AttendanceRecord::create([
            'employee_id' => $emp->id,
            'attendance_date' => '2026-08-03',
            'check_in_at' => Carbon::parse('2026-08-03 10:45:00', 'Asia/Kolkata'),
            'work_mode' => 'office',
            'is_late' => true,
            'late_minutes' => 15,
            'arrival_status' => 'late',
            'source' => 'qr_app',
            'status' => 'open',
        ]);
        $rec2 = AttendanceRecord::create([
            'employee_id' => $emp->id,
            'attendance_date' => '2026-08-04',
            'check_in_at' => Carbon::parse('2026-08-04 10:50:00', 'Asia/Kolkata'),
            'work_mode' => 'office',
            'is_late' => true,
            'late_minutes' => 20,
            'arrival_status' => 'late',
            'source' => 'qr_app',
            'status' => 'open',
        ]);
        app(AbsenceDeductionService::class)->syncLateArrivalPenaltiesForMonth($emp, '2026-08');
        $this->assertEquals(1.0, (float) LeaveDeduction::where('employee_id', $emp->id)->sum('days'));

        // Employee cannot edit via API or Web
        $this->actingAs($empUser)
            ->patchJson("/api/attendance-app/v1/admin/attendance/{$rec1->id}", [
                'attendance_date' => '2026-08-03',
                'check_in_at' => '09:30',
                'work_mode' => 'office',
            ])
            ->assertForbidden();
        $this->actingAs($empUser)
            ->put(route('attendance.records.update', $rec1), [
                'attendance_date' => '2026-08-03',
                'check_in_at' => '09:30',
                'work_mode' => 'office',
            ])
            ->assertForbidden();

        // Check-out earlier than check-in rejected (422)
        $this->actingAs($admin)
            ->patchJson("/api/attendance-app/v1/admin/attendance/{$rec1->id}", [
                'attendance_date' => '2026-08-03',
                'check_in_at' => '10:00',
                'check_out_at' => '09:00',
                'work_mode' => 'office',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ATTENDANCE_RULE_REJECTED');

        // Super Admin edits rec1 via API to on-time 09:30 -> 18:00 -> clears late flag, computes 510 min, reverses pending leave deduction!
        $this->actingAs($admin)
            ->patchJson("/api/attendance-app/v1/admin/attendance/{$rec1->id}", [
                'attendance_date' => '2026-08-03',
                'check_in_at' => '09:30',
                'check_out_at' => '18:00',
                'work_mode' => 'office',
                'status' => 'closed',
                'reason' => 'Corrected gate entry',
            ])
            ->assertOk()
            ->assertJsonPath('record.is_late', false)
            ->assertJsonPath('record.late_minutes', 0)
            ->assertJsonPath('record.worked_minutes', 510)
            ->assertJsonPath('record.status', 'closed');

        $this->assertEquals(0.0, (float) LeaveDeduction::where('employee_id', $emp->id)->sum('days'));

        // Super Admin edits rec2 via HRMS web route to regularized (exempt from late)
        $this->actingAs($admin)
            ->put(route('attendance.records.update', $rec2), [
                'attendance_date' => '2026-08-04',
                'check_in_at' => '10:50',
                'check_out_at' => '19:00',
                'work_mode' => 'office',
                'status' => 'regularized',
                'reason' => 'Client morning visit',
            ])
            ->assertSessionHas('status');

        $fresh2 = $rec2->fresh();
        $this->assertSame('regularized', $fresh2->status);
        $this->assertFalse($fresh2->is_late);
        $this->assertSame(490, $fresh2->worked_minutes);
    }

    private function fakeJpeg(): UploadedFile
    {
        $img = imagecreatetruecolor(400, 400);
        imagefill($img, 0, 0, imagecolorallocate($img, 100, 150, 200));
        ob_start();
        imagejpeg($img, null, 80);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return UploadedFile::fake()->createWithContent('selfie.jpg', $bytes);
    }
}
