@php
    $payslip = $payslip ?? null;
    $isEdit = ($mode ?? 'create') === 'edit' && $payslip !== null;
    $snapshot = $snapshot ?? ($payslip?->calculation_snapshot ?? []);

    $earningsRows = array_values((array) old('earnings', $snapshot['earnings'] ?? []));
    $deductionRows = array_values((array) old('deductions', $snapshot['deductions'] ?? []));
    $rawEmployerRows = (array) old('employer_contributions', $snapshot['employer_contributions'] ?? []);
    $employerRows = array_values(array_filter(
        $rawEmployerRows,
        fn ($row): bool => is_array($row) && strtoupper(trim((string) ($row['name'] ?? ''))) !== 'GROSS EARNING'
    ));

    $attendanceData = (array) ($snapshot['attendance'] ?? []);
    $oldAttendance = old('attendance');
    if (is_array($oldAttendance)) {
        $attendanceData = array_merge($attendanceData, $oldAttendance);
    }

    $attendanceKeys = [
        'Total Paid Days',
        'Paid Holidays',
        'LWP',
        'Present Days',
        'Weekly-Off',
        'Working Days',
        'Net Paid Days',
        'Paid Leaves',
    ];
    if (array_key_exists('Timesheet Hours', $attendanceData)) {
        $attendanceKeys[] = 'Timesheet Hours';
    }
@endphp

@extends('layouts.app', [
    'heading' => 'Payroll',
    'subheading' => $isEdit ? 'Edit Payslip' : 'Create Payslip',
])

