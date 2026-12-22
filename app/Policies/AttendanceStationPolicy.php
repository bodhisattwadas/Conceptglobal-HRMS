<?php

namespace App\Policies;

use App\Models\AttendanceStation;
use App\Models\User;

class AttendanceStationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function view(User $user, AttendanceStation $station): bool
    {
        return $user->isSuperAdmin();
    }

    public function manage(User $user, ?AttendanceStation $station = null): bool
    {
        return $user->isSuperAdmin();
    }

    public function operate(User $user, AttendanceStation $station): bool
    {
        return $user->isSuperAdmin();
    }

    public function revoke(User $user, AttendanceStation $station): bool
    {
        return $user->isSuperAdmin();
    }

    public function matchesCompanyScope(User $user, AttendanceStation $station): bool
    {
        return $user->isSuperAdmin();
    }
}
