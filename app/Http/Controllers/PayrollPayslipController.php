<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\PayrollDeduction;
use App\Models\PayrollPayslip;
use App\Models\PayrollPayslipBatch;
use App\Services\AuditLogger;
use App\Services\Payroll\PayslipSettlementService;
use App\Services\Payroll\PayslipSnapshotService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PayrollPayslipController extends Controller
{
    public function index(Request $request): View
    {
        $filters = [
            'search' => $request->string('search')->trim()->toString(),
            'status' => $request->string('status')->trim()->toString(),
            'employee_id' => $request->integer('employee_id') ?: null,
            'payroll_payslip_batch_id' => $request->integer('payroll_payslip_batch_id') ?: null,
            'date_from' => $request->string('date_from')->trim()->toString(),
            'date_to' => $request->string('date_to')->trim()->toString(),
        ];

        $query = PayrollPayslip::query()
            ->with(['employee.workInformation.department', 'batch'])
            ->when($filters['search'] !== '', function ($q) use ($filters): void {
                $term = '%'.$filters['search'].'%';
                $q->where(function ($sub) use ($term): void {
                    $sub->where('reference', 'like', $term)
                        ->orWhere('name', 'like', $term)
                        ->orWhereHas('employee', function ($emp) use ($term): void {
                            $emp->where('first_name', 'like', $term)
                                ->orWhere('last_name', 'like', $term)
                                ->orWhere('badge_id', 'like', $term);
                        });
                });
            })
            ->when(in_array($filters['status'], ['draft', 'computed', 'approved', 'done'], true), function ($q) use ($filters): void {
                $q->where('status', $filters['status']);
            })
            ->when($filters['employee_id'] !== null, function ($q) use ($filters): void {
                $q->where('employee_id', $filters['employee_id']);
            })
            ->when($filters['payroll_payslip_batch_id'] !== null, function ($q) use ($filters): void {
                $q->where('payroll_payslip_batch_id', $filters['payroll_payslip_batch_id']);
            })
            ->when($filters['date_from'] !== '', function ($q) use ($filters): void {
                $q->whereDate('date_from', '>=', $filters['date_from']);
            })
            ->when($filters['date_to'] !== '', function ($q) use ($filters): void {
                $q->whereDate('date_to', '<=', $filters['date_to']);
            });

        $aggregate = (clone $query)
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw('COALESCE(SUM(gross_earnings), 0) as total_gross')
            ->selectRaw('COALESCE(SUM(total_deductions), 0) as total_deductions')
            ->selectRaw('COALESCE(SUM(net_pay), 0) as total_net')
            ->first();

        $totals = [
            'count' => (int) ($aggregate?->total_count ?? 0),
            'gross_earnings' => round((float) ($aggregate?->total_gross ?? 0), 2),
            'total_deductions' => round((float) ($aggregate?->total_deductions ?? 0), 2),
            'net_pay' => round((float) ($aggregate?->total_net ?? 0), 2),
        ];

        $payslips = (clone $query)
            ->latest('date_to')
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return view('payroll.payslips-index', [
            'payslips' => $payslips,
            'employees' => Employee::orderBy('first_name')->orderBy('last_name')->get(),
            'batches' => PayrollPayslipBatch::orderByDesc('date_from')->orderByDesc('id')->get(),
            'totals' => $totals,
            'filters' => $filters,
            'statuses' => ['draft', 'computed', 'approved', 'done'],
        ]);
    }

    public function create(Request $request): View
    {
        $user = $request->user();
        abort_unless($user && ($user->isSuperAdmin() || $user->hasModulePermission('payroll.manage')), 403);

        return view('payroll.payslip-form', [
            'mode' => 'create',
            'payslip' => new PayrollPayslip,
            'employees' => Employee::with('workInformation.department')->orderBy('first_name')->orderBy('last_name')->get(),
            'batches' => PayrollPayslipBatch::whereIn('state', ['draft', 'computed'])->orderByDesc('date_from')->orderByDesc('id')->get(),
            'snapshot' => [],
        ]);
    }

    public function store(Request $request, PayslipSnapshotService $snapshots, AuditLogger $auditLogger): RedirectResponse
    {
        $rawReference = $request->input('reference');
        if (is_string($rawReference)) {
            $trimmedReference = trim($rawReference);
            $request->merge(['reference' => $trimmedReference === '' ? null : $trimmedReference]);
        }

        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'payroll_payslip_batch_id' => ['nullable', 'integer', 'exists:payroll_payslip_batches,id'],
            'reference' => ['nullable', 'string', 'max:60', 'unique:payroll_payslips,reference'],
            'name' => ['nullable', 'string', 'max:180'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'action' => ['nullable', 'in:draft,compute,compute_edit'],
        ]);

        $dateFrom = Carbon::parse($validated['date_from'])->toDateString();
        $dateTo = Carbon::parse($validated['date_to'])->toDateString();

        $payslip = DB::transaction(function () use ($request, $validated, $dateFrom, $dateTo, $snapshots, $auditLogger): PayrollPayslip {
            $employee = Employee::query()->lockForUpdate()->findOrFail($validated['employee_id']);

            $batchId = $validated['payroll_payslip_batch_id'] ?? null;
            if ($batchId !== null) {
                $batch = PayrollPayslipBatch::query()->lockForUpdate()->findOrFail($batchId);

                if (! in_array($batch->state, ['draft', 'computed'], true)) {
                    throw ValidationException::withMessages([
                        'payroll_payslip_batch_id' => 'Payslips can only be attached to draft or computed batches.',
                    ]);
                }

                if ($batch->date_from && $dateFrom < $batch->date_from->toDateString()) {
                    throw ValidationException::withMessages([
                        'date_from' => 'Payslip period must fall within the selected batch period.',
                    ]);
                }

                if ($batch->date_to && $dateTo > $batch->date_to->toDateString()) {
                    throw ValidationException::withMessages([
                        'date_to' => 'Payslip period must fall within the selected batch period.',
                    ]);
                }

                $existsInBatch = PayrollPayslip::query()
                    ->where('payroll_payslip_batch_id', $batch->id)
                    ->where('employee_id', $employee->id)
                    ->lockForUpdate()
                    ->exists();

                if ($existsInBatch) {
                    throw ValidationException::withMessages([
                        'employee_id' => 'A payslip for this employee already exists in the selected batch.',
                    ]);
                }
            }

            $duplicatePeriod = PayrollPayslip::query()
                ->where('employee_id', $employee->id)
                ->whereDate('date_from', $dateFrom)
                ->whereDate('date_to', $dateTo)
                ->lockForUpdate()
                ->exists();

            if ($duplicatePeriod) {
                throw ValidationException::withMessages([
                    'date_from' => 'A payslip already exists for this employee and exact period.',
                ]);
            }

            $reference = $validated['reference'] ?? null;
            if ($reference === null) {
                $reference = $snapshots->generateUniqueReference();
            } else {
                $referenceTaken = PayrollPayslip::query()
                    ->where('reference', $reference)
                    ->lockForUpdate()
                    ->exists();

                if ($referenceTaken) {
                    throw ValidationException::withMessages([
                        'reference' => 'The reference has already been taken.',
                    ]);
                }
            }

            $name = isset($validated['name']) && trim((string) $validated['name']) !== ''
                ? trim((string) $validated['name'])
                : 'Salary Slip of '.$employee->full_name.' for '.Carbon::parse($dateFrom)->format('F-Y');

            $payslip = PayrollPayslip::create([
                'payroll_payslip_batch_id' => $batchId,
                'employee_id' => $employee->id,
                'reference' => $reference,
                'name' => $name,
                'notes' => $validated['notes'] ?? null,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'status' => 'draft',
            ]);

            if (in_array($validated['action'] ?? 'draft', ['compute', 'compute_edit'], true)) {
                $snapshots->persist($payslip);
                $payslip->forceFill(['status' => 'computed'])->save();
            }

            $auditLogger->log(
                'payroll.payslip.created',
                $payslip,
                null,
                $this->auditSummary($payslip),
                $request,
            );

            return $payslip;
        });

        if (($validated['action'] ?? 'draft') === 'compute_edit') {
            return redirect()->route('payroll.payslips.edit', $payslip)->with('status', 'Payslip created. You can now edit every field.');
        }

        return redirect()->route('payroll.payslips.show', $payslip)->with('status', 'Payslip created.');
    }

    public function show(PayrollPayslip $payslip, PayslipSnapshotService $snapshots): View
    {
        $payslip->load([
            'employee.workInformation.department',
            'employee.workInformation.jobPosition',
            'employee.workInformation.company',
            'employee.bankDetail',
            'batch',
        ]);

        $snapshot = $payslip->calculation_snapshot ?: $snapshots->build($payslip);

        return view('payroll.payslip-show', [
            'payslip' => $payslip,
            'snapshot' => $snapshot,
        ]);
    }

    public function edit(Request $request, PayrollPayslip $payslip, PayslipSnapshotService $snapshots): View|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && ($user->isSuperAdmin() || $user->hasModulePermission('payroll.manage')), 403);

        $payslip->load([
            'employee.workInformation.department',
            'employee.workInformation.jobPosition',
            'employee.workInformation.company',
            'employee.bankDetail',
            'batch',
        ]);

        if ($this->isLockedForEdit($payslip)) {
            return redirect()->route('payroll.payslips.show', $payslip)->withErrors([
                'payslip' => 'Approved or finalized payslips cannot be edited.',
            ]);
        }

        $snapshot = $payslip->calculation_snapshot ?: $snapshots->build($payslip);

        return view('payroll.payslip-form', [
            'mode' => 'edit',
            'payslip' => $payslip,
            'employees' => Employee::with('workInformation.department')->orderBy('first_name')->orderBy('last_name')->get(),
            'batches' => PayrollPayslipBatch::query()
                ->whereIn('state', ['draft', 'computed'])
                ->when($payslip->payroll_payslip_batch_id, fn ($q) => $q->orWhere('id', $payslip->payroll_payslip_batch_id))
                ->orderByDesc('date_from')
                ->orderByDesc('id')
                ->get(),
            'snapshot' => $snapshot,
        ]);
    }

    public function update(Request $request, PayrollPayslip $payslip, PayslipSnapshotService $snapshots, AuditLogger $auditLogger): RedirectResponse
    {
        $rawReference = $request->input('reference');
        if (is_string($rawReference)) {
            $request->merge(['reference' => trim($rawReference)]);
        }

        foreach (['earnings', 'deductions', 'employer_contributions', 'ytd_earnings', 'ytd_deductions'] as $componentKey) {
            if ($request->has($componentKey) && is_array($request->input($componentKey))) {
                $filtered = array_values(array_filter(
                    $request->input($componentKey),
                    function ($row): bool {
                        if (! is_array($row)) {
                            return false;
                        }

                        $name = trim((string) ($row['name'] ?? ''));
                        $amount = $row['amount'] ?? null;
                        $amountBlank = $amount === null || (is_string($amount) && trim($amount) === '');

                        return ! ($name === '' && $amountBlank);
                    }
                ));

                $request->merge([$componentKey => $filtered]);
            }
        }

        if ($request->has('miscellaneous') && is_array($request->input('miscellaneous'))) {
            $filteredMisc = array_values(array_filter(
                $request->input('miscellaneous'),
                function ($row): bool {
                    if (! is_array($row)) {
                        return false;
                    }

                    $label = trim((string) ($row['label'] ?? ''));
                    $amount = $row['amount'] ?? null;
                    $amountBlank = $amount === null || (is_string($amount) && trim($amount) === '');

                    return ! ($label === '' && $amountBlank);
                }
            ));

            $request->merge(['miscellaneous' => $filteredMisc]);
        }

        if ($request->has('leave_rows') && is_array($request->input('leave_rows'))) {
            $filteredLeaves = array_values(array_filter(
                $request->input('leave_rows'),
                function ($row): bool {
                    if (! is_array($row)) {
                        return false;
                    }

                    if (trim((string) ($row['type'] ?? '')) !== '') {
                        return true;
                    }

                    foreach (['eligible', 'carried_forward', 'availed', 'previous_used', 'total_availed', 'closing_balance'] as $field) {
                        $value = $row[$field] ?? null;
                        if ($value !== null && (! is_string($value) || trim($value) !== '')) {
                            return true;
                        }
                    }

                    return false;
                }
            ));

            $request->merge(['leave_rows' => $filteredLeaves]);
        }

        $validated = $request->validate([
            'employee_id' => ['sometimes', 'required', 'integer', 'exists:employees,id'],
            'payroll_payslip_batch_id' => ['nullable', 'integer', 'exists:payroll_payslip_batches,id'],
            'batch_submitted' => ['nullable', 'boolean'],
            'reference' => ['required', 'string', 'max:60', Rule::unique('payroll_payslips', 'reference')->ignore($payslip->id)],
            'name' => ['required', 'string', 'max:180'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'action' => ['nullable', 'in:save,recompute'],
            'recompute_from_rules' => ['nullable', 'boolean'],
            'components_submitted' => ['nullable', 'boolean'],

            'company' => ['nullable', 'array'],
            'company.name' => ['nullable', 'string', 'max:180'],
            'company.address' => ['nullable', 'string', 'max:500'],
            'company.logo_text' => ['nullable', 'string', 'max:20'],
            'company.use_text_logo' => ['nullable', 'boolean'],

            'currency' => ['nullable', 'array'],
            'currency.code' => ['nullable', 'string', 'max:10'],
            'currency.symbol' => ['nullable', 'string', 'max:10'],

            'period' => ['nullable', 'array'],
            'period.title' => ['nullable', 'string', 'max:180'],
            'period.from' => ['nullable', 'string', 'max:40'],
            'period.to' => ['nullable', 'string', 'max:40'],
            'period.fy_heading' => ['nullable', 'string', 'max:180'],

            'footer' => ['nullable', 'string', 'max:500'],

            'employee_details_manual' => ['nullable', 'boolean'],
            'employee_details' => ['nullable', 'array'],
            'employee_details.left' => ['nullable', 'array'],
            'employee_details.left.*' => ['nullable', 'string', 'max:255'],
            'employee_details.right' => ['nullable', 'array'],
            'employee_details.right.*' => ['nullable', 'string', 'max:255'],

            'earnings' => ['nullable', 'array'],
            'earnings.*.name' => ['required_with:earnings.*.amount', 'string', 'max:120'],
            'earnings.*.amount' => ['required_with:earnings.*.name', 'numeric', 'min:0'],
            'deductions' => ['nullable', 'array'],
            'deductions.*.name' => ['required_with:deductions.*.amount', 'string', 'max:120'],
            'deductions.*.amount' => ['required_with:deductions.*.name', 'numeric', 'min:0'],
            'employer_contributions' => ['nullable', 'array'],
            'employer_contributions.*.name' => ['required_with:employer_contributions.*.amount', 'string', 'max:120'],
            'employer_contributions.*.amount' => ['required_with:employer_contributions.*.name', 'numeric', 'min:0'],

            'attendance' => ['nullable', 'array'],
            'attendance.*' => ['nullable', 'numeric', 'min:0'],

            'leave_rows_submitted' => ['nullable', 'boolean'],
            'leave_rows' => ['nullable', 'array'],
            'leave_rows.*.type' => ['required_with:leave_rows.*.eligible,leave_rows.*.carried_forward,leave_rows.*.availed,leave_rows.*.previous_used,leave_rows.*.total_availed,leave_rows.*.closing_balance', 'string', 'max:60'],
            'leave_rows.*.eligible' => ['nullable', 'numeric', 'min:0'],
            'leave_rows.*.carried_forward' => ['nullable', 'numeric', 'min:0'],
            'leave_rows.*.availed' => ['nullable', 'numeric', 'min:0'],
            'leave_rows.*.previous_used' => ['nullable', 'numeric', 'min:0'],
            'leave_rows.*.total_availed' => ['nullable', 'numeric', 'min:0'],
            'leave_rows.*.closing_balance' => ['nullable', 'numeric', 'min:0'],

            'totals' => ['nullable', 'array'],
            'totals.gross_earnings' => ['nullable', 'numeric'],
            'totals.total_deductions' => ['nullable', 'numeric'],
            'totals.net_pay' => ['nullable', 'numeric'],
            'totals.net_pay_words' => ['nullable', 'string', 'max:255'],
            'totals.employer_contribution' => ['nullable', 'numeric'],
            'totals.total_ctc' => ['nullable', 'numeric'],
            'totals.total_ctc_words' => ['nullable', 'string', 'max:255'],
            'totals_manual' => ['nullable', 'array'],
            'totals_manual.*' => ['nullable', 'boolean'],
            'totals_baseline' => ['nullable', 'array'],
            'totals_baseline.*' => ['nullable', 'string', 'max:255'],

            'miscellaneous_submitted' => ['nullable', 'boolean'],
            'miscellaneous_manual' => ['nullable', 'boolean'],
            'miscellaneous' => ['nullable', 'array'],
            'miscellaneous.*.label' => ['required_with:miscellaneous.*.amount', 'string', 'max:120'],
            'miscellaneous.*.amount' => ['required_with:miscellaneous.*.label', 'numeric'],

            'ytd_submitted' => ['nullable', 'boolean'],
            'ytd_manual' => ['nullable', 'boolean'],
            'ytd_earnings' => ['nullable', 'array'],
            'ytd_earnings.*.name' => ['required_with:ytd_earnings.*.amount', 'string', 'max:120'],
            'ytd_earnings.*.amount' => ['required_with:ytd_earnings.*.name', 'numeric', 'min:0'],
            'ytd_deductions' => ['nullable', 'array'],
            'ytd_deductions.*.name' => ['required_with:ytd_deductions.*.amount', 'string', 'max:120'],
            'ytd_deductions.*.amount' => ['required_with:ytd_deductions.*.name', 'numeric', 'min:0'],
            'ytd_totals' => ['nullable', 'array'],
            'ytd_totals.gross_earnings' => ['nullable', 'numeric'],
            'ytd_totals.gross_deductions' => ['nullable', 'numeric'],
            'ytd_totals.net_pay' => ['nullable', 'numeric'],
            'ytd_totals.net_pay_words' => ['nullable', 'string', 'max:255'],
            'ytd_totals_manual' => ['nullable', 'array'],
            'ytd_totals_manual.*' => ['nullable', 'boolean'],
            'ytd_totals_baseline' => ['nullable', 'array'],
            'ytd_totals_baseline.*' => ['nullable', 'string', 'max:255'],
        ]);

        $newDateFrom = Carbon::parse($validated['date_from'])->toDateString();
        $newDateTo = Carbon::parse($validated['date_to'])->toDateString();

        $blocked = DB::transaction(function () use ($request, $payslip, $validated, $newDateFrom, $newDateTo, $snapshots, $auditLogger): bool {
            $lockedPayslip = PayrollPayslip::query()
                ->with(['batch', 'employee'])
                ->lockForUpdate()
                ->findOrFail($payslip->id);

            if ($this->isLockedForEdit($lockedPayslip)) {
                return true;
            }

            $targetEmployeeId = array_key_exists('employee_id', $validated)
                ? (int) $validated['employee_id']
                : $lockedPayslip->employee_id;

            $batchSubmitted = $request->boolean('batch_submitted') || array_key_exists('payroll_payslip_batch_id', $validated);
            $targetBatchId = $batchSubmitted
                ? ($validated['payroll_payslip_batch_id'] ?? null)
                : $lockedPayslip->payroll_payslip_batch_id;

            $targetBatch = null;
            if ($targetBatchId !== null) {
                $targetBatch = PayrollPayslipBatch::query()->lockForUpdate()->findOrFail($targetBatchId);

                if (! in_array($targetBatch->state, ['draft', 'computed'], true)) {
                    throw ValidationException::withMessages([
                        'payroll_payslip_batch_id' => 'Payslips can only be attached to draft or computed batches.',
                    ]);
                }

                if ($targetBatch->date_from && $newDateFrom < $targetBatch->date_from->toDateString()) {
                    throw ValidationException::withMessages([
                        'date_from' => 'Payslip period must remain within the batch period.',
                    ]);
                }

                if ($targetBatch->date_to && $newDateTo > $targetBatch->date_to->toDateString()) {
                    throw ValidationException::withMessages([
                        'date_to' => 'Payslip period must remain within the batch period.',
                    ]);
                }

                $existsInBatch = PayrollPayslip::query()
                    ->where('payroll_payslip_batch_id', $targetBatch->id)
                    ->where('employee_id', $targetEmployeeId)
                    ->where('id', '!=', $lockedPayslip->id)
                    ->lockForUpdate()
                    ->exists();

                if ($existsInBatch) {
                    throw ValidationException::withMessages([
                        'employee_id' => 'A payslip for this employee already exists in the selected batch.',
                    ]);
                }
            }

            $duplicatePeriod = PayrollPayslip::query()
                ->where('employee_id', $targetEmployeeId)
                ->where('id', '!=', $lockedPayslip->id)
                ->whereDate('date_from', $newDateFrom)
                ->whereDate('date_to', $newDateTo)
                ->lockForUpdate()
                ->exists();

            if ($duplicatePeriod) {
                throw ValidationException::withMessages([
                    'date_from' => 'Another payslip already exists for this employee and exact period.',
                ]);
            }

            $oldValues = $this->auditSummary($lockedPayslip);
            $oldDateFrom = $lockedPayslip->date_from?->toDateString();
            $oldDateTo = $lockedPayslip->date_to?->toDateString();
            $datesChanged = $oldDateFrom !== $newDateFrom || $oldDateTo !== $newDateTo;
            $employeeChanged = $targetEmployeeId !== $lockedPayslip->employee_id;

            if ($employeeChanged) {
                PayrollDeduction::query()
                    ->where('payroll_payslip_id', $lockedPayslip->id)
                    ->where('status', 'pending')
                    ->update(['payroll_payslip_id' => null]);
            }

            $lockedPayslip->forceFill([
                'employee_id' => $targetEmployeeId,
                'payroll_payslip_batch_id' => $targetBatchId,
                'reference' => $validated['reference'],
                'name' => trim($validated['name']),
                'date_from' => $newDateFrom,
                'date_to' => $newDateTo,
                'notes' => $validated['notes'] ?? null,
            ])->save();

            $lockedPayslip->load(['batch', 'employee.workInformation.jobPosition', 'employee.workInformation.company', 'employee.bankDetail']);

            $shouldRecompute = ($validated['action'] ?? null) === 'recompute' || $request->boolean('recompute_from_rules');

            if ($shouldRecompute) {
                PayrollDeduction::query()
                    ->where('payroll_payslip_id', $lockedPayslip->id)
                    ->where('status', 'pending')
                    ->update(['payroll_payslip_id' => null]);

                $snapshots->persist($lockedPayslip);
                $lockedPayslip->forceFill(['status' => 'computed'])->save();
            } else {
                $snapshots->applyManualEdits($lockedPayslip, $validated, $datesChanged, $employeeChanged);
            }

            $lockedPayslip->refresh();

            $auditLogger->log(
                'payroll.payslip.updated',
                $lockedPayslip,
                $oldValues,
                $this->auditSummary($lockedPayslip),
                $request,
            );

            return false;
        });

        if ($blocked) {
            return back()->withErrors([
                'payslip' => 'Approved or finalized payslips cannot be edited.',
            ]);
        }

        return redirect()->route('payroll.payslips.show', $payslip)->with('status', 'Payslip updated.');
    }

    public function destroy(Request $request, PayrollPayslip $payslip, AuditLogger $auditLogger): RedirectResponse
    {
        $this->deletePayslipsTransaction([$payslip->id], 'payslip', $request, $auditLogger);

        return redirect()->route('payroll.payslips.index')->with('status', 'Payslip deleted.');
    }

    public function bulkDelete(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $validated = $request->validate([
            'payslip_ids' => ['required', 'array', 'min:1'],
            'payslip_ids.*' => ['integer', 'exists:payroll_payslips,id'],
        ]);

        $this->deletePayslipsTransaction($validated['payslip_ids'], 'payslip_ids', $request, $auditLogger);

        return back()->with('status', 'Selected payslips deleted.');
    }

    public function compute(Request $request, PayrollPayslip $payslip, PayslipSnapshotService $snapshots, AuditLogger $auditLogger): RedirectResponse
    {
        $blocked = DB::transaction(function () use ($request, $payslip, $snapshots, $auditLogger): bool {
            $lockedPayslip = PayrollPayslip::query()
                ->with('batch')
                ->lockForUpdate()
                ->findOrFail($payslip->id);

            if ($this->isLockedForEdit($lockedPayslip)) {
                return true;
            }

            $oldStatus = $lockedPayslip->status;
            $snapshots->persist($lockedPayslip);
            $lockedPayslip->forceFill(['status' => 'computed'])->save();

            $auditLogger->log(
                'payroll.payslip.computed',
                $lockedPayslip,
                ['status' => $oldStatus],
                ['status' => 'computed', 'net_pay' => (float) $lockedPayslip->net_pay],
                $request,
            );

            return false;
        });

        if ($blocked) {
            return back()->withErrors([
                'payslip' => 'Approved or finalized payslips cannot be recomputed.',
            ]);
        }

        return back()->with('status', 'Payslip computed.');
    }

    public function approve(Request $request, PayrollPayslip $payslip, AuditLogger $auditLogger): RedirectResponse
    {
        $invalid = DB::transaction(function () use ($request, $payslip, $auditLogger): bool {
            $lockedPayslip = PayrollPayslip::query()
                ->lockForUpdate()
                ->findOrFail($payslip->id);

            if ($lockedPayslip->status !== 'computed') {
                return true;
            }

            $lockedPayslip->forceFill(['status' => 'approved'])->save();

            PayrollDeduction::query()
                ->where('payroll_payslip_id', $lockedPayslip->id)
                ->where('status', 'pending')
                ->update(['status' => 'applied']);

            $auditLogger->log(
                'payroll.payslip.approved',
                $lockedPayslip,
                ['status' => 'computed'],
                ['status' => 'approved'],
                $request,
            );

            return false;
        });

        if ($invalid) {
            return back()->withErrors([
                'payslip' => 'Compute payslip before approval.',
            ]);
        }

        return back()->with('status', 'Payslip approved.');
    }

    public function close(Request $request, PayrollPayslip $payslip, PayslipSettlementService $settlement, AuditLogger $auditLogger): RedirectResponse
    {
        $invalid = DB::transaction(function () use ($request, $payslip, $settlement, $auditLogger): bool {
            $lockedPayslip = PayrollPayslip::query()
                ->with('batch')
                ->lockForUpdate()
                ->findOrFail($payslip->id);

            if ($lockedPayslip->status !== 'approved') {
                return true;
            }

            $settlement->settlePayslip($lockedPayslip, $request->user(), $request);

            $lockedPayslip->forceFill(['status' => 'done'])->save();

            $auditLogger->log(
                'payroll.payslip.closed',
                $lockedPayslip,
                ['status' => 'approved'],
                ['status' => 'done'],
                $request,
            );

            return false;
        });

        if ($invalid) {
            return back()->withErrors([
                'payslip' => 'Only approved payslip can be finalized.',
            ]);
        }

        return back()->with('status', 'Payslip finalized.');
    }

    /**
     * @param  array<int, int|string>  $ids
     */
    private function deletePayslipsTransaction(array $ids, string $errorKey, Request $request, AuditLogger $auditLogger): void
    {
        DB::transaction(function () use ($ids, $errorKey, $request, $auditLogger): void {
            $payslips = PayrollPayslip::query()
                ->with('batch')
                ->whereIn('id', $ids)
                ->lockForUpdate()
                ->get();

            $payslipIds = $payslips->pluck('id')->all();

            $appliedPayslipIds = $payslipIds !== []
                ? PayrollDeduction::query()
                    ->whereIn('payroll_payslip_id', $payslipIds)
                    ->where('status', 'applied')
                    ->lockForUpdate()
                    ->pluck('payroll_payslip_id')
                    ->unique()
                    ->flip()
                : collect();

            $blocked = $payslips->filter(function (PayrollPayslip $payslip) use ($appliedPayslipIds): bool {
                if (! in_array($payslip->status, ['draft', 'computed'], true)) {
                    return true;
                }

                if ($payslip->batch && in_array($payslip->batch->state, ['approved', 'closed'], true)) {
                    return true;
                }

                return $appliedPayslipIds->has($payslip->id);
            });

            if ($blocked->isNotEmpty()) {
                throw ValidationException::withMessages([
                    $errorKey => 'Only draft or computed payslips outside approved or closed batches and without applied deductions can be deleted.',
                ]);
            }

            foreach ($payslips as $payslip) {
                PayrollDeduction::query()
                    ->where('payroll_payslip_id', $payslip->id)
                    ->where('status', 'pending')
                    ->update(['payroll_payslip_id' => null]);

                $oldSummary = [
                    'reference' => $payslip->reference,
                    'employee_id' => $payslip->employee_id,
                    'payroll_payslip_batch_id' => $payslip->payroll_payslip_batch_id,
                    'status' => $payslip->status,
                    'net_pay' => (float) $payslip->net_pay,
                ];

                $payslip->delete();

                $auditLogger->log(
                    'payroll.payslip.deleted',
                    $payslip,
                    $oldSummary,
                    null,
                    $request,
                );
            }
        });
    }

    private function isLockedForEdit(PayrollPayslip $payslip): bool
    {
        if (! in_array($payslip->status, ['draft', 'computed'], true)) {
            return true;
        }

        return $payslip->batch !== null && in_array($payslip->batch->state, ['approved', 'closed'], true);
    }

    /**
     * @return array<string, mixed>
     */
    private function auditSummary(PayrollPayslip $payslip): array
    {
        return [
            'employee_id' => $payslip->employee_id,
            'payroll_payslip_batch_id' => $payslip->payroll_payslip_batch_id,
            'reference' => $payslip->reference,
            'name' => $payslip->name,
            'date_from' => $payslip->date_from?->toDateString(),
            'date_to' => $payslip->date_to?->toDateString(),
            'status' => $payslip->status,
            'gross_earnings' => (float) $payslip->gross_earnings,
            'total_deductions' => (float) $payslip->total_deductions,
            'net_pay' => (float) $payslip->net_pay,
            'total_ctc' => (float) $payslip->total_ctc,
            'notes' => $payslip->notes,
        ];
    }
}
