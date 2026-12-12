<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'employee_id',
    'deduction_date',
    'billing_month',
    'year',
    'source_type',
    'source_id',
    'days',
    'reason',
    'idempotency_key',
])]
class LeaveDeduction extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'deduction_date' => 'date',
            'year' => 'integer',
            'source_id' => 'integer',
            'days' => 'decimal:2',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
