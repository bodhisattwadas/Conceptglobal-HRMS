@extends('layouts.app', ['heading' => 'Work From Home', 'subheading' => 'Edit Request'])

@section('content')
    @include('work-from-home._nav')

    @php
        $wfhUser = auth()->user();
        $wfhAccess = app(\App\Services\WorkFromHomeAccessService::class);
        $canManageAll = $canManageAll ?? ($wfhUser && $wfhAccess->canManageAll($wfhUser));
        $hasTeamOrAdminWfh = $wfhUser && $wfhUser->isSuperAdmin();
        $selectedEmployeeId = $canManageAll
            ? (int) old('employee_id', $requestModel->employee_id)
            : (int) ($employees->first()?->id ?? $requestModel->employee_id);
        $selectedEmployee = $employees->firstWhere('id', $selectedEmployeeId) ?? $employees->first();
        $selectedCompanyId = $canManageAll
            ? (int) old('company_id', $requestModel->company_id)
            : (int) ($selectedEmployee?->workInformation?->company_id ?? 0);
        $initialSpecificDates = collect($errors->any() ? old('specific_dates', []) : old('specific_dates', $requestModel->requested_dates ?? []))
            ->filter(fn ($d) => is_string($d) && trim($d) !== '')
            ->values()
            ->all();
        $initialQuota = $quotaSummaries[$selectedEmployeeId] ?? [
            'month' => $currentMonth ?? now()->format('Y-m'),
            'intimation_used' => 0,
            'approval_used' => 0,
            'used_total' => 0,
            'monthly_limit' => 4,
        ];
    @endphp

    <div class="oh-page-title">
        <h1>Work From Home / Edit</h1>
        <div class="small text-secondary">Status: {{ ucfirst(str_replace('_', ' ', $requestModel->status)) }}</div>
    </div>
    <form method="post" action="{{ route('work-from-home.requests.update', $requestModel) }}">
        @csrf
        @method('put')
        <div class="oh-actions">
            <div class="d-flex gap-2">
                <button class="btn btn-oh">Save</button>
                <a href="{{ $hasTeamOrAdminWfh ? route('work-from-home.requests.show', $requestModel) : route('work-from-home.my-requests') }}" class="btn btn-oh-light">Discard</a>
            </div>
            <div class="wfh-date-range-total" data-date-range-total>Total Days: <strong>0.00</strong></div>
            <div></div>
        </div>
        <div class="oh-pattern">
            <div class="oh-sheet">
                <div class="wfh-quota-band" data-quota-band>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="fw-bold text-purple">
                            Monthly WFH Quota ({{ $initialQuota['month'] }})
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <span class="wfh-quota-pill" data-quota-intimation>Intimation: {{ $initialQuota['intimation_used'] }}/2</span>
                            <span class="wfh-quota-pill" data-quota-approval>Prior Approval: {{ $initialQuota['approval_used'] }}/2</span>
                            <span class="wfh-quota-pill wfh-quota-pill-total" data-quota-total>Total: {{ $initialQuota['used_total'] }}/4</span>
                        </div>
                    </div>
                    <div class="small text-secondary mt-2">
                        Up to <strong>2 WFH days/month</strong> are accepted with intimation to your Sr. Manager.
                        For days <strong>3–4 in a month</strong>, <strong>Sr.Manager approval must be requested at least 2 working days before the WFH date.</strong>
                        More than <strong>4 WFH days/month</strong> are not entertained or approved. Saturdays and Sundays are excluded from WFH requests.
                    </div>
                </div>

                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Employee</label>
                        <select name="employee_id" class="form-select" required data-employee-select @disabled(! $canManageAll)>
                            @foreach ($employees as $employee)
                                <option value="{{ $employee->id }}" @selected($selectedEmployeeId === $employee->id)>{{ $employee->full_name }}{{ $employee->is_active ? '' : ' (Inactive)' }}</option>
                            @endforeach
                        </select>
                        @if(! $canManageAll)
                            <input type="hidden" name="employee_id" value="{{ $selectedEmployeeId }}">
                        @endif
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Company</label>
                        <select name="company_id" class="form-select" @disabled(! $canManageAll)>
                            @if($canManageAll || $companies->isEmpty())
                                <option value="">{{ $canManageAll ? 'Select company' : 'No company assigned' }}</option>
                            @endif
                            @foreach ($companies as $company)
                                <option value="{{ $company->id }}" @selected($selectedCompanyId === $company->id)>{{ $company->name }}</option>
                            @endforeach
                        </select>
                        @if(! $canManageAll)
                            <input type="hidden" name="company_id" value="{{ $selectedCompanyId ?: '' }}">
                        @endif
                    </div>

                    <div class="col-12">
                        <label class="form-label fw-bold">Specific Dates</label>
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <input type="text" class="form-control w-auto wfh-calendar-input" placeholder="Select weekday (YYYY-MM-DD)" autocomplete="off" data-specific-date-picker>
                            <button type="button" class="btn btn-oh-light" data-add-specific-date>
                                <i class="bi bi-plus-lg"></i> Add Date
                            </button>
                            <span class="small text-secondary">Add or remove specific WFH dates (Monday–Friday), or adjust the date range fallback below (Saturdays and Sundays are excluded).</span>
                        </div>
                        <div class="small text-danger mt-1 d-none" data-weekend-warning>Saturdays and Sundays are excluded from WFH requests.</div>
                        <div class="d-flex flex-wrap gap-2 mt-2" data-specific-dates-list>
                            @foreach ($initialSpecificDates as $dateItem)
                                <span class="wfh-date-chip" data-date-chip="{{ $dateItem }}">
                                    <span>{{ $dateItem }}</span>
                                    <button type="button" class="btn-close btn-close-sm" aria-label="Remove {{ $dateItem }}" data-remove-date="{{ $dateItem }}"></button>
                                    <input type="hidden" name="specific_dates[]" value="{{ $dateItem }}">
                                </span>
                            @endforeach
                        </div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-bold">From Date <span class="text-secondary fw-normal small">(Range Fallback)</span></label>
                        <input name="from_date" type="text" class="form-control wfh-calendar-input" placeholder="Select weekday (YYYY-MM-DD)" autocomplete="off" value="{{ old('from_date', $requestModel->from_date?->toDateString()) }}" data-from-date>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">To Date <span class="text-secondary fw-normal small">(Range Fallback)</span></label>
                        <input name="to_date" type="text" class="form-control wfh-calendar-input" placeholder="Select weekday (YYYY-MM-DD)" autocomplete="off" value="{{ old('to_date', $requestModel->to_date?->toDateString()) }}" data-to-date>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-bold">Reason / Work Plan</label>
                        <textarea name="description" rows="4" maxlength="2000" class="form-control" required>{{ old('description', $requestModel->description) }}</textarea>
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
        .wfh-quota-band { background: #f8f5fc; border: 1px solid #dfd3f2; margin-bottom: 18px; padding: 12px 14px; }
        .wfh-quota-pill { background: #fff; border: 1px solid #d0d5dd; border-radius: 3px; color: #344054; font-size: 12px; font-weight: 700; padding: 3px 8px; }
        .wfh-quota-pill-total { background: #7e57a3; border-color: #7e57a3; color: #fff; }
        .wfh-date-range-total { background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; font-weight: 800; padding: 5px 9px; }
        .wfh-date-chip { align-items: center; background: #ede9fe; border: 1px solid #c4b5fd; border-radius: 4px; color: #4c1d95; display: inline-flex; font-size: 13px; font-weight: 600; gap: 6px; padding: 4px 8px; }
        .wfh-calendar-input { background-color: #fff !important; cursor: pointer; }
        .flatpickr-day.selected, .flatpickr-day.selected:hover { background: #7e57a3; border-color: #7e57a3; }
        .flatpickr-day.flatpickr-disabled, .flatpickr-day.flatpickr-disabled:hover { background: #f1f5f9; color: #cbd5e1; cursor: not-allowed; text-decoration: line-through; }
    </style>
@endpush

@push('scripts')
    <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const quotaMap = @json($quotaSummaries);
            const employeeSelect = document.querySelector('[data-employee-select]');
            const quotaIntimation = document.querySelector('[data-quota-intimation]');
            const quotaApproval = document.querySelector('[data-quota-approval]');
            const quotaTotal = document.querySelector('[data-quota-total]');

            const picker = document.querySelector('[data-specific-date-picker]');
            const addBtn = document.querySelector('[data-add-specific-date]');
            const weekendWarning = document.querySelector('[data-weekend-warning]');
            const listEl = document.querySelector('[data-specific-dates-list]');
            const fromDate = document.querySelector('[data-from-date]');
            const toDate = document.querySelector('[data-to-date]');
            const totalValue = document.querySelector('[data-date-range-total] strong');

            function selectedSpecificDates() {
                return Array.from(listEl?.querySelectorAll('input[name="specific_dates[]"]') ?? [])
                    .map((input) => input.value)
                    .filter(Boolean);
            }

            function renderSpecificDates(dates) {
                if (!listEl) return;
                const uniqueSorted = Array.from(new Set(dates)).sort();
                listEl.innerHTML = '';
                uniqueSorted.forEach((dateStr) => {
                    const chip = document.createElement('span');
                    chip.className = 'wfh-date-chip';
                    chip.setAttribute('data-date-chip', dateStr);

                    const text = document.createElement('span');
                    text.textContent = dateStr;

                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'btn-close btn-close-sm';
                    btn.setAttribute('aria-label', 'Remove ' + dateStr);
                    btn.addEventListener('click', () => {
                        renderSpecificDates(selectedSpecificDates().filter((d) => d !== dateStr));
                    });

                    const hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = 'specific_dates[]';
                    hidden.value = dateStr;

                    chip.appendChild(text);
                    chip.appendChild(btn);
                    chip.appendChild(hidden);
                    listEl.appendChild(chip);
                });
                updateTotal();
            }

            listEl?.querySelectorAll('[data-remove-date]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const target = btn.getAttribute('data-remove-date');
                    renderSpecificDates(selectedSpecificDates().filter((d) => d !== target));
                });
            });

            function parseLocalDate(value) {
                if (!value) return null;
                const parts = value.split('-').map(Number);
                return parts.length === 3 && !parts.some(Number.isNaN) ? new Date(parts[0], parts[1] - 1, parts[2]) : null;
            }

            function isWeekendDate(date) {
                if (!date) return false;
                const day = date.getDay();
                return day === 0 || day === 6;
            }

            let specificCalendar = null;
            let toCalendar = null;

            if (typeof window.flatpickr === 'function') {
                const disableWeekends = [
                    function (date) {
                        return date.getDay() === 0 || date.getDay() === 6;
                    },
                ];

                if (picker) {
                    specificCalendar = window.flatpickr(picker, {
                        dateFormat: 'Y-m-d',
                        allowInput: false,
                        disable: disableWeekends,
                        onChange: function () {
                            weekendWarning?.classList.add('d-none');
                        },
                    });
                }

                if (toDate) {
                    toCalendar = window.flatpickr(toDate, {
                        dateFormat: 'Y-m-d',
                        allowInput: false,
                        disable: disableWeekends,
                        minDate: fromDate?.value || null,
                        defaultDate: toDate.value || null,
                        onChange: function () {
                            updateTotal();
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
                            if (toCalendar) {
                                toCalendar.set('minDate', dateStr || null);
                            }
                            updateTotal();
                        },
                    });
                }
            } else {
                [picker, fromDate, toDate].forEach((input) => {
                    if (input) input.type = 'date';
                });
            }

            addBtn?.addEventListener('click', () => {
                const value = picker?.value?.trim();
                if (!value) return;
                const parsed = parseLocalDate(value);
                if (isWeekendDate(parsed)) {
                    weekendWarning?.classList.remove('d-none');
                    return;
                }
                weekendWarning?.classList.add('d-none');
                renderSpecificDates([...selectedSpecificDates(), value]);
                if (specificCalendar) {
                    specificCalendar.clear();
                } else {
                    picker.value = '';
                }
            });

            function updateTotal() {
                const specific = selectedSpecificDates();
                if (specific.length > 0) {
                    totalValue.textContent = specific.length.toFixed(2);
                    return;
                }
                const start = parseLocalDate(fromDate?.value);
                const end = parseLocalDate(toDate?.value);
                if (!start || !end || end < start) {
                    totalValue.textContent = '0.00';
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
                totalValue.textContent = workingDays.toFixed(2);
            }

            function updateQuotaDisplay() {
                const empId = employeeSelect?.value;
                const quota = empId ? quotaMap[empId] : null;
                if (!quota) return;
                if (quotaIntimation) quotaIntimation.textContent = 'Intimation: ' + quota.intimation_used + '/2';
                if (quotaApproval) quotaApproval.textContent = 'Prior Approval: ' + quota.approval_used + '/2';
                if (quotaTotal) quotaTotal.textContent = 'Total: ' + quota.used_total + '/4';
            }

            employeeSelect?.addEventListener('change', updateQuotaDisplay);
            fromDate?.addEventListener('change', updateTotal);
            toDate?.addEventListener('change', updateTotal);
            updateTotal();
        });
    </script>
@endpush
