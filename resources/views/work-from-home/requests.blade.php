@extends('layouts.app', ['heading' => 'Work From Home', 'subheading' => 'Approvals'])

@section('content')
    @include('work-from-home._nav')

    <div class="oh-page-title">
        <h1>{{ $pageTitle ?? 'Work From Home Requests' }}</h1>
        <form class="oh-searchbar" method="get">
            <select name="status" class="form-select form-select-sm">
                <option value="">All Statuses</option>
                @foreach(['draft' => 'Draft', 'to_approve' => 'To Approve', 'approved' => 'Approved', 'refused' => 'Refused'] as $value => $label)
                    <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <input name="year" type="number" class="form-control form-control-sm" value="{{ $year }}" min="2000" max="2100">
            <button class="btn btn-oh-light btn-sm"><i class="bi bi-search"></i></button>
        </form>
    </div>
    <div class="oh-actions">
        <div class="d-flex gap-2">
            @if(auth()->user()?->isSuperAdmin() || auth()->user()?->hasAnyModulePermission(['wfh.request', 'wfh.manage']))
                <a href="{{ route('work-from-home.requests.create') }}" class="btn btn-oh">Create</a>
            @endif
        </div>
        <div class="leave-summary-pills">
            <span>Pending Requests: {{ $summary['to_approve'] }}</span>
            <span>Approved Requests: {{ $summary['approved'] }}</span>
            <span>Rejected Requests: {{ $summary['refused'] }}</span>
        </div>
        <div class="text-end small text-secondary">{{ $requests->firstItem() ?? 0 }}-{{ $requests->lastItem() ?? 0 }} / {{ $requests->total() }}</div>
    </div>
    <table class="oh-list-table leave-approval-table">
        <thead>
        <tr>
            <th>Employee</th>
            <th>Dates</th>
            <th class="text-end">Duration</th>
            <th>Company</th>
            <th>Work Plan</th>
            <th>Status</th>
            <th>Approval</th>
        </tr>
        </thead>
        <tbody>
        @forelse ($requests as $request)
            <tr>
                <td><a href="{{ route('work-from-home.requests.show', $request) }}">{{ $request->employee->full_name }}</a></td>
                <td>{{ $request->from_date->format('d/m/Y') }} - {{ $request->to_date->format('d/m/Y') }}</td>
                <td class="text-end">{{ number_format((float) $request->duration_days, 2) }} Days</td>
                <td>{{ $request->company?->name ?? '-' }}</td>
                <td>{{ $request->description }}</td>
                <td><span class="leave-status {{ $request->status }}">{{ ucfirst(str_replace('_', ' ', $request->status)) }}</span></td>
                <td>
                    @if($request->status === 'to_approve' && (auth()->user()?->isSuperAdmin() || auth()->user()?->hasAnyModulePermission(['wfh.approve', 'wfh.manage'])))
                        <div class="leave-actions-inline">
                            <form method="post" action="{{ route('work-from-home.approvals.approve', $request) }}">@csrf @method('patch')<button class="btn btn-oh btn-sm">Approve</button></form>
                            <form method="post" action="{{ route('work-from-home.approvals.refuse', $request) }}">@csrf @method('patch')<input type="hidden" name="reason" value="Refused from approval list"><button class="btn btn-oh-light btn-sm">Refuse</button></form>
                        </div>
                    @else
                        <span class="text-secondary small">{{ $request->approved_at?->format('d/m/Y H:i') ?? $request->refused_at?->format('d/m/Y H:i') }}</span>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="7" class="text-center text-secondary py-4">No work from home requests found.</td></tr>
        @endforelse
        </tbody>
    </table>
    <div class="p-3">{{ $requests->links() }}</div>
@endsection

@push('styles')
    <style>
        .content > section { padding-bottom: 0 !important; }
        .oh-searchbar select { min-width: 160px; }
        .oh-searchbar input[type="number"] { width: 100px; }
        .leave-summary-pills { align-items: center; display: flex; flex-wrap: wrap; gap: 8px; }
        .leave-summary-pills span { background: #f2f4f7; border: 1px solid #d0d5dd; color: #344054; padding: 5px 9px; }
        .leave-approval-table .text-end { text-align: right; }
        .leave-actions-inline { display: flex; gap: 6px; }
        .leave-status { border-radius: 3px; color: #fff; display: inline-block; font-size: 11px; font-weight: 700; padding: 4px 8px; text-transform: uppercase; }
        .leave-status.draft { background: #667085; }
        .leave-status.to_approve { background: #7e57a3; }
        .leave-status.approved { background: #16a34a; }
        .leave-status.refused { background: #dc2626; }
    </style>
@endpush
