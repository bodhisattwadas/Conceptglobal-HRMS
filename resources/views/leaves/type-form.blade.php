@extends('layouts.app', ['heading' => 'Leaves', 'subheading' => $type->exists ? 'Edit Time Off Type' : 'Create Time Off Type'])

@section('content')
    @include('leaves._nav', ['appTitle' => 'Time Off'])

    <div class="oh-page-title"><h1>{{ $type->exists ? 'Time Off Types / ' . $type->name : 'Time Off Types / New' }}</h1></div>
    <form method="post" action="{{ $type->exists ? route('leaves.types.update', $type) : route('leaves.types.store') }}">
        @csrf
        @if($type->exists)
            @method('put')
        @endif
        <div class="oh-actions">
            <div class="d-flex gap-2">
                <button class="btn btn-oh">Save</button>
                <a href="{{ route('leaves.types') }}" class="btn btn-oh-light">Discard</a>
            </div>
            <div></div>
            <div></div>
        </div>

        @if ($errors->any())
            <div class="leave-alert">{{ $errors->first() }}</div>
        @endif

        <div class="oh-pattern">
            <div class="oh-sheet">
                <div class="type-form-grid">
                    <label>Display Name</label>
                    <input name="name" value="{{ old('name', $type->name) }}" required>

                    <label>Approval</label>
                    <select name="approval" required>
                        @foreach(['Approved by Time Off Officer', 'No Validation', 'By Employee Manager', 'By Employee Manager and Time Off Officer'] as $approval)
                            <option value="{{ $approval }}" @selected(old('approval', $type->approval ?: 'By Employee Manager') === $approval)>{{ $approval }}</option>
                        @endforeach
                    </select>

                    <label>Color</label>
                    <input name="color" type="color" value="{{ old('color', $type->color ?: '#6f5b9a') }}">

                    <label>Paid Leave</label>
                    <div><input type="checkbox" name="is_paid" value="1" @checked(old('is_paid', $type->is_paid ?? true))> Counts against yearly paid leave balance</div>

                    <label>Default Days</label>
                    <input name="default_days" type="number" step="0.01" min="0" max="365" value="{{ old('default_days', $type->default_days ?? 12) }}" required>
                </div>
            </div>
        </div>
    </form>
@endsection

@push('styles')
    <style>
        .content > section { padding-bottom: 0 !important; }
        .leave-alert { background: #fef3f2; border-bottom: 1px solid #fecdca; color: #b42318; padding: 10px 16px; }
        .type-form-grid { display: grid; gap: 12px; grid-template-columns: 180px minmax(280px, 520px); }
        .type-form-grid label { font-weight: 700; padding-top: 6px; }
        .type-form-grid input, .type-form-grid select { border: 1px solid #cfd4dc; height: 34px; padding: 5px 7px; }
        .type-form-grid input[type="checkbox"] { height: auto; margin-right: 6px; }
        .type-form-grid input[type="color"] { padding: 2px; width: 64px; }
        @media (max-width: 760px) { .type-form-grid { grid-template-columns: 1fr; } }
    </style>
@endpush

