@php
    $mustChangePassword = $mustChangePassword ?? (auth()->user()?->requiresPasswordReset() ?? false);
    $formAction = $formAction ?? (auth()->user()?->isEmployee() ? route('employee.password.update') : route('account.password.update'));
    $cancelUrl = $cancelUrl ?? (auth()->user()?->isSuperAdmin() ? route('dashboard') : route('employee.dashboard'));
@endphp

@extends('layouts.app', [
    'heading' => 'Account Security',
    'subheading' => $mustChangePassword ? 'Password reset required before continuing' : 'Change your password',
])

@section('content')
<div class="row justify-content-center">
    <div class="col-lg-6">
        @if ($mustChangePassword)
            <div class="alert alert-warning">
                <strong>Password Reset Required:</strong> Your administrator set a temporary password for your account. Enter that temporary password below as your Current Password and set a new personal password meeting all requirements before accessing the portal.
            </div>
        @endif

        <div class="card table-card">
            <div class="card-header bg-white fw-semibold">{{ $mustChangePassword ? 'Reset Temporary Password' : 'Change Password' }}</div>
            <div class="card-body">
                <form method="post" action="{{ $formAction }}">
                    @csrf
                    @method('put')

                    <div class="mb-3">
                        <label class="form-label" for="current_password">{{ $mustChangePassword ? 'Admin Temporary Password (Current)' : 'Current Password' }}</label>
                        <input
                            id="current_password"
                            name="current_password"
                            type="password"
                            class="form-control"
                            autocomplete="current-password"
                            required
                        >
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="password">New Password</label>
                        <input
                            id="password"
                            name="password"
                            type="password"
                            class="form-control"
                            autocomplete="new-password"
                            minlength="8"
                            required
                        >
                        <div class="form-text">
                            Requirements: at least 8 characters, at least 1 uppercase letter, 1 lowercase letter, 1 number, 1 symbol, and different from your current password.
                        </div>
                    </div>

                    <div class="mb-4">
                        <label class="form-label" for="password_confirmation">Confirm New Password</label>
                        <input
                            id="password_confirmation"
                            name="password_confirmation"
                            type="password"
                            class="form-control"
                            autocomplete="new-password"
                            minlength="8"
                            required
                        >
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">{{ $mustChangePassword ? 'Save New Password & Continue' : 'Update Password' }}</button>
                        @if (! $mustChangePassword)
                            <a href="{{ $cancelUrl }}" class="btn btn-outline-secondary">Cancel</a>
                        @endif
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
