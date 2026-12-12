@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Loans / Advance against Salary — Repayments'])

@section('content')
    @include('loans._nav')
    <div class="loan-title">Loans / Advance against Salary — Repayments</div>
    <div class="loan-actions">
        <a href="{{ route('loans.index') }}" class="odoo-secondary">Loans / Advance against Salary</a>
        <div class="loan-statebar">
            <a href="{{ route('loans.repayments.index') }}" class="{{ $status === '' ? 'active' : '' }}">All</a>
            <a href="{{ route('loans.repayments.index', ['status' => 'pending']) }}" class="{{ $status === 'pending' ? 'active' : '' }}">Pending</a>
            <a href="{{ route('loans.repayments.index', ['status' => 'partial']) }}" class="{{ $status === 'partial' ? 'active' : '' }}">Partial</a>
            <a href="{{ route('loans.repayments.index', ['status' => 'paid']) }}" class="{{ $status === 'paid' ? 'active' : '' }}">Paid</a>
        </div>
    </div>

    @if ($errors->any())
        <div class="loan-alert">{{ $errors->first() }}</div>
    @endif

    <table class="loan-table repayment-table">
        <thead>
            <tr>
                <th>Due Date</th>
                <th>Loan / Advance</th>
                <th>Employee</th>
                <th class="amount">Installment</th>
                <th class="amount">Paid</th>
                <th class="amount">Remaining</th>
                <th>Status</th>
                <th>Record Payment</th>
            </tr>
        </thead>
        <tbody>
        @forelse($installments as $installment)
            <tr>
                <td>{{ $installment->payment_date?->format('d/m/Y') }}</td>
                <td><a href="{{ route('loans.show', $installment->loan) }}">{{ $installment->loan?->loan_number }}</a></td>
                <td>{{ $installment->loan?->employee?->full_name }}</td>
                <td class="amount">Rs. {{ number_format((float) $installment->amount, 2) }}</td>
                <td class="amount">Rs. {{ number_format((float) $installment->paid_amount, 2) }}</td>
                <td class="amount">Rs. {{ number_format((float) $installment->remaining_amount, 2) }}</td>
                <td><span class="loan-status-badge {{ $installment->status }}">{{ ucfirst($installment->status) }}</span></td>
                <td>
                    @if($installment->status !== 'paid')
                        <form method="post" action="{{ route('loans.installments.repayments.store', $installment) }}" class="repayment-form">
                            @csrf
                            <input type="number" name="amount" step="0.01" min="0.01" max="{{ number_format((float) $installment->remaining_amount, 2, '.', '') }}" value="{{ number_format((float) $installment->remaining_amount, 2, '.', '') }}" aria-label="Repayment amount">
                            <input type="date" name="paid_date" value="{{ now()->toDateString() }}" aria-label="Paid date">
                            <select name="payment_method" aria-label="Payment method">
                                <option value="salary_deduction" @selected($loanSettings->default_payment_method === 'salary_deduction')>Salary Deduction</option>
                                <option value="bank_transfer" @selected($loanSettings->default_payment_method === 'bank_transfer')>Bank Transfer</option>
                                <option value="cash" @selected($loanSettings->default_payment_method === 'cash')>Cash</option>
                                <option value="other" @selected($loanSettings->default_payment_method === 'other')>Other</option>
                            </select>
                            <input name="payment_reference" placeholder="Reference" aria-label="Payment reference">
                            <button class="odoo-primary">Pay</button>
                        </form>
                    @else
                        <span class="muted">Paid {{ $installment->paid_date?->format('d/m/Y') }}</span>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="8" class="text-center py-4">No repayment installments found.</td></tr>
        @endforelse
        </tbody>
    </table>
    <div class="p-3">{{ $installments->links() }}</div>
@endsection

@push('styles')
<style>
    .loan-title { color: #6e4c94; font-size: 30px; padding: 10px 16px; }
    .loan-actions { align-items: center; background: #fff; border-bottom: 1px solid #d8dde6; display: flex; justify-content: space-between; padding: 8px 16px; }
    .loan-statebar a { color: #6b7280; padding: 8px 12px; text-decoration: none; }
    .loan-statebar a.active { background: #7e57a3; color: #fff; }
    .loan-alert { background: #fef3f2; border: 1px solid #fecdca; color: #b42318; margin: 10px 16px; padding: 10px 12px; }
    .loan-table { border-collapse: collapse; width: 100%; }
    .loan-table th, .loan-table td { border: 1px solid #dfe3e8; padding: 7px 9px; vertical-align: top; }
    .loan-table th { background: #e9ecef; text-align: left; }
    .loan-table .amount { text-align: right; white-space: nowrap; }
    .repayment-table td:last-child { min-width: 520px; }
    .repayment-form { align-items: center; display: grid; gap: 6px; grid-template-columns: 96px 132px 150px minmax(110px, 1fr) auto; }
    .repayment-form input, .repayment-form select { border: 1px solid #cfd4dc; height: 30px; padding: 4px 6px; width: 100%; }
    .odoo-primary { background: #7e57a3; border: 1px solid #7e57a3; color: #fff; padding: 7px 11px; text-decoration: none; }
    .odoo-secondary { background: #fff; border: 1px solid #d8dde6; color: #111827; padding: 7px 11px; text-decoration: none; }
    .muted { color: #667085; }
    .loan-status-badge { border-radius: 3px; color: #fff; display: inline-block; font-size: 11px; font-weight: 700; padding: 4px 8px; text-transform: uppercase; }
    .loan-status-badge.pending { background: #7e57a3; }
    .loan-status-badge.partial { background: #b54708; }
    .loan-status-badge.paid { background: #16a34a; }
    @media (max-width: 1100px) {
        .repayment-form { grid-template-columns: 1fr 1fr; }
        .repayment-form button { grid-column: span 2; }
    }
</style>
@endpush
