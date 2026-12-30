@extends('layouts.app', ['heading' => 'Leaves', 'subheading' => 'Edit Time Off'])

@section('content')
    @include('leaves._nav', ['appTitle' => 'Leaves'])

    @php
        $isSuperAdmin = $isSuperAdmin ?? (auth()->user()?->isSuperAdmin() ?? false);
        $selectedEmployeeId = $isSuperAdmin
            ? (int) old('employee_id', $leaveRequest->employee_id)
            : (int) ($employees->first()?->id ?? $leaveRequest->employee_id);
        $selectedEmployee = $employees->firstWhere('id', $selectedEmployeeId) ?? $employees->first();
        $selectedCompanyId = $isSuperAdmin
            ? (int) old('company_id', $leaveRequest->company_id)
            : (int) ($selectedEmployee?->workInformation?->company_id ?? 0);
        $selectedBalance = $employeeBalances[$selectedEmployeeId] ?? null;
    @endphp

    <div class="oh-page-title">
        <h1>My Time Off / Edit</h1>
        <div class="small text-secondary">Status: {{ ucfirst(str_replace('_', ' ', $leaveRequest->status)) }}</div>
    </div>
    <form method="post" action="{{ route('leaves.requests.update', $leaveRequest) }}">
        @csrf
        @method('put')
        <div class="oh-actions">
            <div class="d-flex gap-2">
                <button class="btn btn-oh">Save</button>
                <a href="{{ route('leaves.requests.show', $leaveRequest) }}" class="btn btn-oh-light">Discard</a>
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
                    Approved paid leave requests consume the selected employee yearly balance. Unpaid leave types do not consume paid leave entitlement. Saturdays and Sundays are excluded from leave requests.
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Employee</label>
                        <select name="employee_id" class="form-select" required data-employee-select @disabled(! $isSuperAdmin)>
                            @foreach ($employees as $employee)
                                @php($balance = $employeeBalances[$employee->id] ?? null)
                                <option
                                    value="{{ $employee->id }}"
                                    data-entitlement="{{ number_format((float) ($balance['entitlement'] ?? $settings->annual_leave_days), 2, '.', '') }}"
                                    data-used="{{ number_format((float) ($balance['used'] ?? 0), 2, '.', '') }}"
                                    data-remaining="{{ number_format((float) ($balance['remaining'] ?? $settings->annual_leave_days), 2, '.', '') }}"
                                    @selected($selectedEmployeeId === $employee->id)
                                >{{ $employee->full_name }}{{ $employee->is_active ? '' : ' (Inactive)' }}</option>
                            @endforeach
                        </select>
                        @if (! $isSuperAdmin)
                            <input type="hidden" name="employee_id" value="{{ $selectedEmployeeId }}">
                        @endif
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Time Off Type</label>
                        <select name="leave_type_id" class="form-select" required>
                            @foreach ($types as $type)
                                <option value="{{ $type->id }}" @selected((int) old('leave_type_id', $leaveRequest->leave_type_id) === $type->id)>{{ $type->name }}{{ $type->is_paid ? '' : ' (Unpaid)' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">From Date</label>
                        <input name="from_date" type="text" class="form-control leave-calendar-input" placeholder="Select weekday (YYYY-MM-DD)" autocomplete="off" value="{{ old('from_date', $leaveRequest->from_date?->toDateString()) }}" required data-from-date>
                        <div class="small text-danger mt-1 d-none" data-weekend-warning>Saturdays and Sundays are excluded from leave requests.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">To Date</label>
                        <input name="to_date" type="text" class="form-control leave-calendar-input" placeholder="Select weekday (YYYY-MM-DD)" autocomplete="off" value="{{ old('to_date', $leaveRequest->to_date?->toDateString()) }}" required data-to-date>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Company</label>
                        <select name="company_id" class="form-select" @disabled(! $isSuperAdmin)>
                            @if($isSuperAdmin || $companies->isEmpty())
                                <option value="">{{ $isSuperAdmin ? 'Select company' : 'No company assigned' }}</option>
                            @endif
                            @foreach ($companies as $company)
                                <option value="{{ $company->id }}" @selected($selectedCompanyId === $company->id)>{{ $company->name }}</option>
                            @endforeach
                        </select>
                        @if (! $isSuperAdmin)
                            <input type="hidden" name="company_id" value="{{ $selectedCompanyId ?: '' }}">
                        @endif
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-bold">Description</label>
                        <textarea name="description" rows="3" class="form-control">{{ old('description', $leaveRequest->description) }}</textarea>
                    </div>
                </div>
            </div>
        </div>
    </form>
@endsection

@push('styles')
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.css">
    <style>
        .content > section { padding-bottom: 0 !important; }
        .leave-policy-note { align-items: center; color: #475467; display: flex; flex-wrap: wrap; font-weight: 600; gap: 10px; }
        .leave-policy-note span { background: #f2f4f7; border: 1px solid #d0d5dd; padding: 5px 9px; }
        .leave-policy-note .leave-date-range-total { background: #fef3f2; border-color: #fecdca; color: #b42318; font-weight: 800; }
        .leave-policy-note .leave-date-range-total strong { color: #b42318; font-weight: 900; }
        .leave-alert { background: #fef3f2; border-bottom: 1px solid #fecdca; color: #b42318; padding: 10px 16px; }
        .leave-help-band { background: #f8fafc; border: 1px solid #dfe3e8; color: #475467; margin-bottom: 18px; padding: 10px 12px; }
        .leave-calendar-input { background-color: #fff !important; cursor: pointer; }
        .flatpickr-day.selected, .flatpickr-day.selected:hover { background: #7e57a3; border-color: #7e57a3; }
        .flatpickr-day.flatpickr-disabled, .flatpickr-day.flatpickr-disabled:hover { background: #f1f5f9; color: #cbd5e1; cursor: not-allowed; text-decoration: line-through; }
    </style>
@endpush

@push('scripts')
    <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const employeeSelect = document.querySelector('[data-employee-select]');
            const entitlement = document.querySelector('[data-balance-entitlement]');
            const used = document.querySelector('[data-balance-used]');
            const remaining = document.querySelector('[data-balance-remaining]');
            const fromDate = document.querySelector('[data-from-date]');
            const toDate = document.querySelector('[data-to-date]');
            const weekendWarning = document.querySelector('[data-weekend-warning]');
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

            function isWeekendDate(date) {
                if (!date) {
                    return false;
                }

                const day = date.getDay();
                return day === 0 || day === 6;
            }

            let toCalendar = null;

            if (typeof window.flatpickr === 'function') {
                const disableWeekends = [
                    function (date) {
                        return date.getDay() === 0 || date.getDay() === 6;
                    },
                ];

                if (toDate) {
                    toCalendar = window.flatpickr(toDate, {
                        dateFormat: 'Y-m-d',
                        allowInput: false,
                        disable: disableWeekends,
                        minDate: fromDate?.value || null,
                        defaultDate: toDate.value || null,
                        onChange: function () {
                            weekendWarning?.classList.add('d-none');
                            updateDateRangeTotal();
                        },
                    });
                }

                if (fromDate) {
                    window.flatpickr(fromDate, {
                        dateFormat: 'Y-m-d',
                        allowInput: false,
                        disable: disableWeekends,
                        defaultDate: fromDate.value || null,
                        onChange: function (_selectedDates, dateStr) {
                            weekendWarning?.classList.add('d-none');
                            if (toCalendar) {
                                toCalendar.set('minDate', dateStr || null);
                                if (toDate?.value && dateStr && toDate.value < dateStr) {
                                    toCalendar.clear();
                                }
                            }
                            updateDateRangeTotal();
                        },
                    });
                }
            } else {
                [fromDate, toDate].forEach((input) => {
                    if (input) {
                        input.type = 'date';
                    }
                });
            }

            function updateDateRangeTotal() {
                const start = parseLocalDate(fromDate?.value);
                const end = parseLocalDate(toDate?.value);

                if (isWeekendDate(start) || isWeekendDate(end)) {
                    weekendWarning?.classList.remove('d-none');
                } else {
                    weekendWarning?.classList.add('d-none');
                }

                if (!start || !end || end < start) {
                    if (dateRangeTotalValue) {
                        dateRangeTotalValue.textContent = '0.00';
                    }
                    return;
                }

                let workingDays = 0;
                const cursor = new Date(start.getFullYear(), start.getMonth(), start.getDate());
                while (cursor <= end) {
                    if (!isWeekendDate(cursor)) {
                        workingDays++;
                    }
                    cursor.setDate(cursor.getDate() + 1);
                }

                if (dateRangeTotalValue) {
                    dateRangeTotalValue.textContent = workingDays.toFixed(2);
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
