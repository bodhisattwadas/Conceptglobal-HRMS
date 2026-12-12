@extends('layouts.app', ['heading' => 'Leaves', 'subheading' => 'Reporting'])

@section('content')
    @include('leaves._nav', ['appTitle' => 'Leaves'])

    <div class="oh-page-title">
        <h1>Leaves Reporting</h1>
        <form class="oh-searchbar" method="get">
            <input name="year" type="number" class="form-control form-control-sm" value="{{ $year }}" min="2000" max="2100">
            <button class="btn btn-oh-light btn-sm"><i class="bi bi-search"></i></button>
        </form>
    </div>

    <section class="leave-report-shell">
        <div class="leave-metrics">
            <div><span>Year</span><strong>{{ $year }}</strong></div>
            <div><span>Allowance</span><strong>{{ number_format((float) ($summary['allowance_days'] ?? $settings->annual_leave_days), 2) }}</strong></div>
            <div><span>Requests</span><strong>{{ $summary['requested'] }}</strong></div>
            <div><span>Pending</span><strong>{{ $summary['to_approve'] }}</strong></div>
            <div><span>Approved</span><strong>{{ $summary['approved'] }}</strong></div>
            <div><span>Approved Days</span><strong>{{ number_format((float) $summary['approved_days'], 2) }}</strong></div>
            <div><span>Deducted Days</span><strong>{{ number_format((float) ($summary['deducted_days'] ?? 0), 2) }}</strong></div>
        </div>

        <div class="leave-report-grid">
            <section class="leave-panel">
                <h3>Employee Leave Balance</h3>
                <table class="oh-list-table">
                    <thead>
                    <tr>
                        <th>Employee</th>
                        <th class="text-end">Entitlement</th>
                        <th class="text-end">Leaves Availed</th>
                        <th class="text-end">Deducted (Late / WFH)</th>
                        <th class="text-end">Total Used</th>
                        <th class="text-end">Remaining</th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse($employeeBalances as $row)
                        <tr>
                            <td>{{ $row['employee']->full_name }}</td>
                            <td class="text-end">{{ number_format((float) $row['entitlement'], 2) }}</td>
                            <td class="text-end">{{ number_format((float) ($row['approved_leave_days'] ?? 0), 2) }}</td>
                            <td class="text-end">{{ number_format((float) ($row['deducted_leave_days'] ?? 0), 2) }}</td>
                            <td class="text-end">{{ number_format((float) $row['used'], 2) }}</td>
                            <td class="text-end">{{ number_format((float) $row['remaining'], 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-secondary">No active employees found.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </section>

            <section class="leave-panel">
                <h3>Monthly Approved Usage</h3>
                <table class="oh-list-table">
                    <thead><tr><th>Month</th><th class="text-end">Days</th></tr></thead>
                    <tbody>
                    @forelse($monthlyUsage as $row)
                        <tr><td>{{ $row['month'] }}</td><td class="text-end">{{ number_format((float) $row['days'], 2) }}</td></tr>
                    @empty
                        <tr><td colspan="2" class="text-center text-secondary">No approved leave yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </section>
        </div>

        <section class="leave-panel">
            <h3>Recently Approved Leaves</h3>
            <table class="oh-list-table">
                <thead><tr><th>Employee</th><th>Type</th><th>Dates</th><th class="text-end">Days</th><th>Approved</th></tr></thead>
                <tbody>
                @forelse($recentApproved as $request)
                    <tr>
                        <td>{{ $request->employee?->full_name }}</td>
                        <td>{{ $request->leaveType?->name }}</td>
                        <td>{{ $request->from_date?->format('d/m/Y') }} - {{ $request->to_date?->format('d/m/Y') }}</td>
                        <td class="text-end">{{ number_format((float) $request->duration_days, 2) }}</td>
                        <td>{{ $request->approved_at?->format('d/m/Y H:i') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center text-secondary">No approved leave yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
    </section>
@endsection

@push('styles')
    <style>
        .content > section { padding-bottom: 0 !important; }
        .leave-report-shell { padding: 16px; }
        .leave-metrics { display: grid; gap: 12px; grid-template-columns: repeat(7, minmax(120px, 1fr)); margin-bottom: 16px; }
        .leave-metrics div { background: #fff; border: 1px solid #dfe3e8; padding: 14px; }
        .leave-metrics span { color: #667085; display: block; font-size: 12px; margin-bottom: 6px; text-transform: uppercase; }
        .leave-metrics strong { color: #344054; display: block; font-size: 22px; }
        .leave-report-grid { display: grid; gap: 16px; grid-template-columns: minmax(0, 1.3fr) minmax(300px, .7fr); margin-bottom: 16px; }
        .leave-panel { background: #fff; border: 1px solid #dfe3e8; padding: 16px; }
        .leave-panel h3 { color: #344054; font-size: 17px; margin: 0 0 12px; }
        .text-end { text-align: right; }
        @media (max-width: 1200px) { .leave-metrics { grid-template-columns: repeat(3, minmax(130px, 1fr)); } .leave-report-grid { grid-template-columns: 1fr; } }
        @media (max-width: 760px) { .leave-metrics { grid-template-columns: 1fr; } }
    </style>
@endpush
