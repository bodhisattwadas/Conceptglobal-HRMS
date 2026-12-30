<?php

namespace App\Http\Controllers;

use App\Exceptions\AttendanceAppException;
use App\Models\AttendanceDevice;
use App\Models\AttendanceRecord;
use App\Models\AttendanceRegularizationRequest;
use App\Models\Employee;
use App\Models\LeaveDeduction;
use App\Models\PayrollDeduction;
use App\Models\User;
use App\Models\WorkFromHomeDay;
use App\Services\AbsenceDeductionService;
use App\Services\AttendanceApp\AttendanceWriter;
use App\Services\LateArrivalService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AttendanceController extends Controller
{
    public function __construct(
        private readonly LateArrivalService $lateArrival,
        private readonly AbsenceDeductionService $absenceDeduction,
        private readonly AttendanceWriter $attendanceWriter,
    ) {}

    public function checkInOut(Request $request): View
    {
        $employee = $this->resolveOptionalEmployee($request);

        if (! $employee) {
            return view('attendance.check', [
                'employee' => null,
                'record' => null,
                'worked' => '00:00',
                'isCheckedIn' => false,
                'isWfhToday' => false,
                'timezone' => $this->businessTimezone(),
                'lateCountThisMonth' => 0,
                'lateDeductionsThisMonth' => 0.0,
            ]);
        }

        $timezone = $this->lateArrival->resolveTimezone($employee);
        $nowLocal = $this->businessNow()->timezone($timezone);
        $today = $nowLocal->toDateString();
        $currentMonth = $nowLocal->format('Y-m');
        $monthStart = $nowLocal->copy()->startOfMonth()->toDateString();
        $monthEnd = $nowLocal->copy()->endOfMonth()->toDateString();

        $record = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', $today)
            ->latest('id')
            ->first();

        $isWfhToday = WorkFromHomeDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('wfh_date', $today)
            ->whereIn('status', ['intimated', 'approved'])
            ->exists();

        $lateCountThisMonth = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '>=', $monthStart)
            ->whereDate('attendance_date', '<=', $monthEnd)
            ->where('work_mode', 'office')
            ->where('is_late', true)
            ->where('status', '!=', 'cancelled')
            ->get(['attendance_date'])
            ->unique(fn (AttendanceRecord $item): string => $item->attendance_date->toDateString())
            ->count();

        $lateDeductionsThisMonth = (float) LeaveDeduction::query()
            ->where('employee_id', $employee->id)
            ->where('billing_month', $currentMonth)
            ->where('source_type', 'late_arrival')
            ->sum('days');

        return view('attendance.check', [
            'employee' => $employee,
            'record' => $record,
            'worked' => $record ? $this->formatMinutes((int) $record->worked_minutes) : '00:00',
            'isCheckedIn' => $record && $record->check_in_at && ! $record->check_out_at,
            'isWfhToday' => $isWfhToday,
            'timezone' => $timezone,
            'lateCountThisMonth' => $lateCountThisMonth,
            'lateDeductionsThisMonth' => $lateDeductionsThisMonth,
        ]);
    }

    public function toggle(Request $request): RedirectResponse
    {
        if (config('attendance_app.enabled', false) && config('attendance_app.retire_portal_self_checkin', true)) {
            return back()->withErrors([
                'attendance' => 'Browser self check-in is disabled. Please use the QR Attendance app at your office station.',
            ]);
        }

        $employee = $this->resolveOptionalEmployee($request);

        if (! $employee) {
            return back()->withErrors([
                'attendance' => 'No employee profile is linked to your user account.',
            ]);
        }

        $result = $this->attendanceWriter->toggleForPortal($employee, $this->businessNow());

        return back()->with('status', $result['message']);
    }

    public function records(Request $request): View
    {
        $user = $request->user();
        $isSuperAdmin = $user?->isSuperAdmin() ?? false;
        $scopedEmployee = null;

        if (! $isSuperAdmin) {
            $scopedEmployee = $user?->employee;
            if (! $scopedEmployee) {
                abort(403, 'Employee profile is required for attendance records.');
            }
        }

        $monthInput = $request->string('month')->trim()->toString();
        $month = preg_match('/^\d{4}-\d{2}$/', $monthInput) ? $monthInput : '';
        $summaryMonth = $month !== '' ? $month : $this->businessNow()->format('Y-m');
        $lateOnly = $request->boolean('late_only');
        $search = $request->string('search')->trim()->toString();
        $employeeIdFilter = $isSuperAdmin ? $request->integer('employee_id') : 0;

        $recordsQuery = AttendanceRecord::query()
            ->with([
                'employee.workInformation.department',
                'captures' => fn ($q) => $q->select(['id', 'attendance_record_id', 'punch_type', 'purged_at']),
            ])
            ->when(! $isSuperAdmin && $scopedEmployee !== null, fn ($q) => $q->where('employee_id', $scopedEmployee->id))
            ->when($isSuperAdmin && $employeeIdFilter > 0, fn ($q) => $q->where('employee_id', $employeeIdFilter))
            ->when($month !== '', function ($q) use ($month): void {
                $monthStart = Carbon::createFromFormat('Y-m', $month)->startOfMonth()->toDateString();
                $monthEnd = Carbon::createFromFormat('Y-m', $month)->endOfMonth()->toDateString();
                $q->whereDate('attendance_date', '>=', $monthStart)
                    ->whereDate('attendance_date', '<=', $monthEnd);
            })
            ->when($lateOnly, fn ($q) => $q->where('is_late', true))
            ->when($search !== '', function ($q) use ($search): void {
                $q->whereHas('employee', function ($empQuery) use ($search): void {
                    $empQuery->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%");
                });
            })
            ->orderByDesc('attendance_date')
            ->orderByDesc('id');

        $records = $recordsQuery->paginate(20)->withQueryString();

        $employeeTimezones = [];
        foreach ($records as $item) {
            if ($item->employee && ! isset($employeeTimezones[$item->employee_id])) {
                $employeeTimezones[$item->employee_id] = $this->lateArrival->resolveTimezone($item->employee);
            }
        }

        $summaryStart = Carbon::createFromFormat('Y-m', $summaryMonth)->startOfMonth()->toDateString();
        $summaryEnd = Carbon::createFromFormat('Y-m', $summaryMonth)->endOfMonth()->toDateString();

        $lateDaysCount = AttendanceRecord::query()
            ->when(! $isSuperAdmin && $scopedEmployee !== null, fn ($q) => $q->where('employee_id', $scopedEmployee->id))
            ->when($isSuperAdmin && $employeeIdFilter > 0, fn ($q) => $q->where('employee_id', $employeeIdFilter))
            ->whereDate('attendance_date', '>=', $summaryStart)
            ->whereDate('attendance_date', '<=', $summaryEnd)
            ->where('work_mode', 'office')
            ->where('is_late', true)
            ->where('status', '!=', 'cancelled')
            ->get(['employee_id', 'attendance_date'])
            ->unique(fn (AttendanceRecord $item): string => $item->employee_id.':'.$item->attendance_date->toDateString())
            ->count();

        $lateLeaveDeductions = (float) LeaveDeduction::query()
            ->when(! $isSuperAdmin && $scopedEmployee !== null, fn ($q) => $q->where('employee_id', $scopedEmployee->id))
            ->when($isSuperAdmin && $employeeIdFilter > 0, fn ($q) => $q->where('employee_id', $employeeIdFilter))
            ->where('billing_month', $summaryMonth)
            ->where('source_type', 'late_arrival')
            ->sum('days');

        $latePayrollDebits = (float) PayrollDeduction::query()
            ->when(! $isSuperAdmin && $scopedEmployee !== null, fn ($q) => $q->where('employee_id', $scopedEmployee->id))
            ->when($isSuperAdmin && $employeeIdFilter > 0, fn ($q) => $q->where('employee_id', $employeeIdFilter))
            ->where('billing_month', $summaryMonth)
            ->where('source_type', 'late_arrival')
            ->whereNotIn('status', ['waived', 'cancelled'])
            ->sum('salary_debit_days');

        return view('attendance.records', [
            'records' => $records,
            'month' => $month,
            'summaryMonth' => $summaryMonth,
            'lateOnly' => $lateOnly,
            'search' => $search,
            'employeeIdFilter' => $employeeIdFilter,
            'isSuperAdmin' => $isSuperAdmin,
            'employees' => $isSuperAdmin ? Employee::active()->orderBy('first_name')->get() : collect(),
            'employeeTimezones' => $employeeTimezones,
            'lateDaysCount' => $lateDaysCount,
            'lateLeaveDeductions' => $lateLeaveDeductions,
            'latePayrollDebits' => $latePayrollDebits,
        ]);
    }

    public function storeRecord(Request $request): RedirectResponse
    {
        if (! $request->user()?->isSuperAdmin()) {
            abort(403);
        }

        $validated = $request->validate([
            'employee_id' => ['required', 'exists:employees,id'],
            'attendance_date' => ['required', 'date'],
            'check_in_at' => ['required', 'date'],
            'check_out_at' => ['nullable', 'date', 'after_or_equal:check_in_at'],
            'work_mode' => ['nullable', 'in:office,wfh'],
            'source' => ['nullable', 'string', 'max:40'],
        ]);

        $employee = Employee::with('workInformation')->findOrFail($validated['employee_id']);
        $timezone = $this->lateArrival->resolveTimezone($employee);

        $checkInAt = $this->parseDateTimeInTimezone(
            (string) $validated['check_in_at'],
            (string) $validated['attendance_date'],
            $timezone
        );

        $checkOutAt = isset($validated['check_out_at']) && $validated['check_out_at'] !== null
            ? $this->parseDateTimeInTimezone(
                (string) $validated['check_out_at'],
                (string) $validated['attendance_date'],
                $timezone
            )
            : null;

        $record = $this->lateArrival->recordCheckIn(
            $employee,
            $checkInAt,
            $checkOutAt,
            $validated['source'] ?? 'manual',
            $validated['work_mode'] ?? null
        );

        $statusLabel = match ($record->arrival_status) {
            'late' => "Late Arrival (+{$record->late_minutes} min)",
            'wfh' => 'Work From Home',
            default => 'On Time',
        };

        return back()->with('status', "Attendance recorded for {$employee->full_name}: {$statusLabel}.");
    }

    public function updateRecord(Request $request, AttendanceRecord $record): RedirectResponse
    {
        $user = $request->user();
        if (! $user?->isSuperAdmin()) {
            abort(403);
        }

        $validated = $request->validate([
            'attendance_date' => ['required', 'date'],
            'check_in_at' => ['required', 'string', 'max:40'],
            'check_out_at' => ['nullable', 'string', 'max:40'],
            'work_mode' => ['required', 'in:office,wfh'],
            'status' => ['nullable', 'in:open,closed,regularized,cancelled'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $updated = $this->attendanceWriter->updateRecord(
                $record,
                $user,
                (string) $validated['attendance_date'],
                (string) $validated['check_in_at'],
                $validated['check_out_at'] ?? null,
                (string) $validated['work_mode'],
                $validated['status'] ?? null,
                $validated['reason'] ?? null,
                $request
            );
        } catch (AttendanceAppException $e) {
            return back()->withErrors(['attendance' => $e->getMessage()]);
        }

        $name = $updated->employee?->full_name ?? "Record #{$updated->id}";

        return back()->with('status', "Attendance record updated for {$name} ({$updated->attendance_date?->format('d/m/Y')}).");
    }

    public function destroyRecord(Request $request, AttendanceRecord $record): RedirectResponse
    {
        $user = $request->user();
        if (! $user?->isSuperAdmin()) {
            abort(403);
        }

        $record->loadMissing('employee');
        $label = $record->employee?->full_name
            ? "{$record->employee->full_name} ({$record->attendance_date?->format('d/m/Y')})"
            : "#{$record->id}";

        $this->attendanceWriter->deleteRecord($record, $user, $request);

        return back()->with('status', "Attendance record deleted for {$label}.");
    }

    public function device(Request $request, AttendanceDevice $device): View
    {
        if (! $request->user()?->isSuperAdmin()) {
            abort(403);
        }

        return view('attendance.device-show', ['device' => $device->load('company')]);
    }

    public function regularization(Request $request, AttendanceRegularizationRequest $regularization): View
    {
        $regularization->loadMissing('employee.workInformation');
        $user = $request->user();
        $isOwn = $user?->employee !== null && (int) $user->employee->id === (int) $regularization->employee_id;
        $canApproveOrReject = $this->canApproveOrRejectRegularization($user, $regularization);

        if (! ($isOwn || $canApproveOrReject)) {
            abort(403);
        }

        return view('attendance.regularization-show', [
            'regularization' => $regularization,
            'canApproveOrReject' => $canApproveOrReject,
        ]);
    }

    public function approveRegularization(Request $request, AttendanceRegularizationRequest $regularization): RedirectResponse
    {
        DB::transaction(function () use ($request, $regularization): void {
            $locked = AttendanceRegularizationRequest::query()
                ->with('employee.workInformation')
                ->lockForUpdate()
                ->findOrFail($regularization->id);

            $this->authorizeRegularizationAction($request, $locked);

            if ($locked->status !== 'requested') {
                throw ValidationException::withMessages([
                    'status' => "Only requested regularization requests can be approved (current status: {$locked->status}).",
                ]);
            }

            $locked->update(['status' => 'approved']);

            $employee = $locked->employee;
            $timezone = $this->lateArrival->resolveTimezone($employee);
            $fromLocal = $locked->from_at->copy()->timezone($timezone);
            $toLocal = $locked->to_at->copy()->timezone($timezone);
            $isWfhCategory = stripos((string) $locked->category, 'work from home') !== false;
            $arrivalStatus = $isWfhCategory ? 'wfh' : 'on_time';

            $records = AttendanceRecord::query()
                ->where('employee_id', $employee->id)
                ->whereDate('attendance_date', '>=', $fromLocal->toDateString())
                ->whereDate('attendance_date', '<=', $toLocal->toDateString())
                ->get();

            foreach ($records as $record) {
                $record->update([
                    'work_mode' => $isWfhCategory ? 'wfh' : $record->work_mode,
                    'is_late' => false,
                    'late_minutes' => 0,
                    'arrival_status' => $arrivalStatus,
                    'status' => 'regularized',
                ]);
            }

            foreach ($this->billingMonthsInRange($fromLocal, $toLocal) as $billingMonth) {
                $this->absenceDeduction->syncLateArrivalPenaltiesForMonth($employee, $billingMonth);
            }
        });

        return back()->with('status', 'Regularization approved.');
    }

    public function rejectRegularization(Request $request, AttendanceRegularizationRequest $regularization): RedirectResponse
    {
        DB::transaction(function () use ($request, $regularization): void {
            $locked = AttendanceRegularizationRequest::query()
                ->with('employee.workInformation')
                ->lockForUpdate()
                ->findOrFail($regularization->id);

            $this->authorizeRegularizationAction($request, $locked);

            if ($locked->status !== 'requested') {
                throw ValidationException::withMessages([
                    'status' => "Only requested regularization requests can be rejected (current status: {$locked->status}).",
                ]);
            }

            $locked->update(['status' => 'rejected']);

            $employee = $locked->employee;
            $timezone = $this->lateArrival->resolveTimezone($employee);
            $fromLocal = $locked->from_at->copy()->timezone($timezone);
            $toLocal = $locked->to_at->copy()->timezone($timezone);

            foreach ($this->billingMonthsInRange($fromLocal, $toLocal) as $billingMonth) {
                $this->absenceDeduction->syncLateArrivalPenaltiesForMonth($employee, $billingMonth);
            }
        });

        return back()->with('status', 'Regularization rejected.');
    }

    public function reporting(Request $request): View
    {
        if (! $request->user()?->isSuperAdmin()) {
            abort(403);
        }

        $now = $this->businessNow();
        $monthInput = $request->string('month')->trim()->toString();
        $month = preg_match('/^\d{4}-\d{2}$/', $monthInput) ? $monthInput : $now->format('Y-m');
        $monthStart = Carbon::createFromFormat('Y-m', $month, $this->businessTimezone())->startOfMonth()->toDateString();
        $monthEnd = Carbon::createFromFormat('Y-m', $month, $this->businessTimezone())->endOfMonth()->toDateString();

        $today = $now->toDateString();

        $presentToday = AttendanceRecord::query()->whereDate('attendance_date', $today)->distinct('employee_id')->count('employee_id');
        $openToday = AttendanceRecord::query()->whereDate('attendance_date', $today)->whereNull('check_out_at')->count();
        $regularizationPending = AttendanceRegularizationRequest::query()->where('status', 'requested')->count();
        $workedMinutesToday = (int) AttendanceRecord::query()->whereDate('attendance_date', $today)->sum('worked_minutes');

        $lateArrivals = AttendanceRecord::query()
            ->whereDate('attendance_date', '>=', $monthStart)
            ->whereDate('attendance_date', '<=', $monthEnd)
            ->where('work_mode', 'office')
            ->where('is_late', true)
            ->where('status', '!=', 'cancelled')
            ->get(['employee_id', 'attendance_date'])
            ->unique(fn (AttendanceRecord $item): string => $item->employee_id.':'.$item->attendance_date->toDateString())
            ->count();

        $lateDeductionDays = (float) LeaveDeduction::query()
            ->where('billing_month', $month)
            ->where('source_type', 'late_arrival')
            ->sum('days');

        $latePayrollDebitDays = (float) PayrollDeduction::query()
            ->where('billing_month', $month)
            ->where('source_type', 'late_arrival')
            ->whereNotIn('status', ['waived', 'cancelled'])
            ->sum('salary_debit_days');

        $summary = AttendanceRecord::query()
            ->select([
                'employee_id',
                DB::raw('COUNT(*) as days_present'),
                DB::raw('SUM(worked_minutes) as total_worked_minutes'),
                DB::raw("SUM(CASE WHEN work_mode = 'office' AND is_late = 1 AND status != 'cancelled' THEN 1 ELSE 0 END) as late_days"),
            ])
            ->whereDate('attendance_date', '>=', $monthStart)
            ->whereDate('attendance_date', '<=', $monthEnd)
            ->with('employee.workInformation.department')
            ->groupBy('employee_id')
            ->orderByDesc('late_days')
            ->orderByDesc('days_present')
            ->limit(20)
            ->get();

        $deductionsByEmployee = LeaveDeduction::query()
            ->select(['employee_id', DB::raw('SUM(days) as total_days')])
            ->where('billing_month', $month)
            ->where('source_type', 'late_arrival')
            ->groupBy('employee_id')
            ->pluck('total_days', 'employee_id');

        return view('attendance.reporting', [
            'month' => $month,
            'presentToday' => $presentToday,
            'openToday' => $openToday,
            'regularizationPending' => $regularizationPending,
            'workedToday' => $this->formatMinutes($workedMinutesToday),
            'lateArrivals' => $lateArrivals,
            'lateDeductionDays' => $lateDeductionDays,
            'latePayrollDebitDays' => $latePayrollDebitDays,
            'summary' => $summary,
            'deductionsByEmployee' => $deductionsByEmployee,
        ]);
    }

    private function resolveOptionalEmployee(Request $request): ?Employee
    {
        $user = $request->user();

        if ($user?->employee) {
            return $user->employee->load('workInformation.jobPosition');
        }

        if ($user?->isSuperAdmin()) {
            return null;
        }

        abort(403, 'Employee profile is required for attendance.');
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

    private function canApproveOrRejectRegularization(?User $user, AttendanceRegularizationRequest $regularization): bool
    {
        return $user?->isSuperAdmin() ?? false;
    }

    private function authorizeRegularizationAction(Request $request, AttendanceRegularizationRequest $regularization): void
    {
        if (! $this->canApproveOrRejectRegularization($request->user(), $regularization)) {
            abort(403);
        }
    }

    private function parseDateTimeInTimezone(string $value, string $attendanceDate, string $timezone): Carbon
    {
        $trimmed = trim($value);

        if (preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $trimmed) === 1) {
            return Carbon::parse($attendanceDate.' '.$trimmed, $timezone);
        }

        return Carbon::parse($trimmed, $timezone);
    }

    /**
     * @return list<string>
     */
    private function billingMonthsInRange(Carbon $fromLocal, Carbon $toLocal): array
    {
        $cursor = $fromLocal->copy()->startOfMonth();
        $end = $toLocal->copy()->startOfMonth();
        $months = [];

        while ($cursor->lte($end)) {
            $months[] = $cursor->format('Y-m');
            $cursor->addMonth();
        }

        return $months;
    }

    private function formatMinutes(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
