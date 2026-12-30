<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanInstallment;
use App\Models\LoanSetting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\LoanRepaymentService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class LoanController extends Controller
{
    public function __construct(
        private readonly LoanRepaymentService $repaymentService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $isPayrollAdmin = $this->isPayrollAdmin($user);
        $canManageLoans = $this->canManagePayrollLoans($user);

        if (! $isPayrollAdmin && ! $user?->employee) {
            abort(403, 'Employee profile is required to access loans.');
        }

        $status = $request->string('status')->toString();
        $loans = EmployeeLoan::with('employee', 'department', 'jobPosition', 'company')
            ->withSum('installments as paid_installments_sum', 'paid_amount')
            ->when(! $isPayrollAdmin, fn ($q) => $q->where('employee_id', $user->employee->id))
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return view('loans.index', [
            'loans' => $loans,
            'status' => $status,
            'isPayrollAdmin' => $isPayrollAdmin,
            'canManageLoans' => $canManageLoans,
        ]);
    }

    public function repayments(Request $request): View
    {
        $this->authorizePayrollManager();

        $status = $request->string('status')->toString();
        $installments = EmployeeLoanInstallment::with('loan.employee', 'loan.department', 'loan.company')
            ->whereHas('loan', fn ($query) => $query->whereIn('status', ['approved', 'paid']))
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->orderByRaw("case when status = 'paid' then 1 else 0 end")
            ->orderBy('payment_date')
            ->paginate(25)
            ->withQueryString();

        return view('loans.repayments', [
            'installments' => $installments,
            'status' => $status,
            'loanSettings' => $this->loanSettings(),
        ]);
    }

    public function reporting(): View
    {
        $this->authorizeReporting();

        return view('loans.reporting', $this->loanReportingData());
    }

    public function downloadReportingPdf(): Response
    {
        $this->authorizeReporting();

        $data = $this->loanReportingData();
        $now = $this->businessNow();
        $filename = 'loan-report-'.$now->format('Y-m-d').'.pdf';

        $pdf = Pdf::loadView('loans.reporting-pdf', $data + [
            'generatedAt' => $now,
        ])->setPaper('a4', 'landscape');

        return $pdf->download($filename);
    }

    public function configuration(): View
    {
        $this->authorizePayrollManager();

        return view('loans.configuration', [
            'settings' => $this->loanSettings(),
        ]);
    }

    public function updateConfiguration(Request $request): RedirectResponse
    {
        $this->authorizePayrollManager();

        $data = $request->validate([
            'default_currency_code' => ['required', 'string', 'max:10'],
            'default_loan_amount' => ['required', 'numeric', 'min:1'],
            'minimum_loan_amount' => ['required', 'numeric', 'min:1'],
            'maximum_loan_amount' => ['nullable', 'numeric', 'gte:minimum_loan_amount'],
            'default_installments' => ['required', 'integer', 'min:1'],
            'default_payment_method' => ['required', 'string', 'max:40'],
            'treasury_account' => ['nullable', 'string', 'max:120'],
            'loan_account' => ['nullable', 'string', 'max:120'],
            'journal' => ['nullable', 'string', 'max:120'],
        ]);

        $this->loanSettings()->update($data + [
            'approval_required' => $request->boolean('approval_required'),
        ]);

        return back()->with('status', 'Loans / Advance against Salary configuration saved.');
    }

    public function bulkDelete(Request $request): RedirectResponse
    {
        $this->authorizePayrollManager();

        $data = $request->validate([
            'loan_ids' => ['required', 'array', 'min:1'],
            'loan_ids.*' => ['integer', 'exists:employee_loans,id'],
        ]);

        DB::transaction(function () use ($request, $data): void {
            $loans = EmployeeLoan::query()
                ->with('installments')
                ->lockForUpdate()
                ->whereIn('id', $data['loan_ids'])
                ->get();

            $blocked = $loans->filter(function (EmployeeLoan $loan): bool {
                $hasPaidInstallments = (float) $loan->total_paid_amount > 0
                    || $loan->installments->contains(
                        fn (EmployeeLoanInstallment $installment): bool => (float) $installment->paid_amount > 0
                    );

                if ($loan->status === 'cancelled') {
                    return false;
                }

                return ! in_array($loan->status, ['draft', 'submitted', 'approved', 'refused'], true) || $hasPaidInstallments;
            });

            if ($blocked->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'loan_ids' => 'Only cancelled loans, or draft, submitted, approved, or refused loans with zero recorded repayments, can be deleted.',
                ]);
            }

            foreach ($loans as $loan) {
                $oldValues = [
                    'loan_number' => $loan->loan_number,
                    'status' => $loan->status,
                ];
                $loan->delete();
                $this->auditLogger->log('loan.deleted', $loan, $oldValues, null, $request);
            }
        });

        return back()->with('status', 'Selected loans deleted.');
    }

    public function create(): View
    {
        $user = auth()->user();
        $canManageLoans = $this->canManagePayrollLoans($user);

        if (! $canManageLoans && ! $user?->employee) {
            abort(403, 'Employee profile is required to request a loan.');
        }

        $employees = $canManageLoans
            ? Employee::with('workInformation.department', 'workInformation.jobPosition', 'workInformation.company')->orderBy('first_name')->get()
            : collect([$user->employee->loadMissing('workInformation.department', 'workInformation.jobPosition', 'workInformation.company')]);
        $ownCompanyId = $user?->employee?->workInformation?->company_id;
        $companies = $canManageLoans
            ? Company::orderBy('name')->get()
            : ($ownCompanyId ? Company::whereKey($ownCompanyId)->orderBy('name')->get() : collect());

        return view('loans.create', [
            'employees' => $employees,
            'companies' => $companies,
            'defaultCurrencyCode' => $this->loanSettings()->default_currency_code ?: 'INR',
            'employeeMeta' => $employees->mapWithKeys(fn (Employee $employee) => [
                $employee->id => [
                    'department' => $employee->workInformation?->department?->name,
                    'job_position' => $employee->workInformation?->jobPosition?->name,
                    'company_id' => $employee->workInformation?->company_id,
                ],
            ]),
            'loanSettings' => $this->loanSettings(),
            'loan' => null,
            'isPayrollAdmin' => $canManageLoans,
        ]);
    }

    public function edit(EmployeeLoan $loan): View|RedirectResponse
    {
        $this->authorizeLoanMutation($loan);

        $user = auth()->user();
        $canManageLoans = $this->canManagePayrollLoans($user);

        if ($loan->status !== 'draft') {
            if (! $canManageLoans) {
                abort(403, 'Only draft loans can be edited.');
            }

            return redirect()->route('loans.show', $loan)->with('status', 'Only draft loans can be edited.');
        }

        if ($loan->installments()->where('paid_amount', '>', 0)->exists()) {
            return redirect()->route('loans.show', $loan)->with('status', 'Loan cannot be edited after repayments have started.');
        }

        $employees = $canManageLoans
            ? Employee::with('workInformation.department', 'workInformation.jobPosition', 'workInformation.company')->orderBy('first_name')->get()
            : collect([$user->employee->loadMissing('workInformation.department', 'workInformation.jobPosition', 'workInformation.company')]);
        $ownCompanyId = $user?->employee?->workInformation?->company_id;
        $companies = $canManageLoans
            ? Company::orderBy('name')->get()
            : ($ownCompanyId ? Company::whereKey($ownCompanyId)->orderBy('name')->get() : collect());
        $loan->load('installments');

        return view('loans.create', [
            'employees' => $employees,
            'companies' => $companies,
            'defaultCurrencyCode' => $this->loanSettings()->default_currency_code ?: 'INR',
            'employeeMeta' => $employees->mapWithKeys(fn (Employee $employee) => [
                $employee->id => [
                    'department' => $employee->workInformation?->department?->name,
                    'job_position' => $employee->workInformation?->jobPosition?->name,
                    'company_id' => $employee->workInformation?->company_id,
                ],
            ]),
            'loanSettings' => $this->loanSettings(),
            'loan' => $loan,
            'isPayrollAdmin' => $canManageLoans,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $canManageLoans = $this->canManagePayrollLoans($user);

        if (! $canManageLoans && ! $user?->employee) {
            abort(403, 'Employee profile is required to request a loan.');
        }

        if (! $canManageLoans) {
            $ownEmployee = $user->employee->loadMissing('workInformation');
            $request->merge([
                'employee_id' => $ownEmployee->id,
                'company_id' => $ownEmployee->workInformation?->company_id,
            ]);
        }

        $data = $this->validateLoan($request);
        $this->validateInstallmentSplit($data);

        $employee = $canManageLoans
            ? Employee::with('workInformation')->findOrFail($data['employee_id'])
            : $user->employee->loadMissing('workInformation');
        $companyId = $canManageLoans
            ? ($data['company_id'] ?? $employee->workInformation?->company_id)
            : $employee->workInformation?->company_id;
        $action = $request->string('action', 'draft')->toString();

        $now = $this->businessNow();
        $loan = EmployeeLoan::create([
            'loan_number' => '/',
            'employee_id' => $employee->id,
            'department_id' => $employee->workInformation?->department_id,
            'job_position_id' => $employee->workInformation?->job_position_id,
            'company_id' => $companyId,
            'request_date' => $data['request_date'],
            'loan_amount' => $data['loan_amount'],
            'number_of_installments' => $data['number_of_installments'],
            'payment_start_date' => $data['payment_start_date'],
            'currency_code' => ($data['currency_code'] ?? null) ?: ($this->loanSettings()->default_currency_code ?: 'INR'),
            'status' => $action === 'submit' ? 'submitted' : 'draft',
            'total_amount' => $data['loan_amount'],
            'total_paid_amount' => 0,
            'balance_amount' => $data['loan_amount'],
            'notes' => $data['notes'] ?? null,
            'submitted_at' => $action === 'submit' ? $now : null,
            'submitted_by' => $action === 'submit' ? $this->actorName() : null,
            'submitted_ip' => $action === 'submit' ? $request->ip() : null,
        ]);

        $loan->update(['loan_number' => $this->nextLoanNumber($loan->id)]);
        $this->replaceInstallments($loan, $data['installments'] ?? []);
        if ($loan->installments()->count() === 0 && $action === 'submit') {
            $this->buildInstallments($loan);
        }
        $this->syncLoanTotals($loan);

        return redirect()->route('loans.show', $loan)->with('status', $action === 'submit' ? 'Loan submitted.' : 'Loan draft saved.');
    }

    public function show(EmployeeLoan $loan): View
    {
        $this->authorizeLoanAccess($loan);

        $loan->load('employee.workInformation.department', 'employee.workInformation.jobPosition', 'company', 'installments');

        return view('loans.show', [
            'loanSettings' => $this->loanSettings(),
            'loan' => $loan,
            'canManageLoans' => $this->canManagePayrollLoans(auth()->user()),
            'isPayrollAdmin' => $this->isPayrollAdmin(auth()->user()),
        ]);
    }

    public function downloadLoanReportPdf(EmployeeLoan $loan): Response
    {
        $this->authorizeLoanAccess($loan);

        $loan->load('employee.workInformation.department', 'employee.workInformation.jobPosition', 'department', 'jobPosition', 'company', 'installments');
        $safeLoanNumber = preg_replace('/[^A-Za-z0-9_-]+/', '-', $loan->loan_number ?: (string) $loan->id);
        $filename = 'loan-report-'.$safeLoanNumber.'.pdf';

        $pdf = Pdf::loadView('loans.loan-report-pdf', [
            'loan' => $loan,
            'generatedAt' => $this->businessNow(),
            'isPayrollAdmin' => $this->isPayrollAdmin(auth()->user()),
        ])->setPaper('a4');

        return $pdf->download($filename);
    }

    public function update(Request $request, EmployeeLoan $loan): RedirectResponse
    {
        $this->authorizeLoanMutation($loan);

        $user = $request->user();
        $canManageLoans = $this->canManagePayrollLoans($user);

        if ($loan->status !== 'draft') {
            if (! $canManageLoans) {
                abort(403, 'Only draft loans can be updated.');
            }

            return redirect()->route('loans.show', $loan)->with('status', 'Only draft loans can be updated.');
        }

        if ($loan->installments()->where('paid_amount', '>', 0)->exists()) {
            return redirect()->route('loans.show', $loan)->with('status', 'Loan cannot be updated after repayments have started.');
        }

        if (! $canManageLoans) {
            $ownEmployee = $user->employee->loadMissing('workInformation');
            $request->merge([
                'employee_id' => $ownEmployee->id,
                'company_id' => $ownEmployee->workInformation?->company_id,
            ]);
        }

        $data = $this->validateLoan($request);
        $this->validateInstallmentSplit($data);

        $employee = $canManageLoans
            ? Employee::with('workInformation')->findOrFail($data['employee_id'])
            : $user->employee->loadMissing('workInformation');
        $companyId = $canManageLoans
            ? ($data['company_id'] ?? $employee->workInformation?->company_id)
            : $employee->workInformation?->company_id;
        $action = $request->string('action', 'draft')->toString();

        $now = $this->businessNow();
        $loan->update([
            'employee_id' => $employee->id,
            'department_id' => $employee->workInformation?->department_id,
            'job_position_id' => $employee->workInformation?->job_position_id,
            'company_id' => $companyId,
            'request_date' => $data['request_date'],
            'loan_amount' => $data['loan_amount'],
            'number_of_installments' => $data['number_of_installments'],
            'payment_start_date' => $data['payment_start_date'],
            'currency_code' => ($data['currency_code'] ?? null) ?: ($this->loanSettings()->default_currency_code ?: 'INR'),
            'status' => $action === 'submit' ? 'submitted' : 'draft',
            'total_amount' => $data['loan_amount'],
            'total_paid_amount' => 0,
            'balance_amount' => $data['loan_amount'],
            'notes' => $data['notes'] ?? null,
            'submitted_at' => $action === 'submit' ? $now : $loan->submitted_at,
            'submitted_by' => $action === 'submit' ? $this->actorName() : $loan->submitted_by,
            'submitted_ip' => $action === 'submit' ? $request->ip() : $loan->submitted_ip,
        ]);

        $this->replaceInstallments($loan, $data['installments'] ?? []);
        if ($loan->installments()->count() === 0 && $action === 'submit') {
            $this->buildInstallments($loan);
        }
        $this->syncLoanTotals($loan);

        return redirect()->route('loans.show', $loan)->with('status', $action === 'submit' ? 'Loan submitted.' : 'Loan draft updated.');
    }

    public function destroy(Request $request, EmployeeLoan $loan): RedirectResponse
    {
        $this->authorizeLoanMutation($loan);

        $canManageLoans = $this->canManagePayrollLoans($request->user());

        DB::transaction(function () use ($request, $loan, $canManageLoans): void {
            $locked = EmployeeLoan::query()
                ->with('installments')
                ->lockForUpdate()
                ->findOrFail($loan->id);

            $hasPaidInstallments = (float) $locked->total_paid_amount > 0
                || $locked->installments->contains(
                    fn (EmployeeLoanInstallment $installment): bool => (float) $installment->paid_amount > 0
                );

            if ($canManageLoans) {
                $canDelete = $locked->status === 'cancelled'
                    || (in_array($locked->status, ['draft', 'submitted', 'approved', 'refused'], true) && ! $hasPaidInstallments);

                if (! $canDelete) {
                    throw ValidationException::withMessages([
                        'loan' => 'Only cancelled loans, or draft, submitted, approved, or refused loans with zero recorded repayments, can be deleted.',
                    ]);
                }
            } elseif (! in_array($locked->status, ['draft', 'refused', 'cancelled'], true) || $hasPaidInstallments) {
                abort(403, 'Only unpaid draft, refused, or cancelled loans can be deleted.');
            }

            $oldValues = [
                'loan_number' => $locked->loan_number,
                'status' => $locked->status,
            ];

            $locked->delete();
            $this->auditLogger->log('loan.deleted', $locked, $oldValues, null, $request);
        });

        return redirect()->route('loans.index')->with('status', 'Loan deleted.');
    }

    public function computeInstallments(EmployeeLoan $loan): RedirectResponse
    {
        $this->authorizeLoanMutation($loan);

        if ($loan->status !== 'draft') {
            if (! $this->canManagePayrollLoans(auth()->user())) {
                abort(403, 'Installments can only be computed on draft loans.');
            }

            return back()->with('status', 'Installments can only be computed on draft loans.');
        }

        if ($loan->installments()->where('paid_amount', '>', 0)->exists()) {
            return back()->with('status', 'Installments cannot be recomputed after repayments have started.');
        }

        if (! $loan->payment_start_date || $loan->number_of_installments < 1 || $loan->loan_amount <= 0) {
            return back()->with('status', 'Set loan amount, number of installments, and payment start date first.');
        }

        $this->buildInstallments($loan);
        $this->syncLoanTotals($loan);

        return back()->with('status', 'Installments computed.');
    }

    public function submit(EmployeeLoan $loan): RedirectResponse
    {
        $this->authorizeLoanMutation($loan);

        if ($loan->status !== 'draft') {
            if (! $this->canManagePayrollLoans(auth()->user())) {
                abort(403, 'Only draft loans can be submitted.');
            }

            return back()->with('status', 'Only draft loans can be submitted.');
        }

        if ($loan->installments()->count() === 0) {
            return back()->with('status', 'Compute installments before submit.');
        }

        $loan->update([
            'status' => 'submitted',
            'submitted_at' => $this->businessNow(),
            'submitted_by' => $this->actorName(),
            'submitted_ip' => request()->ip(),
        ]);

        return back()->with('status', 'Loan submitted.');
    }

    public function approve(Request $request, EmployeeLoan $loan): RedirectResponse
    {
        $this->authorizePayrollManager();

        $data = $request->validate([
            'treasury_account' => ['required', 'string', 'max:120'],
            'loan_account' => ['required', 'string', 'max:120'],
            'journal' => ['required', 'string', 'max:120'],
        ]);

        DB::transaction(function () use ($request, $loan, $data): void {
            $locked = EmployeeLoan::query()->lockForUpdate()->findOrFail($loan->id);

            if ($locked->employee_id === $request->user()?->employee?->id && ! $request->user()?->isSuperAdmin()) {
                abort(403, 'You cannot approve your own loan request.');
            }

            if ($locked->status !== 'submitted') {
                throw ValidationException::withMessages([
                    'status' => "Only submitted loans can be approved (current status: {$locked->status}).",
                ]);
            }

            if ($locked->installments()->count() === 0) {
                $this->buildInstallments($locked);
            }

            $oldStatus = $locked->status;
            $locked->update([
                ...$data,
                'status' => 'approved',
                'approved_at' => $this->businessNow(),
                'approved_by' => $this->actorName(),
                'approved_ip' => $request->ip(),
            ]);

            $this->repaymentService->syncLoanTotals($locked);

            $this->auditLogger->log(
                'loan.approved',
                $locked,
                ['status' => $oldStatus],
                ['status' => 'approved'],
                $request
            );
        });

        return back()->with('status', 'Loan approved.');
    }

    public function storeRepayment(Request $request, EmployeeLoanInstallment $installment): RedirectResponse
    {
        $this->authorizePayrollManager();

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'paid_date' => ['required', 'date'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'payment_reference' => ['nullable', 'string', 'max:120'],
            'repayment_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $installment, $data): void {
            $updated = $this->repaymentService->recordInstallmentRepayment(
                installment: $installment,
                amount: (float) $data['amount'],
                paymentMethod: $data['payment_method'] ?? null,
                notes: $data['repayment_notes'] ?? null,
                actorUserId: $request->user()?->id,
                actorIp: $request->ip(),
                paidDate: Carbon::parse($data['paid_date'], $this->businessTimezone()),
                paymentReference: $data['payment_reference'] ?? null,
                actorName: $this->actorName(),
            );

            $this->auditLogger->log(
                'loan.repayment_recorded',
                $updated,
                null,
                [
                    'employee_loan_id' => $updated->employee_loan_id,
                    'amount' => round((float) $data['amount'], 2),
                    'payment_method' => $data['payment_method'] ?? null,
                    'status' => $updated->status,
                    'remaining_amount' => (float) $updated->remaining_amount,
                ],
                $request
            );
        });

        return back()->with('status', 'Repayment recorded.');
    }

    public function refuse(Request $request, EmployeeLoan $loan): RedirectResponse
    {
        $this->authorizePayrollManager();

        $data = $request->validate(['refusal_reason' => ['nullable', 'string', 'max:1000']]);

        DB::transaction(function () use ($request, $loan, $data): void {
            $locked = EmployeeLoan::query()->lockForUpdate()->findOrFail($loan->id);

            if ($locked->status !== 'submitted') {
                throw ValidationException::withMessages([
                    'status' => "Only submitted loans can be refused (current status: {$locked->status}).",
                ]);
            }

            $oldStatus = $locked->status;
            $locked->update([
                'status' => 'refused',
                'refusal_reason' => $data['refusal_reason'] ?? null,
                'refused_at' => $this->businessNow(),
                'refused_by' => $this->actorName(),
                'refused_ip' => $request->ip(),
            ]);

            $this->auditLogger->log(
                'loan.refused',
                $locked,
                ['status' => $oldStatus],
                ['status' => 'refused', 'refusal_reason' => $data['refusal_reason'] ?? null],
                $request
            );
        });

        return back()->with('status', 'Loan refused.');
    }

    public function cancel(Request $request, EmployeeLoan $loan): RedirectResponse
    {
        $this->authorizeLoanMutation($loan);

        $canManageLoans = $this->canManagePayrollLoans($request->user());

        $redirectStatus = DB::transaction(function () use ($request, $loan, $canManageLoans): string {
            $locked = EmployeeLoan::query()->lockForUpdate()->findOrFail($loan->id);

            if (! $canManageLoans && ! in_array($locked->status, ['draft', 'submitted'], true)) {
                abort(403, 'Only draft or submitted loans can be cancelled.');
            }

            if (in_array($locked->status, ['paid', 'refused', 'cancelled'], true)) {
                return 'This loan cannot be cancelled in its current state.';
            }

            $oldStatus = $locked->status;
            $locked->update([
                'status' => 'cancelled',
                'cancelled_at' => $this->businessNow(),
                'cancelled_by' => $this->actorName(),
                'cancelled_ip' => $request->ip(),
            ]);

            $this->auditLogger->log(
                'loan.cancelled',
                $locked,
                ['status' => $oldStatus],
                ['status' => 'cancelled'],
                $request
            );

            return 'Loan cancelled.';
        });

        return back()->with('status', $redirectStatus);
    }

    private function validateLoan(Request $request): array
    {
        $settings = $this->loanSettings();
        $minAmount = max(1.0, (float) ($settings->minimum_loan_amount ?? 1));
        $loanAmountRules = ['required', 'numeric', 'min:'.$minAmount];

        if ($settings->maximum_loan_amount !== null) {
            $loanAmountRules[] = 'max:'.(float) $settings->maximum_loan_amount;
        }

        return $request->validate([
            'employee_id' => ['required', 'exists:employees,id'],
            'request_date' => ['required', 'date'],
            'loan_amount' => $loanAmountRules,
            'number_of_installments' => ['required', 'integer', 'min:1', 'max:120'],
            'payment_start_date' => ['required', 'date'],
            'company_id' => ['nullable', 'exists:companies,id'],
            'currency_code' => ['nullable', 'string', 'max:10'],
            'notes' => ['nullable', 'string'],
            'installments' => ['nullable', 'array', 'max:120'],
            'installments.*.payment_date' => ['nullable', 'date'],
            'installments.*.amount' => ['nullable', 'numeric', 'min:0'],
        ]);
    }

    private function validateInstallmentSplit(array $data): void
    {
        $installments = collect($data['installments'] ?? [])
            ->filter(fn ($installment) => ! empty($installment['payment_date']) && (float) ($installment['amount'] ?? 0) > 0);

        if ($installments->isEmpty()) {
            return;
        }

        $splitTotal = round($installments->sum(fn ($installment) => (float) $installment['amount']), 2);
        $loanAmount = round((float) $data['loan_amount'], 2);

        if (abs($splitTotal - $loanAmount) > 0.01) {
            throw ValidationException::withMessages(['installments' => 'Installment split total must match the loan amount.']);
        }
    }

    private function replaceInstallments(EmployeeLoan $loan, array $installments): void
    {
        $loan->installments()->delete();

        foreach ($installments as $index => $installment) {
            $amount = (float) ($installment['amount'] ?? 0);
            if ($amount <= 0 || empty($installment['payment_date'])) {
                continue;
            }

            $loan->installments()->create([
                'installment_no' => $index + 1,
                'payment_date' => $installment['payment_date'],
                'amount' => $amount,
                'paid_amount' => 0,
                'remaining_amount' => $amount,
                'status' => 'pending',
            ]);
        }
    }

    private function nextLoanNumber(int $id): string
    {
        return 'LO/'.str_pad((string) $id, 4, '0', STR_PAD_LEFT);
    }

    private function buildInstallments(EmployeeLoan $loan): void
    {
        $loan->installments()->delete();
        $start = Carbon::parse($loan->payment_start_date);
        $base = round(((float) $loan->loan_amount) / $loan->number_of_installments, 2);
        $sum = 0.0;

        for ($i = 1; $i <= $loan->number_of_installments; $i++) {
            $date = $i === 1 ? $start->copy() : $start->copy()->addMonthsNoOverflow($i - 1);
            $amount = $i === $loan->number_of_installments
                ? round(((float) $loan->loan_amount) - $sum, 2)
                : $base;
            $sum += $amount;

            $loan->installments()->create([
                'installment_no' => $i,
                'payment_date' => $date->toDateString(),
                'amount' => $amount,
                'paid_amount' => 0,
                'remaining_amount' => $amount,
                'status' => 'pending',
            ]);
        }
    }

    private function syncLoanTotals(EmployeeLoan $loan): void
    {
        $this->repaymentService->syncLoanTotals($loan);
    }

    private function loanReportingData(): array
    {
        $loans = EmployeeLoan::with('employee', 'department')->get();
        $installments = EmployeeLoanInstallment::with('loan.employee')
            ->whereHas('loan', fn ($query) => $query->whereIn('status', ['approved', 'paid']))
            ->get();

        $today = $this->businessNow()->toDateString();
        $unpaidInstallments = $installments->filter(fn (EmployeeLoanInstallment $installment) => $installment->status !== 'paid');
        $paidInstallments = $installments->filter(fn (EmployeeLoanInstallment $installment) => (float) $installment->paid_amount > 0);

        return [
            'summary' => [
                'loan_count' => $loans->count(),
                'total_issued' => $loans->sum(fn (EmployeeLoan $loan) => (float) $loan->loan_amount),
                'total_paid' => $loans->sum(fn (EmployeeLoan $loan) => (float) $loan->total_paid_amount),
                'total_balance' => $loans->sum(fn (EmployeeLoan $loan) => (float) $loan->balance_amount),
                'pending_installments' => $unpaidInstallments->count(),
                'overdue_installments' => $unpaidInstallments->filter(fn (EmployeeLoanInstallment $installment) => $installment->payment_date?->toDateString() < $today)->count(),
            ],
            'employeeBalances' => $this->employeeLoanBalances($loans),
            'monthlyCollections' => $this->monthlyCollections($paidInstallments),
            'upcomingDues' => $unpaidInstallments
                ->sortBy('payment_date')
                ->take(15)
                ->values(),
        ];
    }

    private function loanSettings(): LoanSetting
    {
        return LoanSetting::firstOrCreate([], [
            'default_currency_code' => 'INR',
            'default_loan_amount' => 6000,
            'minimum_loan_amount' => 1,
            'default_installments' => 3,
            'approval_required' => true,
            'default_payment_method' => 'salary_deduction',
        ]);
    }

    private function employeeLoanBalances(Collection $loans): Collection
    {
        return $loans
            ->groupBy('employee_id')
            ->map(function (Collection $employeeLoans): array {
                $firstLoan = $employeeLoans->first();

                return [
                    'employee' => $firstLoan?->employee,
                    'loan_count' => $employeeLoans->count(),
                    'issued' => $employeeLoans->sum(fn (EmployeeLoan $loan) => (float) $loan->loan_amount),
                    'paid' => $employeeLoans->sum(fn (EmployeeLoan $loan) => (float) $loan->total_paid_amount),
                    'balance' => $employeeLoans->sum(fn (EmployeeLoan $loan) => (float) $loan->balance_amount),
                ];
            })
            ->sortByDesc('balance')
            ->values();
    }

    private function monthlyCollections(Collection $paidInstallments): Collection
    {
        return $paidInstallments
            ->filter(fn (EmployeeLoanInstallment $installment) => $installment->paid_date !== null)
            ->groupBy(fn (EmployeeLoanInstallment $installment) => $installment->paid_date->format('Y-m'))
            ->map(fn (Collection $items, string $month): array => [
                'month' => $month,
                'paid' => $items->sum(fn (EmployeeLoanInstallment $installment) => (float) $installment->paid_amount),
            ])
            ->sortByDesc('month')
            ->take(12)
            ->values();
    }

    private function actorName(): string
    {
        return auth()->user()?->name ?? 'System';
    }

    private function businessTimezone(): string
    {
        $timezone = config('app.timezone', 'Asia/Kolkata');

        return is_string($timezone) && trim($timezone) !== '' ? trim($timezone) : 'Asia/Kolkata';
    }

    private function businessNow(): Carbon
    {
        return Carbon::now($this->businessTimezone());
    }

    private function isPayrollAdmin(?User $user): bool
    {
        return $user !== null && $user->isSuperAdmin();
    }

    private function canManagePayrollLoans(?User $user): bool
    {
        return $user !== null && $user->isSuperAdmin();
    }

    private function authorizeLoanAccess(EmployeeLoan $loan): void
    {
        $user = auth()->user();
        if ($this->isPayrollAdmin($user)) {
            return;
        }

        if (! $user?->employee || (int) $loan->employee_id !== (int) $user->employee->id) {
            abort(403, 'You do not have permission to access this loan.');
        }
    }

    private function authorizeLoanMutation(EmployeeLoan $loan): void
    {
        $user = auth()->user();
        if ($this->canManagePayrollLoans($user)) {
            return;
        }

        if (! $user?->employee || (int) $loan->employee_id !== (int) $user->employee->id) {
            abort(403, 'You do not have permission to modify this loan.');
        }
    }

    private function authorizePayrollManager(): void
    {
        if (! $this->canManagePayrollLoans(auth()->user())) {
            abort(403, 'You do not have permission to perform this loan action.');
        }
    }

    private function authorizeReporting(): void
    {
        if (! $this->isPayrollAdmin(auth()->user())) {
            abort(403, 'You do not have permission to view loan reporting.');
        }
    }
}
