@extends('layouts.app', [
    'heading' => 'My Payslip',
    'subheading' => $employee->full_name,
])

@section('content')
@php
    $slip = $snapshot ?? ($payslip->calculation_snapshot ?? []);
    $currencySymbol = $slip['currency']['symbol'] ?? 'Rs.';
    $left = $slip['employee']['left'] ?? [];
    $right = $slip['employee']['right'] ?? [];
    $attendance = $slip['attendance'] ?? [];
    $leftAttendance = ['Total Paid Days', 'Paid Holidays', 'LWP', 'Present Days'];
    $rightAttendance = ['Weekly-Off', 'Working Days', 'Net Paid Days', 'Paid Leaves'];
    $leaveRows = $slip['leave_rows'] ?? [];
    $leaveTotals = ['eligible' => 0, 'carried_forward' => 0, 'availed' => 0, 'previous_used' => 0, 'total_availed' => 0, 'closing_balance' => 0];
    $earnings = $slip['earnings'] ?? [];
    $deductions = $slip['deductions'] ?? [];
    $earningDeductionRows = max(count($earnings), count($deductions));
    $ytdEarnings = $slip['ytd_earnings'] ?? [];
    $ytdDeductions = $slip['ytd_deductions'] ?? [];
    $ytdRows = max(count($ytdEarnings), count($ytdDeductions));
    $notes = $payslip->notes ?: ($slip['meta']['notes'] ?? null);
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 no-print">
    <div class="d-flex align-items-center gap-2">
        <h1 class="h4 mb-0">{{ $payslip->reference }}</h1>
        <span class="badge {{ $payslip->status === 'done' ? 'text-bg-success' : 'text-bg-primary' }}">
            {{ ucfirst($payslip->status) }}
        </span>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('employee.payslips.index') }}" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left"></i>
            Back to My Payslips
        </a>
        <button type="button" class="btn btn-outline-dark btn-sm" onclick="window.print()">
            <i class="bi bi-printer"></i>
            Print
        </button>
        <a href="{{ route('employee.payslips.download', $payslip) }}" class="btn btn-primary btn-sm">
            <i class="bi bi-download"></i>
            Download PDF
        </a>
    </div>
</div>

