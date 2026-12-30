@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Deductions'])

@section('content')
    @include('payroll._nav')
    <div class="loan-title">Payroll Deductions (Leave Exhaustion &amp; Salary Debits)</div>

    <div class="px-3 mb-3">
        <div class="row g-3">
            <div class="col-md-4">
                <div class="card border-0 shadow-sm">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase">Pending Salary Debits</div>
                        <div class="h4 mb-0 mt-1 text-warning">Rs. {{ number_format($summary['pending_amount'], 2) }}</div>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card border-0 shadow-sm">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase">Applied in Payslips</div>
                        <div class="h4 mb-0 mt-1 text-danger">Rs. {{ number_format($summary['applied_amount'], 2) }}</div>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card border-0 shadow-sm">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase">Waived Deductions</div>
                        <div class="h4 mb-0 mt-1 text-secondary">Rs. {{ number_format($summary['waived_amount'], 2) }}</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if($canManageDeductions)
        <section class="loan-sheet mb-3" style="min-height: auto;">
            <h5 class="fw-bold mb-3">Record Salary Debit / Leave Exhaustion Deduction</h5>
            <form method="post" action="{{ route('payroll.deductions.store') }}" class="row g-3">
                @csrf
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Employee</label>
                    <select name="employee_id" class="form-select" required>
                        <option value="">Select Employee</option>
                        @foreach($employees as $emp)
                            <option value="{{ $emp->id }}" @selected((int) old('employee_id') === $emp->id)>{{ $emp->full_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold">Deduction Date</label>
                    <input type="date" name="deduction_date" class="form-control" value="{{ old('deduction_date', now()->toDateString()) }}" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold">Debit Days</label>
                    <input type="number" step="0.01" min="0.01" max="31" name="salary_debit_days" class="form-control" value="{{ old('salary_debit_days', '1') }}" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold">Source Type</label>
                    <select name="source_type" class="form-select" required>
                        <option value="leave_exhaustion" @selected(old('source_type') === 'leave_exhaustion')>Leave Exhaustion</option>
                        <option value="wfh_excess" @selected(old('source_type') === 'wfh_excess')>Excess WFH</option>
                        <option value="late_arrival" @selected(old('source_type') === 'late_arrival')>Late Arrival</option>
                        <option value="manual" @selected(old('source_type') === 'manual')>Manual</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold">Amount (Optional)</label>
                    <input type="number" step="0.01" min="0" name="amount" class="form-control" value="{{ old('amount') }}" placeholder="Auto from rate">
                </div>
                <div class="col-md-10">
                    <label class="form-label fw-semibold">Reason</label>
                    <input type="text" name="reason" class="form-control" value="{{ old('reason') }}" placeholder="Reason for salary debit" required>
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <button type="submit" class="btn btn-oh w-100">Record Deduction</button>
                </div>
            </form>
        </section>
    @endif

    <div class="px-3 py-2 bg-white border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
        <form method="get" action="{{ route('payroll.deductions.index') }}" class="d-flex gap-2 align-items-center flex-wrap">
            @if($isPayrollAdmin && $employees->isNotEmpty())
                <select name="employee_id" class="form-select form-select-sm" style="width: 200px;">
                    <option value="">All Employees</option>
                    @foreach($employees as $emp)
                        <option value="{{ $emp->id }}" @selected($employeeId === $emp->id)>{{ $emp->full_name }}</option>
                    @endforeach
                </select>
            @endif
            <input type="month" name="billing_month" class="form-control form-control-sm" style="width: 160px;" value="{{ $billingMonth }}">
            <select name="status" class="form-select form-select-sm" style="width: 140px;">
                <option value="">All Statuses</option>
                @foreach(['pending' => 'Pending', 'applied' => 'Applied', 'waived' => 'Waived', 'cancelled' => 'Cancelled'] as $key => $label)
                    <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
                @endforeach
            </select>
            <button type="submit" class="btn btn-oh btn-sm">Filter</button>
            <a href="{{ route('payroll.deductions.index') }}" class="btn btn-oh-light btn-sm">Reset</a>
        </form>
    </div>

    <table class="loan-table mt-2">
        <thead>
            <tr>
                <th>Date</th>
                <th>Month</th>
                <th>Employee</th>
                <th>Source</th>
                <th class="text-end">Leave Deducted</th>
                <th class="text-end">Debit Days</th>
                <th class="text-end">Daily Rate</th>
                <th class="text-end">Amount</th>
                <th>Status</th>
                <th>Payslip</th>
                <th>Reason</th>
                @if($canManageDeductions)
                    <th>Action</th>
                @endif
            </tr>
        </thead>
        <tbody>
        @forelse($deductions as $deduction)
            <tr>
                <td>{{ $deduction->deduction_date?->format('d/m/Y') }}</td>
                <td>{{ $deduction->billing_month }}</td>
                <td>{{ $deduction->employee?->full_name }}</td>
                <td>{{ str_replace('_', ' ', ucfirst($deduction->source_type)) }}</td>
                <td class="text-end">{{ number_format((float) $deduction->leave_deduction_days, 2) }}</td>
                <td class="text-end">{{ number_format((float) $deduction->salary_debit_days, 2) }}</td>
                <td class="text-end">{{ $deduction->currency_code }} {{ number_format((float) $deduction->daily_rate, 2) }}</td>
                <td class="text-end fw-semibold">{{ $deduction->currency_code }} {{ number_format((float) $deduction->amount, 2) }}</td>
                <td>
                    <span class="badge {{ $deduction->status === 'applied' ? 'bg-danger' : ($deduction->status === 'pending' ? 'bg-warning text-dark' : 'bg-secondary') }}">
                        {{ ucfirst($deduction->status) }}
                    </span>
                </td>
                <td>{{ $deduction->payslip?->reference ?? '-' }}</td>
                <td>{{ $deduction->reason }}</td>
                @if($canManageDeductions)
                    <td>
                        @if($deduction->status !== 'applied')
                            <div class="d-inline-flex gap-1 align-items-center">
                                @if($deduction->status === 'pending')
                                    <form method="post" action="{{ route('payroll.deductions.waive', $deduction) }}">
                                        @csrf
                                        <button type="submit" class="btn btn-oh-light btn-sm">Waive</button>
                                    </form>
                                @endif
                                @php
                                    $deleteConfirm = $deduction->source_type === 'late_arrival'
                                        ? 'Delete this late-arrival deduction permanently? Note: Waive suppresses future regeneration for the pair, while Delete removes the entry permanently.'
                                        : 'Delete this payroll deduction?';
                                @endphp
                                <form method="post" action="{{ route('payroll.deductions.destroy', $deduction) }}" onsubmit="return confirm(@js($deleteConfirm));">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                                </form>
                            </div>
                        @else
                            <span class="text-muted small">-</span>
                        @endif
                    </td>
                @endif
            </tr>
        @empty
            <tr><td colspan="{{ $canManageDeductions ? 12 : 11 }}" class="text-center py-4 text-muted">No payroll deductions found.</td></tr>
        @endforelse
        </tbody>
    </table>
    <div class="p-3">{{ $deductions->links() }}</div>
@endsection
