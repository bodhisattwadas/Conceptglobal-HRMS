@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Salary Rule'])

@section('content')
    @include('payroll._nav')
    <div class="loan-title">Salary Rules / {{ $rule->name }}</div>
    <section class="loan-sheet">
        <div class="d-flex align-items-center justify-content-between mb-3">
            <h2 class="mb-0">{{ $rule->name }}</h2>
            <a href="{{ route('payroll.rules.edit', $rule) }}" class="btn btn-oh">Edit</a>
        </div>
        <div class="loan-grid">
            <div class="loan-fields readonly">
                <label>Code</label><span>{{ $rule->code }}</span>
                <label>Active</label><span>{{ $rule->active ? 'Yes' : 'No' }}</span>
                <label>Condition</label><span>{{ $rule->condition_based_on }}</span>
                <label>Component Type</label><span>{{ ucwords(str_replace('_', ' ', $rule->component_type ?? 'earning')) }}</span>
                <label>Calculation Type</label><span>{{ ucwords(str_replace('_', ' ', $rule->calculation_type ?? 'fixed')) }}</span>
                <label>Contribution Register</label><span>{{ $rule->contribution_register }}</span>
                <label>Formula Notes</label><span>{{ $rule->python_code }}</span>
            </div>
            <div class="loan-fields readonly">
                <label>Sequence</label><span>{{ $rule->sequence }}</span>
                <label>Fixed Amount</label><span>{{ number_format((float) $rule->fixed_amount, 2) }}</span>
                <label>Percentage</label><span>{{ rtrim(rtrim(number_format((float) $rule->percentage, 4), '0'), '.') }}%</span>
                <label>Base Rule Code</label><span>{{ $rule->base_rule_code }}</span>
                <label>Appears on Payslip</label><span>{{ $rule->appears_on_payslip ? 'Yes' : 'No' }}</span>
                <label>Show in YTD</label><span>{{ $rule->show_in_ytd ? 'Yes' : 'No' }}</span>
                <label>Show in CTC</label><span>{{ $rule->show_in_ctc ? 'Yes' : 'No' }}</span>
            </div>
        </div>
    </section>
@endsection

