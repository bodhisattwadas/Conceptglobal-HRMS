@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Payslip Batch'])

@section('content')
    @php
        $authUser = auth()->user();
        $canManagePayroll = $authUser && ($authUser->isSuperAdmin() || $authUser->hasModulePermission('payroll.manage'));
        $canApprovePayroll = $authUser && ($authUser->isSuperAdmin() || $authUser->hasModulePermission('payroll.approve'));
        $hasLockedPayslips = $batch->payslips->contains(fn ($p) => in_array($p->status, ['approved', 'done'], true));
        $batchEditable = in_array($batch->state, ['draft', 'computed'], true) && ! $hasLockedPayslips;
        $batchAllowsSlipBulkDelete = $canManagePayroll && in_array($batch->state, ['draft', 'computed'], true);
    @endphp

    @include('payroll._nav')
    <div class="loan-title">Payslips Batches / {{ $batch->name }}</div>
    <div class="px-3 pb-2 d-flex align-items-center gap-2 flex-wrap">
        <a href="{{ route('payroll.batches.index') }}" class="btn btn-oh-light btn-sm">Back to Batches</a>
        @if($canManagePayroll && ! in_array($batch->state, ['approved', 'closed'], true))
            <form method="post" action="{{ route('payroll.batches.compute', $batch) }}">@csrf<button class="btn btn-oh btn-sm">Compute Payslips</button></form>
        @endif
        @if($canApprovePayroll && in_array($batch->state, ['computed', 'approved'], true))
            <form method="post" action="{{ route('payroll.batches.approve', $batch) }}">@csrf<button class="btn btn-oh btn-sm">Approve Payslips</button></form>
        @endif
        @if($canApprovePayroll && $batch->state === 'approved')
            <form method="post" action="{{ route('payroll.batches.close', $batch) }}">@csrf<button class="btn btn-oh-light btn-sm">Close Batch</button></form>
        @endif
        @if($canManagePayroll && $batchEditable)
            <a href="{{ route('payroll.batches.edit', $batch) }}" class="btn btn-oh-light btn-sm">Edit Batch</a>
            <form method="post" action="{{ route('payroll.batches.destroy', $batch) }}" onsubmit="return confirm('Delete this batch and all its draft/computed payslips?');">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-outline-danger btn-sm">Delete Batch</button>
            </form>
        @endif
        <span class="ms-auto badge {{ $batch->state === 'approved' ? 'bg-success' : ($batch->state === 'computed' ? 'bg-info text-dark' : ($batch->state === 'closed' ? 'bg-dark' : 'bg-secondary')) }}">
            {{ strtoupper($batch->state) }}
        </span>
    </div>

    <section class="loan-sheet">
        <h2>{{ $batch->name }}</h2>
        <div class="loan-grid mb-3">
            <div class="loan-fields readonly">
                <label>Period</label><span>{{ $batch->date_from?->format('d/m/Y') }} - {{ $batch->date_to?->format('d/m/Y') }}</span>
            </div>
            <div class="loan-fields readonly">
                <label>Credit Note</label><span>{{ $batch->credit_note ? 'Yes' : 'No' }}</span>
            </div>
        </div>

        @if($batchAllowsSlipBulkDelete)
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                <div class="d-flex gap-2 align-items-center">
                    <a href="{{ route('payroll.payslips.create', ['payroll_payslip_batch_id' => $batch->id]) }}" class="btn btn-oh btn-sm">Add Payslip</a>
                    <form id="batch-payslip-bulk-delete-form" method="post" action="{{ route('payroll.payslips.bulk-delete') }}" onsubmit="return confirm('Delete the selected payslips from this batch?');">
                        @csrf
                        <button type="submit" class="btn btn-outline-danger btn-sm" id="batch-payslip-bulk-delete-btn" disabled>
                            <i class="bi bi-trash"></i>
                            Delete Selected
                        </button>
                    </form>
                </div>
            </div>
        @endif

        <div class="table-responsive">
            <table class="loan-table">
                <thead>
                    <tr>
                        @if($batchAllowsSlipBulkDelete)
                            <th style="width: 36px;">
                                <input type="checkbox" class="form-check-input" id="select-all-batch-payslips" aria-label="Select all batch payslips">
                            </th>
                        @endif
                        <th>Reference</th>
                        <th>Employee</th>
                        <th>Payslip Name</th>
                        <th>Date From</th>
                        <th>Date To</th>
                        <th class="text-end">Net Pay</th>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($batch->payslips as $p)
                    @php($slipEditable = $canManagePayroll && in_array($p->status, ['draft', 'computed'], true) && ! in_array($batch->state, ['approved', 'closed'], true))
                    <tr>
                        @if($batchAllowsSlipBulkDelete)
                            <td>
                                <input
                                    type="checkbox"
                                    class="form-check-input batch-payslip-checkbox"
                                    name="payslip_ids[]"
                                    value="{{ $p->id }}"
                                    form="batch-payslip-bulk-delete-form"
                                    @disabled(! in_array($p->status, ['draft', 'computed'], true))
                                    aria-label="Select payslip {{ $p->reference }}"
                                >
                            </td>
                        @endif
                        <td><a href="{{ route('payroll.payslips.show', $p) }}">{{ $p->reference }}</a></td>
                        <td>{{ $p->employee?->full_name }}</td>
                        <td>{{ $p->name }}</td>
                        <td>{{ $p->date_from?->format('d/m/Y') }}</td>
                        <td>{{ $p->date_to?->format('d/m/Y') }}</td>
                        <td class="text-end">{{ number_format((float) $p->net_pay, 2) }}</td>
                        <td>
                            <span class="badge {{ $p->status === 'approved' ? 'bg-success' : ($p->status === 'computed' ? 'bg-info text-dark' : ($p->status === 'done' ? 'bg-dark' : 'bg-secondary')) }}">
                                {{ ucfirst($p->status) }}
                            </span>
                        </td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1 flex-wrap justify-content-end">
                                <a href="{{ route('payroll.payslips.show', $p) }}" class="btn btn-oh-light btn-sm">View</a>
                                @if($slipEditable)
                                    <a href="{{ route('payroll.payslips.edit', $p) }}" class="btn btn-oh-light btn-sm">Edit</a>
                                @endif
                                <a href="{{ route('payroll.payslips.download', $p) }}" class="btn btn-oh-light btn-sm">Download</a>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $batchAllowsSlipBulkDelete ? 9 : 8 }}" class="text-center text-muted py-4">No payslips in this batch yet.</td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection

@if($batchAllowsSlipBulkDelete)
@push('scripts')
<script>
    (function () {
        const selectAll = document.getElementById('select-all-batch-payslips');
        const deleteBtn = document.getElementById('batch-payslip-bulk-delete-btn');
        const checkboxes = Array.from(document.querySelectorAll('.batch-payslip-checkbox'));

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
