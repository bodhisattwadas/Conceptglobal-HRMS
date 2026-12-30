<?php

namespace App\Http\Controllers\AttendanceApp;

use App\Models\AttendanceCapture;
use App\Models\AttendanceRecord;
use App\Services\AttendanceApp\AttendanceReadService;
use App\Services\AttendanceApp\AttendanceWriter;
use App\Services\AttendanceApp\CaptureStorageService;
use App\Services\AuditLogger;
use App\Services\LateArrivalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class AdminAttendanceController extends BaseAttendanceApiController
{
    public function __construct(
        private readonly AttendanceReadService $readService,
        private readonly AttendanceWriter $attendanceWriter,
        private readonly CaptureStorageService $storage,
        private readonly LateArrivalService $lateArrival,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('viewAny', AttendanceCapture::class)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'HR or attendance admin permission required.', 403);
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date'],
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = $this->readService->adminAttendance($user, $validated);
        $canViewPhotos = $user->hasModulePermission('attendance.captures.view');

        return $this->jsonNoStore([
            'records' => $paginator->getCollection()->map(function (AttendanceRecord $record) use ($canViewPhotos): array {
                $timezone = $record->employee
                    ? $this->lateArrival->resolveTimezone($record->employee)
                    : (string) config('app.timezone', 'Asia/Kolkata');

                return [
                    'id' => $record->id,
                    'employee' => [
                        'id' => $record->employee_id,
                        'name' => $record->employee?->full_name,
                        'badge_id' => $record->employee?->badge_id,
                        'company' => $record->employee?->workInformation?->company?->name,
                        'department' => $record->employee?->workInformation?->department?->name,
                    ],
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
                        'photo_url' => ($canViewPhotos && $c->purged_at === null)
                            ? url("/api/attendance-app/v1/admin/captures/{$c->id}/photo")
                            : null,
                    ])->values()->all(),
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

    public function photo(Request $request, AttendanceCapture $capture): Response
    {
        $user = $request->user();
        if (! $user || ! Gate::forUser($user)->allows('viewPhoto', $capture)) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'You are not allowed to view this photo.', 403);
        }

        if ($user->employee === null || (int) $user->employee->id !== (int) $capture->employee_id) {
            $this->audit->log('attendance_app.capture.photo_viewed', $capture, null, [
                'employee_id' => $capture->employee_id,
                'attendance_record_id' => $capture->attendance_record_id,
                'punch_type' => $capture->punch_type,
            ], $request);
        }

        return $this->storage->streamPrivateResponse($capture);
    }

    public function update(Request $request, AttendanceRecord $record): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->isSuperAdmin()) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'Super Admin permission is required to edit attendance records.', 403);
        }

        $validated = $request->validate([
            'attendance_date' => ['required', 'date'],
            'check_in_at' => ['required', 'string', 'max:40'],
            'check_out_at' => ['nullable', 'string', 'max:40'],
            'work_mode' => ['required', 'in:office,wfh'],
            'status' => ['nullable', 'in:open,closed,regularized,cancelled'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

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

        $timezone = $updated->employee
            ? $this->lateArrival->resolveTimezone($updated->employee)
            : (string) config('app.timezone', 'Asia/Kolkata');

        return $this->jsonNoStore([
            'message' => 'Attendance record updated.',
            'record' => [
                'id' => $updated->id,
                'business_date' => $updated->attendance_date?->toDateString(),
                'check_in_local' => $updated->check_in_at?->copy()->timezone($timezone)->format('H:i'),
                'check_out_local' => $updated->check_out_at?->copy()->timezone($timezone)->format('H:i'),
                'worked_minutes' => (int) $updated->worked_minutes,
                'work_mode' => $updated->work_mode,
                'arrival_status' => $updated->arrival_status,
                'is_late' => (bool) $updated->is_late,
                'late_minutes' => (int) $updated->late_minutes,
                'status' => $updated->status,
            ],
        ]);
    }

    public function destroy(Request $request, AttendanceRecord $record): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->isSuperAdmin()) {
            return $this->errorResponse($request, 'NOT_AUTHORIZED', 'Super Admin permission is required to delete attendance records.', 403);
        }

        $recordId = $record->id;
        $this->attendanceWriter->deleteRecord($record, $user, $request);

        return $this->jsonNoStore([
            'message' => 'Attendance record deleted.',
            'deleted_id' => $recordId,
        ]);
    }
}
