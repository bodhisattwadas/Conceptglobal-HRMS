<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollPayslip extends Model
{
    protected $fillable = [
        'payroll_payslip_batch_id',
        'employee_id',
        'reference',
        'name',
        'notes',
        'date_from',
        'date_to',
        'status',
        'gross_earnings',
        'total_deductions',
        'net_pay',
        'employer_contribution',
        'total_ctc',
        'calculation_snapshot',
        'calculated_at',
    ];

    protected function casts(): array
    {
        return [
            'date_from' => 'date',
            'date_to' => 'date',
            'gross_earnings' => 'decimal:2',
            'total_deductions' => 'decimal:2',
            'net_pay' => 'decimal:2',
            'employer_contribution' => 'decimal:2',
            'total_ctc' => 'decimal:2',
            'calculation_snapshot' => 'array',
            'calculated_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PayrollPayslipBatch::class, 'payroll_payslip_batch_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
