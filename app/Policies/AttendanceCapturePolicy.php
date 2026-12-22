<?php

namespace App\Policies;

use App\Models\AttendanceCapture;
use App\Models\User;

class AttendanceCapturePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyModulePermission([
            'attendance.captures.view',
            'attendance.station.manage',
        ]);
    }

    public function viewPhoto(User $user, AttendanceCapture $capture): bool
    {
        $user->loadMissing('employee.workInformation');

        if ($user->employee !== null && (int) $user->employee->id === (int) $capture->employee_id) {
            return true;
        }

        if (! $user->hasModulePermission('attendance.captures.view')) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $capture->loadMissing('employee.workInformation');
        $actorCompanyId = $user->employee?->workInformation?->company_id;
        $targetCompanyId = $capture->employee?->workInformation?->company_id;

        return $actorCompanyId !== null
            && $targetCompanyId !== null
            && (int) $actorCompanyId === (int) $targetCompanyId;
    }
}
