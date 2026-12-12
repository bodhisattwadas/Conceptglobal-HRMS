<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'employee_id',
    'leave_type_id',
    'company_id',
    'from_date',
    'to_date',
    'duration_days',
    'duration_hours',
    'remaining_legal_leaves',
    'description',
    'status',
    'wfh_tier',
    'requested_dates',
    'intimated_to_employee_id',
    'intimated_at',
    'requested_at',
    'approved_at',
    'approved_by',
    'approved_ip',
    'refused_at',
    'refused_by',
    'refused_ip',
])]
class LeaveRequest extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'from_date' => 'date',
            'to_date' => 'date',
            'duration_days' => 'decimal:2',
            'duration_hours' => 'decimal:2',
            'remaining_legal_leaves' => 'decimal:2',
            'requested_dates' => 'array',
            'intimated_at' => 'datetime',
            'requested_at' => 'datetime',
            'approved_at' => 'datetime',
            'refused_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function pendingWorks(): HasMany
    {
        return $this->hasMany(LeavePendingWork::class);
    }

    public function workFromHomeStatusLogs(): HasMany
    {
        return $this->hasMany(WorkFromHomeStatusLog::class);
    }

    public function wfhDays(): HasMany
    {
        return $this->hasMany(WorkFromHomeDay::class);
    }

    public function intimatedTo(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'intimated_to_employee_id');
    }

    public function scopeWorkFromHome(Builder $query): Builder
    {
        return $query->whereHas('leaveType', fn (Builder $query) => $query
            ->where('code', LeaveType::WORK_FROM_HOME_CODE)
            ->orWhere(fn (Builder $query) => $query->whereNull('code')->where('name', 'Work From Home')));
    }

    public function scopeNotWorkFromHome(Builder $query): Builder
    {
        return $query->whereHas('leaveType', fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->whereNull('code')->where('name', '!=', 'Work From Home'))
            ->orWhere(fn (Builder $query) => $query->whereNotNull('code')->where('code', '!=', LeaveType::WORK_FROM_HOME_CODE)));
    }

    public function isWorkFromHome(): bool
    {
        return $this->loadMissing('leaveType')->leaveType?->isWorkFromHome() === true;
    }
}
