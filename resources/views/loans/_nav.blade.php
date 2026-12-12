@php
    $navUser = auth()->user();
    $isPayrollAdmin = $navUser && ($navUser->isSuperAdmin() || $navUser->hasAnyModulePermission(['payroll.view', 'payroll.manage', 'payroll.approve']));
    $canManageLoans = $navUser && ($navUser->isSuperAdmin() || $navUser->hasAnyModulePermission(['payroll.manage', 'payroll.approve']));
    $payrollHomeRoute = $isPayrollAdmin ? route('payroll.structures.index') : route('payroll.reimbursements.index');
@endphp

<nav class="odoo-topbar">
    <div class="odoo-top-left">
        <a href="{{ $payrollHomeRoute }}" class="odoo-app-switcher" aria-label="Payroll">
            <i class="bi bi-grid-3x3-gap-fill"></i>
        </a>
        <a href="{{ route('loans.index') }}" class="odoo-module-title">Loans / Advance against Salary</a>
        <a href="{{ $payrollHomeRoute }}">Payroll</a>
        <a href="{{ route('loans.index') }}" @class(['active' => request()->routeIs('loans.index') || request()->routeIs('payroll.loans.index')])>All Loans / Advances</a>
        <a href="{{ route('loans.create') }}" @class(['active' => request()->routeIs('loans.create')])>Request Loan / Advance</a>
        @if($canManageLoans)
            <a href="{{ route('loans.repayments.index') }}" @class(['active' => request()->routeIs('loans.repayments.*')])>Repayments</a>
        @endif
        @if($isPayrollAdmin)
            <a href="{{ route('loans.reporting') }}" @class(['active' => request()->routeIs('loans.reporting')])>Reporting</a>
        @endif
        @if($canManageLoans)
            <a href="{{ route('loans.configuration.edit') }}" @class(['active' => request()->routeIs('loans.configuration.*')])>Configuration</a>
        @endif
    </div>
</nav>

@once
    @push('styles')
        <style>
            .odoo-topbar {
                align-items: center;
                background: #7e57a3;
                color: #fff;
                display: flex;
                font-size: 13px;
                min-height: 44px;
                justify-content: space-between;
                padding: 6px 14px;
            }
            .odoo-topbar a {
                color: #fff;
                text-decoration: none;
                white-space: nowrap;
            }
            .odoo-top-left {
                align-items: center;
                display: flex;
                flex-wrap: wrap;
                gap: 20px;
                min-width: 0;
            }
            .odoo-top-left a.active {
                font-weight: 700;
                text-decoration: underline;
                text-underline-offset: 4px;
            }
            .odoo-app-switcher {
                font-size: 16px;
                margin-right: -10px;
            }
            .odoo-module-title {
                font-size: 18px;
                line-height: 1.1;
            }
            @media (max-width: 900px) {
                .odoo-topbar {
                    height: auto;
                    flex-wrap: wrap;
                    gap: 8px;
                    padding: 8px 12px;
                }
                .odoo-top-left {
                    gap: 12px;
                    flex-wrap: wrap;
                }
            }
        </style>
    @endpush
@endonce
