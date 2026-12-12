<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'employee_id',
    'company_id',
    'deduction_date',
    'billing_month',
    'source_type',
    'source_id',
    'leave_deduction_days',
    'salary_debit_days',
    'daily_rate',
    'amount',
    'currency_code',
    'status',
    'payroll_payslip_id',
    'reason',
    'idempotency_key',
    'created_by',
])]
class PayrollDeduction extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'deduction_date' => 'date',
            'source_id' => 'integer',
            'leave_deduction_days' => 'decimal:2',
            'salary_debit_days' => 'decimal:2',
            'daily_rate' => 'decimal:2',
            'amount' => 'decimal:2',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(PayrollPayslip::class, 'payroll_payslip_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
