<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'capture_session_id',
    'employee_id',
    'attendance_record_id',
    'punch_type',
    'storage_disk',
    'storage_key',
    'sha256',
    'mime',
    'bytes',
    'width',
    'height',
    'uploaded_at',
    'retain_until',
    'purged_at',
    'capture_request_key',
    'request_fingerprint',
])]
#[Hidden(['storage_disk', 'storage_key', 'request_fingerprint'])]
class AttendanceCapture extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'uploaded_at' => 'datetime',
            'retain_until' => 'datetime',
            'purged_at' => 'datetime',
        ];
    }

    public function captureSession(): BelongsTo
    {
        return $this->belongsTo(AttendanceCaptureSession::class, 'capture_session_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function attendanceRecord(): BelongsTo
    {
        return $this->belongsTo(AttendanceRecord::class, 'attendance_record_id');
    }
}
