@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Payslip Details'])

@section('content')
    @php
        $authUser = auth()->user();
        $canManagePayroll = $authUser && ($authUser->isSuperAdmin() || $authUser->hasModulePermission('payroll.manage'));
        $canApprovePayroll = $authUser && ($authUser->isSuperAdmin() || $authUser->hasModulePermission('payroll.approve'));
        $isLockedByBatch = in_array($payslip->batch?->state, ['approved', 'closed'], true);
        $isEditable = in_array($payslip->status, ['draft', 'computed'], true) && ! $isLockedByBatch;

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

    @include('payroll._nav')
    <div class="loan-title no-print">Employee Payslips / {{ $payslip->reference }}</div>

    <div class="px-3 py-2 bg-white border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2 no-print">
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <a href="{{ route('payroll.payslips.index') }}" class="btn btn-oh-light btn-sm">Back to Payslips</a>
            @if($payslip->batch)
                <a href="{{ route('payroll.batches.show', $payslip->batch) }}" class="btn btn-oh-light btn-sm">
                    Batch: {{ $payslip->batch->name }}
                </a>
            @endif

            @if($canManagePayroll && $isEditable)
                <form method="post" action="{{ route('payroll.payslips.compute', $payslip) }}">
                    @csrf
                    <button type="submit" class="btn btn-oh btn-sm">
                        {{ $payslip->status === 'draft' ? 'Compute' : 'Recompute' }}
                    </button>
                </form>
                <a href="{{ route('payroll.payslips.edit', $payslip) }}" class="btn btn-oh-light btn-sm">Edit</a>
            @endif

            @if($canApprovePayroll && $payslip->status === 'computed')
                <form method="post" action="{{ route('payroll.payslips.approve', $payslip) }}">
                    @csrf
                    <button type="submit" class="btn btn-success btn-sm">Approve</button>
                </form>
            @endif

            @if($canApprovePayroll && $payslip->status === 'approved')
                <form method="post" action="{{ route('payroll.payslips.close', $payslip) }}">
                    @csrf
                    <button type="submit" class="btn btn-dark btn-sm">Finalize / Mark Paid</button>
                </form>
            @endif

            <button type="button" class="btn btn-oh-light btn-sm" onclick="window.print()">
                <i class="bi bi-printer"></i>
                Print
            </button>
            <a href="{{ route('payroll.payslips.download', $payslip) }}" class="btn btn-oh-light btn-sm">
                <i class="bi bi-download"></i>
                Download PDF
            </a>

            @if($canManagePayroll && $isEditable)
                <form method="post" action="{{ route('payroll.payslips.destroy', $payslip) }}" onsubmit="return confirm('Delete this payslip?');">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                </form>
            @endif
        </div>

        <span class="badge {{ $payslip->status === 'approved' ? 'bg-success' : ($payslip->status === 'computed' ? 'bg-info text-dark' : ($payslip->status === 'done' ? 'bg-dark' : 'bg-secondary')) }}">
            {{ strtoupper($payslip->status) }}
        </span>
    </div>

    @if(! empty($slip['warnings']['configuration_missing']))
        <div class="alert alert-warning mt-3 mx-3 no-print">
            {{ $slip['warnings']['message'] ?? 'No active salary structure or salary rules configured.' }}
        </div>
    @endif

    <section class="loan-sheet payslip-print-sheet">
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
            <table class="loan-table">
                <tbody>
                    @php($leftKeys = array_keys($left))
                    @php($rightKeys = array_keys($right))
                    @php($empRowCount = max(count($leftKeys), count($rightKeys)))
                    @for($index = 0; $index < $empRowCount; $index++)
                        @php($label = $leftKeys[$index] ?? '')
                        @php($rightLabel = $rightKeys[$index] ?? '')
                        <tr>
                            <th style="width: 24%;">{{ $label }}</th>
                            <td style="width: 26%;">{{ $label !== '' ? ($left[$label] ?? '') : '' }}</td>
                            <th style="width: 24%;">{{ $rightLabel }}</th>
                            <td style="width: 26%;">{{ $rightLabel !== '' ? ($right[$rightLabel] ?? '') : '' }}</td>
                        </tr>
                    @endfor
                </tbody>
            </table>
        </div>

        <div class="table-responsive mb-3">
            <table class="loan-table">
                <tbody>
                    @foreach($leftAttendance as $index => $label)
                        <tr>
                            <th style="width: 24%;">{{ $label }}</th>
                            <td style="width: 26%;">{{ $attendance[$label] ?? '' }}</td>
                            <th style="width: 24%;">{{ $rightAttendance[$index] }}</th>
                            <td style="width: 26%;">{{ $attendance[$rightAttendance[$index]] ?? '' }}</td>
                        </tr>
                    @endforeach
                    @if(array_key_exists('Timesheet Hours', $attendance))
                        <tr>
                            <th>Timesheet Hours</th>
                            <td colspan="3">{{ $attendance['Timesheet Hours'] }}</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </div>

        <div class="table-responsive mb-3">
            <table class="loan-table text-center">
                <thead>
                    <tr>
                        <th colspan="7" class="text-center">Leave Summary</th>
                    </tr>
                    <tr>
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
                    <tr class="fw-bold">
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
            <table class="loan-table">
                <thead>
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
                    <tr class="fw-bold">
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
            <table class="loan-table">
                <thead>
                    <tr>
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
                    <tr class="fw-bold">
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
            <table class="loan-table">
                <thead>
                    <tr>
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
            <table class="loan-table">
                <thead>
                    <tr>
                        <th colspan="4" class="text-center">{{ $slip['period']['fy_heading'] ?? 'Year-to-Date Summary' }}</th>
                    </tr>
                    <tr>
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
                    <tr class="fw-bold">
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
    </section>
@endsection

@push('styles')
<style>
    @media print {
        .sidebar,
        .topbar,
        .odoo-topbar,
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
            margin: 0 !important;
            max-width: none !important;
            padding: 0 !important;
        }
    }
</style>
@endpush
