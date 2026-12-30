@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Loans / Advance against Salary'])

@section('content')
    @include('loans._nav')
    @php
        $canMutateLoan = ($canManageLoans ?? false) || (auth()->user()?->employee && (int) $loan->employee_id === (int) auth()->user()->employee->id);
        $hasPaidInstallments = (float) $loan->total_paid_amount > 0
            || $loan->installments->contains(fn ($installment) => (float) $installment->paid_amount > 0);
        $canDeleteLoan = $canMutateLoan && (
            ($canManageLoans ?? false)
                ? ($loan->status === 'cancelled' || (in_array($loan->status, ['draft', 'submitted', 'approved', 'refused'], true) && ! $hasPaidInstallments))
                : (in_array($loan->status, ['draft', 'refused', 'cancelled'], true) && ! $hasPaidInstallments)
        );
    @endphp
    <div class="loan-title">Request for Loans / Advance against Salary / {{ $loan->loan_number }}</div>
    <div class="loan-actions">
        <div class="d-flex gap-1 align-items-center flex-wrap">
            @if($canMutateLoan && $loan->status === 'draft' && ! $hasPaidInstallments)
                <a href="{{ route('loans.edit', $loan) }}" class="odoo-secondary action-edit">Edit</a>
            @endif
            <a href="{{ route('loans.create') }}" class="odoo-secondary">Create</a>
            @if($canManageLoans ?? false)
                <a href="{{ route('loans.repayments.index') }}" class="odoo-secondary">Repayments</a>
            @endif
            <a href="{{ route('loans.report.pdf', $loan) }}" class="odoo-secondary action-pdf"><i class="bi bi-file-earmark-pdf"></i> Download Report</a>
            @if($canDeleteLoan)
                <form method="post" action="{{ route('loans.destroy', $loan) }}" class="d-inline" onsubmit="return confirm('Delete this loan?');">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="odoo-danger">Delete</button>
                </form>
            @endif
        </div>
        <div class="text-end">{{ ($isPayrollAdmin ?? false) ? ($loan->id.' / '.\App\Models\EmployeeLoan::count()) : $loan->loan_number }}</div>
    </div>

    <div class="loan-toolbar">
        <div class="d-flex gap-1">
            @if($canMutateLoan && $loan->status === 'draft' && ! $hasPaidInstallments)
                <form method="post" action="{{ route('loans.compute-installments', $loan) }}">@csrf <button class="odoo-primary action-compute">Compute Installment</button></form>
            @endif
            @if($canMutateLoan && $loan->status === 'draft')
                <form method="post" action="{{ route('loans.submit', $loan) }}">@csrf <button class="odoo-primary action-submit">Submit</button></form>
            @endif
            @if(($canMutateLoan && in_array($loan->status, ['draft', 'submitted'], true)) || (($canManageLoans ?? false) && $loan->status === 'approved'))
                <form method="post" action="{{ route('loans.cancel', $loan) }}">@csrf <button class="odoo-secondary">Cancel</button></form>
            @endif
            @if($loan->status === 'submitted' && ($canManageLoans ?? false))
                <form method="post" action="{{ route('loans.approve', $loan) }}" class="d-flex gap-1">
                    @csrf
                    <input name="treasury_account" value="{{ $loanSettings->treasury_account ?: 'Treasury Account' }}" hidden>
                    <input name="loan_account" value="{{ $loanSettings->loan_account ?: 'Loan Account' }}" hidden>
                    <input name="journal" value="{{ $loanSettings->journal ?: 'Loan Journal' }}" hidden>
                    <button class="odoo-primary action-approve">Approve</button>
                </form>
                <form method="post" action="{{ route('loans.refuse', $loan) }}">@csrf <input name="refusal_reason" value="Refused" hidden><button class="odoo-secondary action-refuse">Refuse</button></form>
            @endif
        </div>
        <div class="loan-status-badge {{ $loan->status }}">{{ ucfirst($loan->status) }}</div>
    </div>

    @if ($errors->any())
        <div class="loan-alert">{{ $errors->first() }}</div>
    @endif

    <div class="loan-pattern">
        <section class="loan-sheet">
            <h2>{{ $loan->loan_number }}</h2>
            <div class="loan-grid">
                <div class="loan-fields readonly">
                    <label>Employee</label><span>{{ $loan->employee?->full_name }}</span>
                    <label>Department</label><span>{{ $loan->department?->name }}</span>
                    <label>Loan / Advance Amount</label><span>Rs. {{ number_format((float) $loan->loan_amount, 2) }}</span>
                    @if($loan->status !== 'draft')
                        <label>Treasury Account</label><span>{{ $loan->treasury_account }}</span>
                    @endif
                    <label>No Of Installments</label><span>{{ $loan->number_of_installments }}</span>
                    <label>Company</label><span>{{ $loan->company?->name }}</span>
                </div>
                <div class="loan-fields readonly">
                    <label>Date</label><span>{{ $loan->request_date?->format('d/m/Y') }}</span>
                    <label>Job Position</label><span>{{ $loan->jobPosition?->name }}</span>
                    @if($loan->status !== 'draft')
                        <label>Loan Account</label><span>{{ $loan->loan_account }}</span>
                        <label>Journal</label><span>{{ $loan->journal }}</span>
                    @endif
                    <label>Payment Start Date</label><span>{{ $loan->payment_start_date?->format('d/m/Y') }}</span>
                    <label>Currency</label><span>{{ $loan->currency_code }}</span>
                </div>
            </div>

            <div class="loan-tab">Installments and Repayments</div>
            <table class="loan-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Payment Date</th>
                        <th class="amount">Amount</th>
                        <th class="amount">Paid</th>
                        <th class="amount">Remaining</th>
                        <th>Status</th>
                        <th>Repayment</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($loan->installments as $ins)
                        <tr>
                            <td>{{ $ins->installment_no }}</td>
                            <td>{{ $ins->payment_date?->format('d/m/Y') }}</td>
                            <td class="amount">Rs. {{ number_format((float)$ins->amount, 2) }}</td>
                            <td class="amount">Rs. {{ number_format((float)$ins->paid_amount, 2) }}</td>
                            <td class="amount">Rs. {{ number_format((float)$ins->remaining_amount, 2) }}</td>
                            <td><span class="loan-status-badge {{ $ins->status }}">{{ ucfirst($ins->status) }}</span></td>
                            <td>
                                @if(($canManageLoans ?? false) && in_array($loan->status, ['approved', 'paid'], true) && $ins->status !== 'paid')
                                    <form method="post" action="{{ route('loans.installments.repayments.store', $ins) }}" class="repayment-form">
                                        @csrf
                                        <input type="number" name="amount" step="0.01" min="0.01" max="{{ number_format((float) $ins->remaining_amount, 2, '.', '') }}" value="{{ number_format((float) $ins->remaining_amount, 2, '.', '') }}" aria-label="Repayment amount">
                                        <input type="date" name="paid_date" value="{{ now()->toDateString() }}" aria-label="Paid date">
                                        <select name="payment_method" aria-label="Payment method">
                                            <option value="salary_deduction" @selected($loanSettings->default_payment_method === 'salary_deduction')>Salary Deduction</option>
                                            <option value="bank_transfer" @selected($loanSettings->default_payment_method === 'bank_transfer')>Bank Transfer</option>
                                            <option value="cash" @selected($loanSettings->default_payment_method === 'cash')>Cash</option>
                                            <option value="other" @selected($loanSettings->default_payment_method === 'other')>Other</option>
                                        </select>
                                        <input name="payment_reference" placeholder="Reference" aria-label="Payment reference">
                                        <button class="odoo-primary action-pay">Pay</button>
                                    </form>
                                @elseif($ins->status === 'paid')
                                    <span class="muted">Paid {{ $ins->paid_date?->format('d/m/Y') }}</span>
                                @elseif(in_array($loan->status, ['approved', 'paid'], true))
                                    <span class="muted">Scheduled</span>
                                @else
                                    <span class="muted">Approve loan to repay</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="add-line">Add a line</td></tr>
                    @endforelse
                </tbody>
            </table>
            <div class="loan-totals">
                <div>Total Amount: <b>Rs. {{ number_format((float)$loan->total_amount, 2) }}</b></div>
                <div>Total Paid Amount: <b>Rs. {{ number_format((float)$loan->total_paid_amount, 2) }}</b></div>
                <div>Balance Amount: <b>Rs. {{ number_format((float)$loan->balance_amount, 2) }}</b></div>
            </div>
            @if($loan->notes)
                <div class="loan-audit">
                    <h4>Notes</h4>
                    <p>{{ $loan->notes }}</p>
                </div>
            @endif
            <div class="loan-audit">
                <h4>Audit Trail</h4>
                <ul>
                    @if($loan->submitted_at)
                        <li>Submitted by {{ $loan->submitted_by }} on {{ $loan->submitted_at->format('d/m/Y H:i') }}@if($isPayrollAdmin ?? false) (IP: {{ $loan->submitted_ip }})@endif</li>
                    @endif
                    @if($loan->approved_at)
                        <li>Approved by {{ $loan->approved_by }} on {{ $loan->approved_at->format('d/m/Y H:i') }}@if($isPayrollAdmin ?? false) (IP: {{ $loan->approved_ip }})@endif</li>
                    @endif
                    @if($loan->refused_at)
                        <li>Refused by {{ $loan->refused_by }} on {{ $loan->refused_at->format('d/m/Y H:i') }}@if($isPayrollAdmin ?? false) (IP: {{ $loan->refused_ip }})@endif</li>
                    @endif
                    @if($loan->cancelled_at)
                        <li>Cancelled by {{ $loan->cancelled_by }} on {{ $loan->cancelled_at->format('d/m/Y H:i') }}@if($isPayrollAdmin ?? false) (IP: {{ $loan->cancelled_ip }})@endif</li>
                    @endif
                    @if(!$loan->submitted_at && !$loan->approved_at && !$loan->refused_at && !$loan->cancelled_at)
                        <li>No audit events yet.</li>
                    @endif
                </ul>
            </div>
        </section>
    </div>
