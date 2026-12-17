<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <title>Loan Report {{ $loan->loan_number }}</title>
    <style>
        body { color: #111827; font-family: DejaVu Sans, sans-serif; font-size: 11px; margin: 24px; }
        h1 { color: #6e4c94; font-size: 24px; margin: 0 0 4px; }
        h2 { color: #344054; font-size: 15px; margin: 18px 0 8px; }
        .muted { color: #667085; font-size: 10px; margin-bottom: 14px; }
        .summary { border-collapse: collapse; margin-bottom: 14px; width: 100%; }
        .summary td { border: 1px solid #d0d5dd; padding: 8px; width: 25%; }
        .summary span { color: #667085; display: block; font-size: 9px; text-transform: uppercase; }
        .summary strong { display: block; font-size: 14px; margin-top: 4px; }
        .details { border-collapse: collapse; width: 100%; }
        .details th, .details td { border: 1px solid #d0d5dd; padding: 6px; }
        .details th { background: #e9ecef; text-align: left; width: 18%; }
        table.report { border-collapse: collapse; margin-bottom: 14px; width: 100%; }
        table.report th, table.report td { border: 1px solid #d0d5dd; padding: 6px; }
        table.report th { background: #e9ecef; text-align: left; }
        .amount { text-align: right; white-space: nowrap; }
        .status { border-radius: 3px; color: #fff; display: inline-block; font-size: 9px; font-weight: bold; padding: 3px 6px; text-transform: uppercase; }
        .draft, .pending { background: #7e57a3; }
        .submitted { background: #2563eb; }
        .approved, .paid { background: #16a34a; }
        .partial { background: #b54708; }
        .refused { background: #dc2626; }
        .cancelled { background: #6b7280; }
        .notes { border: 1px solid #d0d5dd; padding: 8px; }
        .footer { border-top: 1px solid #d0d5dd; color: #667085; font-size: 9px; margin-top: 20px; padding-top: 8px; }
    </style>
</head>
<body>
    @php
        $currencyCode = strtoupper(trim((string) ($loan->currency_code ?: 'INR')));
        $currencySymbol = match ($currencyCode) {
            'INR' => 'Rs.',
            'USD' => '$',
            'EUR' => 'EUR',
            'GBP' => 'GBP',
            'AED' => 'AED',
            'SGD' => 'S$',
            'AUD' => 'A$',
            'CAD' => 'C$',
            'JPY' => 'JPY',
            default => $currencyCode ?: 'Rs.',
        };
    @endphp
    <h1>Loan Report / {{ $loan->loan_number }}</h1>
    <div class="muted">Generated on {{ $generatedAt->format('d/m/Y H:i') }}</div>

    <table class="summary">
        <tr>
            <td><span>Loan Amount</span><strong>{{ $currencySymbol }} {{ number_format((float) $loan->loan_amount, 2) }}</strong></td>
            <td><span>Total Scheduled</span><strong>{{ $currencySymbol }} {{ number_format((float) $loan->total_amount, 2) }}</strong></td>
            <td><span>Total Repaid</span><strong>{{ $currencySymbol }} {{ number_format((float) $loan->total_paid_amount, 2) }}</strong></td>
            <td><span>Balance</span><strong>{{ $currencySymbol }} {{ number_format((float) $loan->balance_amount, 2) }}</strong></td>
        </tr>
    </table>

    <h2>Loan Details</h2>
    <table class="details">
        <tr>
            <th>Employee</th><td>{{ $loan->employee?->full_name }}</td>
            <th>Status</th><td><span class="status {{ $loan->status }}">{{ ucfirst($loan->status) }}</span></td>
        </tr>
        <tr>
            <th>Department</th><td>{{ $loan->department?->name ?? $loan->employee?->workInformation?->department?->name }}</td>
            <th>Job Position</th><td>{{ $loan->jobPosition?->name ?? $loan->employee?->workInformation?->jobPosition?->name }}</td>
        </tr>
        <tr>
            <th>Company</th><td>{{ $loan->company?->name }}</td>
            <th>Currency</th><td>{{ $currencyCode }}</td>
        </tr>
        <tr>
            <th>Request Date</th><td>{{ $loan->request_date?->format('d/m/Y') }}</td>
            <th>Payment Start</th><td>{{ $loan->payment_start_date?->format('d/m/Y') }}</td>
        </tr>
        <tr>
            <th>Installments</th><td>{{ $loan->number_of_installments }}</td>
            <th>Treasury Account</th><td>{{ $loan->treasury_account ?: '-' }}</td>
        </tr>
        <tr>
            <th>Loan Account</th><td>{{ $loan->loan_account ?: '-' }}</td>
            <th>Journal</th><td>{{ $loan->journal ?: '-' }}</td>
        </tr>
    </table>

    <h2>Installments And Repayments</h2>
    <table class="report">
        <thead>
            <tr>
                <th>#</th>
                <th>Due Date</th>
                <th class="amount">Amount</th>
                <th class="amount">Paid</th>
                <th class="amount">Remaining</th>
                <th>Paid Date</th>
                <th>Method</th>
                <th>Reference</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
        @forelse($loan->installments as $installment)
            <tr>
                <td>{{ $installment->installment_no }}</td>
                <td>{{ $installment->payment_date?->format('d/m/Y') }}</td>
                <td class="amount">{{ $currencySymbol }} {{ number_format((float) $installment->amount, 2) }}</td>
                <td class="amount">{{ $currencySymbol }} {{ number_format((float) $installment->paid_amount, 2) }}</td>
                <td class="amount">{{ $currencySymbol }} {{ number_format((float) $installment->remaining_amount, 2) }}</td>
                <td>{{ $installment->paid_date?->format('d/m/Y') ?: '-' }}</td>
                <td>{{ $installment->payment_method ? str_replace('_', ' ', ucfirst($installment->payment_method)) : '-' }}</td>
                <td>{{ $installment->payment_reference ?: '-' }}</td>
                <td><span class="status {{ $installment->status }}">{{ ucfirst($installment->status) }}</span></td>
            </tr>
        @empty
            <tr><td colspan="9" class="muted">No installments found.</td></tr>
        @endforelse
        </tbody>
    </table>

    @if($loan->notes)
        <h2>Notes</h2>
        <div class="notes">{{ $loan->notes }}</div>
    @endif

    <h2>Audit Trail</h2>
    <table class="report">
        <tbody>
            @if($loan->submitted_at)
                <tr><th>Submitted</th><td>{{ $loan->submitted_by }} on {{ $loan->submitted_at->format('d/m/Y H:i') }}@if($isPayrollAdmin ?? false) (IP: {{ $loan->submitted_ip }})@endif</td></tr>
            @endif
            @if($loan->approved_at)
                <tr><th>Approved</th><td>{{ $loan->approved_by }} on {{ $loan->approved_at->format('d/m/Y H:i') }}@if($isPayrollAdmin ?? false) (IP: {{ $loan->approved_ip }})@endif</td></tr>
            @endif
            @if($loan->refused_at)
                <tr><th>Refused</th><td>{{ $loan->refused_by }} on {{ $loan->refused_at->format('d/m/Y H:i') }}@if($isPayrollAdmin ?? false) (IP: {{ $loan->refused_ip }})@endif</td></tr>
            @endif
            @if($loan->cancelled_at)
                <tr><th>Cancelled</th><td>{{ $loan->cancelled_by }} on {{ $loan->cancelled_at->format('d/m/Y H:i') }}@if($isPayrollAdmin ?? false) (IP: {{ $loan->cancelled_ip }})@endif</td></tr>
            @endif
            @if(!$loan->submitted_at && !$loan->approved_at && !$loan->refused_at && !$loan->cancelled_at)
                <tr><td class="muted">No audit events yet.</td></tr>
            @endif
        </tbody>
    </table>

    <div class="footer">Concept HRMS individual loan report</div>
</body>
</html>