@section('content')
    @include('payroll._nav')
    <div class="loan-title">
        {{ $isEdit ? 'Employee Payslips / ' . $payslip->reference . ' / Edit' : 'Employee Payslips / New' }}
    </div>

    <section class="loan-sheet">
        @if($isEdit)
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pb-3 mb-3 border-bottom">
                <div>
                    <div class="fw-bold fs-5">{{ $payslip->employee?->full_name }}</div>
                    <div class="small text-secondary">
                        Batch: {{ $payslip->batch?->name ?? 'Standalone' }}
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <span class="badge {{ $payslip->status === 'computed' ? 'bg-info text-dark' : 'bg-secondary' }}">
                        {{ strtoupper($payslip->status) }}
                    </span>
                    <a href="{{ route('payroll.payslips.show', $payslip) }}" class="btn btn-oh-light btn-sm">View Payslip</a>
                </div>
            </div>
        @endif

        <form method="post" action="{{ $isEdit ? route('payroll.payslips.update', $payslip) : route('payroll.payslips.store') }}">
            @csrf
            @if($isEdit)
                @method('PUT')
                <input type="hidden" name="components_submitted" value="1">
            @endif

            @if(! $isEdit)
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label for="payslip-employee-id" class="form-label fw-semibold">Employee <span class="text-danger">*</span></label>
                        <select id="payslip-employee-id" name="employee_id" class="form-select" required>
                            <option value="">Select Employee</option>
                            @foreach($employees as $emp)
                                <option value="{{ $emp->id }}" @selected((int) old('employee_id', request('employee_id')) === $emp->id)>
                                    {{ $emp->full_name }}{{ $emp->badge_id ? ' (' . $emp->badge_id . ')' : '' }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label for="payslip-batch-id" class="form-label fw-semibold">Payslip Batch (Optional)</label>
                        <select id="payslip-batch-id" name="payroll_payslip_batch_id" class="form-select">
                            <option value="">Standalone (No Batch)</option>
                            @foreach($batches as $batchOption)
                                <option value="{{ $batchOption->id }}" @selected((int) old('payroll_payslip_batch_id', request('payroll_payslip_batch_id')) === $batchOption->id)>
                                    {{ $batchOption->name }} ({{ $batchOption->date_from?->format('d/m/Y') }} - {{ $batchOption->date_to?->format('d/m/Y') }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>
            @endif

            <div class="row g-3 mb-3">
                <div class="col-md-4">
                    <label for="payslip-reference" class="form-label fw-semibold">
                        Reference @if($isEdit)<span class="text-danger">*</span>@endif
                    </label>
                    <input
                        id="payslip-reference"
                        type="text"
                        name="reference"
                        class="form-control"
                        value="{{ old('reference', $payslip?->reference ?? '') }}"
                        placeholder="{{ $isEdit ? 'SLIP0001' : 'Leave blank to auto-generate (e.g. SLIP0001)' }}"
                        @required($isEdit)
                    >
                </div>
                <div class="col-md-8">
                    <label for="payslip-name" class="form-label fw-semibold">
                        Payslip Name @if($isEdit)<span class="text-danger">*</span>@endif
                    </label>
                    <input
                        id="payslip-name"
                        type="text"
                        name="name"
                        class="form-control"
                        value="{{ old('name', $payslip?->name ?? '') }}"
                        placeholder="{{ $isEdit ? 'Salary Slip name' : 'Leave blank to auto-generate from employee and month' }}"
                        @required($isEdit)
                    >
                </div>
                <div class="col-md-4">
                    <label for="payslip-date-from" class="form-label fw-semibold">Date From <span class="text-danger">*</span></label>
                    <input
                        id="payslip-date-from"
                        type="date"
                        name="date_from"
                        class="form-control"
                        value="{{ old('date_from', $payslip?->date_from?->format('Y-m-d') ?? now()->startOfMonth()->toDateString()) }}"
                        required
                    >
                </div>
                <div class="col-md-4">
                    <label for="payslip-date-to" class="form-label fw-semibold">Date To <span class="text-danger">*</span></label>
                    <input
                        id="payslip-date-to"
                        type="date"
                        name="date_to"
                        class="form-control"
                        value="{{ old('date_to', $payslip?->date_to?->format('Y-m-d') ?? now()->endOfMonth()->toDateString()) }}"
                        required
                    >
                </div>
                <div class="col-12">
                    <label for="payslip-notes" class="form-label fw-semibold">Notes</label>
                    <textarea id="payslip-notes" name="notes" rows="2" class="form-control" placeholder="Optional remarks or adjustment notes">{{ old('notes', $payslip?->notes ?? '') }}</textarea>
                </div>
            </div>

            @if($isEdit)
                <div class="row g-4 mt-1">
                    <div class="col-lg-6">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h5 class="h6 fw-bold mb-0">Earnings</h5>
                            <button type="button" class="btn btn-oh-light btn-sm" data-add-component="earnings">
                                <i class="bi bi-plus-lg"></i> Add Earning
                            </button>
                        </div>
                        <table class="loan-table">
                            <thead>
                                <tr>
                                    <th>Component Name</th>
                                    <th style="width: 150px;">Amount</th>
                                    <th style="width: 50px;"></th>
                                </tr>
                            </thead>
                            <tbody data-component-rows="earnings" data-next-index="{{ count($earningsRows) }}">
                                @foreach($earningsRows as $index => $row)
                                    <tr>
                                        <td>
                                            <input type="text" name="earnings[{{ $index }}][name]" class="form-control form-control-sm" value="{{ $row['name'] ?? '' }}">
                                        </td>
                                        <td>
                                            <input type="number" step="0.01" min="0" name="earnings[{{ $index }}][amount]" class="form-control form-control-sm text-end" value="{{ $row['amount'] ?? 0 }}">
                                        </td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-outline-danger btn-sm" data-remove-component aria-label="Remove earning row">&times;</button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="col-lg-6">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h5 class="h6 fw-bold mb-0">Deductions</h5>
                            <button type="button" class="btn btn-oh-light btn-sm" data-add-component="deductions">
                                <i class="bi bi-plus-lg"></i> Add Deduction
                            </button>
                        </div>
                        <table class="loan-table">
                            <thead>
                                <tr>
                                    <th>Component Name</th>
                                    <th style="width: 150px;">Amount</th>
                                    <th style="width: 50px;"></th>
                                </tr>
                            </thead>
                            <tbody data-component-rows="deductions" data-next-index="{{ count($deductionRows) }}">
                                @foreach($deductionRows as $index => $row)
                                    <tr>
                                        <td>
                                            <input type="text" name="deductions[{{ $index }}][name]" class="form-control form-control-sm" value="{{ $row['name'] ?? '' }}">
                                        </td>
                                        <td>
                                            <input type="number" step="0.01" min="0" name="deductions[{{ $index }}][amount]" class="form-control form-control-sm text-end" value="{{ $row['amount'] ?? 0 }}">
                                        </td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-outline-danger btn-sm" data-remove-component aria-label="Remove deduction row">&times;</button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="col-lg-6">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <div>
                                <h5 class="h6 fw-bold mb-0">Employer Contributions (CTC)</h5>
                                <div class="small text-muted">Gross Earning is calculated automatically from total earnings.</div>
                            </div>
                            <button type="button" class="btn btn-oh-light btn-sm" data-add-component="employer_contributions">
                                <i class="bi bi-plus-lg"></i> Add Contribution
                            </button>
                        </div>
                        <table class="loan-table">
                            <thead>
                                <tr>
                                    <th>Component Name</th>
                                    <th style="width: 150px;">Amount</th>
                                    <th style="width: 50px;"></th>
                                </tr>
                            </thead>
                            <tbody data-component-rows="employer_contributions" data-next-index="{{ count($employerRows) }}">
                                @foreach($employerRows as $index => $row)
                                    <tr>
                                        <td>
                                            <input type="text" name="employer_contributions[{{ $index }}][name]" class="form-control form-control-sm" value="{{ $row['name'] ?? '' }}">
                                        </td>
                                        <td>
                                            <input type="number" step="0.01" min="0" name="employer_contributions[{{ $index }}][amount]" class="form-control form-control-sm text-end" value="{{ $row['amount'] ?? 0 }}">
                                        </td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-outline-danger btn-sm" data-remove-component aria-label="Remove employer contribution row">&times;</button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="col-lg-6">
                        <h5 class="h6 fw-bold mb-2">Attendance Summary</h5>
                        <div class="row g-2">
                            @foreach($attendanceKeys as $attKey)
                                <div class="col-sm-6">
                                    <label class="form-label small fw-semibold mb-1">{{ $attKey }}</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        name="attendance[{{ $attKey }}]"
                                        class="form-control form-control-sm"
                                        value="{{ $attendanceData[$attKey] ?? '' }}"
                                    >
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endif

            <div class="mt-4 d-flex flex-wrap gap-2">
                @if($isEdit)
                    <button type="submit" name="action" value="save" class="btn btn-oh">Save</button>
                    <button type="submit" name="action" value="recompute" class="btn btn-outline-primary">Save &amp; Recompute</button>
                    <a href="{{ route('payroll.payslips.show', $payslip) }}" class="btn btn-oh-light">Cancel</a>
                @else
                    <button type="submit" name="action" value="draft" class="btn btn-oh-light">Save as Draft</button>
                    <button type="submit" name="action" value="compute" class="btn btn-oh">Save &amp; Compute</button>
                    <a href="{{ route('payroll.payslips.index') }}" class="btn btn-oh-light">Cancel</a>
                @endif
            </div>
        </form>
    </section>
@endsection

@if($isEdit)
@push('scripts')
<script>
    document.addEventListener('click', function (event) {
        const addBtn = event.target.closest('[data-add-component]');
        if (addBtn) {
            const key = addBtn.getAttribute('data-add-component');
            const tbody = document.querySelector('[data-component-rows="' + key + '"]');
            if (!tbody) return;

            const idx = parseInt(tbody.getAttribute('data-next-index') || '0', 10);
            tbody.setAttribute('data-next-index', String(idx + 1));

            const tr = document.createElement('tr');
            tr.innerHTML =
                '<td><input type="text" name="' + key + '[' + idx + '][name]" class="form-control form-control-sm" value=""></td>' +
                '<td><input type="number" step="0.01" min="0" name="' + key + '[' + idx + '][amount]" class="form-control form-control-sm text-end" value="0"></td>' +
                '<td class="text-center"><button type="button" class="btn btn-outline-danger btn-sm" data-remove-component aria-label="Remove row">&times;</button></td>';
            tbody.appendChild(tr);
            return;
        }

        const removeBtn = event.target.closest('[data-remove-component]');
        if (removeBtn) {
            const row = removeBtn.closest('tr');
            if (row) {
                row.remove();
            }
        }
    });
</script>
@endpush
@endif
