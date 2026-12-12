<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'leave_request_id',
    'employee_id',
    'wfh_date',
    'billing_month',
    'tier',
    'status',
    'sr_manager_id',
    'applied_at',
    'approved_at',
    'approved_by',
])]
class WorkFromHomeDay extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'wfh_date' => 'date',
            'applied_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    public function leaveRequest(): BelongsTo
    {
        return $this->belongsTo(LeaveRequest::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function srManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'sr_manager_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
