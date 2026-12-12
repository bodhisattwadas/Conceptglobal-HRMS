<?php

namespace App\Services;

use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanInstallment;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LoanRepaymentService
{
    public function recordInstallmentRepayment(
        EmployeeLoanInstallment $installment,
        float $amount,
        ?string $paymentMethod = null,
        ?string $notes = null,
        ?int $actorUserId = null,
        ?string $actorIp = null,
        ?CarbonInterface $paidDate = null,
        ?string $paymentReference = null,
        ?string $actorName = null,
    ): EmployeeLoanInstallment {
        return DB::transaction(function () use (
            $installment,
            $amount,
            $paymentMethod,
            $notes,
            $actorUserId,
            $actorIp,
            $paidDate,
            $paymentReference,
            $actorName,
        ): EmployeeLoanInstallment {
            $lockedInstallment = EmployeeLoanInstallment::query()
                ->lockForUpdate()
                ->findOrFail($installment->id);

            $lockedLoan = EmployeeLoan::query()
                ->lockForUpdate()
                ->findOrFail($lockedInstallment->employee_loan_id);

            if (! in_array($lockedLoan->status, ['approved', 'paid'], true)) {
                throw ValidationException::withMessages([
                    'loan' => 'Only approved loans can receive repayments.',
                ]);
            }

            $remainingBefore = round((float) $lockedInstallment->remaining_amount, 2);

            if ($lockedInstallment->status === 'paid' || $remainingBefore <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'This installment is already fully paid.',
                ]);
            }

            $normalizedAmount = round($amount, 2);

            if ($normalizedAmount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'Repayment amount must be greater than zero.',
                ]);
            }

            if ($normalizedAmount > $remainingBefore) {
                throw ValidationException::withMessages([
                    'amount' => 'Repayment cannot be greater than the remaining installment amount.',
                ]);
            }

            $paidAmount = round((float) $lockedInstallment->paid_amount + $normalizedAmount, 2);
            $remainingAmount = max(0.0, round((float) $lockedInstallment->amount - $paidAmount, 2));
            $repaidBy = $actorName;

            if ($repaidBy === null && $actorUserId !== null) {
                $repaidBy = User::query()->find($actorUserId)?->name ?? (string) $actorUserId;
            }

            if ($repaidBy === null) {
                $repaidBy = auth()->user()?->name;
            }

            $lockedInstallment->update([
                'paid_amount' => $paidAmount,
                'remaining_amount' => $remainingAmount,
                'status' => $remainingAmount <= 0 ? 'paid' : 'partial',
                'paid_date' => ($paidDate ?? now())->toDateString(),
                'payment_method' => $paymentMethod !== null && $paymentMethod !== '' ? $paymentMethod : null,
                'payment_reference' => $paymentReference,
                'repayment_notes' => $notes,
                'repaid_at' => now(),
                'repaid_by' => $repaidBy,
                'repaid_ip' => $actorIp,
            ]);

            $this->syncLoanTotals($lockedLoan);

            return $lockedInstallment->refresh()->load('loan');
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function recordRepayment(
        EmployeeLoanInstallment $installment,
        float $amount,
        array $attributes = [],
    ): EmployeeLoanInstallment {
        $rawPaidDate = $attributes['paid_date'] ?? null;
        $paidDate = match (true) {
            $rawPaidDate instanceof CarbonInterface => $rawPaidDate,
            is_string($rawPaidDate) && $rawPaidDate !== '' => Carbon::parse($rawPaidDate),
            default => null,
        };

        $actorUserId = isset($attributes['actor_user_id']) && is_numeric($attributes['actor_user_id'])
            ? (int) $attributes['actor_user_id']
            : null;

        return $this->recordInstallmentRepayment(
            installment: $installment,
            amount: $amount,
            paymentMethod: isset($attributes['payment_method']) ? (string) $attributes['payment_method'] : null,
            notes: $attributes['repayment_notes'] ?? $attributes['notes'] ?? null,
            actorUserId: $actorUserId,
            actorIp: $attributes['repaid_ip'] ?? $attributes['actor_ip'] ?? null,
            paidDate: $paidDate,
            paymentReference: $attributes['payment_reference'] ?? null,
            actorName: isset($attributes['repaid_by']) ? (string) $attributes['repaid_by'] : null,
        );
    }

    public function syncLoanTotals(EmployeeLoan $loan): EmployeeLoan
    {
        $loan->load('installments');

        $totalAmount = round(
            (float) $loan->installments->sum(fn (EmployeeLoanInstallment $installment) => (float) $installment->amount),
            2
        );
        $totalPaid = round(
            (float) $loan->installments->sum(fn (EmployeeLoanInstallment $installment) => (float) $installment->paid_amount),
            2
        );
        $effectiveTotal = $totalAmount > 0 ? $totalAmount : round((float) $loan->loan_amount, 2);
        $balance = max(0.0, round($effectiveTotal - $totalPaid, 2));
        $status = $loan->status;

        if (in_array($loan->status, ['approved', 'paid'], true)) {
            $status = $balance <= 0 ? 'paid' : 'approved';
        }

        $loan->update([
            'total_amount' => $effectiveTotal,
            'total_paid_amount' => $totalPaid,
            'balance_amount' => $balance,
            'status' => $status,
        ]);

        return $loan->refresh();
    }
}
