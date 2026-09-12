<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'name', 'approval', 'color', 'is_paid', 'default_days'])]
class LeaveType extends Model
{
    public const WORK_FROM_HOME_CODE = 'WORK_FROM_HOME';

    use HasFactory;

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    protected function casts(): array
    {
        return [
            'is_paid' => 'boolean',
            'default_days' => 'decimal:2',
        ];
    }

    public function isWorkFromHome(): bool
    {
        return $this->code === self::WORK_FROM_HOME_CODE
            || ($this->code === null && $this->name === 'Work From Home');
    }
}

