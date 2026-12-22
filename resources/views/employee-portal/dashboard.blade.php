@extends('layouts.app', ['heading' => 'Employee Dashboard', 'subheading' => $employee->full_name])

@section('content')
@php
    $work = $employee->workInformation;
    $attendanceLabel = 'Not Checked In';
    $attendanceBadge = 'text-bg-secondary';
    if ($todayAttendance && $todayAttendance->check_out_at) {
        $attendanceLabel = 'Checked Out';
        $attendanceBadge = 'text-bg-success';
    } elseif ($todayAttendance && $todayAttendance->check_in_at) {
        $attendanceLabel = 'Checked In';
        $attendanceBadge = 'text-bg-primary';
    }
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 mb-1">{{ $employee->full_name }}</h1>
        <div class="text-secondary">
            {{ $work?->jobPosition?->name ? $work->jobPosition->name.' · ' : '' }}{{ $work?->department?->name ?? 'Employee' }}
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('attendance.check') }}" class="btn btn-primary">
            <i class="bi bi-calendar-check"></i>
            Check In / Out
        </a>
        <a href="{{ route('employee.timesheets.index') }}" class="btn btn-outline-secondary">My Timesheets</a>
        <a href="{{ route('employee.payslips.index') }}" class="btn btn-outline-secondary">My Payslips</a>
        <a href="{{ route('employee.profile.edit') }}" class="btn btn-outline-primary">Edit Profile</a>
        <a href="{{ route('employee.password.edit') }}" class="btn btn-outline-dark">
            <i class="bi bi-key"></i>
            Change Password
        </a>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-6 col-xl-3">
        <div class="card metric p-3 h-100">
            <div class="d-flex justify-content-between align-items-start mb-1">
                <div class="text-secondary small">Today's Attendance</div>
                <span class="badge {{ $attendanceBadge }}">{{ $attendanceLabel }}</span>
            </div>
            <div class="fw-semibold">
                @if ($todayAttendance?->check_in_at)
                    In: {{ $todayAttendance->check_in_at->timezone($timezone)->format('h:i A') }}
                    @if ($todayAttendance->check_out_at)
                        · Out: {{ $todayAttendance->check_out_at->timezone($timezone)->format('h:i A') }}
                    @endif
                @else
                    No check-in recorded today
                @endif
            </div>
            <div class="small text-secondary mt-1">
                Mode: {{ $isWfhToday || $todayAttendance?->work_mode === 'wfh' ? 'Work From Home' : 'Office' }}
                @if ($todayAttendance?->is_late)
                    · <span class="text-danger">Late ({{ $todayAttendance->late_minutes }} min)</span>
                @endif
            </div>
        </div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="card metric p-3 h-100">
            <div class="d-flex justify-content-between align-items-start mb-1">
                <div class="text-secondary small">Leave Balance ({{ $leaveSummary['financial_year_label'] }})</div>
                <a href="{{ route('leaves.my') }}" class="small text-decoration-none">Details</a>
            </div>
            <div class="h3 mb-0">{{ number_format((float) $leaveSummary['remaining'], 2) }} <span class="fs-6 text-secondary fw-normal">/ {{ number_format((float) $leaveSummary['entitlement'], 2) }} days</span></div>
            <div class="small text-secondary mt-1">Used: {{ number_format((float) $leaveSummary['used'], 2) }} days</div>
        </div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="card metric p-3 h-100">
            <div class="d-flex justify-content-between align-items-start mb-1">
                <div class="text-secondary small">WFH Quota ({{ $wfhQuota['month'] }})</div>
                <a href="{{ route('work-from-home.my-requests') }}" class="small text-decoration-none">My WFH</a>
            </div>
            <div class="h3 mb-0">{{ $wfhQuota['total_remaining'] }} <span class="fs-6 text-secondary fw-normal">/ {{ $wfhQuota['monthly_limit'] }} left</span></div>
            <div class="small text-secondary mt-1">Used this month: {{ $wfhQuota['used_total'] }} day(s)</div>
        </div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="card metric p-3 h-100">
            <div class="d-flex justify-content-between align-items-start mb-1">
                <div class="text-secondary small">Approved Payslips</div>
                <a href="{{ route('employee.payslips.index') }}" class="small text-decoration-none">Download</a>
            </div>
            <div class="h3 mb-0">{{ $approvedPayslipsCount }}</div>
            <div class="small text-secondary mt-1">
                Projects: {{ $projects->count() }} · Recent Hours: {{ number_format($totalHours, 2) }}
            </div>
        </div>
    </div>
</div>

