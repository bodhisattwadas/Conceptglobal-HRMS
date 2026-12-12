<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\MasterSetting;
use App\Models\PayrollPayslip;
use App\Models\Timesheet;
use App\Services\Payroll\PayslipSnapshotService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class EmployeePortalController extends Controller
{
    public function dashboard(Request $request): View
    {
        $employee = $request->user()->employee()
            ->with('workInformation.department', 'assignedProjects')
            ->firstOrFail();

        $timesheets = Timesheet::desktopSynced()
            ->with('project')
            ->where('employee_id', $employee->id)
            ->latest('date')
            ->latest('id')
            ->limit(20)
            ->get();

        return view('employee-portal.dashboard', [
            'employee' => $employee,
            'projects' => $employee->assignedProjects()->orderBy('name')->get(),
            'timesheets' => $timesheets,
            'totalHours' => $timesheets->sum(fn (Timesheet $row) => (float) $row->hours_spent),
        ]);
    }

    public function editProfile(Request $request): View
    {
        $employee = $this->employeeFor($request);

        return view('employee-portal.profile-edit', [
            'employee' => $employee,
            'documentTypes' => $this->documentTypes(),
        ]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $employee = $this->employeeFor($request);

        $data = $request->validate([
            'profile_photo_file' => [
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:2048',
                'dimensions:min_width=100,min_height=100,max_width=3000,max_height=3000',
            ],
            'first_name' => ['required', 'string', 'max:200'],
            'last_name' => ['nullable', 'string', 'max:200'],
            'phone' => ['nullable', 'string', 'max:30'],
            'gender' => ['nullable', 'in:male,female,other'],
            'date_of_birth' => ['nullable', 'date'],
            'address' => ['nullable', 'string'],
            'country' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'zip' => ['nullable', 'string', 'max:30'],
            'cv_file' => ['nullable', 'file', 'mimes:pdf,doc,docx', 'max:10240'],
            'related_document_types' => ['nullable', 'array'],
            'related_document_types.*' => ['nullable', 'string', 'max:100'],
            'related_documents' => ['nullable', 'array'],
            'related_documents.*' => ['nullable', 'file', 'mimes:pdf,doc,docx,png,jpg,jpeg', 'max:10240'],
        ]);

        if ($request->hasFile('profile_photo_file')) {
            $this->deleteStoredPublicFile($employee->profile_photo_url);
            $data['profile_photo_url'] = Storage::url($this->storeProfilePhoto($request->file('profile_photo_file'), $employee));
        }

        if ($request->hasFile('cv_file')) {
            if ($employee->cv_file_path) {
                Storage::disk('local')->delete($employee->cv_file_path);
                Storage::disk('public')->delete($employee->cv_file_path);
            }

            $data['cv_file_path'] = $this->storeNamedPrivateFile($request->file('cv_file'), $this->employeeFolder($employee).'/cv', 'cv');
        }

        if ($request->hasFile('related_documents')) {
            $existingDocs = $employee->related_document_paths ?? [];
            $newDocs = [];
            $documentTypes = $request->input('related_document_types', []);

            foreach ($request->file('related_documents', []) as $index => $file) {
                if ($file) {
                    $type = trim((string) ($documentTypes[$index] ?? ''));
                    $path = $this->storeNamedPrivateFile($file, $this->employeeFolder($employee).'/related-documents', $type ?: 'document');

                    $newDocs[] = [
                        'type' => $type ?: 'Document',
                        'name' => $file->getClientOriginalName(),
                        'path' => $path,
                        'download_name' => basename($path),
                        'uploaded_at' => now()->toDateTimeString(),
                    ];
                }
            }

            $data['related_document_paths'] = array_values(array_merge($existingDocs, $newDocs));
        }

        unset($data['profile_photo_file'], $data['cv_file'], $data['related_document_types'], $data['related_documents']);

        $employee->update($data);
        $request->user()->update(['name' => $employee->fresh()->full_name ?: $request->user()->name]);

        return redirect()->route('employee.dashboard')->with('status', 'Profile updated.');
    }

    public function downloadCv(Request $request)
    {
        $employee = $this->employeeFor($request);

        abort_unless($employee->cv_file_path && Storage::disk('local')->exists($employee->cv_file_path), 404);

        return Storage::disk('local')->download($employee->cv_file_path, basename($employee->cv_file_path));
    }

    public function downloadDocument(Request $request, int $documentIndex)
    {
        $employee = $this->employeeFor($request);
        $documents = collect($employee->related_document_paths ?? []);
        $document = $documents->get($documentIndex);

        abort_unless(is_array($document) && ! empty($document['path']), 404);
        abort_unless(Storage::disk('local')->exists($document['path']), 404);

        $downloadName = $document['download_name'] ?? basename((string) $document['path']);

        return Storage::disk('local')->download($document['path'], $downloadName);
    }

    public function payslips(Request $request): View
    {
        $employee = $this->employeeFor($request);

        $payslips = PayrollPayslip::query()
            ->with('batch')
            ->where('employee_id', $employee->id)
            ->whereIn('status', ['approved', 'done'])
            ->latest('date_to')
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return view('employee-portal.payslips', [
            'employee' => $employee,
            'payslips' => $payslips,
        ]);
    }

    public function downloadPayslip(Request $request, PayrollPayslip $payslip, PayslipSnapshotService $snapshots): Response
    {
        $employee = $this->employeeFor($request);

        abort_unless(
            $payslip->employee_id === $employee->id && in_array($payslip->status, ['approved', 'done'], true),
            403
        );

        $payslip->load('employee.workInformation.jobPosition', 'employee.workInformation.company', 'employee.bankDetail', 'batch');
        if (! $payslip->calculation_snapshot) {
            $snapshots->persist($payslip);
            $payslip->refresh()->load('employee.workInformation.jobPosition', 'employee.workInformation.company', 'employee.bankDetail', 'batch');
        }

        $slip = $payslip->calculation_snapshot;
        $slip['company'] = $snapshots->companyHeader($payslip->employee);

        $pdf = Pdf::loadView('payroll.payslip-pdf', [
            'payslip' => $payslip,
            'slip' => $slip,
        ])->setPaper('a4');

        return $pdf->download(($payslip->reference ?: 'payslip').'.pdf');
    }

    private function employeeFor(Request $request): Employee
    {
        return $request->user()->employee()->firstOrFail();
    }

    private function storeProfilePhoto($file, Employee $employee): string
    {
        $extension = $file->extension() ?: $file->getClientOriginalExtension();
        $filename = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'profile-photo';

        return $file->storeAs($this->employeeFolder($employee).'/photo', $filename.'-'.now()->format('YmdHis').'.'.$extension, 'public');
    }

    private function storeNamedPrivateFile($file, string $folder, string $fallbackName): string
    {
        $extension = $file->extension() ?: $file->getClientOriginalExtension() ?: 'bin';
        $name = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: Str::slug($fallbackName) ?: 'document';
        $uuid = (string) Str::uuid();

        return $file->storeAs($folder, $name.'-'.now()->format('YmdHis').'-'.$uuid.'.'.$extension, 'local');
    }

    private function employeeFolder(Employee $employee): string
    {
        $name = trim($employee->full_name) !== '' ? $employee->full_name : 'Employee';
        $cleanName = Str::slug($name) ?: 'employee';

        return 'employees/'.$cleanName.'-'.$employee->id;
    }

    private function deleteStoredPublicFile(?string $url): void
    {
        if (! $url || ! str_starts_with($url, '/storage/')) {
            return;
        }

        Storage::disk('public')->delete(Str::after($url, '/storage/'));
    }

    private function documentTypes(): array
    {
        $settings = MasterSetting::firstOrCreate([]);

        return $settings->employee_document_types ?: MasterSetting::DEFAULT_EMPLOYEE_DOCUMENT_TYPES;
    }
}