<div class="card table-card payslip-print-sheet">
    <div class="card-body p-4">
        <div class="text-center border-bottom pb-3 mb-3">
            @if(! empty($slip['company']['logo_data_uri']))
                <div class="mb-2">
                    <img src="{{ $slip['company']['logo_data_uri'] }}" alt="{{ $slip['company']['name'] ?? '' }} logo" style="max-width: 140px; max-height: 48px;">
                </div>
            @elseif(! empty($slip['company']['logo_text']))
                <div class="fw-bold fs-5 mb-1">{{ $slip['company']['logo_text'] }}</div>
            @endif
            <div class="fw-bold fs-5">{{ $slip['company']['name'] ?? config('app.name') }}</div>
            @if(! empty($slip['company']['address']))
                <div class="text-secondary small">{{ $slip['company']['address'] }}</div>
            @endif
            <div class="fw-bold mt-2">{{ $slip['period']['title'] ?? $payslip->name }}</div>
            <div class="small fw-semibold text-secondary">
                (From {{ $slip['period']['from'] ?? ($payslip->date_from?->format('d/m/Y') ?? '-') }} To {{ $slip['period']['to'] ?? ($payslip->date_to?->format('d/m/Y') ?? '-') }})
            </div>
        </div>

        <div class="table-responsive mb-3">
            <table class="table table-bordered table-sm mb-0 align-middle">
                <tbody>
                    @php($leftKeys = array_keys($left))
                    @php($rightKeys = array_keys($right))
                    @php($empRowCount = max(count($leftKeys), count($rightKeys)))
                    @for($index = 0; $index < $empRowCount; $index++)
                        @php($label = $leftKeys[$index] ?? '')
                        @php($rightLabel = $rightKeys[$index] ?? '')
                        <tr>
                            <th class="bg-light" style="width: 24%;">{{ $label }}</th>
                            <td style="width: 26%;">{{ $label !== '' ? ($left[$label] ?? '') : '' }}</td>
                            <th class="bg-light" style="width: 24%;">{{ $rightLabel }}</th>
                            <td style="width: 26%;">{{ $rightLabel !== '' ? ($right[$rightLabel] ?? '') : '' }}</td>
                        </tr>
                    @endfor
                </tbody>
            </table>
        </div>

        <div class="table-responsive mb-3">
            <table class="table table-bordered table-sm mb-0 align-middle">
                <tbody>
                    @foreach($leftAttendance as $index => $label)
                        <tr>
                            <th class="bg-light" style="width: 24%;">{{ $label }}</th>
                            <td style="width: 26%;">{{ $attendance[$label] ?? '' }}</td>
                            <th class="bg-light" style="width: 24%;">{{ $rightAttendance[$index] }}</th>
                            <td style="width: 26%;">{{ $attendance[$rightAttendance[$index]] ?? '' }}</td>
                        </tr>
                    @endforeach
                    @if(array_key_exists('Timesheet Hours', $attendance))
                        <tr>
                            <th class="bg-light">Timesheet Hours</th>
                            <td colspan="3">{{ $attendance['Timesheet Hours'] }}</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </div>

        <div class="table-responsive mb-3">
            <table class="table table-bordered table-sm mb-0 align-middle text-center">
                <thead>
                    <tr class="table-secondary">
                        <th colspan="7">Leave Summary</th>
                    </tr>
                    <tr class="table-light">
                        <th>Leave Type</th>
                        <th>No. of Leaves Eligible</th>
                        <th>Carried Forward From Previous Year</th>
                        <th>No. of Leaves Availed</th>
                        <th>Previous Used</th>
                        <th>Total Availed</th>
                        <th>Closing Balance</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($leaveRows as $row)
                        @foreach($leaveTotals as $key => $value)
                            @php($leaveTotals[$key] += (float) ($row[$key] ?? 0))
                        @endforeach
                        <tr>
                            <td>{{ $row['type'] ?? '' }}</td>
                            <td>{{ $row['eligible'] ?? 0 }}</td>
                            <td>{{ $row['carried_forward'] ?? 0 }}</td>
                            <td>{{ $row['availed'] ?? 0 }}</td>
                            <td>{{ $row['previous_used'] ?? 0 }}</td>
                            <td>{{ $row['total_availed'] ?? 0 }}</td>
                            <td>{{ $row['closing_balance'] ?? 0 }}</td>
                        </tr>
                    @endforeach
                    <tr class="fw-bold table-light">
                        <td>Total</td>
                        <td>{{ $leaveTotals['eligible'] }}</td>
                        <td>{{ $leaveTotals['carried_forward'] }}</td>
                        <td>{{ $leaveTotals['availed'] }}</td>
                        <td>{{ $leaveTotals['previous_used'] }}</td>
                        <td>{{ $leaveTotals['total_availed'] }}</td>
                        <td>{{ $leaveTotals['closing_balance'] }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="table-responsive mb-3">
            <table class="table table-bordered table-sm mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Earnings</th>
                        <th class="text-end">Amount ({{ $currencySymbol }})</th>
                        <th>Deductions</th>
                        <th class="text-end">Amount ({{ $currencySymbol }})</th>
                    </tr>
                </thead>
                <tbody>
                    @for($i = 0; $i < $earningDeductionRows; $i++)
                        <tr>
                            <td>{{ $earnings[$i]['name'] ?? '' }}</td>
                            <td class="text-end">{{ isset($earnings[$i]) ? number_format((float) $earnings[$i]['amount'], 2) : '' }}</td>
                            <td>{{ $deductions[$i]['name'] ?? '' }}</td>
                            <td class="text-end">{{ isset($deductions[$i]) ? number_format((float) $deductions[$i]['amount'], 2) : '' }}</td>
                        </tr>
                    @endfor
                    <tr class="fw-bold table-light">
                        <td>Total Earnings</td>
                        <td class="text-end">{{ number_format((float) ($slip['totals']['gross_earnings'] ?? $payslip->gross_earnings ?? 0), 2) }}</td>
                        <td>Total Deductions</td>
                        <td class="text-end">{{ number_format((float) ($slip['totals']['total_deductions'] ?? $payslip->total_deductions ?? 0), 2) }}</td>
                    </tr>
                    <tr class="fw-bold">
                        <td colspan="4">Net Pay : {{ $currencySymbol }} {{ number_format((float) ($slip['totals']['net_pay'] ?? $payslip->net_pay ?? 0), 2) }}</td>
                    </tr>
                    <tr class="fw-bold">
                        <td colspan="4">In Words : {{ $currencySymbol }} {{ $slip['totals']['net_pay_words'] ?? '' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="table-responsive mb-3">
            <table class="table table-bordered table-sm mb-0 align-middle">
                <thead>
                    <tr class="table-secondary">
                        <th colspan="2" class="text-center">Employer's Contribution (CTC)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach(($slip['employer_contributions'] ?? []) as $row)
                        <tr>
                            <td>{{ $row['name'] ?? '' }}</td>
                            <td class="text-end">{{ (float) ($row['amount'] ?? 0) == 0.0 ? 'Nil' : number_format((float) $row['amount'], 2) }}</td>
                        </tr>
                    @endforeach
                    <tr class="fw-bold table-light">
                        <td>Total CTC : {{ $currencySymbol }} {{ number_format((float) ($slip['totals']['total_ctc'] ?? $payslip->total_ctc ?? 0), 2) }}</td>
                        <td></td>
                    </tr>
                    <tr class="fw-bold">
                        <td colspan="2">In Words : {{ $currencySymbol }} {{ $slip['totals']['total_ctc_words'] ?? '' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="table-responsive mb-3">
            <table class="table table-bordered table-sm mb-0 align-middle">
                <thead>
                    <tr class="table-secondary">
                        <th colspan="2" class="text-center">Miscellaneous Information</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach(($slip['miscellaneous'] ?? []) as $row)
                        <tr>
                            <td>{{ $row['label'] ?? '' }}</td>
                            <td class="text-end">{{ number_format((float) ($row['amount'] ?? 0), 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="table-responsive mb-3">
            <table class="table table-bordered table-sm mb-0 align-middle">
                <thead>
                    <tr class="table-secondary">
                        <th colspan="4" class="text-center">{{ $slip['period']['fy_heading'] ?? 'Year-to-Date Summary' }}</th>
                    </tr>
                    <tr class="table-light">
                        <th>Earnings</th>
                        <th class="text-end">Amount ({{ $currencySymbol }})</th>
                        <th>Deductions</th>
                        <th class="text-end">Amount ({{ $currencySymbol }})</th>
                    </tr>
                </thead>
                <tbody>
                    @for($i = 0; $i < $ytdRows; $i++)
                        <tr>
                            <td>{{ $ytdEarnings[$i]['name'] ?? '' }}</td>
                            <td class="text-end">{{ isset($ytdEarnings[$i]) ? number_format((float) $ytdEarnings[$i]['amount'], 2) : '' }}</td>
                            <td>{{ $ytdDeductions[$i]['name'] ?? '' }}</td>
                            <td class="text-end">{{ isset($ytdDeductions[$i]) ? number_format((float) $ytdDeductions[$i]['amount'], 2) : '' }}</td>
                        </tr>
                    @endfor
                    <tr class="fw-bold table-light">
                        <td>Gross Earnings</td>
                        <td class="text-end">{{ number_format((float) ($slip['ytd_totals']['gross_earnings'] ?? 0), 2) }}</td>
                        <td>Gross Deductions</td>
                        <td class="text-end">{{ number_format((float) ($slip['ytd_totals']['gross_deductions'] ?? 0), 2) }}</td>
                    </tr>
                    <tr class="fw-bold">
                        <td colspan="2">Net Pay</td>
                        <td colspan="2" class="text-end">{{ number_format((float) ($slip['ytd_totals']['net_pay'] ?? 0), 2) }}</td>
                    </tr>
                    <tr class="fw-bold">
                        <td colspan="4">In Words : {{ $currencySymbol }} {{ $slip['ytd_totals']['net_pay_words'] ?? '' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        @if(! empty($notes))
            <div class="border rounded bg-light p-3 mb-3">
                <div class="fw-bold small text-secondary mb-1">Notes</div>
                <div>{{ $notes }}</div>
            </div>
        @endif

        <div class="text-center fw-semibold small mt-3">
            {{ $slip['footer'] ?? 'This is a computer generated payslip, does not require signature.' }}
        </div>
    </div>
</div>
@endsection

@push('styles')
<style>
    @media print {
        .sidebar,
        .topbar,
        .no-print {
            display: none !important;
        }
        .app-shell {
            display: block !important;
        }
        .content > section {
            padding: 0 !important;
        }
        .payslip-print-sheet {
            border: 0 !important;
            box-shadow: none !important;
        }
    }
</style>
@endpush
