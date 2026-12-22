<?php

namespace App\Services\AttendanceApp;

use App\Models\AttendanceCapture;
use App\Models\AttendanceCaptureSession;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\AttendanceStation;
use App\Models\Employee;
use App\Models\User;
use App\Models\WorkFromHomeDay;
use App\Services\LateArrivalService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;

class AttendanceReadService
{
    public function __construct(
        private readonly LateArrivalService $lateArrival,
    ) {}

    /**
     * Build the authenticated user's profile, capabilities, and current attendance status.
     *
     * @return array<string, mixed>
     */
    public function profile(User $user): array
    {
        $user->loadMissing('employee.workInformation.company', 'employee.workInformation.department');
        $employee = $user->employee;

        $canOperateStations = Gate::forUser($user)->allows('viewAny', AttendanceStation::class);
        $canManageStations = Gate::forUser($user)->allows('manage', AttendanceStation::class);
        $canRevokeSessions = $user->hasModulePermission('attendance.station.revoke');
        $canViewCaptures = Gate::forUser($user)->allows('viewAny', AttendanceCapture::class);

        $todayStatus = null;
        if ($employee !== null && $employee->is_active) {
            $timezone = $this->lateArrival->resolveTimezone($employee);
            $today = Carbon::now($timezone)->toDateString();

            $record = AttendanceRecord::query()
                ->where('employee_id', $employee->id)
                ->whereDate('attendance_date', $today)
                ->orderBy('id')
                ->first();

            $isWfhToday = WorkFromHomeDay::query()
                ->where('employee_id', $employee->id)
                ->whereDate('wfh_date', $today)
                ->whereIn('status', ['intimated', 'approved'])
                ->exists();

            $todayStatus = [
                'business_date' => $today,
                'timezone' => $timezone,
                'is_wfh_today' => $isWfhToday,
                'checked_in' => $record !== null && $record->check_in_at !== null,
                'checked_out' => $record !== null && $record->check_out_at !== null,
                'check_in_local' => $record?->check_in_at?->copy()->timezone($timezone)->format('H:i'),
                'check_out_local' => $record?->check_out_at?->copy()->timezone($timezone)->format('H:i'),
                'worked_minutes' => (int) ($record?->worked_minutes ?? 0),
                'arrival_status' => $record?->arrival_status,
                'is_late' => (bool) ($record?->is_late ?? false),
                'late_minutes' => (int) ($record?->late_minutes ?? 0),
                'cutoff_time' => LateArrivalService::CUTOFF_TIME,
            ];
        }

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'access_level' => $user->access_level,
            ],
            'employee' => $employee !== null ? [
                'id' => $employee->id,
                'name' => $employee->full_name,
                'badge_id' => $employee->badge_id,
                'is_active' => (bool) $employee->is_active,
                'company_id' => $employee->workInformation?->company_id,
                'company_name' => $employee->workInformation?->company?->name,
                'department_name' => $employee->workInformation?->department?->name,
            ] : null,
            'capabilities' => [
                'can_scan' => $employee !== null && (bool) $employee->is_active,
                'can_operate_stations' => $canOperateStations,
                'can_manage_stations' => $canManageStations,
                'can_revoke_sessions' => $canRevokeSessions,
                'can_view_captures' => $canViewCaptures,
            ],
            'today' => $todayStatus,
            'config' => [
                'capture_source' => (string) config('attendance_app.photo.capture_source', 'station'),
                'poll_interval_ms' => (int) config('attendance_app.poll_interval_ms', 1000),
                'qr_ttl_seconds' => (int) config('attendance_app.qr_ttl_seconds', 20),
                'capture_grant_ttl_seconds' => (int) config('attendance_app.capture_grant_ttl_seconds', 60),
                'max_upload_kb' => (int) config('attendance_app.photo.max_upload_kb', 2048),
            ],
        ];
    }

    public function employeeHistory(Employee $employee, int $perPage = 20): LengthAwarePaginator
    {
        $perPage = max(1, min(100, $perPage));

        return AttendanceRecord::query()
            ->with(['captures' => fn ($q) => $q->select(['id', 'attendance_record_id', 'punch_type', 'uploaded_at', 'purged_at'])])
            ->where('employee_id', $employee->id)
            ->orderByDesc('attendance_date')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function adminAttendance(User $actor, array $filters = []): LengthAwarePaginator
    {
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $date = is_string($filters['date'] ?? null) ? trim($filters['date']) : '';
        $month = is_string($filters['month'] ?? null) ? trim($filters['month']) : '';
        $search = is_string($filters['search'] ?? null) ? trim($filters['search']) : '';

        $actorCompanyId = $actor->isSuperAdmin()
            ? null
            : $actor->employee?->workInformation?->company_id;

        return AttendanceRecord::query()
            ->with([
                'employee.workInformation.company',
                'employee.workInformation.department',
                'captures' => fn ($q) => $q->select(['id', 'attendance_record_id', 'punch_type', 'uploaded_at', 'purged_at']),
            ])
            ->when(! $actor->isSuperAdmin(), function ($q) use ($actorCompanyId): void {
                if ($actorCompanyId === null) {
                    $q->whereRaw('1 = 0');

                    return;
                }

                $q->whereHas('employee.workInformation', fn ($w) => $w->where('company_id', $actorCompanyId));
            })
            ->when($date !== '', fn ($q) => $q->whereDate('attendance_date', $date))
            ->when($month !== '' && preg_match('/^\d{4}-\d{2}$/', $month) === 1, function ($q) use ($month): void {
                $start = Carbon::createFromFormat('!Y-m', $month)->startOfMonth()->toDateString();
                $end = Carbon::createFromFormat('!Y-m', $month)->endOfMonth()->toDateString();
                $q->whereDate('attendance_date', '>=', $start)
                    ->whereDate('attendance_date', '<=', $end);
            })
            ->when($search !== '', function ($q) use ($search): void {
                $q->whereHas('employee', function ($emp) use ($search): void {
                    $emp->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('badge_id', 'like', "%{$search}%");
                });
            })
            ->orderByDesc('attendance_date')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * Scoped today summary counts for the Admin Dashboard (uses existing HRMS attendance definitions).
     *
     * @return array<string, int|string>
     */
    public function adminTodaySummary(User $actor): array
    {
        $timezone = (string) config('app.timezone', 'Asia/Kolkata');
        $today = Carbon::now($timezone)->toDateString();
        $actorCompanyId = $actor->isSuperAdmin()
            ? null
            : $actor->employee?->workInformation?->company_id;

        $baseQuery = AttendanceRecord::query()
            ->whereDate('attendance_date', $today)
            ->where('status', '!=', 'cancelled')
            ->when(! $actor->isSuperAdmin(), function ($q) use ($actorCompanyId): void {
                if ($actorCompanyId === null) {
                    $q->whereRaw('1 = 0');

                    return;
                }
                $q->whereHas('employee.workInformation', fn ($w) => $w->where('company_id', $actorCompanyId));
            });

        $activeStations = AttendanceStation::query()
            ->where('is_active', true)
            ->whereNotNull('current_session_id')
            ->when(! $actor->isSuperAdmin(), function ($q) use ($actorCompanyId): void {
                if ($actorCompanyId === null) {
                    $q->whereRaw('1 = 0');

                    return;
                }
                $q->where('company_id', $actorCompanyId);
            })
            ->count();

        return [
            'business_date' => $today,
            'checked_in_today' => (clone $baseQuery)->distinct('employee_id')->count('employee_id'),
            'open_today' => (clone $baseQuery)->whereNull('check_out_at')->count(),
            'late_today' => (clone $baseQuery)->where('work_mode', 'office')->where('is_late', true)->count(),
            'active_sessions' => $activeStations,
        ];
    }

    /**
     * Scoped paginated station session history.
     *
     * @param  array<string, mixed>  $filters
     */
    public function sessionHistory(User $actor, array $filters = []): LengthAwarePaginator
    {
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $stationId = (int) ($filters['station_id'] ?? 0);
        $date = is_string($filters['date'] ?? null) ? trim($filters['date']) : '';
        $actorCompanyId = $actor->isSuperAdmin()
            ? null
            : $actor->employee?->workInformation?->company_id;

        return AttendanceSession::query()
            ->with(['station.company', 'initiator:id,name', 'stopper:id,name'])
            ->withCount([
                'captureSessions as accepted_scans_count',
                'captureSessions as completed_captures_count' => fn ($q) => $q->where('status', AttendanceCaptureSession::STATUS_COMPLETED),
            ])
            ->when(! $actor->isSuperAdmin(), function ($q) use ($actorCompanyId): void {
                if ($actorCompanyId === null) {
                    $q->whereRaw('1 = 0');

                    return;
                }
                $q->whereHas('station', fn ($s) => $s->where('company_id', $actorCompanyId));
            })
            ->when($stationId > 0, fn ($q) => $q->where('station_id', $stationId))
            ->when($date !== '', fn ($q) => $q->whereDate('started_at', $date))
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function sessionScans(AttendanceSession $session, int $perPage = 25): LengthAwarePaginator
    {
        $perPage = max(1, min(100, $perPage));

        return AttendanceCaptureSession::query()
            ->with(['employee:id,first_name,last_name,badge_id'])
            ->where('session_id', $session->id)
            ->orderByDesc('accepted_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
