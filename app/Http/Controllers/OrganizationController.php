<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Department;
use App\Models\JobPosition;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'company_ids' => ['array'],
            'company_ids.*' => ['exists:companies,id'],
        ]);

        $department = Department::create(['name' => $data['name']]);
        $department->companies()->sync($data['company_ids'] ?? []);

        return back()->with('status', 'Department created.');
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

