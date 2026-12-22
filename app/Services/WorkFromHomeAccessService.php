<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class WorkFromHomeAccessService
{
    public function employee(User $user): ?Employee
    {
        return $user->employee;
    }

    public function canRequest(User $user): bool
    {
        return $user->isSuperAdmin()
            || ($user->isEmployee() && (bool) $user->employee?->is_active);
    }

    public function canApprove(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function canReport(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function canManageAll(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function canAccess(User $user): bool
    {
        return $this->canRequest($user);
    }

    public function isSrManagerOf(User $user, Employee $employee): bool
    {
        $manager = $this->employee($user);
        if (! $manager || $manager->id === $employee->id) {
            return false;
        }

        $employee->loadMissing('workInformation');

        return $employee->workInformation?->reporting_manager_id === $manager->id;
    }

    public function canRecordExcessAbsence(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function canApproveRequest(User $user, LeaveRequest $request): bool
    {
        return $user->isSuperAdmin();
    }

    public function scopeVisible(Builder $query, User $user): Builder
    {
        abort_unless($this->canAccess($user), 403);
        if ($user->isSuperAdmin()) {
            return $query;
        }

        $employee = $this->employee($user);
        abort_unless($employee, 403, 'Your user account is not linked to an employee.');

        return $query->where('employee_id', $employee->id);
    }

    public function authorizeView(User $user, LeaveRequest $request): void
    {
        abort_unless($this->canAccess($user), 403);
        if ($user->isSuperAdmin()) {
            return;
        }

        $employee = $this->employee($user);
        abort_unless($employee && $request->employee_id === $employee->id, 403);
    }

    public function authorizeApprove(User $user, LeaveRequest $request): void
    {
        abort_unless($this->canApproveRequest($user, $request), 403);
    }

    public function authorizeChange(User $user, LeaveRequest $request): void
    {
        if ($user->isSuperAdmin()) {
            return;
        }

        abort_unless($this->canRequest($user) && $request->employee_id === $this->employee($user)?->id, 403);
    }
}
