<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\MasterSetting;
use App\Models\PayrollPayslip;
use App\Models\Timesheet;
use App\Models\WorkFromHomeDay;
use App\Services\LateArrivalService;
use App\Services\LeaveBalanceService;
use App\Services\Payroll\PayslipSnapshotService;
use App\Services\WorkFromHomePolicyService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class EmployeePortalController extends Controller
{
    public function dashboard(
        Request $request,
        LateArrivalService $lateArrival,
        LeaveBalanceService $leaveBalance,
        WorkFromHomePolicyService $wfhPolicy,
    ): View {
        $employee = $this->employeeFor($request);
        $employee->load([
            'workInformation.company',
            'workInformation.department',
            'workInformation.jobPosition',
            'workInformation.reportingManager',
            'assignedProjects',
        ]);

        $timezone = $lateArrival->resolveTimezone($employee);
        $nowLocal = Carbon::now($timezone);
        $today = $nowLocal->toDateString();
        $currentMonth = $nowLocal->format('Y-m');

        $todayAttendance = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', $today)
            ->latest('id')
            ->first();

        $isWfhToday = WorkFromHomeDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('wfh_date', $today)
            ->whereIn('status', ['intimated', 'approved'])
            ->exists();

        $leaveSummary = $leaveBalance->balanceSummary($employee);
        $wfhQuota = $wfhPolicy->quotaSummary($employee, $currentMonth);

        $approvedPayslipsCount = PayrollPayslip::query()
            ->where('employee_id', $employee->id)
            ->whereIn('status', ['approved', 'done'])
            ->count();

        $timesheets = Timesheet::desktopSynced()
            ->with('project', 'task')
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
            'todayAttendance' => $todayAttendance,
            'isWfhToday' => $isWfhToday,
            'timezone' => $timezone,
            'leaveSummary' => $leaveSummary,
            'wfhQuota' => $wfhQuota,
            'approvedPayslipsCount' => $approvedPayslipsCount,
        ]);
    }

    public function editProfile(Request $request): View
    {
        $employee = $this->employeeFor($request);
        $employee->load([
            'workInformation.company',
            'workInformation.department',
            'workInformation.jobPosition',
            'workInformation.reportingManager',
        ]);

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
            'marital_status' => ['nullable', 'in:single,married,divorced'],
            'qualification' => ['nullable', 'string', 'max:100'],
            'emergency_contact_name' => ['nullable', 'string', 'max:100'],
            'emergency_contact' => ['nullable', 'string', 'max:30'],
            'emergency_contact_relation' => ['nullable', 'string', 'max:50'],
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

    public function showPayslip(Request $request, PayrollPayslip $payslip, PayslipSnapshotService $snapshots): View
    {
        $employee = $this->employeeFor($request);

        abort_unless(
            $payslip->employee_id === $employee->id && in_array($payslip->status, ['approved', 'done'], true),
            403
        );

        $payslip->load('employee.workInformation.jobPosition', 'employee.workInformation.company', 'employee.bankDetail', 'batch');
        $snapshot = $payslip->calculation_snapshot ?: $snapshots->build($payslip);

        return view('employee-portal.payslip-show', [
            'employee' => $employee,
            'payslip' => $payslip,
            'snapshot' => $snapshot,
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
        $slip['company'] = $snapshots->resolveCompanyHeaderForSnapshot($payslip, $slip);

        $pdf = Pdf::loadView('payroll.payslip-pdf', [
            'payslip' => $payslip,
            'slip' => $slip,
        ])->setPaper('a4');

        return $pdf->download(($payslip->reference ?: 'payslip').'.pdf');
    }

    public function timesheets(Request $request): View
    {
        $employee = $this->employeeFor($request);
        $employee->load('workInformation.department');

        $status = $request->string('status')->trim()->toString();
        $projectId = $request->integer('project_id');

        $query = Timesheet::desktopSynced()
            ->where('employee_id', $employee->id)
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->when($projectId > 0, fn ($q) => $q->where('project_id', $projectId));

        $timesheets = (clone $query)
            ->with('project', 'task')
            ->latest('date')
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        $totalHours = (float) (clone $query)->sum('hours_spent');

        return view('employee-portal.timesheets', [
            'employee' => $employee,
            'timesheets' => $timesheets,
            'totalHours' => $totalHours,
            'projects' => $employee->assignedProjects()->orderBy('name')->get(),
            'selectedStatus' => $status,
            'selectedProjectId' => $projectId,
        ]);
    }

    public function timesheetShow(Request $request, Timesheet $timesheet): View
    {
        $employee = $this->employeeFor($request);

        abort_unless($timesheet->employee_id === $employee->id, 403);
        abort_unless($timesheet->source === 'desktop' && filled($timesheet->desktop_uuid), 404);

        $timesheet->load('project', 'task', 'department', 'logs');

        return view('employee-portal.timesheet-show', [
            'employee' => $employee,
            'timesheet' => $timesheet,
        ]);
    }

    private function employeeFor(Request $request): Employee
    {
        $employee = $request->user()?->employee()->first();
        abort_unless($employee !== null, 403, 'No employee profile is linked to your user account.');

        return $employee;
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
