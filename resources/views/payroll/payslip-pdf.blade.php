<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $slip['period']['title'] ?? 'Payslip' }}</title>
    <style>
        @page { margin: 9mm 8mm; }
        body { font-family: Arial, Helvetica, sans-serif; font-size: 9px; color: #000; }
        table { width: 100%; border-collapse: collapse; }
        td, th { border: 1px solid #000; padding: 3px 4px; vertical-align: top; }
        .no-border, .no-border td { border: 0; }
        .center { text-align: center; }
        .right { text-align: right; }
        .bold { font-weight: 700; }
        .logo { margin: 0 auto 4px; text-align: center; font-size: 15px; font-weight: 700; line-height: 1.2; }
        .logo img { display: block; margin: 0 auto; max-width: 140px; max-height: 48px; width: auto; height: auto; border: 0; }
        .company { font-size: 13px; font-weight: 700; }
        .title { font-size: 12px; font-weight: 700; margin-top: 5px; }
        .section { margin-top: 5px; }
        .heading { font-weight: 700; text-align: center; background: #f2f2f2; }
        .label { width: 24%; font-weight: 700; }
        .value { width: 26%; }
        .amount { text-align: right; white-space: nowrap; }
        .notice { margin-top: 8px; text-align: center; font-weight: 700; }
    </style>
</head>
<body>
    @php($currencySymbol = $slip['currency']['symbol'] ?? 'Rs.')
    <div class="center">
        <div class="logo">
            @if(! empty($slip['company']['logo_data_uri']))
                <img src="{{ $slip['company']['logo_data_uri'] }}" alt="{{ $slip['company']['name'] ?? '' }} logo">
            @elseif(! empty($slip['company']['logo_file']) && file_exists($slip['company']['logo_file']))
                <img src="{{ $slip['company']['logo_file'] }}" alt="{{ $slip['company']['name'] ?? '' }} logo">
            @else
                {{ $slip['company']['logo_text'] ?? 'CG' }}
            @endif
        </div>
        <div class="company">{{ $slip['company']['name'] ?? '' }}</div>
        <div>{{ $slip['company']['address'] ?? '' }}</div>
        <div class="title">{{ $slip['period']['title'] ?? '' }}</div>
        <div class="bold">(From {{ $slip['period']['from'] ?? '' }} To {{ $slip['period']['to'] ?? '' }})</div>
    </div>

    <table class="section">
        @php($left = $slip['employee']['left'] ?? [])
        @php($right = $slip['employee']['right'] ?? [])
        @php($leftKeys = array_keys($left))
        @php($rightKeys = array_keys($right))
        @php($empRowCount = max(count($leftKeys), count($rightKeys)))
        @for($index = 0; $index < $empRowCount; $index++)
            @php($leftLabel = $leftKeys[$index] ?? '')
            @php($rightLabel = $rightKeys[$index] ?? '')
            <tr>
                <td class="label">{{ $leftLabel }}</td><td class="value">{{ $leftLabel !== '' ? ($left[$leftLabel] ?? '') : '' }}</td>
                <td class="label">{{ $rightLabel }}</td><td class="value">{{ $rightLabel !== '' ? ($right[$rightLabel] ?? '') : '' }}</td>
            </tr>
        @endfor
    </table>

    <table class="section">
        @php($attendance = $slip['attendance'] ?? [])
        @php($leftAttendance = ['Total Paid Days', 'Paid Holidays', 'LWP', 'Present Days'])
        @php($rightAttendance = ['Weekly-Off', 'Working Days', 'Net Paid Days', 'Paid Leaves'])
        @foreach($leftAttendance as $index => $label)
            <tr>
                <td class="label">{{ $label }}</td><td class="value">{{ $attendance[$label] ?? '' }}</td>
                <td class="label">{{ $rightAttendance[$index] }}</td><td class="value">{{ $attendance[$rightAttendance[$index]] ?? '' }}</td>
            </tr>
        @endforeach
        @if(array_key_exists('Timesheet Hours', $attendance) && $attendance['Timesheet Hours'] !== null && $attendance['Timesheet Hours'] !== '')
            <tr>
                <td class="label">Timesheet Hours</td>
                <td colspan="3">{{ $attendance['Timesheet Hours'] }}</td>
            </tr>
        @endif
    </table>

    <table class="section">
        <tr class="heading"><td colspan="7">Leave Summary</td></tr>
        <tr class="bold center"><td>Leave Type</td><td>No. of Leaves Eligible</td><td>Carried Forward From Previous Year</td><td>No. of Leaves Availed</td><td>Previous Used</td><td>Total Availed</td><td>Closing Balance</td></tr>
        @php($leaveTotals = ['eligible' => 0, 'carried_forward' => 0, 'availed' => 0, 'previous_used' => 0, 'total_availed' => 0, 'closing_balance' => 0])
        @foreach(($slip['leave_rows'] ?? []) as $row)
            @foreach($leaveTotals as $key => $value) @php($leaveTotals[$key] += (float) ($row[$key] ?? 0)) @endforeach
            <tr class="center"><td>{{ $row['type'] ?? '' }}</td><td>{{ $row['eligible'] ?? 0 }}</td><td>{{ $row['carried_forward'] ?? 0 }}</td><td>{{ $row['availed'] ?? 0 }}</td><td>{{ $row['previous_used'] ?? 0 }}</td><td>{{ $row['total_availed'] ?? 0 }}</td><td>{{ $row['closing_balance'] ?? 0 }}</td></tr>
        @endforeach
        <tr class="bold center"><td>Total</td><td>{{ $leaveTotals['eligible'] }}</td><td>{{ $leaveTotals['carried_forward'] }}</td><td>{{ $leaveTotals['availed'] }}</td><td>{{ $leaveTotals['previous_used'] }}</td><td>{{ $leaveTotals['total_availed'] }}</td><td>{{ $leaveTotals['closing_balance'] }}</td></tr>
    </table>

    <table class="section">
        <tr class="bold center"><td>Earnings</td><td>Amount {{ $currencySymbol }}</td><td>Deductions</td><td>Amount {{ $currencySymbol }}</td></tr>
        @php($rows = max(count($slip['earnings'] ?? []), count($slip['deductions'] ?? [])))
        @for($i = 0; $i < $rows; $i++)
            <tr><td>{{ $slip['earnings'][$i]['name'] ?? '' }}</td><td class="amount">{{ isset($slip['earnings'][$i]) ? number_format($slip['earnings'][$i]['amount'], 2) : '' }}</td><td>{{ $slip['deductions'][$i]['name'] ?? '' }}</td><td class="amount">{{ isset($slip['deductions'][$i]) ? number_format($slip['deductions'][$i]['amount'], 2) : '' }}</td></tr>
        @endfor
        <tr class="bold"><td>Total Earnings</td><td class="amount">{{ number_format($slip['totals']['gross_earnings'] ?? 0, 2) }}</td><td>Total Deductions</td><td class="amount">{{ number_format($slip['totals']['total_deductions'] ?? 0, 2) }}</td></tr>
        <tr class="bold"><td colspan="4">Net Pay : {{ $currencySymbol }} {{ number_format($slip['totals']['net_pay'] ?? 0, 2) }}</td></tr>
        <tr class="bold"><td colspan="4">In Words : {{ $currencySymbol }} {{ $slip['totals']['net_pay_words'] ?? '' }}</td></tr>
    </table>

    <table class="section">
        <tr class="heading"><td colspan="2">Employer's Contribution (CTC)</td></tr>
        @foreach(($slip['employer_contributions'] ?? []) as $row)
            <tr><td>{{ $row['name'] }}</td><td class="amount">{{ (float) $row['amount'] == 0.0 ? 'Nil' : number_format($row['amount'], 2) }}</td></tr>
        @endforeach
        <tr class="bold"><td>Total CTC : {{ $currencySymbol }} {{ number_format($slip['totals']['total_ctc'] ?? 0, 2) }}</td><td></td></tr>
        <tr class="bold"><td colspan="2">In Words : {{ $currencySymbol }} {{ $slip['totals']['total_ctc_words'] ?? '' }}</td></tr>
    </table>

    <table class="section">
        <tr class="heading"><td colspan="2">Miscellaneous Information</td></tr>
        @foreach(($slip['miscellaneous'] ?? []) as $row)
            <tr><td>{{ $row['label'] }}</td><td class="amount">{{ number_format($row['amount'], 2) }}</td></tr>
        @endforeach
    </table>

    <table class="section">
        <tr class="heading"><td colspan="4">{{ $slip['period']['fy_heading'] ?? '' }}</td></tr>
        <tr class="bold center"><td>Earnings</td><td>Amount {{ $currencySymbol }}</td><td>Deductions</td><td>Amount {{ $currencySymbol }}</td></tr>
        @php($rows = max(count($slip['ytd_earnings'] ?? []), count($slip['ytd_deductions'] ?? [])))
        @for($i = 0; $i < $rows; $i++)
            <tr><td>{{ $slip['ytd_earnings'][$i]['name'] ?? '' }}</td><td class="amount">{{ isset($slip['ytd_earnings'][$i]) ? number_format($slip['ytd_earnings'][$i]['amount'], 2) : '' }}</td><td>{{ $slip['ytd_deductions'][$i]['name'] ?? '' }}</td><td class="amount">{{ isset($slip['ytd_deductions'][$i]) ? number_format($slip['ytd_deductions'][$i]['amount'], 2) : '' }}</td></tr>
        @endfor
        <tr class="bold"><td>Gross Earnings</td><td class="amount">{{ number_format($slip['ytd_totals']['gross_earnings'] ?? 0, 2) }}</td><td>Gross Deductions</td><td class="amount">{{ number_format($slip['ytd_totals']['gross_deductions'] ?? 0, 2) }}</td></tr>
        <tr class="bold"><td colspan="2">Net Pay</td><td colspan="2" class="amount">{{ number_format($slip['ytd_totals']['net_pay'] ?? 0, 2) }}</td></tr>
        <tr class="bold"><td colspan="4">In Words : {{ $currencySymbol }} {{ $slip['ytd_totals']['net_pay_words'] ?? '' }}</td></tr>
    </table>
    @php($notes = $payslip->notes ?: ($slip['meta']['notes'] ?? null))
    @if(! empty($notes))
        <table class="section">
            <tr class="heading"><td style="text-align: left;">Notes</td></tr>
            <tr><td>{{ $notes }}</td></tr>
        </table>
    @endif
    <div class="notice">{{ $slip['footer'] ?? 'This is a computer generated payslip, does not require signature.' }}</div>
</body>
</html>
