<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
use App\Models\WorkFromHomeDay;
use App\Services\AuditLogger;
use App\Services\LeaveBalanceService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LeaveController extends Controller
{
    public function __construct(
        private readonly LeaveBalanceService $leaveBalance,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function myLeaves(Request $request): View
    {
        $year = $this->resolveFinancialYear($request);
        $user = $request->user();
        $isSuperAdmin = $user?->isSuperAdmin() ?? false;

        if (! $isSuperAdmin) {
            $employee = $user?->employee;
            abort_unless($employee, 403, 'No employee profile is linked to your user account.');
            $employees = collect();
        } else {
            $employees = Employee::active()->orderBy('first_name')->orderBy('last_name')->get();
            $requestedEmployeeId = $request->integer('employee_id');
            $employee = $requestedEmployeeId > 0 ? Employee::find($requestedEmployeeId) : null;
            $employee ??= $user?->employee ?? $employees->first();
        }

        $balanceSummary = null;
        $history = collect();

        if ($employee) {
            $balanceSummary = $this->leaveBalance->balanceSummary($employee, $year);
            $balanceSummary['annualEntitlement'] = $balanceSummary['entitlement'];
            $history = $this->leaveBalance->leaveHistory($employee, $year);
        }

        return view('leaves.my', [
            'employee' => $employee,
            'balanceSummary' => $balanceSummary,
            'history' => $history,
            'year' => $year,
            'employees' => $employees,
            'settings' => $this->leaveSettings(),
        ]);
    }

    public function types(Request $request): View
    {
        $search = $request->string('search')->trim()->toString();

        return view('leaves.types', [
            'types' => LeaveType::query()
                ->withCount('leaveRequests')
                ->when($search !== '', fn ($query) => $query->where('name', 'like', "%{$search}%"))
                ->orderByRaw("CASE name WHEN 'Paid Time Off' THEN 1 WHEN 'Sick Time Off' THEN 2 WHEN 'Casual Leave' THEN 3 WHEN 'Compensatory Days' THEN 4 WHEN 'Unpaid Leave' THEN 5 WHEN 'Maternity Leave' THEN 6 WHEN 'Paternity Leave' THEN 7 WHEN 'Bereavement Leave' THEN 8 WHEN 'Work From Home' THEN 9 ELSE 99 END")
                ->orderBy('name')
                ->paginate(20)
                ->withQueryString(),
            'search' => $search,
        ]);
    }

    public function createType(): View
    {
        return view('leaves.type-form', [
            'type' => new LeaveType([
                'approval' => 'By Employee Manager',
                'color' => '#6f5b9a',
                'is_paid' => true,
                'default_days' => 12,
            ]),
        ]);
    }

    public function storeType(Request $request): RedirectResponse
    {
        $data = $this->validateLeaveType($request);

        LeaveType::create($data);

        return redirect()->route('leaves.types')->with('status', 'Time off type created.');
    }

    public function editType(LeaveType $leaveType): View
    {
        return view('leaves.type-form', [
            'type' => $leaveType,
        ]);
    }

    public function updateType(Request $request, LeaveType $leaveType): RedirectResponse
    {
        $leaveType->update($this->validateLeaveType($request, $leaveType));

        return redirect()->route('leaves.types')->with('status', 'Time off type updated.');
    }

    public function destroyType(LeaveType $leaveType): RedirectResponse
    {
        if ($leaveType->leaveRequests()->exists()) {
            return back()->withErrors(['type' => 'This time off type is used by leave requests and cannot be deleted.']);
        }

        $leaveType->delete();

        return redirect()->route('leaves.types')->with('status', 'Time off type deleted.');
    }

    public function requests(Request $request): View
    {
        $status = $request->string('status')->toString();
        $year = $this->resolveFinancialYear($request);
        [$fyStart, $fyEnd] = $this->leaveBalance->financialYearBounds($year);
        $user = $request->user();
        $isSuperAdmin = $user?->isSuperAdmin() ?? false;
        $scopedEmployee = null;

        if (! $isSuperAdmin) {
            $scopedEmployee = $user?->employee;
            abort_unless($scopedEmployee, 403, 'No employee profile is linked to your user account.');
        }

        $requests = LeaveRequest::with('employee', 'leaveType', 'company')
            ->notWorkFromHome()
            ->when($scopedEmployee, fn ($query) => $query->where('employee_id', $scopedEmployee->id))
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->whereDate('from_date', '>=', $fyStart->toDateString())
            ->whereDate('from_date', '<=', $fyEnd->toDateString())
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $requests->getCollection()->transform(function (LeaveRequest $leaveRequest) use ($year): LeaveRequest {
            $balance = $leaveRequest->employee
                ? $this->employeeBalanceRow($leaveRequest->employee, $year)
                : ['remaining' => 0, 'deducted_leave_days' => 0];

            $leaveRequest->setAttribute('current_remaining_leave_days', $balance['remaining']);
            $leaveRequest->setAttribute('current_deducted_leave_days', $balance['deducted_leave_days'] ?? 0);

            return $leaveRequest;
        });

        return view('leaves.requests', [
            'requests' => $requests,
            'status' => $status,
            'year' => $year,
            'settings' => $this->leaveSettings(),
            'summary' => $this->leaveRequestSummary($year, $status, $scopedEmployee),
        ]);
    }

    public function approvals(Request $request): View
    {
        return $this->requests($request);
    }

    public function reporting(Request $request): View
    {
        $year = $this->resolveFinancialYear($request);
        [$fyStart, $fyEnd] = $this->leaveBalance->financialYearBounds($year);
        $employees = Employee::active()->orderBy('first_name')->get();
        $employeeBalances = $employees->map(fn (Employee $employee) => $this->employeeBalanceRow($employee, $year));
        $approvedRequests = LeaveRequest::with('employee', 'leaveType')
            ->notWorkFromHome()
            ->where('status', 'approved')
            ->whereDate('from_date', '>=', $fyStart->toDateString())
            ->whereDate('from_date', '<=', $fyEnd->toDateString())
            ->get();

        return view('leaves.reporting', [
            'year' => $year,
            'settings' => $this->leaveSettings(),
            'summary' => $this->leaveSummary($year, $employeeBalances),
            'employeeBalances' => $employeeBalances,
            'monthlyUsage' => $this->monthlyUsage($approvedRequests),
            'recentApproved' => $approvedRequests->sortByDesc('approved_at')->take(15)->values(),
        ]);
    }

    public function createRequest(): View
    {
        $request = request();
        $year = $this->resolveFinancialYear($request);
        $user = $request->user();
        $isSuperAdmin = $user?->isSuperAdmin() ?? false;

        if (! $isSuperAdmin) {
            $ownEmployee = $user?->employee?->loadMissing('workInformation');
            abort_unless($ownEmployee, 403, 'No employee profile is linked to your user account.');
            $employees = collect([$ownEmployee]);
            $selectedEmployeeId = $ownEmployee->id;
            $ownCompanyId = $ownEmployee->workInformation?->company_id;
            $companies = $ownCompanyId
                ? Company::whereKey($ownCompanyId)->orderBy('name')->get()
                : collect();
        } else {
            $employees = Employee::with('workInformation')->active()->orderBy('first_name')->get();
            $selectedEmployeeId = (int) $request->integer('employee_id', $employees->first()?->id);
            $companies = Company::orderBy('name')->get();
        }

        return view('leaves.create-request', [
            'employees' => $employees,
            'employeeBalances' => $employees->mapWithKeys(fn (Employee $employee) => [$employee->id => $this->employeeBalanceRow($employee, $year)]),
            'selectedEmployeeId' => $selectedEmployeeId,
            'year' => $year,
            'types' => LeaveType::query()
                ->where(fn ($query) => $query->whereNull('code')->where('name', '!=', 'Work From Home'))
                ->orWhere(fn ($query) => $query->whereNotNull('code')->where('code', '!=', LeaveType::WORK_FROM_HOME_CODE))
                ->orderBy('name')->get(),
            'companies' => $companies,
            'settings' => $this->leaveSettings(),
            'isSuperAdmin' => $isSuperAdmin,
        ]);
    }

    public function storeRequest(Request $request): RedirectResponse
    {
        $user = $request->user();
        $isSuperAdmin = $user?->isSuperAdmin() ?? false;
        $ownEmployee = null;

        if (! $isSuperAdmin) {
            $ownEmployee = $user?->employee?->loadMissing('workInformation');
            abort_unless($ownEmployee, 403, 'No employee profile is linked to your user account.');
        }

        $data = $request->validate([
            'employee_id' => $isSuperAdmin ? ['required', 'exists:employees,id'] : ['nullable'],
            'leave_type_id' => ['required', 'exists:leave_types,id'],
            'company_id' => $isSuperAdmin ? ['nullable', 'exists:companies,id'] : ['nullable'],
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
            'description' => ['nullable', 'string'],
        ]);

        if (! $isSuperAdmin && $ownEmployee) {
            $data['employee_id'] = $ownEmployee->id;
            $data['company_id'] = $ownEmployee->workInformation?->company_id;
        }

        $leaveType = LeaveType::findOrFail($data['leave_type_id']);
        if ($leaveType->isWorkFromHome()) {
            throw ValidationException::withMessages([
                'leave_type_id' => 'Use the Work From Home module to create this request.',
            ]);
        }

        $timezone = $this->businessTimezone();
        $fromCarbon = Carbon::parse($data['from_date'], $timezone)->startOfDay();
        $toCarbon = Carbon::parse($data['to_date'], $timezone)->startOfDay();
        $fromDate = $fromCarbon->toDateString();
        $toDate = $toCarbon->toDateString();

        $weekendErrors = [];
        if ($fromCarbon->isWeekend()) {
            $weekendErrors['from_date'] = 'Saturdays and Sundays are excluded from leave requests. Please select a weekday (Monday to Friday).';
        }
        if ($toCarbon->isWeekend()) {
            $weekendErrors['to_date'] = 'Saturdays and Sundays are excluded from leave requests. Please select a weekday (Monday to Friday).';
        }
        if ($weekendErrors !== []) {
            throw ValidationException::withMessages($weekendErrors);
        }

        $days = $this->durationDays($fromDate, $toDate);
        if ($days <= 0) {
            throw ValidationException::withMessages([
                'from_date' => 'Please select at least one working day (Monday to Friday). Saturdays and Sundays are excluded from leave requests.',
            ]);
        }

        $year = $this->leaveBalance->financialYearForDate($fromCarbon);
        $settings = $this->leaveSettings();

        $requestModel = DB::transaction(function () use ($request, $data, $leaveType, $fromDate, $toDate, $days, $year, $settings): LeaveRequest {
            $employee = Employee::query()->lockForUpdate()->findOrFail($data['employee_id']);

            $hasLeaveOverlap = LeaveRequest::query()
                ->where('employee_id', $employee->id)
                ->whereIn('status', ['to_approve', 'approved'])
                ->whereDate('from_date', '<=', $toDate)
                ->whereDate('to_date', '>=', $fromDate)
                ->exists();

            if ($hasLeaveOverlap) {
                throw ValidationException::withMessages([
                    'from_date' => 'These dates overlap an existing pending or approved leave or Work From Home request.',
                ]);
            }

            $hasWfhDayOverlap = WorkFromHomeDay::query()
                ->where('employee_id', $employee->id)
                ->whereIn('status', ['intimated', 'to_approve', 'approved'])
                ->whereDate('wfh_date', '>=', $fromDate)
                ->whereDate('wfh_date', '<=', $toDate)
                ->exists();

            if ($hasWfhDayOverlap) {
                throw ValidationException::withMessages([
                    'from_date' => 'These dates overlap an existing Work From Home request.',
                ]);
            }

            $remaining = $this->remainingLeaveDays($employee, $year);

            if ($leaveType->is_paid && $days > $remaining) {
                throw ValidationException::withMessages([
                    'from_date' => "This employee has only {$remaining} leave day(s) remaining for {$this->leaveBalance->financialYearLabel($year)}.",
                ]);
            }

            $status = $settings->approval_required ? 'to_approve' : 'approved';
            $now = $this->businessNow();

            return LeaveRequest::create([
                ...$data,
                'employee_id' => $employee->id,
                'duration_days' => $days,
                'duration_hours' => $days * 8,
                'remaining_legal_leaves' => $leaveType->is_paid ? max(0, $remaining - ($status === 'approved' ? $days : 0)) : $remaining,
                'status' => $status,
                'requested_at' => $now,
                'approved_at' => $status === 'approved' ? $now : null,
                'approved_by' => $status === 'approved' ? $this->actorName() : null,
                'approved_ip' => $status === 'approved' ? $request->ip() : null,
            ]);
        });

        return redirect()->route('leaves.requests.show', $requestModel)->with('status', 'Leave request created.');
    }

    public function showRequest(Request $request, LeaveRequest $leaveRequest): View
    {
        abort_if($leaveRequest->isWorkFromHome(), 404);

        $user = $request->user();
        if (! ($user?->isSuperAdmin() ?? false)) {
            $ownEmployee = $user?->employee;
            abort_unless($ownEmployee && (int) $leaveRequest->employee_id === (int) $ownEmployee->id, 403);
        }

        $leaveRequest->load('employee', 'leaveType', 'company', 'pendingWorks');
        $year = $this->leaveBalance->financialYearForDate($leaveRequest->from_date);

        return view('leaves.request-show', [
            'leaveRequest' => $leaveRequest,
            'settings' => $this->leaveSettings(),
            'balance' => $this->employeeBalanceRow($leaveRequest->employee, $year, $leaveRequest),
        ]);
    }

    public function editRequest(Request $request, LeaveRequest $leaveRequest): View
    {
        abort_if($leaveRequest->isWorkFromHome(), 404);

        $user = $request->user();
        $isSuperAdmin = $user?->isSuperAdmin() ?? false;
        $ownEmployee = null;

        if (! $isSuperAdmin) {
            $ownEmployee = $user?->employee?->loadMissing('workInformation');
            abort_unless($ownEmployee && (int) $leaveRequest->employee_id === (int) $ownEmployee->id, 403);
            abort_unless(in_array($leaveRequest->status, ['draft', 'to_approve'], true), 403, 'Only draft or pending leave requests can be edited.');
        }

        $leaveRequest->loadMissing('employee', 'leaveType', 'company');
        $year = $this->leaveBalance->financialYearForDate($leaveRequest->from_date ?? $this->businessNow());

        if (! $isSuperAdmin && $ownEmployee) {
            $employees = collect([$ownEmployee]);
            $ownCompanyId = $ownEmployee->workInformation?->company_id;
            $companies = $ownCompanyId
                ? Company::whereKey($ownCompanyId)->orderBy('name')->get()
                : collect();
        } else {
            $employees = Employee::with('workInformation')
                ->where(fn ($query) => $query->active()->orWhereKey($leaveRequest->employee_id))
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->get();
            $companies = Company::orderBy('name')->get();
        }

        $types = LeaveType::query()
            ->where(fn ($query) => $query->whereNull('code')->where('name', '!=', 'Work From Home'))
            ->orWhere(fn ($query) => $query->whereNotNull('code')->where('code', '!=', LeaveType::WORK_FROM_HOME_CODE))
            ->orderBy('name')
            ->get();

        return view('leaves.edit-request', [
            'leaveRequest' => $leaveRequest,
            'employees' => $employees,
            'employeeBalances' => $employees->mapWithKeys(fn (Employee $employee) => [
                $employee->id => $this->employeeBalanceRow(
                    $employee,
                    $year,
                    $employee->id === $leaveRequest->employee_id ? $leaveRequest : null
                ),
            ]),
            'year' => $year,
            'types' => $types,
            'companies' => $companies,
            'settings' => $this->leaveSettings(),
            'isSuperAdmin' => $isSuperAdmin,
        ]);
    }

    public function updateRequest(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        abort_if($leaveRequest->isWorkFromHome(), 404);

        $user = $request->user();
        $isSuperAdmin = $user?->isSuperAdmin() ?? false;
        $ownEmployee = null;

        if (! $isSuperAdmin) {
            $ownEmployee = $user?->employee?->loadMissing('workInformation');
            abort_unless($ownEmployee && (int) $leaveRequest->employee_id === (int) $ownEmployee->id, 403);
            abort_unless(in_array($leaveRequest->status, ['draft', 'to_approve'], true), 403, 'Only draft or pending leave requests can be edited.');
        }

        $data = $request->validate([
            'employee_id' => $isSuperAdmin ? ['required', 'exists:employees,id'] : ['nullable'],
            'leave_type_id' => ['required', 'exists:leave_types,id'],
            'company_id' => $isSuperAdmin ? ['nullable', 'exists:companies,id'] : ['nullable'],
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
            'description' => ['nullable', 'string'],
        ]);

        if (! $isSuperAdmin && $ownEmployee) {
            $data['employee_id'] = $ownEmployee->id;
            $data['company_id'] = $ownEmployee->workInformation?->company_id;
        }

        $leaveType = LeaveType::findOrFail($data['leave_type_id']);
        if ($leaveType->isWorkFromHome()) {
            throw ValidationException::withMessages([
                'leave_type_id' => 'Use the Work From Home module to update this request.',
            ]);
        }

        $timezone = $this->businessTimezone();
        $fromCarbon = Carbon::parse($data['from_date'], $timezone)->startOfDay();
        $toCarbon = Carbon::parse($data['to_date'], $timezone)->startOfDay();
        $fromDate = $fromCarbon->toDateString();
        $toDate = $toCarbon->toDateString();

        $weekendErrors = [];
        if ($fromCarbon->isWeekend()) {
            $weekendErrors['from_date'] = 'Saturdays and Sundays are excluded from leave requests. Please select a weekday (Monday to Friday).';
        }
        if ($toCarbon->isWeekend()) {
            $weekendErrors['to_date'] = 'Saturdays and Sundays are excluded from leave requests. Please select a weekday (Monday to Friday).';
        }
        if ($weekendErrors !== []) {
            throw ValidationException::withMessages($weekendErrors);
        }

        $days = $this->durationDays($fromDate, $toDate);
        if ($days <= 0) {
            throw ValidationException::withMessages([
                'from_date' => 'Please select at least one working day (Monday to Friday). Saturdays and Sundays are excluded from leave requests.',
            ]);
        }

        $year = $this->leaveBalance->financialYearForDate($fromCarbon);

        DB::transaction(function () use ($request, $leaveRequest, $isSuperAdmin, $ownEmployee, $data, $leaveType, $fromDate, $toDate, $days, $year): void {
            $locked = LeaveRequest::query()->lockForUpdate()->findOrFail($leaveRequest->id);
            abort_if($locked->isWorkFromHome(), 404);

            if (! $isSuperAdmin) {
                abort_unless($ownEmployee && (int) $locked->employee_id === (int) $ownEmployee->id, 403);
                abort_unless(in_array($locked->status, ['draft', 'to_approve'], true), 403, 'Only draft or pending leave requests can be edited.');
            }

            $employee = Employee::query()->lockForUpdate()->findOrFail($data['employee_id']);

            $hasLeaveOverlap = LeaveRequest::query()
                ->where('employee_id', $employee->id)
                ->whereKeyNot($locked->id)
                ->whereIn('status', ['to_approve', 'approved'])
                ->whereDate('from_date', '<=', $toDate)
                ->whereDate('to_date', '>=', $fromDate)
                ->exists();

            if ($hasLeaveOverlap) {
                throw ValidationException::withMessages([
                    'from_date' => 'These dates overlap an existing pending or approved leave or Work From Home request.',
                ]);
            }

            $hasWfhDayOverlap = WorkFromHomeDay::query()
                ->where('employee_id', $employee->id)
                ->whereIn('status', ['intimated', 'to_approve', 'approved'])
                ->whereDate('wfh_date', '>=', $fromDate)
                ->whereDate('wfh_date', '<=', $toDate)
                ->exists();

            if ($hasWfhDayOverlap) {
                throw ValidationException::withMessages([
                    'from_date' => 'These dates overlap an existing Work From Home request.',
                ]);
            }

            $remaining = $this->remainingLeaveDays($employee, $year, $locked);

            if ($leaveType->is_paid && $days > $remaining) {
                throw ValidationException::withMessages([
                    'from_date' => "This employee has only {$remaining} leave day(s) remaining for {$this->leaveBalance->financialYearLabel($year)}.",
                ]);
            }

            $oldValues = [
                'employee_id' => $locked->employee_id,
                'leave_type_id' => $locked->leave_type_id,
                'company_id' => $locked->company_id,
                'from_date' => $locked->from_date?->toDateString(),
                'to_date' => $locked->to_date?->toDateString(),
                'duration_days' => (float) $locked->duration_days,
                'description' => $locked->description,
                'status' => $locked->status,
            ];

            $locked->update([
                'employee_id' => $employee->id,
                'leave_type_id' => $leaveType->id,
                'company_id' => $data['company_id'] ?? null,
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'duration_days' => $days,
                'duration_hours' => $days * 8,
                'remaining_legal_leaves' => $leaveType->is_paid ? max(0, $remaining - ($locked->status === 'approved' ? $days : 0)) : $remaining,
                'description' => $data['description'] ?? null,
            ]);

            $this->auditLogger->log(
                'leave.updated',
                $locked,
                $oldValues,
                [
                    'employee_id' => $locked->employee_id,
                    'leave_type_id' => $locked->leave_type_id,
                    'company_id' => $locked->company_id,
                    'from_date' => $fromDate,
                    'to_date' => $toDate,
                    'duration_days' => $days,
                    'description' => $locked->description,
                    'status' => $locked->status,
                ],
                $request
            );
        });

        return redirect()->route('leaves.requests.show', $leaveRequest)->with('status', 'Leave request updated.');
    }

    public function submitRequest(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        abort_if($leaveRequest->isWorkFromHome(), 404);

        $user = $request->user();
        $isSuperAdmin = $user?->isSuperAdmin() ?? false;
        $ownEmployee = null;

        if (! $isSuperAdmin) {
            $ownEmployee = $user?->employee;
            abort_unless($ownEmployee && (int) $leaveRequest->employee_id === (int) $ownEmployee->id, 403);
            abort_unless($leaveRequest->status === 'draft', 403, 'Only draft leave requests can be submitted.');
        }

        $settings = $this->leaveSettings();
        $timezone = $this->businessTimezone();

        DB::transaction(function () use ($request, $leaveRequest, $isSuperAdmin, $ownEmployee, $settings, $timezone): void {
            $locked = LeaveRequest::query()->with('leaveType')->lockForUpdate()->findOrFail($leaveRequest->id);
            abort_if($locked->isWorkFromHome(), 404);

            if (! $isSuperAdmin) {
                abort_unless($ownEmployee && (int) $locked->employee_id === (int) $ownEmployee->id, 403);
                abort_unless($locked->status === 'draft', 403, 'Only draft leave requests can be submitted.');
            } elseif ($locked->status !== 'draft') {
                throw ValidationException::withMessages([
                    'leave' => "Only draft leave requests can be submitted (current status: {$locked->status}).",
                ]);
            }

            if ($locked->leaveType?->isWorkFromHome()) {
                throw ValidationException::withMessages([
                    'leave_type_id' => 'Use the Work From Home module to submit this request.',
                ]);
            }

            $employee = Employee::query()->lockForUpdate()->findOrFail($locked->employee_id);

            $fromCarbon = Carbon::parse($locked->from_date->toDateString(), $timezone)->startOfDay();
            $toCarbon = Carbon::parse($locked->to_date->toDateString(), $timezone)->startOfDay();
            $fromDate = $fromCarbon->toDateString();
            $toDate = $toCarbon->toDateString();

            $weekendErrors = [];
            if ($fromCarbon->isWeekend()) {
                $weekendErrors['from_date'] = 'Saturdays and Sundays are excluded from leave requests. Please select a weekday (Monday to Friday).';
            }
            if ($toCarbon->isWeekend()) {
                $weekendErrors['to_date'] = 'Saturdays and Sundays are excluded from leave requests. Please select a weekday (Monday to Friday).';
            }
            if ($weekendErrors !== []) {
                throw ValidationException::withMessages($weekendErrors);
            }

            $days = $this->durationDays($fromDate, $toDate);
            if ($days <= 0) {
                throw ValidationException::withMessages([
                    'from_date' => 'Please select at least one working day (Monday to Friday). Saturdays and Sundays are excluded from leave requests.',
                ]);
            }

            $hasLeaveOverlap = LeaveRequest::query()
                ->where('employee_id', $employee->id)
                ->whereKeyNot($locked->id)
                ->whereIn('status', ['to_approve', 'approved'])
                ->whereDate('from_date', '<=', $toDate)
                ->whereDate('to_date', '>=', $fromDate)
                ->exists();

            if ($hasLeaveOverlap) {
                throw ValidationException::withMessages([
                    'from_date' => 'These dates overlap an existing pending or approved leave or Work From Home request.',
                ]);
            }

            $hasWfhDayOverlap = WorkFromHomeDay::query()
                ->where('employee_id', $employee->id)
                ->whereIn('status', ['intimated', 'to_approve', 'approved'])
                ->whereDate('wfh_date', '>=', $fromDate)
                ->whereDate('wfh_date', '<=', $toDate)
                ->exists();

            if ($hasWfhDayOverlap) {
                throw ValidationException::withMessages([
                    'from_date' => 'These dates overlap an existing Work From Home request.',
                ]);
            }

            $year = $this->leaveBalance->financialYearForDate($fromCarbon);
            $remaining = $this->remainingLeaveDays($employee, $year, $locked);

            if ($locked->leaveType?->is_paid && $days > $remaining) {
                throw ValidationException::withMessages([
                    'from_date' => "This employee has only {$remaining} leave day(s) remaining for {$this->leaveBalance->financialYearLabel($year)}.",
                ]);
            }

            $newStatus = $settings->approval_required ? 'to_approve' : 'approved';
            $now = $this->businessNow();

            $locked->update([
                'duration_days' => $days,
                'duration_hours' => $days * 8,
                'remaining_legal_leaves' => $locked->leaveType?->is_paid ? max(0, $remaining - ($newStatus === 'approved' ? $days : 0)) : $remaining,
                'status' => $newStatus,
                'requested_at' => $now,
                'approved_at' => $newStatus === 'approved' ? $now : null,
                'approved_by' => $newStatus === 'approved' ? $this->actorName() : null,
                'approved_ip' => $newStatus === 'approved' ? $request->ip() : null,
                'refused_at' => null,
                'refused_by' => null,
                'refused_ip' => null,
            ]);

            $this->auditLogger->log(
                'leave.submitted',
                $locked,
                ['status' => 'draft'],
                ['status' => $newStatus, 'duration_days' => $days],
                $request
            );
        });

        return redirect()->route('leaves.requests.show', $leaveRequest)->with('status', 'Leave request submitted.');
    }

    public function destroyRequest(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        abort_if($leaveRequest->isWorkFromHome(), 404);

        $user = $request->user();
        $isSuperAdmin = $user?->isSuperAdmin() ?? false;
        $ownEmployee = null;

        if (! $isSuperAdmin) {
            $ownEmployee = $user?->employee;
            abort_unless($ownEmployee && (int) $leaveRequest->employee_id === (int) $ownEmployee->id, 403);
            abort_unless(in_array($leaveRequest->status, ['draft', 'to_approve', 'refused'], true), 403, 'Approved leave requests cannot be deleted.');
        }

        DB::transaction(function () use ($request, $leaveRequest, $isSuperAdmin, $ownEmployee): void {
            $locked = LeaveRequest::query()->with('leaveType')->lockForUpdate()->findOrFail($leaveRequest->id);
            abort_if($locked->isWorkFromHome(), 404);

            if (! $isSuperAdmin) {
                abort_unless($ownEmployee && (int) $locked->employee_id === (int) $ownEmployee->id, 403);
                abort_unless(in_array($locked->status, ['draft', 'to_approve', 'refused'], true), 403, 'Approved leave requests cannot be deleted.');
            }

            $oldValues = [
                'employee_id' => $locked->employee_id,
                'leave_type_id' => $locked->leave_type_id,
                'from_date' => $locked->from_date?->toDateString(),
                'to_date' => $locked->to_date?->toDateString(),
                'duration_days' => (float) $locked->duration_days,
                'status' => $locked->status,
            ];

            $locked->pendingWorks()->delete();
            $locked->delete();

            $this->auditLogger->log('leave.deleted', $locked, $oldValues, null, $request);
        });

        return redirect()->route('leaves.requests')->with('status', 'Leave request deleted.');
    }

    public function approve(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        abort_if($leaveRequest->isWorkFromHome(), 404);
        if ($request->user() && ! $request->user()->isSuperAdmin()) {
            abort(403);
        }

        DB::transaction(function () use ($request, $leaveRequest): void {
            $employee = Employee::query()->lockForUpdate()->findOrFail($leaveRequest->employee_id);
            $locked = LeaveRequest::query()
                ->with('leaveType')
                ->lockForUpdate()
                ->findOrFail($leaveRequest->id);

            abort_if($locked->isWorkFromHome(), 404);

            if ($locked->status !== 'to_approve') {
                throw ValidationException::withMessages([
                    'leave' => "Only requests pending approval can be approved (current status: {$locked->status}).",
                ]);
            }

            $fromDate = $locked->from_date->toDateString();
            $toDate = $locked->to_date->toDateString();

            $hasApprovedOverlap = LeaveRequest::query()
                ->where('employee_id', $employee->id)
                ->whereKeyNot($locked->id)
                ->where('status', 'approved')
                ->whereDate('from_date', '<=', $toDate)
                ->whereDate('to_date', '>=', $fromDate)
                ->exists();

            if ($hasApprovedOverlap) {
                throw ValidationException::withMessages([
                    'leave' => 'Cannot approve because these dates overlap an existing approved leave or Work From Home request.',
                ]);
            }

            $hasWfhDayOverlap = WorkFromHomeDay::query()
                ->where('employee_id', $employee->id)
                ->whereIn('status', ['intimated', 'to_approve', 'approved'])
                ->whereDate('wfh_date', '>=', $fromDate)
                ->whereDate('wfh_date', '<=', $toDate)
                ->exists();

            if ($hasWfhDayOverlap) {
                throw ValidationException::withMessages([
                    'leave' => 'Cannot approve because these dates overlap an active Work From Home day.',
                ]);
            }

            $year = $this->leaveBalance->financialYearForDate($locked->from_date);
            $remaining = $this->remainingLeaveDays($employee, $year, $locked);

            if ($locked->leaveType->is_paid && (float) $locked->duration_days > $remaining) {
                throw ValidationException::withMessages([
                    'leave' => "Cannot approve. Only {$remaining} leave day(s) remain for {$this->leaveBalance->financialYearLabel($year)}.",
                ]);
            }

            $oldStatus = $locked->status;
            $now = $this->businessNow();

            $locked->update([
                'status' => 'approved',
                'remaining_legal_leaves' => $locked->leaveType->is_paid ? max(0, $remaining - (float) $locked->duration_days) : $remaining,
                'approved_at' => $now,
                'approved_by' => $this->actorName(),
                'approved_ip' => $request->ip(),
                'refused_at' => null,
                'refused_by' => null,
                'refused_ip' => null,
            ]);

            $this->auditLogger->log(
                'leave.approved',
                $locked,
                ['status' => $oldStatus],
                ['status' => 'approved', 'duration_days' => (float) $locked->duration_days],
                $request
            );
        });

        return back()->with('status', 'Leave request approved.');
    }

    public function refuse(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        abort_if($leaveRequest->isWorkFromHome(), 404);
        if ($request->user() && ! $request->user()->isSuperAdmin()) {
            abort(403);
        }

        DB::transaction(function () use ($request, $leaveRequest): void {
            $locked = LeaveRequest::query()->lockForUpdate()->findOrFail($leaveRequest->id);
            abort_if($locked->isWorkFromHome(), 404);

            if ($locked->status !== 'to_approve') {
                throw ValidationException::withMessages([
                    'leave' => "Only requests pending approval can be refused (current status: {$locked->status}).",
                ]);
            }

            $oldStatus = $locked->status;
            $locked->update([
                'status' => 'refused',
                'refused_at' => $this->businessNow(),
                'refused_by' => $this->actorName(),
                'refused_ip' => $request->ip(),
            ]);

            $this->auditLogger->log(
                'leave.refused',
                $locked,
                ['status' => $oldStatus],
                ['status' => 'refused'],
                $request
            );
        });

        return back()->with('status', 'Leave request refused.');
    }

    public function markDraft(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        abort_if($leaveRequest->isWorkFromHome(), 404);
        if ($request->user() && ! $request->user()->isSuperAdmin()) {
            abort(403);
        }

        DB::transaction(function () use ($request, $leaveRequest): void {
            $locked = LeaveRequest::query()->lockForUpdate()->findOrFail($leaveRequest->id);
            abort_if($locked->isWorkFromHome(), 404);

            if (! in_array($locked->status, ['to_approve', 'refused'], true)) {
                throw ValidationException::withMessages([
                    'leave' => "Only pending or refused leave requests can be moved to draft (current status: {$locked->status}).",
                ]);
            }

            $oldStatus = $locked->status;
            $locked->update([
                'status' => 'draft',
                'approved_at' => null,
                'approved_by' => null,
                'approved_ip' => null,
                'refused_at' => null,
                'refused_by' => null,
                'refused_ip' => null,
            ]);

            $this->auditLogger->log(
                'leave.marked_draft',
                $locked,
                ['status' => $oldStatus],
                ['status' => 'draft'],
                $request
            );
        });

        return back()->with('status', 'Leave request moved to draft.');
    }

    public function settings(): View
    {
        return view('leaves.settings', [
            'settings' => $this->leaveSettings(),
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $settings = $this->leaveSettings();
        $settings->update($request->validate([
            'email_alias_prefix' => ['nullable', 'string', 'max:120'],
            'email_alias_domain' => ['nullable', 'string', 'max:120'],
            'leave_reminder_days_before' => ['required', 'integer', 'min:0', 'max:365'],
            'annual_leave_days' => ['required', 'numeric', 'min:0', 'max:365'],
            'leave_reminder_enabled' => ['nullable'],
            'approval_required' => ['nullable'],
            'employee_shift_enabled' => ['nullable'],
            'vacation_management_enabled' => ['nullable'],
        ]) + [
            'leave_reminder_enabled' => $request->boolean('leave_reminder_enabled'),
            'approval_required' => $request->boolean('approval_required'),
            'employee_shift_enabled' => $request->boolean('employee_shift_enabled'),
            'vacation_management_enabled' => $request->boolean('vacation_management_enabled'),
        ]);

        return back()->with('status', 'Leave settings saved.');
    }

    private function validateLeaveType(Request $request, ?LeaveType $leaveType = null): array
    {
        return $request->validate([
            'name' => [
                'required',
                'string',
                'max:120',
                Rule::unique('leave_types', 'name')->ignore($leaveType),
            ],
            'approval' => ['required', 'string', 'max:120'],
            'color' => ['required', 'string', 'max:20'],
            'is_paid' => ['nullable'],
            'default_days' => ['required', 'numeric', 'min:0', 'max:365'],
        ]) + [
            'is_paid' => $request->boolean('is_paid'),
        ];
    }

    private function leaveSettings(): LeaveSetting
    {
        return LeaveSetting::firstOrCreate([], [
            'annual_leave_days' => 12,
            'approval_required' => true,
        ]);
    }

    private function durationDays(string $fromDate, string $toDate): float
    {
        $from = Carbon::parse($fromDate)->startOfDay();
        $to = Carbon::parse($toDate)->startOfDay();

        if ($to->lt($from)) {
            return 0;
        }

        $workingDays = 0;
        $cursor = $from->copy();
        while ($cursor->lte($to)) {
            if (! $cursor->isWeekend()) {
                $workingDays++;
            }
            $cursor->addDay();
        }

        return $workingDays;
    }

    private function annualEntitlement(Employee $employee): float
    {
        return $this->leaveBalance->annualEntitlement($employee);
    }

    private function usedLeaveDays(Employee $employee, int $year, ?LeaveRequest $excluding = null): float
    {
        return $this->leaveBalance->usedLeaveDays($employee, $year, $excluding);
    }

    private function remainingLeaveDays(Employee $employee, int $year, ?LeaveRequest $excluding = null): float
    {
        return $this->leaveBalance->remainingLeaveDays($employee, $year, $excluding);
    }

    private function employeeBalanceRow(Employee $employee, int $year, ?LeaveRequest $excluding = null): array
    {
        return $this->leaveBalance->balanceSummary($employee, $year, $excluding);
    }

    private function leaveRequestSummary(int $year, string $status = '', ?Employee $scopedEmployee = null): array
    {
        [$fyStart, $fyEnd] = $this->leaveBalance->financialYearBounds($year);

        $requests = LeaveRequest::with('employee', 'leaveType')
            ->notWorkFromHome()
            ->when($scopedEmployee, fn ($query) => $query->where('employee_id', $scopedEmployee->id))
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->whereDate('from_date', '>=', $fyStart->toDateString())
            ->whereDate('from_date', '<=', $fyEnd->toDateString())
            ->get();

        if ($scopedEmployee) {
            $employees = collect([$scopedEmployee]);
        } else {
            $employees = $requests
                ->pluck('employee')
                ->filter()
                ->unique('id')
                ->values();

            if ($employees->isEmpty()) {
                $employees = Employee::active()->get();
            }
        }

        $balances = $employees->map(fn (Employee $employee) => $this->employeeBalanceRow($employee, $year));

        return [
            'year' => $year,
            'allowance_label' => $employees->count() === 1 ? 'Allowance' : 'Total Allowance',
            'allowance_days' => round((float) $balances->sum(fn (array $balance) => (float) $balance['entitlement']), 2),
            'deducted_days' => round((float) $balances->sum(fn (array $balance) => (float) ($balance['deducted_leave_days'] ?? 0)), 2),
            'used_days' => round((float) $balances->sum(fn (array $balance) => (float) $balance['used']), 2),
            'remaining_days' => round((float) $balances->sum(fn (array $balance) => (float) $balance['remaining']), 2),
            'requested' => $requests->count(),
            'to_approve' => $requests->where('status', 'to_approve')->count(),
            'approved' => $requests->where('status', 'approved')->count(),
            'refused' => $requests->where('status', 'refused')->count(),
            'approved_days' => round((float) $requests
                ->filter(fn (LeaveRequest $request) => $request->status === 'approved' && $request->leaveType?->is_paid)
                ->sum(fn (LeaveRequest $request) => (float) $request->duration_days), 2),
        ];
    }

    private function leaveSummary(int $year, ?Collection $employeeBalances = null): array
    {
        [$fyStart, $fyEnd] = $this->leaveBalance->financialYearBounds($year);

        $requests = LeaveRequest::with('leaveType')
            ->notWorkFromHome()
            ->whereDate('from_date', '>=', $fyStart->toDateString())
            ->whereDate('from_date', '<=', $fyEnd->toDateString())
            ->get();
        $balances = $employeeBalances ?? Employee::active()->get()->map(fn (Employee $employee) => $this->employeeBalanceRow($employee, $year));

        return [
            'year' => $year,
            'allowance_days' => round((float) $balances->sum(fn (array $balance) => (float) $balance['entitlement']), 2),
            'deducted_days' => round((float) $balances->sum(fn (array $balance) => (float) ($balance['deducted_leave_days'] ?? 0)), 2),
            'used_days' => round((float) $balances->sum(fn (array $balance) => (float) $balance['used']), 2),
            'remaining_days' => round((float) $balances->sum(fn (array $balance) => (float) $balance['remaining']), 2),
            'requested' => $requests->count(),
            'to_approve' => $requests->where('status', 'to_approve')->count(),
            'approved' => $requests->where('status', 'approved')->count(),
            'refused' => $requests->where('status', 'refused')->count(),
            'approved_days' => round((float) $requests
                ->filter(fn (LeaveRequest $request) => $request->status === 'approved' && $request->leaveType?->is_paid)
                ->sum(fn (LeaveRequest $request) => (float) $request->duration_days), 2),
        ];
    }

    private function monthlyUsage(Collection $approvedRequests): Collection
    {
        return $approvedRequests
            ->filter(fn (LeaveRequest $request) => $request->leaveType?->is_paid)
            ->groupBy(fn (LeaveRequest $request) => $request->from_date->format('Y-m'))
            ->map(fn (Collection $items, string $month): array => [
                'month' => $month,
                'days' => $items->sum(fn (LeaveRequest $request) => (float) $request->duration_days),
            ])
            ->sortByDesc('month')
            ->values();
    }

    private function actorName(): string
    {
        return auth()->user()?->name ?? 'System';
    }

    private function resolveFinancialYear(Request $request): int
    {
        if ($request->filled('year') && is_numeric($request->input('year'))) {
            return (int) $request->integer('year');
        }

        return $this->leaveBalance->financialYearForDate($this->businessNow());
    }

    private function businessTimezone(): string
    {
        $timezone = config('app.timezone', 'Asia/Kolkata');

        return is_string($timezone) && trim($timezone) !== '' ? trim($timezone) : 'Asia/Kolkata';
    }

    private function businessNow(): Carbon
    {
        return Carbon::now($this->businessTimezone());
    }
}
