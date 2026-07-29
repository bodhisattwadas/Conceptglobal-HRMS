@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Salary Rules'])

@section('content')
    @include('payroll._nav')
    <div class="loan-title">Salary Rules</div>
    <div class="px-3 pb-2"><a href="{{ route('payroll.rules.create') }}" class="btn btn-oh">Create</a></div>
    <table class="loan-table">
        <thead><tr><th>Name</th><th>Code</th><th>Sequence</th><th>Component Type</th><th>Calculation</th><th>Active</th><th>Actions</th></tr></thead>
        <tbody>
        @foreach($rules as $r)
            <tr>
                <td><a href="{{ route('payroll.rules.show', $r) }}">{{ $r->name }}</a></td>
                <td>{{ $r->code }}</td>
                <td>{{ $r->sequence }}</td>
                <td>{{ ucwords(str_replace('_', ' ', $r->component_type ?? 'earning')) }}</td>
                <td>
                    {{ $r->amount_type }}
                    @if(($r->calculation_type ?? null) === 'percentage')
                        <span class="text-muted">({{ rtrim(rtrim(number_format((float) $r->percentage, 4), '0'), '.') }}% of {{ $r->base_rule_code }})</span>
                    @elseif(($r->calculation_type ?? null) === 'fixed')
                        <span class="text-muted">({{ number_format((float) $r->fixed_amount, 2) }})</span>
                    @endif
                </td>
                <td>{{ $r->active ? 'Yes' : 'No' }}</td>
                <td>
                    <a href="{{ route('payroll.rules.edit', $r) }}" class="btn btn-oh-light btn-sm">Edit</a>
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <div class="p-3">{{ $rules->links() }}</div>
@endsection
