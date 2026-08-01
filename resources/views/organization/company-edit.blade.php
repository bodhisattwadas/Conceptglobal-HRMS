@extends('layouts.app', [
    'heading' => 'Organization',
    'subheading' => 'Edit Company',
])

@section('content')
    <nav class="odoo-topbar">
        <div class="odoo-top-left">
            <a href="{{ route('organization.index') }}" class="odoo-app-switcher" aria-label="Apps">
                <i class="bi bi-grid-3x3-gap-fill"></i>
            </a>
            <a href="{{ route('organization.index') }}" class="odoo-module-title">Organization</a>
            <a href="{{ route('organization.index', ['menu' => 'companies']) }}" class="active">Companies</a>
            <a href="{{ route('organization.index', ['menu' => 'departments']) }}">Departments</a>
            <a href="{{ route('organization.index', ['menu' => 'job-positions']) }}">Job Positions</a>
        </div>
    </nav>

    <div class="card table-card">
        <div class="card-header org-card-header fw-semibold">Edit Company</div>
        <div class="card-body">
            <form method="post" action="{{ route('organization.companies.update', $company) }}" class="vstack gap-3" enctype="multipart/form-data">
                @csrf
                @method('put')
                <input name="name" class="form-control" value="{{ old('name', $company->name) }}" placeholder="Company name" required>
                <input name="city" class="form-control" value="{{ old('city', $company->city) }}" placeholder="City">
                <input name="state" class="form-control" value="{{ old('state', $company->state) }}" placeholder="State">
                <input name="country" class="form-control" value="{{ old('country', $company->country) }}" placeholder="Country">
                <input name="zip" class="form-control" value="{{ old('zip', $company->zip) }}" placeholder="ZIP">
                <textarea name="address" class="form-control" rows="3" placeholder="Address">{{ old('address', $company->address) }}</textarea>
                @if($company->logo_path)
                    <div class="company-logo-preview">
                        <img src="{{ \Illuminate\Support\Facades\Storage::url($company->logo_path) }}" alt="{{ $company->name }} logo">
                    </div>
                @endif
                <input type="file" name="logo" class="form-control" accept="image/*">
                <input type="hidden" name="is_active" value="0">
                <label class="form-check-label">
                    <input type="checkbox" name="is_active" value="1" class="form-check-input" @checked(old('is_active', $company->is_active))>
                    Active
                </label>
                <div class="d-flex gap-2">
                    <button class="btn btn-oh">Save Company</button>
                    <a href="{{ route('organization.index', ['menu' => 'companies']) }}" class="btn btn-oh-light">Cancel</a>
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
        .company-logo-preview img {
            border: 1px solid #d9dce3;
            max-height: 72px;
            max-width: 180px;
            object-fit: contain;
            padding: 6px;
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

