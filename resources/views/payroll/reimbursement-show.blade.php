@extends('layouts.app', ['heading' => 'Payroll', 'subheading' => 'Reimbursement Details'])

@section('content')
    @include('payroll._nav')
    <div class="loan-title">Reimbursements / {{ $reimbursement->reimbursement_number }}</div>

    @php
        $canDelete = (($isPayrollAdmin ?? false) && $reimbursement->status !== 'paid')
            || (! ($isPayrollAdmin ?? false)
                && auth()->user()?->employee
                && (int) $reimbursement->employee_id === (int) auth()->user()->employee->id
                && in_array($reimbursement->status, ['draft', 'submitted'], true));
    @endphp
    <div class="px-3 py-2 bg-white border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div class="d-flex gap-2 flex-wrap align-items-center">
            <a href="{{ route('payroll.reimbursements.index') }}" class="btn btn-oh-light">Back to Reimbursements</a>
            @if($canApprove && $reimbursement->status === 'submitted')
                <form method="post" action="{{ route('payroll.reimbursements.approve', $reimbursement) }}">
                    @csrf
                    <button type="submit" class="btn btn-success btn-sm">Approve</button>
                </form>
                <form method="post" action="{{ route('payroll.reimbursements.refuse', $reimbursement) }}" class="d-flex gap-1 align-items-center">
                    @csrf
                    <input type="text" name="refusal_reason" class="form-control form-control-sm" placeholder="Refusal reason (optional)" style="width: 220px;">
                    <button type="submit" class="btn btn-danger btn-sm">Refuse</button>
                </form>
            @endif
            @if($canMarkPaid && $reimbursement->status === 'approved')
                <form method="post" action="{{ route('payroll.reimbursements.mark-paid', $reimbursement) }}">
                    @csrf
                    <button type="submit" class="btn btn-oh">Mark as Paid</button>
                </form>
            @endif
            @if($canDelete)
                <form method="post" action="{{ route('payroll.reimbursements.destroy', $reimbursement) }}" onsubmit="return confirm('Delete this reimbursement?');">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                </form>
            @endif
        </div>
        <span class="badge {{ $reimbursement->status === 'approved' || $reimbursement->status === 'paid' ? 'bg-success' : ($reimbursement->status === 'submitted' ? 'bg-primary' : ($reimbursement->status === 'refused' ? 'bg-danger' : 'bg-secondary')) }}">
            {{ strtoupper($reimbursement->status) }}
        </span>
    </div>

    <section class="loan-sheet">
        <h2>{{ $reimbursement->reimbursement_number }}</h2>
        <div class="loan-grid">
            <div class="loan-fields readonly">
                <label>Employee</label><span>{{ $reimbursement->employee?->full_name }}</span>
                <label>Department</label><span>{{ $reimbursement->employee?->workInformation?->department?->name ?? '-' }}</span>
                <label>Reporting Manager</label><span>{{ $reimbursement->employee?->workInformation?->reportingManager?->full_name ?? '-' }}</span>
                <label>Title</label><span>{{ $reimbursement->title }}</span>
            </div>
            <div class="loan-fields readonly">
                <label>Category</label><span>{{ $reimbursement->category }}</span>
                <label>Expense Date</label><span>{{ $reimbursement->expense_date?->format('d/m/Y') }}</span>
                <label>Amount</label><span>{{ $reimbursement->currency_code }} {{ number_format((float) $reimbursement->amount, 2) }}</span>
                <label>Company</label><span>{{ $reimbursement->company?->name ?? '-' }}</span>
            </div>
        </div>

        @if($reimbursement->description)
            <div class="mt-4">
                <div class="fw-bold mb-1">Description</div>
                <div class="p-3 bg-light border rounded">{{ $reimbursement->description }}</div>
            </div>
        @endif

        @if($reimbursement->refusal_reason)
            <div class="mt-4">
                <div class="fw-bold text-danger mb-1">Refusal Reason</div>
                <div class="p-3 bg-danger-subtle border border-danger-subtle rounded">{{ $reimbursement->refusal_reason }}</div>
            </div>
        @endif

        <div class="loan-tab">Supporting Documents</div>
        <table class="loan-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Filename</th>
                    <th>Type</th>
                    <th class="text-end">Size</th>
                    <th>Download</th>
                </tr>
            </thead>
            <tbody>
            @php($attachments = $reimbursement->attachments ?? [])
            @if(count($attachments) > 0)
                @foreach($attachments as $idx => $attachment)
                    <tr>
                        <td>{{ $idx + 1 }}</td>
                        <td>{{ $attachment['name'] ?? 'Document' }}</td>
                        <td>{{ $attachment['mime'] ?? '-' }}</td>
                        <td class="text-end">{{ isset($attachment['size']) ? number_format($attachment['size'] / 1024, 1).' KB' : '-' }}</td>
                        <td>
                            <a href="{{ route('payroll.reimbursements.download', ['reimbursement' => $reimbursement, 'attachment' => $idx]) }}" class="btn btn-oh-light btn-sm">
                                <i class="bi bi-download"></i> Download
                            </a>
                        </td>
                    </tr>
                @endforeach
            @elseif($reimbursement->document_path)
                <tr>
                    <td>1</td>
                    <td>{{ $reimbursement->document_name ?? basename($reimbursement->document_path) }}</td>
                    <td>-</td>
                    <td class="text-end">-</td>
                    <td>
                        <a href="{{ route('payroll.reimbursements.download', $reimbursement) }}" class="btn btn-oh-light btn-sm">
                            <i class="bi bi-download"></i> Download
                        </a>
                    </td>
                </tr>
            @else
                <tr><td colspan="5" class="text-center text-muted py-3">No supporting documents uploaded.</td></tr>
            @endif
            </tbody>
        </table>

        <div class="mt-4">
            <h5 class="h6 fw-bold">Audit Trail</h5>
            <ul class="small text-muted mb-0">
                @if($reimbursement->submitted_at)
                    <li>Submitted by {{ $reimbursement->submittedBy?->name ?? 'User' }} on {{ $reimbursement->submitted_at->format('d/m/Y H:i') }}</li>
                @endif
                @if($reimbursement->approved_at)
                    <li>Approved by {{ $reimbursement->approvedBy?->name ?? 'User' }} on {{ $reimbursement->approved_at->format('d/m/Y H:i') }}@if($isPayrollAdmin ?? false) (IP: {{ $reimbursement->approved_ip }})@endif</li>
                @endif
                @if($reimbursement->refused_at)
                    <li>Refused by {{ $reimbursement->refusedBy?->name ?? 'User' }} on {{ $reimbursement->refused_at->format('d/m/Y H:i') }}</li>
                @endif
                @if($reimbursement->paid_at)
                    <li>Marked as Paid on {{ $reimbursement->paid_at->format('d/m/Y H:i') }}</li>
                @endif
                @if(! $reimbursement->submitted_at && ! $reimbursement->approved_at && ! $reimbursement->refused_at && ! $reimbursement->paid_at)
                    <li>Draft created on {{ $reimbursement->created_at?->format('d/m/Y H:i') }}</li>
                @endif
            </ul>
        </div>
    </section>
@endsection
