@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Reimbursement'])

@section('content')
    @include('payroll._nav')
    <div class="loan-title">Reimbursements</div>
    <div class="px-3 py-2 bg-white border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div class="d-flex gap-2 align-items-center flex-wrap">
            <a href="{{ route('payroll.reimbursements.create') }}" class="btn btn-oh">Submit Reimbursement</a>
            @if($isPayrollAdmin && $employees->isNotEmpty())
                <form method="get" action="{{ route('payroll.reimbursements.index') }}" class="d-flex gap-2 align-items-center">
                    @if($status !== '')
                        <input type="hidden" name="status" value="{{ $status }}">
                    @endif
                    <select name="employee_id" class="form-select form-select-sm" style="width: 220px;" onchange="this.form.submit()">
                        <option value="">All Employees</option>
                        @foreach($employees as $emp)
                            <option value="{{ $emp->id }}" @selected($employeeId === $emp->id)>{{ $emp->full_name }}</option>
                        @endforeach
                    </select>
                </form>
            @endif
        </div>
        <div class="d-flex flex-wrap gap-1">
            @foreach(['' => 'All', 'draft' => 'Draft', 'submitted' => 'Submitted', 'approved' => 'Approved', 'refused' => 'Refused', 'paid' => 'Paid'] as $key => $label)
                <a href="{{ route('payroll.reimbursements.index', array_filter(['status' => $key, 'employee_id' => $employeeId ?: null])) }}"
                   class="btn btn-sm {{ $status === $key ? 'btn-oh' : 'btn-oh-light' }}">{{ $label }}</a>
            @endforeach
        </div>
    </div>

    <table class="loan-table mt-2">
        <thead>
            <tr>
                <th>Reimbursement #</th>
                <th>Employee</th>
                <th>Title</th>
                <th>Category</th>
                <th>Expense Date</th>
                <th class="text-end">Amount</th>
                <th>Documents</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
        @forelse($reimbursements as $reimbursement)
            @php
                $docCount = count($reimbursement->attachments ?? ($reimbursement->document_path ? [['path' => $reimbursement->document_path]] : []));
                $canDelete = ($isPayrollAdmin && $reimbursement->status !== 'paid')
                    || (! $isPayrollAdmin
                        && auth()->user()?->employee
                        && (int) $reimbursement->employee_id === (int) auth()->user()->employee->id
                        && in_array($reimbursement->status, ['draft', 'submitted'], true));
            @endphp
            <tr>
                <td><a href="{{ route('payroll.reimbursements.show', $reimbursement) }}">{{ $reimbursement->reimbursement_number }}</a></td>
                <td>{{ $reimbursement->employee?->full_name }}</td>
                <td>{{ $reimbursement->title }}</td>
                <td>{{ $reimbursement->category }}</td>
                <td>{{ $reimbursement->expense_date?->format('d/m/Y') }}</td>
                <td class="text-end">{{ $reimbursement->currency_code }} {{ number_format((float) $reimbursement->amount, 2) }}</td>
                <td>
                    @if($docCount > 0)
                        <a href="{{ route('payroll.reimbursements.download', $reimbursement) }}" class="btn btn-oh-light btn-sm">
                            <i class="bi bi-paperclip"></i> {{ $docCount }} {{ $docCount === 1 ? 'File' : 'Files' }}
                        </a>
                    @else
                        <span class="text-muted small">None</span>
                    @endif
                </td>
                <td>
                    <span class="badge {{ $reimbursement->status === 'approved' || $reimbursement->status === 'paid' ? 'bg-success' : ($reimbursement->status === 'submitted' ? 'bg-primary' : ($reimbursement->status === 'refused' ? 'bg-danger' : 'bg-secondary')) }}">
                        {{ ucfirst($reimbursement->status) }}
                    </span>
                </td>
                <td>
                    <div class="d-inline-flex gap-1 align-items-center">
                        <a href="{{ route('payroll.reimbursements.show', $reimbursement) }}" class="btn btn-oh-light btn-sm">View</a>
                        @if($canDelete)
                            <form method="post" action="{{ route('payroll.reimbursements.destroy', $reimbursement) }}" onsubmit="return confirm('Delete this reimbursement?');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                            </form>
                        @endif
                    </div>
                </td>
            </tr>
        @empty
            <tr><td colspan="9" class="text-center py-4 text-muted">No reimbursements found.</td></tr>
        @endforelse
        </tbody>
    </table>
    <div class="p-3">{{ $reimbursements->links() }}</div>
@endsection
