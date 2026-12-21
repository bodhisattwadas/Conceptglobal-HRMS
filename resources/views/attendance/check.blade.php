@extends('layouts.app', ['heading' => 'Attendances', 'subheading' => 'Check In / Check Out'])

@section('content')
    @include('attendance._nav')

    <div class="attendance-kiosk-bg">
        <section class="check-card">
            <div class="check-cover"></div>
            @if ($employee)
                <div class="check-avatar" style="background: {{ $employee->card_color }}">
                    @if ($employee->profile_photo_url)
                        <img src="{{ $employee->profile_photo_url }}" alt="{{ $employee->full_name }}">
                    @else
                        {{ $employee->initials }}
                    @endif
                </div>
                <div class="check-body">
                    @if ($errors->any())
                        <div class="alert alert-danger py-2 small mb-3">{{ $errors->first() }}</div>
                    @endif

                    <h1>{{ $employee->full_name }}</h1>
                    <h2>Want to {{ $isCheckedIn ? 'check out' : 'check in' }}?</h2>

                    <div class="mb-3 d-flex flex-wrap justify-content-center gap-2">
                        @if ($isWfhToday || ($record && $record->work_mode === 'wfh'))
                            <span class="badge text-bg-info">Work From Home (Late Exempt)</span>
                        @elseif ($record && $record->is_late)
                            <span class="badge text-bg-danger">Late Arrival (+{{ $record->late_minutes }} min past 10:30 AM)</span>
                        @elseif ($record && $record->check_in_at)
                            <span class="badge text-bg-success">
                                On Time ({{ $record->check_in_at->copy()->timezone($timezone)->format('H:i') }})
                            </span>
                        @else
                            <span class="badge text-bg-secondary">Office Cutoff: 10:30 AM ({{ $timezone }})</span>
                        @endif
                    </div>

                    <div class="work-hours">Today's work hours: {{ $worked }}</div>

                    @if (config('attendance_app.enabled', false) && config('attendance_app.retire_portal_self_checkin', true))
                        <div class="alert alert-info py-2 small my-3">
                            Browser self check-in is disabled. Please scan the office QR code using the QR Attendance app.
                        </div>
                        <a href="{{ url('/'.trim((string) config('attendance_app.path_prefix', 'attendance-app'), '/')) }}" class="btn btn-oh px-4 py-2">
                            <i class="bi bi-qr-code-scan me-1"></i> Open QR Attendance App
                        </a>
                    @else
                        <form method="post" action="{{ route('attendance.toggle') }}">
                            @csrf
                            <button class="check-button {{ $isCheckedIn ? 'checkout' : '' }}" title="Click to {{ $isCheckedIn ? 'check out' : 'check in' }}">
                                <i class="bi {{ $isCheckedIn ? 'bi-box-arrow-right' : 'bi-box-arrow-in-right' }}"></i>
                            </button>
                        </form>

                        <div class="click-label">Click to {{ $isCheckedIn ? 'check out' : 'check in' }}</div>
                    @endif

                    <div class="mt-4 pt-3 border-top d-flex justify-content-around text-secondary small">
                        <div>
                            <div class="fw-semibold text-dark">{{ $lateCountThisMonth }}</div>
                            <div>Late Days This Month</div>
                        </div>
                        <div>
                            <div class="fw-semibold text-dark">{{ number_format($lateDeductionsThisMonth, 2) }}</div>
                            <div>Late Leave Deductions</div>
                        </div>
                    </div>
                    <div class="mt-2 small text-muted">
                        2 Late office arrivals in a month deduct 1 leave (or salary debit if leave is exhausted).
                    </div>
                </div>
            @else
                <div class="check-avatar" style="background: #6e4c94">
                    {{ strtoupper(substr(auth()->user()?->name ?? 'SA', 0, 2)) }}
                </div>
                <div class="check-body">
                    @if ($errors->any())
                        <div class="alert alert-danger py-2 small mb-3">{{ $errors->first() }}</div>
                    @endif

                    <h1>{{ auth()->user()?->name ?? 'Administrator' }}</h1>
                    <h2>No Employee Profile Linked</h2>
                    <p class="text-secondary mb-4">
                        Your administrator account is not linked to an employee profile, so self check-in / check-out is unavailable. You can view and manage employee attendance logs from Attendance Records.
                    </p>
                    <a href="{{ route('attendance.records') }}" class="btn btn-oh">
                        Go to Attendance Records
                    </a>
                </div>
            @endif
        </section>
    </div>
@endsection

@push('styles')
    <style>
        .attendance-kiosk-bg {
            align-items: center;
            background: #aaa;
            display: flex;
            justify-content: center;
            margin: 0 -1.5rem -1.5rem;
            min-height: calc(100vh - 162px);
            padding: 4rem 1rem;
        }
        .check-card {
            background: #fff;
            border-radius: 2px;
            box-shadow: 0 1px 1px rgba(0,0,0,.1);
            overflow: hidden;
            position: relative;
            text-align: center;
            width: 550px;
        }
        .check-cover {
            background: linear-gradient(135deg, #8e819c, #dba4ad);
            height: 90px;
        }
        .check-avatar {
            align-items: center;
            border: 3px solid #fff;
            border-radius: 50%;
            color: #fff;
            display: flex;
            font-size: 1.4rem;
            font-weight: 700;
            height: 82px;
            justify-content: center;
            left: calc(50% - 41px);
            overflow: hidden;
            position: absolute;
            top: 38px;
            width: 82px;
        }
        .check-avatar img {
            height: 100%;
            object-fit: cover;
            width: 100%;
        }
        .check-body {
            padding: 38px 30px 30px;
        }
        .check-body h1 {
            font-size: 28px;
            font-weight: 800;
            margin: 0 0 4px;
        }
        .check-body h2 {
            font-size: 18px;
            font-weight: 800;
            margin-bottom: 16px;
        }
        .work-hours,
        .click-label {
            color: #6b7280;
            font-size: 16px;
            font-weight: 700;
            margin: 10px 0;
        }
        .check-button {
            align-items: center;
            background: #ffad0a;
            border: 0;
            border-radius: 8px;
            color: #344256;
            display: inline-flex;
            font-size: 88px;
            height: 140px;
            justify-content: center;
            width: 166px;
        }
        .check-button.checkout {
            background: #ffad0a;
        }
    </style>
@endpush
