@extends('layouts.app', [
    'heading' => 'My Timesheet',
    'subheading' => $employee->full_name,
])

@section('content')
@php
    $timerSeconds = (int) ($timesheet->timer_elapsed_seconds ?? 0);
    $timerHours = intdiv($timerSeconds, 3600);
    $timerMinutes = intdiv($timerSeconds % 3600, 60);
    $timerRestSeconds = $timerSeconds % 60;
    $badgeClass = match ($timesheet->status) {
        'approved' => 'text-bg-success',
        'submitted' => 'text-bg-primary',
        'running' => 'text-bg-info',
        'rejected' => 'text-bg-danger',
        default => 'text-bg-secondary',
    };
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div class="d-flex align-items-center gap-2">
        <h1 class="h4 mb-0">Timesheet Detail</h1>
        <span class="badge {{ $badgeClass }}">{{ ucfirst($timesheet->status) }}</span>
    </div>
    <a href="{{ route('employee.timesheets.index') }}" class="btn btn-outline-secondary">Back to My Timesheets</a>
</div>

<div class="card table-card mb-4">
    <div class="card-header bg-white fw-semibold">
        {{ $timesheet->description ?: 'Timesheet Entry' }}
    </div>
    <div class="card-body">
        <div class="row g-3 small">
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Date</div>
                <div class="fw-semibold">{{ $timesheet->date?->format('d/m/Y') ?? '-' }}</div>
            </div>
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Project</div>
                <div class="fw-semibold">{{ $timesheet->project?->name ?? '-' }}</div>
            </div>
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Task</div>
                <div class="fw-semibold">{{ $timesheet->task?->title ?? '-' }}</div>
            </div>
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Department</div>
                <div class="fw-semibold">{{ $timesheet->department?->name ?? '-' }}</div>
            </div>
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Hours Spent</div>
                <div class="fw-semibold">{{ number_format((float) $timesheet->hours_spent, 2) }} h</div>
            </div>
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Total Timer</div>
                <div class="fw-semibold">{{ $timerHours }} hr {{ $timerMinutes }} min {{ $timerRestSeconds }} sec</div>
            </div>
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Billable</div>
                <div class="fw-semibold">{{ $timesheet->is_billable ? 'Yes' : 'No' }}</div>
            </div>
            <div class="col-md-4 col-lg-3">
                <div class="text-secondary">Time Window</div>
                <div class="fw-semibold">
                    @if ($timesheet->start_time || $timesheet->end_time)
                        {{ $timesheet->start_time ?: '-' }} – {{ $timesheet->end_time ?: '-' }}
                    @else
                        -
                    @endif
                </div>
            </div>
            @if ($timesheet->rejection_reason)
                <div class="col-12">
                    <div class="text-secondary">Rejection Reason</div>
                    <div class="text-danger fw-semibold">{{ $timesheet->rejection_reason }}</div>
                </div>
            @endif
        </div>
    </div>
</div>

<div class="card table-card mb-4">
    <div class="card-header bg-white fw-semibold">Work Timer Log</div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Action</th>
                    <th>Time</th>
                    <th>Elapsed</th>
                    <th>Total</th>
                    <th>Note</th>
                </tr>
            </thead>
            <tbody>
                @forelse (($timesheet->timer_logs ?? []) as $log)
                    <tr>
                        <td>{{ $log['action'] ?? '' }}</td>
                        <td>{{ $log['time'] ?? '' }}</td>
                        <td>{{ $log['elapsed'] ?? '' }}</td>
                        <td>{{ $log['total'] ?? '' }}</td>
                        <td>{{ $log['note'] ?? '' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="text-secondary text-center py-3">No timer activity recorded.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card table-card">
    <div class="card-header bg-white fw-semibold">Status Log</div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Changed At</th>
                    <th>From</th>
                    <th>To</th>
                    <th>Reason</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($timesheet->logs as $log)
                    <tr>
                        <td>{{ $log->changed_at?->format('d/m/Y H:i') ?? '-' }}</td>
                        <td>{{ $log->old_status ?: '-' }}</td>
                        <td>{{ $log->new_status }}</td>
                        <td>{{ $log->reason ?: '-' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="text-secondary text-center py-3">No status changes logged.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
