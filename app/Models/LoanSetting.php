<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoanSetting extends Model
{
    protected $fillable = [
        'default_currency_code',
        'default_loan_amount',
        'minimum_loan_amount',
        'maximum_loan_amount',
        'default_installments',
        'approval_required',
        'default_payment_method',
        'treasury_account',
        'loan_account',
        'journal',
    ];

    protected function casts(): array
    {
        return [
            'default_loan_amount' => 'decimal:2',
            'minimum_loan_amount' => 'decimal:2',
            'maximum_loan_amount' => 'decimal:2',
            'default_installments' => 'integer',
            'approval_required' => 'boolean',
        ];
    }
}
