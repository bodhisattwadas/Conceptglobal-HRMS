<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\PayrollPayslip;
use App\Models\PayrollReimbursement;
use App\Models\PayrollSetting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Payroll\PayslipSnapshotService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PayrollReimbursementController extends Controller
{
    public const CATEGORIES = [
        'Travel',
        'Medical',
        'Meals',
        'Internet',
        'Office Supplies',
        'Other',
    ];

    public function index(Request $request): View
    {
        $user = $request->user();
        $isPayrollAdmin = $this->isPayrollAdmin($user);

        if (! $isPayrollAdmin && ! $user?->employee) {
            abort(403, 'Employee profile is required to access reimbursements.');
        }

        $status = $request->string('status')->toString();
        $employeeId = $request->integer('employee_id');

        $query = PayrollReimbursement::with('employee.workInformation.department', 'employee.workInformation.reportingManager')
            ->when($status !== '', fn ($q) => $q->where('status', $status));

        if ($isPayrollAdmin) {
            if ($employeeId > 0) {
                $query->where('employee_id', $employeeId);
            }
        } else {
            $query->where('employee_id', $user->employee->id);
        }

        $reimbursements = $query->latest()->paginate(20)->withQueryString();

        return view('payroll.reimbursements-index', [
            'reimbursements' => $reimbursements,
            'status' => $status,
            'employeeId' => $employeeId,
            'isPayrollAdmin' => $isPayrollAdmin,
            'employees' => $isPayrollAdmin ? Employee::orderBy('first_name')->get() : collect(),
        ]);
    }

    public function create(Request $request): View
    {
        $user = $request->user();
        $canManagePayroll = $this->canManagePayroll($user);

        if (! $canManagePayroll && ! $user?->employee) {
            abort(403, 'Employee profile is required to submit a reimbursement.');
        }

        $settings = PayrollSetting::firstOrCreate([], [
            'default_currency_code' => 'INR',
            'default_working_days_per_month' => 26,
            'default_working_hours_per_day' => 8,
        ]);
        $employees = $canManagePayroll
            ? Employee::with('workInformation')->orderBy('first_name')->get()
            : collect([$user->employee->loadMissing('workInformation')]);

        return view('payroll.reimbursement-form', [
            'employees' => $employees,
            'canSelectEmployee' => $canManagePayroll,
            'categories' => self::CATEGORIES,
            'defaultCurrencyCode' => $settings->default_currency_code ?: 'INR',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $canManagePayroll = $this->canManagePayroll($user);

        if (! $canManagePayroll && ! $user?->employee) {
            abort(403, 'Employee profile is required to submit a reimbursement.');
        }

        $rules = [
            'title' => ['required', 'string', 'max:180'],
            'category' => ['required', 'string', 'max:80'],
            'expense_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'currency_code' => ['nullable', 'string', 'max:10'],
            'description' => ['nullable', 'string', 'max:2000'],
            'document' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', 'max:10240'],
            'documents' => ['nullable', 'array'],
            'documents.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', 'max:10240'],
        ];

        if ($canManagePayroll) {
            $rules['employee_id'] = ['required', 'exists:employees,id'];
        }

        $data = $request->validate($rules);

        $employee = $canManagePayroll
            ? Employee::with('workInformation')->findOrFail($data['employee_id'])
            : $user->employee->loadMissing('workInformation');

        $uploadedFiles = [];
        if ($request->hasFile('document')) {
            $uploadedFiles[] = $request->file('document');
        }
        if ($request->hasFile('documents')) {
            foreach ((array) $request->file('documents') as $file) {
                if ($file) {
                    $uploadedFiles[] = $file;
                }
            }
        }

        $attachments = [];
        foreach ($uploadedFiles as $file) {
            $path = $file->store("reimbursements/{$employee->id}", 'local');
            $attachments[] = [
                'name' => $file->getClientOriginalName(),
                'path' => $path,
                'mime' => $file->getMimeType() ?: $file->getClientMimeType(),
                'size' => $file->getSize(),
                'uploaded_at' => now()->toIso8601String(),
            ];
        }

        $status = 'submitted';
        $settings = PayrollSetting::firstOrCreate([], [
            'default_currency_code' => 'INR',
            'default_working_days_per_month' => 26,
            'default_working_hours_per_day' => 8,
        ]);

        try {
            $reimbursement = DB::transaction(function () use ($data, $employee, $attachments, $status, $user, $settings): PayrollReimbursement {
                $record = PayrollReimbursement::create([
                    'reimbursement_number' => 'RMB-TMP-'.Str::lower(Str::random(24)),
                    'employee_id' => $employee->id,
                    'company_id' => $employee->workInformation?->company_id,
                    'title' => $data['title'],
                    'category' => $data['category'],
                    'expense_date' => $data['expense_date'],
                    'amount' => round((float) $data['amount'], 2),
                    'currency_code' => ($data['currency_code'] ?? null) ?: ($settings->default_currency_code ?: 'INR'),
                    'description' => $data['description'] ?? null,
                    'document_path' => $attachments[0]['path'] ?? null,
                    'document_name' => $attachments[0]['name'] ?? null,
                    'attachments' => $attachments,
                    'status' => $status,
                    'submitted_at' => now(),
                    'submitted_by' => $user->id,
                ]);

                $record->update([
                    'reimbursement_number' => 'RMB/'.str_pad((string) $record->id, 4, '0', STR_PAD_LEFT),
                ]);

                return $record;
            });
        } catch (\Throwable $exception) {
            foreach ($attachments as $attachment) {
                if (! empty($attachment['path'])) {
                    Storage::disk('local')->delete($attachment['path']);
                }
            }

            throw $exception;
        }

        return redirect()
            ->route('payroll.reimbursements.show', $reimbursement)
            ->with('status', 'Reimbursement submitted.');
    }

    public function show(Request $request, PayrollReimbursement $reimbursement): View
    {
        $user = $request->user();
        $reimbursement->loadMissing('employee.workInformation.department', 'employee.workInformation.reportingManager', 'company', 'submittedBy', 'approvedBy', 'refusedBy');

        if (! $this->canViewReimbursement($user, $reimbursement)) {
            abort(403, 'You do not have permission to view this reimbursement.');
        }

        return view('payroll.reimbursement-show', [
            'reimbursement' => $reimbursement,
            'canApprove' => $this->canApproveReimbursement($user, $reimbursement),
            'canMarkPaid' => $this->canManagePayroll($user),
            'isPayrollAdmin' => $this->isPayrollAdmin($user),
        ]);
    }

    public function download(Request $request, PayrollReimbursement $reimbursement): StreamedResponse
    {
        $user = $request->user();
        $reimbursement->loadMissing('employee.workInformation');

        if (! $this->canViewReimbursement($user, $reimbursement)) {
            abort(403, 'You do not have permission to download this attachment.');
        }

        $attachments = $reimbursement->attachments ?? [];
        $attachmentParam = $request->query('attachment');

        if ($attachmentParam !== null && $attachmentParam !== '') {
            if (! ctype_digit((string) $attachmentParam)) {
                abort(404);
            }

            $index = (int) $attachmentParam;
            if (! array_key_exists($index, $attachments)) {
                abort(404);
            }

            $path = $attachments[$index]['path'] ?? null;
            $name = $attachments[$index]['name'] ?? basename((string) $path);
        } else {
            $path = $reimbursement->document_path ?: ($attachments[0]['path'] ?? null);
            $name = $reimbursement->document_name ?: ($attachments[0]['name'] ?? basename((string) $path));
        }

        if (! $path || ! Storage::disk('local')->exists($path)) {
            abort(404);
        }

        return Storage::disk('local')->download($path, $name);
    }

    public function approve(Request $request, PayrollReimbursement $reimbursement): RedirectResponse
    {
        $user = $request->user();
        $reimbursement->loadMissing('employee.workInformation');

        if (! $this->canApproveReimbursement($user, $reimbursement)) {
            abort(403, 'You do not have permission to approve this reimbursement.');
        }

        $invalid = DB::transaction(function () use ($request, $reimbursement, $user): bool {
            $locked = PayrollReimbursement::query()
                ->with('employee.workInformation')
                ->lockForUpdate()
                ->findOrFail($reimbursement->id);

            if (! $this->canApproveReimbursement($user, $locked)) {
                abort(403, 'You do not have permission to approve this reimbursement.');
            }

            if ($locked->status !== 'submitted') {
                return true;
            }

            $locked->update([
                'status' => 'approved',
                'approved_at' => now(),
                'approved_by' => $user->id,
                'approved_ip' => $request->ip(),
            ]);

            app(AuditLogger::class)->log(
                'payroll.reimbursement.approved',
                $locked,
                ['status' => 'submitted'],
                ['status' => 'approved'],
                $request,
            );

            return false;
        });

        if ($invalid) {
            return back()->withErrors(['status' => 'Only submitted reimbursements can be approved.']);
        }

        return back()->with('status', 'Reimbursement approved.');
    }

    public function refuse(Request $request, PayrollReimbursement $reimbursement): RedirectResponse
    {
        $user = $request->user();
        $reimbursement->loadMissing('employee.workInformation');

        if (! $this->canApproveReimbursement($user, $reimbursement)) {
            abort(403, 'You do not have permission to refuse this reimbursement.');
        }

        $data = $request->validate([
            'refusal_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $invalid = DB::transaction(function () use ($request, $reimbursement, $user, $data): bool {
            $locked = PayrollReimbursement::query()
                ->with('employee.workInformation')
                ->lockForUpdate()
                ->findOrFail($reimbursement->id);

            if (! $this->canApproveReimbursement($user, $locked)) {
                abort(403, 'You do not have permission to refuse this reimbursement.');
            }

            if ($locked->status !== 'submitted') {
                return true;
            }

            $locked->update([
                'status' => 'refused',
                'refused_at' => now(),
                'refused_by' => $user->id,
                'refusal_reason' => $data['refusal_reason'] ?? null,
            ]);

            app(AuditLogger::class)->log(
                'payroll.reimbursement.refused',
                $locked,
                ['status' => 'submitted'],
                [
                    'status' => 'refused',
                    'refusal_reason' => $data['refusal_reason'] ?? null,
                ],
                $request,
            );

            return false;
        });

        if ($invalid) {
            return back()->withErrors(['status' => 'Only submitted reimbursements can be refused.']);
        }

        return back()->with('status', 'Reimbursement refused.');
    }

    public function markPaid(Request $request, PayrollReimbursement $reimbursement): RedirectResponse
    {
        $user = $request->user();

        if (! $this->canManagePayroll($user)) {
            abort(403, 'You do not have permission to mark reimbursements as paid.');
        }

        $invalid = DB::transaction(function () use ($request, $reimbursement): bool {
            $locked = PayrollReimbursement::query()
                ->lockForUpdate()
                ->findOrFail($reimbursement->id);

            if ($locked->status !== 'approved') {
                return true;
            }

            $locked->update([
                'status' => 'paid',
                'paid_at' => now(),
            ]);

            app(AuditLogger::class)->log(
                'payroll.reimbursement.paid',
                $locked,
                ['status' => 'approved'],
                ['status' => 'paid'],
                $request,
            );

            return false;
        });

        if ($invalid) {
            return back()->withErrors(['status' => 'Only approved reimbursements can be marked as paid.']);
        }

        return back()->with('status', 'Reimbursement marked as paid.');
    }

    public function destroy(Request $request, PayrollReimbursement $reimbursement): RedirectResponse
    {
        $user = $request->user();
        $isAdmin = $this->canManagePayroll($user);

        if (! $isAdmin) {
            $ownEmployeeId = $user?->employee?->id;
            if ($ownEmployeeId === null || (int) $reimbursement->employee_id !== (int) $ownEmployeeId) {
                abort(403, 'You do not have permission to delete this reimbursement.');
            }
        }

        $error = DB::transaction(function () use ($request, $reimbursement, $isAdmin): ?string {
            $locked = PayrollReimbursement::query()
                ->lockForUpdate()
                ->findOrFail($reimbursement->id);

            $affectedPayslips = collect();

            if (! $isAdmin) {
                if (! in_array($locked->status, ['draft', 'submitted'], true)) {
                    abort(403, 'Only draft or submitted reimbursements can be deleted.');
                }
            } else {
                if ($locked->status === 'paid') {
                    return 'Paid reimbursements cannot be deleted.';
                }

                if ($locked->status === 'approved') {
                    $matchingPayslips = PayrollPayslip::query()
                        ->where('employee_id', $locked->employee_id)
                        ->whereNotNull('calculation_snapshot')
                        ->lockForUpdate()
                        ->get()
                        ->filter(function (PayrollPayslip $slip) use ($locked): bool {
                            $reimbursementIds = array_map(
                                'intval',
                                (array) ($slip->calculation_snapshot['integrated']['reimbursement_ids'] ?? [])
                            );

                            return in_array((int) $locked->id, $reimbursementIds, true);
                        });

                    if ($matchingPayslips->contains(fn (PayrollPayslip $slip): bool => in_array($slip->status, ['approved', 'done'], true))) {
                        return 'Reimbursements included in an approved or finalized payslip cannot be deleted.';
                    }

                    if ($matchingPayslips->contains(fn (PayrollPayslip $slip): bool => ! empty($slip->calculation_snapshot['meta']['manual_override']))) {
                        return 'Reimbursements included in a manually edited payslip cannot be deleted until that payslip is recomputed or deleted.';
                    }

                    $affectedPayslips = $matchingPayslips->filter(
                        fn (PayrollPayslip $slip): bool => in_array($slip->status, ['draft', 'computed'], true)
                    );
                }
            }

            $oldValues = [
                'reimbursement_number' => $locked->reimbursement_number,
                'employee_id' => $locked->employee_id,
                'status' => $locked->status,
                'amount' => (float) $locked->amount,
            ];

            $locked->delete();

            if ($affectedPayslips->isNotEmpty()) {
                $snapshots = app(PayslipSnapshotService::class);
                foreach ($affectedPayslips as $affectedPayslip) {
                    $snapshots->persist($affectedPayslip);
                }
            }

            app(AuditLogger::class)->log(
                'payroll.reimbursement.deleted',
                $locked,
                $oldValues,
                null,
                $request,
            );

            return null;
        });

        if ($error !== null) {
            return back()->withErrors(['status' => $error]);
        }

        return redirect()->route('payroll.reimbursements.index')->with('status', 'Reimbursement deleted.');
    }

    private function isPayrollAdmin(?User $user): bool
    {
        return $user !== null && $user->isSuperAdmin();
    }

    private function canManagePayroll(?User $user): bool
    {
        return $user !== null && $user->isSuperAdmin();
    }

    private function canViewReimbursement(?User $user, PayrollReimbursement $reimbursement): bool
    {
        if ($this->isPayrollAdmin($user)) {
            return true;
        }

        return $user?->employee !== null && (int) $reimbursement->employee_id === (int) $user->employee->id;
    }

    private function canApproveReimbursement(?User $user, PayrollReimbursement $reimbursement): bool
    {
        return $user !== null && $user->isSuperAdmin();
    }
}
