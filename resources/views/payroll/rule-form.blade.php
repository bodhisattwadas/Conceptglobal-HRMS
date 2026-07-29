@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Salary Rule'])

@section('content')
@include('payroll._nav')
<div class="loan-title">Salary Rules / {{ $rule ? $rule->name : 'New' }}</div>
<section class="loan-sheet">
    <form method="post" action="{{ $rule ? route('payroll.rules.update', $rule) : route('payroll.rules.store') }}">
        @csrf
        @if($rule) @method('put') @endif
        <div class="loan-grid">
            <div class="loan-fields">
                <label>Name</label><input name="name" value="{{ old('name', $rule?->name) }}" required>
                <label>Code</label><input name="code" value="{{ old('code', $rule?->code) }}">
                <label>Sequence</label><input type="number" name="sequence" value="{{ old('sequence', $rule?->sequence ?? 10) }}">
                <label>Condition</label><input name="condition_based_on" value="{{ old('condition_based_on', $rule?->condition_based_on ?? 'Always True') }}">
                <label>Component Type</label>
                <select name="component_type">
                    @foreach(['earning' => 'Earning', 'deduction' => 'Employee Deduction', 'employer_contribution' => 'Employer Contribution', 'information' => 'Information Only'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('component_type', $rule?->component_type ?? 'earning') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <label>Calculation Type</label>
                <select name="calculation_type">
                    @foreach(['fixed' => 'Fixed Amount', 'percentage' => 'Percentage of Rule', 'manual' => 'Manual / Employee Override'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('calculation_type', $rule?->calculation_type ?? 'fixed') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <label>Contribution Register</label>
                <select name="contribution_register">
                    <option value="">Select</option>
                    @foreach($registers as $r)
                        <option value="{{ $r->code ?: $r->name }}" @selected(old('contribution_register', $rule?->contribution_register) === ($r->code ?: $r->name))>{{ $r->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="loan-fields">
                <label>Fixed Amount</label><input type="number" step="0.01" name="fixed_amount" value="{{ old('fixed_amount', $rule?->fixed_amount ?? 0) }}">
                <label>Percentage</label><input type="number" step="0.0001" name="percentage" value="{{ old('percentage', $rule?->percentage ?? 0) }}">
                <label>Base Rule Code</label><input name="base_rule_code" value="{{ old('base_rule_code', $rule?->base_rule_code) }}" placeholder="BASIC">
                <label>Active</label><input type="checkbox" name="active" value="1" @checked(old('active', $rule?->active ?? true))>
                <label>Appears on Payslip</label><input type="checkbox" name="appears_on_payslip" value="1" @checked(old('appears_on_payslip', $rule?->appears_on_payslip ?? true))>
                <label>Show in YTD</label><input type="checkbox" name="show_in_ytd" value="1" @checked(old('show_in_ytd', $rule?->show_in_ytd ?? true))>
                <label>Show in CTC</label><input type="checkbox" name="show_in_ctc" value="1" @checked(old('show_in_ctc', $rule?->show_in_ctc ?? false))>
                <label>Formula Notes</label><textarea name="python_code" rows="4" placeholder="Example: HRA is 50% of BASIC">{{ old('python_code', $rule?->python_code) }}</textarea>
            </div>
        </div>
        <div class="mt-3"><button class="btn btn-oh">Save</button></div>
    </form>
</section>
@endsection
