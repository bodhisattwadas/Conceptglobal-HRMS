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
            || $user->hasAnyModulePermission(['wfh.request', 'wfh.manage'])
            || ($user->isEmployee() && (bool) $user->employee?->is_active);
    }

    public function canApprove(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasAnyModulePermission(['wfh.approve', 'wfh.manage']);
    }

    public function canReport(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasAnyModulePermission(['wfh.report', 'wfh.manage']);
    }

    public function canManageAll(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasModulePermission('wfh.manage');
    }

    public function canAccess(User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasAnyModulePermission([
                'wfh.request',
                'wfh.team.view',
                'wfh.approve',
                'wfh.manage',
                'wfh.report',
            ])
            || ($user->isEmployee() && (bool) $user->employee?->is_active);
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
        return $this->canManageAll($user);
    }

    public function canApproveRequest(User $user, LeaveRequest $request): bool
    {
        if (! $this->canApprove($user)) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $actorEmployee = $this->employee($user);
        if ($actorEmployee !== null && (int) $request->employee_id === (int) $actorEmployee->id) {
            return false;
        }

        if ($this->canManageAll($user)) {
            return true;
        }

        $request->loadMissing('employee.workInformation');

        return $user->hasModulePermission('wfh.approve')
            && $request->employee !== null
            && $this->isSrManagerOf($user, $request->employee);
    }

    public function scopeVisible(Builder $query, User $user): Builder
    {
        abort_unless($this->canAccess($user), 403);
        if ($this->canManageAll($user) || $user->hasModulePermission('wfh.report')) {
            return $query;
        }

        $employee = $this->employee($user);
        abort_unless($employee, 403, 'Your user account is not linked to an employee.');

        if ($user->hasAnyModulePermission(['wfh.approve', 'wfh.team.view'])) {
            return $query->where(fn (Builder $query) => $query->where('employee_id', $employee->id)
                ->orWhereHas('employee.workInformation', fn (Builder $query) => $query->where('reporting_manager_id', $employee->id)));
        }

        return $query->where('employee_id', $employee->id);
    }

    public function authorizeView(User $user, LeaveRequest $request): void
    {
        abort_unless($this->canAccess($user), 403);
        if ($this->canManageAll($user) || $user->hasModulePermission('wfh.report')) {
            return;
        }

        $request->loadMissing('employee.workInformation');
        $employee = $this->employee($user);
        $allowed = $employee && (
            $request->employee_id === $employee->id
            || ($user->hasAnyModulePermission(['wfh.approve', 'wfh.team.view'])
                && $request->employee !== null
                && $this->isSrManagerOf($user, $request->employee))
        );

        abort_unless($allowed, 403);
    }

    public function authorizeApprove(User $user, LeaveRequest $request): void
    {
        abort_unless($this->canApproveRequest($user, $request), 403);
    }

    public function authorizeChange(User $user, LeaveRequest $request): void
    {
        if ($this->canManageAll($user)) {
            return;
        }

        abort_unless($this->canRequest($user) && $request->employee_id === $this->employee($user)?->id, 403);
    }
}
