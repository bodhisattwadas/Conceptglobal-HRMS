<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\AttendanceRecord;
use App\Models\AttendanceRegularizationRequest;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeBankDetail;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanInstallment;
use App\Models\EmployeeWorkInformation;
use App\Models\JobPosition;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
use App\Models\LoanSetting;
use App\Models\PayrollContract;
use App\Models\PayrollContributionRegister;
use App\Models\PayrollDeduction;
use App\Models\PayrollPayslip;
use App\Models\PayrollPayslipBatch;
use App\Models\PayrollReimbursement;
use App\Models\PayrollSalaryRule;
use App\Models\PayrollSalaryStructure;
use App\Models\PayrollSetting;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\Timesheet;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmployeePortalConfidentialityTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_general_employee_pov_positive_flows_across_portal_and_self_service_modules(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 10, 9, 30, 0, 'Asia/Kolkata'));
        Storage::fake('local');
        Storage::fake('public');

        $fixture = $this->seedFixture();
        $employeeUser = $fixture['employeeUser'];
        $employee = $fixture['employee'];
        $peer = $fixture['peer'];

        $this->actingAs($employeeUser);

        // 1. Dashboard redirect & employee-scoped summary
        $this->get('/')->assertRedirect(route('employee.dashboard'));

        $dashboard = $this->get(route('employee.dashboard'))->assertOk();
        $dashboard
            ->assertSee($employee->full_name)
            ->assertSee('EMP-0101')
            ->assertSee('Concept Global Primary')
            ->assertSee('Engineering')
            ->assertSee('Software Engineer')
            ->assertSee($fixture['manager']->full_name)
            ->assertSee('Kochi HQ')
            ->assertSee('09:30 - 18:30')
            ->assertSee('Alpha Portal')
            ->assertSee('My Dashboard')
            ->assertSee('My Timesheets')
            ->assertSee('My Payslips')
            ->assertSee('Work From Home')
            ->assertSee('Edit Profile')
            ->assertDontSee(route('organization.index'), false)
            ->assertDontSee(route('employees.index'), false)
            ->assertDontSee(route('hr-admin.departments.index'), false)
            ->assertDontSee($peer->full_name);

        // 2. Profile edit (read-only work info) & update allowed personal fields + CV/doc downloads
        $this->get(route('employee.profile.edit'))
            ->assertOk()
            ->assertSee('Work Information (Read-Only)')
            ->assertSee('EMP-0101')
            ->assertSee('Engineering')
            ->assertSee('Software Engineer')
            ->assertSee($fixture['manager']->full_name)
            ->assertSee('Kochi HQ')
            ->assertSee('09:30 - 18:30')
            ->assertSee('emp.one@conceptglobal.test');

        $this->put(route('employee.profile.update'), [
            'first_name' => 'Asha',
            'last_name' => 'Menon',
            'phone' => '9876543210',
            'gender' => 'female',
            'date_of_birth' => '1995-04-12',
            'marital_status' => 'married',
            'qualification' => 'B.Tech CS',
            'emergency_contact_name' => 'Vikram Menon',
            'emergency_contact' => '9876500000',
            'emergency_contact_relation' => 'Spouse',
            'address' => '12 MG Road',
            'country' => 'India',
            'state' => 'Kerala',
            'city' => 'Kochi',
            'zip' => '682016',
            'cv_file' => UploadedFile::fake()->create('asha-cv.pdf', 120, 'application/pdf'),
            'related_document_types' => ['PAN Card'],
            'related_documents' => [
                UploadedFile::fake()->create('asha-pan.pdf', 80, 'application/pdf'),
            ],
        ])->assertRedirect(route('employee.dashboard'));

        $employee->refresh();
        $this->assertSame('married', $employee->marital_status);
        $this->assertSame('B.Tech CS', $employee->qualification);
        $this->assertSame('Vikram Menon', $employee->emergency_contact_name);
        $this->assertSame('9876500000', $employee->emergency_contact);
        $this->assertSame('Spouse', $employee->emergency_contact_relation);

        $this->get(route('employee.cv.download'))->assertOk();
        $this->get(route('employee.documents.download', 0))->assertOk();

        // 3. Employee timesheets: own desktop-synced ok, own manual 404, peer desktop/manual 403
        $this->get(route('employee.timesheets.index'))
            ->assertOk()
            ->assertSee('Desktop work log')
            ->assertDontSee('Own manual log')
            ->assertDontSee('Peer desktop log')
            ->assertDontSee($peer->full_name);

        $this->get(route('employee.timesheets.show', $fixture['ownDesktopTimesheet']))
            ->assertOk()
            ->assertSee('Desktop work log');
        $this->get(route('employee.timesheets.show', $fixture['ownManualTimesheet']))
            ->assertNotFound();
        $this->get(route('employee.timesheets.show', $fixture['peerDesktopTimesheet']))
            ->assertForbidden();
        $this->get(route('employee.timesheets.show', $fixture['peerManualTimesheet']))
            ->assertForbidden();

        // 4. Employee payslips: approved/done ok, draft/computed 403
        $this->get(route('employee.payslips.index'))
            ->assertOk()
            ->assertSee($fixture['ownApprovedSlip']->reference)
            ->assertSee($fixture['ownDoneSlip']->reference)
            ->assertDontSee($fixture['ownDraftSlip']->reference)
            ->assertDontSee($fixture['ownComputedSlip']->reference)
            ->assertDontSee($fixture['peerApprovedSlip']->reference);

        $approvedPdf = $this->get(route('employee.payslips.download', $fixture['ownApprovedSlip']))->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $approvedPdf->headers->get('content-type'));

        $donePdf = $this->get(route('employee.payslips.download', $fixture['ownDoneSlip']))->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $donePdf->headers->get('content-type'));

        $this->get(route('employee.payslips.download', $fixture['ownDraftSlip']))->assertForbidden();
        $this->get(route('employee.payslips.download', $fixture['ownComputedSlip']))->assertForbidden();

        // 5. Attendance check/toggle, own records (no search box), own regularization (no Approve/Reject buttons)
        $this->get(route('attendance.check'))->assertOk();
        $this->post(route('attendance.toggle'))->assertRedirect();
        $this->post(route('attendance.toggle'))->assertRedirect();

        $this->get(route('attendance.records'))
            ->assertOk()
            ->assertSee($employee->full_name)
            ->assertDontSee('Search employee...')
            ->assertDontSee($peer->full_name);

        $this->get(route('attendance.regularization.show', $fixture['ownRegularization']))
            ->assertOk()
            ->assertSee($employee->full_name)
            ->assertDontSee(route('attendance.regularization.approve', $fixture['ownRegularization']), false)
            ->assertDontSee(route('attendance.regularization.reject', $fixture['ownRegularization']), false);

        // 6. Leaves: my balance, scoped requests, create, store, show without approver IPs
        $this->get(route('leaves.my'))
            ->assertOk()
            ->assertSee($employee->full_name)
            ->assertDontSee($peer->full_name);

        $this->get(route('leaves.requests'))
            ->assertOk()
            ->assertSee($fixture['ownApprovedLeave']->leaveType->name)
            ->assertDontSee($peer->full_name);

        $this->get(route('leaves.requests.create'))
            ->assertOk()
            ->assertSee('Concept Global Primary')
            ->assertDontSee('Secondary Holdings Ltd')
            ->assertDontSee($peer->full_name);

        $this->post(route('leaves.requests.store'), [
            'leave_type_id' => $fixture['casualLeaveType']->id,
            'from_date' => '2026-09-07',
            'to_date' => '2026-09-08',
            'description' => 'Family travel',
        ])->assertRedirect();

        $this->assertDatabaseHas('leave_requests', [
            'employee_id' => $employee->id,
            'company_id' => $fixture['companyA']->id,
            'description' => 'Family travel',
        ]);

        $this->get(route('leaves.requests.show', $fixture['ownApprovedLeave']))
            ->assertOk()
            ->assertDontSee('10.20.30.41')
            ->assertDontSee('10.20.30.42');

        // 7. WFH: my-requests, requests (own scoped), create, store draft/edit/update/submit/withdraw/markDraft/destroy, show without approver IPs
        $this->get(route('work-from-home.my-requests'))
            ->assertOk()
            ->assertSee('Apply for WFH')
            ->assertDontSee($peer->full_name);

        $this->get(route('work-from-home.requests'))
            ->assertOk()
            ->assertDontSee($peer->full_name);

        $this->get(route('work-from-home.requests.create'))
            ->assertOk()
            ->assertSee('Concept Global Primary')
            ->assertDontSee('Secondary Holdings Ltd')
            ->assertDontSee($peer->full_name);

        // Create draft WFH (3 days -> sr_manager_approval tier when submitted)
        $this->post(route('work-from-home.requests.store'), [
            'specific_dates' => ['2026-08-17', '2026-08-18', '2026-08-19'],
            'description' => 'Initial WFH plan',
            'submit_action' => 'draft',
        ])->assertRedirect();

        $wfhDraft = LeaveRequest::workFromHome()
            ->where('employee_id', $employee->id)
            ->where('description', 'Initial WFH plan')
            ->firstOrFail();

        $this->get(route('work-from-home.requests.edit', $wfhDraft))
            ->assertOk()
            ->assertSee('Concept Global Primary')
            ->assertDontSee('Secondary Holdings Ltd');

        $this->put(route('work-from-home.requests.update', $wfhDraft), [
            'specific_dates' => ['2026-08-17', '2026-08-18', '2026-08-19'],
            'description' => 'Updated WFH plan',
        ])->assertRedirect(route('work-from-home.requests.show', $wfhDraft));

        $this->post(route('work-from-home.requests.submit', $wfhDraft))->assertRedirect();
        $this->assertSame('to_approve', $wfhDraft->fresh()->status);

        $this->post(route('work-from-home.requests.withdraw', $wfhDraft))->assertRedirect();
        $this->assertSame('draft', $wfhDraft->fresh()->status);

        // Refused WFH approvals.draft is admin-only -> 403 for employee; employee edits/deletes drafts directly
        $wfhDraft->update(['status' => 'refused']);
        $this->patch(route('work-from-home.approvals.draft', $wfhDraft))->assertForbidden();
        $wfhDraft->update(['status' => 'draft']);

        $this->delete(route('work-from-home.requests.destroy', $wfhDraft))
            ->assertRedirect(route('work-from-home.my-requests'));
        $this->assertDatabaseMissing('leave_requests', ['id' => $wfhDraft->id]);

        $this->get(route('work-from-home.requests.show', $fixture['ownApprovedWfh']))
            ->assertOk()
            ->assertDontSee('10.20.30.43')
            ->assertDontSee('10.20.30.44');

        // 8. Reimbursements: index, create, store, show without approver IP, download
        $this->get(route('payroll.reimbursements.index'))
            ->assertOk()
            ->assertSee($fixture['ownApprovedReimbursement']->reimbursement_number)
            ->assertDontSee($fixture['peerReimbursement']->reimbursement_number)
            ->assertDontSee($peer->full_name);

        $this->get(route('payroll.reimbursements.create'))
            ->assertOk()
            ->assertDontSee($peer->full_name);

        $this->post(route('payroll.reimbursements.store'), [
            'title' => 'Broadband Bill',
            'category' => 'Internet',
            'expense_date' => '2026-08-05',
            'amount' => 1499.00,
            'description' => 'August fiber',
            'document' => UploadedFile::fake()->create('bill.pdf', 50, 'application/pdf'),
        ])->assertRedirect();

        $createdClaim = PayrollReimbursement::query()
            ->where('employee_id', $employee->id)
            ->where('title', 'Broadband Bill')
            ->firstOrFail();

        $this->get(route('payroll.reimbursements.show', $createdClaim))
            ->assertOk()
            ->assertSee('Broadband Bill');
        $this->get(route('payroll.reimbursements.download', $createdClaim))->assertOk();

        $this->get(route('payroll.reimbursements.show', $fixture['ownApprovedReimbursement']))
            ->assertOk()
            ->assertDontSee('10.20.30.45');

        // 9. Loans: index, create, store, edit, update, compute-installments, submit, show (no global count/IP), report.pdf (no IP), cancel
        $this->get(route('loans.index'))
            ->assertOk()
            ->assertSee($fixture['ownApprovedLoan']->loan_number)
            ->assertDontSee($fixture['peerLoan']->loan_number)
            ->assertDontSee($peer->full_name);
        $this->get(route('payroll.loans.index'))->assertOk();

        $this->get(route('loans.create'))
            ->assertOk()
            ->assertSee('Concept Global Primary')
            ->assertDontSee('Secondary Holdings Ltd')
            ->assertDontSee($peer->full_name);

        $this->post(route('loans.store'), [
            'request_date' => '2026-08-10',
            'loan_amount' => 6000,
            'number_of_installments' => 3,
            'payment_start_date' => '2026-09-01',
            'notes' => 'Laptop repair advance',
            'action' => 'draft',
        ])->assertRedirect();

        $ownLoan = EmployeeLoan::query()
            ->where('employee_id', $employee->id)
            ->where('notes', 'Laptop repair advance')
            ->firstOrFail();

        $this->get(route('loans.edit', $ownLoan))->assertOk();
        $this->put(route('loans.update', $ownLoan), [
            'request_date' => '2026-08-10',
            'loan_amount' => 9000,
            'number_of_installments' => 3,
            'payment_start_date' => '2026-09-01',
            'notes' => 'Updated advance',
            'action' => 'draft',
        ])->assertRedirect(route('loans.show', $ownLoan));

        $this->post(route('loans.compute-installments', $ownLoan))->assertRedirect();
        $this->assertSame(3, $ownLoan->installments()->count());

        $this->post(route('loans.submit', $ownLoan))->assertRedirect();
        $this->assertSame('submitted', $ownLoan->fresh()->status);

        $totalLoansInDb = EmployeeLoan::count();
        $this->get(route('loans.show', $fixture['ownApprovedLoan']))
            ->assertOk()
            ->assertSee($fixture['ownApprovedLoan']->loan_number)
            ->assertDontSee($fixture['ownApprovedLoan']->id.' / '.$totalLoansInDb)
            ->assertDontSee('10.20.30.46')
            ->assertDontSee('10.20.30.47');

        $loanPdfResponse = $this->get(route('loans.report.pdf', $fixture['ownApprovedLoan']))->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $loanPdfResponse->headers->get('content-type'));
        $extractedLoanPdfText = $this->extractPdfText($loanPdfResponse->getContent());
        $this->assertStringNotContainsString('10.20.30.46', $extractedLoanPdfText);
        $this->assertStringNotContainsString('10.20.30.47', $extractedLoanPdfText);
        $renderedLoanPdfHtml = view('loans.loan-report-pdf', [
            'loan' => $fixture['ownApprovedLoan']->fresh('employee.workInformation.department', 'employee.workInformation.jobPosition', 'department', 'jobPosition', 'company', 'installments'),
            'generatedAt' => now(),
            'isPayrollAdmin' => false,
        ])->render();
        $this->assertStringNotContainsString('10.20.30.46', $renderedLoanPdfHtml);
        $this->assertStringNotContainsString('10.20.30.47', $renderedLoanPdfHtml);

        $this->post(route('loans.cancel', $ownLoan))->assertRedirect();
        $this->assertSame('cancelled', $ownLoan->fresh()->status);

        // Non-draft/submitted loan mutation by employee returns 403
        $this->get(route('loans.edit', $fixture['ownApprovedLoan']))->assertForbidden();
        $this->put(route('loans.update', $fixture['ownApprovedLoan']), [
            'request_date' => '2026-08-10',
            'loan_amount' => 6000,
            'number_of_installments' => 3,
            'payment_start_date' => '2026-09-01',
        ])->assertForbidden();
        $this->post(route('loans.compute-installments', $fixture['ownApprovedLoan']))->assertForbidden();
        $this->post(route('loans.submit', $fixture['ownApprovedLoan']))->assertForbidden();
        $this->post(route('loans.cancel', $fixture['ownApprovedLoan']))->assertForbidden();

        // 10. Deductions: own deductions only
        $this->get(route('payroll.deductions.index'))
            ->assertOk()
            ->assertSee('Own late deduction')
            ->assertDontSee('Peer confidential deduction')
            ->assertDontSee($peer->full_name);

        // 11. Password change
        $this->get(route('account.password.edit'))->assertOk();
        $this->put(route('account.password.update'), [
            'current_password' => 'EmpPortal!2026',
            'password' => 'EmpPortal!2027',
            'password_confirmation' => 'EmpPortal!2027',
        ])->assertRedirect();
        $this->assertTrue(Hash::check('EmpPortal!2027', $employeeUser->fresh()->password));
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $employeeUser->id,
            'event' => 'password.changed',
        ]);

        // 12. Desktop API returns employee portal web_url
        $loginResponse = $this->postJson('/api/desktop/login', [
            'email' => $employeeUser->email,
            'password' => 'EmpPortal!2027',
        ])->assertOk();
        $token = (string) $loginResponse->json('token');

        $this->withToken($token)->getJson('/api/desktop/me')->assertOk();
        $this->withToken($token)->getJson('/api/desktop/bootstrap')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Alpha Portal']);

        $storeDesktop = $this->withToken($token)->postJson('/api/desktop/timesheets', [
            'desktop_uuid' => (string) Str::uuid(),
            'project_id' => $fixture['project']->id,
            'project_task_id' => $fixture['projectTask']->id,
            'date' => '2026-08-10',
            'hours_spent' => 1.5,
            'description' => 'API sync test',
            'status' => 'draft',
        ])->assertCreated();

        $createdTimesheetId = $storeDesktop->json('timesheet.id');
        $expectedWebUrl = route('employee.timesheets.show', $createdTimesheetId);
        $this->assertSame($expectedWebUrl, $storeDesktop->json('timesheet.web_url'));

        $this->withToken($token)->getJson('/api/desktop/timesheets')
            ->assertOk()
            ->assertJsonFragment(['web_url' => $expectedWebUrl]);

        $this->withToken($token)->deleteJson("/api/desktop/timesheets/{$createdTimesheetId}")->assertOk();
        $this->withToken($token)->postJson('/api/desktop/logout')->assertOk();
    }

    public function test_general_employee_receives_403_across_all_admin_only_routes(): void
    {
        $fixture = $this->seedFixture();
        $this->actingAs($fixture['employeeUser']);

        $company = $fixture['companyA'];
        $department = $fixture['department'];
        $jobPosition = $fixture['jobPosition'];
        $peer = $fixture['peer'];
        $device = $fixture['device'];
        $leaveType = $fixture['casualLeaveType'];
        $ownLeave = $fixture['ownApprovedLeave'];
        $peerWfh = $fixture['peerPendingWfh'];
        $ownApprovedWfh = $fixture['ownApprovedWfh'];
        $structure = $fixture['salaryStructure'];
        $rule = $fixture['salaryRule'];
        $batch = $fixture['payslipBatch'];
        $contract = $fixture['contract'];
        $slip = $fixture['ownApprovedSlip'];
        $reimbursement = $fixture['ownApprovedReimbursement'];
        $deduction = $fixture['ownDeduction'];
        $loan = $fixture['ownSubmittedLoan'];
        $installment = $fixture['ownLoanInstallment'];
        $project = $fixture['project'];
        $task = $fixture['projectTask'];
        $timesheet = $fixture['ownDesktopTimesheet'];

        $adminRoutes = [
            // Organization
            ['GET', route('organization.index')],
            ['POST', route('organization.companies.store'), ['name' => 'Rogue Co']],
            ['GET', route('organization.companies.edit', $company)],
            ['PUT', route('organization.companies.update', $company), ['name' => 'Rogue Co']],
            ['POST', route('organization.departments.store'), ['name' => 'Rogue Dept']],
            ['GET', route('organization.departments.edit', $department)],
            ['PUT', route('organization.departments.update', $department), ['name' => 'Rogue Dept']],
            ['DELETE', route('organization.departments.destroy', $department)],
            ['POST', route('organization.job-positions.store'), ['department_id' => $department->id, 'name' => 'Rogue Role']],
            ['GET', route('organization.job-positions.edit', $jobPosition)],
            ['PUT', route('organization.job-positions.update', $jobPosition), ['department_id' => $department->id, 'name' => 'Rogue Role']],
            ['DELETE', route('organization.job-positions.destroy', $jobPosition)],

            // HR Admin
            ['GET', route('hr-admin.departments.index')],
            ['GET', route('hr-admin.employees.index')],
            ['GET', route('hr-admin.announcements.create')],

            // Employees CRUD / docs / CV / timesheets / bulk
            ['GET', route('employees.index')],
            ['GET', route('employees.create')],
            ['POST', route('employees.store'), ['first_name' => 'X', 'email' => 'x@example.test']],
            ['GET', route('employees.show', $peer)],
            ['GET', route('employees.edit', $peer)],
            ['PUT', route('employees.update', $peer), ['first_name' => 'X']],
            ['DELETE', route('employees.destroy', $peer)],
            ['PATCH', route('employees.archive', $peer)],
            ['PATCH', route('employees.restore', $peer)],
            ['GET', route('employees.documents.create', $peer)],
            ['POST', route('employees.documents.store', $peer), ['document_number' => '1']],
            ['GET', route('employees.cv.download', $peer)],
            ['GET', route('employees.documents.download', [$peer, 0])],
            ['GET', route('employees.timesheets.index', $peer)],
            ['GET', route('employees.view', 'list')],
            ['POST', route('employees.bulk-action'), ['action' => 'archive', 'employee_ids' => [$peer->id]]],

            // Master Settings
            ['GET', route('settings.master.edit')],
            ['POST', route('settings.master.update'), []],

            // Attendance admin
            ['POST', route('attendance.records.store'), ['employee_id' => $peer->id, 'attendance_date' => '2026-08-10', 'check_in_at' => '09:30']],
            ['GET', route('attendance.device.show', $device)],
            ['GET', route('attendance.reporting')],

            // Leave admin
            ['GET', route('leaves.types')],
            ['GET', route('leaves.types.create')],
            ['POST', route('leaves.types.store'), ['name' => 'Special', 'approval' => 'HR', 'color' => '#000', 'default_days' => 5]],
            ['GET', route('leaves.types.edit', $leaveType)],
            ['PUT', route('leaves.types.update', $leaveType), ['name' => 'Special', 'approval' => 'HR', 'color' => '#000', 'default_days' => 5]],
            ['DELETE', route('leaves.types.destroy', $leaveType)],
            ['GET', route('leaves.approvals')],
            ['GET', route('leaves.reporting')],
            ['PATCH', route('leaves.approvals.approve', $ownLeave)],
            ['PATCH', route('leaves.approvals.refuse', $ownLeave)],
            ['PATCH', route('leaves.approvals.draft', $ownLeave)],
            ['GET', route('leaves.settings')],
            ['POST', route('leaves.settings.update'), ['annual_leave_days' => 12, 'leave_reminder_days_before' => 2]],

            // WFH admin
            ['GET', route('work-from-home.approvals')],
            ['GET', route('work-from-home.reporting')],
            ['GET', route('work-from-home.reporting.export')],
            ['POST', route('work-from-home.excess-absence'), ['employee_id' => $peer->id, 'absence_date' => '2026-08-10']],
            ['POST', route('work-from-home.requests.cancel', $ownApprovedWfh), ['reason' => 'No']],
            ['PATCH', route('work-from-home.approvals.approve', $peerWfh)],
            ['PATCH', route('work-from-home.approvals.refuse', $peerWfh)],

            // Payroll admin
            ['GET', route('payroll.contracts.index')],
            ['GET', route('payroll.contracts.create')],
            ['POST', route('payroll.contracts.store'), []],
            ['GET', route('payroll.contracts.show', $contract)],
            ['GET', route('payroll.structures.index')],
            ['GET', route('payroll.structures.create')],
            ['POST', route('payroll.structures.store'), []],
            ['GET', route('payroll.structures.edit', $structure)],
            ['PUT', route('payroll.structures.update', $structure), []],
            ['GET', route('payroll.rules.index')],
            ['GET', route('payroll.rules.create')],
            ['POST', route('payroll.rules.store'), []],
            ['GET', route('payroll.rules.show', $rule)],
            ['GET', route('payroll.rules.edit', $rule)],
            ['PUT', route('payroll.rules.update', $rule), []],
            ['GET', route('payroll.batches.index')],
            ['GET', route('payroll.batches.create')],
            ['POST', route('payroll.batches.store'), []],
            ['GET', route('payroll.batches.show', $batch)],
            ['POST', route('payroll.batches.compute', $batch)],
            ['POST', route('payroll.batches.approve', $batch)],
            ['POST', route('payroll.batches.close', $batch)],
            ['GET', route('payroll.payslips.download', $slip)],
            ['GET', route('payroll.registers.index')],
            ['POST', route('payroll.registers.store'), []],
            ['GET', route('payroll.settings.edit')],
            ['POST', route('payroll.settings.update'), []],
            ['POST', route('payroll.reimbursements.mark-paid', $reimbursement)],
            ['POST', route('payroll.deductions.store'), []],
            ['POST', route('payroll.deductions.waive', $deduction)],

            // Loans admin
            ['GET', route('loans.repayments.index')],
            ['GET', route('loans.reporting')],
            ['GET', route('loans.reporting.pdf')],
            ['GET', route('loans.configuration.edit')],
            ['POST', route('loans.configuration.update'), []],
            ['POST', route('loans.bulk-delete'), ['loan_ids' => [$loan->id]]],
            ['POST', route('loans.approve', $loan), ['treasury_account' => 'A', 'loan_account' => 'B', 'journal' => 'C']],
            ['POST', route('loans.refuse', $loan)],
            ['POST', route('loans.installments.repayments.store', $installment), ['amount' => 100, 'paid_date' => '2026-08-10']],

            // Timesheet & ProjectTask admin
            ['GET', route('timesheets.index')],
            ['GET', route('timesheets.export.csv')],
            ['GET', route('timesheets.reports.employee')],
            ['GET', route('timesheets.reports.project')],
            ['GET', route('timesheets.reports.task')],
            ['GET', route('timesheets.settings.edit')],
            ['POST', route('timesheets.settings.update'), []],
            ['POST', route('timesheets.projects.store'), ['name' => 'Rogue Project']],
            ['POST', route('timesheets.projects.assignments.update', $project), []],
            ['GET', route('timesheets.show', $timesheet)],
            ['GET', route('timesheets.edit', $timesheet)],
            ['PUT', route('timesheets.update', $timesheet), []],
            ['DELETE', route('timesheets.destroy', $timesheet)],
            ['POST', route('timesheets.submit', $timesheet)],
            ['POST', route('timesheets.approve', $timesheet)],
            ['POST', route('timesheets.reject', $timesheet)],
            ['GET', route('projects.tasks.show', $task)],
        ];

        foreach ($adminRoutes as $entry) {
            $method = $entry[0];
            $url = $entry[1];
            $payload = $entry[2] ?? [];

            $response = $this->call($method, $url, $payload);
            $this->assertSame(
                403,
                $response->getStatusCode(),
                "Expected 403 for {$method} {$url}, got {$response->getStatusCode()}"
            );
        }
    }

    public function test_cross_employee_idor_attempts_return_403(): void
    {
        Storage::fake('local');
        $fixture = $this->seedFixture();
        $this->actingAs($fixture['employeeUser']);

        // Payslip IDOR
        $this->get(route('employee.payslips.download', $fixture['peerApprovedSlip']))->assertForbidden();

        // Timesheet IDOR (403 before 404 on both desktop and manual)
        $this->get(route('employee.timesheets.show', $fixture['peerDesktopTimesheet']))->assertForbidden();
        $this->get(route('employee.timesheets.show', $fixture['peerManualTimesheet']))->assertForbidden();

        // Leave IDOR
        $this->get(route('leaves.requests.show', $fixture['peerLeave']))->assertForbidden();

        // WFH IDOR
        $peerDraftWfh = $fixture['peerDraftWfh'];
        $this->get(route('work-from-home.requests.show', $peerDraftWfh))->assertForbidden();
        $this->get(route('work-from-home.requests.edit', $peerDraftWfh))->assertForbidden();
        $this->put(route('work-from-home.requests.update', $peerDraftWfh), [
            'specific_dates' => ['2026-08-24'],
            'description' => 'Tamper',
        ])->assertForbidden();
        $this->post(route('work-from-home.requests.submit', $peerDraftWfh))->assertForbidden();
        $this->post(route('work-from-home.requests.withdraw', $fixture['peerPendingWfh']))->assertForbidden();
        $this->patch(route('work-from-home.approvals.draft', $peerDraftWfh))->assertForbidden();
        $this->delete(route('work-from-home.requests.destroy', $peerDraftWfh))->assertForbidden();

        // Loan & Loan PDF IDOR
        $peerDraftLoan = $fixture['peerDraftLoan'];
        $this->get(route('loans.show', $fixture['peerLoan']))->assertForbidden();
        $this->get(route('loans.report.pdf', $fixture['peerLoan']))->assertForbidden();
        $this->get(route('loans.edit', $peerDraftLoan))->assertForbidden();
        $this->put(route('loans.update', $peerDraftLoan), [
            'request_date' => '2026-08-10',
            'loan_amount' => 5000,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-09-01',
        ])->assertForbidden();
        $this->post(route('loans.compute-installments', $peerDraftLoan))->assertForbidden();
        $this->post(route('loans.submit', $peerDraftLoan))->assertForbidden();
        $this->post(route('loans.cancel', $peerDraftLoan))->assertForbidden();

        // Reimbursement & attachment IDOR
        $this->get(route('payroll.reimbursements.show', $fixture['peerReimbursement']))->assertForbidden();
        $this->get(route('payroll.reimbursements.download', $fixture['peerReimbursement']))->assertForbidden();

        // Attendance regularization IDOR
        $this->get(route('attendance.regularization.show', $fixture['peerRegularization']))->assertForbidden();
        $this->patch(route('attendance.regularization.approve', $fixture['peerRegularization']))->assertForbidden();
        $this->patch(route('attendance.regularization.reject', $fixture['peerRegularization']))->assertForbidden();
    }

    public function test_employee_id_and_company_id_spoofing_are_overridden_server_side_including_null_company(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 10, 9, 0, 0, 'Asia/Kolkata'));
        $fixture = $this->seedFixture();

        $employeeUser = $fixture['employeeUser'];
        $employee = $fixture['employee'];
        $peer = $fixture['peer'];
        $companyA = $fixture['companyA'];
        $companyB = $fixture['companyB'];

        // Case A: Employee has companyA -> spoofing peer->id & companyB->id forces employee->id & companyA->id
        $this->actingAs($employeeUser);

        $this->post(route('leaves.requests.store'), [
            'employee_id' => $peer->id,
            'company_id' => $companyB->id,
            'leave_type_id' => $fixture['casualLeaveType']->id,
            'from_date' => '2026-09-14',
            'to_date' => '2026-09-14',
            'description' => 'Spoof check leave',
        ])->assertRedirect();

        $this->assertDatabaseHas('leave_requests', [
            'description' => 'Spoof check leave',
            'employee_id' => $employee->id,
            'company_id' => $companyA->id,
        ]);

        $this->post(route('work-from-home.requests.store'), [
            'employee_id' => $peer->id,
            'company_id' => $companyB->id,
            'specific_dates' => ['2026-08-20'],
            'description' => 'Spoof check WFH',
            'submit_action' => 'draft',
        ])->assertRedirect();

        $wfh = LeaveRequest::workFromHome()->where('description', 'Spoof check WFH')->firstOrFail();
        $this->assertSame($employee->id, $wfh->employee_id);
        $this->assertSame($companyA->id, $wfh->company_id);

        $this->put(route('work-from-home.requests.update', $wfh), [
            'employee_id' => $peer->id,
            'company_id' => $companyB->id,
            'specific_dates' => ['2026-08-21'],
            'description' => 'Spoof check WFH updated',
        ])->assertRedirect();

        $wfh->refresh();
        $this->assertSame($employee->id, $wfh->employee_id);
        $this->assertSame($companyA->id, $wfh->company_id);

        $this->post(route('loans.store'), [
            'employee_id' => $peer->id,
            'company_id' => $companyB->id,
            'request_date' => '2026-08-10',
            'loan_amount' => 4000,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-09-01',
            'notes' => 'Spoof check loan',
            'action' => 'draft',
        ])->assertRedirect();

        $loan = EmployeeLoan::where('notes', 'Spoof check loan')->firstOrFail();
        $this->assertSame($employee->id, $loan->employee_id);
        $this->assertSame($companyA->id, $loan->company_id);

        $this->put(route('loans.update', $loan), [
            'employee_id' => $peer->id,
            'company_id' => $companyB->id,
            'request_date' => '2026-08-10',
            'loan_amount' => 5000,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-09-01',
            'notes' => 'Spoof check loan updated',
        ])->assertRedirect();

        $loan->refresh();
        $this->assertSame($employee->id, $loan->employee_id);
        $this->assertSame($companyA->id, $loan->company_id);

        $this->post(route('payroll.reimbursements.store'), [
            'employee_id' => $peer->id,
            'company_id' => $companyB->id,
            'title' => 'Spoof check claim',
            'category' => 'Travel',
            'expense_date' => '2026-08-05',
            'amount' => 500,
        ])->assertRedirect();

        $this->assertDatabaseHas('payroll_reimbursements', [
            'title' => 'Spoof check claim',
            'employee_id' => $employee->id,
            'company_id' => $companyA->id,
        ]);

        // Case B: Employee has company_id = null -> submitting company_id = companyB->id forces null
        $employee->workInformation->update(['company_id' => null]);
        $this->actingAs($employeeUser->fresh());

        $this->post(route('leaves.requests.store'), [
            'employee_id' => $peer->id,
            'company_id' => $companyB->id,
            'leave_type_id' => $fixture['casualLeaveType']->id,
            'from_date' => '2026-09-15',
            'to_date' => '2026-09-15',
            'description' => 'Null company leave spoof',
        ])->assertRedirect();

        $nullLeave = LeaveRequest::where('description', 'Null company leave spoof')->firstOrFail();
        $this->assertSame($employee->id, $nullLeave->employee_id);
        $this->assertNull($nullLeave->company_id);

        $this->post(route('work-from-home.requests.store'), [
            'employee_id' => $peer->id,
            'company_id' => $companyB->id,
            'specific_dates' => ['2026-08-24'],
            'description' => 'Null company WFH spoof',
            'submit_action' => 'draft',
        ])->assertRedirect();

        $nullWfh = LeaveRequest::workFromHome()->where('description', 'Null company WFH spoof')->firstOrFail();
        $this->assertSame($employee->id, $nullWfh->employee_id);
        $this->assertNull($nullWfh->company_id);

        $this->post(route('loans.store'), [
            'employee_id' => $peer->id,
            'company_id' => $companyB->id,
            'request_date' => '2026-08-10',
            'loan_amount' => 4500,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-09-01',
            'notes' => 'Null company loan spoof',
            'action' => 'draft',
        ])->assertRedirect();

        $nullLoan = EmployeeLoan::where('notes', 'Null company loan spoof')->firstOrFail();
        $this->assertSame($employee->id, $nullLoan->employee_id);
        $this->assertNull($nullLoan->company_id);
    }

    public function test_self_approval_is_denied_across_wfh_regularization_reimbursement_and_loans(): void
    {
        $fixture = $this->seedFixture();
        $employeeUser = $fixture['employeeUser'];
        $employee = $fixture['employee'];

        // Misconfigure employee as their own reporting manager
        $employee->workInformation->update(['reporting_manager_id' => $employee->id]);

        $ownPendingWfh = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $fixture['wfhLeaveType']->id,
            'company_id' => $fixture['companyA']->id,
            'from_date' => '2026-08-25',
            'to_date' => '2026-08-25',
            'requested_dates' => ['2026-08-25'],
            'duration_days' => 1,
            'duration_hours' => 8,
            'remaining_legal_leaves' => 0,
            'status' => 'to_approve',
            'wfh_tier' => 'sr_manager_approval',
            'description' => 'Self WFH',
        ]);

        $ownSubmittedReimbursement = PayrollReimbursement::create([
            'reimbursement_number' => 'RMB/9001',
            'employee_id' => $employee->id,
            'company_id' => $fixture['companyA']->id,
            'title' => 'Self claim',
            'category' => 'Travel',
            'expense_date' => '2026-08-01',
            'amount' => 300,
            'currency_code' => 'INR',
            'status' => 'submitted',
            'submitted_at' => now(),
            'submitted_by' => $employeeUser->id,
        ]);

        $this->actingAs($employeeUser);

        // Plain employee misconfigured as own reporting manager cannot self-approve
        $this->patch(route('work-from-home.approvals.approve', $ownPendingWfh))->assertForbidden();
        $this->patch(route('work-from-home.approvals.refuse', $ownPendingWfh))->assertForbidden();
        $this->patch(route('attendance.regularization.approve', $fixture['ownRegularization']))->assertForbidden();
        $this->patch(route('attendance.regularization.reject', $fixture['ownRegularization']))->assertForbidden();
        $this->post(route('payroll.reimbursements.approve', $ownSubmittedReimbursement))->assertForbidden();
        $this->post(route('payroll.reimbursements.refuse', $ownSubmittedReimbursement))->assertForbidden();
        $this->post(route('loans.approve', $fixture['ownSubmittedLoan']), [
            'treasury_account' => 'Treasury',
            'loan_account' => 'Loan',
            'journal' => 'Payroll',
        ])->assertForbidden();

        // Even with delegated module permissions, non-super-admin self-approval remains 403
        $employeeUser->update(['module_permissions' => ['wfh.approve', 'payroll.approve']]);

        $this->actingAs($employeeUser->fresh());
        $this->patch(route('work-from-home.approvals.approve', $ownPendingWfh))->assertForbidden();
        $this->patch(route('work-from-home.approvals.refuse', $ownPendingWfh))->assertForbidden();
        $this->post(route('payroll.reimbursements.approve', $ownSubmittedReimbursement))->assertForbidden();
        $this->post(route('payroll.reimbursements.refuse', $ownSubmittedReimbursement))->assertForbidden();
        $this->post(route('loans.approve', $fixture['ownSubmittedLoan']), [
            'treasury_account' => 'Treasury',
            'loan_account' => 'Loan',
            'journal' => 'Payroll',
        ])->assertForbidden();
    }

    public function test_profile_update_rejects_mass_assignment_of_privileged_or_immutable_fields(): void
    {
        $fixture = $this->seedFixture();
        $employeeUser = $fixture['employeeUser'];
        $employee = $fixture['employee'];
        $bankDetail = EmployeeBankDetail::create([
            'employee_id' => $employee->id,
            'bank_name' => 'State Bank',
            'account_number' => '111122223333',
            'account_holder_name' => 'Asha Menon',
            'ifsc_code' => 'SBIN0000101',
            'branch' => 'Kochi',
        ]);

        $this->actingAs($employeeUser);

        $this->put(route('employee.profile.update'), [
            'first_name' => 'Asha',
            'last_name' => 'Menon',
            'email' => 'hijacked@conceptglobal.test',
            'badge_id' => 'EMP-ADMIN-999',
            'access_level' => 'super_admin',
            'module_permissions' => ['payroll.manage', 'wfh.manage'],
            'is_active' => false,
            'user_id' => $fixture['adminUser']->id,
            'additional_info' => ['annual_leave_days' => 999],
            'workInformation' => [
                'company_id' => $fixture['companyB']->id,
                'work_location' => 'Hacked Location',
            ],
            'bankDetail' => [
                'account_number' => '999988887777',
            ],
        ])->assertRedirect(route('employee.dashboard'));

        $employeeUser->refresh();
        $employee->refresh();
        $employee->workInformation->refresh();
        $bankDetail->refresh();

        $this->assertSame('employee', $employeeUser->access_level);
        $this->assertSame([], $employeeUser->module_permissions);
        $this->assertSame('emp.one@conceptglobal.test', $employee->email);
        $this->assertSame('EMP-0101', $employee->badge_id);
        $this->assertTrue($employee->is_active);
        $this->assertSame($employeeUser->id, $employee->user_id);
        $this->assertNull($employee->additional_info);
        $this->assertSame($fixture['companyA']->id, $employee->workInformation->company_id);
        $this->assertSame('Kochi HQ', $employee->workInformation->work_location);
        $this->assertSame('111122223333', $bankDetail->account_number);
    }

    public function test_unlinked_employee_user_receives_403_not_404_on_employee_portal_routes(): void
    {
        $unlinkedUser = User::factory()->create([
            'email' => 'unlinked.emp@conceptglobal.test',
            'access_level' => 'employee',
            'module_permissions' => [],
        ]);

        $fixture = $this->seedFixture();

        $this->actingAs($unlinkedUser);

        $this->get('/')->assertRedirect(route('employee.dashboard'));
        $this->get(route('employee.dashboard'))->assertForbidden();
        $this->get(route('employee.profile.edit'))->assertForbidden();
        $this->put(route('employee.profile.update'), ['first_name' => 'Ghost'])->assertForbidden();
        $this->get(route('employee.cv.download'))->assertForbidden();
        $this->get(route('employee.documents.download', 0))->assertForbidden();
        $this->get(route('employee.payslips.index'))->assertForbidden();
        $this->get(route('employee.payslips.download', $fixture['ownApprovedSlip']))->assertForbidden();
        $this->get(route('employee.timesheets.index'))->assertForbidden();
        $this->get(route('employee.timesheets.show', $fixture['ownDesktopTimesheet']))->assertForbidden();
    }

    /**
     * @return array<string, mixed>
     */
    private function seedFixture(): array
    {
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

        $companyA = Company::create(['name' => 'Concept Global Primary', 'is_active' => true]);
        $companyB = Company::create(['name' => 'Secondary Holdings Ltd', 'is_active' => true]);
        $department = Department::create(['name' => 'Engineering', 'is_active' => true]);
        $jobPosition = JobPosition::create([
            'department_id' => $department->id,
            'name' => 'Software Engineer',
            'is_active' => true,
        ]);

        $adminUser = User::factory()->create([
            'name' => 'HR Super Admin',
            'email' => 'admin@conceptglobal.test',
            'access_level' => 'super_admin',
            'module_permissions' => [],
        ]);

        $managerUser = User::factory()->create([
            'name' => 'Neha Nair',
            'email' => 'neha.manager@conceptglobal.test',
            'access_level' => 'employee',
            'module_permissions' => [],
        ]);
        $manager = Employee::create([
            'user_id' => $managerUser->id,
            'badge_id' => 'EMP-0050',
            'first_name' => 'Neha',
            'last_name' => 'Nair',
            'email' => 'neha.manager@conceptglobal.test',
            'is_active' => true,
        ]);

        $employeeUser = User::factory()->create([
            'name' => 'Asha Menon',
            'email' => 'emp.one@conceptglobal.test',
            'password' => Hash::make('EmpPortal!2026'),
            'access_level' => 'employee',
            'module_permissions' => [],
        ]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'badge_id' => 'EMP-0101',
            'first_name' => 'Asha',
            'last_name' => 'Menon',
            'email' => 'emp.one@conceptglobal.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'company_id' => $companyA->id,
            'department_id' => $department->id,
            'job_position_id' => $jobPosition->id,
            'reporting_manager_id' => $manager->id,
            'email' => 'emp.one@conceptglobal.test',
            'date_joining' => '2025-01-15',
            'employment_type' => 'Full-Time',
            'work_location' => 'Kochi HQ',
            'working_hours' => '09:30 - 18:30',
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ]);

        $peerUser = User::factory()->create([
            'name' => 'Rohan Peer',
            'email' => 'peer.secret@conceptglobal.test',
            'access_level' => 'employee',
            'module_permissions' => [],
        ]);
        $peer = Employee::create([
            'user_id' => $peerUser->id,
            'badge_id' => 'EMP-0202',
            'first_name' => 'Rohan',
            'last_name' => 'ConfidentialPeer',
            'email' => 'peer.secret@conceptglobal.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $peer->id,
            'company_id' => $companyB->id,
            'department_id' => $department->id,
            'job_position_id' => $jobPosition->id,
            'reporting_manager_id' => $manager->id,
            'email' => 'peer.secret@conceptglobal.test',
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ]);

        $project = Project::create([
            'company_id' => $companyA->id,
            'name' => 'Alpha Portal',
            'code' => 'ALPHA',
            'status' => 'active',
        ]);
        $project->assignees()->attach($employee->id, ['assigned_at' => now()]);
        $projectTask = ProjectTask::create([
            'company_id' => $companyA->id,
            'project_id' => $project->id,
            'title' => 'Build Employee Views',
            'status' => 'in_progress',
        ]);

        $ownDesktopTimesheet = Timesheet::create([
            'company_id' => $companyA->id,
            'employee_id' => $employee->id,
            'department_id' => $department->id,
            'project_id' => $project->id,
            'project_task_id' => $projectTask->id,
            'date' => '2026-08-04',
            'hours_spent' => 4.0,
            'description' => 'Desktop work log',
            'status' => 'submitted',
            'source' => 'desktop',
            'desktop_uuid' => (string) Str::uuid(),
        ]);

        $ownManualTimesheet = Timesheet::create([
            'company_id' => $companyA->id,
            'employee_id' => $employee->id,
            'department_id' => $department->id,
            'project_id' => $project->id,
            'date' => '2026-08-03',
            'hours_spent' => 2.0,
            'description' => 'Own manual log',
            'status' => 'draft',
            'source' => 'web',
        ]);

        $peerDesktopTimesheet = Timesheet::create([
            'company_id' => $companyB->id,
            'employee_id' => $peer->id,
            'department_id' => $department->id,
            'project_id' => $project->id,
            'date' => '2026-08-04',
            'hours_spent' => 5.0,
            'description' => 'Peer desktop log',
            'status' => 'submitted',
            'source' => 'desktop',
            'desktop_uuid' => (string) Str::uuid(),
        ]);

        $peerManualTimesheet = Timesheet::create([
            'company_id' => $companyB->id,
            'employee_id' => $peer->id,
            'department_id' => $department->id,
            'project_id' => $project->id,
            'date' => '2026-08-03',
            'hours_spent' => 3.0,
            'description' => 'Peer manual log',
            'status' => 'draft',
            'source' => 'web',
        ]);

        $salaryRule = PayrollSalaryRule::create([
            'name' => 'Basic Salary',
            'code' => 'BASIC',
            'sequence' => 10,
            'active' => true,
            'appears_on_payslip' => true,
            'show_in_ytd' => true,
            'show_in_ctc' => false,
            'condition_based_on' => 'Always True',
            'amount_type' => 'Fixed Amount',
            'component_type' => 'earning',
            'calculation_type' => 'fixed',
            'fixed_amount' => 30000,
        ]);
        $salaryStructure = PayrollSalaryStructure::create([
            'name' => 'Standard Structure',
            'reference' => 'STD-01',
            'salary_rules_count' => 1,
        ]);
        PayrollContributionRegister::create(['name' => 'PF Register', 'code' => 'PF', 'active' => true]);
        $contract = PayrollContract::create([
            'employee_id' => $employee->id,
            'department_id' => $department->id,
            'job_position_id' => $jobPosition->id,
            'contract_name' => 'Asha Standard Contract',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'salary_structure' => 'STD-01',
            'state' => 'running',
        ]);
        $payslipBatch = PayrollPayslipBatch::create([
            'name' => 'July 2026',
            'date_from' => '2026-07-01',
            'date_to' => '2026-07-31',
            'state' => 'done',
        ]);

        $ownApprovedSlip = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $payslipBatch->id,
            'employee_id' => $employee->id,
            'reference' => 'SLIP-OWN-APP-01',
            'name' => 'July 2026 Approved',
            'date_from' => '2026-07-01',
            'date_to' => '2026-07-31',
            'status' => 'approved',
        ]);
        $ownDoneSlip = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $payslipBatch->id,
            'employee_id' => $employee->id,
            'reference' => 'SLIP-OWN-DONE-02',
            'name' => 'June 2026 Done',
            'date_from' => '2026-06-01',
            'date_to' => '2026-06-30',
            'status' => 'done',
        ]);
        $ownDraftSlip = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $payslipBatch->id,
            'employee_id' => $employee->id,
            'reference' => 'SLIP-OWN-DRAFT-03',
            'name' => 'Draft Slip',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'status' => 'draft',
        ]);
        $ownComputedSlip = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $payslipBatch->id,
            'employee_id' => $employee->id,
            'reference' => 'SLIP-OWN-COMP-04',
            'name' => 'Computed Slip',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'status' => 'computed',
        ]);
        $peerApprovedSlip = PayrollPayslip::create([
            'payroll_payslip_batch_id' => $payslipBatch->id,
            'employee_id' => $peer->id,
            'reference' => 'SLIP-PEER-SECRET-99',
            'name' => 'Peer Approved Slip',
            'date_from' => '2026-07-01',
            'date_to' => '2026-07-31',
            'status' => 'approved',
        ]);

        AttendanceRecord::create([
            'employee_id' => $peer->id,
            'attendance_date' => '2026-08-05',
            'check_in_at' => Carbon::create(2026, 8, 5, 9, 45, 0, 'Asia/Kolkata'),
            'check_out_at' => Carbon::create(2026, 8, 5, 18, 0, 0, 'Asia/Kolkata'),
            'worked_minutes' => 495,
            'work_mode' => 'office',
            'status' => 'closed',
        ]);

        $device = AttendanceDevice::create([
            'machine_ip' => '192.168.10.25',
            'port' => '4370',
            'company_id' => $companyA->id,
            'working_address' => 'Kochi HQ Gate',
        ]);

        $ownRegularization = AttendanceRegularizationRequest::create([
            'employee_id' => $employee->id,
            'category' => 'Missed Check-in',
            'reason' => 'Biometric sync delay',
            'from_at' => '2026-08-02 09:30:00',
            'to_at' => '2026-08-02 18:30:00',
            'status' => 'requested',
        ]);
        $peerRegularization = AttendanceRegularizationRequest::create([
            'employee_id' => $peer->id,
            'category' => 'Missed Check-in',
            'reason' => 'Peer regularization',
            'from_at' => '2026-08-02 09:30:00',
            'to_at' => '2026-08-02 18:30:00',
            'status' => 'requested',
        ]);

        $casualLeaveType = LeaveType::firstOrCreate(
            ['name' => 'Casual Leave'],
            [
                'approval' => 'By Employee Manager',
                'color' => '#6f5b9a',
                'is_paid' => true,
                'default_days' => 12,
            ]
        );
        $wfhLeaveType = LeaveType::firstOrCreate(
            ['code' => LeaveType::WORK_FROM_HOME_CODE],
            [
                'name' => 'Work From Home',
                'approval' => 'By Employee Manager',
                'color' => '#0ea5e9',
                'is_paid' => true,
                'default_days' => 48,
            ]
        );

        $ownApprovedLeave = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $casualLeaveType->id,
            'company_id' => $companyA->id,
            'from_date' => '2026-07-10',
            'to_date' => '2026-07-10',
            'duration_days' => 1,
            'duration_hours' => 8,
            'remaining_legal_leaves' => 11,
            'description' => 'Own approved leave',
            'status' => 'approved',
            'requested_at' => now()->subDays(10),
            'approved_at' => now()->subDays(9),
            'approved_by' => 'HR Super Admin',
            'approved_ip' => '10.20.30.41',
            'refused_ip' => '10.20.30.42',
        ]);
        $peerLeave = LeaveRequest::create([
            'employee_id' => $peer->id,
            'leave_type_id' => $casualLeaveType->id,
            'company_id' => $companyB->id,
            'from_date' => '2026-07-15',
            'to_date' => '2026-07-15',
            'duration_days' => 1,
            'duration_hours' => 8,
            'remaining_legal_leaves' => 11,
            'description' => 'Peer private leave',
            'status' => 'approved',
        ]);

        $ownApprovedWfh = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $wfhLeaveType->id,
            'company_id' => $companyA->id,
            'from_date' => '2026-07-20',
            'to_date' => '2026-07-20',
            'requested_dates' => ['2026-07-20'],
            'duration_days' => 1,
            'duration_hours' => 8,
            'remaining_legal_leaves' => 0,
            'description' => 'Own approved WFH',
            'status' => 'approved',
            'wfh_tier' => 'intimation',
            'requested_at' => now()->subDays(5),
            'approved_at' => now()->subDays(5),
            'approved_by' => 'HR Super Admin',
            'approved_ip' => '10.20.30.43',
            'refused_ip' => '10.20.30.44',
        ]);
        $peerPendingWfh = LeaveRequest::create([
            'employee_id' => $peer->id,
            'leave_type_id' => $wfhLeaveType->id,
            'company_id' => $companyB->id,
            'from_date' => '2026-08-26',
            'to_date' => '2026-08-26',
            'requested_dates' => ['2026-08-26'],
            'duration_days' => 1,
            'duration_hours' => 8,
            'remaining_legal_leaves' => 0,
            'description' => 'Peer pending WFH',
            'status' => 'to_approve',
            'wfh_tier' => 'sr_manager_approval',
        ]);
        $peerDraftWfh = LeaveRequest::create([
            'employee_id' => $peer->id,
            'leave_type_id' => $wfhLeaveType->id,
            'company_id' => $companyB->id,
            'from_date' => '2026-08-27',
            'to_date' => '2026-08-27',
            'requested_dates' => ['2026-08-27'],
            'duration_days' => 1,
            'duration_hours' => 8,
            'remaining_legal_leaves' => 0,
            'description' => 'Peer draft WFH',
            'status' => 'draft',
            'wfh_tier' => 'intimation',
        ]);

        $ownApprovedReimbursement = PayrollReimbursement::create([
            'reimbursement_number' => 'RMB/0101',
            'employee_id' => $employee->id,
            'company_id' => $companyA->id,
            'title' => 'Approved Cab',
            'category' => 'Travel',
            'expense_date' => '2026-07-22',
            'amount' => 450,
            'currency_code' => 'INR',
            'status' => 'approved',
            'submitted_at' => now()->subDays(6),
            'submitted_by' => $employeeUser->id,
            'approved_at' => now()->subDays(4),
            'approved_by' => $adminUser->id,
            'approved_ip' => '10.20.30.45',
        ]);
        $peerReimbursementPath = 'reimbursements/peer/secret.pdf';
        Storage::disk('local')->put($peerReimbursementPath, 'peer-secret-receipt');
        $peerReimbursement = PayrollReimbursement::create([
            'reimbursement_number' => 'RMB/0202',
            'employee_id' => $peer->id,
            'company_id' => $companyB->id,
            'title' => 'Peer Confidential Claim',
            'category' => 'Medical',
            'expense_date' => '2026-07-22',
            'amount' => 9900,
            'currency_code' => 'INR',
            'document_path' => $peerReimbursementPath,
            'document_name' => 'secret.pdf',
            'attachments' => [[
                'name' => 'secret.pdf',
                'path' => $peerReimbursementPath,
                'mime' => 'application/pdf',
                'size' => 19,
            ]],
            'status' => 'submitted',
            'submitted_at' => now()->subDays(2),
            'submitted_by' => $peerUser->id,
        ]);

        $ownApprovedLoan = EmployeeLoan::create([
            'loan_number' => 'LO/0101',
            'employee_id' => $employee->id,
            'department_id' => $department->id,
            'job_position_id' => $jobPosition->id,
            'company_id' => $companyA->id,
            'request_date' => '2026-07-01',
            'loan_amount' => 3000,
            'number_of_installments' => 1,
            'payment_start_date' => '2026-08-01',
            'currency_code' => 'INR',
            'status' => 'approved',
            'total_amount' => 3000,
            'total_paid_amount' => 0,
            'balance_amount' => 3000,
            'submitted_at' => now()->subDays(12),
            'submitted_by' => $employeeUser->name,
            'submitted_ip' => '10.20.30.46',
            'approved_at' => now()->subDays(11),
            'approved_by' => $adminUser->name,
            'approved_ip' => '10.20.30.47',
        ]);
        $ownLoanInstallment = EmployeeLoanInstallment::create([
            'employee_loan_id' => $ownApprovedLoan->id,
            'installment_no' => 1,
            'payment_date' => '2026-08-01',
            'amount' => 3000,
            'paid_amount' => 0,
            'remaining_amount' => 3000,
            'status' => 'pending',
        ]);
        $ownSubmittedLoan = EmployeeLoan::create([
            'loan_number' => 'LO/0102',
            'employee_id' => $employee->id,
            'department_id' => $department->id,
            'job_position_id' => $jobPosition->id,
            'company_id' => $companyA->id,
            'request_date' => '2026-08-02',
            'loan_amount' => 2000,
            'number_of_installments' => 1,
            'payment_start_date' => '2026-09-01',
            'currency_code' => 'INR',
            'status' => 'submitted',
            'total_amount' => 2000,
            'total_paid_amount' => 0,
            'balance_amount' => 2000,
        ]);
        $peerLoan = EmployeeLoan::create([
            'loan_number' => 'LO/0202',
            'employee_id' => $peer->id,
            'department_id' => $department->id,
            'job_position_id' => $jobPosition->id,
            'company_id' => $companyB->id,
            'request_date' => '2026-07-05',
            'loan_amount' => 8000,
            'number_of_installments' => 1,
            'payment_start_date' => '2026-08-05',
            'currency_code' => 'INR',
            'status' => 'approved',
            'total_amount' => 8000,
            'total_paid_amount' => 0,
            'balance_amount' => 8000,
        ]);
        $peerDraftLoan = EmployeeLoan::create([
            'loan_number' => 'LO/0203',
            'employee_id' => $peer->id,
            'department_id' => $department->id,
            'job_position_id' => $jobPosition->id,
            'company_id' => $companyB->id,
            'request_date' => '2026-08-05',
            'loan_amount' => 4000,
            'number_of_installments' => 1,
            'payment_start_date' => '2026-09-05',
            'currency_code' => 'INR',
            'status' => 'draft',
            'total_amount' => 4000,
            'total_paid_amount' => 0,
            'balance_amount' => 4000,
        ]);

        $ownDeduction = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'company_id' => $companyA->id,
            'deduction_date' => '2026-08-05',
            'billing_month' => '2026-08',
            'source_type' => 'late_arrival',
            'salary_debit_days' => 1,
            'daily_rate' => 1000,
            'amount' => 1000,
            'currency_code' => 'INR',
            'status' => 'pending',
            'reason' => 'Own late deduction',
        ]);
        PayrollDeduction::create([
            'employee_id' => $peer->id,
            'company_id' => $companyB->id,
            'deduction_date' => '2026-08-05',
            'billing_month' => '2026-08',
            'source_type' => 'manual',
            'salary_debit_days' => 2,
            'daily_rate' => 1500,
            'amount' => 3000,
            'currency_code' => 'INR',
            'status' => 'pending',
            'reason' => 'Peer confidential deduction',
        ]);

        return compact(
            'companyA',
            'companyB',
            'department',
            'jobPosition',
            'adminUser',
            'manager',
            'employeeUser',
            'employee',
            'peerUser',
            'peer',
            'project',
            'projectTask',
            'ownDesktopTimesheet',
            'ownManualTimesheet',
            'peerDesktopTimesheet',
            'peerManualTimesheet',
            'salaryRule',
            'salaryStructure',
            'contract',
            'payslipBatch',
            'ownApprovedSlip',
            'ownDoneSlip',
            'ownDraftSlip',
            'ownComputedSlip',
            'peerApprovedSlip',
            'device',
            'ownRegularization',
            'peerRegularization',
            'casualLeaveType',
            'wfhLeaveType',
            'ownApprovedLeave',
            'peerLeave',
            'ownApprovedWfh',
            'peerPendingWfh',
            'peerDraftWfh',
            'ownApprovedReimbursement',
            'peerReimbursement',
            'ownApprovedLoan',
            'ownLoanInstallment',
            'ownSubmittedLoan',
            'peerLoan',
            'peerDraftLoan',
            'ownDeduction',
        );
    }

    private function extractPdfText(string $pdfBytes): string
    {
        $text = $pdfBytes;

        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdfBytes, $matches)) {
            foreach ($matches[1] as $stream) {
                $decoded = @gzuncompress($stream);
                if (is_string($decoded)) {
                    $text .= "\n".$decoded;
                }
            }
        }

        return $text;
    }
}
