@extends('layouts.app', ['heading' => 'Work From Home', 'subheading' => 'Request'])

@section('content')
    @include('work-from-home._nav')

    @php
        $tierLabel = match ($request->wfh_tier) {
            'intimation' => 'Intimation Only',
            'sr_manager_approval' => 'Sr. Manager Approval',
            default => 'Standard',
        };
        $srManager = $request->intimatedTo ?? $request->employee?->workInformation?->reportingManager;
        $specificDates = collect($request->requested_dates ?? []);
        $excessAbsenceAction = \Illuminate\Support\Facades\Route::has('work-from-home.excess-absence')
            ? route('work-from-home.excess-absence')
            : url('/work-from-home/excess-absence');
        $canEdit = $canEdit ?? ($canChange && ($canManage
            ? in_array($request->status, ['draft', 'to_approve', 'refused', 'approved'], true)
            : in_array($request->status, ['draft', 'to_approve', 'refused'], true)));
        $canDelete = $canDelete ?? ($canChange && ($canManage || in_array($request->status, ['draft', 'to_approve', 'refused'], true)));
    @endphp

    <div class="oh-page-title">
        <h1>Work From Home / {{ $request->employee->full_name }}</h1>
        <div class="small text-secondary">{{ $request->from_date->format('Y') }}</div>
    </div>
    <div class="oh-actions">
        <div class="d-flex gap-2">
            <a href="{{ route('work-from-home.requests.create') }}" class="btn btn-oh-light">Create</a>
            <a href="{{ $canApprove ? route('work-from-home.approvals') : route('work-from-home.my-requests') }}" class="btn btn-oh-light">Back to Requests</a>
            @if($canEdit)
                <a href="{{ route('work-from-home.requests.edit', $request) }}" class="btn btn-oh-light">Edit</a>
            @endif
        </div>
        <div></div>
    </div>
    <div class="px-3 py-1 bg-white border-bottom d-flex justify-content-between flex-wrap gap-2">
        <div class="d-flex gap-1 flex-wrap">
            @if($request->status === 'to_approve' && $canApprove)
                <form method="post" action="{{ route('work-from-home.approvals.approve', $request) }}">@csrf @method('patch')<button class="btn btn-oh btn-sm">Approve</button></form>
                <form method="post" action="{{ route('work-from-home.approvals.refuse', $request) }}" class="d-flex gap-1">@csrf @method('patch')<input name="reason" class="form-control form-control-sm" maxlength="2000" placeholder="Refusal reason"><button class="btn btn-oh-light btn-sm">Refuse</button></form>
            @endif
            @if($canChange && $request->status === 'to_approve')
                <form method="post" action="{{ route('work-from-home.requests.withdraw', $request) }}">@csrf <button class="btn btn-oh-light btn-sm">Withdraw</button></form>
            @endif
            @if($canApprove && $request->status === 'refused')
                <form method="post" action="{{ route('work-from-home.approvals.draft', $request) }}">@csrf @method('patch')<button class="btn btn-oh-light btn-sm">Mark as Draft</button></form>
            @endif
            @if($canChange && in_array($request->status, ['draft', 'refused'], true))
                <form method="post" action="{{ route('work-from-home.requests.submit', $request) }}">@csrf <button class="btn btn-oh btn-sm">Submit</button></form>
            @endif
            @if($canManage && $request->status === 'approved')
                <form method="post" action="{{ route('work-from-home.requests.cancel', $request) }}" class="d-flex gap-1">@csrf <input name="reason" class="form-control form-control-sm" maxlength="2000" required placeholder="Cancellation reason"><button class="btn btn-oh-light btn-sm">Cancel</button></form>
            @endif
            @if($canDelete)
                <form method="post" action="{{ route('work-from-home.requests.destroy', $request) }}" onsubmit="return confirm('Delete this Work From Home request?');">
                    @csrf
                    @method('delete')
                    <button type="submit" class="btn btn-outline-danger btn-sm">{{ $request->status === 'draft' ? 'Delete Draft' : 'Delete' }}</button>
                </form>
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
                <div><span>WFH Tier</span><strong>{{ $tierLabel }}</strong></div>
                <div><span>Duration</span><strong>{{ number_format((float) $request->duration_days, 2) }} Days</strong></div>
                <div>
                    <span>Monthly Quota ({{ $quotaSummary['month'] ?? $request->from_date->format('Y-m') }})</span>
                    <strong>{{ $quotaSummary['used_total'] ?? 0 }} / {{ $quotaSummary['monthly_limit'] ?? 4 }}</strong>
                </div>
            </div>
            <div class="oh-row">
                <div class="oh-label">Request Type</div>
                <div class="oh-value">Work From Home ({{ $tierLabel }})</div>
                <div class="oh-label">Company</div>
                <div class="oh-value">{{ $request->company?->name ?? 'No company selected' }}</div>
                <div class="oh-label">Specific Dates</div>
                <div class="oh-value">
                    @if($specificDates->isNotEmpty())
                        <div class="d-flex flex-wrap gap-1">
                            @foreach($specificDates as $dateStr)
                                <span class="badge text-bg-light border">{{ \Carbon\Carbon::parse($dateStr)->format('d/m/Y') }}</span>
                            @endforeach
                        </div>
                    @else
                        From {{ $request->from_date->format('d/m/Y') }} To {{ $request->to_date->format('d/m/Y') }}
                    @endif
                </div>
                <div class="oh-label">Employee</div>
                <div class="oh-value">{{ $request->employee->full_name }}</div>
                <div class="oh-label">Sr. Manager</div>
                <div class="oh-value">{{ $srManager?->full_name ?? 'Not assigned' }}</div>
                <div class="oh-label">Hours</div>
                <div class="oh-value">{{ number_format((float) $request->duration_hours, 2) }} hrs</div>
                <div class="oh-label">Reason / Work Plan</div>
                <div class="oh-value">{{ $request->description }}</div>
            </div>

            @if($request->wfhDays->isNotEmpty())
                <div class="mt-4">
                    <h2 class="h6 fw-bold mb-2">Per-Day WFH Policy Breakdown</h2>
                    <table class="oh-list-table">
                        <thead>
                        <tr>
                            <th>Date</th>
                            <th>Month</th>
                            <th>Tier</th>
                            <th>Status</th>
                            <th>Sr. Manager</th>
                            <th>Approved At</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($request->wfhDays->sortBy('wfh_date') as $day)
                            <tr>
                                <td>{{ $day->wfh_date->format('d/m/Y') }}</td>
                                <td>{{ $day->billing_month }}</td>
                                <td>{{ $day->tier === 'intimation' ? 'Intimation (Days 1-2)' : 'Prior Sr. Manager Approval (Days 3-4)' }}</td>
                                <td>{{ ucfirst(str_replace('_', ' ', $day->status)) }}</td>
                                <td>{{ $day->srManager?->full_name ?? '-' }}</td>
                                <td>{{ $day->approved_at?->format('d/m/Y H:i') ?? '-' }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if(! empty($canRecordExcess))
                <div class="wfh-excess-box mt-4">
                    <div class="fw-bold mb-2 text-danger">HR Action: Record Excess WFH / Unapproved Absence Deduction</div>
                    <div class="small text-secondary mb-2">
                        Deducts 1 day from available leave balance, and records a pending salary debit for any post-exhaustion remainder.
                    </div>
                    <form method="post" action="{{ $excessAbsenceAction }}" class="row g-2 align-items-end">
                        @csrf
                        <input type="hidden" name="employee_id" value="{{ $request->employee_id }}">
                        <div class="col-md-3">
                            <label class="form-label small fw-bold mb-1">Absence Date</label>
                            <input type="date" name="absence_date" class="form-control form-control-sm" value="{{ $request->from_date->toDateString() }}" required>
                        </div>
                        <div class="col-md-7">
                            <label class="form-label small fw-bold mb-1">Reason</label>
                            <input type="text" name="reason" class="form-control form-control-sm" maxlength="255" placeholder="Unapproved excess WFH (>4 days/month) / office absence">
                        </div>
                        <div class="col-md-2">
                            <button type="submit" class="btn btn-outline-danger btn-sm w-100">Record Deduction</button>
                        </div>
                    </form>
                </div>
            @endif

            <div class="wfh-audit">
                @if($request->requested_at)<div>Requested on {{ $request->requested_at->format('d/m/Y H:i') }}</div>@endif
                @if($request->intimated_at)<div>Intimated to {{ $request->intimatedTo?->full_name ?? 'Sr. Manager' }} on {{ $request->intimated_at->format('d/m/Y H:i') }}</div>@endif
                @if($request->approved_at)<div>Approved by {{ $request->approved_by }} on {{ $request->approved_at->format('d/m/Y H:i') }}@if($canManage) (IP: {{ $request->approved_ip }})@endif</div>@endif
                @if($request->refused_at)<div>Refused by {{ $request->refused_by }} on {{ $request->refused_at->format('d/m/Y H:i') }}@if($canManage) (IP: {{ $request->refused_ip }})@endif</div>@endif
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
        .wfh-summary-strip { display: grid; gap: 10px; grid-template-columns: repeat(4, 1fr); margin-bottom: 24px; }
        .wfh-summary-strip div { background: #f8fafc; border: 1px solid #dfe3e8; padding: 12px; }
        .wfh-summary-strip span { color: #667085; display: block; font-size: 12px; margin-bottom: 5px; text-transform: uppercase; }
        .wfh-summary-strip strong { color: #344054; display: block; font-size: 20px; }
        .wfh-excess-box { background: #fef2f2; border: 1px solid #fecaca; padding: 12px 14px; }
        .wfh-audit { border-top: 1px solid #eaecf0; color: #475467; margin-top: 18px; padding-top: 12px; }
        @media (max-width: 900px) { .wfh-summary-strip { grid-template-columns: 1fr; } }
    </style>
@endpush
