@extends('layouts.app', ['heading' => 'Attendances', 'subheading' => 'Reporting'])

@section('content')
    @include('attendance._nav')

    <div class="oh-page-title">
        <h1>Attendance Reporting</h1>
        <form method="get" action="{{ route('attendance.reporting') }}" class="oh-searchbar">
            <input type="month" name="month" value="{{ $month }}" class="form-control form-control-sm" style="width: 180px;">
            <button type="submit" class="btn btn-oh btn-sm">Apply</button>
        </form>
    </div>

    <div class="oh-actions">
        <div class="d-flex gap-2">
            <a href="{{ route('attendance.records', ['month' => $month, 'late_only' => 1]) }}" class="btn btn-oh-light">
                <i class="bi bi-alarm"></i> Late Arrivals ({{ $month }})
            </a>
        </div>
        <div></div>
        <div class="small text-secondary">Period: {{ $month }}</div>
    </div>

    <div class="report-wrap">
        <div class="report-cards">
            <article class="report-card"><span>Present Today</span><strong>{{ $presentToday }}</strong></article>
            <article class="report-card"><span>Open Check Ins</span><strong>{{ $openToday }}</strong></article>
            <article class="report-card"><span>Pending Regularizations</span><strong>{{ $regularizationPending }}</strong></article>
            <article class="report-card"><span>Total Worked Hours Today</span><strong>{{ $workedToday }}</strong></article>
            <article class="report-card"><span>Late Arrivals ({{ $month }})</span><strong class="text-danger">{{ $lateArrivals }}</strong></article>
            <article class="report-card"><span>Late Leave Deductions ({{ $month }})</span><strong>{{ number_format($lateDeductionDays, 2) }}</strong></article>
        </div>

        @if ($latePayrollDebitDays > 0)
            <div class="alert alert-warning py-2 small mb-3">
                Salary debit fallback triggered for exhausted leave in {{ $month }}:
                <strong>{{ number_format($latePayrollDebitDays, 2) }} day(s)</strong>.
            </div>
        @endif

        <table class="oh-list-table">
            <thead>
                <tr>
                    <th>Employee</th>
                    <th>Department</th>
                    <th>Days Present ({{ $month }})</th>
                    <th>Late Days</th>
                    <th>Triggered Leave Deductions</th>
                    <th>Total Worked Hours</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($summary as $row)
                    <tr>
                        <td>{{ $row->employee?->full_name ?? '-' }}</td>
                        <td>{{ $row->employee?->workInformation?->department?->name ?? '-' }}</td>
                        <td>{{ $row->days_present }}</td>
                        <td>
                            @if ((int) $row->late_days > 0)
                                <span class="badge text-bg-danger">{{ (int) $row->late_days }}</span>
                            @else
                                0
                            @endif
                        </td>
                        <td>{{ number_format((float) ($deductionsByEmployee[$row->employee_id] ?? 0), 2) }}</td>
                        <td>{{ sprintf('%02d:%02d', intdiv((int) $row->total_worked_minutes, 60), ((int) $row->total_worked_minutes) % 60) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-secondary">No attendance data available for {{ $month }}.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection

@push('styles')
    <style>
        .content > section { padding-bottom: 0 !important; }
        .report-wrap { background: #f4f5f7; min-height: calc(100vh - 210px); padding: 14px 16px 24px; }
        .report-cards { display: grid; gap: 12px; grid-template-columns: repeat(3, minmax(180px, 1fr)); margin-bottom: 14px; }
        .report-card { background: #fff; border: 1px solid #d8dde6; padding: 14px; }
        .report-card span { color: #6b7280; display: block; font-size: 12px; margin-bottom: 6px; }
        .report-card strong { color: #1f2937; font-size: 24px; }
        @media (max-width: 900px) {
            .report-cards { grid-template-columns: 1fr 1fr; }
        }
    </style>
@endpush
