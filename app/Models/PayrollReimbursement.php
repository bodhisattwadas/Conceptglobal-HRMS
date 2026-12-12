<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'reimbursement_number',
    'employee_id',
    'company_id',
    'title',
    'category',
    'expense_date',
    'amount',
    'currency_code',
    'description',
    'document_path',
    'document_name',
    'attachments',
    'status',
    'submitted_at',
    'submitted_by',
    'approved_at',
    'approved_by',
    'approved_ip',
    'refused_at',
    'refused_by',
    'refusal_reason',
    'paid_at',
])]
class PayrollReimbursement extends Model
{
    use HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'expense_date' => 'date',
            'amount' => 'decimal:2',
            'attachments' => 'array',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'refused_at' => 'datetime',
            'paid_at' => 'datetime',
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

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function refusedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refused_by');
    }
}
