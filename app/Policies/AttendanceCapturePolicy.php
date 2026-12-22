<?php

namespace App\Policies;

use App\Models\AttendanceCapture;
use App\Models\User;

class AttendanceCapturePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function viewPhoto(User $user, AttendanceCapture $capture): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        $user->loadMissing('employee');

        return $user->isEmployee()
            && $user->employee !== null
            && $user->employee->is_active
            && (int) $user->employee->id === (int) $capture->employee_id;
    }
}
