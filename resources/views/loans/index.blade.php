@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Loans / Advance against Salary'])

@section('content')
    @include('loans._nav')
    <div class="loan-title">Loans / Advance against Salary</div>
    <div class="loan-actions">
        <div class="d-flex gap-2">
            <a href="{{ route('loans.create') }}" class="odoo-primary">Create</a>
            @if($canManageLoans ?? false)
                <button type="submit" form="loan-bulk-delete-form" class="odoo-danger" id="loan-bulk-delete-btn" disabled>Delete Selected</button>
            @endif
        </div>
        <div class="loan-statebar">
            <a href="{{ route('loans.index') }}" class="{{ $status === '' ? 'active' : '' }}">All</a>
            <a href="{{ route('loans.index', ['status' => 'draft']) }}" class="{{ $status === 'draft' ? 'active' : '' }}">Draft</a>
            <a href="{{ route('loans.index', ['status' => 'submitted']) }}" class="{{ $status === 'submitted' ? 'active' : '' }}">Submitted</a>
            <a href="{{ route('loans.index', ['status' => 'approved']) }}" class="{{ $status === 'approved' ? 'active' : '' }}">Approved</a>
            <a href="{{ route('loans.index', ['status' => 'refused']) }}" class="{{ $status === 'refused' ? 'active' : '' }}">Refused</a>
            <a href="{{ route('loans.index', ['status' => 'cancelled']) }}" class="{{ $status === 'cancelled' ? 'active' : '' }}">Cancelled</a>
            <a href="{{ route('loans.index', ['status' => 'paid']) }}" class="{{ $status === 'paid' ? 'active' : '' }}">Paid</a>
        </div>
    </div>
    @if($canManageLoans ?? false)
        <form id="loan-bulk-delete-form" method="post" action="{{ route('loans.bulk-delete') }}" onsubmit="return confirm('Delete the selected loans?');">
            @csrf
        </form>
    @endif
    <table class="loan-table">
        <thead>
            <tr>
                <th>
                    @if($canManageLoans ?? false)
                        <input type="checkbox" class="form-check-input me-1" id="select-all-loans" aria-label="Select all loans">
                    @endif
                    Loan / Advance #
                </th>
                <th>Employee</th>
                <th>Department</th>
                <th>Amount</th>
                <th>Paid</th>
                <th>Balance</th>
                <th>Currency</th>
                <th>Status</th>
                <th>Date</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
        @forelse($loans as $loan)
            @php
                $hasPaid = (float) $loan->total_paid_amount > 0 || (float) ($loan->paid_installments_sum ?? 0) > 0;
                $canBulkDeleteRow = ($canManageLoans ?? false)
                    && (
                        $loan->status === 'cancelled'
                        || (in_array($loan->status, ['draft', 'submitted', 'approved', 'refused'], true) && ! $hasPaid)
                    );
                $canMutateRow = ($canManageLoans ?? false)
                    || (auth()->user()?->employee && (int) $loan->employee_id === (int) auth()->user()->employee->id);
                $canDeleteRow = $canMutateRow && (
                    ($canManageLoans ?? false)
                        ? ($loan->status === 'cancelled' || (in_array($loan->status, ['draft', 'submitted', 'approved', 'refused'], true) && ! $hasPaid))
                        : (in_array($loan->status, ['draft', 'refused', 'cancelled'], true) && ! $hasPaid)
                );
            @endphp
            <tr>
                <td>
                    @if($canManageLoans ?? false)
                        <input
                            type="checkbox"
                            form="loan-bulk-delete-form"
                            name="loan_ids[]"
                            value="{{ $loan->id }}"
                            class="form-check-input me-1 loan-check"
                            @disabled(! $canBulkDeleteRow)
                            aria-label="Select loan {{ $loan->loan_number }}"
                        >
                    @endif
                    <a href="{{ route('loans.show', $loan) }}">{{ $loan->loan_number }}</a>
                </td>
                <td>{{ $loan->employee?->full_name }}</td>
                <td>{{ $loan->department?->name }}</td>
                <td class="amount">Rs. {{ number_format((float)$loan->loan_amount, 2) }}</td>
                <td class="amount">Rs. {{ number_format((float)$loan->total_paid_amount, 2) }}</td>
                <td class="amount">Rs. {{ number_format((float)$loan->balance_amount, 2) }}</td>
                <td>{{ $loan->currency_code }}</td>
                <td>
                    <span class="loan-status-badge {{ $loan->status }}">{{ ucfirst($loan->status) }}</span>
                </td>
                <td>{{ $loan->request_date?->format('d/m/Y') }}</td>
                <td>
                    <div class="d-inline-flex gap-1 align-items-center">
                        <a href="{{ route('loans.show', $loan) }}" class="btn btn-outline-secondary btn-sm">View</a>
                        @if($canDeleteRow)
                            <form method="post" action="{{ route('loans.destroy', $loan) }}" onsubmit="return confirm('Delete this loan?');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                            </form>
                        @endif
                    </div>
                </td>
            </tr>
        @empty
            <tr><td colspan="10" class="text-center py-4">No loans / advances found.</td></tr>
        @endforelse
        </tbody>
    </table>
    <div class="p-3">{{ $loans->links() }}</div>
