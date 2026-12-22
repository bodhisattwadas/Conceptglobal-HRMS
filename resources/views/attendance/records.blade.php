@extends('layouts.app', ['heading' => 'Attendances', 'subheading' => 'Attendance records'])

@section('content')
    @include('attendance._nav')

    <div class="oh-page-title">
        <h1>Attendances</h1>
        @if ($isSuperAdmin)
            <form method="get" action="{{ route('attendance.records') }}" class="oh-searchbar">
                @if ($month !== '')
                    <input type="hidden" name="month" value="{{ $month }}">
                @endif
                @if ($lateOnly)
                    <input type="hidden" name="late_only" value="1">
                @endif
                <input class="form-control form-control-sm" name="search" value="{{ $search }}" placeholder="Search employee...">
                <button type="submit" class="btn btn-sm btn-link text-dark p-0"><i class="bi bi-search"></i></button>
            </form>
        @endif
    </div>

    <div class="oh-actions">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <a href="{{ route('attendance.check') }}" class="btn btn-oh">Check In / Check Out</a>
            <form method="get" action="{{ route('attendance.records') }}" class="d-flex flex-wrap align-items-center gap-2">
                <input type="month" name="month" value="{{ $month }}" class="form-control form-control-sm" style="width: 160px;">
                @if ($isSuperAdmin && $employees->isNotEmpty())
                    <select name="employee_id" class="form-select form-select-sm" style="width: 190px;">
                        <option value="">All Employees</option>
                        @foreach ($employees as $emp)
                            <option value="{{ $emp->id }}" @selected($employeeIdFilter === $emp->id)>{{ $emp->full_name }}</option>
                        @endforeach
                    </select>
                @endif
                <label class="form-check-label d-inline-flex align-items-center gap-1 small">
                    <input type="checkbox" name="late_only" value="1" class="form-check-input mt-0" @checked($lateOnly)>
                    Late Arrivals Only
                </label>
                <button type="submit" class="btn btn-oh-light btn-sm">Filter</button>
                @if ($month !== '' || $lateOnly || $search !== '' || $employeeIdFilter > 0)
                    <a href="{{ route('attendance.records') }}" class="btn btn-oh-light btn-sm">Reset</a>
                @endif
            </form>
        </div>
        <div></div>
        <div class="text-end small text-secondary">{{ $records->firstItem() ?? 0 }}-{{ $records->lastItem() ?? 0 }} / {{ $records->total() }}</div>
    </div>

    <div class="bg-white border-bottom px-3 py-2 d-flex flex-wrap gap-3 align-items-center small">
        <span><strong>Month ({{ $summaryMonth }}):</strong></span>
        <span class="badge text-bg-warning text-dark">Late Days: {{ $lateDaysCount }}</span>
        <span class="badge text-bg-secondary">Triggered Leave Deductions: {{ number_format($lateLeaveDeductions, 2) }} day(s)</span>
        @if ($latePayrollDebits > 0)
            <span class="badge text-bg-danger">Salary Debit Days: {{ number_format($latePayrollDebits, 2) }} day(s)</span>
        @endif
        <span class="text-muted ms-auto">Policy: Past 10:30 AM in office = Late Arrival (2 Late days = 1 leave deduction)</span>
    </div>

    @if ($isSuperAdmin)
        <div class="bg-light border-bottom px-3 py-2">
            <form method="post" action="{{ route('attendance.records.store') }}" class="row g-2 align-items-end">
                @csrf
                <div class="col-md-3">
                    <label class="form-label form-label-sm mb-1">Employee</label>
                    <select name="employee_id" class="form-select form-select-sm" required>
                        <option value="">Select Employee</option>
                        @foreach ($employees as $emp)
                            <option value="{{ $emp->id }}">{{ $emp->full_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label form-label-sm mb-1">Date</label>
                    <input type="date" name="attendance_date" value="{{ now()->toDateString() }}" class="form-control form-control-sm" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label form-label-sm mb-1">Check In</label>
                    <input type="datetime-local" name="check_in_at" class="form-control form-control-sm" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label form-label-sm mb-1">Check Out</label>
                    <input type="datetime-local" name="check_out_at" class="form-control form-control-sm">
                </div>
                <div class="col-md-2">
                    <label class="form-label form-label-sm mb-1">Work Mode</label>
                    <select name="work_mode" class="form-select form-select-sm">
                        <option value="">Auto (WFH / Office)</option>
                        <option value="office">Office</option>
                        <option value="wfh">WFH</option>
                    </select>
                </div>
                <div class="col-md-1">
                    <button type="submit" class="btn btn-oh btn-sm w-100">Record</button>
                </div>
            </form>
        </div>
    @endif

    <table class="oh-list-table">
        <thead>
        <tr>
            <th>Employee</th>
            <th>Date</th>
            <th>Work Mode</th>
            <th>Check In</th>
            <th>Check Out</th>
            <th>Worked Hours</th>
            <th>Late Arrival</th>
            <th>Status</th>
            @if (config('attendance_app.enabled', false))
                <th>Captures</th>
            @endif
            @if ($isSuperAdmin)
                <th class="text-end">Action</th>
            @endif
        </tr>
        </thead>
        <tbody>
        @forelse ($records as $record)
            @php
                $tz = $employeeTimezones[$record->employee_id] ?? config('app.timezone', 'UTC');
            @endphp
            <tr>
                <td>{{ $record->employee?->full_name ?? '-' }}</td>
                <td>{{ $record->attendance_date->format('d/m/Y') }}</td>
                <td>{{ $record->work_mode === 'wfh' ? 'WFH' : 'Office' }}</td>
                <td>{{ $record->check_in_at?->copy()->timezone($tz)->format('H:i') ?? '-' }}</td>
                <td>{{ $record->check_out_at?->copy()->timezone($tz)->format('H:i') ?? '-' }}</td>
                <td>{{ sprintf('%02d:%02d', intdiv((int) $record->worked_minutes, 60), ((int) $record->worked_minutes) % 60) }}</td>
                <td>
                    @if ($record->arrival_status === 'wfh' || $record->work_mode === 'wfh')
                        <span class="badge text-bg-info">WFH</span>
                    @elseif ($record->is_late)
                        <span class="badge text-bg-danger">Late Arrival (+{{ $record->late_minutes }} min)</span>
                    @else
                        <span class="badge text-bg-success">On Time</span>
                    @endif
                </td>
                <td>{{ ucfirst($record->status) }}</td>
                @if (config('attendance_app.enabled', false))
                    <td>
                        @php
                            $availableCaptures = $record->captures->whereNull('purged_at');
                            $canSeePhoto = auth()->user()?->hasModulePermission('attendance.captures.view')
                                || (auth()->user()?->employee && (int) auth()->user()->employee->id === (int) $record->employee_id);
                        @endphp
                        @if ($availableCaptures->isNotEmpty() && $canSeePhoto)
                            @foreach ($availableCaptures as $cap)
                                <a href="{{ url('/api/attendance-app/v1/admin/captures/'.$cap->id.'/photo') }}"
                                   target="_blank"
                                   rel="noopener noreferrer"
                                   class="badge text-bg-light border text-decoration-none text-dark me-1">
                                    {{ $cap->punch_type === 'CHECK_OUT' ? 'Out Photo' : 'In Photo' }}
                                </a>
                            @endforeach
                        @else
                            <span class="text-muted small">-</span>
                        @endif
                    </td>
                @endif
                @if ($isSuperAdmin)
                    <td class="text-end">
                        <form method="post"
                              action="{{ route('attendance.records.destroy', $record) }}"
                              onsubmit="return confirm('Delete this attendance record (and any linked capture photos)?');">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2">Delete</button>
                        </form>
                    </td>
                @endif
            </tr>
        @empty
            @php
                $emptyColspan = 8 + (config('attendance_app.enabled', false) ? 1 : 0) + ($isSuperAdmin ? 1 : 0);
            @endphp
            <tr>
                <td colspan="{{ $emptyColspan }}" class="text-center text-secondary py-3">No attendance records found.</td>
            </tr>
        @endforelse
        </tbody>
    </table>
    <div class="p-3">{{ $records->links() }}</div>
@endsection

@push('styles')
    <style>
        .content > section { padding-bottom: 0 !important; }
    </style>
@endpush
