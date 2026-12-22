<?php

namespace App\Http\Controllers\AttendanceApp;

use App\Models\AttendanceCaptureSession;
use App\Models\AttendanceSession;
use App\Models\AttendanceStation;
use App\Models\Company;
use App\Services\AttendanceApp\AttendanceReadService;
use App\Services\AttendanceApp\CaptureService;
use App\Services\AttendanceApp\StationSessionService;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StationController extends BaseAttendanceApiController
{
    public function __construct(
        private readonly StationSessionService $sessionService,
        private readonly CaptureService $captureService,
        private readonly AttendanceReadService $readService,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('viewAny', AttendanceStation::class)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'Station operator permission required.', 403);
        }

        $user->loadMissing('employee.workInformation');
        $companyId = $user->isSuperAdmin() ? null : $user->employee?->workInformation?->company_id;

        $stations = AttendanceStation::query()
            ->with(['company:id,name', 'currentSession:id,station_id,status,punch_mode,started_at,last_activity_at,sequence'])
            ->when(! $user->isSuperAdmin(), function ($q) use ($companyId): void {
                if ($companyId === null) {
                    $q->whereRaw('1 = 0');

                    return;
                }
                $q->where('company_id', $companyId);
            })
            ->orderBy('name')
            ->get();

        $now = Carbon::now();

        return $this->jsonNoStore([
            'stations' => $stations->map(function (AttendanceStation $station) use ($now): array {
                $active = $station->currentSession;
                $hasLiveSession = $active !== null
                    && $active->isActive()
                    && ! $this->sessionService->hasIdleTimedOut($active, $now);

                return [
                    'id' => $station->id,
                    'company_id' => $station->company_id,
                    'company_name' => $station->company?->name,
                    'name' => $station->name,
                    'code' => $station->code,
                    'location_label' => $station->location_label,
                    'is_active' => (bool) $station->is_active,
                    'allowed_modes' => $station->resolvedAllowedModes(),
                    'active_session' => $hasLiveSession ? [
                        'id' => $active->id,
                        'mode' => $active->punch_mode,
                        'started_at' => $active->started_at?->copy()->utc()->toIso8601String(),
                        'sequence' => (int) $active->sequence,
                    ] : null,
                ];
            })->values()->all(),
            'companies' => $user->isSuperAdmin()
                ? Company::query()->orderByDesc('is_active')->orderBy('name')->get(['id', 'name'])
                : [],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('manage', AttendanceStation::class)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'Station management permission required.', 403);
        }

        $validated = $request->validate([
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'name' => ['required', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:40'],
            'location_label' => ['nullable', 'string', 'max:160'],
            'is_active' => ['nullable', 'boolean'],
            'allowed_modes' => ['nullable', 'array', 'min:1'],
            'allowed_modes.*' => ['string', Rule::in(AttendanceStation::VALID_MODES)],
        ]);

        $resolvedCompanyId = isset($validated['company_id']) && (int) $validated['company_id'] > 0
            ? (int) $validated['company_id']
            : null;

        if (! $user->isSuperAdmin()) {
            $userCompanyId = $user->employee?->workInformation?->company_id;
            if ($userCompanyId === null) {
                return $this->errorResponse($request, 'NOT_AUTHORIZED', 'Your employee profile has no company assigned.', 403);
            }
            if ($resolvedCompanyId !== null && $resolvedCompanyId !== (int) $userCompanyId) {
                return $this->errorResponse($request, 'NOT_AUTHORIZED', 'Cannot create stations for another company.', 403);
            }
            $resolvedCompanyId = (int) $userCompanyId;
        } elseif ($resolvedCompanyId === null) {
            $defaultCompany = Company::query()->orderByDesc('is_hq')->orderByDesc('is_active')->orderBy('id')->first();
            if ($defaultCompany === null) {
                $defaultCompany = Company::create([
                    'name' => (string) config('app.name', 'Primary Company'),
                    'is_hq' => true,
                    'is_active' => true,
                    'created_by_id' => $user->id,
                ]);
            }
            $resolvedCompanyId = (int) $defaultCompany->id;
        }

        $normalizedCode = isset($validated['code']) && trim((string) $validated['code']) !== ''
            ? strtoupper(trim((string) $validated['code']))
            : null;

        if ($normalizedCode !== null
            && AttendanceStation::query()
                ->where('company_id', $resolvedCompanyId)
                ->where('code', $normalizedCode)
                ->exists()) {
            return $this->errorResponse($request, 'VALIDATION_ERROR', 'This station code is already used for this company.', 422);
        }

        $station = AttendanceStation::create([
            'company_id' => $resolvedCompanyId,
            'name' => trim($validated['name']),
            'code' => $normalizedCode,
            'location_label' => isset($validated['location_label']) ? trim((string) $validated['location_label']) : null,
            'is_active' => $validated['is_active'] ?? true,
            'allowed_modes' => $validated['allowed_modes'] ?? AttendanceStation::VALID_MODES,
            'created_by' => $user->id,
        ]);

        $this->audit->log('attendance_app.station.created', $station, null, [
            'company_id' => $station->company_id,
            'name' => $station->name,
        ], $request);

        return $this->jsonNoStore([
            'station' => [
                'id' => $station->id,
                'company_id' => $station->company_id,
                'name' => $station->name,
                'code' => $station->code,
                'location_label' => $station->location_label,
                'is_active' => (bool) $station->is_active,
                'allowed_modes' => $station->resolvedAllowedModes(),
            ],
        ], 201);
    }

    public function update(Request $request, AttendanceStation $station): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('manage', $station)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'Station management permission required.', 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'location_label' => ['nullable', 'string', 'max:160'],
            'is_active' => ['sometimes', 'boolean'],
            'allowed_modes' => ['sometimes', 'array', 'min:1'],
            'allowed_modes.*' => ['string', Rule::in(AttendanceStation::VALID_MODES)],
        ]);

        $station->fill($validated)->save();

        $this->audit->log('attendance_app.station.updated', $station, null, [
            'is_active' => (bool) $station->is_active,
        ], $request);

        return $this->jsonNoStore([
            'station' => [
                'id' => $station->id,
                'company_id' => $station->company_id,
                'name' => $station->name,
                'code' => $station->code,
                'location_label' => $station->location_label,
                'is_active' => (bool) $station->is_active,
                'allowed_modes' => $station->resolvedAllowedModes(),
            ],
        ]);
    }

    public function startSession(Request $request, AttendanceStation $station): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('operate', $station)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'You are not allowed to operate this station.', 403);
        }

        $validated = $request->validate([
            'mode' => ['nullable', 'string', Rule::in(AttendanceStation::VALID_MODES)],
        ]);

        $mode = (string) ($validated['mode'] ?? AttendanceStation::MODE_AUTO);
        $started = $this->sessionService->startSession($station, $user, $mode, $request);

        return $this->jsonNoStore([
            'session_id' => $started['session']->id,
            'station_id' => $station->id,
            'station_name' => $station->name,
            'location_label' => $station->location_label,
            'mode' => $started['session']->punch_mode,
            'status' => $started['session']->status,
            'sequence' => (int) $started['token']->sequence,
            'qr_payload' => $started['qr_payload'],
            'needs_refresh' => false,
            'server_time' => $started['server_time']->copy()->utc()->toIso8601String(),
            'expires_at' => $started['token']->expires_at->copy()->utc()->toIso8601String(),
            'poll_interval_ms' => (int) config('attendance_app.poll_interval_ms', 1000),
        ], 201);
    }

    public function currentQr(Request $request, AttendanceSession $session): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('operate', $session)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'You are not allowed to access this session.', 403);
        }

        return $this->jsonNoStore($this->sessionService->readCurrentQr($session));
    }

    public function refreshQr(Request $request, AttendanceSession $session): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('operate', $session)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'You are not allowed to refresh this session.', 403);
        }

        return $this->jsonNoStore($this->sessionService->refreshQr($session, $user));
    }

    public function stopSession(Request $request, AttendanceSession $session): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('operate', $session)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'You are not allowed to stop this session.', 403);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $stopped = $this->sessionService->stopSession(
            $session,
            $user,
            $validated['reason'] ?? null,
            false,
            $request
        );

        return $this->jsonNoStore([
            'session_id' => $stopped->id,
            'status' => $stopped->status,
            'ended_at' => $stopped->ended_at?->copy()->utc()->toIso8601String(),
            'pending_grants_behavior' => 'unexpired_pending_grants_may_complete',
        ]);
    }

    public function revokeSession(Request $request, AttendanceSession $session): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('revoke', $session)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'Security revocation permission required.', 403);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $revoked = $this->sessionService->stopSession(
            $session,
            $user,
            $validated['reason'] ?? 'Security revocation',
            true,
            $request
        );

        return $this->jsonNoStore([
            'session_id' => $revoked->id,
            'status' => $revoked->status,
            'ended_at' => $revoked->ended_at?->copy()->utc()->toIso8601String(),
            'pending_grants_behavior' => 'all_pending_grants_revoked',
        ]);
    }

    public function summary(Request $request, AttendanceSession $session): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('operate', $session)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'You are not allowed to view this session.', 403);
        }

        return $this->jsonNoStore($this->sessionService->summary($session));
    }

    public function sessions(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('viewAny', AttendanceStation::class)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'Station operator permission required.', 403);
        }

        $validated = $request->validate([
            'station_id' => ['nullable', 'integer', 'min:1'],
            'date' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = $this->readService->sessionHistory($user, $validated);

        return $this->jsonNoStore([
            'sessions' => $paginator->getCollection()->map(fn (AttendanceSession $s): array => [
                'id' => $s->id,
                'station_id' => $s->station_id,
                'station_name' => $s->station?->name ?? 'Station',
                'company_name' => $s->station?->company?->name,
                'mode' => $s->punch_mode,
                'status' => $s->status,
                'sequence' => (int) $s->sequence,
                'initiated_by' => $s->initiator?->name,
                'stopped_by' => $s->stopper?->name,
                'stop_reason' => $s->stop_reason,
                'started_at' => $s->started_at?->copy()->utc()->toIso8601String(),
                'ended_at' => $s->ended_at?->copy()->utc()->toIso8601String(),
                'accepted_scans_count' => (int) $s->accepted_scans_count,
                'completed_captures_count' => (int) $s->completed_captures_count,
            ])->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function scans(Request $request, AttendanceSession $session): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('operate', $session)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'You are not allowed to view this session.', 403);
        }

        $now = Carbon::now();
        $paginator = $this->readService->sessionScans($session, $request->integer('per_page', 25));

        return $this->jsonNoStore([
            'scans' => $paginator->getCollection()->map(function (AttendanceCaptureSession $cs) use ($now): array {
                $stage = $cs->status;
                if ($stage === AttendanceCaptureSession::STATUS_ISSUED && $now->gte($cs->expires_at)) {
                    $stage = AttendanceCaptureSession::STATUS_EXPIRED;
                }

                return [
                    'scan_id' => $cs->scan_id,
                    'employee_name' => $cs->employee?->full_name ?? 'Employee',
                    'badge_id' => $cs->employee?->badge_id,
                    'mode' => $cs->punch_mode,
                    'stage' => $stage === AttendanceCaptureSession::STATUS_ISSUED ? 'awaiting_capture' : $stage,
                    'accepted_at' => $cs->accepted_at?->copy()->utc()->toIso8601String(),
                    'completed_at' => $cs->completed_at?->copy()->utc()->toIso8601String(),
                ];
            })->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function todaySummary(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('viewAny', AttendanceStation::class)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'Station operator permission required.', 403);
        }

        return $this->jsonNoStore($this->readService->adminTodaySummary($user));
    }

    public function submitCapture(Request $request, AttendanceSession $session, string $scanId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('operate', $session)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'You are not allowed to submit captures for this station.', 403);
        }

        $validated = $request->validate([
            'request_id' => ['required', 'string', 'min:8', 'max:100'],
            'photo' => ['required', 'file'],
        ]);

        $receipt = $this->captureService->submitFromStation(
            $user,
            $session,
            $scanId,
            trim((string) $validated['request_id']),
            $request->file('photo'),
            $request
        );

        return $this->jsonNoStore([
            'status' => 'recorded',
            'receipt' => $receipt,
        ], 201);
    }

    public function cancelCapture(Request $request, AttendanceSession $session, string $scanId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('operate', $session)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'You are not allowed to cancel captures for this station.', 403);
        }

        return $this->jsonNoStore($this->captureService->cancelFromStation($user, $session, $scanId, $request));
    }
}
