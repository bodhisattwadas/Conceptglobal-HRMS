<?php

namespace App\Policies;

use App\Models\AttendanceSession;
use App\Models\User;

class AttendanceSessionPolicy
{
    public function __construct(
        private readonly AttendanceStationPolicy $stationPolicy,
    ) {}

    public function operate(User $user, AttendanceSession $session): bool
    {
        $session->loadMissing('station');

        return $session->station !== null
            && $this->stationPolicy->operate($user, $session->station);
    }

    public function revoke(User $user, AttendanceSession $session): bool
    {
        $session->loadMissing('station');

        return $session->station !== null
            && $this->stationPolicy->revoke($user, $session->station);
    }
}
