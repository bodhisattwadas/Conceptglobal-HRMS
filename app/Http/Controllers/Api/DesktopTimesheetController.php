<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\Timesheet;
use App\Models\TimesheetSetting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TimesheetProgressService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DesktopTimesheetController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'machine.ip' => ['nullable', 'string', 'max:45'],
            'machine.mac' => ['nullable', 'string', 'max:17'],
        ]);

        $user = User::query()->where('email', $credentials['email'])->first();
        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => 'Invalid email or password.',
            ]);
        }

        $employee = $user->employee()->with('workInformation.department')->first();
        if (! $employee || ! $employee->is_active) {
            throw ValidationException::withMessages([
                'email' => 'No active employee profile is linked to this user.',
            ]);
        }

        if ($user->requiresPasswordReset()) {
            throw ValidationException::withMessages([
                'email' => 'Password reset required. Please sign in to the web portal and set a new password first.',
            ]);
        }

        $token = Str::random(80);
        $user->forceFill([
            'desktop_api_token_hash' => hash('sha256', $token),
            'desktop_api_token_last_used_at' => now(),
            'desktop_last_login_machine_ip' => $credentials['machine']['ip'] ?? $request->ip(),
            'desktop_last_login_machine_mac' => $credentials['machine']['mac'] ?? null,
        ])->save();

        app(AuditLogger::class)->log('desktop.login', $user, null, [
            'employee_id' => $employee->id,
            'machine_ip' => $credentials['machine']['ip'] ?? null,
            'machine_mac' => $credentials['machine']['mac'] ?? null,
            'server_ip' => $request->ip(),
        ], $request);

        return response()->json([
            'token_type' => 'Bearer',
            'token' => $token,
            'user' => $this->userPayload($user, $employee),
            'settings' => $this->settingsPayload(),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        [$user, $employee] = $this->authenticatedEmployee($request);

        return response()->json([
            'user' => $this->userPayload($user, $employee),
        ]);
    }

    public function bootstrap(Request $request): JsonResponse
    {
        [$user, $employee] = $this->authenticatedEmployee($request);

        return response()->json([
            'user' => $this->userPayload($user, $employee),
            'settings' => $this->settingsPayload(),
            'projects' => Project::query()
                ->whereHas('assignees', fn ($query) => $query->whereKey($employee->id))
                ->where('status', '!=', 'cancelled')
                ->orderBy('name')
                ->get()
                ->map(fn (Project $project): array => [
                    'id' => $project->id,
                    'name' => $project->name,
                    'code' => $project->code,
                ])->values(),
        ]);
    }

    public function timesheets(Request $request): JsonResponse
    {
        [$user, $employee] = $this->authenticatedEmployee($request);

        $filters = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => array_values(array_filter([
                'nullable',
                'date',
                $request->filled('from_date') ? 'after_or_equal:from_date' : null,
            ])),
            'status' => ['nullable', 'string', 'max:40'],
            'per_page' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $perPage = max(1, min(200, (int) ($filters['per_page'] ?? 50)));

        $paginator = Timesheet::query()
            ->with('project', 'task')
            ->where('employee_id', $employee->id)
            ->when(! empty($filters['from_date']), fn ($query) => $query->whereDate('date', '>=', $filters['from_date']))
            ->when(! empty($filters['to_date']), fn ($query) => $query->whereDate('date', '<=', $filters['to_date']))
            ->when(! empty($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->latest('date')
            ->latest('id')
            ->paginate($perPage);

        return response()->json([
            'timesheets' => $paginator->getCollection()
                ->map(fn (Timesheet $timesheet): array => $this->timesheetPayload($timesheet, $user))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function storeTimesheet(Request $request, TimesheetProgressService $progress): JsonResponse
    {
        [$user, $employee] = $this->authenticatedEmployee($request);

        $data = $request->validate([
            'id' => ['nullable', 'integer', 'exists:timesheets,id'],
            'desktop_uuid' => ['nullable', 'uuid'],
            'project_id' => ['required', 'exists:projects,id'],
            'project_task_id' => ['nullable', 'exists:project_tasks,id'],
            'date' => ['required', 'date'],
            'start_time' => ['nullable', 'string'],
            'end_time' => ['nullable', 'string'],
            'hours_spent' => ['required', 'numeric', 'gt:0', 'max:24'],
            'timer_elapsed_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'timer_logs' => ['nullable', 'array'],
            'timer_logs.*.action' => ['nullable', 'string', 'max:80'],
            'timer_logs.*.time' => ['nullable', 'string', 'max:80'],
            'timer_logs.*.elapsed' => ['nullable', 'string', 'max:40'],
            'timer_logs.*.total' => ['nullable', 'string', 'max:40'],
            'timer_logs.*.note' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_billable' => ['nullable', 'boolean'],
            'submit_final' => ['nullable', 'boolean'],
            'status' => ['nullable', 'string', 'in:draft,running'],
            'machine.ip' => ['nullable', 'string', 'max:45'],
            'machine.mac' => ['nullable', 'string', 'max:17'],
        ]);

        $project = Project::query()
            ->whereKey($data['project_id'])
            ->where('status', '!=', 'cancelled')
            ->first();

        if (! $project) {
            throw ValidationException::withMessages([
                'project_id' => 'Selected project is not available.',
            ]);
        }

        $isAssigned = $project->assignees()->whereKey($employee->id)->exists();
        if (! $isAssigned) {
            throw ValidationException::withMessages([
                'project_id' => 'Selected project is not assigned to you.',
            ]);
        }

        if (! empty($data['project_task_id'])) {
            $taskBelongsToProject = ProjectTask::query()
                ->whereKey($data['project_task_id'])
                ->where('project_id', $data['project_id'])
                ->exists();

            if (! $taskBelongsToProject) {
                throw ValidationException::withMessages([
                    'project_task_id' => 'Selected task does not belong to selected project.',
                ]);
            }
        }

        $desktopUuid = $data['desktop_uuid'] ?? null;
        $existingTimesheet = null;

        if ($desktopUuid) {
            $existingTimesheet = Timesheet::query()
                ->where('desktop_uuid', $desktopUuid)
                ->first();
        }

        if (! $existingTimesheet && isset($data['id'])) {
            $existingTimesheet = Timesheet::query()->find($data['id']);
        }

        if ($existingTimesheet && $existingTimesheet->employee_id !== $employee->id) {
            abort(403, 'This desktop timesheet belongs to another employee.');
        }

        if ($existingTimesheet && ! in_array($existingTimesheet->status, ['draft', 'running'], true)) {
            abort(409, 'Final submitted timesheets cannot be changed from the desktop app.');
        }

        $isFinalSubmit = $data['submit_final'] ?? false;
        $status = $isFinalSubmit ? 'submitted' : ($data['status'] ?? 'draft');
        $desktopUuid ??= $existingTimesheet?->desktop_uuid ?? (string) Str::uuid();
        $oldTask = $existingTimesheet?->task;

        if ($status === 'running') {
            $runningQuery = Timesheet::query()
                ->where('employee_id', $employee->id)
                ->where('status', 'running');

            if ($existingTimesheet) {
                $runningQuery->whereKeyNot($existingTimesheet->id);
            }

            if ($runningQuery->exists()) {
                abort(409, 'Stop the currently running timesheet before starting another one.');
            }
        }

        $payload = [
            'company_id' => $project->company_id,
            'employee_id' => $employee->id,
            'department_id' => $employee->workInformation?->department_id,
            'project_id' => $data['project_id'],
            'project_task_id' => $data['project_task_id'] ?? null,
            'date' => $data['date'],
            'start_time' => $this->normalizeTime($data['start_time'] ?? null, 'start_time'),
            'end_time' => $this->normalizeTime($data['end_time'] ?? null, 'end_time'),
            'hours_spent' => $data['hours_spent'],
            'timer_elapsed_seconds' => $data['timer_elapsed_seconds'] ?? 0,
            'timer_logs' => $data['timer_logs'] ?? [],
            'description' => $data['description'] ?? null,
            'is_billable' => $data['is_billable'] ?? true,
            'status' => $status,
            'submitted_at' => $isFinalSubmit ? now() : null,
            'submitted_by' => $isFinalSubmit ? $employee->user_id : null,
            'source' => 'desktop',
            'desktop_uuid' => $desktopUuid,
            'desktop_submitted_machine_ip' => $isFinalSubmit ? ($data['machine']['ip'] ?? $request->ip()) : $existingTimesheet?->desktop_submitted_machine_ip,
            'desktop_submitted_machine_mac' => $isFinalSubmit ? ($data['machine']['mac'] ?? null) : $existingTimesheet?->desktop_submitted_machine_mac,
        ];

        if ($existingTimesheet) {
            $existingTimesheet->update($payload);
            $timesheet = $existingTimesheet->refresh();
        } else {
            $timesheet = Timesheet::query()->create($payload);
        }

        if ($isFinalSubmit) {
            app(AuditLogger::class)->log('desktop.timesheet.submitted', $timesheet, null, [
                'employee_id' => $employee->id,
                'desktop_uuid' => $timesheet->desktop_uuid,
                'machine_ip' => $data['machine']['ip'] ?? null,
                'machine_mac' => $data['machine']['mac'] ?? null,
                'server_ip' => $request->ip(),
            ], $request);
        }

        $progress->recalculateTask($timesheet->task);
        if ($oldTask && $oldTask->id !== $timesheet->project_task_id) {
            $progress->recalculateTask($oldTask);
        }

        return response()->json([
            'timesheet' => $this->timesheetPayload($timesheet->load('project', 'task'), $user),
        ], $timesheet->wasRecentlyCreated ? 201 : 200);
    }

    public function deleteTimesheet(Request $request, Timesheet $timesheet, TimesheetProgressService $progress): JsonResponse
    {
        [, $employee] = $this->authenticatedEmployee($request);

        if ($timesheet->employee_id !== $employee->id) {
            abort(403, 'This desktop timesheet belongs to another employee.');
        }

        if (! in_array($timesheet->status, ['draft', 'running'], true)) {
            abort(409, 'Only draft or running timesheets can be deleted from the desktop app.');
        }

        $task = $timesheet->task;
        $timesheet->forceDelete();

        if ($task) {
            $progress->recalculateTask($task);
        }

        return response()->json([
            'message' => 'Timesheet deleted.',
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        [$user] = $this->authenticatedEmployee($request);

        $user->forceFill([
            'desktop_api_token_hash' => null,
            'desktop_api_token_last_used_at' => null,
        ])->save();

        app(AuditLogger::class)->log('desktop.logout', $user, null, [
            'server_ip' => $request->ip(),
        ], $request);

        return response()->json([
            'message' => 'Logged out.',
        ]);
    }

    private function authenticatedEmployee(Request $request): array
    {
        $token = $request->bearerToken();
        abort_if(! is_string($token) || $token === '', 401, 'Missing bearer token.');

        $user = User::query()
            ->where('desktop_api_token_hash', hash('sha256', $token))
            ->first();

        abort_if(! $user, 401, 'Invalid bearer token.');
        abort_unless($user->hasValidAccessLevel(), 403, 'Account role is not authorized.');

        $ttlDays = max(1, (int) config('auth.desktop_token_ttl_days', 30));
        if ($user->desktop_api_token_last_used_at !== null
            && $user->desktop_api_token_last_used_at->lt(now()->subDays($ttlDays))) {
            $user->forceFill([
                'desktop_api_token_hash' => null,
                'desktop_api_token_last_used_at' => null,
            ])->save();

            abort(401, 'Token expired. Please login again.');
        }

        $user->forceFill(['desktop_api_token_last_used_at' => now()])->save();

        $employee = $user->employee()->with('workInformation.department')->first();
        abort_if(! $employee || ! $employee->is_active, 403, 'No active employee profile is linked to this user.');
        abort_if($user->requiresPasswordReset(), 403, 'Password reset required. Please sign in to the web portal and set a new password.');

        return [$user, $employee];
    }

    private function userPayload(User $user, Employee $employee): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'employee' => [
                'id' => $employee->id,
                'name' => $employee->full_name,
                'email' => $employee->email,
                'department' => $employee->workInformation?->department?->name,
            ],
        ];
    }

    private function settingsPayload(): array
    {
        $settings = TimesheetSetting::firstOrCreate([]);

        return [
            'timer_timeout_seconds' => (int) $settings->desktop_timer_timeout_seconds,
        ];
    }

    private function timesheetPayload(Timesheet $timesheet, ?User $user = null): array
    {
        $isSuperAdmin = $user?->isSuperAdmin() ?? $timesheet->employee?->user?->isSuperAdmin() ?? false;

        return [
            'id' => $timesheet->id,
            'desktop_uuid' => $timesheet->desktop_uuid,
            'date' => $timesheet->date?->toDateString(),
            'project' => [
                'id' => $timesheet->project_id,
                'name' => $timesheet->project?->name,
            ],
            'task' => [
                'id' => $timesheet->project_task_id,
                'title' => $timesheet->task?->title,
            ],
            'start_time' => $timesheet->start_time,
            'end_time' => $timesheet->end_time,
            'hours_spent' => (float) $timesheet->hours_spent,
            'timer_elapsed_seconds' => (int) $timesheet->timer_elapsed_seconds,
            'timer_logs' => $timesheet->timer_logs ?? [],
            'description' => $timesheet->description,
            'is_billable' => (bool) $timesheet->is_billable,
            'status' => $timesheet->status,
            'source' => $timesheet->source,
            'desktop_submitted_machine_ip' => $timesheet->desktop_submitted_machine_ip,
            'desktop_submitted_machine_mac' => $timesheet->desktop_submitted_machine_mac,
            'web_url' => $isSuperAdmin
                ? route('timesheets.show', $timesheet)
                : route('employee.timesheets.show', $timesheet),
        ];
    }

    private function normalizeTime(?string $value, string $field = 'start_time'): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $trimmed = trim($value);

        foreach (['H:i', 'H:i:s', 'h:i A', 'h:i:s A'] as $format) {
            try {
                $parsed = Carbon::createFromFormat($format, $trimmed);
                $errors = Carbon::getLastErrors();
                $hasErrors = is_array($errors)
                    && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0);
                if ($parsed !== false && ! $hasErrors) {
                    return $parsed->format('H:i:s');
                }
            } catch (\Throwable) {
                //
            }
        }

        if (preg_match('/^\d+:\d+(?::\d+)?$/', $trimmed) === 1) {
            throw ValidationException::withMessages([
                $field => 'Invalid time format.',
            ]);
        }

        try {
            return Carbon::parse($trimmed)->format('H:i:s');
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                $field => 'Invalid time format.',
            ]);
        }
    }
}
