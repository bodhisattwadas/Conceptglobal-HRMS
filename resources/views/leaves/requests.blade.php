@extends('layouts.app', ['heading' => 'Leaves', 'subheading' => auth()->user()?->isSuperAdmin() ? 'Approvals' : 'Leave Requests'])

@section('content')
    @include('leaves._nav', ['appTitle' => 'Leaves'])

    @php
        $isSuperAdmin = auth()->user()?->isSuperAdmin() ?? false;
        $ownEmployeeId = auth()->user()?->employee?->id;
    @endphp

    <div class="oh-page-title">
        <h1>Leave Requests</h1>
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
            <a href="{{ route('leaves.requests.create') }}" class="btn btn-oh">Create</a>
        </div>
        <div class="leave-summary-pills">
            <span>Pending Requests: {{ $summary['to_approve'] }}</span>
            <span>Approved Requests: {{ $summary['approved'] }}</span>
            <span>Rejected Requests: {{ $summary['refused'] }}</span>
            <span>Deducted (Late / WFH): {{ number_format((float) ($summary['deducted_days'] ?? 0), 2) }}</span>
            <span>Remaining Balance: {{ number_format((float) ($summary['remaining_days'] ?? 0), 2) }}</span>
        </div>
        <div class="text-end small text-secondary">{{ $requests->firstItem() ?? 0 }}-{{ $requests->lastItem() ?? 0 }} / {{ $requests->total() }}</div>
    </div>
    <table class="oh-list-table leave-approval-table">
        <thead>
        <tr>
            <th>Employee</th>
            <th>Time Off Type</th>
            <th>Dates</th>
            <th class="text-end">Duration</th>
            <th class="text-end">Deducted</th>
            <th class="text-end">Remaining</th>
            <th>Status</th>
            <th>Approval</th>
            <th>Actions</th>
        </tr>
        </thead>
        <tbody>
        @forelse ($requests as $request)
            @php
                $isOwnRequest = $ownEmployeeId && (int) $request->employee_id === (int) $ownEmployeeId;
                $canEditRow = $isSuperAdmin || ($isOwnRequest && in_array($request->status, ['draft', 'to_approve'], true));
                $canDeleteRow = $isSuperAdmin || ($isOwnRequest && in_array($request->status, ['draft', 'to_approve', 'refused'], true));
            @endphp
            <tr>
                <td><a href="{{ route('leaves.requests.show', $request) }}">{{ $request->employee->full_name }}</a></td>
                <td>{{ $request->leaveType->name }}</td>
                <td>{{ $request->from_date->format('d/m/Y') }} - {{ $request->to_date->format('d/m/Y') }}</td>
                <td class="text-end">{{ number_format((float) $request->duration_days, 2) }} Days</td>
                <td class="text-end">{{ number_format((float) ($request->current_deducted_leave_days ?? 0), 2) }}</td>
                <td class="text-end">{{ number_format((float) $request->current_remaining_leave_days, 2) }}</td>
                <td><span class="leave-status {{ $request->status }}">{{ ucfirst(str_replace('_', ' ', $request->status)) }}</span></td>
                <td>
                    @if($request->status === 'to_approve' && $isSuperAdmin)
                        <div class="leave-actions-inline">
                            <form method="post" action="{{ route('leaves.approvals.approve', $request) }}">@csrf @method('patch')<button class="btn btn-oh btn-sm">Approve</button></form>
                            <form method="post" action="{{ route('leaves.approvals.refuse', $request) }}">@csrf @method('patch')<button class="btn btn-oh-light btn-sm">Refuse</button></form>
                        </div>
                    @elseif($request->status === 'to_approve')
                        <span class="text-secondary small">Pending Approval</span>
                    @else
                        <span class="text-secondary small">{{ $request->approved_at?->format('d/m/Y H:i') ?? $request->refused_at?->format('d/m/Y H:i') }}</span>
                    @endif
                </td>
                <td>
                    <div class="leave-actions-inline">
                        <a href="{{ route('leaves.requests.show', $request) }}" class="btn btn-oh-light btn-sm">View</a>
                        @if($canEditRow)
                            <a href="{{ route('leaves.requests.edit', $request) }}" class="btn btn-oh-light btn-sm">Edit</a>
                        @endif
                        @if($canDeleteRow)
                            <form method="post" action="{{ route('leaves.requests.destroy', $request) }}" onsubmit="return confirm('Delete this leave request?');">
                                @csrf
                                @method('delete')
                                <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                            </form>
                        @endif
                    </div>
                </td>
            </tr>
        @empty
            <tr><td colspan="9" class="text-center text-secondary py-4">No leave requests found.</td></tr>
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
