<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRequest;
use Illuminate\Http\Request;
use Illuminate\View\View;

class HrAdministrationController extends Controller
{
    public function departments(Request $request): View
    {
        $today = now()->toDateString();

        $departments = Department::query()
            ->when($request->string('search')->toString(), fn ($query, string $search) => $query->where('name', 'like', "%{$search}%"))
            ->orderByRaw("CASE name
                WHEN 'Administration' THEN 1
                WHEN 'Management' THEN 2
                WHEN 'Professional Services' THEN 3
                WHEN 'Research & Development' THEN 4
                WHEN 'Sales' THEN 5
                ELSE 99
            END")
            ->orderBy('name')
            ->get()
            ->map(function (Department $department) use ($today): array {
                $employeeIds = Employee::active()
                    ->whereHas('workInformation', fn ($query) => $query->where('department_id', $department->id))
                    ->pluck('id');

                $employees = $employeeIds->count();
                $timeOff = $employeeIds->isEmpty()
                    ? 0
                    : LeaveRequest::query()
                        ->notWorkFromHome()
                        ->whereIn('employee_id', $employeeIds)
                        ->where('status', 'to_approve')
                        ->count();
                $absenceCurrent = $employeeIds->isEmpty()
                    ? 0
                    : LeaveRequest::query()
                        ->notWorkFromHome()
                        ->whereIn('employee_id', $employeeIds)
                        ->where('status', 'approved')
                        ->whereDate('from_date', '<=', $today)
                        ->whereDate('to_date', '>=', $today)
                        ->distinct('employee_id')
                        ->count('employee_id');

                return [
                    'id' => $department->id,
                    'name' => $department->name,
                    'is_active' => $department->is_active,
                    'employees' => $employees,
                    'time_off' => $timeOff,
                    'allocation' => 0,
                    'applicants' => 0,
                    'absence_current' => $absenceCurrent,
                    'absence_total' => $employees,
                ];
            });

        return view('hr-administration.departments', [
            'departments' => $departments,
        ]);
    }

    public function employees(Request $request): View
    {
        $employees = Employee::with(['workInformation.department', 'workInformation.jobPosition'])
            ->when($request->filled('department_id'), function ($query) use ($request): void {
                $query->whereHas('workInformation', fn ($query) => $query->where('department_id', $request->integer('department_id')));
            })
            ->when($request->string('search')->toString(), function ($query, string $search): void {
                $query->where(fn ($query) => $query
                    ->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%"));
            })
            ->orderBy('first_name')
            ->paginate(22)
            ->withQueryString();

        $departments = Department::orderBy('name')->get();

        return view('hr-administration.employees', [
            'employees' => $employees,
            'departments' => $departments,
            'departmentCounts' => $departments->mapWithKeys(fn (Department $department) => [
                $department->id => Employee::whereHas('workInformation', fn ($query) => $query->where('department_id', $department->id))->count(),
            ]),
        ]);
    }

    public function announcementCreate(): View
    {
        return view('hr-administration.announcement-create');
    }

    public function transferCreate(): View
    {
        return view('hr-administration.transfer-create', [
            'employees' => Employee::orderBy('first_name')->get(),
        ]);
    }

    public function legalCase(): View
    {
        return view('hr-administration.legal-case');
    }

    public function resignation(): View
    {
        return view('hr-administration.resignation');
    }

    public function custodyCreate(): View
    {
        return view('hr-administration.custody-create', [
            'employees' => Employee::orderBy('first_name')->get(),
        ]);
    }

    public function shiftWorkingTimes(): View
    {
        return view('hr-administration.shifts-working-times', [
            'departments' => Department::orderBy('name')->get(),
        ]);
    }
}