@endsection

@push('styles')
    <style>
        .loan-title { color: #6e4c94; font-size: 30px; padding: 14px 16px 8px; }
        .loan-actions { align-items: center; background: #fff; border-bottom: 1px solid #d8dde6; display: grid; grid-template-columns: 1fr auto 1fr; padding: 0 16px 10px; }
        .loan-toolbar { align-items: center; background: #fff; border-bottom: 1px solid #d8dde6; display: flex; justify-content: space-between; padding: 6px 16px; }
        .loan-alert { background: #fef3f2; border: 1px solid #fecdca; color: #b42318; margin: 10px 16px; padding: 10px 12px; }
        .loan-status-badge { border-radius: 3px; color: #fff; display: inline-block; font-size: 12px; font-weight: 700; padding: 6px 12px; text-transform: uppercase; }
        .loan-status-badge.draft, .loan-status-badge.pending { background: #7e57a3; }
        .loan-status-badge.submitted { background: #2563eb; }
        .loan-status-badge.approved, .loan-status-badge.paid { background: #16a34a; }
        .loan-status-badge.partial { background: #b54708; }
        .loan-status-badge.refused { background: #dc2626; }
        .loan-status-badge.cancelled { background: #6b7280; }
        .loan-pattern { background-color: #f4f4f4; background-image: radial-gradient(#d3d3d3 .6px, transparent .6px); background-size: 3px 3px; min-height: calc(100vh - 220px); padding: 10px 0 20px; }
        .loan-sheet { background: #fff; border: 1px solid #c8ced8; margin: 0 auto; max-width: 1220px; min-height: 520px; padding: 26px 32px; }
        .loan-sheet h2 { font-size: 48px; font-weight: 700; margin-bottom: 28px; }
        .loan-grid { display: grid; gap: 36px; grid-template-columns: 1fr 1fr; }
        .loan-fields { display: grid; grid-template-columns: 180px 1fr; row-gap: 8px; }
        .loan-fields label { font-weight: 700; padding-top: 5px; }
        .loan-fields.readonly span { border-left: 1px solid #d9dde6; color: #4f2f86; min-height: 24px; padding-left: 8px; padding-top: 5px; }
        .loan-tab { border: 1px solid #d8dde6; border-bottom: 0; color: #6e36a2; display: inline-block; margin-top: 24px; padding: 8px 12px; }
        .loan-table { border-collapse: collapse; width: 100%; }
        .loan-table th, .loan-table td { border: 1px solid #dfe3e8; padding: 6px 8px; vertical-align: top; }
        .loan-table th { background: #e9ecef; text-align: left; }
        .loan-table .amount { text-align: right; white-space: nowrap; width: 130px; }
        .loan-table .add-line { color: #6e36a2; }
        .loan-totals { margin-left: auto; margin-top: 26px; text-align: right; width: 360px; }
        .loan-totals div { font-size: 26px; margin-bottom: 8px; }
        .repayment-form { align-items: center; display: grid; gap: 6px; grid-template-columns: 96px 132px 150px minmax(110px, 1fr) auto; min-width: 560px; }
        .repayment-form input, .repayment-form select { border: 1px solid #cfd4dc; height: 30px; padding: 4px 6px; width: 100%; }
        .odoo-primary { background: #7e57a3; border: 1px solid #7e57a3; color: #fff; padding: 7px 11px; text-decoration: none; }
        .odoo-secondary { background: #fff; border: 1px solid #d8dde6; color: #111827; padding: 7px 11px; text-decoration: none; }
        .odoo-danger { background: #dc2626; border: 1px solid #dc2626; color: #fff; padding: 7px 11px; }
        .action-edit, .action-submit { background: #eff6ff; border-color: #bfdbfe; color: #1d4ed8; }
        .action-compute { background: #7e57a3; border-color: #7e57a3; color: #fff; }
        .action-approve, .action-pay { background: #16a34a; border-color: #16a34a; color: #fff; }
        .action-refuse, .action-pdf { background: #b42318; border-color: #b42318; color: #fff; }
        .action-pdf:hover, .action-refuse:hover, .action-approve:hover, .action-pay:hover { color: #fff; filter: brightness(.95); }
        .loan-audit { margin-top: 16px; }
        .loan-audit h4 { color: #344054; font-size: 16px; margin-bottom: 6px; }
        .loan-audit ul { margin: 0; padding-left: 18px; }
        .muted { color: #667085; }
        @media (max-width: 1100px) {
            .loan-grid { grid-template-columns: 1fr; }
            .repayment-form { grid-template-columns: 1fr 1fr; min-width: 0; }
            .repayment-form button { grid-column: span 2; }
        }
    </style>
@endpush
