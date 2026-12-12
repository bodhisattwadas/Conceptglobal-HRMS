@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'New Reimbursement'])

@section('content')
    @include('payroll._nav')
    <div class="loan-title">Reimbursements / New Request</div>

    <section class="loan-sheet">
        <form method="post" action="{{ route('payroll.reimbursements.store') }}" enctype="multipart/form-data">
            @csrf
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Employee</label>
                    @if($canSelectEmployee ?? false)
                        <select name="employee_id" class="form-select" required>
                            @foreach($employees as $emp)
                                <option value="{{ $emp->id }}" @selected((int) old('employee_id') === $emp->id)>{{ $emp->full_name }}</option>
                            @endforeach
                        </select>
                    @else
                        @php($selfEmp = $employees->first())
                        <input type="text" class="form-control" value="{{ $selfEmp?->full_name }}" readonly>
                    @endif
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Title</label>
                    <input type="text" name="title" class="form-control" value="{{ old('title') }}" placeholder="e.g. Client travel taxi fare" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Category</label>
                    <select name="category" class="form-select" required>
                        @foreach($categories as $category)
                            <option value="{{ $category }}" @selected(old('category') === $category)>{{ $category }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Expense Date</label>
                    <input type="date" name="expense_date" class="form-control" value="{{ old('expense_date', now()->toDateString()) }}" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold">Amount</label>
                    <input type="number" step="0.01" min="0.01" name="amount" class="form-control" value="{{ old('amount') }}" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold">Currency</label>
                    <input type="text" name="currency_code" class="form-control" value="{{ old('currency_code', $defaultCurrencyCode) }}" maxlength="10">
                </div>
                <div class="col-12">
                    <label class="form-label fw-semibold">Description</label>
                    <textarea name="description" class="form-control" rows="3" placeholder="Provide expense details...">{{ old('description') }}</textarea>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Primary Supporting Document</label>
                    <input type="file" name="document" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx">
                    <div class="form-text">Accepted formats: PDF, JPG, PNG, WEBP, DOC, DOCX (max 10 MB). Stored privately.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Additional Supporting Documents</label>
                    <input type="file" name="documents[]" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx" multiple>
                    <div class="form-text">Optional: upload multiple receipts or invoices.</div>
                </div>
            </div>

            <div class="mt-4 d-flex gap-2">
                <button type="submit" class="btn btn-oh">Submit Reimbursement</button>
                <a href="{{ route('payroll.reimbursements.index') }}" class="btn btn-oh-light">Cancel</a>
            </div>
        </form>
    </section>
@endsection
