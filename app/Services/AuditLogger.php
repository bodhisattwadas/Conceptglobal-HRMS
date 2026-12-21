<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class AuditLogger
{
    /**
     * @var array<int, string>
     */
    private const SENSITIVE_KEYS = [
        'password',
        'remember_token',
        'desktop_api_token',
        'desktop_api_token_hash',
        'current_password',
        'password_confirmation',
        'qr_payload',
        'token',
        'token_digest',
        'encrypted_display_token',
        'capture_grant',
        'grant_digest',
        'encrypted_replay_grant',
        'access_token',
        'photo',
    ];

    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public function log(
        string $event,
        Model|string $auditable,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?Request $request = null,
    ): AuditLog {
        $resolvedRequest = $request ?? (app()->bound('request') ? request() : null);
        $userId = $resolvedRequest?->user()?->getAuthIdentifier() ?? auth()->id();

        if ($auditable instanceof Model) {
            $auditableType = $auditable->getMorphClass();
            $key = $auditable->getKey();
            $auditableId = is_numeric($key) ? (int) $key : null;
        } else {
            $auditableType = $auditable;
            $auditableId = null;
        }

        return AuditLog::create([
            'user_id' => is_numeric($userId) ? (int) $userId : null,
            'event' => mb_substr($event, 0, 50),
            'auditable_type' => $auditableType,
            'auditable_id' => $auditableId,
            'old_values' => $this->redact($oldValues),
            'new_values' => $this->redact($newValues),
            'ip_address' => $resolvedRequest?->ip(),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public static function record(
        string $event,
        Model|string $auditable,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?Request $request = null,
    ): AuditLog {
        return app(self::class)->log($event, $auditable, $oldValues, $newValues, $request);
    }

    /**
     * @param  array<int|string, mixed>|null  $values
     * @return array<int|string, mixed>|null
     */
    private function redact(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        $sanitized = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                $sanitized[$key] = '[REDACTED]';

                continue;
            }

            $sanitized[$key] = is_array($value) ? $this->redact($value) : $value;
        }

        return $sanitized;
    }
}
