<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanInstallment;
use App\Models\PayrollContract;
use App\Models\PayrollContributionRegister;
use App\Models\PayrollDeduction;
use App\Models\PayrollPayslip;
use App\Models\PayrollPayslipBatch;
use App\Models\PayrollReimbursement;
use App\Models\PayrollSalaryRule;
use App\Models\PayrollSalaryStructure;
use App\Models\PayrollSalaryStructureRule;
use App\Models\PayrollSetting;
use App\Services\AuditLogger;
use App\Services\LoanRepaymentService;
use App\Services\Payroll\PayslipSnapshotService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            'batches' => PayrollPayslipBatch::withCount('payslips')->latest()->paginate(20),
        ]);
    }

    public function createBatch(): View
    {
        return view('payroll.batch-form');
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

            $existingReferences = PayrollPayslip::query()
                ->lockForUpdate()
                ->pluck('reference')
                ->flip();
            $nextSequence = ((int) PayrollPayslip::query()->max('id')) + 1;

            foreach ($employees as $employee) {
                $slip = PayrollPayslip::query()
                    ->where('payroll_payslip_batch_id', $lockedBatch->id)
                    ->where('employee_id', $employee->id)
                    ->first();

                if (! $slip) {
                    do {
                        $reference = 'SLIP'.str_pad((string) $nextSequence, 4, '0', STR_PAD_LEFT);
                        $nextSequence++;
                    } while ($existingReferences->has($reference));

                    $existingReferences->put($reference, true);

                    $slip = PayrollPayslip::create([
                        'payroll_payslip_batch_id' => $lockedBatch->id,
                        'employee_id' => $employee->id,
                        'reference' => $reference,
                        'name' => 'Salary Slip of '.$employee->full_name.' for '.optional($lockedBatch->date_from)->format('F-Y'),
                        'date_from' => $lockedBatch->date_from,
                        'date_to' => $lockedBatch->date_to,
                        'status' => 'computed',
                    ]);
                }

                $snapshots->persist($slip->setRelation('employee', $employee));
            }

            $lockedBatch->payslips()->where('status', 'draft')->update(['status' => 'computed']);
            $lockedBatch->update(['state' => 'computed']);

            app(AuditLogger::class)->log(
                'payroll.batch.computed',
                $lockedBatch,
                ['state' => $oldState],
                ['state' => 'computed', 'payslip_count' => $employees->count()],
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

        $invalid = DB::transaction(function () use ($batch): bool {
            $lockedBatch = PayrollPayslipBatch::query()->lockForUpdate()->findOrFail($batch->id);

            if (! in_array($lockedBatch->state, ['computed', 'approved'], true)) {
                return true;
            }

            $oldState = $lockedBatch->state;
            $lockedBatch->payslips()->update(['status' => 'approved']);
            $lockedBatch->update(['state' => 'approved']);

            $payslipIds = $lockedBatch->payslips()->pluck('id');
            if ($payslipIds->isNotEmpty()) {
                PayrollDeduction::query()
                    ->whereIn('payroll_payslip_id', $payslipIds)
                    ->where('status', 'pending')
                    ->update(['status' => 'applied']);
            }

            app(AuditLogger::class)->log(
                'payroll.batch.approved',
                $lockedBatch,
                ['state' => $oldState],
                ['state' => 'approved', 'payslip_count' => $payslipIds->count()],
                request(),
            );

            return false;
        });

        if ($invalid) {
            return back()->withErrors(['batch' => 'Compute payslips before approval.']);
        }

        return back()->with('status', 'All payslips approved.');
    }

    public function closeBatch(PayrollPayslipBatch $batch): RedirectResponse
    {
        if ($batch->state !== 'approved') {
            return back()->withErrors(['batch' => 'Only approved batch can be closed.']);
        }

        $invalid = DB::transaction(function () use ($batch): bool {
            $lockedBatch = PayrollPayslipBatch::query()->lockForUpdate()->findOrFail($batch->id);

            if ($lockedBatch->state !== 'approved') {
                return true;
            }

            $oldState = $lockedBatch->state;
            $loanRepayments = app(LoanRepaymentService::class);
            $auditLogger = app(AuditLogger::class);
            $actor = auth()->user();
            $request = request();

            $payslips = $lockedBatch->payslips()->get();

            foreach ($payslips as $payslip) {
                $integrated = $payslip->calculation_snapshot['integrated'] ?? [];

                $reimbursementIds = array_values(array_unique(array_filter(array_map(
                    'intval',
                    (array) ($integrated['reimbursement_ids'] ?? [])
                ))));

                if ($reimbursementIds !== []) {
                    $reimbursements = PayrollReimbursement::query()
                        ->whereIn('id', $reimbursementIds)
                        ->lockForUpdate()
                        ->get();

                    foreach ($reimbursements as $reimbursement) {
                        if ($reimbursement->status !== 'approved') {
                            continue;
                        }

                        $reimbursement->update([
                            'status' => 'paid',
                            'paid_at' => now(),
                        ]);

                        $auditLogger->log(
                            'payroll.reimbursement.paid',
                            $reimbursement,
                            ['status' => 'approved'],
                            ['status' => 'paid', 'payroll_payslip_id' => $payslip->id],
                            $request,
                        );
                    }
                }

                $scheduledMap = [];
                foreach ((array) ($integrated['loan_installments'] ?? []) as $entry) {
                    if (is_array($entry) && isset($entry['id'])) {
                        $scheduledMap[(int) $entry['id']] = round((float) ($entry['scheduled_amount'] ?? 0), 2);
                    }
                }

                $installmentIds = array_values(array_unique(array_filter(array_merge(
                    array_keys($scheduledMap),
                    array_map('intval', (array) ($integrated['loan_installment_ids'] ?? []))
                ))));

                foreach ($installmentIds as $installmentId) {
                    $lockedInstallment = EmployeeLoanInstallment::query()
                        ->lockForUpdate()
                        ->find($installmentId);

                    if (! $lockedInstallment) {
                        continue;
                    }

                    $lockedLoan = EmployeeLoan::query()
                        ->lockForUpdate()
                        ->find($lockedInstallment->employee_loan_id);

                    if (! $lockedLoan || $lockedLoan->status !== 'approved') {
                        continue;
                    }

                    $remainingAmount = round((float) $lockedInstallment->remaining_amount, 2);
                    if ($lockedInstallment->status === 'paid' || $remainingAmount <= 0) {
                        continue;
                    }

                    $scheduledAmount = $scheduledMap[$installmentId] ?? $remainingAmount;
                    $repaymentAmount = round(min($scheduledAmount, $remainingAmount), 2);

                    if ($repaymentAmount <= 0) {
                        continue;
                    }

                    $oldInstallmentValues = [
                        'status' => $lockedInstallment->status,
                        'paid_amount' => (float) $lockedInstallment->paid_amount,
                        'remaining_amount' => $remainingAmount,
                    ];

                    $updatedInstallment = $loanRepayments->recordInstallmentRepayment(
                        installment: $lockedInstallment,
                        amount: $repaymentAmount,
                        paymentMethod: 'salary_deduction',
                        notes: 'Settled via payroll batch '.($lockedBatch->name ?: '#'.$lockedBatch->id).' ('.$payslip->reference.')',
                        actorUserId: $actor?->id,
                        actorIp: $request?->ip(),
                        paidDate: $payslip->date_to ?? now(),
                        paymentReference: $payslip->reference,
                        actorName: $actor?->name,
                    );

                    $auditLogger->log(
                        'loan.repayment.salary_deduction',
                        $updatedInstallment,
                        $oldInstallmentValues,
                        [
                            'status' => $updatedInstallment->status,
                            'paid_amount' => (float) $updatedInstallment->paid_amount,
                            'remaining_amount' => (float) $updatedInstallment->remaining_amount,
                            'repayment_amount' => $repaymentAmount,
                            'payroll_payslip_id' => $payslip->id,
                        ],
                        $request,
                    );
                }
            }

            $lockedBatch->payslips()->update(['status' => 'done']);
            $lockedBatch->update(['state' => 'closed']);

            $auditLogger->log(
                'payroll.batch.closed',
                $lockedBatch,
                ['state' => $oldState],
                ['state' => 'closed', 'payslip_count' => $payslips->count()],
                $request,
            );

            return false;
        });

        if ($invalid) {
            return back()->withErrors(['batch' => 'Only approved batch can be closed.']);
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
        $slip['company'] = $snapshots->companyHeader($payslip->employee);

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
}
