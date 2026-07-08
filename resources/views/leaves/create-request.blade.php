@extends('layouts.app', ['heading' => 'Leaves', 'subheading' => 'Create Time Off'])

@section('content')
    @include('leaves._nav', ['appTitle' => 'Leaves'])

    <div class="oh-page-title"><h1>My Time Off / New</h1></div>
    <form method="post" action="{{ route('leaves.requests.store') }}">
        @csrf
        <div class="oh-actions">
            <div class="d-flex gap-2">
                <button class="btn btn-oh">Save</button>
                <a href="{{ route('leaves.requests') }}" class="btn btn-oh-light">Discard</a>
            </div>
            <div class="leave-policy-note">Annual paid leave entitlement: {{ number_format((float) $settings->annual_leave_days, 2) }} days</div>
            <div></div>
        </div>
        @if ($errors->any())
            <div class="leave-alert">{{ $errors->first() }}</div>
        @endif
        <div class="oh-pattern">
            <div class="oh-sheet">
                <div class="leave-help-band">
                    Approved paid leave requests consume the yearly balance. Unpaid leave types do not consume the 12-day paid leave entitlement.
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Employee</label>
                        <select name="employee_id" class="form-select" required>
                            @foreach ($employees as $employee)
                                <option value="{{ $employee->id }}" @selected((int) old('employee_id') === $employee->id)>{{ $employee->full_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Time Off Type</label>
                        <select name="leave_type_id" class="form-select" required>
                            @foreach ($types as $type)
                                <option value="{{ $type->id }}" @selected((int) old('leave_type_id') === $type->id)>{{ $type->name }}{{ $type->is_paid ? '' : ' (Unpaid)' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">From Date</label>
                        <input name="from_date" type="date" class="form-control" value="{{ old('from_date') }}" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">To Date</label>
                        <input name="to_date" type="date" class="form-control" value="{{ old('to_date') }}" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Company</label>
                        <select name="company_id" class="form-select">
                            <option value="">Select company</option>
                            @foreach ($companies as $company)
                                <option value="{{ $company->id }}" @selected((int) old('company_id') === $company->id)>{{ $company->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-bold">Description</label>
                        <textarea name="description" rows="3" class="form-control">{{ old('description') }}</textarea>
                    </div>
                </div>
            </div>
        </div>
    </form>
@endsection

@push('styles')
    <style>
        .content > section { padding-bottom: 0 !important; }
        .leave-policy-note { color: #475467; font-weight: 600; }
        .leave-alert { background: #fef3f2; border-bottom: 1px solid #fecdca; color: #b42318; padding: 10px 16px; }
        .leave-help-band { background: #f8fafc; border: 1px solid #dfe3e8; color: #475467; margin-bottom: 18px; padding: 10px 12px; }
    </style>
@endpush
