@extends('layouts.app', [
    'heading' => 'Account Security',
    'subheading' => 'Change your password',
])

@section('content')
<div class="row justify-content-center">
    <div class="col-lg-6">
        <div class="card table-card">
            <div class="card-header bg-white fw-semibold">Change Password</div>
            <div class="card-body">
                <form method="post" action="{{ route('account.password.update') }}">
                    @csrf
                    @method('put')

                    <div class="mb-3">
                        <label class="form-label" for="current_password">Current Password</label>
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
                        <div class="form-text">Must be at least 8 characters and different from your current password.</div>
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
                        <button type="submit" class="btn btn-primary">Update Password</button>
                        <a href="{{ auth()->user()?->isSuperAdmin() ? route('dashboard') : route('employee.dashboard') }}" class="btn btn-outline-secondary">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
