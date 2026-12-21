<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\PayrollContract;
use App\Models\PayrollContributionRegister;
use App\Models\PayrollDeduction;
use App\Models\PayrollPayslip;
use App\Models\PayrollPayslipBatch;
use App\Models\PayrollSalaryRule;
use App\Models\PayrollSalaryStructure;
use App\Models\PayrollSalaryStructureRule;
use App\Models\PayrollSetting;
use App\Services\AuditLogger;
use App\Services\Payroll\PayslipSettlementService;
use App\Services\Payroll\PayslipSnapshotService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class PayrollController extends Controller
{
    public function createContract(): View
    {
        return view('payroll.contract-form', [
            'employees' => Employee::with('workInformation.department', 'workInformation.jobPosition')->orderBy('first_name')->get(),
            'salaryStructures' => PayrollSalaryStructure::orderBy('name')->get(),
        ]);
    }

    public function storeContract(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'exists:employees,id'],
            'contract_name' => ['required', 'string', 'max:180'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'notice_period_days' => ['nullable', 'integer', 'min:0'],
            'employee_category' => ['nullable', 'string', 'max:80'],
            'salary_structure' => ['nullable', 'string', 'max:180'],
            'salary_structure_type' => ['nullable', 'string', 'max:80'],
            'basic_salary' => ['nullable', 'numeric', 'min:0'],
            'working_schedule' => ['nullable', 'string', 'max:180'],
            'hr_responsible' => ['nullable', 'string', 'max:120'],
            'state' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string'],
        ]);

        $employee = Employee::with('workInformation')->findOrFail($data['employee_id']);
        $contract = PayrollContract::create($data + [
            'department_id' => $employee->workInformation?->department_id,
            'job_position_id' => $employee->workInformation?->job_position_id,
        ]);

        app(AuditLogger::class)->log(
            'payroll.contract.created',
            $contract,
            null,
            $contract->toArray(),
            $request,
        );

        return redirect()->route('payroll.contracts.show', $contract)->with('status', 'Payroll contract created.');
    }

    public function contracts(): View
    {
        return view('payroll.contracts-index', [
            'contracts' => PayrollContract::with('employee', 'department', 'jobPosition')->latest()->paginate(20),
        ]);
    }

    public function structures(): View
    {
        return view('payroll.structures-index', [
            'structures' => PayrollSalaryStructure::withCount(['structureRules as active_rules_count' => fn ($query) => $query->where('active', true)])
                ->orderBy('name')
                ->paginate(20),
        ]);
    }

    public function createStructure(): View
    {
        return view('payroll.structure-form', [
            'structure' => null,
            'rules' => PayrollSalaryRule::where('active', true)->orderBy('sequence')->get(),
            'selectedRules' => collect(),
        ]);
    }

    public function storeStructure(Request $request): RedirectResponse
    {
        $structureData = $this->validateStructure($request);
        $rulesData = $this->validateStructureRules($request);

        DB::transaction(function () use ($request, $structureData, $rulesData): void {
            $structure = PayrollSalaryStructure::create($structureData);
            $this->syncStructureRules($request, $structure, $rulesData);

            app(AuditLogger::class)->log(
                'payroll.structure.created',
                $structure,
                null,
                $structure->fresh()->toArray(),
                $request,
            );
        });

        return redirect()->route('payroll.structures.index')->with('status', 'Salary structure created.');
    }

    public function editStructure(PayrollSalaryStructure $structure): View
    {
        $structure->load('structureRules.rule');

        return view('payroll.structure-form', [
            'structure' => $structure,
            'rules' => PayrollSalaryRule::where('active', true)->orderBy('sequence')->get(),
            'selectedRules' => $structure->structureRules->keyBy('payroll_salary_rule_id'),
        ]);
    }

    public function updateStructure(Request $request, PayrollSalaryStructure $structure): RedirectResponse
    {
        $structureData = $this->validateStructure($request, $structure);
        $rulesData = $this->validateStructureRules($request);

        DB::transaction(function () use ($request, $structure, $structureData, $rulesData): void {
            $oldValues = $structure->toArray();
            $structure->update($structureData);
            $this->syncStructureRules($request, $structure, $rulesData);

            app(AuditLogger::class)->log(
                'payroll.structure.updated',
                $structure,
                $oldValues,
                $structure->fresh()->toArray(),
                $request,
            );
        });

        return redirect()->route('payroll.structures.index')->with('status', 'Salary structure updated.');
    }

    public function rule(PayrollSalaryRule $rule): View
    {
        return view('payroll.rule-show', ['rule' => $rule]);
    }

    public function rules(): View
    {
        return view('payroll.rules-index', [
            'rules' => PayrollSalaryRule::latest()->paginate(20),
        ]);
    }

    public function createRule(): View
    {
        return view('payroll.rule-form', [
            'rule' => null,
            'registers' => PayrollContributionRegister::orderBy('name')->get(),
        ]);
    }

    public function storeRule(Request $request): RedirectResponse
    {
        $rule = PayrollSalaryRule::create($this->validateRule($request));

        app(AuditLogger::class)->log(
            'payroll.rule.created',
            $rule,
            null,
            $rule->toArray(),
            $request,
        );

        return redirect()->route('payroll.rules.index')->with('status', 'Salary rule created.');
    }

    public function editRule(PayrollSalaryRule $rule): View
    {
        return view('payroll.rule-form', [
            'rule' => $rule,
            'registers' => PayrollContributionRegister::orderBy('name')->get(),
        ]);
    }

    public function updateRule(Request $request, PayrollSalaryRule $rule): RedirectResponse
    {
        $oldValues = $rule->toArray();
        $rule->update($this->validateRule($request, $rule));

        app(AuditLogger::class)->log(
            'payroll.rule.updated',
            $rule,
            $oldValues,
            $rule->fresh()->toArray(),
            $request,
        );

        return redirect()->route('payroll.rules.show', $rule)->with('status', 'Salary rule updated.');
    }

    public function batch(PayrollPayslipBatch $batch): View
    {
        return view('payroll.batch-show', ['batch' => $batch->load('payslips.employee')]);
    }

    public function batches(): View
    {
        return view('payroll.batches-index', [
            'batches' => PayrollPayslipBatch::withCount('payslips')
                ->withExists(['payslips as has_locked_payslips' => fn ($q) => $q->whereIn('status', ['approved', 'done'])])
                ->latest()
                ->paginate(20),
        ]);
    }

    public function createBatch(): View
    {
        return view('payroll.batch-form', [
            'mode' => 'create',
            'batch' => new PayrollPayslipBatch,
        ]);
    }

    public function storeBatch(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:180'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'credit_note' => ['nullable'],
        ]);

        $batch = PayrollPayslipBatch::create([...$data, 'credit_note' => $request->boolean('credit_note'), 'state' => 'draft']);

        return redirect()->route('payroll.batches.show', $batch)->with('status', 'Payslip batch created.');
    }

    public function editBatch(Request $request, PayrollPayslipBatch $batch): View|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && ($user->isSuperAdmin() || $user->hasModulePermission('payroll.manage')), 403);

        if ($this->isBatchLocked($batch)) {
            return redirect()->route('payroll.batches.show', $batch)->withErrors([
                'batch' => 'Approved or closed batches cannot be edited.',
            ]);
        }

        return view('payroll.batch-form', [
            'mode' => 'edit',
            'batch' => $batch,
        ]);
    }

    public function updateBatch(Request $request, PayrollPayslipBatch $batch, PayslipSnapshotService $snapshots): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:180'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'credit_note' => ['nullable'],
        ]);

        $newDateFrom = Carbon::parse($data['date_from'])->toDateString();
        $newDateTo = Carbon::parse($data['date_to'])->toDateString();

        $blocked = DB::transaction(function () use ($request, $batch, $data, $newDateFrom, $newDateTo, $snapshots): bool {
            $lockedBatch = PayrollPayslipBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $payslips = $lockedBatch->payslips()->with('employee')->lockForUpdate()->get();

            if (! in_array($lockedBatch->state, ['draft', 'computed'], true)
                || $payslips->contains(fn (PayrollPayslip $slip): bool => in_array($slip->status, ['approved', 'done'], true))) {
                return true;
            }

            $oldValues = [
                'name' => $lockedBatch->name,
                'date_from' => $lockedBatch->date_from?->toDateString(),
                'date_to' => $lockedBatch->date_to?->toDateString(),
                'credit_note' => (bool) $lockedBatch->credit_note,
                'state' => $lockedBatch->state,
            ];

            $oldDateFrom = $lockedBatch->date_from?->toDateString();
            $oldDateTo = $lockedBatch->date_to?->toDateString();
            $datesChanged = $oldDateFrom !== $newDateFrom || $oldDateTo !== $newDateTo;
            $dateFromChanged = $oldDateFrom !== $newDateFrom;

            $lockedBatch->update([
                'name' => trim($data['name']),
                'date_from' => $newDateFrom,
                'date_to' => $newDateTo,
                'credit_note' => $request->boolean('credit_note'),
            ]);

            if ($datesChanged && $payslips->isNotEmpty()) {
                foreach ($payslips as $child) {
                    $duplicatePeriod = PayrollPayslip::query()
                        ->where('employee_id', $child->employee_id)
                        ->where('id', '!=', $child->id)
                        ->whereDate('date_from', $newDateFrom)
                        ->whereDate('date_to', $newDateTo)
                        ->lockForUpdate()
                        ->exists();

                    if ($duplicatePeriod) {
                        throw ValidationException::withMessages([
                            'date_from' => 'A payslip already exists for '.($child->employee?->full_name ?: 'employee #'.$child->employee_id).' in this period.',
                        ]);
                    }
                }

                PayrollDeduction::query()
                    ->whereIn('payroll_payslip_id', $payslips->pluck('id'))
                    ->where('status', 'pending')
                    ->update(['payroll_payslip_id' => null]);

                $newMonthLabel = Carbon::parse($newDateFrom)->format('F-Y');

                foreach ($payslips as $child) {
                    $childAttributes = [
                        'date_from' => $newDateFrom,
                        'date_to' => $newDateTo,
                    ];

                    if ($dateFromChanged && preg_match('/^Salary Slip of .+ for [A-Za-z]+-\d{4}$/', (string) $child->name)) {
                        $childAttributes['name'] = preg_replace(
                            '/ for [A-Za-z]+-\d{4}$/',
                            ' for '.$newMonthLabel,
                            (string) $child->name
                        );
                    }

                    $child->forceFill($childAttributes)->save();

                    if ($child->status === 'computed' || $lockedBatch->state === 'computed') {
                        $snapshots->persist($child);
                        if ($child->status === 'draft') {
                            $child->forceFill(['status' => 'computed'])->save();
                        }
                    }
                }
            }

            app(AuditLogger::class)->log(
                'payroll.batch.updated',
                $lockedBatch,
                $oldValues,
                [
                    'name' => $lockedBatch->name,
                    'date_from' => $lockedBatch->date_from?->toDateString(),
                    'date_to' => $lockedBatch->date_to?->toDateString(),
                    'credit_note' => (bool) $lockedBatch->credit_note,
                    'state' => $lockedBatch->state,
                ],
                $request,
            );

            return false;
        });

        if ($blocked) {
            return back()->withErrors(['batch' => 'Approved or closed batches cannot be edited.']);
        }

        return redirect()->route('payroll.batches.show', $batch)->with('status', 'Payslip batch updated.');
    }

    public function destroyBatch(Request $request, PayrollPayslipBatch $batch): RedirectResponse
    {
        $this->deleteBatchesTransaction([$batch->id], 'batch', $request);

        return redirect()->route('payroll.batches.index')->with('status', 'Payslip batch deleted.');
    }

    public function bulkDeleteBatches(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'batch_ids' => ['required', 'array', 'min:1'],
            'batch_ids.*' => ['integer', 'exists:payroll_payslip_batches,id'],
        ]);

        $this->deleteBatchesTransaction($validated['batch_ids'], 'batch_ids', $request);

        return back()->with('status', 'Selected payslip batches deleted.');
    }

    public function computeBatch(PayrollPayslipBatch $batch, PayslipSnapshotService $snapshots): RedirectResponse
    {
        if (in_array($batch->state, ['approved', 'closed'], true)) {
            return back()->withErrors(['batch' => 'Approved or closed batches cannot be recomputed.']);
        }

        $blocked = DB::transaction(function () use ($batch, $snapshots): bool {
            $lockedBatch = PayrollPayslipBatch::query()->lockForUpdate()->findOrFail($batch->id);

            if (in_array($lockedBatch->state, ['approved', 'closed'], true)) {
                return true;
            }

            $oldState = $lockedBatch->state;
            $dateFrom = $lockedBatch->date_from?->toDateString();
            $dateTo = $lockedBatch->date_to?->toDateString();

            $employees = Employee::with('workInformation.jobPosition', 'workInformation.company', 'bankDetail')
                ->where(function ($query) use ($dateFrom): void {
                    $query->where('is_active', true);

                    if ($dateFrom !== null) {
                        $query->orWhere(function ($resigned) use ($dateFrom): void {
                            $resigned->where('is_active', false)
                                ->whereNotNull('additional_info')
                                ->whereNotNull('additional_info->resignation_date')
                                ->where('additional_info->resignation_date', '!=', '')
                                ->where('additional_info->resignation_date', '!=', 'null')
                                ->where('additional_info->resignation_date', '>=', $dateFrom);
                        });
                    }
                })
                ->when($dateTo !== null, function ($query) use ($dateTo): void {
                    $query->whereDoesntHave('workInformation', function ($workQuery) use ($dateTo): void {
                        $workQuery->whereNotNull('date_joining')
                            ->whereDate('date_joining', '>', $dateTo);
                    });
                })
                ->orderBy('first_name')
                ->get();

            foreach ($employees as $employee) {
                $slip = PayrollPayslip::query()
                    ->where('payroll_payslip_batch_id', $lockedBatch->id)
                    ->where('employee_id', $employee->id)
                    ->lockForUpdate()
                    ->first();

                if ($slip && in_array($slip->status, ['approved', 'done'], true)) {
                    continue;
                }

                if (! $slip) {
                    $slip = PayrollPayslip::create([
                        'payroll_payslip_batch_id' => $lockedBatch->id,
                        'employee_id' => $employee->id,
                        'reference' => $snapshots->generateUniqueReference(),
                        'name' => 'Salary Slip of '.$employee->full_name.' for '.optional($lockedBatch->date_from)->format('F-Y'),
                        'date_from' => $lockedBatch->date_from,
                        'date_to' => $lockedBatch->date_to,
                        'status' => 'computed',
                    ]);
                }

                $snapshots->persist($slip->setRelation('employee', $employee));
            }

            $remainingSlips = $lockedBatch->payslips()
                ->with('employee.workInformation.jobPosition', 'employee.workInformation.company', 'employee.bankDetail')
                ->whereIn('status', ['draft', 'computed'])
                ->when($employees->isNotEmpty(), fn ($query) => $query->whereNotIn('employee_id', $employees->pluck('id')))
                ->lockForUpdate()
                ->get();

            foreach ($remainingSlips as $remainingSlip) {
                $snapshots->persist($remainingSlip);
            }

            $lockedBatch->payslips()->where('status', 'draft')->update(['status' => 'computed']);
            $lockedBatch->update(['state' => 'computed']);

            app(AuditLogger::class)->log(
                'payroll.batch.computed',
                $lockedBatch,
                ['state' => $oldState],
                ['state' => 'computed', 'payslip_count' => $lockedBatch->payslips()->count()],
                request(),
            );

            return false;
        });

        if ($blocked) {
            return back()->withErrors(['batch' => 'Approved or closed batches cannot be recomputed.']);
        }

        return back()->with('status', 'Payslips computed.');
    }

    public function approveBatch(PayrollPayslipBatch $batch): RedirectResponse
    {
        if (! in_array($batch->state, ['computed', 'approved'], true)) {
            return back()->withErrors(['batch' => 'Compute payslips before approval.']);
        }

        $error = DB::transaction(function () use ($batch): ?string {
            $lockedBatch = PayrollPayslipBatch::query()->lockForUpdate()->findOrFail($batch->id);

            if (! in_array($lockedBatch->state, ['computed', 'approved'], true)) {
                return 'Compute payslips before approval.';
            }

            $payslips = $lockedBatch->payslips()->lockForUpdate()->get();

            if ($payslips->isEmpty() || $payslips->contains(fn (PayrollPayslip $slip): bool => $slip->status === 'draft')) {
                return 'Compute all payslips before approval.';
            }

            $oldState = $lockedBatch->state;
            $newlyApprovedIds = $payslips
                ->where('status', 'computed')
                ->pluck('id')
                ->values();

            if ($newlyApprovedIds->isNotEmpty()) {
                PayrollPayslip::query()
                    ->whereIn('id', $newlyApprovedIds)
                    ->update(['status' => 'approved']);

                PayrollDeduction::query()
                    ->whereIn('payroll_payslip_id', $newlyApprovedIds)
                    ->where('status', 'pending')
                    ->update(['status' => 'applied']);
            }

            $lockedBatch->update(['state' => 'approved']);

            app(AuditLogger::class)->log(
                'payroll.batch.approved',
                $lockedBatch,
                ['state' => $oldState],
                ['state' => 'approved', 'payslip_count' => $payslips->count()],
                request(),
            );

            return null;
        });

        if ($error !== null) {
            return back()->withErrors(['batch' => $error]);
        }

        return back()->with('status', 'All payslips approved.');
    }

    public function closeBatch(PayrollPayslipBatch $batch, PayslipSettlementService $settlement): RedirectResponse
    {
        if ($batch->state !== 'approved') {
            return back()->withErrors(['batch' => 'Only approved batch can be closed.']);
        }

        $error = DB::transaction(function () use ($batch, $settlement): ?string {
            $lockedBatch = PayrollPayslipBatch::query()->lockForUpdate()->findOrFail($batch->id);

            if ($lockedBatch->state !== 'approved') {
                return 'Only approved batch can be closed.';
            }

            $payslips = $lockedBatch->payslips()->lockForUpdate()->get();

            if ($payslips->contains(fn (PayrollPayslip $slip): bool => in_array($slip->status, ['draft', 'computed'], true))) {
                return 'All payslips must be approved before closing batch.';
            }

            $oldState = $lockedBatch->state;
            $auditLogger = app(AuditLogger::class);
            $actor = auth()->user();
            $request = request();
            $batchLabel = $lockedBatch->name ?: '#'.$lockedBatch->id;

            foreach ($payslips as $payslip) {
                if ($payslip->status !== 'approved') {
                    continue;
                }

                $settlement->settlePayslip($payslip, $actor, $request, $batchLabel);
                $payslip->forceFill(['status' => 'done'])->save();
            }

            $lockedBatch->update(['state' => 'closed']);

            $auditLogger->log(
                'payroll.batch.closed',
                $lockedBatch,
                ['state' => $oldState],
                ['state' => 'closed', 'payslip_count' => $payslips->count()],
                $request,
            );

            return null;
        });

        if ($error !== null) {
            return back()->withErrors(['batch' => $error]);
        }

        return back()->with('status', 'Batch closed.');
    }

    public function contract(PayrollContract $contract): View
    {
        return view('payroll.contract-show', ['contract' => $contract->load('employee', 'department', 'jobPosition')]);
    }

    public function downloadPayslip(PayrollPayslip $payslip, PayslipSnapshotService $snapshots): Response
    {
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

    public function registers(): View
    {
        return view('payroll.registers-index', [
            'registers' => PayrollContributionRegister::orderBy('name')->paginate(20),
        ]);
    }

    public function storeRegister(Request $request): RedirectResponse
    {
        PayrollContributionRegister::create($request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:30'],
        ]) + ['active' => true]);

        return back()->with('status', 'Contribution register created.');
    }

    public function settings(): View
    {
        return view('payroll.settings', ['settings' => PayrollSetting::firstOrCreate([])]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'default_currency_code' => ['required', 'string', 'max:10'],
            'default_working_days_per_month' => ['required', 'numeric', 'min:1'],
            'default_working_hours_per_day' => ['required', 'numeric', 'min:1'],
        ]);

        PayrollSetting::firstOrCreate([])->update($data + [
            'payroll_approval_required' => $request->boolean('payroll_approval_required'),
            'include_attendance_in_payroll' => $request->boolean('include_attendance_in_payroll'),
            'include_leave_in_payroll' => $request->boolean('include_leave_in_payroll'),
            'include_timesheet_in_payroll' => $request->boolean('include_timesheet_in_payroll'),
        ]);

        return back()->with('status', 'Payroll settings saved.');
    }

    private function validateStructure(Request $request, ?PayrollSalaryStructure $structure = null): array
    {
        $id = $structure?->id ?? 'NULL';

        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'reference' => ['required', 'string', 'max:40', "unique:payroll_salary_structures,reference,{$id}"],
        ]) + ['salary_rules_count' => 0];
    }

    private function validateStructureRules(Request $request): array
    {
        return $request->validate([
            'rules' => ['nullable', 'array'],
            'rules.*' => ['integer', 'exists:payroll_salary_rules,id'],
            'structure_rules' => ['nullable', 'array'],
            'structure_rules.*.calculation_type' => ['nullable', 'in:fixed,percentage,manual'],
            'structure_rules.*.fixed_amount' => ['nullable', 'numeric', 'min:0'],
            'structure_rules.*.percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'structure_rules.*.base_rule_code' => ['nullable', 'string', 'max:40'],
            'structure_rules.*.sequence' => ['nullable', 'integer', 'min:0'],
        ]);
    }

    private function syncStructureRules(Request $request, PayrollSalaryStructure $structure, ?array $validated = null): void
    {
        $data = $validated ?? $this->validateStructureRules($request);

        $enabled = collect($data['rules'] ?? [])
            ->map(fn ($value): int => (int) $value)
            ->filter(fn (int $value): bool => $value > 0)
            ->unique()
            ->values()
            ->all();
        $payload = collect($data['structure_rules'] ?? []);

        PayrollSalaryStructureRule::where('payroll_salary_structure_id', $structure->id)
            ->whereNotIn('payroll_salary_rule_id', $enabled ?: [0])
            ->delete();

        foreach ($enabled as $ruleId) {
            $rule = PayrollSalaryRule::find($ruleId);
            if (! $rule) {
                continue;
            }

            $row = $payload->get((string) $ruleId) ?? $payload->get($ruleId, []);
            if (! is_array($row)) {
                $row = [];
            }

            $calculationType = ! empty($row['calculation_type'])
                ? (string) $row['calculation_type']
                : ($rule->calculation_type ?? 'fixed');
            $fixedAmount = isset($row['fixed_amount']) && $row['fixed_amount'] !== ''
                ? (float) $row['fixed_amount']
                : (float) ($rule->fixed_amount ?? 0);
            $percentage = isset($row['percentage']) && $row['percentage'] !== ''
                ? (float) $row['percentage']
                : (float) ($rule->percentage ?? 0);
            $baseRuleCode = ! empty($row['base_rule_code'])
                ? strtoupper((string) $row['base_rule_code'])
                : $rule->base_rule_code;
            $sequence = isset($row['sequence']) && $row['sequence'] !== ''
                ? (int) $row['sequence']
                : (int) ($rule->sequence ?? 10);

            PayrollSalaryStructureRule::updateOrCreate(
                ['payroll_salary_structure_id' => $structure->id, 'payroll_salary_rule_id' => $ruleId],
                [
                    'calculation_type' => $calculationType,
                    'fixed_amount' => $fixedAmount,
                    'percentage' => $percentage,
                    'base_rule_code' => $baseRuleCode,
                    'sequence' => $sequence,
                    'active' => true,
                ]
            );
        }

        $structure->refreshRulesCount();
    }

    private function validateRule(Request $request, ?PayrollSalaryRule $rule = null): array
    {
        $id = $rule?->id ?? 'NULL';
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['nullable', 'string', 'max:40', "unique:payroll_salary_rules,code,{$id}"],
            'sequence' => ['required', 'integer', 'min:1'],
            'active' => ['nullable'],
            'appears_on_payslip' => ['nullable'],
            'show_in_ytd' => ['nullable'],
            'show_in_ctc' => ['nullable'],
            'condition_based_on' => ['nullable', 'string', 'max:100'],
            'component_type' => ['required', 'in:earning,deduction,employer_contribution,information'],
            'calculation_type' => ['required', 'in:fixed,percentage,manual'],
            'fixed_amount' => ['nullable', 'numeric', 'min:0'],
            'percentage' => ['nullable', 'numeric', 'min:0'],
            'base_rule_code' => ['nullable', 'string', 'max:40'],
            'python_code' => ['nullable', 'string'],
            'contribution_register' => ['nullable', 'string', 'max:120'],
        ]);

        return array_merge($data, [
            'amount_type' => match ($data['calculation_type']) {
                'percentage' => 'Percentage',
                'manual' => 'Manual / Employee Override',
                default => 'Fixed Amount',
            },
            'fixed_amount' => $data['fixed_amount'] ?? 0,
            'percentage' => $data['percentage'] ?? 0,
            'base_rule_code' => ! empty($data['base_rule_code']) ? strtoupper($data['base_rule_code']) : null,
            'active' => $request->boolean('active'),
            'appears_on_payslip' => $request->boolean('appears_on_payslip'),
            'show_in_ytd' => $request->boolean('show_in_ytd'),
            'show_in_ctc' => $request->boolean('show_in_ctc'),
        ]);
    }

    /**
     * @param  array<int, int|string>  $batchIds
     */
    private function deleteBatchesTransaction(array $batchIds, string $errorKey, Request $request): void
    {
        DB::transaction(function () use ($batchIds, $errorKey, $request): void {
            $batches = PayrollPayslipBatch::query()
                ->whereIn('id', $batchIds)
                ->lockForUpdate()
                ->get();

            $payslipsByBatch = PayrollPayslip::query()
                ->whereIn('payroll_payslip_batch_id', $batches->pluck('id'))
                ->lockForUpdate()
                ->get()
                ->groupBy('payroll_payslip_batch_id');

            $allPayslipIds = $payslipsByBatch->flatten()->pluck('id')->all();

            $appliedPayslipIds = $allPayslipIds !== []
                ? PayrollDeduction::query()
                    ->whereIn('payroll_payslip_id', $allPayslipIds)
                    ->where('status', 'applied')
                    ->lockForUpdate()
                    ->pluck('payroll_payslip_id')
                    ->unique()
                    ->flip()
                : collect();

            $blocked = $batches->filter(function (PayrollPayslipBatch $batch) use ($payslipsByBatch, $appliedPayslipIds): bool {
                if (! in_array($batch->state, ['draft', 'computed'], true)) {
                    return true;
                }

                $children = $payslipsByBatch->get($batch->id, collect());

                return $children->contains(function (PayrollPayslip $payslip) use ($appliedPayslipIds): bool {
                    return in_array($payslip->status, ['approved', 'done'], true)
                        || $appliedPayslipIds->has($payslip->id);
                });
            });

            if ($blocked->isNotEmpty()) {
                throw ValidationException::withMessages([
                    $errorKey => 'Only draft or computed batches without approved, finalized, or deduction-applied payslips can be deleted.',
                ]);
            }

            $auditLogger = app(AuditLogger::class);

            foreach ($batches as $batch) {
                $children = $payslipsByBatch->get($batch->id, collect());
                $childIds = $children->pluck('id')->all();

                if ($childIds !== []) {
                    PayrollDeduction::query()
                        ->whereIn('payroll_payslip_id', $childIds)
                        ->where('status', 'pending')
                        ->update(['payroll_payslip_id' => null]);

                    PayrollPayslip::query()
                        ->whereIn('id', $childIds)
                        ->delete();
                }

                $oldSummary = [
                    'name' => $batch->name,
                    'state' => $batch->state,
                    'date_from' => $batch->date_from?->toDateString(),
                    'date_to' => $batch->date_to?->toDateString(),
                    'payslip_count' => $children->count(),
                ];

                $batch->delete();

                $auditLogger->log(
                    'payroll.batch.deleted',
                    $batch,
                    $oldSummary,
                    null,
                    $request,
                );
            }
        });
    }

    private function isBatchLocked(PayrollPayslipBatch $batch): bool
    {
        if (! in_array($batch->state, ['draft', 'computed'], true)) {
            return true;
        }

        return $batch->payslips()->whereIn('status', ['approved', 'done'])->exists();
    }
}
