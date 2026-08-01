@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Salary Structure'])

@section('content')
@include('payroll._nav')
<div class="loan-title">Salary Structures / {{ $structure ? $structure->name : 'New' }}</div>
<section class="loan-sheet">
    <form method="post" action="{{ $structure ? route('payroll.structures.update', $structure) : route('payroll.structures.store') }}">
        @csrf
        @if($structure) @method('put') @endif
        <div class="loan-grid">
            <div class="loan-fields">
                <label>Name</label><input name="name" value="{{ old('name', $structure?->name) }}" required>
                <label>Reference</label><input name="reference" value="{{ old('reference', $structure?->reference) }}" required>
                <label>Active Rules</label><span>{{ $structure?->salary_rules_count ?? 0 }} records</span>
            </div>
        </div>

        <div class="loan-tab">Salary Components</div>
        <table class="loan-table">
            <thead>
                <tr>
                    <th>Use</th>
                    <th>Rule</th>
                    <th>Type</th>
                    <th>Calculation</th>
                    <th>Fixed Amount</th>
                    <th>Percentage</th>
                    <th>Base Rule</th>
                    <th>Sequence</th>
                </tr>
            </thead>
            <tbody>
                @foreach($rules as $rule)
                    @php($selected = $selectedRules->get($rule->id))
                    <tr>
                        <td><input type="checkbox" name="rules[]" value="{{ $rule->id }}" @checked($selected || ! $structure)></td>
                        <td><strong>{{ $rule->name }}</strong><br><span class="text-muted">{{ $rule->code }}</span></td>
                        <td>{{ ucwords(str_replace('_', ' ', $rule->component_type ?? 'earning')) }}</td>
                        <td>
                            <select name="structure_rules[{{ $rule->id }}][calculation_type]">
                                @foreach(['fixed' => 'Fixed', 'percentage' => 'Percentage', 'manual' => 'Manual'] as $value => $label)
                                    <option value="{{ $value }}" @selected(old("structure_rules.{$rule->id}.calculation_type", $selected?->calculation_type ?? $rule->calculation_type) === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </td>
                        <td><input type="number" step="0.01" name="structure_rules[{{ $rule->id }}][fixed_amount]" value="{{ old("structure_rules.{$rule->id}.fixed_amount", $selected?->fixed_amount ?? $rule->fixed_amount ?? 0) }}"></td>
                        <td><input type="number" step="0.0001" name="structure_rules[{{ $rule->id }}][percentage]" value="{{ old("structure_rules.{$rule->id}.percentage", $selected?->percentage ?? $rule->percentage ?? 0) }}"></td>
                        <td><input name="structure_rules[{{ $rule->id }}][base_rule_code]" value="{{ old("structure_rules.{$rule->id}.base_rule_code", $selected?->base_rule_code ?? $rule->base_rule_code) }}"></td>
                        <td><input type="number" name="structure_rules[{{ $rule->id }}][sequence]" value="{{ old("structure_rules.{$rule->id}.sequence", $selected?->sequence ?? $rule->sequence ?? 10) }}"></td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <div class="mt-3"><button class="btn btn-oh">Save</button></div>
    </form>
</section>
@endsection
