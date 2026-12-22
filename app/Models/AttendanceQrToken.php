<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'session_id',
    'token_digest',
    'encrypted_display_token',
    'sequence',
    'state',
    'issued_at',
    'expires_at',
    'consumed_at',
    'revoked_at',
    'consumed_by_employee_id',
])]
#[Hidden(['token_digest', 'encrypted_display_token'])]
class AttendanceQrToken extends Model
{
    use HasFactory;

    public const STATE_ISSUED = 'issued';

    public const STATE_CONSUMED = 'consumed';

    public const STATE_EXPIRED = 'expired';

    public const STATE_REVOKED = 'revoked';

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(AttendanceSession::class, 'session_id');
    }

    public function consumedByEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'consumed_by_employee_id');
    }

    public function captureSession(): HasOne
    {
        return $this->hasOne(AttendanceCaptureSession::class, 'qr_token_id');
    }
}
