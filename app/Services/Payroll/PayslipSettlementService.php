<?php

namespace App\Services\Payroll;

use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanInstallment;
use App\Models\PayrollPayslip;
use App\Models\PayrollReimbursement;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\LoanRepaymentService;
use Illuminate\Http\Request;

class PayslipSettlementService
{
    public function __construct(
        private readonly LoanRepaymentService $loanRepayments,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function settlePayslip(
        PayrollPayslip $payslip,
        ?User $actor = null,
        ?Request $request = null,
        ?string $batchLabel = null,
    ): void {
        $payslip->loadMissing('batch');

        $integrated = $payslip->calculation_snapshot['integrated'] ?? [];

        $reimbursementIds = array_values(array_unique(array_filter(array_map(
            'intval',
            (array) ($integrated['reimbursement_ids'] ?? [])
        ))));

        if ($reimbursementIds !== []) {
            $reimbursements = PayrollReimbursement::query()
                ->whereIn('id', $reimbursementIds)
                ->lockForUpdate()
                ->get();

            foreach ($reimbursements as $reimbursement) {
                if ($reimbursement->status !== 'approved') {
                    continue;
                }

                $reimbursement->update([
                    'status' => 'paid',
                    'paid_at' => now(),
                ]);

                $this->auditLogger->log(
                    'payroll.reimbursement.paid',
                    $reimbursement,
                    ['status' => 'approved'],
                    ['status' => 'paid', 'payroll_payslip_id' => $payslip->id],
                    $request,
                );
            }
        }

        $scheduledMap = [];
        foreach ((array) ($integrated['loan_installments'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['id'])) {
                $scheduledMap[(int) $entry['id']] = round((float) ($entry['scheduled_amount'] ?? 0), 2);
            }
        }

        $installmentIds = array_values(array_unique(array_filter(array_merge(
            array_keys($scheduledMap),
            array_map('intval', (array) ($integrated['loan_installment_ids'] ?? []))
        ))));

        if ($installmentIds === []) {
            return;
        }

        $resolvedBatchLabel = $batchLabel !== null && $batchLabel !== ''
            ? $batchLabel
            : ($payslip->batch ? ($payslip->batch->name ?: '#'.$payslip->batch->id) : null);

        $notes = $resolvedBatchLabel !== null
            ? 'Settled via payroll batch '.$resolvedBatchLabel.' ('.$payslip->reference.')'
            : 'Settled via payslip '.$payslip->reference;

        foreach ($installmentIds as $installmentId) {
            $lockedInstallment = EmployeeLoanInstallment::query()
                ->lockForUpdate()
                ->find($installmentId);

            if (! $lockedInstallment) {
                continue;
            }

            $lockedLoan = EmployeeLoan::query()
                ->lockForUpdate()
                ->find($lockedInstallment->employee_loan_id);

            if (! $lockedLoan || $lockedLoan->status !== 'approved') {
                continue;
            }

            $remainingAmount = round((float) $lockedInstallment->remaining_amount, 2);
            if ($lockedInstallment->status === 'paid' || $remainingAmount <= 0) {
                continue;
            }

            $scheduledAmount = $scheduledMap[$installmentId] ?? $remainingAmount;
            $repaymentAmount = round(min($scheduledAmount, $remainingAmount), 2);

            if ($repaymentAmount <= 0) {
                continue;
            }

            $oldInstallmentValues = [
                'status' => $lockedInstallment->status,
                'paid_amount' => (float) $lockedInstallment->paid_amount,
                'remaining_amount' => $remainingAmount,
            ];

            $updatedInstallment = $this->loanRepayments->recordInstallmentRepayment(
                installment: $lockedInstallment,
                amount: $repaymentAmount,
                paymentMethod: 'salary_deduction',
                notes: $notes,
                actorUserId: $actor?->id,
                actorIp: $request?->ip(),
                paidDate: $payslip->date_to ?? now(),
                paymentReference: $payslip->reference,
                actorName: $actor?->name,
            );

            $this->auditLogger->log(
                'loan.repayment.salary_deduction',
                $updatedInstallment,
                $oldInstallmentValues,
                [
                    'status' => $updatedInstallment->status,
                    'paid_amount' => (float) $updatedInstallment->paid_amount,
                    'remaining_amount' => (float) $updatedInstallment->remaining_amount,
                    'repayment_amount' => $repaymentAmount,
                    'payroll_payslip_id' => $payslip->id,
                ],
                $request,
            );
        }
    }
}
