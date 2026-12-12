@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Loans / Advance against Salary — Configuration'])

@section('content')
    @include('loans._nav')
    <div class="loan-title">Loans / Advance against Salary — Configuration</div>

    <section class="loan-sheet">
        <form method="post" action="{{ route('loans.configuration.update') }}">
            @csrf
            <div class="loan-grid">
                <div class="loan-fields">
                    <label>Default Currency</label>
                    <select name="default_currency_code">
                        @foreach(['INR', 'USD', 'EUR'] as $currency)
                            <option value="{{ $currency }}" @selected(old('default_currency_code', $settings->default_currency_code) === $currency)>{{ $currency }}</option>
                        @endforeach
                    </select>
                    <label>Default Loan / Advance Amount</label><input type="number" step="0.01" min="1" name="default_loan_amount" value="{{ old('default_loan_amount', $settings->default_loan_amount) }}">
                    <label>Minimum Loan / Advance Amount</label><input type="number" step="0.01" min="1" name="minimum_loan_amount" value="{{ old('minimum_loan_amount', $settings->minimum_loan_amount) }}">
                    <label>Maximum Loan / Advance Amount</label><input type="number" step="0.01" min="1" name="maximum_loan_amount" value="{{ old('maximum_loan_amount', $settings->maximum_loan_amount) }}">
                    <label>Default Installments</label><input type="number" min="1" name="default_installments" value="{{ old('default_installments', $settings->default_installments) }}">
                </div>
                <div class="loan-fields">
                    <label>Approval Required</label><input type="checkbox" name="approval_required" value="1" @checked(old('approval_required', $settings->approval_required))>
                    <label>Default Payment Method</label>
                    <select name="default_payment_method">
                        @foreach(['salary_deduction' => 'Salary Deduction', 'bank_transfer' => 'Bank Transfer', 'cash' => 'Cash', 'other' => 'Other'] as $value => $label)
                            <option value="{{ $value }}" @selected(old('default_payment_method', $settings->default_payment_method) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <label>Treasury Account</label><input name="treasury_account" value="{{ old('treasury_account', $settings->treasury_account) }}">
                    <label>Loan Account</label><input name="loan_account" value="{{ old('loan_account', $settings->loan_account) }}">
                    <label>Journal</label><input name="journal" value="{{ old('journal', $settings->journal) }}">
                </div>
            </div>

            @if ($errors->any())
                <div class="loan-alert">{{ $errors->first() }}</div>
            @endif

            <div class="loan-action-row">
                <button class="odoo-primary">Save Configuration</button>
                <a href="{{ route('loans.index') }}" class="odoo-secondary">Back to Loans / Advance against Salary</a>
            </div>
        </form>
    </section>
@endsection

@push('styles')
<style>
    .loan-title { color: #6e4c94; font-size: 30px; padding: 18px 24px 8px; }
    .loan-sheet { background: #fff; border: 1px solid #dfe3e8; margin: 0 24px 28px; max-width: 1100px; padding: 24px; }
    .loan-grid { display: grid; gap: 36px; grid-template-columns: 1fr 1fr; }
    .loan-fields { display: grid; grid-template-columns: 180px 1fr; row-gap: 10px; }
    .loan-fields label { font-weight: 700; padding-top: 5px; }
    .loan-fields input, .loan-fields select { border: 1px solid #cfd4dc; height: 32px; padding: 5px 7px; }
    .loan-fields input[type="checkbox"] { height: 20px; justify-self: start; margin-top: 5px; width: 20px; }
    .loan-action-row { align-items: center; display: flex; gap: 8px; margin-top: 18px; }
    .loan-alert { background: #fef3f2; border: 1px solid #fecdca; color: #b42318; margin-top: 18px; padding: 10px 12px; }
    .odoo-primary { background: #7e57a3; border: 1px solid #7e57a3; color: #fff; padding: 7px 11px; text-decoration: none; }
    .odoo-secondary { background: #fff; border: 1px solid #d8dde6; color: #111827; padding: 7px 11px; text-decoration: none; }
    @media (max-width: 900px) { .loan-grid { grid-template-columns: 1fr; } .loan-fields { grid-template-columns: 1fr; } }
</style>
@endpush