<div class="card table-card mb-4">
    <div class="card-header bg-white fw-semibold">Quick Self-Service</div>
    <div class="card-body d-flex flex-wrap gap-2">
        <a href="{{ route('attendance.check') }}" class="btn btn-sm btn-light border"><i class="bi bi-calendar-check"></i> Check In/Out</a>
        <a href="{{ route('attendance.records') }}" class="btn btn-sm btn-light border"><i class="bi bi-clock"></i> Attendance Records</a>
        <a href="{{ route('leaves.my') }}" class="btn btn-sm btn-light border"><i class="bi bi-briefcase"></i> Leave Balance</a>
        <a href="{{ route('leaves.requests.create') }}" class="btn btn-sm btn-light border"><i class="bi bi-plus-circle"></i> Apply Leave</a>
        <a href="{{ route('work-from-home.my-requests') }}" class="btn btn-sm btn-light border"><i class="bi bi-house-check"></i> WFH Requests</a>
        <a href="{{ route('work-from-home.requests.create') }}" class="btn btn-sm btn-light border"><i class="bi bi-laptop"></i> Apply WFH</a>
        <a href="{{ route('employee.payslips.index') }}" class="btn btn-sm btn-light border"><i class="bi bi-receipt"></i> My Payslips</a>
        <a href="{{ route('employee.timesheets.index') }}" class="btn btn-sm btn-light border"><i class="bi bi-clock-history"></i> My Timesheets</a>
        <a href="{{ route('payroll.reimbursements.index') }}" class="btn btn-sm btn-light border"><i class="bi bi-cash-coin"></i> Reimbursements</a>
        <a href="{{ route('loans.index') }}" class="btn btn-sm btn-light border"><i class="bi bi-bank"></i> Loans</a>
        <a href="{{ route('employee.profile.edit') }}" class="btn btn-sm btn-light border"><i class="bi bi-person-gear"></i> Edit Profile</a>
    </div>
</div>

<div class="card table-card mb-4">
    <div class="card-header bg-white fw-semibold">My Work Information</div>
    <div class="card-body">
        <div class="row g-3 small">
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Badge ID</div>
                <div class="fw-semibold">{{ $employee->badge_id ?: '-' }}</div>
            </div>
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Company</div>
                <div class="fw-semibold">{{ $work?->company?->name ?? '-' }}</div>
            </div>
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Department</div>
                <div class="fw-semibold">{{ $work?->department?->name ?? '-' }}</div>
            </div>
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Job Position</div>
                <div class="fw-semibold">{{ $work?->jobPosition?->name ?? '-' }}</div>
            </div>
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Reporting Manager</div>
                <div class="fw-semibold">{{ $work?->reportingManager?->full_name ?? '-' }}</div>
            </div>
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Date Joining</div>
                <div class="fw-semibold">{{ $work?->date_joining?->format('d/m/Y') ?? '-' }}</div>
            </div>
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Work Location</div>
                <div class="fw-semibold">{{ $work?->work_location ?? '-' }}</div>
            </div>
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Working Hours</div>
                <div class="fw-semibold">{{ $work?->working_hours ?? '-' }}</div>
            </div>
        </div>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="card table-card">
            <div class="card-header bg-white d-flex justify-content-between align-items-center">
                <span class="fw-semibold">My Projects</span>
                <span class="badge text-bg-light">{{ $projects->count() }}</span>
            </div>
            <div class="card-body p-0">
                <table class="table mb-0">
                    <thead><tr><th>Project</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse($projects as $project)
                            <tr><td>{{ $project->name }}</td><td>{{ ucfirst(str_replace('_', ' ', $project->status)) }}</td></tr>
                        @empty
                            <tr><td colspan="2" class="text-secondary">No projects assigned yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="card table-card">
            <div class="card-header bg-white d-flex justify-content-between align-items-center">
                <span class="fw-semibold">My Recent Timesheets</span>
                <a href="{{ route('employee.timesheets.index') }}" class="small text-decoration-none">View All</a>
            </div>
            <div class="card-body p-0">
                <table class="table mb-0 align-middle">
                    <thead><tr><th>Date</th><th>Project</th><th class="text-end">Hours</th><th>Status</th><th class="text-end">Action</th></tr></thead>
                    <tbody>
                        @forelse($timesheets as $row)
                            <tr>
                                <td>{{ $row->date?->format('d/m/Y') }}</td>
                                <td>{{ $row->project?->name }}</td>
                                <td class="text-end">{{ number_format((float) $row->hours_spent, 2) }}</td>
                                <td>{{ ucfirst($row->status) }}</td>
                                <td class="text-end">
                                    <a href="{{ route('employee.timesheets.show', $row) }}" class="btn btn-sm btn-outline-primary">View</a>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-secondary">No timesheets synced yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
