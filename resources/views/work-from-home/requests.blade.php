@extends('layouts.app', ['heading' => 'Work From Home', 'subheading' => 'Requests'])

@section('content')
    @include('work-from-home._nav')

    @php
        $excessAbsenceAction = \Illuminate\Support\Facades\Route::has('work-from-home.excess-absence')
            ? route('work-from-home.excess-absence')
            : url('/work-from-home/excess-absence');
        $wfhUser = auth()->user();
        $wfhAccess = app(\App\Services\WorkFromHomeAccessService::class);
        $canManageAllWfh = $wfhUser && $wfhAccess->canManageAll($wfhUser);
        $ownWfhEmployeeId = $wfhUser ? $wfhAccess->employee($wfhUser)?->id : null;
    @endphp

    <div class="oh-page-title">
        <h1>{{ $pageTitle ?? 'Work From Home Requests' }}</h1>
        <form class="oh-searchbar" method="get">
            <select name="status" class="form-select form-select-sm">
                <option value="">All Statuses</option>
                @foreach(['draft' => 'Draft', 'to_approve' => 'To Approve', 'approved' => 'Approved', 'refused' => 'Refused', 'cancelled' => 'Cancelled'] as $value => $label)
                    <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <input name="year" type="number" class="form-control form-control-sm" value="{{ $year }}" min="2000" max="2100">
            <button class="btn btn-oh-light btn-sm"><i class="bi bi-search"></i></button>
        </form>
    </div>

    <div class="oh-actions">
        <div class="d-flex gap-2">
            @if(auth()->user() && app(\App\Services\WorkFromHomeAccessService::class)->canRequest(auth()->user()))
                <a href="{{ route('work-from-home.requests.create') }}" class="btn btn-oh">Apply for WFH</a>
            @endif
        </div>
        <div class="leave-summary-pills">
            <span>Pending Requests: {{ $summary['to_approve'] }}</span>
            <span>Approved Requests: {{ $summary['approved'] }}</span>
            <span>Rejected Requests: {{ $summary['refused'] }}</span>
            @if(! empty($myQuota))
                <span class="wfh-quota-pill-inline">
                    {{ $currentMonth ?? $myQuota['month'] }} Quota: Intimation {{ $myQuota['intimation_used'] }}/2 | Prior Approval {{ $myQuota['approval_used'] }}/2 | Total {{ $myQuota['used_total'] }}/4
                </span>
            @endif
        </div>
        <div class="text-end small text-secondary">{{ $requests->firstItem() ?? 0 }}-{{ $requests->lastItem() ?? 0 }} / {{ $requests->total() }}</div>
    </div>

    @if(! empty($canRecordExcess) && isset($employees) && $employees->isNotEmpty())
        <div class="bg-white border-bottom px-3 py-2">
            <form method="post" action="{{ $excessAbsenceAction }}" class="row g-2 align-items-end">
                @csrf
                <div class="col-md-3">
                    <label class="form-label small fw-bold mb-1">Record Excess WFH Absence (HR)</label>
                    <select name="employee_id" class="form-select form-select-sm" required>
                        <option value="">Select Employee</option>
                        @foreach($employees as $emp)
                            <option value="{{ $emp->id }}">{{ $emp->full_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold mb-1">Absence Date</label>
                    <input type="date" name="absence_date" class="form-control form-control-sm" value="{{ now()->toDateString() }}" required>
                </div>
                <div class="col-md-5">
                    <label class="form-label small fw-bold mb-1">Reason</label>
                    <input type="text" name="reason" class="form-control form-control-sm" maxlength="255" placeholder="Unapproved excess WFH (>4 days/month) / office absence">
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-outline-danger btn-sm w-100">Deduct 1 Day</button>
                </div>
            </form>
        </div>
    @endif

    <table class="oh-list-table leave-approval-table">
        <thead>
        <tr>
            <th>Employee</th>
            <th>Specific Dates</th>
            <th>WFH Tier</th>
            <th>Sr. Manager</th>
            <th class="text-end">Duration</th>
            <th>Company</th>
            <th>Work Plan</th>
            <th>Status</th>
            <th>Approval</th>
            <th>Actions</th>
        </tr>
        </thead>
        <tbody>
        @forelse ($requests as $request)
            @php
                $datesList = collect($request->requested_dates ?? []);
                $srManager = $request->intimatedTo ?? $request->employee?->workInformation?->reportingManager;
                $tierLabel = match ($request->wfh_tier) {
                    'intimation' => 'Intimation Only',
                    'sr_manager_approval' => 'Sr. Manager Approval',
                    default => 'Standard',
                };
                $canChangeRow = $canManageAllWfh || ($wfhUser && $wfhAccess->canRequest($wfhUser) && (int) $request->employee_id === (int) $ownWfhEmployeeId);
                $canEditRow = $canChangeRow && ($canManageAllWfh
                    ? in_array($request->status, ['draft', 'to_approve', 'refused', 'approved'], true)
                    : in_array($request->status, ['draft', 'to_approve', 'refused'], true));
                $canDeleteRow = $canChangeRow && ($canManageAllWfh || in_array($request->status, ['draft', 'to_approve', 'refused'], true));
            @endphp
            <tr>
                <td><a href="{{ route('work-from-home.requests.show', $request) }}">{{ $request->employee->full_name }}</a></td>
                <td>
                    @if($datesList->isNotEmpty())
                        <div class="d-flex flex-wrap gap-1">
                            @foreach($datesList as $d)
                                <span class="badge text-bg-light border">{{ \Carbon\Carbon::parse($d)->format('d/m/Y') }}</span>
                            @endforeach
                        </div>
                    @else
                        {{ $request->from_date->format('d/m/Y') }} - {{ $request->to_date->format('d/m/Y') }}
                    @endif
                </td>
                <td>
                    <span class="wfh-tier-badge {{ $request->wfh_tier ?? 'standard' }}">{{ $tierLabel }}</span>
                </td>
                <td>{{ $srManager?->full_name ?? '-' }}</td>
                <td class="text-end">{{ number_format((float) $request->duration_days, 2) }} Days</td>
                <td>{{ $request->company?->name ?? '-' }}</td>
                <td>{{ $request->description }}</td>
                <td><span class="leave-status {{ $request->status }}">{{ ucfirst(str_replace('_', ' ', $request->status)) }}</span></td>
                <td>
                    @if($request->status === 'to_approve' && in_array($request->id, $approvableIds ?? [], true))
                        <div class="leave-actions-inline">
                            <form method="post" action="{{ route('work-from-home.approvals.approve', $request) }}">@csrf @method('patch')<button class="btn btn-oh btn-sm">Approve</button></form>
                            <form method="post" action="{{ route('work-from-home.approvals.refuse', $request) }}">@csrf @method('patch')<input type="hidden" name="reason" value="Refused from approval list"><button class="btn btn-oh-light btn-sm">Refuse</button></form>
                        </div>
                    @else
                        <span class="text-secondary small">
                            @if($request->wfh_tier === 'intimation' && $request->intimated_at)
                                Intimated {{ $request->intimated_at->format('d/m/Y H:i') }}
                            @else
                                {{ $request->approved_at?->format('d/m/Y H:i') ?? $request->refused_at?->format('d/m/Y H:i') }}
                            @endif
                        </span>
                    @endif
                </td>
                <td>
                    <div class="leave-actions-inline">
                        <a href="{{ route('work-from-home.requests.show', $request) }}" class="btn btn-oh-light btn-sm">View</a>
                        @if($canEditRow)
                            <a href="{{ route('work-from-home.requests.edit', $request) }}" class="btn btn-oh-light btn-sm">Edit</a>
                        @endif
                        @if($canDeleteRow)
                            <form method="post" action="{{ route('work-from-home.requests.destroy', $request) }}" onsubmit="return confirm('Delete this Work From Home request?');">
                                @csrf
                                @method('delete')
                                <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                            </form>
                        @endif
                    </div>
                </td>
            </tr>
        @empty
            <tr><td colspan="10" class="text-center text-secondary py-4">No work from home requests found.</td></tr>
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
        .leave-summary-pills .wfh-quota-pill-inline { background: #f8f5fc; border-color: #d8c8f0; color: #5b21b6; font-weight: 600; }
        .leave-approval-table .text-end { text-align: right; }
        .leave-actions-inline { display: flex; gap: 6px; }
        .wfh-tier-badge { border-radius: 3px; display: inline-block; font-size: 11px; font-weight: 700; padding: 3px 7px; }
        .wfh-tier-badge.intimation { background: #e0f2fe; color: #0369a1; }
        .wfh-tier-badge.sr_manager_approval { background: #fef3c7; color: #92400e; }
        .wfh-tier-badge.standard { background: #f1f5f9; color: #475569; }
        .leave-status { border-radius: 3px; color: #fff; display: inline-block; font-size: 11px; font-weight: 700; padding: 4px 8px; text-transform: uppercase; }
        .leave-status.draft { background: #667085; }
        .leave-status.to_approve { background: #7e57a3; }
        .leave-status.approved { background: #16a34a; }
        .leave-status.refused { background: #dc2626; }
        .leave-status.cancelled { background: #475569; }
    </style>
@endpush
