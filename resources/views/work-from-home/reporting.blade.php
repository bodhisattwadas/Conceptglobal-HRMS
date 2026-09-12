@extends('layouts.app', ['heading' => 'Work From Home', 'subheading' => 'Reporting'])

@section('content')
    @include('work-from-home._nav')

    <div class="oh-page-title">
        <h1>Work From Home Reporting</h1>
        <form class="oh-searchbar" method="get">
            <input name="year" type="number" class="form-control form-control-sm" value="{{ $year }}" min="2000" max="2100">
            <select name="employee_id" class="form-select form-select-sm"><option value="">All employees</option>@foreach($employees as $employee)<option value="{{ $employee->id }}" @selected((int) request('employee_id') === $employee->id)>{{ $employee->full_name }}</option>@endforeach</select>
            <select name="company_id" class="form-select form-select-sm"><option value="">All companies</option>@foreach($companies as $company)<option value="{{ $company->id }}" @selected((int) request('company_id') === $company->id)>{{ $company->name }}</option>@endforeach</select>
            <button class="btn btn-oh-light btn-sm"><i class="bi bi-search"></i></button>
            <a class="btn btn-oh-light btn-sm" href="{{ route('work-from-home.reporting.export', request()->query()) }}">Export CSV</a>
        </form>
    </div>
    <div class="oh-pattern">
        <div class="oh-sheet">
            <div class="wfh-summary-strip">
                <div><span>Total Requests</span><strong>{{ $summary['requested'] }}</strong></div>
                <div><span>Pending</span><strong>{{ $summary['to_approve'] }}</strong></div>
                <div><span>Approved Days</span><strong>{{ number_format((float) $summary['approved_days'], 2) }}</strong></div>
            </div>
            <h3 class="h6">Recently Approved Work From Home</h3>
            <table class="oh-list-table mt-3">
                <thead>
                <tr>
                    <th>Employee</th>
                    <th>Dates</th>
                    <th class="text-end">Duration</th>
                    <th>Company</th>
                    <th>Approved</th>
                </tr>
                </thead>
                <tbody>
                @forelse ($recentApproved as $request)
                    <tr>
                        <td><a href="{{ route('work-from-home.requests.show', $request) }}">{{ $request->employee->full_name }}</a></td>
                        <td>{{ $request->from_date->format('d/m/Y') }} - {{ $request->to_date->format('d/m/Y') }}</td>
                        <td class="text-end">{{ number_format((float) $request->duration_days, 2) }} Days</td>
                        <td>{{ $request->company?->name ?? '-' }}</td>
                        <td>{{ $request->approved_at?->format('d/m/Y H:i') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center text-secondary py-4">No approved work from home requests found.</td></tr>
                @endforelse
                </tbody>
            </table>
            <div class="mt-3">{{ $recentApproved->links() }}</div>
        </div>
    </div>
@endsection

@push('styles')
    <style>
        .content > section { padding-bottom: 0 !important; }
        .wfh-summary-strip { display: grid; gap: 10px; grid-template-columns: repeat(3, 1fr); margin-bottom: 24px; }
        .wfh-summary-strip div { background: #f8fafc; border: 1px solid #dfe3e8; padding: 12px; }
        .wfh-summary-strip span { color: #667085; display: block; font-size: 12px; margin-bottom: 5px; text-transform: uppercase; }
        .wfh-summary-strip strong { color: #344054; display: block; font-size: 24px; }
        .text-end { text-align: right; }
        @media (max-width: 900px) { .wfh-summary-strip { grid-template-columns: 1fr; } }
    </style>
@endpush
