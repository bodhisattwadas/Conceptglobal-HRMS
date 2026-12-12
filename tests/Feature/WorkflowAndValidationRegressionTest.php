<?php

namespace Tests\Feature;

use App\Models\AttendanceRegularizationRequest;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanInstallment;
use App\Models\EmployeeWorkInformation;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
use App\Models\LoanSetting;
use App\Models\PayrollReimbursement;
use App\Models\PayrollSalaryRule;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\Timesheet;
use App\Models\TimesheetSetting;
use App\Models\User;
use App\Models\WorkFromHomeDay;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WorkflowAndValidationRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_p1_02_loan_workflow_state_guards_self_approval_and_bulk_delete(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $hrUser = User::factory()->create([
            'access_level' => 'employee',
            'module_permissions' => ['payroll.view', 'payroll.manage', 'payroll.approve'],
        ]);
        $hrEmp = Employee::create([
            'user_id' => $hrUser->id,
            'first_name' => 'HR',
            'last_name' => 'LoanUser',
            'email' => 'hr.loan@example.test',
            'is_active' => true,
        ]);

        // Approved loan cannot be approved or refused again; non-super-admin cannot self-approve
        $selfSubmittedLoan = EmployeeLoan::create([
            'loan_number' => 'LN-SELF-1',
            'employee_id' => $hrEmp->id,
            'request_date' => '2026-06-01',
            'loan_amount' => 10000,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-07-01',
            'currency_code' => 'INR',
            'status' => 'submitted',
            'total_amount' => 10000,
            'total_paid_amount' => 0,
            'balance_amount' => 10000,
        ]);

        // Ensure super_admin is required on loans.approve route, and draft loan cannot be approved directly
        $draftLoan = EmployeeLoan::create([
            'loan_number' => 'LN-DRAFT-1',
            'employee_id' => $hrEmp->id,
            'request_date' => '2026-06-01',
            'loan_amount' => 10000,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-07-01',
            'currency_code' => 'INR',
            'status' => 'draft',
            'total_amount' => 10000,
            'total_paid_amount' => 0,
            'balance_amount' => 10000,
        ]);

        $approvePayload = [
            'treasury_account' => 'Main Bank',
            'loan_account' => 'Employee Loans',
            'journal' => 'General Journal',
        ];

        $this->actingAs($admin)->post(route('loans.approve', $draftLoan), $approvePayload)
            ->assertSessionHasErrors('status');
        $this->assertSame('draft', $draftLoan->fresh()->status);

        $this->actingAs($admin)->post(route('loans.refuse', $draftLoan))
            ->assertSessionHasErrors('status');
        $this->assertSame('draft', $draftLoan->fresh()->status);

        // Approve submitted loan, then verify re-approve / refuse fail
        $this->actingAs($admin)->post(route('loans.approve', $selfSubmittedLoan), $approvePayload)
            ->assertRedirect();
        $this->assertSame('approved', $selfSubmittedLoan->fresh()->status);

        $this->actingAs($admin)->post(route('loans.approve', $selfSubmittedLoan), $approvePayload)
            ->assertSessionHasErrors('status');
        $this->actingAs($admin)->post(route('loans.refuse', $selfSubmittedLoan))
            ->assertSessionHasErrors('status');

        // Bulk delete rejects approved loans; accepts draft/cancelled with zero payments
        $this->actingAs($admin)->post(route('loans.bulk-delete'), [
            'loan_ids' => [$selfSubmittedLoan->id],
        ])->assertSessionHasErrors('loan_ids');
        $this->assertNotSoftDeleted('employee_loans', ['id' => $selfSubmittedLoan->id]);

        $this->actingAs($admin)->post(route('loans.bulk-delete'), [
            'loan_ids' => [$draftLoan->id],
        ])->assertRedirect();
        $this->assertSoftDeleted('employee_loans', ['id' => $draftLoan->id]);

        // Installment overpayment or double-pay is rejected
        $inst = EmployeeLoanInstallment::create([
            'employee_loan_id' => $selfSubmittedLoan->id,
            'installment_no' => 1,
            'payment_date' => '2026-07-01',
            'amount' => 5000,
            'paid_amount' => 0,
            'remaining_amount' => 5000,
            'status' => 'pending',
        ]);

        $this->actingAs($admin)->post(route('loans.installments.repayments.store', $inst), [
            'amount' => 6000,
            'paid_date' => '2026-07-01',
        ])->assertSessionHasErrors('amount');

        $this->actingAs($admin)->post(route('loans.installments.repayments.store', $inst), [
            'amount' => 5000,
            'paid_date' => '2026-07-01',
        ])->assertRedirect();
        $this->assertSame('paid', $inst->fresh()->status);

        $this->actingAs($admin)->post(route('loans.installments.repayments.store', $inst), [
            'amount' => 100,
            'paid_date' => '2026-07-02',
        ])->assertSessionHasErrors('amount');
    }

    public function test_p1_02_leave_wfh_overlap_and_state_transition_guards(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);
        $paidType = LeaveType::create(['name' => 'Earned Leave', 'is_paid' => true]);
        $wfhType = LeaveType::firstOrCreate(['code' => LeaveType::WORK_FROM_HOME_CODE], ['name' => 'Work From Home', 'is_paid' => false]);

        $employee = Employee::create([
            'first_name' => 'Overlap',
            'last_name' => 'Tester',
            'email' => 'overlap.tester@example.test',
            'is_active' => true,
        ]);

        // Existing WFH day blocks overlapping leave request
        $wfhLeave = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $wfhType->id,
            'from_date' => '2026-07-10',
            'to_date' => '2026-07-10',
            'duration_days' => 1,
            'status' => 'approved',
        ]);
        WorkFromHomeDay::create([
            'leave_request_id' => $wfhLeave->id,
            'employee_id' => $employee->id,
            'wfh_date' => '2026-07-10',
            'billing_month' => '2026-07',
            'tier' => 'regular',
            'status' => 'approved',
        ]);

        $this->actingAs($admin)->post(route('leaves.requests.store'), [
            'employee_id' => $employee->id,
            'leave_type_id' => $paidType->id,
            'from_date' => '2026-07-10',
            'to_date' => '2026-07-10',
            'duration_days' => 1,
        ])->assertSessionHasErrors('from_date');

        // Clean leave request transitions: approve -> cannot refuse or markDraft
        $this->actingAs($admin)->post(route('leaves.requests.store'), [
            'employee_id' => $employee->id,
            'leave_type_id' => $paidType->id,
            'from_date' => '2026-07-15',
            'to_date' => '2026-07-15',
            'duration_days' => 1,
        ])->assertRedirect();

        $leave = LeaveRequest::where('employee_id', $employee->id)->where('leave_type_id', $paidType->id)->firstOrFail();
        $this->assertSame('to_approve', $leave->status);

        $this->actingAs($admin)->patch(route('leaves.approvals.approve', $leave))->assertRedirect();
        $this->assertSame('approved', $leave->fresh()->status);

        $this->actingAs($admin)->patch(route('leaves.approvals.approve', $leave))->assertSessionHasErrors('leave');
        $this->actingAs($admin)->patch(route('leaves.approvals.refuse', $leave))->assertSessionHasErrors('leave');
        $this->actingAs($admin)->patch(route('leaves.approvals.draft', $leave))->assertSessionHasErrors('leave');
        $this->assertSame('approved', $leave->fresh()->status);
    }

    public function test_p1_02_regularization_timesheet_and_reimbursement_state_guards(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $employee = Employee::create([
            'first_name' => 'Guard',
            'last_name' => 'Emp',
            'email' => 'guard.emp@example.test',
            'is_active' => true,
        ]);

        // Regularization: approved request cannot be approved or rejected again
        $reg = AttendanceRegularizationRequest::create([
            'employee_id' => $employee->id,
            'category' => 'missed_punch',
            'reason' => 'Missed check-out',
            'from_at' => '2026-07-01 09:30:00',
            'to_at' => '2026-07-01 18:30:00',
            'status' => 'requested',
        ]);
        $this->actingAs($admin)->patch(route('attendance.regularization.approve', $reg))->assertRedirect();
        $this->assertSame('approved', $reg->fresh()->status);
        $this->actingAs($admin)->patch(route('attendance.regularization.reject', $reg))->assertSessionHasErrors('status');
        $this->assertSame('approved', $reg->fresh()->status);

        // Timesheets: running cannot be submitted; draft cannot be approved/rejected; submitted reject falls back when empty
        $project = Project::create(['name' => 'Portal', 'status' => 'active']);
        $task = ProjectTask::create(['project_id' => $project->id, 'title' => 'QA', 'planned_hours' => 20, 'status' => 'in_progress']);
        $runningTs = Timesheet::create([
            'employee_id' => $employee->id,
            'project_id' => $project->id,
            'project_task_id' => $task->id,
            'date' => '2026-07-02',
            'hours_spent' => 1,
            'status' => 'running',
            'source' => 'desktop',
        ]);
        $this->actingAs($admin)->post(route('timesheets.submit', $runningTs))->assertSessionHasErrors('status');
        $this->actingAs($admin)->post(route('timesheets.approve', $runningTs))->assertSessionHasErrors('status');
        $this->actingAs($admin)->post(route('timesheets.reject', $runningTs), ['rejection_reason' => 'No'])->assertSessionHasErrors('status');

        $draftTs = Timesheet::create([
            'employee_id' => $employee->id,
            'project_id' => $project->id,
            'project_task_id' => $task->id,
            'date' => '2026-07-03',
            'hours_spent' => 2,
            'status' => 'draft',
            'source' => 'desktop',
        ]);
        $this->actingAs($admin)->post(route('timesheets.submit', $draftTs))->assertRedirect();
        $this->assertSame('submitted', $draftTs->fresh()->status);
        $this->actingAs($admin)->post(route('timesheets.reject', $draftTs), [])->assertRedirect();
        $this->assertSame('rejected', $draftTs->fresh()->status);
        $this->assertSame('Rejected by manager', $draftTs->fresh()->rejection_reason);

        // Reimbursements: submitted -> approved -> paid; cannot refuse or re-approve once paid
        $reimb = PayrollReimbursement::create([
            'reimbursement_number' => 'REIMB-100',
            'employee_id' => $employee->id,
            'title' => 'Travel',
            'category' => 'travel',
            'expense_date' => '2026-07-05',
            'amount' => 1200,
            'currency_code' => 'INR',
            'status' => 'submitted',
        ]);
        $this->actingAs($admin)->post(route('payroll.reimbursements.mark-paid', $reimb))->assertSessionHasErrors();
        $this->actingAs($admin)->post(route('payroll.reimbursements.approve', $reimb))->assertRedirect();
        $this->actingAs($admin)->post(route('payroll.reimbursements.mark-paid', $reimb))->assertRedirect();
        $this->assertSame('paid', $reimb->fresh()->status);
        $this->actingAs($admin)->post(route('payroll.reimbursements.refuse', $reimb))->assertSessionHasErrors();
    }

    public function test_p1_03_validation_bounds_wfh_span_cap_structure_rules_and_slug_filenames(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $employee = Employee::create([
            'first_name' => 'Bounds',
            'last_name' => 'Tester',
            'email' => 'bounds.tester@example.test',
            'is_active' => true,
        ]);

        // Loan installments > 120 and LoanSetting min/max bounds
        LoanSetting::create([
            'default_currency_code' => 'INR',
            'minimum_loan_amount' => 5000,
            'maximum_loan_amount' => 50000,
            'default_installments' => 12,
        ]);

        $this->actingAs($admin)->post(route('loans.store'), [
            'employee_id' => $employee->id,
            'request_date' => '2026-07-01',
            'loan_amount' => 1000,
            'number_of_installments' => 121,
            'payment_start_date' => '2026-08-01',
        ])->assertSessionHasErrors(['loan_amount', 'number_of_installments']);

        // WFH span > 31 days rejected
        LeaveType::firstOrCreate(['code' => LeaveType::WORK_FROM_HOME_CODE], ['name' => 'Work From Home', 'is_paid' => false]);
        $this->actingAs($admin)->post(route('work-from-home.requests.store'), [
            'employee_id' => $employee->id,
            'from_date' => '2026-08-01',
            'to_date' => '2026-09-15',
            'description' => 'Too long',
        ])->assertSessionHasErrors('to_date');

        // structure_rules validation rejects invalid calculation_type / percentage > 100
        $rule = PayrollSalaryRule::create([
            'name' => 'Basic',
            'code' => 'BASIC',
            'sequence' => 10,
            'active' => true,
            'appears_on_payslip' => true,
            'condition_based_on' => 'Always True',
            'component_type' => 'earning',
            'calculation_type' => 'fixed',
            'fixed_amount' => 10000,
        ]);
        $this->actingAs($admin)->post(route('payroll.structures.store'), [
            'name' => 'Invalid Structure',
            'reference' => 'INV-STR',
            'rules' => [$rule->id],
            'structure_rules' => [
                $rule->id => [
                    'calculation_type' => 'percentage',
                    'percentage' => 150,
                ],
            ],
        ])->assertSessionHasErrors("structure_rules.{$rule->id}.percentage");

        // bulkAction validates action & employee_ids
        $this->actingAs($admin)->post(route('employees.bulk-action'), [
            'action' => 'drop_table',
            'employee_ids' => [],
        ])->assertSessionHasErrors(['action', 'employee_ids']);

        // Str::slug sanitizes path traversal attempts in employee names & document types
        $this->actingAs($admin)->post(route('employees.store'), [
            'first_name' => '../../etc',
            'last_name' => 'passwd',
            'email' => 'slug.safe@example.test',
            'related_document_types' => ['../../Secret Doc'],
            'related_documents' => [
                UploadedFile::fake()->create('doc.pdf', 50, 'application/pdf'),
            ],
        ])->assertRedirect(route('employees.index'));

        $slugEmp = Employee::where('email', 'slug.safe@example.test')->firstOrFail();
        $storedDocPath = $slugEmp->related_document_paths[0]['path'];
        $this->assertStringNotContainsString('..', $storedDocPath);
        Storage::disk('local')->assertExists($storedDocPath);

        // Cumulative daily timesheet hours cap
        TimesheetSetting::firstOrCreate([])->update(['maximum_hours_per_day' => 8]);
        $project = Project::create(['name' => 'Cap Proj', 'status' => 'active']);
        $task = ProjectTask::create(['project_id' => $project->id, 'title' => 'Cap Task', 'planned_hours' => 20, 'status' => 'in_progress']);
        Timesheet::create([
            'employee_id' => $employee->id,
            'project_id' => $project->id,
            'project_task_id' => $task->id,
            'date' => '2026-07-04',
            'hours_spent' => 6,
            'status' => 'draft',
            'source' => 'desktop',
        ]);
        $tsToUpdate = Timesheet::create([
            'employee_id' => $employee->id,
            'project_id' => $project->id,
            'project_task_id' => $task->id,
            'date' => '2026-07-04',
            'hours_spent' => 1,
            'status' => 'draft',
            'source' => 'desktop',
        ]);
        $this->actingAs($admin)->put(route('timesheets.update', $tsToUpdate), [
            'employee_id' => $employee->id,
            'project_id' => $project->id,
            'project_task_id' => $task->id,
            'date' => '2026-07-04',
            'hours_spent' => 3,
            'description' => 'Exceeds 8h cap',
        ])->assertSessionHasErrors('hours_spent');
    }

    public function test_p1_04_csv_exports_neutralize_formula_injection(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $employee = Employee::create([
            'first_name' => '=Alice',
            'last_name' => 'Smith',
            'email' => 'csv.alice@example.test',
            'is_active' => true,
        ]);
        $project = Project::create(['name' => '+Proj', 'status' => 'active']);
        $task = ProjectTask::create(['project_id' => $project->id, 'title' => '@Task', 'planned_hours' => 10, 'status' => 'in_progress']);
        Timesheet::create([
            'employee_id' => $employee->id,
            'project_id' => $project->id,
            'project_task_id' => $task->id,
            'date' => '2026-07-05',
            'hours_spent' => 2,
            'description' => '-CMD("calc")',
            'status' => 'submitted',
            'source' => 'desktop',
            'desktop_uuid' => 'csv-export-uuid-1',
        ]);

        $tsCsv = $this->actingAs($admin)->get(route('timesheets.export.csv'));
        $tsCsv->assertOk();
        $content = $tsCsv->streamedContent();
        $this->assertStringContainsString("'=Alice Smith", $content);
        $this->assertStringContainsString("'+Proj", $content);
        $this->assertStringContainsString("'-CMD", $content);

        $wfhType = LeaveType::firstOrCreate(['code' => LeaveType::WORK_FROM_HOME_CODE], ['name' => 'Work From Home', 'is_paid' => false]);
        $wfhReq = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $wfhType->id,
            'from_date' => '2026-07-08',
            'to_date' => '2026-07-08',
            'duration_days' => 1,
            'status' => 'approved',
            'description' => '=HYPERLINK("http://evil")',
        ]);
        WorkFromHomeDay::create([
            'leave_request_id' => $wfhReq->id,
            'employee_id' => $employee->id,
            'wfh_date' => '2026-07-08',
            'billing_month' => '2026-07',
            'tier' => 'regular',
            'status' => 'approved',
        ]);

        $wfhCsv = $this->actingAs($admin)->get(route('work-from-home.reporting.export'));
        $wfhCsv->assertOk();
        $wfhContent = $wfhCsv->streamedContent();
        $this->assertStringContainsString("'=Alice Smith", $wfhContent);
        $this->assertStringContainsString("'=HYPERLINK", $wfhContent);
    }

    public function test_p1_06_and_p1_08_real_employee_timesheets_sqlite_departments_and_super_admin_checkin_guard(): void
    {
        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $company = Company::create(['name' => 'Conceptglobal', 'is_active' => true]);
        $dept = Department::create(['name' => 'Administration', 'is_active' => true]);

        $employee = Employee::create([
            'first_name' => 'Mitchell',
            'last_name' => 'Admin',
            'email' => 'mitchell.fake@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'department_id' => $dept->id,
            'is_active' => true,
        ]);

        $project = Project::create(['name' => 'Real Project', 'status' => 'active']);
        $task = ProjectTask::create(['project_id' => $project->id, 'title' => 'Real Task', 'planned_hours' => 10, 'status' => 'in_progress']);
        Timesheet::create([
            'employee_id' => $employee->id,
            'project_id' => $project->id,
            'project_task_id' => $task->id,
            'date' => '2026-07-06',
            'hours_spent' => 4.5,
            'description' => 'Actual logged work',
            'status' => 'approved',
            'source' => 'desktop',
            'desktop_uuid' => 'emp-timesheets-uuid-1',
        ]);

        // P1-06: employee timesheets page shows real DB records (not 2022 mock rows)
        $this->actingAs($admin)
            ->get(route('employees.timesheets.index', $employee))
            ->assertOk()
            ->assertSee('Real Project')
            ->assertSee('Actual logged work')
            ->assertDontSee('2022-');

        // P1-06: HrAdministrationController::departments works on SQLite with real DB counts
        $this->actingAs($admin)
            ->get(route('hr-admin.departments.index'))
            ->assertOk()
            ->assertSee('Administration');

        // P1-08: super_admin without linked employee profile cannot check in on behalf of Mitchell Admin / Employee::first()
        $this->actingAs($admin)
            ->get(route('attendance.check'))
            ->assertOk()
            ->assertDontSee('Mitchell Admin');

        $this->actingAs($admin)
            ->post(route('attendance.toggle'))
            ->assertRedirect(route('attendance.check'))
            ->assertSessionHasErrors();

        $this->assertDatabaseCount('attendance_records', 0);
    }

    public function test_p1_07_default_timezone_is_asia_kolkata_and_wfh_lead_time_respects_timezone(): void
    {
        $this->assertSame('Asia/Kolkata', config('app.timezone'));

        Carbon::setTestNow(Carbon::create(2026, 7, 10, 19, 0, 0, 'UTC')); // 2026-07-11 00:30 IST
        try {
            LeaveType::firstOrCreate(['code' => LeaveType::WORK_FROM_HOME_CODE], ['name' => 'Work From Home', 'is_paid' => false]);
            $empUser = User::factory()->create([
                'access_level' => 'employee',
                'module_permissions' => ['wfh.request'],
            ]);
            $emp = Employee::create([
                'user_id' => $empUser->id,
                'first_name' => 'IST',
                'last_name' => 'Employee',
                'email' => 'ist.emp@example.test',
                'is_active' => true,
            ]);
            EmployeeWorkInformation::create([
                'employee_id' => $emp->id,
                'timezone' => 'Asia/Kolkata',
                'is_active' => true,
            ]);

            // In IST it is already 2026-07-11, so requesting WFH for 2026-07-11 has 0 lead days -> fails regular 2-day / 1-day lead check or is recorded under IST
            $response = $this->actingAs($empUser)->post(route('work-from-home.requests.store'), [
                'from_date' => '2026-07-11',
                'to_date' => '2026-07-11',
                'description' => 'Same-day in IST',
            ]);
            // Either rejected for same-day emergency / lead time or marked non-regular; in all cases must NOT treat applied date as 2026-07-10 UTC
            $leave = LeaveRequest::where('employee_id', $emp->id)->first();
            if ($leave !== null) {
                $day = WorkFromHomeDay::where('leave_request_id', $leave->id)->firstOrFail();
                $this->assertNotSame('regular', $day->tier);
            } else {
                $response->assertSessionHasErrors();
            }
        } finally {
            Carbon::setTestNow();
        }
    }
}
