@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Loans / Advance against Salary — Reporting'])

@section('content')
    @include('loans._nav')
    <div class="loan-title-row"><div class="loan-title">Loans / Advance against Salary — Reporting</div><a href="{{ route('loans.reporting.pdf') }}" class="btn btn-oh loan-pdf-btn"><i class="bi bi-file-earmark-pdf"></i> Download PDF</a></div>

    <section class="loan-report-shell">
        <div class="loan-metrics">
            <div class="loan-metric"><span>Total Loans / Advances</span><strong>{{ number_format($summary['loan_count']) }}</strong></div>
            <div class="loan-metric"><span>Total Issued</span><strong>Rs. {{ number_format((float) $summary['total_issued'], 2) }}</strong></div>
            <div class="loan-metric"><span>Total Repaid</span><strong>Rs. {{ number_format((float) $summary['total_paid'], 2) }}</strong></div>
            <div class="loan-metric"><span>Outstanding</span><strong>Rs. {{ number_format((float) $summary['total_balance'], 2) }}</strong></div>
            <div class="loan-metric"><span>Pending Installments</span><strong>{{ number_format($summary['pending_installments']) }}</strong></div>
            <div class="loan-metric danger"><span>Overdue</span><strong>{{ number_format($summary['overdue_installments']) }}</strong></div>
        </div>

        <div class="loan-report-grid">
            <section class="loan-panel">
                <h3>Employee Balances</h3>
                <table class="loan-table">
                    <thead><tr><th>Employee</th><th class="amount">Loans</th><th class="amount">Issued</th><th class="amount">Paid</th><th class="amount">Balance</th></tr></thead>
                    <tbody>
                    @forelse($employeeBalances as $row)
                        <tr>
                            <td>{{ $row['employee']?->full_name ?? 'Unknown' }}</td>
                            <td class="amount">{{ $row['loan_count'] }}</td>
                            <td class="amount">Rs. {{ number_format((float) $row['issued'], 2) }}</td>
                            <td class="amount">Rs. {{ number_format((float) $row['paid'], 2) }}</td>
                            <td class="amount">Rs. {{ number_format((float) $row['balance'], 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty-row">No loans / advances found.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </section>

            <section class="loan-panel">
                <h3>Monthly Collections</h3>
                <table class="loan-table">
                    <thead><tr><th>Month</th><th class="amount">Collected</th></tr></thead>
                    <tbody>
                    @forelse($monthlyCollections as $row)
                        <tr><td>{{ $row['month'] }}</td><td class="amount">Rs. {{ number_format((float) $row['paid'], 2) }}</td></tr>
                    @empty
                        <tr><td colspan="2" class="empty-row">No repayments recorded.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </section>
        </div>

        <section class="loan-panel">
            <h3>Upcoming And Pending Dues</h3>
            <table class="loan-table">
                <thead><tr><th>Due Date</th><th>Loan / Advance</th><th>Employee</th><th class="amount">Amount</th><th class="amount">Remaining</th><th>Status</th></tr></thead>
                <tbody>
                @forelse($upcomingDues as $installment)
                    <tr>
                        <td>{{ $installment->payment_date?->format('d/m/Y') }}</td>
                        <td><a href="{{ route('loans.show', $installment->loan) }}">{{ $installment->loan?->loan_number }}</a></td>
                        <td>{{ $installment->loan?->employee?->full_name }}</td>
                        <td class="amount">Rs. {{ number_format((float) $installment->amount, 2) }}</td>
                        <td class="amount">Rs. {{ number_format((float) $installment->remaining_amount, 2) }}</td>
                        <td><span class="loan-status-badge {{ $installment->status }}">{{ ucfirst($installment->status) }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty-row">No pending dues.</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
    </section>
@endsection

@push('styles')
<style>
    .loan-title-row { align-items: center; display: flex; justify-content: space-between; padding: 18px 24px 8px; }
    .loan-title { color: #6e4c94; font-size: 30px; }
    .loan-pdf-btn { background: #b42318; border-color: #b42318; color: #fff; white-space: nowrap; }
    .loan-pdf-btn:hover { background: #912018; border-color: #912018; color: #fff; }
    .loan-report-shell { padding: 0 24px 28px; }
    .loan-metrics { display: grid; gap: 12px; grid-template-columns: repeat(6, minmax(140px, 1fr)); margin-bottom: 16px; }
    .loan-metric { background: #fff; border: 1px solid #dfe3e8; padding: 14px 16px; }
    .loan-metric span { color: #667085; display: block; font-size: 12px; margin-bottom: 8px; text-transform: uppercase; }
    .loan-metric strong { color: #1f2937; display: block; font-size: 22px; }
    .loan-metric.danger strong { color: #b42318; }
    .loan-report-grid { display: grid; gap: 16px; grid-template-columns: minmax(0, 1.4fr) minmax(320px, .6fr); margin-bottom: 16px; }
    .loan-panel { background: #fff; border: 1px solid #dfe3e8; padding: 16px; }
    .loan-panel h3 { color: #344054; font-size: 17px; margin: 0 0 12px; }
    .loan-table { border-collapse: collapse; width: 100%; }
    .loan-table th, .loan-table td { border: 1px solid #dfe3e8; padding: 7px 9px; }
    .loan-table th { background: #e9ecef; text-align: left; }
    .loan-table .amount { text-align: right; white-space: nowrap; }
    .empty-row { color: #667085; text-align: center; }
    .loan-status-badge { border-radius: 3px; color: #fff; display: inline-block; font-size: 11px; font-weight: 700; padding: 4px 8px; text-transform: uppercase; }
    .loan-status-badge.pending { background: #7e57a3; }
    .loan-status-badge.partial { background: #b54708; }
    .loan-status-badge.paid { background: #16a34a; }
    @media (max-width: 1200px) { .loan-metrics { grid-template-columns: repeat(3, minmax(140px, 1fr)); } .loan-report-grid { grid-template-columns: 1fr; } }
    @media (max-width: 760px) { .loan-title-row { align-items: flex-start; flex-direction: column; gap: 10px; } .loan-metrics { grid-template-columns: 1fr; } }
</style>
@endpush
