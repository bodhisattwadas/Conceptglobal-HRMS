@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Payslip Batches'])

@section('content')
    @php
        $authUser = auth()->user();
        $canManagePayroll = $authUser && ($authUser->isSuperAdmin() || $authUser->hasModulePermission('payroll.manage'));
    @endphp

    @include('payroll._nav')
    <div class="loan-title">Payslip Batches</div>

    <div class="px-3 pb-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div class="d-flex gap-2 flex-wrap">
            @if($canManagePayroll)
                <a href="{{ route('payroll.batches.create') }}" class="btn btn-oh">Create</a>
                <form id="batch-bulk-delete-form" method="post" action="{{ route('payroll.batches.bulk-delete') }}" onsubmit="return confirm('Delete the selected payslip batches and their draft/computed payslips?');">
                    @csrf
                    <button type="submit" class="btn btn-outline-danger btn-sm" id="batch-bulk-delete-btn" disabled>
                        <i class="bi bi-trash"></i>
                        Delete Selected
                    </button>
                </form>
            @endif
        </div>
    </div>

    <div class="table-responsive">
        <table class="loan-table">
            <thead>
                <tr>
                    @if($canManagePayroll)
                        <th style="width: 36px;">
                            <input type="checkbox" class="form-check-input" id="select-all-batches" aria-label="Select all batches">
                        </th>
                    @endif
                    <th>Batch</th>
                    <th>Period</th>
                    <th>Payslips</th>
                    <th>Status</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
            @forelse($batches as $b)
                @php($canMutateBatch = $canManagePayroll && in_array($b->state, ['draft', 'computed'], true) && ! ($b->has_locked_payslips ?? false))
                <tr>
                    @if($canManagePayroll)
                        <td>
                            <input
                                type="checkbox"
                                class="form-check-input batch-select-checkbox"
                                name="batch_ids[]"
                                value="{{ $b->id }}"
                                form="batch-bulk-delete-form"
                                @disabled(! $canMutateBatch)
                                aria-label="Select batch {{ $b->name }}"
                            >
                        </td>
                    @endif
                    <td><a href="{{ route('payroll.batches.show', $b) }}">{{ $b->name }}</a></td>
                    <td>{{ $b->date_from?->format('d/m/Y') }} - {{ $b->date_to?->format('d/m/Y') }}</td>
                    <td>{{ $b->payslips_count }}</td>
                    <td>
                        <span class="badge {{ $b->state === 'approved' ? 'bg-success' : ($b->state === 'computed' ? 'bg-info text-dark' : ($b->state === 'closed' ? 'bg-dark' : 'bg-secondary')) }}">
                            {{ ucfirst($b->state) }}
                        </span>
                    </td>
                    <td class="text-end">
                        <div class="d-inline-flex gap-1 flex-wrap justify-content-end">
                            <a href="{{ route('payroll.batches.show', $b) }}" class="btn btn-oh-light btn-sm">View</a>
                            @if($canMutateBatch)
                                <a href="{{ route('payroll.batches.edit', $b) }}" class="btn btn-oh-light btn-sm">Edit</a>
                                <form method="post" action="{{ route('payroll.batches.destroy', $b) }}" onsubmit="return confirm('Delete this batch and all its draft/computed payslips?');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                                </form>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $canManagePayroll ? 6 : 5 }}" class="text-center text-muted py-4">No payslip batches found.</td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="p-3">{{ $batches->links() }}</div>
@endsection

@if($canManagePayroll)
@push('scripts')
<script>
    (function () {
        const selectAll = document.getElementById('select-all-batches');
        const deleteBtn = document.getElementById('batch-bulk-delete-btn');
        const checkboxes = Array.from(document.querySelectorAll('.batch-select-checkbox'));

        function syncButtonState() {
            if (!deleteBtn) return;
            const anyChecked = checkboxes.some((cb) => !cb.disabled && cb.checked);
            deleteBtn.disabled = !anyChecked;
        }

        if (selectAll) {
            selectAll.addEventListener('change', function () {
                checkboxes.forEach((cb) => {
                    if (!cb.disabled) {
                        cb.checked = selectAll.checked;
                    }
                });
                syncButtonState();
            });
        }

        checkboxes.forEach((cb) => {
            cb.addEventListener('change', function () {
                if (selectAll) {
                    const enabled = checkboxes.filter((item) => !item.disabled);
                    selectAll.checked = enabled.length > 0 && enabled.every((item) => item.checked);
                }
                syncButtonState();
            });
        });
    })();
</script>
@endpush
@endif
