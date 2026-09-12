@extends('layouts.app', ['heading' => 'Work From Home', 'subheading' => 'Edit Request'])

@section('content')
    @include('work-from-home._nav')

    <div class="oh-page-title"><h1>Work From Home / Edit</h1></div>
    <form method="post" action="{{ route('work-from-home.requests.update', $requestModel) }}">
        @csrf
        @method('put')
        <div class="oh-actions">
            <div class="d-flex gap-2">
                <button class="btn btn-oh">Save</button>
                <a href="{{ route('work-from-home.requests.show', $requestModel) }}" class="btn btn-oh-light">Discard</a>
            </div>
            <div></div><div></div>
        </div>
        <div class="oh-pattern">
            <div class="oh-sheet">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Employee</label>
                        <select name="employee_id" class="form-select" required>
                            @foreach ($employees as $employee)
                                <option value="{{ $employee->id }}" @selected((int) old('employee_id', $requestModel->employee_id) === $employee->id)>{{ $employee->full_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Company</label>
                        <select name="company_id" class="form-select">
                            <option value="">Select company</option>
                            @foreach ($companies as $company)
                                <option value="{{ $company->id }}" @selected((int) old('company_id', $requestModel->company_id) === $company->id)>{{ $company->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6"><label class="form-label fw-bold">From Date</label><input name="from_date" type="date" class="form-control" value="{{ old('from_date', $requestModel->from_date->toDateString()) }}" required></div>
                    <div class="col-md-6"><label class="form-label fw-bold">To Date</label><input name="to_date" type="date" class="form-control" value="{{ old('to_date', $requestModel->to_date->toDateString()) }}" required></div>
                    <div class="col-12"><label class="form-label fw-bold">Reason / Work Plan</label><textarea name="description" rows="4" maxlength="2000" class="form-control" required>{{ old('description', $requestModel->description) }}</textarea></div>
                </div>
            </div>
        </div>
    </form>
@endsection
