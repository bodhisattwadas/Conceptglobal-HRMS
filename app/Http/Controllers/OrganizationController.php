<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Department;
use App\Models\JobPosition;
use App\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class OrganizationController extends Controller
{
    public function index(): View
    {
        return view('organization.index', [
            'menu' => request()->string('menu', 'companies')->toString(),
            'companies' => Company::latest()->get(),
            'departments' => Department::with('companies')->latest()->get(),
            'jobPositions' => JobPosition::with('department', 'companies')->latest()->get(),
        ]);
    }

    public function storeCompany(Request $request): RedirectResponse
    {
        $data = $this->validatedCompany($request);

        if ($request->hasFile('logo')) {
            $data['logo_path'] = $request->file('logo')->store('company-logos', 'public');
        }

        Company::create($data);

        return back()->with('status', 'Company created.');
    }

    public function editCompany(Company $company): View
    {
        return view('organization.company-edit', ['company' => $company]);
    }

    public function updateCompany(Request $request, Company $company): RedirectResponse
    {
        $data = $this->validatedCompany($request);

        if ($request->hasFile('logo')) {
            if ($company->logo_path) {
                Storage::disk('public')->delete($company->logo_path);
            }

            $data['logo_path'] = $request->file('logo')->store('company-logos', 'public');
        }

        $company->update($data);

        return redirect()
            ->route('organization.index', ['menu' => 'companies'])
            ->with('status', 'Company updated.');
    }

    public function storeDepartment(Request $request): RedirectResponse
    {
        $data = $this->validatedDepartment($request);

        $department = Department::create([
            'name' => $data['name'],
            'is_active' => $data['is_active'],
        ]);
        $department->companies()->sync($data['company_ids'] ?? []);

        return back()->with('status', 'Department created.');
    }

    public function editDepartment(Department $department): View
    {
        $department->load('companies');

        return view('organization.department-edit', [
            'department' => $department,
            'companies' => Company::latest()->get(),
            'returnTo' => request()->string('return_to')->toString(),
        ]);
    }

    public function updateDepartment(Request $request, Department $department, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $this->validatedDepartment($request, $department);

        DB::transaction(function () use ($request, $department, $data, $auditLogger): void {
            $oldValues = [
                'name' => $department->name,
                'is_active' => $department->is_active,
                'company_ids' => $department->companies()->pluck('companies.id')->all(),
            ];

            $department->update([
                'name' => $data['name'],
                'is_active' => $data['is_active'],
            ]);
            $department->companies()->sync($data['company_ids'] ?? []);

            $auditLogger->log(
                'department.updated',
                $department,
                $oldValues,
                [
                    'name' => $department->name,
                    'is_active' => $department->is_active,
                    'company_ids' => $department->companies()->pluck('companies.id')->all(),
                ],
                $request
            );
        });

        return $this->departmentRedirect($request)->with('status', 'Department updated.');
    }

    public function destroyDepartment(Request $request, Department $department, AuditLogger $auditLogger): RedirectResponse
    {
        try {
            $errorMessage = DB::transaction(function () use ($request, $department, $auditLogger): ?string {
                $lockedDepartment = Department::whereKey($department->id)->lockForUpdate()->firstOrFail();
                $hasEmployees = $lockedDepartment->workInformation()->exists();
                $hasJobPositions = $lockedDepartment->jobPositions()->exists();

                if ($hasEmployees && $hasJobPositions) {
                    return 'This department has assigned employees and job positions and cannot be deleted.';
                }

                if ($hasEmployees) {
                    return 'This department has assigned employees and cannot be deleted.';
                }

                if ($hasJobPositions) {
                    return 'This department has job positions and cannot be deleted.';
                }

                $snapshot = [
                    'id' => $lockedDepartment->id,
                    'name' => $lockedDepartment->name,
                    'is_active' => $lockedDepartment->is_active,
                    'company_ids' => $lockedDepartment->companies()->pluck('companies.id')->all(),
                ];

                $lockedDepartment->companies()->detach();
                $lockedDepartment->delete();

                $auditLogger->log('department.deleted', Department::class, $snapshot, null, $request);

                return null;
            });
        } catch (QueryException) {
            return $this->departmentRedirect($request)->withErrors([
                'department' => 'This department has related records and cannot be deleted.',
            ]);
        }

        if ($errorMessage !== null) {
            return $this->departmentRedirect($request)->withErrors([
                'department' => $errorMessage,
            ]);
        }

        return $this->departmentRedirect($request)->with('status', 'Department deleted.');
    }

    public function storeJobPosition(Request $request): RedirectResponse
    {
        $data = $this->validatedJobPosition($request);

        $position = JobPosition::create([
            'department_id' => $data['department_id'],
            'name' => $data['name'],
        ]);
        $position->companies()->sync($data['company_ids'] ?? []);

        return back()->with('status', 'Job position created.');
    }

    public function editJobPosition(JobPosition $jobPosition): View
    {
        $jobPosition->load('companies');

        return view('organization.job-position-edit', [
            'position' => $jobPosition,
            'companies' => Company::latest()->get(),
            'departments' => Department::latest()->get(),
        ]);
    }

    public function updateJobPosition(Request $request, JobPosition $jobPosition): RedirectResponse
    {
        $data = $this->validatedJobPosition($request);

        $jobPosition->update([
            'department_id' => $data['department_id'],
            'name' => $data['name'],
        ]);
        $jobPosition->companies()->sync($data['company_ids'] ?? []);

        return redirect()
            ->route('organization.index', ['menu' => 'job-positions'])
            ->with('status', 'Job position updated.');
    }

    public function destroyJobPosition(JobPosition $jobPosition): RedirectResponse
    {
        $jobPosition->companies()->detach();
        $jobPosition->delete();

        return redirect()
            ->route('organization.index', ['menu' => 'job-positions'])
            ->with('status', 'Job position deleted.');
    }

    private function validatedCompany(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'address' => ['nullable', 'string'],
            'country' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'zip' => ['nullable', 'string', 'max:30'],
            'is_active' => ['nullable'],
            'logo' => ['nullable', 'image', 'max:2048'],
        ]);

        unset($data['logo']);
        $data['is_active'] = $request->boolean('is_active', true);

        return $data;
    }

    private function validatedDepartment(Request $request, ?Department $department = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'company_ids' => ['nullable', 'array'],
            'company_ids.*' => ['integer', 'exists:companies,id'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $data['is_active'] = $request->has('is_active')
            ? $request->boolean('is_active')
            : ($department?->is_active ?? true);

        return $data;
    }

    private function departmentRedirect(Request $request): RedirectResponse
    {
        if ($request->input('return_to') === 'hr-admin') {
            return redirect()->route('hr-admin.departments.index');
        }

        return redirect()->route('organization.index', ['menu' => 'departments']);
    }

    private function validatedJobPosition(Request $request): array
    {
        return $request->validate([
            'department_id' => ['required', 'exists:departments,id'],
            'name' => ['required', 'string', 'max:100'],
            'company_ids' => ['array'],
            'company_ids.*' => ['exists:companies,id'],
        ]);
    }
}
