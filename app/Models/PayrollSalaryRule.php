<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayrollSalaryRule extends Model
{
    protected $fillable = [
        'name',
        'code',
        'sequence',
        'active',
        'appears_on_payslip',
        'show_in_ytd',
        'show_in_ctc',
        'condition_based_on',
        'amount_type',
        'component_type',
        'calculation_type',
        'fixed_amount',
        'percentage',
        'base_rule_code',
        'python_code',
        'contribution_register',
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'appears_on_payslip' => 'boolean',
            'show_in_ytd' => 'boolean',
            'show_in_ctc' => 'boolean',
            'fixed_amount' => 'decimal:2',
            'percentage' => 'decimal:4',
        ];
    }
}
