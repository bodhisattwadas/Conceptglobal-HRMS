<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AttendanceRegularizationRequest;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeWorkInformation;
use App\Models\JobPosition;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
use App\Models\LoanSetting;
use App\Models\PayrollDeduction;
use App\Models\PayrollPayslip;
use App\Models\PayrollPayslipBatch;
use App\Models\PayrollReimbursement;
use App\Models\PayrollSetting;
use App\Models\Project;
use App\Models\Timesheet;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmployeeConfidentialityEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_unexpected_access_level_and_inactive_or_unlinked_users_cannot_reach_admin_or_employee_data(): void
    {
        $unexpectedUser = User::factory()->create([
            'email' => 'unexpected.role@conceptglobal.test',
            'access_level' => 'manager',
            'module_permissions' => [],
        ]);

        $this->actingAs($unexpectedUser);
        $this->get('/')->assertRedirect(route('employee.dashboard'));
        $this->get(route('employee.dashboard'))->assertForbidden();
        $this->get(route('organization.index'))->assertForbidden();
        $this->get(route('employees.index'))->assertForbidden();

        // Unlinked employee user receives 403 across all self-service module endpoints too
        $unlinkedEmployeeUser = User::factory()->create([
            'email' => 'unlinked.selfservice@conceptglobal.test',
            'access_level' => 'employee',
            'module_permissions' => [],
        ]);

        $this->actingAs($unlinkedEmployeeUser);
        $this->get(route('attendance.check'))->assertForbidden();
        $this->post(route('attendance.toggle'))->assertForbidden();
        $this->get(route('attendance.records'))->assertForbidden();
        $this->get(route('leaves.my'))->assertForbidden();
        $this->get(route('leaves.requests'))->assertForbidden();
        $this->get(route('leaves.requests.create'))->assertForbidden();
        $this->post(route('leaves.requests.store'), [])->assertForbidden();
        $this->get(route('work-from-home.my-requests'))->assertForbidden();
        $this->get(route('work-from-home.requests'))->assertForbidden();
        $this->get(route('work-from-home.requests.create'))->assertForbidden();
        $this->post(route('work-from-home.requests.store'), [])->assertForbidden();
        $this->get(route('loans.index'))->assertForbidden();
        $this->get(route('loans.create'))->assertForbidden();
        $this->post(route('loans.store'), [])->assertForbidden();
        $this->get(route('payroll.reimbursements.index'))->assertForbidden();
        $this->get(route('payroll.reimbursements.create'))->assertForbidden();
        $this->post(route('payroll.reimbursements.store'), [])->assertForbidden();
        $this->get(route('payroll.deductions.index'))->assertForbidden();

        // Inactive employee is logged out and blocked on web + desktop API
        $inactiveUser = User::factory()->create([
            'email' => 'inactive.emp@conceptglobal.test',
            'password' => Hash::make('InactivePass!2026'),
            'access_level' => 'employee',
            'module_permissions' => [],
            'desktop_api_token_hash' => hash('sha256', 'inactive-token-123'),
            'desktop_api_token_last_used_at' => now(),
        ]);
        Employee::create([
            'user_id' => $inactiveUser->id,
            'first_name' => 'Inactive',
            'last_name' => 'Worker',
            'email' => 'inactive.emp@conceptglobal.test',
            'is_active' => false,
        ]);

        $this->actingAs($inactiveUser);
        $this->get(route('employee.dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->actingAs($inactiveUser);
        $this->getJson(route('employee.dashboard'))->assertForbidden();

        $this->postJson('/api/desktop/login', [
            'email' => 'inactive.emp@conceptglobal.test',
            'password' => 'InactivePass!2026',
        ])->assertUnprocessable();

        $this->withToken('inactive-token-123')->getJson('/api/desktop/me')->assertForbidden();
    }

    public function test_employee_with_null_work_information_cannot_spoof_company_or_employee_or_status(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 10, 9, 0, 0, 'Asia/Kolkata'));

        LeaveSetting::firstOrCreate([], ['annual_leave_days' => 12, 'approval_required' => true]);
        PayrollSetting::firstOrCreate([], [
            'default_currency_code' => 'INR',
            'default_working_days_per_month' => 26,
            'default_working_hours_per_day' => 8,
        ]);
        LoanSetting::firstOrCreate([], [
            'default_currency_code' => 'INR',
            'default_loan_amount' => 6000,
            'minimum_loan_amount' => 1,
            'default_installments' => 3,
            'approval_required' => true,
            'default_payment_method' => 'salary_deduction',
        ]);

        $spoofCompany = Company::create(['name' => 'Target Spoof Co', 'is_active' => true]);
        $casualLeaveType = LeaveType::firstOrCreate(
            ['name' => 'Casual Leave'],
            ['approval' => 'By Employee Manager', 'color' => '#6f5b9a', 'is_paid' => true, 'default_days' => 12]
        );
        LeaveType::firstOrCreate(
            ['code' => LeaveType::WORK_FROM_HOME_CODE],
            ['name' => 'Work From Home', 'approval' => 'By Employee Manager', 'color' => '#0ea5e9', 'is_paid' => true, 'default_days' => 48]
        );

        $peerUser = User::factory()->create(['access_level' => 'employee', 'module_permissions' => []]);
        $peer = Employee::create([
            'user_id' => $peerUser->id,
            'first_name' => 'Peer',
            'last_name' => 'Target',
            'email' => 'peer.nullwi@conceptglobal.test',
            'is_active' => true,
        ]);

        $employeeUser = User::factory()->create(['access_level' => 'employee', 'module_permissions' => []]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'NoWork',
            'last_name' => 'Info',
            'email' => 'noworkinfo@conceptglobal.test',
            'is_active' => true,
        ]);
        // Explicitly ensure workInformation is null
        $this->assertNull($employee->workInformation);

        $this->actingAs($employeeUser);

        // Portal & create views render cleanly without workInformation
        $this->get(route('employee.dashboard'))->assertOk();
        $this->get(route('employee.profile.edit'))->assertOk();
        $this->get(route('leaves.requests.create'))->assertOk()->assertDontSee('Target Spoof Co');
        $this->get(route('work-from-home.requests.create'))->assertOk()->assertDontSee('Target Spoof Co');
        $this->get(route('loans.create'))->assertOk()->assertDontSee('Target Spoof Co');

        // Leave store spoofing
        $this->post(route('leaves.requests.store'), [
            'employee_id' => $peer->id,
            'company_id' => $spoofCompany->id,
            'status' => 'approved',
            'leave_type_id' => $casualLeaveType->id,
            'from_date' => '2026-09-10',
            'to_date' => '2026-09-10',
            'description' => 'Null work info leave',
        ])->assertRedirect();

        $leave = LeaveRequest::where('description', 'Null work info leave')->firstOrFail();
        $this->assertSame($employee->id, $leave->employee_id);
        $this->assertNull($leave->company_id);
        $this->assertSame('to_approve', $leave->status);

        // WFH store + edit + update spoofing
        $this->post(route('work-from-home.requests.store'), [
            'employee_id' => $peer->id,
            'company_id' => $spoofCompany->id,
            'status' => 'approved',
            'specific_dates' => ['2026-08-18'],
            'description' => 'Null work info WFH',
            'submit_action' => 'draft',
        ])->assertRedirect();

        $wfh = LeaveRequest::workFromHome()->where('description', 'Null work info WFH')->firstOrFail();
        $this->assertSame($employee->id, $wfh->employee_id);
        $this->assertNull($wfh->company_id);
        $this->assertSame('draft', $wfh->status);

        $this->get(route('work-from-home.requests.edit', $wfh))
            ->assertOk()
            ->assertDontSee('Target Spoof Co');

        $this->put(route('work-from-home.requests.update', $wfh), [
            'employee_id' => $peer->id,
            'company_id' => $spoofCompany->id,
            'status' => 'approved',
            'specific_dates' => ['2026-08-19'],
            'description' => 'Null work info WFH updated',
        ])->assertRedirect();

        $wfh->refresh();
        $this->assertSame($employee->id, $wfh->employee_id);
        $this->assertNull($wfh->company_id);
        $this->assertSame('draft', $wfh->status);

        // Loan store + edit + update + compute + submit spoofing (including invalid action='approved')
        $this->post(route('loans.store'), [
            'employee_id' => $peer->id,
            'company_id' => $spoofCompany->id,
            'request_date' => '2026-08-10',
            'loan_amount' => 5000,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-09-01',
            'notes' => 'Null work info loan',
            'action' => 'approved',
            'status' => 'approved',
        ])->assertRedirect();

        $loan = EmployeeLoan::where('notes', 'Null work info loan')->firstOrFail();
        $this->assertSame($employee->id, $loan->employee_id);
        $this->assertNull($loan->company_id);
        $this->assertSame('draft', $loan->status);

        $this->get(route('loans.edit', $loan))
            ->assertOk()
            ->assertDontSee('Target Spoof Co');

        $this->put(route('loans.update', $loan), [
            'employee_id' => $peer->id,
            'company_id' => $spoofCompany->id,
            'request_date' => '2026-08-10',
            'loan_amount' => 6000,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-09-01',
            'notes' => 'Null work info loan updated',
            'action' => 'approved',
            'status' => 'approved',
        ])->assertRedirect();

        $loan->refresh();
        $this->assertSame($employee->id, $loan->employee_id);
        $this->assertNull($loan->company_id);
        $this->assertSame('draft', $loan->status);

        $this->post(route('loans.compute-installments', $loan))->assertRedirect();
        $this->assertSame(2, $loan->installments()->count());

        // Reimbursement store spoofing
        $this->post(route('payroll.reimbursements.store'), [
            'employee_id' => $peer->id,
            'company_id' => $spoofCompany->id,
            'status' => 'paid',
            'title' => 'Null work info claim',
            'category' => 'Travel',
            'expense_date' => '2026-08-05',
            'amount' => 250,
        ])->assertRedirect();

        $claim = PayrollReimbursement::where('title', 'Null work info claim')->firstOrFail();
        $this->assertSame($employee->id, $claim->employee_id);
        $this->assertNull($claim->company_id);
        $this->assertSame('submitted', $claim->status);
    }

    public function test_query_string_employee_id_and_search_tampering_never_leaks_peer_records(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 10, 9, 0, 0, 'Asia/Kolkata'));
        Storage::fake('local');

        $company = Company::create(['name' => 'Primary Co', 'is_active' => true]);
        $department = Department::create(['name' => 'Engineering', 'is_active' => true]);
        $jobPosition = JobPosition::create(['department_id' => $department->id, 'name' => 'Engineer', 'is_active' => true]);

        $employeeUser = User::factory()->create(['access_level' => 'employee', 'module_permissions' => []]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Own',
            'last_name' => 'Employee',
            'email' => 'own.query@conceptglobal.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'department_id' => $department->id,
            'job_position_id' => $jobPosition->id,
            'is_active' => true,
        ]);

        $peerUser = User::factory()->create(['access_level' => 'employee', 'module_permissions' => []]);
        $peer = Employee::create([
            'user_id' => $peerUser->id,
            'first_name' => 'SecretPeer',
            'last_name' => 'HiddenName',
            'email' => 'peer.query@conceptglobal.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $peer->id,
            'company_id' => $company->id,
            'department_id' => $department->id,
            'job_position_id' => $jobPosition->id,
            'is_active' => true,
        ]);

        AttendanceRecord::create([
            'employee_id' => $peer->id,
            'attendance_date' => '2026-08-05',
            'check_in_at' => Carbon::create(2026, 8, 5, 9, 30, 0, 'Asia/Kolkata'),
            'work_mode' => 'office',
            'status' => 'open',
        ]);

        $casualLeave = LeaveType::firstOrCreate(
            ['name' => 'Casual Leave'],
            ['approval' => 'By Employee Manager', 'color' => '#6f5b9a', 'is_paid' => true, 'default_days' => 12]
        );
        $wfhLeave = LeaveType::firstOrCreate(
            ['code' => LeaveType::WORK_FROM_HOME_CODE],
            ['name' => 'Work From Home', 'approval' => 'By Employee Manager', 'color' => '#0ea5e9', 'is_paid' => true, 'default_days' => 48]
        );

        LeaveRequest::create([
            'employee_id' => $peer->id,
            'leave_type_id' => $casualLeave->id,
            'company_id' => $company->id,
            'from_date' => '2026-08-03',
            'to_date' => '2026-08-03',
            'duration_days' => 1,
            'duration_hours' => 8,
            'remaining_legal_leaves' => 11,
            'description' => 'Peer secret leave description',
            'status' => 'approved',
        ]);
        LeaveRequest::create([
            'employee_id' => $peer->id,
            'leave_type_id' => $wfhLeave->id,
            'company_id' => $company->id,
            'from_date' => '2026-08-04',
            'to_date' => '2026-08-04',
            'requested_dates' => ['2026-08-04'],
            'duration_days' => 1,
            'duration_hours' => 8,
            'remaining_legal_leaves' => 0,
            'description' => 'Peer secret WFH description',
            'status' => 'approved',
            'wfh_tier' => 'intimation',
        ]);
        EmployeeLoan::create([
            'loan_number' => 'LO/9991',
            'employee_id' => $peer->id,
            'company_id' => $company->id,
            'request_date' => '2026-08-01',
            'loan_amount' => 7500,
            'number_of_installments' => 1,
            'payment_start_date' => '2026-09-01',
            'currency_code' => 'INR',
            'status' => 'approved',
            'total_amount' => 7500,
            'total_paid_amount' => 0,
            'balance_amount' => 7500,
        ]);
        PayrollReimbursement::create([
            'reimbursement_number' => 'RMB/9991',
            'employee_id' => $peer->id,
            'company_id' => $company->id,
            'title' => 'Peer secret claim',
            'category' => 'Medical',
            'expense_date' => '2026-08-02',
            'amount' => 3200,
            'currency_code' => 'INR',
            'status' => 'submitted',
        ]);
        PayrollDeduction::create([
            'employee_id' => $peer->id,
            'company_id' => $company->id,
            'deduction_date' => '2026-08-05',
            'billing_month' => '2026-08',
            'source_type' => 'manual',
            'salary_debit_days' => 2,
            'daily_rate' => 2500,
            'amount' => 5000,
            'currency_code' => 'INR',
            'status' => 'pending',
            'reason' => 'Peer secret deduction reason',
        ]);
        $project = Project::create(['company_id' => $company->id, 'name' => 'SecretProj', 'code' => 'SEC', 'status' => 'active']);
        Timesheet::create([
            'company_id' => $company->id,
            'employee_id' => $peer->id,
            'department_id' => $department->id,
            'project_id' => $project->id,
            'date' => '2026-08-06',
            'hours_spent' => 6.0,
            'description' => 'Peer secret desktop log',
            'status' => 'submitted',
            'source' => 'desktop',
            'desktop_uuid' => (string) Str::uuid(),
        ]);
        $batch = PayrollPayslipBatch::create([
            'name' => 'Aug 2026',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'state' => 'done',
        ]);
        PayrollPayslip::create([
            'payroll_payslip_batch_id' => $batch->id,
            'employee_id' => $peer->id,
            'reference' => 'SLIP-PEER-TAMPER',
            'name' => 'Peer Slip',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'status' => 'approved',
        ]);

        $this->actingAs($employeeUser);

        $this->get(route('attendance.records', ['employee_id' => $peer->id, 'search' => 'SecretPeer']))
            ->assertOk()
            ->assertDontSee('SecretPeer')
            ->assertDontSee('HiddenName');

        $this->get(route('leaves.my', ['employee_id' => $peer->id]))
            ->assertOk()
            ->assertDontSee('SecretPeer')
            ->assertDontSee('Peer secret leave description');

        $this->get(route('leaves.requests', ['employee_id' => $peer->id]))
            ->assertOk()
            ->assertDontSee('SecretPeer')
            ->assertDontSee('Peer secret leave description');

        $this->get(route('leaves.requests.create', ['employee_id' => $peer->id]))
            ->assertOk()
            ->assertDontSee('SecretPeer');

        $this->get(route('work-from-home.my-requests', ['employee_id' => $peer->id]))
            ->assertOk()
            ->assertDontSee('SecretPeer')
            ->assertDontSee('Peer secret WFH description');

        $this->get(route('work-from-home.requests', ['employee_id' => $peer->id]))
            ->assertOk()
            ->assertDontSee('SecretPeer')
            ->assertDontSee('Peer secret WFH description');

        $this->get(route('work-from-home.requests.create', ['employee_id' => $peer->id]))
            ->assertOk()
            ->assertDontSee('SecretPeer');

        $this->get(route('loans.index', ['employee_id' => $peer->id]))
            ->assertOk()
            ->assertDontSee('LO/9991')
            ->assertDontSee('SecretPeer');

        $this->get(route('payroll.loans.index', ['employee_id' => $peer->id]))
            ->assertOk()
            ->assertDontSee('LO/9991')
            ->assertDontSee('SecretPeer');

        $this->get(route('payroll.reimbursements.index', ['employee_id' => $peer->id]))
            ->assertOk()
            ->assertDontSee('RMB/9991')
            ->assertDontSee('Peer secret claim')
            ->assertDontSee('SecretPeer');

        $this->get(route('payroll.deductions.index', ['employee_id' => $peer->id]))
            ->assertOk()
            ->assertDontSee('Peer secret deduction reason')
            ->assertDontSee('5,000.00')
            ->assertDontSee('SecretPeer');

        $this->get(route('employee.timesheets.index', ['employee_id' => $peer->id]))
            ->assertOk()
            ->assertDontSee('Peer secret desktop log');

        $this->get(route('employee.payslips.index', ['employee_id' => $peer->id]))
            ->assertOk()
            ->assertDontSee('SLIP-PEER-TAMPER');
    }

    public function test_download_bounds_and_direct_private_storage_access_are_blocked(): void
    {
        Storage::fake('local');

        $employeeUser = User::factory()->create(['access_level' => 'employee', 'module_permissions' => []]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Doc',
            'last_name' => 'Owner',
            'email' => 'doc.owner@conceptglobal.test',
            'is_active' => true,
        ]);

        $peerUser = User::factory()->create(['access_level' => 'employee', 'module_permissions' => []]);
        $peer = Employee::create([
            'user_id' => $peerUser->id,
            'first_name' => 'Doc',
            'last_name' => 'Peer',
            'email' => 'doc.peer@conceptglobal.test',
            'cv_file_path' => 'employees/peer/cv/peer-cv.pdf',
            'related_document_paths' => [[
                'type' => 'Passport',
                'name' => 'passport.pdf',
                'path' => 'employees/peer/related-documents/passport.pdf',
            ]],
            'is_active' => true,
        ]);
        Storage::disk('local')->put('employees/peer/cv/peer-cv.pdf', 'peer-cv-bytes');
        Storage::disk('local')->put('employees/peer/related-documents/passport.pdf', 'peer-doc-bytes');

        $ownPath = 'reimbursements/own/receipt.pdf';
        Storage::disk('local')->put($ownPath, 'own-receipt');
        $ownReimbursement = PayrollReimbursement::create([
            'reimbursement_number' => 'RMB/0501',
            'employee_id' => $employee->id,
            'title' => 'Own receipt',
            'category' => 'Travel',
            'expense_date' => '2026-08-01',
            'amount' => 100,
            'currency_code' => 'INR',
            'document_path' => $ownPath,
            'document_name' => 'receipt.pdf',
            'attachments' => [['name' => 'receipt.pdf', 'path' => $ownPath, 'mime' => 'application/pdf', 'size' => 11]],
            'status' => 'submitted',
        ]);

        $this->actingAs($employeeUser);

        // Missing own CV & out-of-bounds document index
        $this->get(route('employee.cv.download'))->assertNotFound();
        $this->get(route('employee.documents.download', 99))->assertNotFound();
        $this->get('/employee/documents/-1/download')->assertNotFound();

        // Out-of-bounds / invalid attachment index on own reimbursement
        $this->get(route('payroll.reimbursements.download', ['reimbursement' => $ownReimbursement, 'attachment' => 99]))->assertNotFound();
        $this->get(route('payroll.reimbursements.download', ['reimbursement' => $ownReimbursement, 'attachment' => 'bad']))->assertNotFound();

        // Peer CV & document admin routes
        $this->get(route('employees.cv.download', $peer))->assertForbidden();
        $this->get(route('employees.documents.download', [$peer, 0]))->assertForbidden();

        // Unsigned direct local storage URL cannot expose private files
        $storageResponse = $this->get('/storage/employees/peer/cv/peer-cv.pdf');
        $this->assertContains($storageResponse->getStatusCode(), [403, 404]);

        // Unrelated peer attendance regularization cannot be viewed or acted on
        $peerReg = AttendanceRegularizationRequest::create([
            'employee_id' => $peer->id,
            'category' => 'Missed Check-in',
            'reason' => 'Peer private',
            'from_at' => '2026-08-05 09:30:00',
            'to_at' => '2026-08-05 18:30:00',
            'status' => 'requested',
        ]);
        $this->get(route('attendance.regularization.show', $peerReg))->assertForbidden();
        $this->patch(route('attendance.regularization.approve', $peerReg))->assertForbidden();
        $this->patch(route('attendance.regularization.reject', $peerReg))->assertForbidden();

        // Non-super-admin WFH reporting manager without wfh.approve/wfh.team.view cannot view peer WFH
        $employee->workInformation()->create(['is_active' => true]);
        $peer->workInformation()->create(['reporting_manager_id' => $employee->id, 'is_active' => true]);
        $wfhType = LeaveType::firstOrCreate(
            ['code' => LeaveType::WORK_FROM_HOME_CODE],
            ['name' => 'Work From Home', 'approval' => 'By Employee Manager', 'color' => '#0ea5e9', 'is_paid' => true, 'default_days' => 48]
        );
        $reportWfh = LeaveRequest::create([
            'employee_id' => $peer->id,
            'leave_type_id' => $wfhType->id,
            'from_date' => '2026-08-28',
            'to_date' => '2026-08-28',
            'requested_dates' => ['2026-08-28'],
            'duration_days' => 1,
            'duration_hours' => 8,
            'remaining_legal_leaves' => 0,
            'status' => 'to_approve',
            'wfh_tier' => 'sr_manager_approval',
            'description' => 'Direct report WFH',
        ]);
        $this->get(route('work-from-home.requests.show', $reportWfh))->assertForbidden();
        $this->patch(route('work-from-home.approvals.approve', $reportWfh))->assertForbidden();

        // Uploaded disallowed extensions in profile update are rejected
        $this->put(route('employee.profile.update'), [
            'first_name' => 'Doc',
            'cv_file' => UploadedFile::fake()->create('exploit.php', 10, 'text/x-php'),
        ])->assertSessionHasErrors('cv_file');

        $this->put(route('employee.profile.update'), [
            'first_name' => 'Doc',
            'related_documents' => [UploadedFile::fake()->create('payload.html', 10, 'text/html')],
        ])->assertSessionHasErrors('related_documents.0');
    }

    public function test_hrms_create_employee_cli_boundary_and_guard_edge_cases(): void
    {
        // Whitespace trimming on email, names, badge ID
        $this->artisan('hrms:create-employee', [
            '--first-name' => '  Priya  ',
            '--last-name' => '  Sharma  ',
            '--email' => '  Priya.Sharma@Example.TEST  ',
            '--badge-id' => '  EMP-888  ',
        ])->assertSuccessful();

        $this->assertDatabaseHas('users', [
            'email' => 'priya.sharma@example.test',
            'name' => 'Priya Sharma',
            'access_level' => 'employee',
        ]);
        $this->assertDatabaseHas('employees', [
            'email' => 'priya.sharma@example.test',
            'badge_id' => 'EMP-888',
            'first_name' => 'Priya',
            'last_name' => 'Sharma',
        ]);

        // Whitespace-only first name fails cleanly
        $this->artisan('hrms:create-employee', [
            '--first-name' => '   ',
            '--email' => 'blank.name@example.test',
        ])->assertFailed();
        $this->assertDatabaseMissing('users', ['email' => 'blank.name@example.test']);

        // Empty company / department / job-position strings fail cleanly
        $this->artisan('hrms:create-employee', [
            '--first-name' => 'EmptyOrg',
            '--email' => 'empty.co@example.test',
            '--company' => '   ',
        ])->assertFailed();
        $this->artisan('hrms:create-employee', [
            '--first-name' => 'EmptyOrg',
            '--email' => 'empty.dept@example.test',
            '--department' => '',
        ])->assertFailed();
        $this->artisan('hrms:create-employee', [
            '--first-name' => 'EmptyOrg',
            '--email' => 'empty.pos@example.test',
            '--job-position' => '  ',
        ])->assertFailed();

        // Refuses when matching existing employee is linked to a super_admin user with a different user email
        $superAdmin = User::factory()->create([
            'email' => 'boss.admin@example.test',
            'access_level' => 'super_admin',
            'module_permissions' => [],
        ]);
        Employee::create([
            'user_id' => $superAdmin->id,
            'first_name' => 'Boss',
            'email' => 'boss.employee@example.test',
            'is_active' => true,
        ]);

        $this->artisan('hrms:create-employee', [
            '--email' => 'boss.employee@example.test',
            '--password' => 'ResetAttempt123!',
            '--reset-password' => true,
        ])->assertFailed();

        // Refuses when matching existing employee is linked to a different existing user account
        $otherUser = User::factory()->create([
            'email' => 'other.user@example.test',
            'access_level' => 'employee',
            'module_permissions' => [],
        ]);
        User::factory()->create([
            'email' => 'conflict@example.test',
            'access_level' => 'employee',
            'module_permissions' => [],
        ]);
        Employee::create([
            'user_id' => $otherUser->id,
            'first_name' => 'Conflict',
            'email' => 'conflict@example.test',
            'is_active' => true,
        ]);

        $this->artisan('hrms:create-employee', [
            '--email' => 'conflict@example.test',
            '--reset-password' => true,
        ])->assertFailed();

        // Refuses unsupported access_level (e.g. 'manager') even with --reset-password
        User::factory()->create([
            'email' => 'manager.role@example.test',
            'access_level' => 'manager',
            'module_permissions' => [],
        ]);
        $this->artisan('hrms:create-employee', [
            '--first-name' => 'Mgr',
            '--email' => 'manager.role@example.test',
            '--password' => 'ResetAttempt123!',
            '--reset-password' => true,
        ])->assertFailed();

        // Production min:12 validation during --reset-password does not revoke token or overwrite password
        $prodTarget = User::factory()->create([
            'email' => 'prod.reset@example.test',
            'password' => Hash::make('InitialProdPass123!'),
            'access_level' => 'employee',
            'module_permissions' => [],
            'desktop_api_token_hash' => hash('sha256', 'keep-token'),
        ]);
        Employee::create([
            'user_id' => $prodTarget->id,
            'first_name' => 'Prod',
            'email' => 'prod.reset@example.test',
            'is_active' => true,
        ]);

        $originalEnv = app()->environment();
        app()->detectEnvironment(fn (): string => 'production');
        try {
            $this->artisan('hrms:create-employee', [
                '--email' => 'prod.reset@example.test',
                '--password' => 'TooShort11!',
                '--reset-password' => true,
            ])->assertFailed();
        } finally {
            app()->detectEnvironment(fn (): string => $originalEnv);
        }

        $prodTarget->refresh();
        $this->assertTrue(Hash::check('InitialProdPass123!', $prodTarget->password));
        $this->assertNotNull($prodTarget->desktop_api_token_hash);
    }
}
