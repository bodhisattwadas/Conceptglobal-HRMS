<?php

namespace App\Http\Controllers\AttendanceApp;

use App\Models\AttendanceRecord;
use App\Services\AttendanceApp\AttendanceReadService;
use App\Services\AttendanceApp\CaptureService;
use App\Services\AttendanceApp\ScanService;
use App\Services\LateArrivalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmployeeCaptureController extends BaseAttendanceApiController
{
    public function __construct(
        private readonly ScanService $scanService,
        private readonly CaptureService $captureService,
        private readonly AttendanceReadService $readService,
        private readonly LateArrivalService $lateArrival,
    ) {}

    public function scan(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return $this->errorResponse($request, 'AUTH_REQUIRED', 'Authentication required.', 401);
        }

        $validated = $request->validate([
            'qr_payload' => ['required', 'string', 'max:256'],
            'request_id' => ['required', 'string', 'min:8', 'max:100'],
        ]);

        $result = $this->scanService->scan(
            $user,
            (string) $validated['qr_payload'],
            trim((string) $validated['request_id']),
            $request
        );

        return $this->jsonNoStore($result);
    }

    public function status(Request $request, string $scanId): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return $this->errorResponse($request, 'AUTH_REQUIRED', 'Authentication required.', 401);
        }

        return $this->jsonNoStore($this->captureService->status($user, $scanId));
    }

    public function cancel(Request $request, string $scanId): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return $this->errorResponse($request, 'AUTH_REQUIRED', 'Authentication required.', 401);
        }

        return $this->jsonNoStore($this->captureService->cancel($user, $scanId, $request));
    }

    public function submit(Request $request, string $scanId): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return $this->errorResponse($request, 'AUTH_REQUIRED', 'Authentication required.', 401);
        }

        $validated = $request->validate([
            'capture_grant' => ['required', 'string', 'min:16', 'max:256'],
            'request_id' => ['required', 'string', 'min:8', 'max:100'],
            'photo' => ['required', 'file'],
        ]);

        $receipt = $this->captureService->submit(
            $user,
            $scanId,
            (string) $validated['capture_grant'],
            trim((string) $validated['request_id']),
            $request->file('photo'),
            $request
        );

        return $this->jsonNoStore([
            'status' => 'recorded',
            'receipt' => $receipt,
        ], 201);
    }

    public function history(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $user?->employee;

        if (! $employee || ! $employee->is_active) {
            return $this->errorResponse($request, 'EMPLOYEE_INACTIVE', 'Active employee profile required.', 403);
        }

        $timezone = $this->lateArrival->resolveTimezone($employee);
        $paginator = $this->readService->employeeHistory($employee, $request->integer('per_page', 20));

        return $this->jsonNoStore([
            'records' => $paginator->getCollection()->map(fn (AttendanceRecord $record): array => [
                'id' => $record->id,
                'business_date' => $record->attendance_date?->toDateString(),
                'check_in_local' => $record->check_in_at?->copy()->timezone($timezone)->format('H:i'),
                'check_out_local' => $record->check_out_at?->copy()->timezone($timezone)->format('H:i'),
                'worked_minutes' => (int) $record->worked_minutes,
                'source' => $record->source,
                'work_mode' => $record->work_mode,
                'arrival_status' => $record->arrival_status,
                'is_late' => (bool) $record->is_late,
                'late_minutes' => (int) $record->late_minutes,
                'status' => $record->status,
                'captures' => $record->captures->map(fn ($c): array => [
                    'id' => $c->id,
                    'punch_type' => $c->punch_type,
                    'uploaded_at' => $c->uploaded_at?->copy()->utc()->toIso8601String(),
                    'available' => $c->purged_at === null,
                ])->values()->all(),
            ])->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
