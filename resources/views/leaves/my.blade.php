@extends('layouts.app', ['heading' => 'Leaves', 'subheading' => 'My Leave & Balance'])

@section('content')
    @include('leaves._nav', ['appTitle' => 'Leaves'])

    <div class="oh-page-title">
        <h1>My Leave &amp; Balance</h1>
        <form class="oh-searchbar" method="get">
            @if(auth()->user()?->isSuperAdmin() && $employees->isNotEmpty())
                <select name="employee_id" class="form-select form-select-sm">
                    @foreach($employees as $emp)
                        <option value="{{ $emp->id }}" @selected($employee && $employee->id === $emp->id)>{{ $emp->full_name }}</option>
                    @endforeach
                </select>
            @endif
            <input name="year" type="number" class="form-control form-control-sm" value="{{ $year }}" min="2000" max="2100">
            <button class="btn btn-oh-light btn-sm"><i class="bi bi-search"></i></button>
        </form>
    </div>

    <div class="oh-actions">
        <div class="d-flex gap-2">
            <a href="{{ route('leaves.requests.create') }}" class="btn btn-oh">Apply for Leave</a>
            <a href="{{ route('leaves.requests') }}" class="btn btn-oh-light">Leave Requests</a>
        </div>
        <div class="text-center small fw-semibold text-secondary">
            @if($employee)
                {{ $employee->full_name }} &middot; {{ $year }}
            @else
                No employee profile selected
            @endif
        </div>
        <div class="text-end small text-secondary">{{ $history->count() }} {{ \Illuminate\Support\Str::plural('entry', $history->count()) }}</div>
    </div>

    <div class="oh-pattern">
        <div class="oh-sheet">
            @if(! $employee || ! $balanceSummary)
                <div class="leave-empty-state">
                    <h3>No Active Employee Profile Found</h3>
                    <p class="mb-0 text-secondary">Link an active employee profile to view leave balance and history of leave availed.</p>
                </div>
            @else
                <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                    <h2 class="leave-section-title mb-0">Current Leave Balance ({{ $year }})</h2>
                    <span class="small text-secondary">
                        Total Used: <strong>{{ number_format((float) $balanceSummary['used'], 2) }}</strong> day(s)
                    </span>
                </div>

                <div class="leave-balance-strip">
                    <div class="balance-card">
                        <span>Annual Entitlement</span>
                        <strong>{{ number_format((float) ($balanceSummary['annualEntitlement'] ?? $balanceSummary['entitlement']), 2) }}</strong>
                    </div>
                    <div class="balance-card">
                        <span>Leaves Availed</span>
                        <strong>{{ number_format((float) $balanceSummary['approved_leave_days'], 2) }}</strong>
                    </div>
                    <div class="balance-card balance-card-deduction">
                        <span>Late / WFH Deductions</span>
                        <strong>{{ number_format((float) $balanceSummary['deducted_leave_days'], 2) }}</strong>
                    </div>
                    <div class="balance-card balance-card-remaining">
                        <span>Current Balance</span>
                        <strong>{{ number_format((float) $balanceSummary['remaining'], 2) }}</strong>
                    </div>
                </div>

                <h2 class="leave-section-title">History of Leave Availed</h2>
                @php
                    $isSuperAdmin = auth()->user()?->isSuperAdmin() ?? false;
                    $ownEmployeeId = auth()->user()?->employee?->id;
                @endphp
                <table class="oh-list-table leave-history-table">
                    <thead>
                    <tr>
                        <th>Date</th>
                        <th>Type / Source</th>
                        <th class="text-end">Days</th>
                        <th>Pay Basis</th>
                        <th>Status</th>
                        <th>Description / Reason</th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse($history as $entry)
                        @php
                            $entryStatus = $entry['status'] ?? '';
                            $entryEmployeeId = $entry['employee_id'] ?? null;
                            $isOwnEntry = $ownEmployeeId && $entryEmployeeId && (int) $entryEmployeeId === (int) $ownEmployeeId;
                            $isLeaveRequestEntry = ($entry['category'] ?? null) === 'leave_request' && ! empty($entry['id']);
                            $canEditEntry = $isLeaveRequestEntry && ($isSuperAdmin || ($isOwnEntry && in_array($entryStatus, ['draft', 'to_approve'], true)));
                            $canDeleteEntry = $isLeaveRequestEntry && ($isSuperAdmin || ($isOwnEntry && in_array($entryStatus, ['draft', 'to_approve', 'refused'], true)));
                        @endphp
                        <tr>
                            <td>
                                {{ $entry['date'] }}
                                @if(!empty($entry['end_date']) && $entry['end_date'] !== $entry['date'])
                                    &ndash; {{ $entry['end_date'] }}
                                @endif
                            </td>
                            <td>
                                <div class="fw-semibold">{{ $entry['type_label'] }}</div>
                                <div class="small text-secondary">
                                    {{ $entry['category'] === 'deduction' ? 'System Deduction' : 'Leave Request' }}
                                </div>
                            </td>
                            <td class="text-end">{{ number_format((float) $entry['days'], 2) }}</td>
                            <td>{{ $entry['is_paid'] ? 'Paid' : 'Unpaid' }}</td>
                            <td>
                                <span class="leave-status {{ $entry['status'] }}">
                                    {{ ucfirst(str_replace('_', ' ', $entry['status'])) }}
                                </span>
                            </td>
                            <td>
                                <div>{{ $entry['description'] }}</div>
                                @if(!empty($entry['reference_url']) || $canEditEntry || $canDeleteEntry)
                                    <div class="d-inline-flex align-items-center gap-2 mt-1">
                                        @if(!empty($entry['reference_url']))
                                            <a href="{{ $entry['reference_url'] }}" class="btn btn-oh-light btn-sm">View</a>
                                        @endif
                                        @if($canEditEntry)
                                            <a href="{{ route('leaves.requests.edit', $entry['id']) }}" class="btn btn-oh-light btn-sm">Edit</a>
                                        @endif
                                        @if($canDeleteEntry)
                                            <form method="post" action="{{ route('leaves.requests.destroy', $entry['id']) }}" onsubmit="return confirm('Delete this leave request?');">
                                                @csrf
                                                @method('delete')
                                                <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                                            </form>
                                        @endif
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center text-secondary py-4">
                                No leave availed or leave deductions recorded for {{ $year }}.
                            </td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>
            @endif
        </div>
    </div>
