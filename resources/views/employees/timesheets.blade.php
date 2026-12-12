@extends('layouts.app', [
    'heading' => 'Employees',
    'subheading' => $employee->full_name.' / Timesheets',
])

@section('content')
    @include('employees._module_nav')

    <div class="odoo-timesheet-page">
        <div class="odoo-timesheet-title">Employees / {{ $employee->full_name }} / Timesheets</div>
        <div class="odoo-timesheet-header">
            <div>
                <a href="{{ route('timesheets.index', ['employee_id' => $employee->id]) }}" class="odoo-primary text-decoration-none">All Timesheets</a>
                <a href="{{ route('timesheets.export.csv', ['employee_id' => $employee->id]) }}" class="odoo-secondary icon text-decoration-none" title="Export CSV"><i class="bi bi-download"></i></a>
            </div>
            <div class="odoo-timesheet-tools">
                <div class="odoo-search-chip"><b>Employee</b> {{ $employee->full_name }}</div>
                <div class="tool-line"><span>Desktop-synced timesheet records</span></div>
            </div>
            <div class="odoo-record-pager">
                <span>{{ $timesheets->firstItem() ?? 0 }}-{{ $timesheets->lastItem() ?? 0 }} / {{ $timesheets->total() }}</span>
            </div>
        </div>
        <table class="odoo-timesheet-table">
            <thead>
                <tr>
                    <th>Date <i class="bi bi-caret-down-fill"></i></th>
                    <th>Project</th>
                    <th>Task</th>
                    <th>Description</th>
                    <th>Status</th>
                    <th class="text-end">Hours Spent</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($timesheets as $row)
                    <tr>
                        <td>{{ $row->date?->format('d/m/Y') ?? '-' }}</td>
                        <td>{{ $row->project?->name ?? '-' }}</td>
                        <td>{{ $row->task?->title ?? '-' }}</td>
                        <td>{{ $row->description ?? '-' }}</td>
                        <td>{{ ucfirst($row->status) }}</td>
                        <td class="text-end">{{ number_format((float) $row->hours_spent, 2) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="text-center text-secondary py-4">No desktop-synced timesheets found for this employee.</td>
                    </tr>
                @endforelse
                <tr class="total"><td colspan="5" class="text-end">Total Hours</td><td class="text-end">{{ number_format((float) $totalHours, 2) }}</td></tr>
            </tbody>
        </table>
        @if ($timesheets->hasPages())
            <div class="p-3">
                {{ $timesheets->links() }}
            </div>
        @endif
    </div>
@endsection

@push('styles')
    <style>
        body { background: #f5f6f8; font-family: Arial, Helvetica, sans-serif; font-size: 13px; }
        .odoo-topbar { margin: -1.5rem -1.5rem 0; }
        .content > section { padding-bottom: 0 !important; }
        .odoo-timesheet-page { background: #fff; min-height: calc(100vh - 44px); }
        .odoo-timesheet-title { color: #6e4c94; font-size: 18px; padding: 11px 15px; }
        .odoo-timesheet-header {
            align-items: start;
            display: grid;
            grid-template-columns: 210px 1fr auto;
            padding: 0 15px 10px;
        }
        .odoo-primary, .odoo-secondary {
            background: #7e57a3;
            border: 1px solid #7e57a3;
            color: #fff;
            display: inline-block;
            font-size: 13px;
            padding: 7px 12px;
        }
        .odoo-secondary { background: #fff; border-color: #d8dde6; color: #111827; }
        .odoo-secondary.icon { padding: 7px 9px; }
        .odoo-timesheet-tools {
            align-items: center;
            border: 1px solid #ccd1d8;
            display: flex;
            flex-wrap: wrap;
            min-height: 29px;
        }
        .odoo-search-chip { background: #eeeaf3; border-left: 4px solid #7e57a3; height: 24px; padding: 3px 6px; }
        .odoo-search-chip b { background: #7e57a3; color: #fff; margin: -3px 4px -3px -6px; padding: 4px 5px; }
        .odoo-timesheet-tools input { border: 0; flex: 1; min-width: 190px; outline: 0; padding: 4px; }
        .tool-line { background: #f4f5f7; flex-basis: 100%; display: flex; gap: 20px; padding: 6px 8px; }
        .odoo-record-pager { align-items: center; display: flex; gap: 16px; padding: 43px 0 0 16px; }
        .odoo-timesheet-table { border-collapse: collapse; width: 100%; }
        .odoo-timesheet-table th { background: #e9ecef; color: #3a4256; font-weight: 700; }
        .odoo-timesheet-table td, .odoo-timesheet-table th { border: 1px solid #dfe3e8; height: 28px; padding: 4px 7px; }
        .odoo-timesheet-table .blank td { background: #fff; height: 54px; }
        .odoo-timesheet-table .total td { background: #eee; border-color: #eee; font-weight: 700; height: 28px; text-align: right; }
        @media (max-width: 900px) { .odoo-timesheet-header { gap: 8px; grid-template-columns: 1fr; } .odoo-record-pager { padding: 0; } }
    </style>
@endpush
