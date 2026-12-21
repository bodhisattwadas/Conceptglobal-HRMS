@php
    $payslip = $payslip ?? null;
    $isEdit = ($mode ?? 'create') === 'edit' && $payslip !== null;
    $snapshot = $snapshot ?? ($payslip?->calculation_snapshot ?? []);

    $companyData = array_merge([
        'name' => '',
        'address' => '',
        'logo_text' => '',
        'use_text_logo' => false,
    ], (array) ($snapshot['company'] ?? []));
    $oldCompany = old('company');
    if (is_array($oldCompany)) {
        $companyData = array_merge($companyData, $oldCompany);
    }

    $currencyData = array_merge([
        'code' => 'INR',
        'symbol' => 'Rs.',
    ], (array) ($snapshot['currency'] ?? []));
    $oldCurrency = old('currency');
    if (is_array($oldCurrency)) {
        $currencyData = array_merge($currencyData, $oldCurrency);
    }

    $periodData = array_merge([
        'title' => '',
        'from' => $payslip?->date_from?->format('d/m/Y') ?? '',
        'to' => $payslip?->date_to?->format('d/m/Y') ?? '',
        'fy_heading' => '',
    ], (array) ($snapshot['period'] ?? []));
    $oldPeriod = old('period');
    if (is_array($oldPeriod)) {
        $periodData = array_merge($periodData, $oldPeriod);
    }

    $defaultLeftDetails = [
        'Employee Name' => '',
        "Father's Name" => '',
        'PAN' => '',
        'PF A/c No' => '',
        'Designation' => '',
        'Gender' => '',
        'Address (Permanent)' => '',
        'E-Mail' => '',
        'Aadhaar No.' => '',
    ];
    $defaultRightDetails = [
        'Employee Code' => '',
        'DOJ' => '',
        'Bank A/c No.' => '',
        'ESI A/c No' => '',
        'Bank Name' => '',
        'Resignation Date' => '',
        'DOB' => '',
        'UAN' => '',
        'Mobile' => '',
    ];
    $employeeLeft = (array) old('employee_details.left', $snapshot['employee']['left'] ?? $defaultLeftDetails);
    $employeeRight = (array) old('employee_details.right', $snapshot['employee']['right'] ?? $defaultRightDetails);
    if ($employeeLeft === []) {
        $employeeLeft = $defaultLeftDetails;
    }
    if ($employeeRight === []) {
        $employeeRight = $defaultRightDetails;
    }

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
        'Timesheet Hours',
    ];

    $leaveRows = array_values((array) old('leave_rows', $snapshot['leave_rows'] ?? []));
    $earningsRows = array_values((array) old('earnings', $snapshot['earnings'] ?? []));
    $deductionRows = array_values((array) old('deductions', $snapshot['deductions'] ?? []));
    $rawEmployerRows = (array) old('employer_contributions', $snapshot['employer_contributions'] ?? []);
    $employerRows = array_values(array_filter(
        $rawEmployerRows,
        fn ($row): bool => is_array($row) && strtoupper(trim((string) ($row['name'] ?? ''))) !== 'GROSS EARNING'
    ));

    $totalsSnapshot = (array) ($snapshot['totals'] ?? []);
    $totalsBaseline = [
        'gross_earnings' => number_format((float) ($totalsSnapshot['gross_earnings'] ?? $payslip?->gross_earnings ?? 0), 2, '.', ''),
        'total_deductions' => number_format((float) ($totalsSnapshot['total_deductions'] ?? $payslip?->total_deductions ?? 0), 2, '.', ''),
        'net_pay' => number_format((float) ($totalsSnapshot['net_pay'] ?? $payslip?->net_pay ?? 0), 2, '.', ''),
        'net_pay_words' => (string) ($totalsSnapshot['net_pay_words'] ?? ''),
        'employer_contribution' => number_format((float) ($totalsSnapshot['employer_contribution'] ?? $payslip?->employer_contribution ?? 0), 2, '.', ''),
        'total_ctc' => number_format((float) ($totalsSnapshot['total_ctc'] ?? $payslip?->total_ctc ?? 0), 2, '.', ''),
        'total_ctc_words' => (string) ($totalsSnapshot['total_ctc_words'] ?? ''),
    ];
    $totalsData = array_merge($totalsBaseline, (array) old('totals', []));
    $totalsManual = (array) old('totals_manual', []);

    $miscRows = array_values((array) old('miscellaneous', $snapshot['miscellaneous'] ?? [
        ['label' => 'MONTHLY CTC', 'amount' => (float) ($totalsBaseline['total_ctc'] ?? 0)],
        ['label' => 'NET PAY OUT', 'amount' => (float) ($totalsBaseline['net_pay'] ?? 0)],
    ]));
    $isMiscManual = (bool) old('miscellaneous_manual', $snapshot['meta']['miscellaneous_manual'] ?? false);

    $ytdEarningsRows = array_values((array) old('ytd_earnings', $snapshot['ytd_earnings'] ?? []));
    $ytdDeductionRows = array_values((array) old('ytd_deductions', $snapshot['ytd_deductions'] ?? []));
    $ytdTotalsSnapshot = (array) ($snapshot['ytd_totals'] ?? []);
    $ytdTotalsBaseline = [
        'gross_earnings' => number_format((float) ($ytdTotalsSnapshot['gross_earnings'] ?? 0), 2, '.', ''),
        'gross_deductions' => number_format((float) ($ytdTotalsSnapshot['gross_deductions'] ?? 0), 2, '.', ''),
        'net_pay' => number_format((float) ($ytdTotalsSnapshot['net_pay'] ?? 0), 2, '.', ''),
        'net_pay_words' => (string) ($ytdTotalsSnapshot['net_pay_words'] ?? ''),
    ];
    $ytdTotalsData = array_merge($ytdTotalsBaseline, (array) old('ytd_totals', []));
    $ytdTotalsManual = (array) old('ytd_totals_manual', []);
    $isYtdManual = (bool) old('ytd_manual', $snapshot['meta']['ytd_manual'] ?? false);

    $footerText = (string) old('footer', $snapshot['footer'] ?? 'This is a computer generated payslip, does not require signature.');
    $isEmployeeDetailsManual = (bool) old('employee_details_manual', false);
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
                        Batch: {{ $payslip->batch?->name ?? 'Standalone' }} &bull; Every payslip field below is editable.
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

        <form method="post" action="{{ $isEdit ? route('payroll.payslips.update', $payslip) : route('payroll.payslips.store') }}" id="payslip-editor-form">
            @csrf
            @if($isEdit)
                @method('PUT')
                <input type="hidden" name="batch_submitted" value="1">
                <input type="hidden" name="components_submitted" value="1">
                <input type="hidden" name="leave_rows_submitted" value="1">
                <input type="hidden" name="miscellaneous_submitted" value="1">
                <input type="hidden" name="miscellaneous_manual" id="miscellaneous-manual-flag" value="{{ $isMiscManual ? '1' : '0' }}">
                <input type="hidden" name="ytd_submitted" value="1">
                <input type="hidden" name="ytd_manual" id="ytd-manual-flag" value="{{ $isYtdManual ? '1' : '0' }}">
                <input type="hidden" name="employee_details_manual" id="employee-details-manual-flag" value="{{ $isEmployeeDetailsManual ? '1' : '0' }}">
            @endif

            <div class="card border mb-4">
                <div class="card-header bg-light fw-bold">1. Payslip Record &amp; Period</div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="payslip-employee-id" class="form-label fw-semibold">Employee <span class="text-danger">*</span></label>
                            <select id="payslip-employee-id" name="employee_id" class="form-select" required>
                                <option value="">Select Employee</option>
                                @foreach($employees as $emp)
                                    <option value="{{ $emp->id }}" @selected((int) old('employee_id', $payslip?->employee_id ?? request('employee_id')) === $emp->id)>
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
                                    <option value="{{ $batchOption->id }}" @selected((int) old('payroll_payslip_batch_id', $payslip?->payroll_payslip_batch_id ?? request('payroll_payslip_batch_id')) === $batchOption->id)>
                                        {{ $batchOption->name }} ({{ $batchOption->date_from?->format('d/m/Y') }} - {{ $batchOption->date_to?->format('d/m/Y') }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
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
                        @if($isEdit)
                            <div class="col-md-2">
                                <label for="payslip-currency-code" class="form-label fw-semibold">Currency Code</label>
                                <input id="payslip-currency-code" type="text" name="currency[code]" class="form-control" value="{{ $currencyData['code'] ?? 'INR' }}">
                            </div>
                            <div class="col-md-2">
                                <label for="payslip-currency-symbol" class="form-label fw-semibold">Currency Symbol</label>
                                <input id="payslip-currency-symbol" type="text" name="currency[symbol]" class="form-control" value="{{ $currencyData['symbol'] ?? 'Rs.' }}">
                            </div>
                            <div class="col-md-6">
                                <label for="payslip-period-title" class="form-label fw-semibold">Payslip Heading</label>
                                <input id="payslip-period-title" type="text" name="period[title]" class="form-control period-auto-input" data-period-manual="0" value="{{ $periodData['title'] ?? '' }}">
                            </div>
                            <div class="col-md-3">
                                <label for="payslip-period-from" class="form-label fw-semibold">Display From</label>
                                <input id="payslip-period-from" type="text" name="period[from]" class="form-control period-auto-input" data-period-manual="0" value="{{ $periodData['from'] ?? '' }}">
                            </div>
                            <div class="col-md-3">
                                <label for="payslip-period-to" class="form-label fw-semibold">Display To</label>
                                <input id="payslip-period-to" type="text" name="period[to]" class="form-control period-auto-input" data-period-manual="0" value="{{ $periodData['to'] ?? '' }}">
                            </div>
                        @endif
                        <div class="col-12">
                            <label for="payslip-notes" class="form-label fw-semibold">Notes</label>
                            <textarea id="payslip-notes" name="notes" rows="2" class="form-control" placeholder="Optional remarks or adjustment notes">{{ old('notes', $payslip?->notes ?? '') }}</textarea>
                        </div>
                    </div>
                </div>
            </div>

            @if($isEdit)
                <div class="card border mb-4">
                    <div class="card-header bg-light fw-bold">2. Company Header &amp; Footer</div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-5">
                                <label for="payslip-company-name" class="form-label fw-semibold">Company Name</label>
                                <input id="payslip-company-name" type="text" name="company[name]" class="form-control" value="{{ $companyData['name'] ?? '' }}">
                            </div>
                            <div class="col-md-5">
                                <label for="payslip-company-address" class="form-label fw-semibold">Company Address</label>
                                <input id="payslip-company-address" type="text" name="company[address]" class="form-control" value="{{ $companyData['address'] ?? '' }}">
                            </div>
                            <div class="col-md-2">
                                <label for="payslip-company-logo-text" class="form-label fw-semibold">Logo Text</label>
                                <input id="payslip-company-logo-text" type="text" name="company[logo_text]" class="form-control" value="{{ $companyData['logo_text'] ?? '' }}">
                            </div>
                            <div class="col-md-8">
                                <label for="payslip-footer" class="form-label fw-semibold">Footer Notice</label>
                                <input id="payslip-footer" type="text" name="footer" class="form-control" value="{{ $footerText }}">
                            </div>
                            <div class="col-md-4 d-flex align-items-end">
                                <div class="form-check mb-2">
                                    <input type="hidden" name="company[use_text_logo]" value="0">
                                    <input
                                        id="payslip-use-text-logo"
                                        type="checkbox"
                                        name="company[use_text_logo]"
                                        value="1"
                                        class="form-check-input"
                                        @checked(! empty($companyData['use_text_logo']))
                                    >
                                    <label for="payslip-use-text-logo" class="form-check-label small fw-semibold">
                                        Use Logo Text instead of company image
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card border mb-4">
                    <div class="card-header bg-light fw-bold">3. Employee Details</div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-lg-6">
                                <div class="row g-2">
                                    @foreach($employeeLeft as $label => $value)
                                        <div class="col-sm-6">
                                            <label class="form-label small fw-semibold mb-1">{{ $label }}</label>
                                            <input
                                                type="text"
                                                name="employee_details[left][{{ $label }}]"
                                                class="form-control form-control-sm employee-detail-input"
                                                value="{{ $value }}"
                                            >
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                            <div class="col-lg-6">
                                <div class="row g-2">
                                    @foreach($employeeRight as $label => $value)
                                        <div class="col-sm-6">
                                            <label class="form-label small fw-semibold mb-1">{{ $label }}</label>
                                            <input
                                                type="text"
                                                name="employee_details[right][{{ $label }}]"
                                                class="form-control form-control-sm employee-detail-input"
                                                value="{{ $value }}"
                                            >
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card border mb-4">
                    <div class="card-header bg-light fw-bold">4. Attendance Summary</div>
                    <div class="card-body">
                        <div class="row g-2">
                            @foreach($attendanceKeys as $attKey)
                                <div class="col-md-3 col-sm-6">
                                    <label class="form-label small fw-semibold mb-1">{{ $attKey }}</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        name="attendance[{{ $attKey }}]"
                                        class="form-control form-control-sm"
                                        value="{{ $attendanceData[$attKey] ?? '' }}"
                                        placeholder="{{ $attKey === 'Timesheet Hours' ? 'Optional' : '0' }}"
                                    >
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>

                <div class="card border mb-4">
                    <div class="card-header bg-light d-flex justify-content-between align-items-center">
                        <span class="fw-bold">5. Leave Summary</span>
                        <button type="button" class="btn btn-oh-light btn-sm" id="add-leave-row-btn">
                            <i class="bi bi-plus-lg"></i> Add Leave Row
                        </button>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="loan-table mb-0">
                                <thead>
                                    <tr>
                                        <th>Leave Type</th>
                                        <th style="width: 115px;">Eligible</th>
                                        <th style="width: 120px;">Carried Forward</th>
                                        <th style="width: 115px;">Availed</th>
                                        <th style="width: 115px;">Previous Used</th>
                                        <th style="width: 115px;">Total Availed</th>
                                        <th style="width: 120px;">Closing Balance</th>
                                        <th style="width: 50px;"></th>
                                    </tr>
                                </thead>
                                <tbody id="leave-rows-body" data-next-index="{{ count($leaveRows) }}">
                                    @foreach($leaveRows as $index => $row)
                                        <tr data-leave-row>
                                            <td><input type="text" name="leave_rows[{{ $index }}][type]" class="form-control form-control-sm" value="{{ $row['type'] ?? '' }}"></td>
                                            <td><input type="number" step="0.01" min="0" name="leave_rows[{{ $index }}][eligible]" class="form-control form-control-sm text-end leave-calc-input" data-leave-field="eligible" value="{{ $row['eligible'] ?? 0 }}"></td>
                                            <td><input type="number" step="0.01" min="0" name="leave_rows[{{ $index }}][carried_forward]" class="form-control form-control-sm text-end leave-calc-input" data-leave-field="carried_forward" value="{{ $row['carried_forward'] ?? 0 }}"></td>
                                            <td><input type="number" step="0.01" min="0" name="leave_rows[{{ $index }}][availed]" class="form-control form-control-sm text-end leave-calc-input" data-leave-field="availed" value="{{ $row['availed'] ?? 0 }}"></td>
                                            <td><input type="number" step="0.01" min="0" name="leave_rows[{{ $index }}][previous_used]" class="form-control form-control-sm text-end leave-calc-input" data-leave-field="previous_used" value="{{ $row['previous_used'] ?? 0 }}"></td>
                                            <td><input type="number" step="0.01" min="0" name="leave_rows[{{ $index }}][total_availed]" class="form-control form-control-sm text-end leave-derived-input" data-leave-field="total_availed" data-leave-manual="0" value="{{ $row['total_availed'] ?? 0 }}"></td>
                                            <td><input type="number" step="0.01" min="0" name="leave_rows[{{ $index }}][closing_balance]" class="form-control form-control-sm text-end leave-derived-input" data-leave-field="closing_balance" data-leave-manual="0" value="{{ $row['closing_balance'] ?? 0 }}"></td>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-outline-danger btn-sm" data-remove-row aria-label="Remove leave row">&times;</button>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="card border mb-4">
                    <div class="card-header bg-light fw-bold">6. Earnings, Deductions &amp; Pay Totals</div>
                    <div class="card-body">
                        <div class="row g-4">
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
                                                    <input type="number" step="0.01" min="0" name="earnings[{{ $index }}][amount]" class="form-control form-control-sm text-end component-amount-input" data-component-group="earnings" value="{{ $row['amount'] ?? 0 }}">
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
                                                    <input type="number" step="0.01" min="0" name="deductions[{{ $index }}][amount]" class="form-control form-control-sm text-end component-amount-input" data-component-group="deductions" value="{{ $row['amount'] ?? 0 }}">
                                                </td>
                                                <td class="text-center">
                                                    <button type="button" class="btn btn-outline-danger btn-sm" data-remove-component aria-label="Remove deduction row">&times;</button>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div class="row g-3 mt-2 pt-3 border-top">
                            @foreach(['gross_earnings', 'total_deductions', 'net_pay', 'net_pay_words', 'employer_contribution', 'total_ctc', 'total_ctc_words'] as $totalKey)
                                <input type="hidden" name="totals_baseline[{{ $totalKey }}]" value="{{ $totalsBaseline[$totalKey] }}">
                                <input type="hidden" name="totals_manual[{{ $totalKey }}]" id="totals-manual-{{ $totalKey }}" value="{{ ! empty($totalsManual[$totalKey]) ? '1' : '0' }}">
                            @endforeach
                            <div class="col-md-3">
                                <label for="totals-gross-earnings" class="form-label small fw-semibold mb-1">Total Earnings (Gross)</label>
                                <input id="totals-gross-earnings" type="number" step="0.01" name="totals[gross_earnings]" class="form-control form-control-sm text-end total-override-input" data-total-key="gross_earnings" value="{{ $totalsData['gross_earnings'] }}">
                            </div>
                            <div class="col-md-3">
                                <label for="totals-total-deductions" class="form-label small fw-semibold mb-1">Total Deductions</label>
                                <input id="totals-total-deductions" type="number" step="0.01" name="totals[total_deductions]" class="form-control form-control-sm text-end total-override-input" data-total-key="total_deductions" value="{{ $totalsData['total_deductions'] }}">
                            </div>
                            <div class="col-md-3">
                                <label for="totals-net-pay" class="form-label small fw-semibold mb-1">Net Pay</label>
                                <input id="totals-net-pay" type="number" step="0.01" name="totals[net_pay]" class="form-control form-control-sm text-end fw-bold total-override-input" data-total-key="net_pay" value="{{ $totalsData['net_pay'] }}">
                            </div>
                            <div class="col-md-3">
                                <label for="totals-net-pay-words" class="form-label small fw-semibold mb-1">Net Pay In Words</label>
                                <input id="totals-net-pay-words" type="text" name="totals[net_pay_words]" class="form-control form-control-sm total-override-input" data-total-key="net_pay_words" value="{{ $totalsData['net_pay_words'] }}">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card border mb-4">
                    <div class="card-header bg-light fw-bold">7. Employer Contributions (CTC) &amp; Miscellaneous Information</div>
                    <div class="card-body">
                        <div class="row g-4">
                            <div class="col-lg-6">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <div>
                                        <h5 class="h6 fw-bold mb-0">Employer Contributions (CTC)</h5>
                                        <div class="small text-muted">Gross Earning row updates automatically from Total Earnings.</div>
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
                                                    <input type="number" step="0.01" min="0" name="employer_contributions[{{ $index }}][amount]" class="form-control form-control-sm text-end component-amount-input" data-component-group="employer_contributions" value="{{ $row['amount'] ?? 0 }}">
                                                </td>
                                                <td class="text-center">
                                                    <button type="button" class="btn btn-outline-danger btn-sm" data-remove-component aria-label="Remove employer contribution row">&times;</button>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>

                                <div class="row g-2 mt-2">
                                    <div class="col-sm-4">
                                        <label for="totals-employer-contribution" class="form-label small fw-semibold mb-1">Employer Total</label>
                                        <input id="totals-employer-contribution" type="number" step="0.01" name="totals[employer_contribution]" class="form-control form-control-sm text-end total-override-input" data-total-key="employer_contribution" value="{{ $totalsData['employer_contribution'] }}">
                                    </div>
                                    <div class="col-sm-4">
                                        <label for="totals-total-ctc" class="form-label small fw-semibold mb-1">Total CTC</label>
                                        <input id="totals-total-ctc" type="number" step="0.01" name="totals[total_ctc]" class="form-control form-control-sm text-end fw-bold total-override-input" data-total-key="total_ctc" value="{{ $totalsData['total_ctc'] }}">
                                    </div>
                                    <div class="col-sm-4">
                                        <label for="totals-total-ctc-words" class="form-label small fw-semibold mb-1">Total CTC In Words</label>
                                        <input id="totals-total-ctc-words" type="text" name="totals[total_ctc_words]" class="form-control form-control-sm total-override-input" data-total-key="total_ctc_words" value="{{ $totalsData['total_ctc_words'] }}">
                                    </div>
                                </div>
                            </div>

                            <div class="col-lg-6">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <div>
                                        <h5 class="h6 fw-bold mb-0">Miscellaneous Information</h5>
                                        <div class="small text-muted">Syncs with Total CTC &amp; Net Pay until manually modified.</div>
                                    </div>
                                    <button type="button" class="btn btn-oh-light btn-sm" id="add-misc-row-btn">
                                        <i class="bi bi-plus-lg"></i> Add Info Row
                                    </button>
                                </div>
                                <table class="loan-table">
                                    <thead>
                                        <tr>
                                            <th>Label</th>
                                            <th style="width: 150px;">Amount</th>
                                            <th style="width: 50px;"></th>
                                        </tr>
                                    </thead>
                                    <tbody id="misc-rows-body" data-next-index="{{ count($miscRows) }}">
                                        @foreach($miscRows as $index => $row)
                                            <tr>
                                                <td>
                                                    <input type="text" name="miscellaneous[{{ $index }}][label]" class="form-control form-control-sm misc-input" value="{{ $row['label'] ?? '' }}">
                                                </td>
                                                <td>
                                                    <input type="number" step="0.01" name="miscellaneous[{{ $index }}][amount]" class="form-control form-control-sm text-end misc-input misc-amount-input" data-misc-label="{{ strtoupper(trim((string) ($row['label'] ?? ''))) }}" value="{{ number_format((float) ($row['amount'] ?? 0), 2, '.', '') }}">
                                                </td>
                                                <td class="text-center">
                                                    <button type="button" class="btn btn-outline-danger btn-sm" data-remove-misc-row aria-label="Remove miscellaneous row">&times;</button>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card border mb-4">
                    <div class="card-header bg-light fw-bold">8. Year-to-Date (YTD) Summary</div>
                    <div class="card-body">
                        <div class="mb-3">
                            <label for="payslip-fy-heading" class="form-label fw-semibold">YTD / Financial Period Heading</label>
                            <input id="payslip-fy-heading" type="text" name="period[fy_heading]" class="form-control ytd-input" value="{{ $periodData['fy_heading'] ?? '' }}">
                        </div>
                        <div class="row g-4">
                            <div class="col-lg-6">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <h5 class="h6 fw-bold mb-0">YTD Earnings</h5>
                                    <button type="button" class="btn btn-oh-light btn-sm" data-add-component="ytd_earnings">
                                        <i class="bi bi-plus-lg"></i> Add YTD Earning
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
                                    <tbody data-component-rows="ytd_earnings" data-next-index="{{ count($ytdEarningsRows) }}">
                                        @foreach($ytdEarningsRows as $index => $row)
                                            <tr>
                                                <td>
                                                    <input type="text" name="ytd_earnings[{{ $index }}][name]" class="form-control form-control-sm ytd-input" value="{{ $row['name'] ?? '' }}">
                                                </td>
                                                <td>
                                                    <input type="number" step="0.01" min="0" name="ytd_earnings[{{ $index }}][amount]" class="form-control form-control-sm text-end ytd-input ytd-amount-input" data-ytd-group="ytd_earnings" value="{{ $row['amount'] ?? 0 }}">
                                                </td>
                                                <td class="text-center">
                                                    <button type="button" class="btn btn-outline-danger btn-sm" data-remove-component data-ytd-remove aria-label="Remove YTD earning row">&times;</button>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>

                            <div class="col-lg-6">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <h5 class="h6 fw-bold mb-0">YTD Deductions</h5>
                                    <button type="button" class="btn btn-oh-light btn-sm" data-add-component="ytd_deductions">
                                        <i class="bi bi-plus-lg"></i> Add YTD Deduction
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
                                    <tbody data-component-rows="ytd_deductions" data-next-index="{{ count($ytdDeductionRows) }}">
                                        @foreach($ytdDeductionRows as $index => $row)
                                            <tr>
                                                <td>
                                                    <input type="text" name="ytd_deductions[{{ $index }}][name]" class="form-control form-control-sm ytd-input" value="{{ $row['name'] ?? '' }}">
                                                </td>
                                                <td>
                                                    <input type="number" step="0.01" min="0" name="ytd_deductions[{{ $index }}][amount]" class="form-control form-control-sm text-end ytd-input ytd-amount-input" data-ytd-group="ytd_deductions" value="{{ $row['amount'] ?? 0 }}">
                                                </td>
                                                <td class="text-center">
                                                    <button type="button" class="btn btn-outline-danger btn-sm" data-remove-component data-ytd-remove aria-label="Remove YTD deduction row">&times;</button>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div class="row g-3 mt-2 pt-3 border-top">
                            @foreach(['gross_earnings', 'gross_deductions', 'net_pay', 'net_pay_words'] as $ytdKey)
                                <input type="hidden" name="ytd_totals_baseline[{{ $ytdKey }}]" value="{{ $ytdTotalsBaseline[$ytdKey] }}">
                                <input type="hidden" name="ytd_totals_manual[{{ $ytdKey }}]" id="ytd-totals-manual-{{ $ytdKey }}" value="{{ ! empty($ytdTotalsManual[$ytdKey]) ? '1' : '0' }}">
                            @endforeach
                            <div class="col-md-3">
                                <label for="ytd-gross-earnings" class="form-label small fw-semibold mb-1">YTD Gross Earnings</label>
                                <input id="ytd-gross-earnings" type="number" step="0.01" name="ytd_totals[gross_earnings]" class="form-control form-control-sm text-end ytd-input ytd-total-override-input" data-ytd-total-key="gross_earnings" value="{{ $ytdTotalsData['gross_earnings'] }}">
                            </div>
                            <div class="col-md-3">
                                <label for="ytd-gross-deductions" class="form-label small fw-semibold mb-1">YTD Gross Deductions</label>
                                <input id="ytd-gross-deductions" type="number" step="0.01" name="ytd_totals[gross_deductions]" class="form-control form-control-sm text-end ytd-input ytd-total-override-input" data-ytd-total-key="gross_deductions" value="{{ $ytdTotalsData['gross_deductions'] }}">
                            </div>
                            <div class="col-md-3">
                                <label for="ytd-net-pay" class="form-label small fw-semibold mb-1">YTD Net Pay</label>
                                <input id="ytd-net-pay" type="number" step="0.01" name="ytd_totals[net_pay]" class="form-control form-control-sm text-end fw-bold ytd-input ytd-total-override-input" data-ytd-total-key="net_pay" value="{{ $ytdTotalsData['net_pay'] }}">
                            </div>
                            <div class="col-md-3">
                                <label for="ytd-net-pay-words" class="form-label small fw-semibold mb-1">YTD Net Pay In Words</label>
                                <input id="ytd-net-pay-words" type="text" name="ytd_totals[net_pay_words]" class="form-control form-control-sm ytd-input ytd-total-override-input" data-ytd-total-key="net_pay_words" value="{{ $ytdTotalsData['net_pay_words'] }}">
                            </div>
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
                    <button type="submit" name="action" value="compute_edit" class="btn btn-outline-primary">Save, Compute &amp; Edit All Fields</button>
                    <a href="{{ route('payroll.payslips.index') }}" class="btn btn-oh-light">Cancel</a>
                @endif
            </div>
        </form>
    </section>
@endsection

@if($isEdit)
@push('scripts')
<script>
    (function () {
        const ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        const tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

        function convertNumberToWords(n) {
            const parts = [];
            const units = [
                [10000000, 'Crore'],
                [100000, 'Lakh'],
                [1000, 'Thousand'],
                [100, 'Hundred'],
            ];
            for (const [val, label] of units) {
                if (n >= val) {
                    parts.push(convertNumberToWords(Math.floor(n / val)) + ' ' + label);
                    n %= val;
                }
            }
            if (n >= 20) {
                parts.push(tens[Math.floor(n / 10)]);
                n %= 10;
            }
            if (n > 0) {
                parts.push(ones[n]);
            }
            return parts.join(' ');
        }

        function amountInWords(amount) {
            const normalized = Math.round((parseFloat(amount) || 0) * 100) / 100;
            if (normalized === 0) return 'Zero Only';
            const isNeg = normalized < 0;
            const totalPaise = Math.round(Math.abs(normalized) * 100);
            const rupees = Math.floor(totalPaise / 100);
            const paise = totalPaise % 100;
            const parts = [];
            if (rupees > 0) parts.push(convertNumberToWords(rupees).trim());
            if (paise > 0) {
                const pw = convertNumberToWords(paise).trim() + ' Paise';
                parts.push(rupees > 0 ? 'and ' + pw : pw);
            }
            return (isNeg ? 'Minus ' : '') + parts.join(' ') + ' Only';
        }

        function sumGroup(group) {
            let sum = 0;
            document.querySelectorAll('[data-component-rows="' + group + '"] input[type="number"]').forEach((input) => {
                sum += parseFloat(input.value) || 0;
            });
            return Math.round(sum * 100) / 100;
        }

        function syncTotalsFromComponents() {
            const gross = sumGroup('earnings');
            const ded = sumGroup('deductions');
            const empContrib = sumGroup('employer_contributions');

            const isManual = (key) => {
                const flag = document.getElementById('totals-manual-' + key);
                return flag && flag.value === '1';
            };
            const getNum = (id) => parseFloat(document.getElementById(id)?.value) || 0;

            if (!isManual('gross_earnings')) {
                const el = document.getElementById('totals-gross-earnings');
                if (el) el.value = gross.toFixed(2);
            }
            if (!isManual('total_deductions')) {
                const el = document.getElementById('totals-total-deductions');
                if (el) el.value = ded.toFixed(2);
            }
            if (!isManual('employer_contribution')) {
                const el = document.getElementById('totals-employer-contribution');
                if (el) el.value = empContrib.toFixed(2);
            }

            const finalGross = getNum('totals-gross-earnings');
            const finalDed = getNum('totals-total-deductions');
            const finalEmpContrib = getNum('totals-employer-contribution');

            if (!isManual('net_pay')) {
                const el = document.getElementById('totals-net-pay');
                if (el) el.value = (Math.round((finalGross - finalDed) * 100) / 100).toFixed(2);
            }
            if (!isManual('total_ctc')) {
                const el = document.getElementById('totals-total-ctc');
                if (el) el.value = (Math.round((finalGross + finalEmpContrib) * 100) / 100).toFixed(2);
            }

            const finalNet = getNum('totals-net-pay');
            const finalCtc = getNum('totals-total-ctc');

            if (!isManual('net_pay_words')) {
                const el = document.getElementById('totals-net-pay-words');
                if (el) el.value = amountInWords(finalNet);
            }
            if (!isManual('total_ctc_words')) {
                const el = document.getElementById('totals-total-ctc-words');
                if (el) el.value = amountInWords(finalCtc);
            }

            const miscManualFlag = document.getElementById('miscellaneous-manual-flag');
            if (miscManualFlag && miscManualFlag.value !== '1') {
                document.querySelectorAll('.misc-amount-input').forEach((input) => {
                    const label = input.getAttribute('data-misc-label') || '';
                    if (label === 'MONTHLY CTC') input.value = finalCtc.toFixed(2);
                    if (label === 'NET PAY OUT') input.value = finalNet.toFixed(2);
                });
            }
        }

        function syncYtdTotals() {
            const ytdGross = sumGroup('ytd_earnings');
            const ytdDed = sumGroup('ytd_deductions');
            const isManual = (key) => {
                const flag = document.getElementById('ytd-totals-manual-' + key);
                return flag && flag.value === '1';
            };
            const getNum = (id) => parseFloat(document.getElementById(id)?.value) || 0;

            if (!isManual('gross_earnings')) {
                const el = document.getElementById('ytd-gross-earnings');
                if (el) el.value = ytdGross.toFixed(2);
            }
            if (!isManual('gross_deductions')) {
                const el = document.getElementById('ytd-gross-deductions');
                if (el) el.value = ytdDed.toFixed(2);
            }
            const finalYtdGross = getNum('ytd-gross-earnings');
            const finalYtdDed = getNum('ytd-gross-deductions');
            if (!isManual('net_pay')) {
                const el = document.getElementById('ytd-net-pay');
                if (el) el.value = (Math.round((finalYtdGross - finalYtdDed) * 100) / 100).toFixed(2);
            }
            if (!isManual('net_pay_words')) {
                const el = document.getElementById('ytd-net-pay-words');
                if (el) el.value = amountInWords(getNum('ytd-net-pay'));
            }
        }

        document.addEventListener('input', function (event) {
            const target = event.target;

            if (target.classList.contains('period-auto-input')) {
                target.setAttribute('data-period-manual', '1');
            }

            if (target.id === 'payslip-date-from' || target.id === 'payslip-date-to') {
                const formatDmy = (iso) => {
                    const parts = String(iso || '').split('-');
                    return parts.length === 3 ? parts[2] + '/' + parts[1] + '/' + parts[0] : '';
                };
                const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
                const fromVal = document.getElementById('payslip-date-from')?.value || '';
                const toVal = document.getElementById('payslip-date-to')?.value || '';
                const periodFromEl = document.getElementById('payslip-period-from');
                const periodToEl = document.getElementById('payslip-period-to');
                const periodTitleEl = document.getElementById('payslip-period-title');

                if (periodFromEl && periodFromEl.getAttribute('data-period-manual') !== '1' && fromVal) {
                    periodFromEl.value = formatDmy(fromVal);
                }
                if (periodToEl && periodToEl.getAttribute('data-period-manual') !== '1' && toVal) {
                    periodToEl.value = formatDmy(toVal);
                }
                if (periodTitleEl && periodTitleEl.getAttribute('data-period-manual') !== '1' && fromVal) {
                    const parts = fromVal.split('-');
                    if (parts.length === 3) {
                        const mIdx = parseInt(parts[1], 10) - 1;
                        if (months[mIdx]) {
                            periodTitleEl.value = 'Pay Slip For the Month of ' + months[mIdx] + '-' + parts[0];
                        }
                    }
                }
            }

            if (target.classList.contains('employee-detail-input')) {
                const flag = document.getElementById('employee-details-manual-flag');
                if (flag) flag.value = '1';
            }

            if (target.classList.contains('leave-calc-input')) {
                const row = target.closest('tr[data-leave-row]');
                if (row) {
                    const getField = (f) => parseFloat(row.querySelector('[data-leave-field="' + f + '"]')?.value) || 0;
                    const totalAvailedEl = row.querySelector('[data-leave-field="total_availed"]');
                    const closingEl = row.querySelector('[data-leave-field="closing_balance"]');
                    const availedSum = Math.round((getField('availed') + getField('previous_used')) * 100) / 100;
                    if (totalAvailedEl && totalAvailedEl.getAttribute('data-leave-manual') !== '1') {
                        totalAvailedEl.value = availedSum;
                    }
                    const currentTotalAvailed = parseFloat(totalAvailedEl?.value) || 0;
                    if (closingEl && closingEl.getAttribute('data-leave-manual') !== '1') {
                        closingEl.value = Math.max(0, Math.round((getField('eligible') + getField('carried_forward') - currentTotalAvailed) * 100) / 100);
                    }
                }
            }

            if (target.classList.contains('leave-derived-input')) {
                target.setAttribute('data-leave-manual', '1');
            }

            if (target.classList.contains('component-amount-input')) {
                syncTotalsFromComponents();
            }

            if (target.classList.contains('total-override-input')) {
                const key = target.getAttribute('data-total-key');
                const flag = document.getElementById('totals-manual-' + key);
                if (flag) flag.value = '1';
                syncTotalsFromComponents();
            }

            if (target.classList.contains('misc-input')) {
                const flag = document.getElementById('miscellaneous-manual-flag');
                if (flag) flag.value = '1';
            }

            if (target.classList.contains('ytd-input')) {
                const ytdFlag = document.getElementById('ytd-manual-flag');
                if (ytdFlag) ytdFlag.value = '1';
                if (target.classList.contains('ytd-total-override-input')) {
                    const key = target.getAttribute('data-ytd-total-key');
                    const flag = document.getElementById('ytd-totals-manual-' + key);
                    if (flag) flag.value = '1';
                }
                syncYtdTotals();
            }
        });

        document.addEventListener('click', function (event) {
            const addBtn = event.target.closest('[data-add-component]');
            if (addBtn) {
                const key = addBtn.getAttribute('data-add-component');
                const tbody = document.querySelector('[data-component-rows="' + key + '"]');
                if (!tbody) return;

                const idx = parseInt(tbody.getAttribute('data-next-index') || '0', 10);
                tbody.setAttribute('data-next-index', String(idx + 1));

                const isYtd = key === 'ytd_earnings' || key === 'ytd_deductions';
                const tr = document.createElement('tr');
                if (isYtd) {
                    tr.innerHTML =
                        '<td><input type="text" name="' + key + '[' + idx + '][name]" class="form-control form-control-sm ytd-input" value=""></td>' +
                        '<td><input type="number" step="0.01" min="0" name="' + key + '[' + idx + '][amount]" class="form-control form-control-sm text-end ytd-input ytd-amount-input" data-ytd-group="' + key + '" value="0"></td>' +
                        '<td class="text-center"><button type="button" class="btn btn-outline-danger btn-sm" data-remove-component data-ytd-remove aria-label="Remove row">&times;</button></td>';
                    const ytdFlag = document.getElementById('ytd-manual-flag');
                    if (ytdFlag) ytdFlag.value = '1';
                } else {
                    tr.innerHTML =
                        '<td><input type="text" name="' + key + '[' + idx + '][name]" class="form-control form-control-sm" value=""></td>' +
                        '<td><input type="number" step="0.01" min="0" name="' + key + '[' + idx + '][amount]" class="form-control form-control-sm text-end component-amount-input" data-component-group="' + key + '" value="0"></td>' +
                        '<td class="text-center"><button type="button" class="btn btn-outline-danger btn-sm" data-remove-component aria-label="Remove row">&times;</button></td>';
                }
                tbody.appendChild(tr);
                return;
            }

            if (event.target.closest('#add-leave-row-btn')) {
                const tbody = document.getElementById('leave-rows-body');
                if (!tbody) return;
                const idx = parseInt(tbody.getAttribute('data-next-index') || '0', 10);
                tbody.setAttribute('data-next-index', String(idx + 1));

                const tr = document.createElement('tr');
                tr.setAttribute('data-leave-row', '');
                tr.innerHTML =
                    '<td><input type="text" name="leave_rows[' + idx + '][type]" class="form-control form-control-sm" value=""></td>' +
                    '<td><input type="number" step="0.01" min="0" name="leave_rows[' + idx + '][eligible]" class="form-control form-control-sm text-end leave-calc-input" data-leave-field="eligible" value="0"></td>' +
                    '<td><input type="number" step="0.01" min="0" name="leave_rows[' + idx + '][carried_forward]" class="form-control form-control-sm text-end leave-calc-input" data-leave-field="carried_forward" value="0"></td>' +
                    '<td><input type="number" step="0.01" min="0" name="leave_rows[' + idx + '][availed]" class="form-control form-control-sm text-end leave-calc-input" data-leave-field="availed" value="0"></td>' +
                    '<td><input type="number" step="0.01" min="0" name="leave_rows[' + idx + '][previous_used]" class="form-control form-control-sm text-end leave-calc-input" data-leave-field="previous_used" value="0"></td>' +
                    '<td><input type="number" step="0.01" min="0" name="leave_rows[' + idx + '][total_availed]" class="form-control form-control-sm text-end leave-derived-input" data-leave-field="total_availed" data-leave-manual="0" value="0"></td>' +
                    '<td><input type="number" step="0.01" min="0" name="leave_rows[' + idx + '][closing_balance]" class="form-control form-control-sm text-end leave-derived-input" data-leave-field="closing_balance" data-leave-manual="0" value="0"></td>' +
                    '<td class="text-center"><button type="button" class="btn btn-outline-danger btn-sm" data-remove-row aria-label="Remove leave row">&times;</button></td>';
                tbody.appendChild(tr);
                return;
            }

            if (event.target.closest('#add-misc-row-btn')) {
                const tbody = document.getElementById('misc-rows-body');
                if (!tbody) return;
                const idx = parseInt(tbody.getAttribute('data-next-index') || '0', 10);
                tbody.setAttribute('data-next-index', String(idx + 1));

                const tr = document.createElement('tr');
                tr.innerHTML =
                    '<td><input type="text" name="miscellaneous[' + idx + '][label]" class="form-control form-control-sm misc-input" value=""></td>' +
                    '<td><input type="number" step="0.01" name="miscellaneous[' + idx + '][amount]" class="form-control form-control-sm text-end misc-input misc-amount-input" value="0.00"></td>' +
                    '<td class="text-center"><button type="button" class="btn btn-outline-danger btn-sm" data-remove-misc-row aria-label="Remove miscellaneous row">&times;</button></td>';
                tbody.appendChild(tr);
                const flag = document.getElementById('miscellaneous-manual-flag');
                if (flag) flag.value = '1';
                return;
            }

            const removeCompBtn = event.target.closest('[data-remove-component]');
            if (removeCompBtn) {
                const isYtd = removeCompBtn.hasAttribute('data-ytd-remove');
                const row = removeCompBtn.closest('tr');
                if (row) row.remove();
                if (isYtd) {
                    const ytdFlag = document.getElementById('ytd-manual-flag');
                    if (ytdFlag) ytdFlag.value = '1';
                    syncYtdTotals();
                } else {
                    syncTotalsFromComponents();
                }
                return;
            }

            const removeMiscBtn = event.target.closest('[data-remove-misc-row]');
            if (removeMiscBtn) {
                const row = removeMiscBtn.closest('tr');
                if (row) row.remove();
                const flag = document.getElementById('miscellaneous-manual-flag');
                if (flag) flag.value = '1';
                return;
            }

            const removeRowBtn = event.target.closest('[data-remove-row]');
            if (removeRowBtn) {
                const row = removeRowBtn.closest('tr');
                if (row) row.remove();
            }
        });
    })();
</script>
@endpush
@endif
