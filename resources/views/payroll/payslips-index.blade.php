@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Employee Payslips'])

@section('content')
    @php
        $authUser = auth()->user();
        $canManagePayroll = $authUser && ($authUser->isSuperAdmin() || $authUser->hasModulePermission('payroll.manage'));
        $filters = $filters ?? [];
        $totals = $totals ?? ['count' => 0, 'gross_earnings' => 0, 'total_deductions' => 0, 'net_pay' => 0];
        $statuses = $statuses ?? ['draft', 'computed', 'approved', 'done'];
    @endphp

    @include('payroll._nav')
    <div class="loan-title">Employee Payslips</div>

    <div class="px-3 mb-3">
        <div class="row g-3">
            <div class="col-md-3">
                <div class="card border-0 shadow-sm">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase">Total Payslips</div>
                        <div class="h4 mb-0 mt-1">{{ number_format((int) ($totals['count'] ?? 0)) }}</div>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase">Total Gross Earnings</div>
                        <div class="h4 mb-0 mt-1 text-primary">{{ number_format((float) ($totals['gross_earnings'] ?? 0), 2) }}</div>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase">Total Deductions</div>
                        <div class="h4 mb-0 mt-1 text-danger">{{ number_format((float) ($totals['total_deductions'] ?? 0), 2) }}</div>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase">Total Net Pay</div>
                        <div class="h4 mb-0 mt-1 text-success">{{ number_format((float) ($totals['net_pay'] ?? 0), 2) }}</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="px-3 py-2 bg-white border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
        @if($canManagePayroll)
            <div class="d-flex gap-2 align-items-center flex-wrap">
                <a href="{{ route('payroll.payslips.create') }}" class="btn btn-oh">Create</a>
                <form id="payslip-bulk-delete-form" method="post" action="{{ route('payroll.payslips.bulk-delete') }}" onsubmit="return confirm('Delete the selected payslips?');">
                    @csrf
                    <button type="submit" class="btn btn-outline-danger btn-sm" id="payslip-bulk-delete-btn" disabled>
                        <i class="bi bi-trash"></i>
                        Delete Selected
                    </button>
                </form>
            </div>
        @endif

        <form method="get" action="{{ route('payroll.payslips.index') }}" class="d-flex gap-2 align-items-center flex-wrap ms-auto">
            <input
                type="text"
                name="search"
                class="form-control form-control-sm"
                style="width: 190px;"
                placeholder="Ref, name, employee..."
                value="{{ $filters['search'] ?? '' }}"
            >
            <select name="status" class="form-select form-select-sm" style="width: 140px;">
                <option value="">All Statuses</option>
                @foreach($statuses as $statusOption)
                    <option value="{{ $statusOption }}" @selected(($filters['status'] ?? '') === $statusOption)>
                        {{ $statusOption === 'done' ? 'Done / Paid' : ucfirst($statusOption) }}
                    </option>
                @endforeach
            </select>
            <select name="employee_id" class="form-select form-select-sm" style="width: 190px;">
                <option value="">All Employees</option>
                @foreach($employees as $emp)
                    <option value="{{ $emp->id }}" @selected((int) ($filters['employee_id'] ?? 0) === $emp->id)>
                        {{ $emp->full_name }}
                    </option>
                @endforeach
            </select>
            <select name="payroll_payslip_batch_id" class="form-select form-select-sm" style="width: 180px;">
                <option value="">All Batches</option>
                @foreach($batches as $batchOption)
                    <option value="{{ $batchOption->id }}" @selected((int) ($filters['payroll_payslip_batch_id'] ?? 0) === $batchOption->id)>
                        {{ $batchOption->name }}
                    </option>
                @endforeach
            </select>
            <input type="date" name="date_from" class="form-control form-control-sm" style="width: 145px;" value="{{ $filters['date_from'] ?? '' }}" aria-label="Date From">
            <input type="date" name="date_to" class="form-control form-control-sm" style="width: 145px;" value="{{ $filters['date_to'] ?? '' }}" aria-label="Date To">
            <button type="submit" class="btn btn-oh btn-sm">Filter</button>
            <a href="{{ route('payroll.payslips.index') }}" class="btn btn-oh-light btn-sm">Reset</a>
        </form>
    </div>

    <div class="table-responsive mt-2">
        <table class="loan-table">
            <thead>
                <tr>
                    @if($canManagePayroll)
                        <th style="width: 36px;">
                            <input type="checkbox" class="form-check-input" id="select-all-payslips" aria-label="Select all payslips">
                        </th>
                    @endif
                    <th>Reference</th>
                    <th>Employee</th>
                    <th>Batch</th>
                    <th>Period</th>
                    <th class="text-end">Gross Earnings</th>
                    <th class="text-end">Deductions</th>
                    <th class="text-end">Net Pay</th>
                    <th>Status</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
            @forelse($payslips as $payslip)
                @php
                    $isLockedByBatch = in_array($payslip->batch?->state, ['approved', 'closed'], true);
                    $isEditable = in_array($payslip->status, ['draft', 'computed'], true) && ! $isLockedByBatch;
                @endphp
                <tr>
                    @if($canManagePayroll)
                        <td>
                            <input
                                type="checkbox"
                                class="form-check-input payslip-select-checkbox"
                                name="payslip_ids[]"
                                value="{{ $payslip->id }}"
                                form="payslip-bulk-delete-form"
                                @disabled(! $isEditable)
                                aria-label="Select payslip {{ $payslip->reference }}"
                            >
                        </td>
                    @endif
                    <td>
                        <a href="{{ route('payroll.payslips.show', $payslip) }}" class="fw-semibold">{{ $payslip->reference }}</a>
                        <div class="small text-muted">{{ $payslip->name }}</div>
                    </td>
                    <td>
                        <div>{{ $payslip->employee?->full_name }}</div>
                        @if($payslip->employee?->workInformation?->department?->name)
                            <div class="small text-muted">{{ $payslip->employee->workInformation->department->name }}</div>
                        @endif
                    </td>
                    <td>
                        @if($payslip->batch)
                            <a href="{{ route('payroll.batches.show', $payslip->batch) }}">{{ $payslip->batch->name }}</a>
                        @else
                            <span class="text-muted">Standalone</span>
                        @endif
                    </td>
                    <td>
                        {{ $payslip->date_from?->format('d/m/Y') ?? '-' }} - {{ $payslip->date_to?->format('d/m/Y') ?? '-' }}
                    </td>
                    <td class="text-end">{{ number_format((float) $payslip->gross_earnings, 2) }}</td>
                    <td class="text-end">{{ number_format((float) $payslip->total_deductions, 2) }}</td>
                    <td class="text-end fw-semibold">{{ number_format((float) $payslip->net_pay, 2) }}</td>
                    <td>
                        <span class="badge {{ $payslip->status === 'approved' ? 'bg-success' : ($payslip->status === 'computed' ? 'bg-info text-dark' : ($payslip->status === 'done' ? 'bg-dark' : 'bg-secondary')) }}">
                            {{ ucfirst($payslip->status) }}
                        </span>
                    </td>
                    <td class="text-end">
                        <div class="d-inline-flex gap-1 flex-wrap justify-content-end">
                            <a href="{{ route('payroll.payslips.show', $payslip) }}" class="btn btn-oh-light btn-sm">View</a>
                            @if($canManagePayroll && $isEditable)
                                <a href="{{ route('payroll.payslips.edit', $payslip) }}" class="btn btn-oh-light btn-sm">Edit</a>
                            @endif
                            <a href="{{ route('payroll.payslips.download', $payslip) }}" class="btn btn-oh-light btn-sm">Download PDF</a>
                            @if($canManagePayroll && $isEditable)
                                <form method="post" action="{{ route('payroll.payslips.destroy', $payslip) }}" onsubmit="return confirm('Delete this payslip?');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                                </form>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $canManagePayroll ? 10 : 9 }}" class="text-center text-muted py-4">No payslips found.</td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="p-3">{{ $payslips->links() }}</div>
@endsection

@if($canManagePayroll)
@push('scripts')
<script>
    (function () {
        const selectAll = document.getElementById('select-all-payslips');
        const deleteBtn = document.getElementById('payslip-bulk-delete-btn');
        const checkboxes = Array.from(document.querySelectorAll('.payslip-select-checkbox'));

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