@endsection

@push('styles')
    <style>
        .content > section { padding-bottom: 0 !important; }
        .oh-searchbar select { min-width: 200px; }
        .oh-searchbar input[type="number"] { width: 100px; }
        .leave-section-title { color: #344054; font-size: 16px; font-weight: 700; margin: 0 0 12px; }
        .leave-balance-strip { display: grid; gap: 12px; grid-template-columns: repeat(4, 1fr); margin-bottom: 24px; }
        .balance-card { background: #f8fafc; border: 1px solid #dfe3e8; padding: 14px; }
        .balance-card span { color: #667085; display: block; font-size: 12px; margin-bottom: 6px; text-transform: uppercase; }
        .balance-card strong { color: #344054; display: block; font-size: 24px; }
        .balance-card-deduction strong { color: #b42318; }
        .balance-card-remaining { background: #f5f3ff; border-color: #d9d6fe; }
        .balance-card-remaining strong { color: #5925dc; }
        .leave-empty-state { border: 1px dashed #d0d5dd; padding: 36px 20px; text-align: center; }
        .leave-empty-state h3 { color: #344054; font-size: 18px; margin-bottom: 8px; }
        .leave-history-table .text-end { text-align: right; }
        .leave-status { border-radius: 3px; color: #fff; display: inline-block; font-size: 11px; font-weight: 700; padding: 4px 8px; text-transform: uppercase; }
        .leave-status.draft { background: #667085; }
        .leave-status.to_approve { background: #7e57a3; }
        .leave-status.approved { background: #16a34a; }
        .leave-status.refused { background: #dc2626; }
        .leave-status.deducted { background: #b45309; }
        @media (max-width: 900px) { .leave-balance-strip { grid-template-columns: 1fr; } }
    </style>
@endpush
