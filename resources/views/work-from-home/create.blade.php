@extends('layouts.app', ['heading' => 'Work From Home', 'subheading' => 'Create Request'])

@section('content')
    @include('work-from-home._nav')

    @php($selectedEmployeeId = (int) old('employee_id', $selectedEmployeeId ?: $employees->first()?->id))

    <div class="oh-page-title"><h1>Work From Home / New</h1></div>
    <form method="post" action="{{ route('work-from-home.requests.store') }}">
        @csrf
        <div class="oh-actions">
            <div class="d-flex gap-2">
                <button class="btn btn-oh">Save</button>
                <a href="{{ route('work-from-home.requests') }}" class="btn btn-oh-light">Discard</a>
            </div>
            <div class="wfh-date-range-total" data-date-range-total>Total Days: <strong>0.00</strong></div>
            <div></div>
        </div>
        <div class="oh-pattern">
            <div class="oh-sheet">
                <div class="wfh-help-band">
                    Work from home requests follow the same approval status flow as leave requests and do not consume paid leave balance.
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Employee</label>
                        <select name="employee_id" class="form-select" required>
                            @foreach ($employees as $employee)
                                <option value="{{ $employee->id }}" @selected($selectedEmployeeId === $employee->id)>{{ $employee->full_name }}</option>
                            @endforeach
                        </select>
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
                    <div class="col-md-6">
                        <label class="form-label fw-bold">From Date</label>
                        <input name="from_date" type="date" class="form-control" value="{{ old('from_date') }}" required data-from-date>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">To Date</label>
                        <input name="to_date" type="date" class="form-control" value="{{ old('to_date') }}" required data-to-date>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-bold">Reason / Work Plan</label>
                        <textarea name="description" rows="3" maxlength="2000" class="form-control" required>{{ old('description') }}</textarea>
                    </div>
                </div>
            </div>
        </div>
    </form>
@endsection

@push('styles')
    <style>
        .content > section { padding-bottom: 0 !important; }
        .wfh-help-band { background: #f8fafc; border: 1px solid #dfe3e8; color: #475467; margin-bottom: 18px; padding: 10px 12px; }
        .wfh-date-range-total { background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; font-weight: 800; padding: 5px 9px; }
    </style>
@endpush

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const fromDate = document.querySelector('[data-from-date]');
            const toDate = document.querySelector('[data-to-date]');
            const totalValue = document.querySelector('[data-date-range-total] strong');

            function parseLocalDate(value) {
                if (!value) return null;
                const parts = value.split('-').map(Number);
                return parts.length === 3 && !parts.some(Number.isNaN) ? new Date(parts[0], parts[1] - 1, parts[2]) : null;
            }

            function updateDateRangeTotal() {
                const start = parseLocalDate(fromDate?.value);
                const end = parseLocalDate(toDate?.value);
                if (!start || !end || end < start) {
                    totalValue.textContent = '0.00';
                    return;
                }
                totalValue.textContent = (Math.round((end - start) / 86400000) + 1).toFixed(2);
            }

            fromDate?.addEventListener('change', updateDateRangeTotal);
            toDate?.addEventListener('change', updateDateRangeTotal);
            updateDateRangeTotal();
        });
    </script>
@endpush
