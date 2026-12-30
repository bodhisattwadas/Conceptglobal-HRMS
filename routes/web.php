<?php

use App\Http\Controllers\AttendanceApp\SpaController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\EmployeePortalController;
use App\Http\Controllers\HrAdministrationController;
use App\Http\Controllers\LeaveController;
use App\Http\Controllers\LoanController;
use App\Http\Controllers\MasterSettingController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\PayrollDeductionController;
use App\Http\Controllers\PayrollPayslipController;
use App\Http\Controllers\PayrollReimbursementController;
use App\Http\Controllers\ProjectTaskController;
use App\Http\Controllers\TimesheetController;
use App\Http\Controllers\WorkFromHomeController;
use App\Http\Middleware\EnsureActiveEmployee;
use App\Http\Middleware\EnsureAttendanceAppEnabled;
use App\Http\Middleware\EnsurePasswordChanged;
use Illuminate\Support\Facades\Route;

// Register dedicated QR Attendance subdomain routes FIRST so "/" on that host serves the PWA instead of the main HRMS dashboard.
$attendanceSubdomain = config('attendance_app.subdomain');
if (is_string($attendanceSubdomain) && $attendanceSubdomain !== '') {
    Route::domain($attendanceSubdomain)
        ->middleware([EnsureAttendanceAppEnabled::class])
        ->group(function (): void {
            Route::get('/', SpaController::class)->name('attendance-app.subdomain.spa');
            Route::get('/{any}', SpaController::class)
                ->where('any', '^(?!api/|attendance-app/|assets/|icons/|manifest\.webmanifest|sw\.js).*$')
                ->name('attendance-app.subdomain.fallback');
        });
}

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [SessionController::class, 'create'])->name('login');
    Route::post('/login', [SessionController::class, 'store'])
        ->middleware('throttle:login')
        ->name('login.store');
});

Route::post('/logout', [SessionController::class, 'destroy'])
    ->middleware(['auth', EnsureActiveEmployee::class])
    ->name('logout');

Route::middleware(['auth', EnsureActiveEmployee::class, EnsurePasswordChanged::class, 'access:employee,super_admin'])->group(function (): void {
    Route::get('/account/password', [PasswordController::class, 'edit'])->name('account.password.edit');
    Route::put('/account/password', [PasswordController::class, 'update'])->name('account.password.update');
});

