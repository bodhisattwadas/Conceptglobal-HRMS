<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'station_id',
    'initiated_by',
    'status',
    'punch_mode',
    'started_at',
    'ended_at',
    'last_activity_at',
    'current_qr_token_id',
    'sequence',
    'stopped_by',
    'stop_reason',
])]
class AttendanceSession extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_STOPPED = 'stopped';

    public const STATUS_TIMED_OUT = 'timed_out';

    public const STATUS_SECURITY_REVOKED = 'security_revoked';

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'sequence' => 'integer',
        ];
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(AttendanceStation::class, 'station_id');
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }

    public function stopper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stopped_by');
    }

    public function currentQrToken(): BelongsTo
    {
        return $this->belongsTo(AttendanceQrToken::class, 'current_qr_token_id');
    }

    public function qrTokens(): HasMany
    {
        return $this->hasMany(AttendanceQrToken::class, 'session_id');
    }

    public function captureSessions(): HasMany
    {
        return $this->hasMany(AttendanceCaptureSession::class, 'session_id');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isSecurityRevoked(): bool
    {
        return $this->status === self::STATUS_SECURITY_REVOKED;
    }
}
