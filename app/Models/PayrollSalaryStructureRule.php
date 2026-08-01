<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollSalaryStructureRule extends Model
{
    protected $fillable = [
        'payroll_salary_structure_id',
        'payroll_salary_rule_id',
        'calculation_type',
        'fixed_amount',
        'percentage',
        'base_rule_code',
        'sequence',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'fixed_amount' => 'decimal:2',
            'percentage' => 'decimal:4',
            'active' => 'boolean',
        ];
    }

    public function structure(): BelongsTo
    {
        return $this->belongsTo(PayrollSalaryStructure::class, 'payroll_salary_structure_id');
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(PayrollSalaryRule::class, 'payroll_salary_rule_id');
    }
}