Route::middleware(['auth', EnsureActiveEmployee::class, 'access:employee'])->prefix('employee')->name('employee.')->group(function (): void {
    Route::get('/password', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('/password', [PasswordController::class, 'update'])->name('password.update');

    Route::middleware([EnsurePasswordChanged::class])->group(function (): void {
        Route::get('/dashboard', [EmployeePortalController::class, 'dashboard'])->name('dashboard');
        Route::get('/profile/edit', [EmployeePortalController::class, 'editProfile'])->name('profile.edit');
        Route::put('/profile', [EmployeePortalController::class, 'updateProfile'])->name('profile.update');
        Route::get('/cv/download', [EmployeePortalController::class, 'downloadCv'])->name('cv.download');
        Route::get('/documents/{documentIndex}/download', [EmployeePortalController::class, 'downloadDocument'])
            ->whereNumber('documentIndex')
            ->name('documents.download');
        Route::get('/payslips', [EmployeePortalController::class, 'payslips'])->name('payslips.index');
        Route::get('/payslips/{payslip}', [EmployeePortalController::class, 'showPayslip'])
            ->whereNumber('payslip')
            ->name('payslips.show');
        Route::get('/payslips/{payslip}/download', [EmployeePortalController::class, 'downloadPayslip'])
            ->whereNumber('payslip')
            ->name('payslips.download');
        Route::get('/timesheets', [EmployeePortalController::class, 'timesheets'])->name('timesheets.index');
        Route::get('/timesheets/{timesheet}', [EmployeePortalController::class, 'timesheetShow'])
            ->whereNumber('timesheet')
            ->name('timesheets.show');
    });
});

Route::get('/', DashboardController::class)
    ->middleware(['auth', EnsureActiveEmployee::class, EnsurePasswordChanged::class, 'access:employee,super_admin'])
    ->name('dashboard');

Route::middleware(['auth', EnsureActiveEmployee::class, 'access:super_admin'])->group(function (): void {
    Route::get('/organization', [OrganizationController::class, 'index'])->name('organization.index');
    Route::post('/organization/companies', [OrganizationController::class, 'storeCompany'])->name('organization.companies.store');
    Route::get('/organization/companies/{company}/edit', [OrganizationController::class, 'editCompany'])->name('organization.companies.edit');
    Route::put('/organization/companies/{company}', [OrganizationController::class, 'updateCompany'])->name('organization.companies.update');
    Route::post('/organization/departments', [OrganizationController::class, 'storeDepartment'])->name('organization.departments.store');
    Route::get('/organization/departments/{department}/edit', [OrganizationController::class, 'editDepartment'])->name('organization.departments.edit');
    Route::put('/organization/departments/{department}', [OrganizationController::class, 'updateDepartment'])->name('organization.departments.update');
    Route::delete('/organization/departments/{department}', [OrganizationController::class, 'destroyDepartment'])->name('organization.departments.destroy');
    Route::post('/organization/job-positions', [OrganizationController::class, 'storeJobPosition'])->name('organization.job-positions.store');
    Route::get('/organization/job-positions/{jobPosition}/edit', [OrganizationController::class, 'editJobPosition'])->name('organization.job-positions.edit');
    Route::put('/organization/job-positions/{jobPosition}', [OrganizationController::class, 'updateJobPosition'])->name('organization.job-positions.update');
    Route::delete('/organization/job-positions/{jobPosition}', [OrganizationController::class, 'destroyJobPosition'])->name('organization.job-positions.destroy');

    Route::prefix('admin/hr')->name('hr-admin.')->group(function (): void {
        Route::get('/departments', [HrAdministrationController::class, 'departments'])->name('departments.index');
        Route::get('/employees', [HrAdministrationController::class, 'employees'])->name('employees.index');
        Route::get('/announcements/create', [HrAdministrationController::class, 'announcementCreate'])->name('announcements.create');
    });

    Route::patch('/employees/{employee}/archive', [EmployeeController::class, 'archive'])->name('employees.archive');
    Route::patch('/employees/{employee}/restore', [EmployeeController::class, 'restore'])->name('employees.restore');
    Route::post('/employees/{employee}/password-reset', [EmployeeController::class, 'resetPassword'])->name('employees.password.reset');
    Route::get('/employees/{employee}/documents/create', [EmployeeController::class, 'createDocument'])->name('employees.documents.create');
    Route::post('/employees/{employee}/documents', [EmployeeController::class, 'storeDocument'])->name('employees.documents.store');
    Route::get('/employees/{employee}/cv/download', [EmployeeController::class, 'downloadCv'])->name('employees.cv.download');
    Route::get('/employees/{employee}/documents/{documentIndex}/download', [EmployeeController::class, 'downloadDocument'])->name('employees.documents.download');
    Route::get('/employees/{employee}/timesheets', [EmployeeController::class, 'timesheets'])->name('employees.timesheets.index');
    Route::resource('employees', EmployeeController::class);
    Route::get('/employees/view/{view}', [EmployeeController::class, 'view'])->name('employees.view');
    Route::post('/employees/bulk-action', [EmployeeController::class, 'bulkAction'])->name('employees.bulk-action');

    Route::get('/loan-repayments', [LoanController::class, 'repayments'])->name('loans.repayments.index');
    Route::get('/loans/reporting', [LoanController::class, 'reporting'])->name('loans.reporting');
    Route::get('/loans/reporting/pdf', [LoanController::class, 'downloadReportingPdf'])->name('loans.reporting.pdf');
    Route::get('/loans/configuration', [LoanController::class, 'configuration'])->name('loans.configuration.edit');
    Route::post('/loans/configuration', [LoanController::class, 'updateConfiguration'])->name('loans.configuration.update');
    Route::post('/loans/bulk-delete', [LoanController::class, 'bulkDelete'])->name('loans.bulk-delete');
    Route::post('/loan-installments/{installment}/repayments', [LoanController::class, 'storeRepayment'])
        ->whereNumber('installment')
        ->name('loans.installments.repayments.store');
    Route::post('/loans/{loan}/approve', [LoanController::class, 'approve'])
        ->whereNumber('loan')
        ->name('loans.approve');
    Route::post('/loans/{loan}/refuse', [LoanController::class, 'refuse'])
        ->whereNumber('loan')
        ->name('loans.refuse');

    Route::prefix('attendance')->name('attendance.')->group(function (): void {
        Route::post('/records', [AttendanceController::class, 'storeRecord'])->name('records.store');
        Route::put('/records/{record}', [AttendanceController::class, 'updateRecord'])
            ->whereNumber('record')
            ->name('records.update');
        Route::delete('/records/{record}', [AttendanceController::class, 'destroyRecord'])
            ->whereNumber('record')
            ->name('records.destroy');
        Route::get('/devices/{device}', [AttendanceController::class, 'device'])
            ->whereNumber('device')
            ->name('device.show');
        Route::get('/reporting', [AttendanceController::class, 'reporting'])->name('reporting');
        Route::patch('/regularizations/{regularization}/approve', [AttendanceController::class, 'approveRegularization'])
            ->whereNumber('regularization')
            ->name('regularization.approve');
        Route::patch('/regularizations/{regularization}/reject', [AttendanceController::class, 'rejectRegularization'])
            ->whereNumber('regularization')
            ->name('regularization.reject');
    });

    Route::get('/leaves/types', [LeaveController::class, 'types'])->name('leaves.types');
    Route::get('/leaves/types/create', [LeaveController::class, 'createType'])->name('leaves.types.create');
    Route::post('/leaves/types', [LeaveController::class, 'storeType'])->name('leaves.types.store');
    Route::get('/leaves/types/{leaveType}/edit', [LeaveController::class, 'editType'])->name('leaves.types.edit');
    Route::put('/leaves/types/{leaveType}', [LeaveController::class, 'updateType'])->name('leaves.types.update');
    Route::delete('/leaves/types/{leaveType}', [LeaveController::class, 'destroyType'])->name('leaves.types.destroy');
    Route::get('/leaves/approvals', [LeaveController::class, 'approvals'])->name('leaves.approvals');
    Route::get('/leaves/reporting', [LeaveController::class, 'reporting'])->name('leaves.reporting');
    Route::patch('/leaves/approvals/{leaveRequest}/approve', [LeaveController::class, 'approve'])->name('leaves.approvals.approve');
    Route::patch('/leaves/approvals/{leaveRequest}/refuse', [LeaveController::class, 'refuse'])->name('leaves.approvals.refuse');
    Route::patch('/leaves/approvals/{leaveRequest}/draft', [LeaveController::class, 'markDraft'])->name('leaves.approvals.draft');
    Route::get('/leaves/settings', [LeaveController::class, 'settings'])->name('leaves.settings');
    Route::post('/leaves/settings', [LeaveController::class, 'updateSettings'])->name('leaves.settings.update');

    Route::get('/settings/master', [MasterSettingController::class, 'edit'])->name('settings.master.edit');
    Route::post('/settings/master', [MasterSettingController::class, 'update'])->name('settings.master.update');

    Route::prefix('payroll')->name('payroll.')->group(function (): void {
        Route::get('/contracts', [PayrollController::class, 'contracts'])->name('contracts.index');
        Route::get('/contracts/create', [PayrollController::class, 'createContract'])->name('contracts.create');
        Route::post('/contracts', [PayrollController::class, 'storeContract'])->name('contracts.store');
        Route::get('/salary-structures', [PayrollController::class, 'structures'])->name('structures.index');
        Route::get('/salary-structures/create', [PayrollController::class, 'createStructure'])->name('structures.create');
        Route::post('/salary-structures', [PayrollController::class, 'storeStructure'])->name('structures.store');
        Route::get('/salary-structures/{structure}/edit', [PayrollController::class, 'editStructure'])->name('structures.edit');
        Route::put('/salary-structures/{structure}', [PayrollController::class, 'updateStructure'])->name('structures.update');
        Route::get('/salary-rules', [PayrollController::class, 'rules'])->name('rules.index');
        Route::get('/salary-rules/create', [PayrollController::class, 'createRule'])->name('rules.create');
        Route::post('/salary-rules', [PayrollController::class, 'storeRule'])->name('rules.store');
        Route::get('/salary-rules/{rule}/edit', [PayrollController::class, 'editRule'])->name('rules.edit');
        Route::put('/salary-rules/{rule}', [PayrollController::class, 'updateRule'])->name('rules.update');
        Route::get('/payslips', [PayrollPayslipController::class, 'index'])->name('payslips.index');
        Route::get('/payslips/create', [PayrollPayslipController::class, 'create'])->name('payslips.create');
        Route::post('/payslips', [PayrollPayslipController::class, 'store'])->name('payslips.store');
        Route::post('/payslips/bulk-delete', [PayrollPayslipController::class, 'bulkDelete'])->name('payslips.bulk-delete');
        Route::get('/payslips/{payslip}', [PayrollPayslipController::class, 'show'])->whereNumber('payslip')->name('payslips.show');
        Route::get('/payslips/{payslip}/edit', [PayrollPayslipController::class, 'edit'])->whereNumber('payslip')->name('payslips.edit');
        Route::put('/payslips/{payslip}', [PayrollPayslipController::class, 'update'])->whereNumber('payslip')->name('payslips.update');
        Route::delete('/payslips/{payslip}', [PayrollPayslipController::class, 'destroy'])->whereNumber('payslip')->name('payslips.destroy');
        Route::post('/payslips/{payslip}/compute', [PayrollPayslipController::class, 'compute'])->whereNumber('payslip')->name('payslips.compute');
        Route::post('/payslips/{payslip}/approve', [PayrollPayslipController::class, 'approve'])->whereNumber('payslip')->name('payslips.approve');
        Route::post('/payslips/{payslip}/close', [PayrollPayslipController::class, 'close'])->whereNumber('payslip')->name('payslips.close');
        Route::get('/payslips/{payslip}/download', [PayrollController::class, 'downloadPayslip'])->whereNumber('payslip')->name('payslips.download');

        Route::get('/payslip-batches', [PayrollController::class, 'batches'])->name('batches.index');
        Route::get('/payslip-batches/create', [PayrollController::class, 'createBatch'])->name('batches.create');
        Route::post('/payslip-batches', [PayrollController::class, 'storeBatch'])->name('batches.store');
        Route::post('/payslip-batches/bulk-delete', [PayrollController::class, 'bulkDeleteBatches'])->name('batches.bulk-delete');
        Route::get('/salary-rules/{rule}', [PayrollController::class, 'rule'])->name('rules.show');
        Route::get('/payslip-batches/{batch}', [PayrollController::class, 'batch'])->whereNumber('batch')->name('batches.show');
        Route::get('/payslip-batches/{batch}/edit', [PayrollController::class, 'editBatch'])->whereNumber('batch')->name('batches.edit');
        Route::put('/payslip-batches/{batch}', [PayrollController::class, 'updateBatch'])->whereNumber('batch')->name('batches.update');
        Route::delete('/payslip-batches/{batch}', [PayrollController::class, 'destroyBatch'])->whereNumber('batch')->name('batches.destroy');
        Route::post('/payslip-batches/{batch}/compute', [PayrollController::class, 'computeBatch'])->whereNumber('batch')->name('batches.compute');
        Route::post('/payslip-batches/{batch}/approve', [PayrollController::class, 'approveBatch'])->whereNumber('batch')->name('batches.approve');
        Route::post('/payslip-batches/{batch}/close', [PayrollController::class, 'closeBatch'])->whereNumber('batch')->name('batches.close');
        Route::get('/contracts/{contract}', [PayrollController::class, 'contract'])->name('contracts.show');
        Route::get('/contribution-registers', [PayrollController::class, 'registers'])->name('registers.index');
        Route::post('/contribution-registers', [PayrollController::class, 'storeRegister'])->name('registers.store');
        Route::get('/settings', [PayrollController::class, 'settings'])->name('settings.edit');
        Route::post('/settings', [PayrollController::class, 'updateSettings'])->name('settings.update');

        Route::post('/reimbursements/{reimbursement}/approve', [PayrollReimbursementController::class, 'approve'])
            ->whereNumber('reimbursement')
            ->name('reimbursements.approve');
        Route::post('/reimbursements/{reimbursement}/refuse', [PayrollReimbursementController::class, 'refuse'])
            ->whereNumber('reimbursement')
            ->name('reimbursements.refuse');
        Route::post('/reimbursements/{reimbursement}/mark-paid', [PayrollReimbursementController::class, 'markPaid'])
            ->whereNumber('reimbursement')
            ->name('reimbursements.mark-paid');
        Route::post('/deductions', [PayrollDeductionController::class, 'store'])->name('deductions.store');
        Route::post('/deductions/{deduction}/waive', [PayrollDeductionController::class, 'waive'])
            ->whereNumber('deduction')
            ->name('deductions.waive');
        Route::delete('/deductions/{deduction}', [PayrollDeductionController::class, 'destroy'])
            ->whereNumber('deduction')
            ->name('deductions.destroy');
    });

    Route::prefix('timesheets')->name('timesheets.')->group(function (): void {
        Route::get('/', [TimesheetController::class, 'index'])->name('index');
        Route::get('/export/csv', [TimesheetController::class, 'exportCsv'])->name('export.csv');
        Route::get('/reports/employee-summary', [TimesheetController::class, 'employeeSummary'])->name('reports.employee');
        Route::get('/reports/project-summary', [TimesheetController::class, 'projectSummary'])->name('reports.project');
        Route::get('/reports/task-summary', [TimesheetController::class, 'taskSummary'])->name('reports.task');
        Route::get('/settings', [TimesheetController::class, 'settings'])->name('settings.edit');
        Route::post('/settings', [TimesheetController::class, 'updateSettings'])->name('settings.update');
        Route::post('/projects', [TimesheetController::class, 'storeProject'])->name('projects.store');
        Route::post('/projects/{project}/assignments', [TimesheetController::class, 'updateProjectAssignments'])->name('projects.assignments.update');
        Route::get('/{timesheet}', [TimesheetController::class, 'show'])->name('show');
        Route::get('/{timesheet}/edit', [TimesheetController::class, 'edit'])->name('edit');
        Route::put('/{timesheet}', [TimesheetController::class, 'update'])->name('update');
        Route::delete('/{timesheet}', [TimesheetController::class, 'destroy'])->name('destroy');
        Route::post('/{timesheet}/submit', [TimesheetController::class, 'submit'])->name('submit');
        Route::post('/{timesheet}/approve', [TimesheetController::class, 'approve'])->name('approve');
        Route::post('/{timesheet}/reject', [TimesheetController::class, 'reject'])->name('reject');
    });

    Route::prefix('work-from-home')->name('work-from-home.')->group(function (): void {
        Route::get('/approvals', [WorkFromHomeController::class, 'approvals'])->name('approvals');
        Route::get('/reporting', [WorkFromHomeController::class, 'reporting'])->name('reporting');
        Route::get('/reporting/export', [WorkFromHomeController::class, 'export'])->name('reporting.export');
        Route::post('/excess-absence', [WorkFromHomeController::class, 'recordExcessAbsence'])->name('excess-absence');
        Route::post('/requests/{leaveRequest}/cancel', [WorkFromHomeController::class, 'cancel'])
            ->whereNumber('leaveRequest')
            ->name('requests.cancel');
        Route::patch('/approvals/{leaveRequest}/approve', [WorkFromHomeController::class, 'approve'])
            ->whereNumber('leaveRequest')
            ->name('approvals.approve');
        Route::patch('/approvals/{leaveRequest}/refuse', [WorkFromHomeController::class, 'refuse'])
            ->whereNumber('leaveRequest')
            ->name('approvals.refuse');
        Route::patch('/approvals/{leaveRequest}/draft', [WorkFromHomeController::class, 'markDraft'])
            ->whereNumber('leaveRequest')
            ->name('approvals.draft');
    });

    Route::get('/projects/tasks/{task}', [ProjectTaskController::class, 'show'])->name('projects.tasks.show');
});

Route::middleware(['auth', EnsureActiveEmployee::class, EnsurePasswordChanged::class, 'access:employee,super_admin'])->group(function (): void {
    Route::prefix('attendance')->name('attendance.')->group(function (): void {
        Route::get('/check', [AttendanceController::class, 'checkInOut'])->name('check');
        Route::post('/toggle', [AttendanceController::class, 'toggle'])->name('toggle');
        Route::get('/records', [AttendanceController::class, 'records'])->name('records');
        Route::get('/regularizations/{regularization}', [AttendanceController::class, 'regularization'])
            ->whereNumber('regularization')
            ->name('regularization.show');
    });

    Route::prefix('payroll')->name('payroll.')->group(function (): void {
        Route::get('/loans', [LoanController::class, 'index'])->name('loans.index');
        Route::get('/deductions', [PayrollDeductionController::class, 'index'])->name('deductions.index');

        Route::get('/reimbursements', [PayrollReimbursementController::class, 'index'])->name('reimbursements.index');
        Route::get('/reimbursements/create', [PayrollReimbursementController::class, 'create'])->name('reimbursements.create');
        Route::post('/reimbursements', [PayrollReimbursementController::class, 'store'])->name('reimbursements.store');
        Route::get('/reimbursements/{reimbursement}', [PayrollReimbursementController::class, 'show'])
            ->whereNumber('reimbursement')
            ->name('reimbursements.show');
        Route::get('/reimbursements/{reimbursement}/download', [PayrollReimbursementController::class, 'download'])
            ->whereNumber('reimbursement')
            ->name('reimbursements.download');
        Route::delete('/reimbursements/{reimbursement}', [PayrollReimbursementController::class, 'destroy'])
            ->whereNumber('reimbursement')
            ->name('reimbursements.destroy');
    });

    Route::get('/loans', [LoanController::class, 'index'])->name('loans.index');
    Route::get('/loans/create', [LoanController::class, 'create'])->name('loans.create');
    Route::post('/loans', [LoanController::class, 'store'])->name('loans.store');
    Route::get('/loans/{loan}/edit', [LoanController::class, 'edit'])
        ->whereNumber('loan')
        ->name('loans.edit');
    Route::put('/loans/{loan}', [LoanController::class, 'update'])
        ->whereNumber('loan')
        ->name('loans.update');
    Route::delete('/loans/{loan}', [LoanController::class, 'destroy'])
        ->whereNumber('loan')
        ->name('loans.destroy');
    Route::get('/loans/{loan}/report/pdf', [LoanController::class, 'downloadLoanReportPdf'])
        ->whereNumber('loan')
        ->name('loans.report.pdf');
    Route::get('/loans/{loan}', [LoanController::class, 'show'])
        ->whereNumber('loan')
        ->name('loans.show');
    Route::post('/loans/{loan}/compute-installments', [LoanController::class, 'computeInstallments'])
        ->whereNumber('loan')
        ->name('loans.compute-installments');
    Route::post('/loans/{loan}/submit', [LoanController::class, 'submit'])
        ->whereNumber('loan')
        ->name('loans.submit');
    Route::post('/loans/{loan}/cancel', [LoanController::class, 'cancel'])
        ->whereNumber('loan')
        ->name('loans.cancel');

    Route::prefix('leaves')->name('leaves.')->group(function (): void {
        Route::get('/my', [LeaveController::class, 'myLeaves'])->name('my');
        Route::get('/requests', [LeaveController::class, 'requests'])->name('requests');
        Route::get('/requests/create', [LeaveController::class, 'createRequest'])->name('requests.create');
        Route::post('/requests', [LeaveController::class, 'storeRequest'])->name('requests.store');
        Route::get('/requests/{leaveRequest}', [LeaveController::class, 'showRequest'])
            ->whereNumber('leaveRequest')
            ->name('requests.show');
        Route::get('/requests/{leaveRequest}/edit', [LeaveController::class, 'editRequest'])
            ->whereNumber('leaveRequest')
            ->name('requests.edit');
        Route::put('/requests/{leaveRequest}', [LeaveController::class, 'updateRequest'])
            ->whereNumber('leaveRequest')
            ->name('requests.update');
        Route::post('/requests/{leaveRequest}/submit', [LeaveController::class, 'submitRequest'])
            ->whereNumber('leaveRequest')
            ->name('requests.submit');
        Route::delete('/requests/{leaveRequest}', [LeaveController::class, 'destroyRequest'])
            ->whereNumber('leaveRequest')
            ->name('requests.destroy');
    });

    Route::prefix('work-from-home')->name('work-from-home.')->group(function (): void {
        Route::get('/requests', [WorkFromHomeController::class, 'requests'])->name('requests');
        Route::get('/my-requests', [WorkFromHomeController::class, 'myRequests'])->name('my-requests');
        Route::get('/requests/create', [WorkFromHomeController::class, 'create'])->name('requests.create');
        Route::post('/requests', [WorkFromHomeController::class, 'store'])->name('requests.store');
        Route::get('/requests/{leaveRequest}', [WorkFromHomeController::class, 'show'])
            ->whereNumber('leaveRequest')
            ->name('requests.show');
        Route::get('/requests/{leaveRequest}/edit', [WorkFromHomeController::class, 'edit'])
            ->whereNumber('leaveRequest')
            ->name('requests.edit');
        Route::put('/requests/{leaveRequest}', [WorkFromHomeController::class, 'update'])
            ->whereNumber('leaveRequest')
            ->name('requests.update');
        Route::delete('/requests/{leaveRequest}', [WorkFromHomeController::class, 'destroy'])
            ->whereNumber('leaveRequest')
            ->name('requests.destroy');
        Route::post('/requests/{leaveRequest}/submit', [WorkFromHomeController::class, 'submit'])
            ->whereNumber('leaveRequest')
            ->name('requests.submit');
        Route::post('/requests/{leaveRequest}/withdraw', [WorkFromHomeController::class, 'withdraw'])
            ->whereNumber('leaveRequest')
            ->name('requests.withdraw');
    });
});

require __DIR__.'/attendance_app.php';
