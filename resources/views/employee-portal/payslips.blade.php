@extends('layouts.app', [
    'heading' => 'My Payslips',
    'subheading' => $employee->full_name,
])

@section('content')
<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h1 class="h4 mb-1">My Payslips</h1>
        <div class="text-secondary">Approved and finalized payslips available for download.</div>
    </div>
    <a href="{{ route('employee.dashboard') }}" class="btn btn-outline-secondary">Back to Dashboard</a>
</div>

<div class="card table-card">
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Reference</th>
                    <th>Period</th>
                    <th>Status</th>
                    <th class="text-end">Gross Earnings</th>
                    <th class="text-end">Deductions</th>
                    <th class="text-end">Net Pay</th>
                    <th class="text-end">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($payslips as $payslip)
                    <tr>
                        <td class="fw-semibold">{{ $payslip->reference }}</td>
                        <td>
                            {{ $payslip->date_from?->format('d/m/Y') ?? '-' }}
                            –
                            {{ $payslip->date_to?->format('d/m/Y') ?? '-' }}
                        </td>
                        <td>
                            <span class="badge {{ $payslip->status === 'done' ? 'text-bg-success' : 'text-bg-primary' }}">
                                {{ ucfirst($payslip->status) }}
                            </span>
                        </td>
                        <td class="text-end">{{ number_format((float) $payslip->gross_earnings, 2) }}</td>
                        <td class="text-end">{{ number_format((float) $payslip->total_deductions, 2) }}</td>
                        <td class="text-end fw-semibold">{{ number_format((float) $payslip->net_pay, 2) }}</td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1">
                                <a href="{{ route('employee.payslips.show', $payslip) }}" class="btn btn-sm btn-outline-secondary">
                                    <i class="bi bi-eye"></i>
                                    View
                                </a>
                                <a href="{{ route('employee.payslips.download', $payslip) }}" class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-download"></i>
                                    Download PDF
                                </a>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="text-center text-secondary py-4">No approved payslips available yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($payslips->hasPages())
        <div class="card-footer bg-white">
            {{ $payslips->links() }}
        </div>
    @endif
</div>
@endsection
