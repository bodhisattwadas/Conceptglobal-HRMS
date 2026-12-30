@extends('layouts.app', ['heading' => 'Leaves', 'subheading' => 'Leave Request'])

@section('content')
    @include('leaves._nav', ['appTitle' => 'Leaves'])

    @php
        $isSuperAdmin = auth()->user()?->isSuperAdmin() ?? false;
        $ownEmployeeId = auth()->user()?->employee?->id;
        $isOwner = $ownEmployeeId && (int) $leaveRequest->employee_id === (int) $ownEmployeeId;
        $canEdit = $isSuperAdmin || ($isOwner && in_array($leaveRequest->status, ['draft', 'to_approve'], true));
        $canSubmit = ($isSuperAdmin || $isOwner) && $leaveRequest->status === 'draft';
        $canDelete = $isSuperAdmin || ($isOwner && in_array($leaveRequest->status, ['draft', 'to_approve', 'refused'], true));
    @endphp

    <div class="oh-page-title">
        <h1>Leave Request / {{ $leaveRequest->employee->full_name }} / {{ $leaveRequest->leaveType->name }}</h1>
        <div class="small text-secondary">{{ $leaveRequest->from_date->format('Y') }}</div>
    </div>
    <div class="oh-actions">
        <div class="d-flex gap-2">
            <a href="{{ route('leaves.requests.create') }}" class="btn btn-oh-light">Create</a>
            <a href="{{ route('leaves.requests') }}" class="btn btn-oh-light">{{ $isSuperAdmin ? 'Approvals' : 'Leave Requests' }}</a>
            @if($canEdit)
                <a href="{{ route('leaves.requests.edit', $leaveRequest) }}" class="btn btn-oh-light">Edit</a>
            @endif
        </div>
        <div></div>
    </div>
    <div class="px-3 py-1 bg-white border-bottom d-flex justify-content-between flex-wrap gap-2">
        <div class="d-flex gap-1 flex-wrap">
            @if($canSubmit)
                <form method="post" action="{{ route('leaves.requests.submit', $leaveRequest) }}">
                    @csrf
                    <button type="submit" class="btn btn-oh btn-sm">Submit</button>
                </form>
            @endif
            @if($isSuperAdmin)
                @if($leaveRequest->status === 'to_approve')
                    <form method="post" action="{{ route('leaves.approvals.approve', $leaveRequest) }}">
                        @csrf
                        @method('patch')
                        <button class="btn btn-oh btn-sm">Approve</button>
                    </form>
                    <form method="post" action="{{ route('leaves.approvals.refuse', $leaveRequest) }}">
                        @csrf
                        @method('patch')
                        <button class="btn btn-oh-light btn-sm">Refuse</button>
                    </form>
                @endif
                <form method="post" action="{{ route('leaves.approvals.draft', $leaveRequest) }}">
                    @csrf
                    @method('patch')
                    <button class="btn btn-oh-light btn-sm">Mark as Draft</button>
                </form>
            @endif
            @if($canDelete)
                <form method="post" action="{{ route('leaves.requests.destroy', $leaveRequest) }}" onsubmit="return confirm('Delete this leave request?');">
                    @csrf
                    @method('delete')
                    <button type="submit" class="btn btn-outline-danger btn-sm">{{ $leaveRequest->status === 'draft' ? 'Delete Draft' : 'Delete' }}</button>
                </form>
            @endif
        </div>
        <div class="oh-statusbar">
            @foreach (['draft' => 'Draft', 'to_approve' => 'To Approve', 'approved' => 'Approved', 'refused' => 'Refused'] as $state => $label)
                <span @class(['oh-state', 'active' => $leaveRequest->status === $state])>{{ $label }}</span>
            @endforeach
        </div>
    </div>

    @if ($errors->any())
        <div class="leave-alert">{{ $errors->first() }}</div>
    @endif

    <div class="oh-pattern">
        <div class="oh-sheet">
            <div class="leave-balance-strip">
                <div><span>Annual Entitlement</span><strong>{{ number_format((float) $balance['entitlement'], 2) }}</strong></div>
                <div><span>Leaves Availed</span><strong>{{ number_format((float) ($balance['approved_leave_days'] ?? $balance['used']), 2) }}</strong></div>
                <div><span>Late / WFH Deductions</span><strong>{{ number_format((float) ($balance['deducted_leave_days'] ?? 0), 2) }}</strong></div>
                <div><span>Remaining</span><strong>{{ number_format((float) $balance['remaining'], 2) }}</strong></div>
                <div><span>This Request</span><strong>{{ number_format((float) $leaveRequest->duration_days, 2) }}</strong></div>
            </div>

            <div class="oh-row">
                <div class="oh-label">Time Off Type</div>
                <div class="oh-value">{{ $leaveRequest->leaveType->name }}</div>
                <div class="oh-label">Remaining Legal Leaves</div>
                <div class="oh-value">{{ $leaveRequest->remaining_legal_leaves }}</div>
                <div class="oh-label">Dates</div>
                <div class="oh-value">From {{ $leaveRequest->from_date->format('d/m/Y') }} To {{ $leaveRequest->to_date->format('d/m/Y') }}</div>
                <div class="oh-label">Company</div>
                <div class="oh-value">{{ $leaveRequest->company?->name ?? 'No company selected' }}</div>
                <div class="oh-label">Duration</div>
                <div class="oh-value">{{ number_format((float) $leaveRequest->duration_days, 2) }} Days ({{ number_format((float) $leaveRequest->duration_hours, 2) }} Hours)</div>
                <div class="oh-label">Description</div>
                <div class="oh-value">{{ $leaveRequest->description }}</div>
            </div>

            <div class="mt-4">
                <ul class="nav nav-tabs">
                    <li class="nav-item"><button class="nav-link active">Pending Works</button></li>
                    <li class="nav-item"><button class="nav-link">Approval Trail</button></li>
                </ul>
                <table class="oh-list-table mt-3">
                    <thead>
                    <tr>
                        <th>Task</th>
                        <th>Project</th>
                        <th>Description</th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse ($leaveRequest->pendingWorks as $work)
                        <tr>
                            <td>{{ $work->task }}</td>
                            <td>{{ $work->project }}</td>
                            <td>{{ $work->description }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="text-secondary">No pending work added.</td></tr>
                    @endforelse
                    </tbody>
                </table>

                <div class="leave-audit">
                    @if($leaveRequest->requested_at)<div>Requested on {{ $leaveRequest->requested_at->format('d/m/Y H:i') }}</div>@endif
                    @if($leaveRequest->approved_at)<div>Approved by {{ $leaveRequest->approved_by }} on {{ $leaveRequest->approved_at->format('d/m/Y H:i') }}@if($isSuperAdmin) (IP: {{ $leaveRequest->approved_ip }})@endif</div>@endif
                    @if($leaveRequest->refused_at)<div>Refused by {{ $leaveRequest->refused_by }} on {{ $leaveRequest->refused_at->format('d/m/Y H:i') }}@if($isSuperAdmin) (IP: {{ $leaveRequest->refused_ip }})@endif</div>@endif
                </div>
            </div>
        </div>
        <div class="oh-chatter">
            <div class="d-flex gap-4 text-purple">
                <span>Send message</span>
                <span>Log note</span>
                <span><i class="bi bi-clock"></i> Schedule activity</span>
            </div>
            <div class="text-center my-3 fw-semibold">Planned activities</div>
        </div>
    </div>
@endsection

@push('styles')
    <style>
        .content > section { padding-bottom: 0 !important; }
        .leave-alert { background: #fef3f2; border: 1px solid #fecdca; color: #b42318; padding: 10px 16px; }
        .leave-balance-strip { display: grid; gap: 10px; grid-template-columns: repeat(5, 1fr); margin-bottom: 24px; }
        .leave-balance-strip div { background: #f8fafc; border: 1px solid #dfe3e8; padding: 12px; }
        .leave-balance-strip span { color: #667085; display: block; font-size: 12px; margin-bottom: 5px; text-transform: uppercase; }
        .leave-balance-strip strong { color: #344054; display: block; font-size: 24px; }
        .leave-audit { border-top: 1px solid #eaecf0; color: #475467; margin-top: 18px; padding-top: 12px; }
        @media (max-width: 900px) { .leave-balance-strip { grid-template-columns: 1fr; } }
    </style>
@endpush
