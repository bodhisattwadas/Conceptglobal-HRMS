@extends('layouts.app', ['heading' => 'Leaves', 'subheading' => 'Settings'])

@section('content')
    @include('leaves._nav', ['appTitle' => 'Leaves'])

    <form method="post" action="{{ route('leaves.settings.update') }}">
        @csrf
        <div class="oh-page-title">
            <h1>Leave Settings</h1>
        </div>
        <div class="oh-actions">
            <div class="d-flex gap-2">
                <button class="btn btn-oh">Save</button>
                <a href="{{ route('leaves.requests') }}" class="btn btn-oh-light">Discard</a>
            </div>
            <div></div>
            <div></div>
        </div>

        @if ($errors->any())
            <div class="leave-alert">{{ $errors->first() }}</div>
        @endif

        <main class="leave-settings-page">
            <section class="leave-settings-panel">
                <div class="settings-band">Leaves Policy</div>
                <div class="settings-grid">
                    <div class="settings-block">
                        <h2>Annual Entitlement</h2>
                        <p>Each employee receives this many paid leave days per calendar year.</p>
                        <label>Annual Paid Leaves / Employee</label>
                        <input name="annual_leave_days" type="number" step="0.01" min="0" value="{{ old('annual_leave_days', $settings->annual_leave_days ?? 12) }}">
                    </div>
                    <div class="settings-block">
                        <h2>Approval</h2>
                        <p>Control whether submitted leave requests need manager approval before they are final.</p>
                        <label class="checkbox-row">
                            <input type="checkbox" name="approval_required" value="1" @checked(old('approval_required', $settings->approval_required ?? true))>
                            Require manager approval
                        </label>
                    </div>
                </div>
            </section>

            <section class="leave-settings-panel">
                <div class="settings-band">Leave Configuration</div>
                <div class="settings-grid compact">
                    <div class="settings-block">
                        <h2>Time Off Types</h2>
                        <p>Create and manage leave categories such as paid leave, sick leave, and unpaid leave.</p>
                        <a href="{{ route('leaves.types') }}" class="btn btn-oh-light">Manage Time Off Types</a>
                    </div>
                </div>
            </section>
            <section class="leave-settings-panel">
                <div class="settings-band">Leaves Reminder</div>
                <div class="settings-grid compact">
                    <div class="settings-block">
                        <h2>Reminder Timing</h2>
                        <p>Send reminders to leave managers before an approved leave starts.</p>
                        <label>Days Before</label>
                        <input name="leave_reminder_days_before" type="number" min="0" max="365" value="{{ old('leave_reminder_days_before', $settings->leave_reminder_days_before) }}">
                    </div>
                    <div class="settings-block">
                        <h2>Reminder Status</h2>
                        <p>Turn leave reminder notifications on or off.</p>
                        <label class="checkbox-row">
                            <input type="checkbox" name="leave_reminder_enabled" value="1" @checked(old('leave_reminder_enabled', $settings->leave_reminder_enabled))>
                            Enable leave reminders
                        </label>
                    </div>
                </div>
            </section>
        </main>
    </form>
@endsection

@push('styles')
    <style>
        .content > section { padding-bottom: 0 !important; }
        .leave-alert { background: #fef3f2; border-bottom: 1px solid #fecdca; color: #b42318; padding: 10px 16px; }
        .leave-settings-page { background: #fff; min-height: calc(100vh - 134px); padding: 24px; }
        .leave-settings-panel { border: 1px solid #dfe3e8; margin-bottom: 18px; max-width: 980px; }
        .settings-band { background: #e9ecef; font-size: 16px; font-weight: 700; padding: 8px 18px; }
        .settings-grid { display: grid; gap: 34px; grid-template-columns: 1fr 1fr; padding: 24px; }
        .settings-grid.compact { max-width: 760px; }
        .settings-block { border-left: 1px solid #d0d5dd; padding-left: 24px; }
        .settings-block h2 { font-size: 17px; font-weight: 700; margin: 0 0 8px; }
        .settings-block p { color: #667085; margin-bottom: 18px; max-width: 360px; }
        .settings-block label { display: block; font-weight: 700; margin-bottom: 8px; }
        .settings-block input[type="number"] { border: 1px solid #d0d5dd; border-radius: 6px; height: 38px; padding: 6px 10px; width: 150px; }
        .checkbox-row { align-items: center; display: flex !important; font-weight: 400 !important; gap: 8px; margin-top: 4px; }
        .checkbox-row input { height: 16px; width: 16px; }
        @media (max-width: 900px) { .settings-grid { grid-template-columns: 1fr; } .leave-settings-page { padding: 14px; } }
    </style>
@endpush


