<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'scan_id',
    'employee_id',
    'user_id',
    'station_id',
    'session_id',
    'qr_token_id',
    'grant_digest',
    'encrypted_replay_grant',
    'scan_request_id',
    'payload_fingerprint',
    'punch_mode',
    'status',
    'accepted_at',
    'expires_at',
    'completed_at',
    'cancelled_at',
    'attendance_record_id',
])]
#[Hidden(['grant_digest', 'encrypted_replay_grant', 'payload_fingerprint'])]
class AttendanceCaptureSession extends Model
{
    use HasFactory;

    public const STATUS_ISSUED = 'issued';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REVOKED = 'revoked';

    protected function casts(): array
    {
        return [
            'accepted_at' => 'datetime',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(AttendanceStation::class, 'station_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(AttendanceSession::class, 'session_id');
    }

    public function qrToken(): BelongsTo
    {
        return $this->belongsTo(AttendanceQrToken::class, 'qr_token_id');
    }

    public function attendanceRecord(): BelongsTo
    {
        return $this->belongsTo(AttendanceRecord::class, 'attendance_record_id');
    }

    public function capture(): HasOne
    {
        return $this->hasOne(AttendanceCapture::class, 'capture_session_id');
    }
}
