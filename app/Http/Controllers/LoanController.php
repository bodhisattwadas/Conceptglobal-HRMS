<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanInstallment;
use App\Models\LoanSetting;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class LoanController extends Controller
{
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
        $filename = 'loan-report-'.now()->format('Y-m-d').'.pdf';

        $pdf = Pdf::loadView('loans.reporting-pdf', $data + [
            'generatedAt' => now(),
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

        EmployeeLoan::whereIn('id', $data['loan_ids'])->delete();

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

        return view('loans.create', [
            'employees' => $employees,
            'companies' => Company::orderBy('name')->get(),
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
        $loan->load('installments');

        return view('loans.create', [
            'employees' => $employees,
            'companies' => Company::orderBy('name')->get(),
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
            $request->merge(['employee_id' => $user->employee->id]);
        }

        $data = $this->validateLoan($request);
        $this->validateInstallmentSplit($data);

        $employee = $canManageLoans
            ? Employee::with('workInformation')->findOrFail($data['employee_id'])
            : $user->employee->loadMissing('workInformation');
        $action = $request->string('action', 'draft')->toString();

        $loan = EmployeeLoan::create([
            'loan_number' => '/',
            'employee_id' => $employee->id,
            'department_id' => $employee->workInformation?->department_id,
            'job_position_id' => $employee->workInformation?->job_position_id,
            'company_id' => $data['company_id'] ?? $employee->workInformation?->company_id,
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
            'submitted_at' => $action === 'submit' ? now() : null,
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
            'generatedAt' => now(),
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
            $request->merge(['employee_id' => $user->employee->id]);
        }

        $data = $this->validateLoan($request);
        $this->validateInstallmentSplit($data);

        $employee = $canManageLoans
            ? Employee::with('workInformation')->findOrFail($data['employee_id'])
            : $user->employee->loadMissing('workInformation');
        $action = $request->string('action', 'draft')->toString();

        $loan->update([
            'employee_id' => $employee->id,
            'department_id' => $employee->workInformation?->department_id,
            'job_position_id' => $employee->workInformation?->job_position_id,
            'company_id' => $data['company_id'] ?? $employee->workInformation?->company_id,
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
            'submitted_at' => $action === 'submit' ? now() : $loan->submitted_at,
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
            'submitted_at' => now(),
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

        if ($loan->installments()->count() === 0) {
            $this->buildInstallments($loan);
        }

        $loan->update([
            ...$data,
            'status' => 'approved',
            'approved_at' => now(),
            'approved_by' => $this->actorName(),
            'approved_ip' => $request->ip(),
        ]);
        $this->syncLoanTotals($loan);

        return back()->with('status', 'Loan approved.');
    }

    public function storeRepayment(Request $request, EmployeeLoanInstallment $installment): RedirectResponse
    {
        $this->authorizePayrollManager();

        $installment->load('loan');
        $loan = $installment->loan;

        if (! in_array($loan->status, ['approved', 'paid'], true)) {
            return back()->with('status', 'Only approved loans can receive repayments.');
        }

        if ($installment->status === 'paid' || (float) $installment->remaining_amount <= 0) {
            return back()->with('status', 'This installment is already fully paid.');
        }

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'paid_date' => ['required', 'date'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'payment_reference' => ['nullable', 'string', 'max:120'],
            'repayment_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $amount = round((float) $data['amount'], 2);
        $remainingBefore = round((float) $installment->remaining_amount, 2);

        if ($amount > $remainingBefore) {
            return back()->withErrors(['amount' => 'Repayment cannot be greater than the remaining installment amount.'])->withInput();
        }

        $paidAmount = round((float) $installment->paid_amount + $amount, 2);
        $remainingAmount = max(0, round((float) $installment->amount - $paidAmount, 2));

        $installment->update([
            'paid_amount' => $paidAmount,
            'remaining_amount' => $remainingAmount,
            'status' => $remainingAmount <= 0 ? 'paid' : 'partial',
            'paid_date' => $data['paid_date'],
            'payment_method' => $data['payment_method'] ?? null,
            'payment_reference' => $data['payment_reference'] ?? null,
            'repayment_notes' => $data['repayment_notes'] ?? null,
            'repaid_at' => now(),
            'repaid_by' => $this->actorName(),
            'repaid_ip' => $request->ip(),
        ]);

        $this->syncLoanTotals($loan);

        return back()->with('status', 'Repayment recorded.');
    }

    public function refuse(Request $request, EmployeeLoan $loan): RedirectResponse
    {
        $this->authorizePayrollManager();

        $data = $request->validate(['refusal_reason' => ['nullable', 'string', 'max:1000']]);
        $loan->update([
            'status' => 'refused',
            'refusal_reason' => $data['refusal_reason'] ?? null,
            'refused_at' => now(),
            'refused_by' => $this->actorName(),
            'refused_ip' => $request->ip(),
        ]);

        return back()->with('status', 'Loan refused.');
    }

    public function cancel(Request $request, EmployeeLoan $loan): RedirectResponse
    {
        $this->authorizeLoanMutation($loan);

        $canManageLoans = $this->canManagePayrollLoans($request->user());

        if (! $canManageLoans && ! in_array($loan->status, ['draft', 'submitted'], true)) {
            abort(403, 'Only draft or submitted loans can be cancelled.');
        }

        if (in_array($loan->status, ['paid', 'refused', 'cancelled'], true)) {
            return back()->with('status', 'This loan cannot be cancelled in its current state.');
        }

        $loan->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancelled_by' => $this->actorName(),
            'cancelled_ip' => $request->ip(),
        ]);

        return back()->with('status', 'Loan cancelled.');
    }

    private function validateLoan(Request $request): array
    {
        return $request->validate([
            'employee_id' => ['required', 'exists:employees,id'],
            'request_date' => ['required', 'date'],
            'loan_amount' => ['required', 'numeric', 'min:1'],
            'number_of_installments' => ['required', 'integer', 'min:1'],
            'payment_start_date' => ['required', 'date'],
            'company_id' => ['nullable', 'exists:companies,id'],
            'currency_code' => ['nullable', 'string', 'max:10'],
            'notes' => ['nullable', 'string'],
            'installments' => ['nullable', 'array'],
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
        $loan->load('installments');

        $totalAmount = round($loan->installments->sum(fn (EmployeeLoanInstallment $installment) => (float) $installment->amount), 2);
        $totalPaid = round($loan->installments->sum(fn (EmployeeLoanInstallment $installment) => (float) $installment->paid_amount), 2);
        $balance = max(0, round($totalAmount - $totalPaid, 2));
        $status = $loan->status;

        if (in_array($loan->status, ['approved', 'paid'], true)) {
            $status = $balance <= 0 ? 'paid' : 'approved';
        }

        $loan->update([
            'total_amount' => $totalAmount > 0 ? $totalAmount : $loan->loan_amount,
            'total_paid_amount' => $totalPaid,
            'balance_amount' => $balance,
            'status' => $status,
        ]);
    }

    private function loanReportingData(): array
    {
        $loans = EmployeeLoan::with('employee', 'department')->get();
        $installments = EmployeeLoanInstallment::with('loan.employee')
            ->whereHas('loan', fn ($query) => $query->whereIn('status', ['approved', 'paid']))
            ->get();

        $today = now()->toDateString();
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
        return auth()->user()?->name ?? 'Mitchell Admin';
    }

    private function isPayrollAdmin(?User $user): bool
    {
        return $user !== null
            && ($user->isSuperAdmin() || $user->hasAnyModulePermission(['payroll.view', 'payroll.manage', 'payroll.approve']));
    }

    private function canManagePayrollLoans(?User $user): bool
    {
        return $user !== null
            && ($user->isSuperAdmin() || $user->hasAnyModulePermission(['payroll.manage', 'payroll.approve']));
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
