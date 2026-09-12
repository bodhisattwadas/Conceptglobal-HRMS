@extends('layouts.app', ['heading' => 'Work From Home', 'subheading' => 'Request'])

@section('content')
    @include('work-from-home._nav')

    <div class="oh-page-title">
        <h1>Work From Home / {{ $request->employee->full_name }}</h1>
        <div class="small text-secondary">{{ $request->from_date->format('Y') }}</div>
    </div>
    <div class="oh-actions">
        <div class="d-flex gap-2">
            <a href="{{ route('work-from-home.requests.create') }}" class="btn btn-oh-light">Create</a>
            <a href="{{ $canApprove ? route('work-from-home.approvals') : route('work-from-home.my-requests') }}" class="btn btn-oh-light">Back to Requests</a>
            @if($canChange && in_array($request->status, ['draft', 'refused'], true))
                <a href="{{ route('work-from-home.requests.edit', $request) }}" class="btn btn-oh-light">Edit</a>
            @endif
        </div>
        <div></div>
    </div>
    <div class="px-3 py-1 bg-white border-bottom d-flex justify-content-between">
        <div class="d-flex gap-1">
            @if($request->status === 'to_approve' && $canApprove)
                <form method="post" action="{{ route('work-from-home.approvals.approve', $request) }}">@csrf @method('patch')<button class="btn btn-oh btn-sm">Approve</button></form>
                <form method="post" action="{{ route('work-from-home.approvals.refuse', $request) }}" class="d-flex gap-1">@csrf @method('patch')<input name="reason" class="form-control form-control-sm" maxlength="2000" placeholder="Refusal reason"><button class="btn btn-oh-light btn-sm">Refuse</button></form>
            @endif
            @if($canChange && $request->status === 'to_approve')
                <form method="post" action="{{ route('work-from-home.requests.withdraw', $request) }}">@csrf <button class="btn btn-oh-light btn-sm">Withdraw</button></form>
            @endif
            @if($canChange && $request->status === 'refused')
                <form method="post" action="{{ route('work-from-home.approvals.draft', $request) }}">@csrf @method('patch')<button class="btn btn-oh-light btn-sm">Mark as Draft</button></form>
            @endif
            @if($canChange && in_array($request->status, ['draft', 'refused'], true))
                <form method="post" action="{{ route('work-from-home.requests.submit', $request) }}">@csrf <button class="btn btn-oh btn-sm">Submit</button></form>
            @endif
            @if($canManage && $request->status === 'approved')
                <form method="post" action="{{ route('work-from-home.requests.cancel', $request) }}" class="d-flex gap-1">@csrf <input name="reason" class="form-control form-control-sm" maxlength="2000" required placeholder="Cancellation reason"><button class="btn btn-oh-light btn-sm">Cancel</button></form>
            @endif
            @if($canChange && $request->status === 'draft')
                <form method="post" action="{{ route('work-from-home.requests.destroy', $request) }}">@csrf @method('delete')<button class="btn btn-outline-danger btn-sm">Delete Draft</button></form>
            @endif
        </div>
        <div class="oh-statusbar">
            @foreach (['draft' => 'Draft', 'to_approve' => 'To Approve', 'approved' => 'Approved', 'refused' => 'Refused', 'cancelled' => 'Cancelled'] as $state => $label)
                <span @class(['oh-state', 'active' => $request->status === $state])>{{ $label }}</span>
            @endforeach
        </div>
    </div>

    <div class="oh-pattern">
        <div class="oh-sheet">
            <div class="wfh-summary-strip">
                <div><span>Status</span><strong>{{ ucfirst(str_replace('_', ' ', $request->status)) }}</strong></div>
                <div><span>Duration</span><strong>{{ number_format((float) $request->duration_days, 2) }} Days</strong></div>
                <div><span>Hours</span><strong>{{ number_format((float) $request->duration_hours, 2) }}</strong></div>
            </div>
            <div class="oh-row">
                <div class="oh-label">Request Type</div>
                <div class="oh-value">Work From Home</div>
                <div class="oh-label">Company</div>
                <div class="oh-value">{{ $request->company?->name ?? 'No company selected' }}</div>
                <div class="oh-label">Dates</div>
                <div class="oh-value">From {{ $request->from_date->format('d/m/Y') }} To {{ $request->to_date->format('d/m/Y') }}</div>
                <div class="oh-label">Employee</div>
                <div class="oh-value">{{ $request->employee->full_name }}</div>
                <div class="oh-label">Reason / Work Plan</div>
                <div class="oh-value">{{ $request->description }}</div>
            </div>
            <div class="wfh-audit">
                @if($request->requested_at)<div>Requested on {{ $request->requested_at->format('d/m/Y H:i') }}</div>@endif
                @if($request->approved_at)<div>Approved by {{ $request->approved_by }} on {{ $request->approved_at->format('d/m/Y H:i') }} (IP: {{ $request->approved_ip }})</div>@endif
                @if($request->refused_at)<div>Refused by {{ $request->refused_by }} on {{ $request->refused_at->format('d/m/Y H:i') }} (IP: {{ $request->refused_ip }})</div>@endif
                @foreach($request->workFromHomeStatusLogs as $log)
                    <div>{{ $log->created_at->format('d/m/Y H:i') }} — {{ $log->user?->name ?? 'System' }} changed {{ $log->from_status ?? 'new' }} to {{ $log->to_status }}@if($log->reason): {{ $log->reason }}@endif</div>
                @endforeach
            </div>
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
        .wfh-audit { border-top: 1px solid #eaecf0; color: #475467; margin-top: 18px; padding-top: 12px; }
        @media (max-width: 900px) { .wfh-summary-strip { grid-template-columns: 1fr; } }
    </style>
@endpush
