@php
    $batch = $batch ?? null;
    $isEdit = ($mode ?? 'create') === 'edit' && $batch !== null;
@endphp

@extends('layouts.app', [
    'heading' => 'Payroll',
    'subheading' => $isEdit ? 'Edit Payslip Batch' : 'Create Payslip Batch',
])

@section('content')
@include('payroll._nav')
<div class="loan-title">
    {{ $isEdit ? 'Payslips Batches / ' . $batch->name . ' / Edit' : 'Payslips Batches / New' }}
</div>
<section class="loan-sheet">
    <form method="post" action="{{ $isEdit ? route('payroll.batches.update', $batch) : route('payroll.batches.store') }}">
        @csrf
        @if($isEdit)
            @method('PUT')
        @endif
        <div class="loan-grid">
            <div class="loan-fields">
                <label for="batch-name">Batch Name</label>
                <input id="batch-name" name="name" class="form-control form-control-sm" value="{{ old('name', $batch?->name ?? '') }}" required>

                <label for="batch-date-from">Date From</label>
                <input id="batch-date-from" type="date" name="date_from" class="form-control form-control-sm" value="{{ old('date_from', $batch?->date_from?->format('Y-m-d') ?? '') }}" required>

                <label for="batch-date-to">Date To</label>
                <input id="batch-date-to" type="date" name="date_to" class="form-control form-control-sm" value="{{ old('date_to', $batch?->date_to?->format('Y-m-d') ?? '') }}" required>
            </div>
            <div class="loan-fields">
                <label for="batch-credit-note">Credit Note</label>
                <div class="pt-1">
                    <input id="batch-credit-note" type="checkbox" class="form-check-input" name="credit_note" value="1" @checked(old('credit_note', $batch?->credit_note ?? false))>
                </div>
            </div>
        </div>
        <div class="mt-3 d-flex gap-2">
            <button type="submit" class="btn btn-oh">{{ $isEdit ? 'Update Batch' : 'Save' }}</button>
            <a href="{{ $isEdit ? route('payroll.batches.show', $batch) : route('payroll.batches.index') }}" class="btn btn-oh-light">Cancel</a>
        </div>
    </form>
</section>
@endsection
