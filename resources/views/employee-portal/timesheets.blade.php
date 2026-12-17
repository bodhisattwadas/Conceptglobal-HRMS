@extends('layouts.app', [
    'heading' => 'My Timesheets',
    'subheading' => $employee->full_name,
])

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 mb-1">My Timesheets</h1>
        <div class="text-secondary">Desktop-synced timesheet entries recorded under your account.</div>
    </div>
    <div class="d-flex align-items-center gap-2">
        <span class="badge text-bg-light border text-dark px-3 py-2">
            Total Hours: {{ number_format((float) $totalHours, 2) }}
        </span>
        <a href="{{ route('employee.dashboard') }}" class="btn btn-outline-secondary">Back to Dashboard</a>
    </div>
</div>

<div class="card table-card mb-3">
    <div class="card-body">
        <form method="get" action="{{ route('employee.timesheets.index') }}" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label small text-secondary mb-1">Project</label>
                <select name="project_id" class="form-select form-select-sm">
                    <option value="">All Assigned Projects</option>
                    @foreach ($projects as $project)
                        <option value="{{ $project->id }}" @selected((int) $selectedProjectId === $project->id)>{{ $project->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small text-secondary mb-1">Status</label>
                <select name="status" class="form-select form-select-sm">
                    <option value="">All Statuses</option>
                    @foreach (['draft', 'running', 'submitted', 'approved', 'rejected'] as $statusOption)
                        <option value="{{ $statusOption }}" @selected($selectedStatus === $statusOption)>{{ ucfirst($statusOption) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-5 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-primary">Filter</button>
                @if ($selectedStatus !== '' || $selectedProjectId > 0)
                    <a href="{{ route('employee.timesheets.index') }}" class="btn btn-sm btn-outline-secondary">Reset</a>
                @endif
            </div>
        </form>
    </div>
</div>

<div class="card table-card">
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Date</th>
                    <th>Project</th>
                    <th>Task</th>
                    <th>Description</th>
                    <th>Billable</th>
                    <th>Status</th>
                    <th class="text-end">Hours</th>
                    <th class="text-end">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($timesheets as $timesheet)
                    @php
                        $badgeClass = match ($timesheet->status) {
                            'approved' => 'text-bg-success',
                            'submitted' => 'text-bg-primary',
                            'running' => 'text-bg-info',
                            'rejected' => 'text-bg-danger',
                            default => 'text-bg-secondary',
                        };
                    @endphp
                    <tr>
                        <td>{{ $timesheet->date?->format('d/m/Y') ?? '-' }}</td>
                        <td class="fw-semibold">{{ $timesheet->project?->name ?? '-' }}</td>
                        <td>{{ $timesheet->task?->title ?? '-' }}</td>
                        <td class="text-secondary">{{ \Illuminate\Support\Str::limit($timesheet->description ?: '-', 60) }}</td>
                        <td>{{ $timesheet->is_billable ? 'Yes' : 'No' }}</td>
                        <td>
                            <span class="badge {{ $badgeClass }}">{{ ucfirst($timesheet->status) }}</span>
                        </td>
                        <td class="text-end fw-semibold">{{ number_format((float) $timesheet->hours_spent, 2) }}</td>
                        <td class="text-end">
                            <a href="{{ route('employee.timesheets.show', $timesheet) }}" class="btn btn-sm btn-outline-primary">
                                View
                            </a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="text-center text-secondary py-4">No desktop-synced timesheets found.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($timesheets->hasPages())
        <div class="card-footer bg-white">
            {{ $timesheets->links() }}
        </div>
    @endif
</div>
@endsection
