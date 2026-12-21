<?php

namespace App\Policies;

use App\Models\AttendanceStation;
use App\Models\User;

class AttendanceStationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyModulePermission([
            'attendance.station.operate',
            'attendance.station.manage',
            'attendance.station.revoke',
        ]);
    }

    public function view(User $user, AttendanceStation $station): bool
    {
        return $this->viewAny($user) && $this->matchesCompanyScope($user, $station);
    }

    public function manage(User $user, ?AttendanceStation $station = null): bool
    {
        if (! $user->hasModulePermission('attendance.station.manage')) {
            return false;
        }

        return $station === null || $this->matchesCompanyScope($user, $station);
    }

    public function operate(User $user, AttendanceStation $station): bool
    {
        if (! $user->hasAnyModulePermission(['attendance.station.operate', 'attendance.station.manage'])) {
            return false;
        }

        return $this->matchesCompanyScope($user, $station);
    }

    public function revoke(User $user, AttendanceStation $station): bool
    {
        if (! $user->hasModulePermission('attendance.station.revoke')) {
            return false;
        }

        return $this->matchesCompanyScope($user, $station);
    }

    public function matchesCompanyScope(User $user, AttendanceStation $station): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        $companyId = $user->employee?->workInformation?->company_id;

        return $companyId !== null && (int) $companyId === (int) $station->company_id;
    }
}
