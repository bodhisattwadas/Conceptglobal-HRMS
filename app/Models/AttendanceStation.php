<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'company_id',
    'name',
    'code',
    'location_label',
    'is_active',
    'allowed_modes',
    'current_session_id',
    'created_by',
])]
class AttendanceStation extends Model
{
    use HasFactory;

    public const MODE_AUTO = 'AUTO';

    public const MODE_CHECK_IN = 'CHECK_IN';

    public const MODE_CHECK_OUT = 'CHECK_OUT';

    public const VALID_MODES = [
        self::MODE_AUTO,
        self::MODE_CHECK_IN,
        self::MODE_CHECK_OUT,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'allowed_modes' => 'array',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function currentSession(): BelongsTo
    {
        return $this->belongsTo(AttendanceSession::class, 'current_session_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(AttendanceSession::class, 'station_id');
    }

    /**
     * @return list<string>
     */
    public function resolvedAllowedModes(): array
    {
        $modes = $this->allowed_modes;

        if (! is_array($modes) || $modes === []) {
            return self::VALID_MODES;
        }

        $filtered = array_values(array_intersect(self::VALID_MODES, $modes));

        if ($filtered === []) {
            return self::VALID_MODES;
        }

        // Legacy stations configured with both CHECK_IN and CHECK_OUT automatically allow unified AUTO mode.
        if (! in_array(self::MODE_AUTO, $filtered, true)
            && in_array(self::MODE_CHECK_IN, $filtered, true)
            && in_array(self::MODE_CHECK_OUT, $filtered, true)) {
            array_unshift($filtered, self::MODE_AUTO);
        }

        return $filtered;
    }

    public function allowsMode(string $mode): bool
    {
        return in_array($mode, $this->resolvedAllowedModes(), true);
    }
}