@endsection

@push('styles')
<style>
    .loan-title { color: #6e4c94; font-size: 30px; padding: 10px 16px; }
    .loan-actions { align-items: center; background: #fff; border-bottom: 1px solid #d8dde6; display: flex; justify-content: space-between; padding: 8px 16px; flex-wrap: wrap; gap: 8px; }
    .loan-statebar a { color: #6b7280; padding: 8px 12px; text-decoration: none; }
    .loan-statebar a.active { background: #7e57a3; color: #fff; }
    .loan-table { border-collapse: collapse; width: 100%; }
    .loan-table th, .loan-table td { border: 1px solid #dfe3e8; padding: 7px 9px; }
    .loan-table th { background: #e9ecef; text-align: left; }
    .loan-table .amount { text-align: right; }
    .odoo-primary { background: #7e57a3; border: 1px solid #7e57a3; color: #fff; padding: 7px 11px; text-decoration: none; }
    .odoo-danger { background: #dc2626; border: 1px solid #dc2626; color: #fff; padding: 7px 11px; }
    .odoo-danger:disabled { opacity: 0.5; cursor: not-allowed; }
    .loan-status-badge {
        border-radius: 3px;
        color: #fff;
        display: inline-block;
        font-size: 11px;
        font-weight: 700;
        padding: 4px 8px;
        text-transform: uppercase;
    }
    .loan-status-badge.draft { background: #7e57a3; }
    .loan-status-badge.submitted { background: #2563eb; }
    .loan-status-badge.approved { background: #16a34a; }
    .loan-status-badge.paid { background: #15803d; }
    .loan-status-badge.refused { background: #dc2626; }
    .loan-status-badge.cancelled { background: #6b7280; }
</style>
@endpush

@if($canManageLoans ?? false)
@push('scripts')
<script>
    (function () {
        const selectAll = document.getElementById('select-all-loans');
        const deleteBtn = document.getElementById('loan-bulk-delete-btn');
        const checkboxes = Array.from(document.querySelectorAll('.loan-check'));

        function syncButtonState() {
            if (!deleteBtn) return;
            const anyChecked = checkboxes.some((cb) => !cb.disabled && cb.checked);
            deleteBtn.disabled = !anyChecked;
        }

        if (selectAll) {
            selectAll.addEventListener('change', function () {
                checkboxes.forEach((cb) => {
                    if (!cb.disabled) {
                        cb.checked = selectAll.checked;
                    }
                });
                syncButtonState();
            });
        }

        checkboxes.forEach((cb) => {
            cb.addEventListener('change', function () {
                if (selectAll) {
                    const enabled = checkboxes.filter((item) => !item.disabled);
                    selectAll.checked = enabled.length > 0 && enabled.every((item) => item.checked);
                }
                syncButtonState();
            });
        });
    })();
</script>
@endpush
@endif
