<?php

namespace Tests\Feature\AttendanceApp;

use App\Models\AttendanceCapture;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\AttendanceStation;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeWorkInformation;
use App\Models\LeaveSetting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttendanceAppWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config()->set('attendance_app.enabled', true);
        config()->set('attendance_app.retire_portal_self_checkin', true);
        config()->set('attendance_app.photo.disk', 'local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_feature_flag_and_camera_permissions_policy_header(): void
    {
        config()->set('attendance_app.enabled', false);

        $this->getJson('/api/attendance-app/v1/health')
            ->assertOk()
            ->assertJsonPath('enabled', false);

        $this->postJson('/api/attendance-app/v1/login', [
            'email' => 'nobody@example.test',
            'password' => 'secret',
        ])->assertStatus(503)
            ->assertJsonPath('error.code', 'TEMPORARILY_UNAVAILABLE');

        // Camera blocked on standard HRMS pages
        $this->get('/login')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        // Camera allowed only on /attendance-app when enabled
        config()->set('attendance_app.enabled', true);
        $response = $this->get('/attendance-app');
        $response->assertOk()
            ->assertSee('<div id="app"></div>', false)
            ->assertHeader('Permissions-Policy', 'camera=(self), microphone=(), geolocation=()');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_legacy_portal_toggle_is_retired_when_qr_attendance_is_enabled(): void
    {
        [$company, $admin, $empUser] = $this->seedCompanyAndUsers();

        $this->actingAs($empUser)
            ->post(route('attendance.toggle'))
            ->assertSessionHasErrors('attendance');

        $this->assertDatabaseCount('attendance_records', 0);

        // When feature flag is disabled, legacy toggle still works unchanged
        config()->set('attendance_app.enabled', false);
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 4, 30, 0, 'UTC')); // 10:00 AM IST

        $this->actingAs($empUser)
            ->post(route('attendance.toggle'))
            ->assertSessionHas('status', 'Checked in.');

        $this->assertDatabaseCount('attendance_records', 1);
    }

    public function test_full_end_to_end_qr_check_in_and_check_out_with_immediate_rotation_and_late_arrival(): void
    {
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);

        [$company, $admin, $emp1User, $emp1, $emp2User, $emp2] = $this->seedCompanyAndUsers();
        $station = AttendanceStation::create([
            'company_id' => $company->id,
            'name' => 'Main Lobby',
            'code' => 'LOBBY-1',
            'is_active' => true,
            'allowed_modes' => ['CHECK_IN', 'CHECK_OUT'],
            'created_by' => $admin->id,
        ]);

        // 10:29:50 IST == 04:59:50 UTC (on time at scan acceptance!)
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 4, 59, 50, 'UTC'));

        $start = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/stations/{$station->id}/sessions", ['mode' => 'CHECK_IN'])
            ->assertCreated();
        $this->assertStringContainsString('no-store', (string) $start->headers->get('Cache-Control'));

        $sessionId = $start->json('session_id');
        $qr1 = $start->json('qr_payload');
        $this->assertSame(1, $start->json('sequence'));
        $this->assertStringStartsWith('hrms-att:v1:', $qr1);

        // Duplicate start on same active station -> 409 SESSION_ALREADY_ACTIVE
        $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/stations/{$station->id}/sessions", ['mode' => 'CHECK_IN'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'SESSION_ALREADY_ACTIVE');

        // Employee 1 scans QR 1 -> consumes QR 1 and IMMEDIATELY creates QR 2 before selfie finishes
        $scan1ReqId = (string) Str::uuid();
        $scan1 = $this->actingAs($emp1User)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $qr1,
                'request_id' => $scan1ReqId,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'capture_required')
            ->assertJsonPath('mode', 'CHECK_IN');

        $scan1Id = $scan1->json('scan_id');
        $grant1 = $scan1->json('capture_grant');

        // No attendance record created yet (photo not uploaded!)
        $this->assertDatabaseCount('attendance_records', 0);

        // Admin polls immediately and sees QR 2 (sequence 2)
        $poll2 = $this->actingAs($admin)
            ->getJson("/api/attendance-app/v1/sessions/{$sessionId}/current-qr")
            ->assertOk()
            ->assertJsonPath('sequence', 2)
            ->assertJsonPath('needs_refresh', false);
        $qr2 = $poll2->json('qr_payload');
        $this->assertNotSame($qr1, $qr2);

        // Replaying QR 1 by Employee 2 fails with 409 QR_USED and does NOT rotate QR 2
        $this->actingAs($emp2User)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $qr1,
                'request_id' => (string) Str::uuid(),
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'QR_USED');

        $this->assertSame(
            2,
            $this->actingAs($admin)->getJson("/api/attendance-app/v1/sessions/{$sessionId}/current-qr")->json('sequence')
        );

        // Employee 2 scans QR 2 15s later (10:30:05 IST -> 1 min late!) while Employee 1's selfie is still pending
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 5, 0, 5, 'UTC'));
        $scan2 = $this->actingAs($emp2User)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $qr2,
                'request_id' => (string) Str::uuid(),
            ])
            ->assertOk();

        // Session summary separates accepted scans (2), awaiting capture (2), completed (0)
        $this->actingAs($admin)
            ->getJson("/api/attendance-app/v1/sessions/{$sessionId}/summary")
            ->assertOk()
            ->assertJsonPath('counts.accepted_scans', 2)
            ->assertJsonPath('counts.awaiting_capture', 2)
            ->assertJsonPath('counts.completed', 0);

        // Idempotent scan retry by Employee 1 with same request_id recovers exact same grant without rotating QR 3
        $retry1 = $this->actingAs($emp1User)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $qr1,
                'request_id' => $scan1ReqId,
            ])
            ->assertOk();
        $this->assertSame($scan1Id, $retry1->json('scan_id'));
        $this->assertSame($grant1, $retry1->json('capture_grant'));
        $this->assertSame(3, AttendanceSession::find($sessionId)->sequence);

        // Reusing same request_id with different QR payload -> 409 REQUEST_KEY_CONFLICT
        $this->actingAs($emp1User)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $qr2,
                'request_id' => $scan1ReqId,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'REQUEST_KEY_CONFLICT');

        // Employee 1 submits selfie at 10:30:15 IST (within 60s of 10:29:50 scan -> still ON TIME per accepted_at!)
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 5, 0, 15, 'UTC'));
        $photo1 = $this->fakeJpegUpload('selfie1.jpg', 900, 600);
        $submit1ReqId = (string) Str::uuid();

        $submit1 = $this->actingAs($emp1User)
            ->post("/api/attendance-app/v1/captures/{$scan1Id}/submit", [
                'capture_grant' => $grant1,
                'request_id' => $submit1ReqId,
                'photo' => $photo1,
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('status', 'recorded')
            ->assertJsonPath('receipt.mode', 'CHECK_IN')
            ->assertJsonPath('receipt.is_late', false)
            ->assertJsonPath('receipt.arrival_status', 'on_time');

        $record1Id = $submit1->json('receipt.attendance_record_id');
        $this->assertArrayNotHasKey('storage_key', $submit1->json('receipt'));

        // Double submit with same request_id and same file bytes returns exact same receipt without duplicating attendance
        $photo1Clone = UploadedFile::fake()->createWithContent('selfie1.jpg', file_get_contents($photo1->getRealPath()));
        $this->actingAs($emp1User)
            ->post("/api/attendance-app/v1/captures/{$scan1Id}/submit", [
                'capture_grant' => $grant1,
                'request_id' => $submit1ReqId,
                'photo' => $photo1Clone,
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('receipt.attendance_record_id', $record1Id);

        // Same request_id with DIFFERENT photo -> 409 REQUEST_KEY_CONFLICT
        $this->actingAs($emp1User)
            ->post("/api/attendance-app/v1/captures/{$scan1Id}/submit", [
                'capture_grant' => $grant1,
                'request_id' => $submit1ReqId,
                'photo' => $this->fakeJpegUpload('different.jpg', 500, 500, 200),
            ], ['Accept' => 'application/json'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'REQUEST_KEY_CONFLICT');

        // Employee 2 completes selfie -> marked LATE (+1 min) via LateArrivalService
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 5, 0, 20, 'UTC'));
        $this->actingAs($emp2User)
            ->post("/api/attendance-app/v1/captures/{$scan2->json('scan_id')}/submit", [
                'capture_grant' => $scan2->json('capture_grant'),
                'request_id' => (string) Str::uuid(),
                'photo' => $this->fakeJpegUpload('selfie2.jpg', 640, 480),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('receipt.is_late', true)
            ->assertJsonPath('receipt.late_minutes', 1);

        // Private photo verified on disk, normalized <= 720px, and accessible to admin & owner only
        $capture1 = AttendanceCapture::where('employee_id', $emp1->id)->firstOrFail();
        Storage::disk('local')->assertExists($capture1->storage_key);
        $this->assertLessThanOrEqual(720, max($capture1->width, $capture1->height));

        $this->actingAs($admin)
            ->get("/api/attendance-app/v1/admin/captures/{$capture1->id}/photo")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Employee 2 cannot view Employee 1's photo
        $this->actingAs($emp2User)
            ->getJson("/api/attendance-app/v1/admin/captures/{$capture1->id}/photo")
            ->assertForbidden();

        // Stop CHECK_IN session, start CHECK_OUT session at 18:00 IST (12:30 UTC), and Employee 1 checks out
        $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/sessions/{$sessionId}/stop")
            ->assertOk()
            ->assertJsonPath('status', 'stopped');

        Carbon::setTestNow(Carbon::create(2026, 8, 3, 12, 30, 0, 'UTC'));
        $outSession = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/stations/{$station->id}/sessions", ['mode' => 'CHECK_OUT'])
            ->assertCreated();

        $outScan = $this->actingAs($emp1User)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $outSession->json('qr_payload'),
                'request_id' => (string) Str::uuid(),
            ])
            ->assertOk();

        $this->actingAs($emp1User)
            ->post("/api/attendance-app/v1/captures/{$outScan->json('scan_id')}/submit", [
                'capture_grant' => $outScan->json('capture_grant'),
                'request_id' => (string) Str::uuid(),
                'photo' => $this->fakeJpegUpload('out1.jpg', 640, 480),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('receipt.attendance_record_id', $record1Id)
            ->assertJsonPath('receipt.mode', 'CHECK_OUT')
            ->assertJsonPath('receipt.status', 'closed');

        // Same daily AttendanceRecord now closed with 2 linked captures (CHECK_IN + CHECK_OUT)
        $record1 = AttendanceRecord::with('captures')->findOrFail($record1Id);
        $this->assertSame('closed', $record1->status);
        $this->assertSame('qr_app', $record1->source);
        $this->assertGreaterThan(400, $record1->worked_minutes);
        $this->assertCount(2, $record1->captures);
    }

    public function test_security_controls_cross_company_grant_theft_stop_vs_revoke_and_bad_uploads(): void
    {
        [$companyA, $admin, $emp1User, $emp1, $emp2User] = $this->seedCompanyAndUsers();

        $companyB = Company::create(['name' => 'Other Corp', 'is_active' => true]);
        $empBUser = User::factory()->create(['access_level' => 'employee']);
        $empB = Employee::create([
            'user_id' => $empBUser->id,
            'first_name' => 'Outsider',
            'last_name' => 'Beta',
            'email' => 'outsider@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $empB->id,
            'company_id' => $companyB->id,
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ]);

        $stationA = AttendanceStation::create([
            'company_id' => $companyA->id,
            'name' => 'HQ Gate',
            'is_active' => true,
            'allowed_modes' => ['CHECK_IN', 'CHECK_OUT'],
        ]);

        Carbon::setTestNow(Carbon::create(2026, 8, 4, 4, 30, 0, 'UTC'));

        // Employee cannot call admin endpoints (A05)
        $this->actingAs($emp1User)->getJson('/api/attendance-app/v1/stations')->assertForbidden();
        $this->actingAs($emp1User)
            ->postJson("/api/attendance-app/v1/stations/{$stationA->id}/sessions", ['mode' => 'CHECK_IN'])
            ->assertForbidden();

        $start = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/stations/{$stationA->id}/sessions", ['mode' => 'CHECK_IN'])
            ->assertCreated();
        $sessionId = $start->json('session_id');
        $qr = $start->json('qr_payload');

        // Cross-company employee rejected WITHOUT consuming/rotating QR (A06 + Q08)
        $this->actingAs($empBUser)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $qr,
                'request_id' => (string) Str::uuid(),
            ])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'STATION_NOT_ALLOWED');

        $this->assertSame(1, AttendanceSession::find($sessionId)->sequence);

        // Employee 1 scans QR validly
        $scan1 = $this->actingAs($emp1User)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $qr,
                'request_id' => (string) Str::uuid(),
            ])
            ->assertOk();

        // Employee 2 tries to submit Employee 1's capture grant -> 403 NOT_AUTHORIZED (A07)
        $this->actingAs($emp2User)
            ->post("/api/attendance-app/v1/captures/{$scan1->json('scan_id')}/submit", [
                'capture_grant' => $scan1->json('capture_grant'),
                'request_id' => (string) Str::uuid(),
                'photo' => $this->fakeJpegUpload('theft.jpg', 400, 400),
            ], ['Accept' => 'application/json'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'NOT_AUTHORIZED');

        // Spoofed SVG upload rejected (415) without recording attendance (C02)
        $svg = UploadedFile::fake()->createWithContent('evil.jpg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->actingAs($emp1User)
            ->post("/api/attendance-app/v1/captures/{$scan1->json('scan_id')}/submit", [
                'capture_grant' => $scan1->json('capture_grant'),
                'request_id' => (string) Str::uuid(),
                'photo' => $svg,
            ], ['Accept' => 'application/json'])
            ->assertStatus(415)
            ->assertJsonPath('error.code', 'PHOTO_TYPE_UNSUPPORTED');

        $this->assertDatabaseCount('attendance_records', 0);

        // Security revoke invalidates pending capture grant immediately (Q14)
        $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/sessions/{$sessionId}/revoke", ['reason' => 'Suspected leak'])
            ->assertOk()
            ->assertJsonPath('status', 'security_revoked');

        $this->actingAs($emp1User)
            ->post("/api/attendance-app/v1/captures/{$scan1->json('scan_id')}/submit", [
                'capture_grant' => $scan1->json('capture_grant'),
                'request_id' => (string) Str::uuid(),
                'photo' => $this->fakeJpegUpload('late-after-revoke.jpg', 400, 400),
            ], ['Accept' => 'application/json'])
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'SESSION_STOPPED');

        $this->assertDatabaseCount('attendance_records', 0);
    }

    public function test_qr_expiry_refresh_normal_stop_grace_and_retention_prune_command(): void
    {
        [$company, $admin, $emp1User, $emp1] = $this->seedCompanyAndUsers();
        $station = AttendanceStation::create([
            'company_id' => $company->id,
            'name' => 'Side Entrance',
            'is_active' => true,
            'allowed_modes' => ['CHECK_IN', 'CHECK_OUT'],
        ]);

        Carbon::setTestNow(Carbon::create(2026, 8, 5, 4, 0, 0, 'UTC'));
        $start = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/stations/{$station->id}/sessions", ['mode' => 'CHECK_IN'])
            ->assertCreated();
        $sessionId = $start->json('session_id');
        $qr1 = $start->json('qr_payload');

        // Advance past 20s QR TTL -> scan rejected as 410 QR_EXPIRED (Q15)
        Carbon::setTestNow(Carbon::create(2026, 8, 5, 4, 0, 25, 'UTC'));
        $this->actingAs($emp1User)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $qr1,
                'request_id' => (string) Str::uuid(),
            ])
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'QR_EXPIRED');

        // Poll detects needs_refresh=true; POST /refresh atomically issues sequence 2
        $this->actingAs($admin)
            ->getJson("/api/attendance-app/v1/sessions/{$sessionId}/current-qr")
            ->assertOk()
            ->assertJsonPath('needs_refresh', true)
            ->assertJsonPath('qr_payload', null);

        $refreshed = $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/sessions/{$sessionId}/refresh")
            ->assertOk()
            ->assertJsonPath('sequence', 2)
            ->assertJsonPath('needs_refresh', false);
        $qr2 = $refreshed->json('qr_payload');

        // Calling refresh again immediately while QR 2 is still valid is idempotent (sequence stays 2!)
        $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/sessions/{$sessionId}/refresh")
            ->assertOk()
            ->assertJsonPath('sequence', 2)
            ->assertJsonPath('qr_payload', $qr2);

        // Employee scans QR 2, then admin performs NORMAL stop -> unexpired pending capture may still complete (Q13)
        $scan = $this->actingAs($emp1User)
            ->postJson('/api/attendance-app/v1/scan', [
                'qr_payload' => $qr2,
                'request_id' => (string) Str::uuid(),
            ])
            ->assertOk();

        $this->actingAs($admin)
            ->postJson("/api/attendance-app/v1/sessions/{$sessionId}/stop")
            ->assertOk();

        $this->actingAs($emp1User)
            ->post("/api/attendance-app/v1/captures/{$scan->json('scan_id')}/submit", [
                'capture_grant' => $scan->json('capture_grant'),
                'request_id' => (string) Str::uuid(),
                'photo' => $this->fakeJpegUpload('grace.jpg', 480, 480),
            ], ['Accept' => 'application/json'])
            ->assertCreated();

        $capture = AttendanceCapture::firstOrFail();
        Storage::disk('local')->assertExists($capture->storage_key);

        // Advance 31 days past 30-day retention and run prune command (C12)
        Carbon::setTestNow(Carbon::create(2026, 9, 6, 4, 0, 0, 'UTC'));
        $this->artisan('attendance-app:prune', ['--dry-run' => true])->assertSuccessful();
        Storage::disk('local')->assertExists($capture->storage_key);

        $this->artisan('attendance-app:prune')->assertSuccessful();
        Storage::disk('local')->assertMissing($capture->storage_key);
        $this->assertNotNull($capture->fresh()->purged_at);
        // Authoritative attendance record remains intact!
        $this->assertDatabaseHas('attendance_records', ['id' => $capture->attendance_record_id]);
    }

    /**
     * @return array{0: Company, 1: User, 2: User, 3: Employee, 4: User, 5: Employee}
     */
    private function seedCompanyAndUsers(): array
    {
        $company = Company::create(['name' => 'Concept Global', 'is_active' => true]);
        $admin = User::factory()->create(['access_level' => 'super_admin']);

        $emp1User = User::factory()->create(['access_level' => 'employee']);
        $emp1 = Employee::create([
            'user_id' => $emp1User->id,
            'first_name' => 'Alice',
            'last_name' => 'One',
            'email' => 'alice@example.test',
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
            'first_name' => 'Bob',
            'last_name' => 'Two',
            'email' => 'bob@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $emp2->id,
            'company_id' => $company->id,
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ]);

        return [$company, $admin, $emp1User, $emp1, $emp2User, $emp2];
    }

    private function fakeJpegUpload(string $name, int $width, int $height, int $red = 120): UploadedFile
    {
        $img = imagecreatetruecolor($width, $height);
        $color = imagecolorallocate($img, $red, 160, 210);
        imagefill($img, 0, 0, $color);

        ob_start();
        imagejpeg($img, null, 85);
        $bytes = ob_get_clean();
        imagedestroy($img);

        return UploadedFile::fake()->createWithContent($name, (string) $bytes);
    }
}
