@extends('layouts.app', ['heading' => 'Leaves', 'subheading' => 'Time Off Types'])

@section('content')
    @include('leaves._nav', ['appTitle' => 'Time Off'])

    <div class="leave-list-head">
        <div class="d-flex gap-2">
            <div>
                <h1>Time Off Types</h1>
                <a href="{{ route('leaves.types.create') }}" class="btn btn-oh">Create</a>
                <a href="{{ route('leaves.settings') }}" class="btn btn-oh-light" title="Back to configuration"><i class="bi bi-arrow-left"></i></a>
            </div>
        </div>
        <div class="leave-search-block">
            <form class="leave-search" method="get" action="{{ route('leaves.types') }}">
                <input name="search" value="{{ $search }}" placeholder="Search...">
                <button><i class="bi bi-search"></i></button>
            </form>
            <div class="leave-tools">
                <span><i class="bi bi-funnel"></i> Filters</span>
                <span><i class="bi bi-stack"></i> Group By</span>
                <span><i class="bi bi-star"></i> Favorites</span>
            </div>
        </div>
        <div class="leave-pager">
            <span>{{ $types->firstItem() ?? 0 }}-{{ $types->lastItem() ?? 0 }} / {{ $types->total() }}</span>
            @if($types->previousPageUrl())
                <a href="{{ $types->previousPageUrl() }}"><i class="bi bi-chevron-left"></i></a>
            @else
                <i class="bi bi-chevron-left text-secondary"></i>
            @endif
            @if($types->nextPageUrl())
                <a href="{{ $types->nextPageUrl() }}"><i class="bi bi-chevron-right"></i></a>
            @else
                <i class="bi bi-chevron-right text-secondary"></i>
            @endif
            <span class="view-active"><i class="bi bi-list-ul"></i></span>
            <i class="bi bi-grid-3x3-gap-fill"></i>
        </div>
    </div>

    @if (session('status'))
        <div class="leave-alert success">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="leave-alert">{{ $errors->first() }}</div>
    @endif

    <table class="oh-list-table">
        <thead>
        <tr>
            <th style="width: 40px"><input type="checkbox"></th>
            <th style="width: 36px"></th>
            <th>Display Name</th>
            <th>Approval</th>
            <th>Paid</th>
            <th class="text-end">Default Days</th>
            <th class="text-end">Used</th>
            <th class="text-end">Actions</th>
        </tr>
        </thead>
        <tbody>
        @forelse ($types as $type)
            <tr>
                <td><input type="checkbox"></td>
                <td><span class="type-color" style="background: {{ $type->color }}"></span></td>
                <td><a href="{{ route('leaves.types.edit', $type) }}">{{ $type->name }}</a></td>
                <td>{{ $type->approval }}</td>
                <td>{{ $type->is_paid ? 'Yes' : 'No' }}</td>
                <td class="text-end">{{ number_format((float) $type->default_days, 2) }}</td>
                <td class="text-end">{{ $type->leave_requests_count }}</td>
                <td class="text-end">
                    <div class="type-actions">
                        <a href="{{ route('leaves.types.edit', $type) }}" class="btn btn-oh-light btn-sm">Edit</a>
                        <form method="post" action="{{ route('leaves.types.destroy', $type) }}" onsubmit="return confirm('Delete this time off type?');">
                            @csrf
                            @method('delete')
                            <button class="btn btn-danger-light btn-sm" @disabled($type->leave_requests_count > 0) title="{{ $type->leave_requests_count > 0 ? 'Cannot delete a type used by leave requests' : 'Delete' }}">Delete</button>
                        </form>
                    </div>
                </td>
            </tr>
        @empty
            <tr><td colspan="8" class="text-center text-secondary py-4">No time off types found.</td></tr>
        @endforelse
        </tbody>
    </table>
    <div class="p-3">{{ $types->links() }}</div>
@endsection

@push('styles')
    <style>
        body { background: #f5f6f8; font-family: Arial, Helvetica, sans-serif; }
        .leave-list-head {
            align-items: start;
            background: #fff;
            display: grid;
            gap: 12px;
            grid-template-columns: 240px 1fr auto;
            padding: 10px 16px 9px;
        }
        .leave-list-head h1 { font-size: 20px; font-weight: 400; margin: 0 0 11px; }
        .leave-search-block { justify-self: end; max-width: 668px; width: 100%; }
        .leave-search { display: flex; }
        .leave-search input { border: 1px solid #cfd3da; flex: 1; height: 31px; padding: 4px 7px; }
        .leave-search button { background: #fff; border: 1px solid #cfd3da; border-left: 0; width: 32px; }
        .leave-tools { background: #f5f6f8; display: flex; gap: 20px; padding: 7px 9px; width: fit-content; }
        .leave-pager { align-items: center; display: flex; gap: 18px; font-size: 13px; padding-top: 39px; }
        .leave-pager a { color: #334155; }
        .view-active { background: #d8dde4; padding: 7px 9px; }
        .oh-list-table { font-size: 14px; }
        .oh-list-table th { height: 31px; }
        .oh-list-table td { height: 34px; vertical-align: middle; }
        .oh-list-table a { color: #111827; text-decoration: none; }
        .text-end { text-align: right; }
        .type-color { border-radius: 50%; display: inline-block; height: 13px; width: 13px; }
        .type-actions { align-items: center; display: flex; gap: 6px; justify-content: flex-end; }
        .type-actions form { margin: 0; }
        .btn-danger-light { background: #fff; border: 1px solid #fecdca; color: #b42318; }
        .btn-danger-light:disabled { background: #f2f4f7; border-color: #d0d5dd; color: #98a2b3; cursor: not-allowed; }
        .leave-alert { background: #fef3f2; border-bottom: 1px solid #fecdca; color: #b42318; padding: 10px 16px; }
        .leave-alert.success { background: #ecfdf3; border-color: #abefc6; color: #067647; }
        .content > section { padding-bottom: 0 !important; }
        @media (max-width: 900px) { .leave-list-head { grid-template-columns: 1fr; } .leave-search-block { justify-self: stretch; } .leave-pager { padding-top: 0; } .type-actions { justify-content: flex-start; } }
    </style>
@endpush

