<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <title>Loan Report</title>
    <style>
        body { color: #111827; font-family: DejaVu Sans, sans-serif; font-size: 11px; margin: 24px; }
        h1 { color: #6e4c94; font-size: 24px; margin: 0 0 4px; }
        h2 { color: #344054; font-size: 15px; margin: 18px 0 8px; }
        .muted { color: #667085; font-size: 10px; margin-bottom: 16px; }
        .metrics { border-collapse: collapse; margin-bottom: 16px; width: 100%; }
        .metrics td { border: 1px solid #d0d5dd; padding: 8px; width: 16.66%; }
        .metrics span { color: #667085; display: block; font-size: 9px; text-transform: uppercase; }
        .metrics strong { display: block; font-size: 14px; margin-top: 4px; }
        table.report { border-collapse: collapse; margin-bottom: 14px; width: 100%; }
        table.report th, table.report td { border: 1px solid #d0d5dd; padding: 6px; }
        table.report th { background: #e9ecef; text-align: left; }
        .amount { text-align: right; white-space: nowrap; }
        .empty { color: #667085; text-align: center; }
        .status { border-radius: 3px; color: #fff; display: inline-block; font-size: 9px; font-weight: bold; padding: 3px 6px; text-transform: uppercase; }
        .pending { background: #7e57a3; }
        .partial { background: #b54708; }
        .paid { background: #16a34a; }
        .footer { border-top: 1px solid #d0d5dd; color: #667085; font-size: 9px; margin-top: 20px; padding-top: 8px; }
    </style>
</head>
<body>
    @php
        $resolveSymbol = static function (?string $code): string {
            $normalized = strtoupper(trim((string) ($code ?: 'INR')));

            return match ($normalized) {
                'INR' => 'Rs.',
                'USD' => '$',
                'EUR' => 'EUR',
                'GBP' => 'GBP',
                'AED' => 'AED',
                'SGD' => 'S$',
                'AUD' => 'A$',
                'CAD' => 'C$',
                'JPY' => 'JPY',
                default => $normalized ?: 'Rs.',
            };
        };
        $defaultCurrencyCode = $currencyCode ?? (\App\Models\LoanSetting::query()->value('default_currency_code') ?: 'INR');
        $defaultCurrencySymbol = $resolveSymbol($defaultCurrencyCode);
    @endphp
    <h1>Loan Report</h1>
    <div class="muted">Generated on {{ $generatedAt->format('d/m/Y H:i') }}</div>

    <table class="metrics">
        <tr>
            <td><span>Total Loans</span><strong>{{ number_format($summary['loan_count']) }}</strong></td>
            <td><span>Total Issued</span><strong>{{ $defaultCurrencySymbol }} {{ number_format((float) $summary['total_issued'], 2) }}</strong></td>
            <td><span>Total Repaid</span><strong>{{ $defaultCurrencySymbol }} {{ number_format((float) $summary['total_paid'], 2) }}</strong></td>
            <td><span>Outstanding</span><strong>{{ $defaultCurrencySymbol }} {{ number_format((float) $summary['total_balance'], 2) }}</strong></td>
            <td><span>Pending Installments</span><strong>{{ number_format($summary['pending_installments']) }}</strong></td>
            <td><span>Overdue</span><strong>{{ number_format($summary['overdue_installments']) }}</strong></td>
        </tr>
    </table>

    <h2>Employee Balances</h2>
    <table class="report">
        <thead><tr><th>Employee</th><th class="amount">Loans</th><th class="amount">Issued</th><th class="amount">Paid</th><th class="amount">Balance</th></tr></thead>
        <tbody>
        @forelse($employeeBalances as $row)
            <tr>
                <td>{{ $row['employee']?->full_name ?? 'Unknown' }}</td>
                <td class="amount">{{ $row['loan_count'] }}</td>
                <td class="amount">{{ $defaultCurrencySymbol }} {{ number_format((float) $row['issued'], 2) }}</td>
                <td class="amount">{{ $defaultCurrencySymbol }} {{ number_format((float) $row['paid'], 2) }}</td>
                <td class="amount">{{ $defaultCurrencySymbol }} {{ number_format((float) $row['balance'], 2) }}</td>
            </tr>
        @empty
            <tr><td colspan="5" class="empty">No loans found.</td></tr>
        @endforelse
        </tbody>
    </table>

    <h2>Monthly Collections</h2>
    <table class="report">
        <thead><tr><th>Month</th><th class="amount">Collected</th></tr></thead>
        <tbody>
        @forelse($monthlyCollections as $row)
            <tr><td>{{ $row['month'] }}</td><td class="amount">{{ $defaultCurrencySymbol }} {{ number_format((float) $row['paid'], 2) }}</td></tr>
        @empty
            <tr><td colspan="2" class="empty">No repayments recorded.</td></tr>
        @endforelse
        </tbody>
    </table>

    <h2>Upcoming And Pending Dues</h2>
    <table class="report">
        <thead><tr><th>Due Date</th><th>Loan</th><th>Employee</th><th class="amount">Amount</th><th class="amount">Remaining</th><th>Status</th></tr></thead>
        <tbody>
        @forelse($upcomingDues as $installment)
            @php($rowSymbol = $resolveSymbol($installment->loan?->currency_code ?: $defaultCurrencyCode))
            <tr>
                <td>{{ $installment->payment_date?->format('d/m/Y') }}</td>
                <td>{{ $installment->loan?->loan_number }}</td>
                <td>{{ $installment->loan?->employee?->full_name }}</td>
                <td class="amount">{{ $rowSymbol }} {{ number_format((float) $installment->amount, 2) }}</td>
                <td class="amount">{{ $rowSymbol }} {{ number_format((float) $installment->remaining_amount, 2) }}</td>
                <td><span class="status {{ $installment->status }}">{{ ucfirst($installment->status) }}</span></td>
            </tr>
        @empty
            <tr><td colspan="6" class="empty">No pending dues.</td></tr>
        @endforelse
        </tbody>
    </table>

    <div class="footer">Concept HRMS loan report</div>
</body>
</html>
