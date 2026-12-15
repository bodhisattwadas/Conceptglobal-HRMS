@extends('layouts.app', [
    'heading' => 'Organization',
    'subheading' => 'Edit Department',
])

@section('content')
    <nav class="odoo-topbar">
        <div class="odoo-top-left">
            <a href="{{ route('organization.index') }}" class="odoo-app-switcher" aria-label="Apps">
                <i class="bi bi-grid-3x3-gap-fill"></i>
            </a>
            <a href="{{ route('organization.index') }}" class="odoo-module-title">Organization</a>
            <a href="{{ route('organization.index', ['menu' => 'companies']) }}">Companies</a>
            <a href="{{ route('organization.index', ['menu' => 'departments']) }}" class="active">Departments</a>
            <a href="{{ route('organization.index', ['menu' => 'job-positions']) }}">Job Positions</a>
        </div>
    </nav>

    <div class="card table-card">
        <div class="card-header org-card-header fw-semibold">Edit Department</div>
        <div class="card-body">
            <form method="post" action="{{ route('organization.departments.update', $department) }}" class="vstack gap-3">
                @csrf
                @method('put')
                @if (($returnTo ?? '') === 'hr-admin')
                    <input type="hidden" name="return_to" value="hr-admin">
                @endif
                <div>
                    <label class="form-label">Name</label>
                    <input name="name" value="{{ old('name', $department->name) }}" class="form-control" maxlength="100" required>
                </div>
                <div>
                    <label class="form-label">Companies</label>
                    <select name="company_ids[]" class="form-select" multiple>
                        @foreach ($companies as $company)
                            <option value="{{ $company->id }}" @selected(collect(old('company_ids', $department->companies->pluck('id')->all()))->map(fn ($id) => (int) $id)->contains($company->id))>{{ $company->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <input type="hidden" name="is_active" value="0">
                    <label class="form-check-label">
                        <input type="checkbox" name="is_active" value="1" class="form-check-input" @checked((bool) old('is_active', $department->is_active))>
                        Active
                    </label>
                </div>
                <div class="d-flex gap-2">
                    <button class="btn btn-oh">Update Department</button>
                    <a href="{{ ($returnTo ?? '') === 'hr-admin' ? route('hr-admin.departments.index') : route('organization.index', ['menu' => 'departments']) }}" class="btn btn-oh-light">Cancel</a>
                </div>
            </form>
        </div>
    </div>
@endsection

@push('styles')
    <style>
        .odoo-topbar {
            align-items: center;
            background: #7e57a3;
            color: #fff;
            display: flex;
            font-size: 13px;
            height: 44px;
            justify-content: space-between;
            margin: -1.5rem -1.5rem 14px;
            padding: 0 14px;
        }
        .odoo-topbar a { color: #fff; text-decoration: none; }
        .odoo-top-left { align-items: center; display: flex; gap: 24px; min-width: 0; }
        .odoo-topbar a.active { background: rgba(0,0,0,.1); margin: -13px 0; padding: 13px 14px; }
        .odoo-app-switcher { font-size: 16px; margin-right: -12px; }
        .odoo-module-title { font-size: 20px; line-height: 1; }
        .org-card-header {
            background: #f8f6fb;
            border-bottom: 1px solid #e4dcef;
            color: #6e4c94;
        }
        .table-card {
            border: 1px solid #d9dce3;
            border-radius: 0;
            max-width: 720px;
        }
        .btn-oh {
            background: #7e57a3;
            border-color: #7e57a3;
            color: #fff;
        }
        .btn-oh:hover {
            background: #6f4b94;
            border-color: #6f4b94;
            color: #fff;
        }
        .btn-oh-light {
            background: #fff;
            border: 1px solid #cfd6df;
            color: #111827;
        }
        .btn-oh-light:hover {
            background: #f3f4f6;
            border-color: #c4cbd5;
            color: #111827;
        }
    </style>
@endpush
