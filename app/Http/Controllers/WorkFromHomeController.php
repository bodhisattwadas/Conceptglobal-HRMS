<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\WorkFromHomeDay;
use App\Models\WorkFromHomeStatusLog;
use App\Services\AuditLogger;
use App\Services\WorkFromHomeAccessService;
use App\Services\WorkFromHomePolicyService;
use App\Support\CsvSanitizer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkFromHomeController extends Controller
{
    public function __construct(
        private readonly WorkFromHomeAccessService $access,
        private readonly WorkFromHomePolicyService $policy,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function requests(Request $request): View
    {
        $filters = $this->filters($request);
        $query = $this->filteredQuery($filters);
        $this->access->scopeVisible($query, $request->user());

        return $this->requestList($request, $query, $filters, 'Work From Home Requests');
    }

    public function myRequests(Request $request): View
    {
        abort_unless($this->access->canRequest($request->user()), 403);
        $employee = $this->access->employee($request->user());
        abort_unless($employee, 403, 'Your user account is not linked to an employee.');
        $filters = $this->filters($request);

        return $this->requestList(
            $request,
            $this->filteredQuery($filters)->where('employee_id', $employee->id),
            $filters,
            'My Work From Home Requests'
        );
    }

    public function approvals(Request $request): View
    {
        abort_unless($this->access->canApprove($request->user()), 403);
        $filters = $this->filters($request, 'to_approve');
        $query = $this->filteredQuery($filters);
        $this->access->scopeVisible($query, $request->user());

        return $this->requestList($request, $query, $filters, 'Work From Home Approvals');
    }

    public function create(Request $request): View
    {
        abort_unless($this->access->canRequest($request->user()), 403);
        $user = $request->user();
        $canManageAll = $this->access->canManageAll($user);
        $employees = $this->selectableEmployees($request);
        $ownEmployee = $this->access->employee($user)?->loadMissing('workInformation');
        $companies = $canManageAll
            ? Company::orderBy('name')->get()
            : ($ownEmployee?->workInformation?->company_id
                ? Company::whereKey($ownEmployee->workInformation->company_id)->orderBy('name')->get()
                : collect());
        $currentMonth = $this->businessNow()->format('Y-m');
        $quotaSummaries = $employees->mapWithKeys(
            fn (Employee $emp): array => [$emp->id => $this->policy->quotaSummary($emp, $currentMonth)]
        )->all();

        return view('work-from-home.create', [
            'employees' => $employees,
            'selectedEmployeeId' => $canManageAll
                ? (int) $request->integer('employee_id', $employees->first()?->id)
                : (int) ($ownEmployee?->id ?? $employees->first()?->id),
            'companies' => $companies,
            'currentMonth' => $currentMonth,
            'quotaSummaries' => $quotaSummaries,
            'canManageAll' => $canManageAll,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($this->access->canRequest($request->user()), 403);
        $data = $this->validatedRequest($request);
        $employee = $this->authorizedEmployee($request, (int) $data['employee_id']);
        if (! $this->access->canManageAll($request->user())) {
            $data['company_id'] = $employee->workInformation?->company_id;
        }
        $this->validateBusinessRules($employee, $data);

        $isDraft = ($data['submit_action'] ?? 'submit') === 'draft';
        $appliedAt = $this->businessNow();

        if ($isDraft) {
            $draftDays = $this->policy->buildDraftDays($employee, $data['dates']);
            $wfhTier = collect($draftDays)->contains('tier', 'sr_manager_approval')
                ? 'sr_manager_approval'
                : 'intimation';

            $requestModel = DB::transaction(function () use ($data, $employee, $request, $draftDays, $wfhTier): LeaveRequest {
                $model = LeaveRequest::create([
                    'employee_id' => $employee->id,
                    'leave_type_id' => $this->workFromHomeType()->id,
                    'company_id' => $data['company_id'],
                    'from_date' => $data['from_date'],
                    'to_date' => $data['to_date'],
                    'requested_dates' => $data['requested_dates'],
                    'duration_days' => $data['duration_days'],
                    'duration_hours' => $data['duration_hours'],
                    'remaining_legal_leaves' => 0,
                    'description' => $data['description'],
                    'status' => 'draft',
                    'wfh_tier' => $wfhTier,
                ]);
                $this->policy->syncDaysForRequest($model, 'draft', null, $draftDays);
                $this->logTransition($model, null, 'draft', null, $request);

                return $model;
            });

            return redirect()->route('work-from-home.requests.show', $requestModel)
                ->with('status', 'Work from home draft saved.');
        }

        $evaluation = $this->policy->evaluateForSubmission($employee, $data['dates'], $appliedAt);
        $status = $evaluation['request_status'];

        $requestModel = DB::transaction(function () use ($data, $employee, $request, $evaluation, $status, $appliedAt): LeaveRequest {
            $model = LeaveRequest::create([
                'employee_id' => $employee->id,
                'leave_type_id' => $this->workFromHomeType()->id,
                'company_id' => $data['company_id'],
                'from_date' => $data['from_date'],
                'to_date' => $data['to_date'],
                'requested_dates' => $data['requested_dates'],
                'duration_days' => $data['duration_days'],
                'duration_hours' => $data['duration_hours'],
                'remaining_legal_leaves' => 0,
                'description' => $data['description'],
                'status' => $status,
                'wfh_tier' => $evaluation['wfh_tier'],
                'intimated_to_employee_id' => $evaluation['intimated_to_employee_id'],
                'intimated_at' => $evaluation['intimated_at'],
                'requested_at' => $appliedAt,
                'approved_at' => $status === 'approved' ? $appliedAt : null,
                'approved_by' => $status === 'approved' ? $this->actorName() : null,
                'approved_ip' => $status === 'approved' ? $request->ip() : null,
            ]);
            $this->policy->syncDaysForRequest($model, $evaluation['day_status'], null, $evaluation['days'], $appliedAt);
            $this->logTransition($model, null, $status, null, $request);

            return $model;
        });

        $message = $evaluation['wfh_tier'] === 'intimation'
            ? 'Work from home request submitted and intimated to Sr. Manager.'
            : 'Work from home request submitted for Sr. Manager prior approval.';

        return redirect()->route('work-from-home.requests.show', $requestModel)->with('status', $message);
    }

    public function show(Request $request, LeaveRequest $leaveRequest): View
    {
        $this->authorizeWorkFromHome($leaveRequest);
        $leaveRequest->load(
            'employee.workInformation.reportingManager',
            'leaveType',
            'company',
            'pendingWorks',
            'workFromHomeStatusLogs.user',
            'wfhDays.srManager',
            'intimatedTo'
        );
        $this->access->authorizeView($request->user(), $leaveRequest);

        $user = $request->user();
        $month = ($leaveRequest->from_date ?? $this->businessNow())->format('Y-m');
        $canChange = $this->access->canManageAll($user) || ($this->access->canRequest($user) && $leaveRequest->employee_id === $this->access->employee($user)?->id);
        $canManage = $this->access->canManageAll($user);
        $canEdit = $canChange && ($canManage
            ? in_array($leaveRequest->status, ['draft', 'to_approve', 'refused', 'approved'], true)
            : in_array($leaveRequest->status, ['draft', 'to_approve', 'refused'], true));
        $canDelete = $canChange && ($canManage || in_array($leaveRequest->status, ['draft', 'to_approve', 'refused'], true));

        return view('work-from-home.show', [
            'request' => $leaveRequest,
            'canChange' => $canChange,
            'canApprove' => $this->access->canApproveRequest($user, $leaveRequest),
            'canManage' => $canManage,
            'canEdit' => $canEdit,
            'canDelete' => $canDelete,
            'canRecordExcess' => $this->access->canRecordExcessAbsence($user),
            'quotaSummary' => $leaveRequest->employee ? $this->policy->quotaSummary($leaveRequest->employee, $month) : null,
        ]);
    }

    public function edit(Request $request, LeaveRequest $leaveRequest): View
    {
        $this->authorizeWorkFromHome($leaveRequest);
        $this->access->authorizeChange($request->user(), $leaveRequest);
        $user = $request->user();
        $canManageAll = $this->access->canManageAll($user);
        if ($canManageAll) {
            abort_if($leaveRequest->status === 'cancelled', 409, 'Cancelled requests cannot be edited.');
            abort_unless(in_array($leaveRequest->status, ['draft', 'to_approve', 'refused', 'approved'], true), 409, 'Only draft, pending, refused, or approved requests can be edited.');
        } else {
            abort_unless(in_array($leaveRequest->status, ['draft', 'to_approve', 'refused'], true), 403, 'Approved or cancelled Work From Home requests cannot be edited.');
        }

        $employees = $this->selectableEmployees($request, $leaveRequest);
        $ownEmployee = $this->access->employee($user)?->loadMissing('workInformation');
        $companies = $canManageAll
            ? Company::orderBy('name')->get()
            : ($ownEmployee?->workInformation?->company_id
                ? Company::whereKey($ownEmployee->workInformation->company_id)->orderBy('name')->get()
                : collect());
        $currentMonth = ($leaveRequest->from_date ?? $this->businessNow())->format('Y-m');
        $quotaSummaries = $employees->mapWithKeys(
            fn (Employee $emp): array => [$emp->id => $this->policy->quotaSummary($emp, $currentMonth, $leaveRequest)]
        )->all();

        return view('work-from-home.edit', [
            'requestModel' => $leaveRequest,
            'employees' => $employees,
            'companies' => $companies,
            'currentMonth' => $currentMonth,
            'quotaSummaries' => $quotaSummaries,
            'canManageAll' => $canManageAll,
        ]);
    }

    public function update(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->authorizeWorkFromHome($leaveRequest);
        $this->access->authorizeChange($request->user(), $leaveRequest);
        $canManageAll = $this->access->canManageAll($request->user());
        if ($canManageAll) {
            abort_if($leaveRequest->status === 'cancelled', 409, 'Cancelled requests cannot be edited.');
            abort_unless(in_array($leaveRequest->status, ['draft', 'to_approve', 'refused', 'approved'], true), 409, 'Only draft, pending, refused, or approved requests can be edited.');
        } else {
            abort_unless(in_array($leaveRequest->status, ['draft', 'to_approve', 'refused'], true), 403, 'Approved or cancelled Work From Home requests cannot be edited.');
        }

        $data = $this->validatedRequest($request);
        $employee = $this->authorizedEmployee($request, (int) $data['employee_id'], $leaveRequest);
        if (! $canManageAll) {
            $data['company_id'] = $employee->workInformation?->company_id;
        }
        $this->validateBusinessRules($employee, $data, $leaveRequest);

        DB::transaction(function () use ($request, $leaveRequest, $employee, $data, $canManageAll): void {
            $locked = LeaveRequest::query()->lockForUpdate()->findOrFail($leaveRequest->id);
            $this->authorizeWorkFromHome($locked);
            if ($canManageAll) {
                abort_if($locked->status === 'cancelled', 409, 'Cancelled requests cannot be edited.');
                abort_unless(in_array($locked->status, ['draft', 'to_approve', 'refused', 'approved'], true), 409, 'Only draft, pending, refused, or approved requests can be edited.');
            } else {
                abort_unless(in_array($locked->status, ['draft', 'to_approve', 'refused'], true), 403, 'Approved or cancelled Work From Home requests cannot be edited.');
            }

            $oldValues = [
                'employee_id' => $locked->employee_id,
                'company_id' => $locked->company_id,
                'from_date' => $locked->from_date?->toDateString(),
                'to_date' => $locked->to_date?->toDateString(),
                'requested_dates' => $locked->requested_dates,
                'duration_days' => (float) $locked->duration_days,
                'description' => $locked->description,
                'status' => $locked->status,
                'wfh_tier' => $locked->wfh_tier,
            ];

            $now = $this->businessNow();
            $updates = [
                'employee_id' => $employee->id,
                'company_id' => $data['company_id'],
                'from_date' => $data['from_date'],
                'to_date' => $data['to_date'],
                'requested_dates' => $data['requested_dates'],
                'duration_days' => $data['duration_days'],
                'duration_hours' => $data['duration_hours'],
                'description' => $data['description'],
            ];

            if (in_array($locked->status, ['draft', 'refused'], true)) {
                $draftDays = $this->policy->buildDraftDays($employee, $data['dates'], $locked);
                $wfhTier = collect($draftDays)->contains('tier', 'sr_manager_approval')
                    ? 'sr_manager_approval'
                    : 'intimation';

                $updates['wfh_tier'] = $wfhTier;
                $locked->update($updates);

                $dayStatus = $locked->status === 'refused' ? 'refused' : 'draft';
                $this->policy->syncDaysForRequest($locked, $dayStatus, null, $draftDays);
            } elseif ($locked->status === 'to_approve') {
                if (! $canManageAll) {
                    $evaluation = $this->policy->evaluateForPendingUpdate($employee, $data['dates'], $now, $locked);
                    $evaluatedDays = $evaluation['days'];
                    $wfhTier = $evaluation['wfh_tier'];
                } else {
                    $this->policy->enforceMonthlyQuota($employee, $data['dates'], $locked);
                    $evaluatedDays = $this->policy->buildDraftDays($employee, $data['dates'], $locked);
                    $wfhTier = collect($evaluatedDays)->contains('tier', 'sr_manager_approval')
                        ? 'sr_manager_approval'
                        : 'intimation';
                }

                $appliedAt = $locked->requested_at ?? $now;
                $updates['wfh_tier'] = $wfhTier;
                $locked->update($updates);

                $this->policy->syncDaysForRequest($locked, 'to_approve', null, $evaluatedDays, $appliedAt);
            } else {
                $this->policy->enforceMonthlyQuota($employee, $data['dates'], $locked);
                $evaluatedDays = $this->policy->buildDraftDays($employee, $data['dates'], $locked);
                $wfhTier = collect($evaluatedDays)->contains('tier', 'sr_manager_approval')
                    ? 'sr_manager_approval'
                    : 'intimation';
                $employee->loadMissing('workInformation');
                $reportingManagerId = $employee->workInformation?->reporting_manager_id;
                $appliedAt = $locked->requested_at ?? $now;
                $approvedAt = $locked->approved_at ?? $now;

                $updates['wfh_tier'] = $wfhTier;
                if ($wfhTier === 'intimation') {
                    $updates['intimated_to_employee_id'] = $reportingManagerId;
                    $updates['intimated_at'] = $locked->intimated_at ?? $now;
                } else {
                    $updates['intimated_to_employee_id'] = null;
                    $updates['intimated_at'] = null;
                }
                $updates['approved_at'] = $approvedAt;
                $updates['approved_by'] = $locked->approved_by ?? $this->actorName();
                $updates['approved_ip'] = $locked->approved_ip ?? $request->ip();

                $locked->update($updates);

                $this->policy->syncApprovedDaysForRequest(
                    $locked,
                    $evaluatedDays,
                    $request->user()?->id,
                    $appliedAt,
                    $approvedAt
                );
            }

            $this->auditLogger->log(
                'wfh.updated',
                $locked,
                $oldValues,
                [
                    'employee_id' => $locked->employee_id,
                    'company_id' => $locked->company_id,
                    'from_date' => $locked->from_date?->toDateString(),
                    'to_date' => $locked->to_date?->toDateString(),
                    'requested_dates' => $locked->requested_dates,
                    'duration_days' => (float) $locked->duration_days,
                    'description' => $locked->description,
                    'status' => $locked->status,
                    'wfh_tier' => $locked->wfh_tier,
                ],
                $request
            );
        });

        return redirect()->route('work-from-home.requests.show', $leaveRequest)->with('status', 'Work from home request updated.');
    }

    public function submit(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->authorizeWorkFromHome($leaveRequest);
        $this->access->authorizeChange($request->user(), $leaveRequest);

        DB::transaction(function () use ($request, $leaveRequest): void {
            $locked = LeaveRequest::query()->lockForUpdate()->findOrFail($leaveRequest->id);
            if (! in_array($locked->status, ['draft', 'refused'], true)) {
                throw ValidationException::withMessages([
                    'status' => "Cannot submit a {$locked->status} request.",
                ]);
            }

            $locked->load('employee.workInformation');
            $employee = $locked->employee;
            abort_unless($employee, 404);

            $dates = $this->policy->expandDates(
                $locked->requested_dates,
                $locked->from_date?->toDateString(),
                $locked->to_date?->toDateString()
            );

            $this->validateBusinessRules($employee, [
                'dates' => $dates,
                'company_id' => $locked->company_id,
            ], $locked);

            $appliedAt = $this->businessNow();
            $evaluation = $this->policy->evaluateForSubmission($employee, $dates, $appliedAt, $locked);
            $from = $locked->status;
            $to = $evaluation['request_status'];

            $locked->update([
                'from_date' => $dates[0],
                'to_date' => $dates[count($dates) - 1],
                'requested_dates' => $dates,
                'duration_days' => count($dates),
                'duration_hours' => count($dates) * 8,
                'wfh_tier' => $evaluation['wfh_tier'],
                'status' => $to,
                'intimated_to_employee_id' => $evaluation['intimated_to_employee_id'],
                'intimated_at' => $evaluation['intimated_at'],
                'requested_at' => $appliedAt,
                'approved_at' => $to === 'approved' ? $appliedAt : null,
                'approved_by' => $to === 'approved' ? $this->actorName() : null,
                'approved_ip' => $to === 'approved' ? $request->ip() : null,
                'refused_at' => null,
                'refused_by' => null,
                'refused_ip' => null,
            ]);

            $this->policy->syncDaysForRequest($locked, $evaluation['day_status'], null, $evaluation['days'], $appliedAt);
            $this->logTransition($locked, $from, $to, null, $request);
        });

        return back()->with('status', 'Work from home request submitted.');
    }

    public function withdraw(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->authorizeWorkFromHome($leaveRequest);
        $this->access->authorizeChange($request->user(), $leaveRequest);

        return $this->transition($request, $leaveRequest, ['to_approve'], 'draft', 'Work from home request withdrawn.');
    }

    public function approve(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->authorizeWorkFromHome($leaveRequest);
        $leaveRequest->load('employee.workInformation');
        $this->access->authorizeApprove($request->user(), $leaveRequest);

        return $this->transition($request, $leaveRequest, ['to_approve'], 'approved', 'Work from home request approved.');
    }

    public function refuse(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->authorizeWorkFromHome($leaveRequest);
        $leaveRequest->load('employee.workInformation');
        $this->access->authorizeApprove($request->user(), $leaveRequest);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        return $this->transition($request, $leaveRequest, ['to_approve'], 'refused', 'Work from home request refused.', $data['reason'] ?? null);
    }

    public function markDraft(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->authorizeWorkFromHome($leaveRequest);
        abort_unless($this->access->canApprove($request->user()), 403);

        return $this->transition($request, $leaveRequest, ['refused'], 'draft', 'Work from home request moved to draft.');
    }

    public function cancel(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->authorizeWorkFromHome($leaveRequest);
        abort_unless($this->access->canManageAll($request->user()), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return $this->transition($request, $leaveRequest, ['approved'], 'cancelled', 'Work from home request cancelled.', $data['reason']);
    }

    public function destroy(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->authorizeWorkFromHome($leaveRequest);
        $this->access->authorizeChange($request->user(), $leaveRequest);
        $canManageAll = $this->access->canManageAll($request->user());
        if (! $canManageAll) {
            abort_unless(in_array($leaveRequest->status, ['draft', 'to_approve', 'refused'], true), 403, 'Approved or cancelled Work From Home requests cannot be deleted.');
        }

        DB::transaction(function () use ($request, $leaveRequest, $canManageAll): void {
            $locked = LeaveRequest::query()->lockForUpdate()->findOrFail($leaveRequest->id);
            $this->authorizeWorkFromHome($locked);
            if (! $canManageAll) {
                abort_unless(in_array($locked->status, ['draft', 'to_approve', 'refused'], true), 403, 'Approved or cancelled Work From Home requests cannot be deleted.');
            }

            $oldValues = [
                'employee_id' => $locked->employee_id,
                'status' => $locked->status,
                'from_date' => $locked->from_date?->toDateString(),
                'to_date' => $locked->to_date?->toDateString(),
                'duration_days' => (float) $locked->duration_days,
                'requested_dates' => $locked->requested_dates,
            ];

            $locked->wfhDays()->delete();
            $locked->workFromHomeStatusLogs()->delete();
            $locked->delete();

            $this->auditLogger->log('wfh.deleted', $locked, $oldValues, null, $request);
        });

        $route = $canManageAll ? 'work-from-home.requests' : 'work-from-home.my-requests';

        return redirect()->route($route)->with('status', 'Work from home request deleted.');
    }

    public function recordExcessAbsence(Request $request): RedirectResponse
    {
        abort_unless($this->access->canRecordExcessAbsence($request->user()), 403);

        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'absence_date' => ['required_without:date', 'nullable', 'date'],
            'date' => ['required_without:absence_date', 'nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $dateStr = $data['absence_date'] ?? $data['date'];
        $employee = Employee::findOrFail((int) $data['employee_id']);
        $absenceDate = Carbon::parse($dateStr, $this->businessTimezone());

        $result = $this->policy->recordExcessAbsence($employee, $absenceDate, $data['reason'] ?? null);

        if ($result['already_applied']) {
            return back()->with('status', "Excess WFH absence for {$employee->full_name} on {$absenceDate->toDateString()} was already recorded.");
        }

        $this->auditLogger->log(
            'wfh.excess_absence',
            $employee,
            null,
            [
                'date' => $absenceDate->toDateString(),
                'leave_days' => $result['leave_days'],
                'salary_debit_days' => $result['salary_debit_days'],
                'salary_debit_amount' => $result['salary_debit_amount'],
                'reason' => $data['reason'] ?? null,
            ],
            $request
        );

        return back()->with(
            'status',
            "Excess WFH absence recorded for {$employee->full_name} on {$absenceDate->toDateString()}: {$result['leave_days']} leave day(s) deducted, {$result['salary_debit_days']} salary debit day(s)."
        );
    }

    public function reporting(Request $request): View
    {
        abort_unless($this->access->canReport($request->user()), 403);
        $filters = $this->filters($request);
        $query = $this->filteredQuery($filters);
        $this->applyReportFilters($query, $request);
        $this->access->scopeVisible($query, $request->user());

        return view('work-from-home.reporting', [
            ...$filters,
            'summary' => $this->requestSummary(clone $query),
            'recentApproved' => (clone $query)->where('status', 'approved')->latest('approved_at')->paginate(20)->withQueryString(),
            'employees' => Employee::active()->orderBy('first_name')->get(),
            'companies' => Company::orderBy('name')->get(),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        abort_unless($this->access->canReport($request->user()), 403);
        $filters = $this->filters($request);
        $query = $this->filteredQuery($filters);
        $this->applyReportFilters($query, $request);
        $this->access->scopeVisible($query, $request->user());

        return response()->streamDownload(function () use ($query): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, CsvSanitizer::row(['Employee', 'From', 'To', 'Dates', 'Tier', 'Days', 'Company', 'Status', 'Description']));
            $query->orderBy('from_date')->each(fn (LeaveRequest $item) => fputcsv($output, CsvSanitizer::row([
                $item->employee?->full_name,
                $item->from_date?->toDateString(),
                $item->to_date?->toDateString(),
                implode(', ', $item->requested_dates ?? []),
                $item->wfh_tier ?? '-',
                $item->duration_days,
                $item->company?->name,
                $item->status,
                $item->description,
            ])));
            fclose($output);
        }, 'work-from-home-report.csv', ['Content-Type' => 'text/csv']);
    }

    private function requestList(Request $request, Builder $query, array $filters, string $pageTitle): View
    {
        $requests = (clone $query)->latest()->paginate(20)->withQueryString();
        $user = $request->user();
        $approvableIds = $requests->getCollection()
            ->filter(fn (LeaveRequest $item): bool => $this->access->canApproveRequest($user, $item))
            ->pluck('id')
            ->all();

        $canRecordExcess = $this->access->canRecordExcessAbsence($user);
        $ownEmployee = $this->access->employee($user);
        $currentMonth = $this->businessNow()->format('Y-m');

        return view('work-from-home.requests', [
            'requests' => $requests,
            ...$filters,
            'summary' => $this->requestSummary(clone $query),
            'pageTitle' => $pageTitle,
            'approvableIds' => $approvableIds,
            'canRecordExcess' => $canRecordExcess,
            'employees' => $canRecordExcess ? Employee::active()->orderBy('first_name')->get() : collect(),
            'myQuota' => $ownEmployee ? $this->policy->quotaSummary($ownEmployee, $currentMonth) : null,
            'currentMonth' => $currentMonth,
        ]);
    }

    private function filters(Request $request, string $defaultStatus = ''): array
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['draft', 'to_approve', 'approved', 'refused', 'cancelled'])],
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
        ]);

        return ['status' => $data['status'] ?? $defaultStatus, 'year' => (int) ($data['year'] ?? $this->businessNow()->year)];
    }

    private function filteredQuery(array $filters): Builder
    {
        $start = Carbon::create($filters['year'], 1, 1)->startOfDay();

        return LeaveRequest::with('employee.workInformation.reportingManager', 'company', 'wfhDays', 'intimatedTo')
            ->workFromHome()
            ->when($filters['status'] !== '', fn (Builder $query) => $query->where('status', $filters['status']))
            ->whereDate('from_date', '<=', $start->copy()->endOfYear())
            ->whereDate('to_date', '>=', $start);
    }

    private function applyReportFilters(Builder $query, Request $request): void
    {
        $query->when($request->filled('employee_id'), fn (Builder $query) => $query->where('employee_id', $request->integer('employee_id')))
            ->when($request->filled('company_id'), fn (Builder $query) => $query->where('company_id', $request->integer('company_id')));
    }

    private function validatedRequest(Request $request): array
    {
        if (! $this->access->canManageAll($request->user())) {
            $ownEmployee = $this->access->employee($request->user());
            abort_unless($ownEmployee?->is_active, 403, 'Your user account is not linked to an employee.');
            $ownEmployee->loadMissing('workInformation');
            $request->merge([
                'employee_id' => $ownEmployee->id,
                'company_id' => $ownEmployee->workInformation?->company_id,
            ]);
        }

        $rawSpecific = $request->input('specific_dates');
        if (is_string($rawSpecific)) {
            $rawSpecific = array_map('trim', explode(',', $rawSpecific));
        }
        $cleanSpecific = is_array($rawSpecific)
            ? array_values(array_filter($rawSpecific, fn ($val): bool => is_string($val) && trim($val) !== ''))
            : [];

        $request->merge([
            'specific_dates' => $cleanSpecific !== [] ? $cleanSpecific : null,
        ]);

        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'specific_dates' => ['nullable', 'array', 'min:1'],
            'specific_dates.*' => ['required', 'date'],
            'from_date' => ['required_without:specific_dates', 'nullable', 'date'],
            'to_date' => ['required_without:specific_dates', 'nullable', 'date', 'after_or_equal:from_date'],
            'description' => ['required', 'string', 'max:2000'],
            'submit_action' => ['nullable', Rule::in(['submit', 'draft'])],
        ]);

        $dates = $this->policy->expandDates(
            $validated['specific_dates'] ?? null,
            $validated['from_date'] ?? null,
            $validated['to_date'] ?? null
        );

        if ($dates === []) {
            throw ValidationException::withMessages([
                'from_date' => 'Please select at least one working day (Monday to Friday). Saturdays and Sundays are excluded from Work From Home requests.',
            ]);
        }

        return [
            'employee_id' => (int) $validated['employee_id'],
            'company_id' => $validated['company_id'] ?? null,
            'from_date' => $dates[0],
            'to_date' => $dates[count($dates) - 1],
            'requested_dates' => $dates,
            'dates' => $dates,
            'duration_days' => count($dates),
            'duration_hours' => count($dates) * 8,
            'description' => $validated['description'],
            'submit_action' => $validated['submit_action'] ?? 'submit',
        ];
    }

    private function authorizedEmployee(Request $request, int $employeeId, ?LeaveRequest $existing = null): Employee
    {
        $canManageAll = $this->access->canManageAll($request->user());
        $query = Employee::with('workInformation');

        if (! ($canManageAll && $existing !== null && $employeeId === (int) $existing->employee_id)) {
            $query->active();
        }

        $employee = $query->findOrFail($employeeId);
        if (! $canManageAll) {
            abort_unless($employee->id === $this->access->employee($request->user())?->id, 403);
        }

        return $employee;
    }

    private function validateBusinessRules(Employee $employee, array $data, ?LeaveRequest $excluding = null): void
    {
        $companyId = isset($data['company_id']) ? (int) $data['company_id'] : null;
        if ($companyId && $employee->workInformation?->company_id && $companyId !== $employee->workInformation->company_id) {
            throw ValidationException::withMessages(['company_id' => 'The selected company does not match the employee company.']);
        }

        $dates = $data['dates'];

        $leaveOverlap = LeaveRequest::query()
            ->notWorkFromHome()
            ->where('employee_id', $employee->id)
            ->whereIn('status', ['to_approve', 'approved'])
            ->when($excluding, fn (Builder $query) => $query->whereKeyNot($excluding->id))
            ->where(function (Builder $query) use ($dates): void {
                foreach ($dates as $date) {
                    $query->orWhere(fn (Builder $q) => $q
                        ->whereDate('from_date', '<=', $date)
                        ->whereDate('to_date', '>=', $date));
                }
            })
            ->exists();

        if ($leaveOverlap) {
            throw ValidationException::withMessages(['from_date' => 'These dates overlap an existing pending or approved leave request.']);
        }

        $wfhDayOverlap = WorkFromHomeDay::query()
            ->where('employee_id', $employee->id)
            ->whereIn('status', ['intimated', 'to_approve', 'approved'])
            ->when($excluding, fn (Builder $query) => $query->where('leave_request_id', '!=', $excluding->id))
            ->where(function (Builder $query) use ($dates): void {
                foreach ($dates as $date) {
                    $query->orWhereDate('wfh_date', $date);
                }
            })
            ->exists();

        $legacyWfhOverlap = LeaveRequest::query()
            ->workFromHome()
            ->whereDoesntHave('wfhDays')
            ->where('employee_id', $employee->id)
            ->whereIn('status', ['to_approve', 'approved'])
            ->when($excluding, fn (Builder $query) => $query->whereKeyNot($excluding->id))
            ->where(function (Builder $query) use ($dates): void {
                foreach ($dates as $date) {
                    $query->orWhere(fn (Builder $q) => $q
                        ->whereDate('from_date', '<=', $date)
                        ->whereDate('to_date', '>=', $date));
                }
            })
            ->exists();

        if ($wfhDayOverlap || $legacyWfhOverlap) {
            throw ValidationException::withMessages(['from_date' => 'These dates overlap an existing pending, intimated, or approved Work From Home request.']);
        }

        $attendanceConflict = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereNotIn('status', ['cancelled', 'incomplete'])
            ->where(function (Builder $query) use ($dates): void {
                foreach ($dates as $date) {
                    $query->orWhereDate('attendance_date', $date);
                }
            })
            ->exists();

        if ($attendanceConflict) {
            throw ValidationException::withMessages(['from_date' => 'These dates already contain an attendance record.']);
        }
    }

    private function transition(Request $request, LeaveRequest $leaveRequest, array $allowedFrom, string $to, string $message, ?string $reason = null): RedirectResponse
    {
        DB::transaction(function () use ($request, $leaveRequest, $allowedFrom, $to, $reason): void {
            $locked = LeaveRequest::query()->lockForUpdate()->findOrFail($leaveRequest->id);
            if (! in_array($locked->status, $allowedFrom, true)) {
                throw ValidationException::withMessages(['status' => "Cannot change a {$locked->status} request to {$to}."]);
            }

            $now = $this->businessNow();
            if ($to === 'approved') {
                $this->policy->validateBeforeApproval($locked, $now);
            }

            $from = $locked->status;
            $values = ['status' => $to];
            if ($to === 'approved') {
                $values += [
                    'approved_at' => $now,
                    'approved_by' => $this->actorName(),
                    'approved_ip' => $request->ip(),
                    'refused_at' => null,
                    'refused_by' => null,
                    'refused_ip' => null,
                ];
            } elseif ($to === 'refused') {
                $values += [
                    'refused_at' => $now,
                    'refused_by' => $this->actorName(),
                    'refused_ip' => $request->ip(),
                    'approved_at' => null,
                    'approved_by' => null,
                    'approved_ip' => null,
                ];
            } elseif ($to === 'draft') {
                $values += [
                    'intimated_to_employee_id' => null,
                    'intimated_at' => null,
                    'approved_at' => null,
                    'approved_by' => null,
                    'approved_ip' => null,
                    'refused_at' => null,
                    'refused_by' => null,
                    'refused_ip' => null,
                ];
            }

            $locked->update($values);
            $this->policy->syncDaysForRequest(
                $locked,
                $to,
                $to === 'approved' ? $request->user()?->id : null
            );
            $this->logTransition($locked, $from, $to, $reason, $request);

            if (in_array($to, ['approved', 'refused', 'cancelled'], true)) {
                $this->auditLogger->log(
                    'wfh.'.$to,
                    $locked,
                    ['status' => $from],
                    array_filter(['status' => $to, 'reason' => $reason], static fn (mixed $value): bool => $value !== null),
                    $request
                );
            }
        });

        return back()->with('status', $message);
    }

    private function logTransition(LeaveRequest $model, ?string $from, string $to, ?string $reason, Request $request): void
    {
        WorkFromHomeStatusLog::create([
            'leave_request_id' => $model->id,
            'user_id' => $request->user()?->id,
            'from_status' => $from,
            'to_status' => $to,
            'reason' => $reason,
            'ip_address' => $request->ip(),
        ]);
    }

    private function selectableEmployees(Request $request, ?LeaveRequest $existing = null)
    {
        if ($this->access->canManageAll($request->user())) {
            return Employee::with('workInformation')
                ->where(fn (Builder $query) => $query
                    ->active()
                    ->when($existing, fn (Builder $sub) => $sub->orWhereKey($existing->employee_id)))
                ->orderBy('first_name')
                ->get();
        }

        $employee = $this->access->employee($request->user());
        abort_unless($employee?->is_active, 403, 'Your user account is not linked to an employee.');

        return Employee::with('workInformation')->whereKey($employee->id)->get();
    }

    private function workFromHomeType(): LeaveType
    {
        return LeaveType::query()->where('code', LeaveType::WORK_FROM_HOME_CODE)
            ->orWhere(fn (Builder $query) => $query->whereNull('code')->where('name', 'Work From Home'))
            ->firstOrFail();
    }

    private function authorizeWorkFromHome(LeaveRequest $request): void
    {
        abort_unless($request->isWorkFromHome(), 404);
    }

    private function actorName(): string
    {
        return auth()->user()?->name ?? 'System';
    }

    private function requestSummary(Builder $query): array
    {
        $requests = $query->get();

        return [
            'requested' => $requests->count(),
            'to_approve' => $requests->where('status', 'to_approve')->count(),
            'approved' => $requests->where('status', 'approved')->count(),
            'refused' => $requests->where('status', 'refused')->count(),
            'approved_days' => $requests->where('status', 'approved')->sum(fn (LeaveRequest $request) => (float) $request->duration_days),
        ];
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
