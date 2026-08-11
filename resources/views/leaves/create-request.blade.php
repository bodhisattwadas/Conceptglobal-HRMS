@extends('layouts.app', ['heading' => 'Leaves', 'subheading' => 'Create Time Off'])

@section('content')
    @include('leaves._nav', ['appTitle' => 'Leaves'])

    @php
        $selectedEmployeeId = (int) old('employee_id', $selectedEmployeeId ?? $employees->first()?->id);
        $selectedBalance = $employeeBalances[$selectedEmployeeId] ?? null;
    @endphp

    <div class="oh-page-title"><h1>My Time Off / New</h1></div>
    <form method="post" action="{{ route('leaves.requests.store') }}">
        @csrf
        <div class="oh-actions">
            <div class="d-flex gap-2">
                <button class="btn btn-oh">Save</button>
                <a href="{{ route('leaves.requests') }}" class="btn btn-oh-light">Discard</a>
            </div>
            <div class="leave-policy-note" data-leave-balance-summary>
                <span>Entitlement: <strong data-balance-entitlement>{{ number_format((float) ($selectedBalance['entitlement'] ?? $settings->annual_leave_days), 2) }}</strong></span>
                <span>Used: <strong data-balance-used>{{ number_format((float) ($selectedBalance['used'] ?? 0), 2) }}</strong></span>
                <span>Remaining: <strong data-balance-remaining>{{ number_format((float) ($selectedBalance['remaining'] ?? $settings->annual_leave_days), 2) }}</strong></span>
                <span class="leave-date-range-total" data-date-range-total>Total Days: <strong>0.00</strong></span>
            </div>
            <div></div>
        </div>
        @if ($errors->any())
            <div class="leave-alert">{{ $errors->first() }}</div>
        @endif
        <div class="oh-pattern">
            <div class="oh-sheet">
                <div class="leave-help-band">
                    Approved paid leave requests consume the selected employee yearly balance. Unpaid leave types do not consume paid leave entitlement.
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Employee</label>
                        <select name="employee_id" class="form-select" required data-employee-select>
                            @foreach ($employees as $employee)
                                @php($balance = $employeeBalances[$employee->id] ?? null)
                                <option
                                    value="{{ $employee->id }}"
                                    data-entitlement="{{ number_format((float) ($balance['entitlement'] ?? $settings->annual_leave_days), 2, '.', '') }}"
                                    data-used="{{ number_format((float) ($balance['used'] ?? 0), 2, '.', '') }}"
                                    data-remaining="{{ number_format((float) ($balance['remaining'] ?? $settings->annual_leave_days), 2, '.', '') }}"
                                    @selected((int) old('employee_id', $selectedEmployeeId) === $employee->id)
                                >{{ $employee->full_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Time Off Type</label>
                        <select name="leave_type_id" class="form-select" required>
                            @foreach ($types as $type)
                                <option value="{{ $type->id }}" @selected((int) old('leave_type_id') === $type->id)>{{ $type->name }}{{ $type->is_paid ? '' : ' (Unpaid)' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">From Date</label>
                        <input name="from_date" type="date" class="form-control" value="{{ old('from_date') }}" required data-from-date>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">To Date</label>
                        <input name="to_date" type="date" class="form-control" value="{{ old('to_date') }}" required data-to-date>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Company</label>
                        <select name="company_id" class="form-select">
                            <option value="">Select company</option>
                            @foreach ($companies as $company)
                                <option value="{{ $company->id }}" @selected((int) old('company_id') === $company->id)>{{ $company->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-bold">Description</label>
                        <textarea name="description" rows="3" class="form-control">{{ old('description') }}</textarea>
                    </div>
                </div>
            </div>
        </div>
    </form>
@endsection

@push('styles')
    <style>
        .content > section { padding-bottom: 0 !important; }
        .leave-policy-note { align-items: center; color: #475467; display: flex; flex-wrap: wrap; font-weight: 600; gap: 10px; }
        .leave-policy-note span { background: #f2f4f7; border: 1px solid #d0d5dd; padding: 5px 9px; }
        .leave-policy-note .leave-date-range-total { background: #fef3f2; border-color: #fecdca; color: #b42318; font-weight: 800; }
        .leave-policy-note .leave-date-range-total strong { color: #b42318; font-weight: 900; }
        .leave-alert { background: #fef3f2; border-bottom: 1px solid #fecdca; color: #b42318; padding: 10px 16px; }
        .leave-help-band { background: #f8fafc; border: 1px solid #dfe3e8; color: #475467; margin-bottom: 18px; padding: 10px 12px; }
    </style>
@endpush

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const employeeSelect = document.querySelector('[data-employee-select]');
            const entitlement = document.querySelector('[data-balance-entitlement]');
            const used = document.querySelector('[data-balance-used]');
            const remaining = document.querySelector('[data-balance-remaining]');
            const fromDate = document.querySelector('[data-from-date]');
            const toDate = document.querySelector('[data-to-date]');
            const dateRangeTotal = document.querySelector('[data-date-range-total]');
            const dateRangeTotalValue = dateRangeTotal?.querySelector('strong');

            function updateBalance() {
                const option = employeeSelect?.selectedOptions?.[0];
                if (!option) {
                    return;
                }

                entitlement.textContent = Number(option.dataset.entitlement || 0).toFixed(2);
                used.textContent = Number(option.dataset.used || 0).toFixed(2);
                remaining.textContent = Number(option.dataset.remaining || 0).toFixed(2);
            }

            function parseLocalDate(value) {
                if (!value) {
                    return null;
                }

                const parts = value.split('-').map(Number);
                if (parts.length !== 3 || parts.some(Number.isNaN)) {
                    return null;
                }

                return new Date(parts[0], parts[1] - 1, parts[2]);
            }

            function updateDateRangeTotal() {
                const start = parseLocalDate(fromDate?.value);
                const end = parseLocalDate(toDate?.value);

                if (!start || !end || end < start) {
                    if (dateRangeTotalValue) {
                        dateRangeTotalValue.textContent = '0.00';
                    }
                    return;
                }

                const millisecondsPerDay = 24 * 60 * 60 * 1000;
                const totalDays = Math.round((end - start) / millisecondsPerDay) + 1;

                if (dateRangeTotalValue) {
                    dateRangeTotalValue.textContent = totalDays.toFixed(2);
                }
            }

            employeeSelect?.addEventListener('change', updateBalance);
            fromDate?.addEventListener('change', updateDateRangeTotal);
            toDate?.addEventListener('change', updateDateRangeTotal);
            updateBalance();
            updateDateRangeTotal();
        });
    </script>
@endpush

