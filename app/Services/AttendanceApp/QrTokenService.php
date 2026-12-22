<?php

namespace App\Services\AttendanceApp;

use App\Exceptions\AttendanceAppException;
use App\Models\AttendanceQrToken;
use App\Models\AttendanceSession;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Crypt;
use Throwable;

class QrTokenService
{
    public function prefix(): string
    {
        return (string) config('attendance_app.token_prefix', 'hrms-att:v1:');
    }

    public function ttlSeconds(): int
    {
        return max(5, (int) config('attendance_app.qr_ttl_seconds', 20));
    }

    public function generateOpaqueSecret(): string
    {
        $bytes = max(16, (int) config('attendance_app.token_bytes', 32));

        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    public function digest(string $value): string
    {
        return hash('sha256', $value);
    }

    /**
     * Validate strict app-specific QR payload format and return normalized components.
     *
     * @return array{payload: string, raw: string, digest: string}
     */
    public function parseAndDigest(string $payload): array
    {
        $trimmed = trim($payload);
        $prefix = $this->prefix();

        if ($trimmed === '' || strlen($trimmed) > 128 || ! str_starts_with($trimmed, $prefix)) {
            throw new AttendanceAppException(
                'QR_FORMAT_INVALID',
                'Invalid QR code format. Scan an official HRMS attendance station QR code.',
                400
            );
        }

        $raw = substr($trimmed, strlen($prefix));

        if (! preg_match('/^[A-Za-z0-9_-]{32,96}$/', $raw)) {
            throw new AttendanceAppException(
                'QR_FORMAT_INVALID',
                'Invalid QR code format. Scan an official HRMS attendance station QR code.',
                400
            );
        }

        return [
            'payload' => $trimmed,
            'raw' => $raw,
            'digest' => $this->digest($trimmed),
        ];
    }

    /**
     * Issue a new QR token for a locked session and update the session's current pointer.
     *
     * @return array{token: AttendanceQrToken, payload: string}
     */
    public function issueForSession(AttendanceSession $session, CarbonInterface $now): array
    {
        $payload = $this->prefix().$this->generateOpaqueSecret();
        $nextSequence = ((int) $session->sequence) + 1;

        $token = AttendanceQrToken::create([
            'session_id' => $session->id,
            'token_digest' => $this->digest($payload),
            'encrypted_display_token' => Crypt::encryptString($payload),
            'sequence' => $nextSequence,
            'state' => AttendanceQrToken::STATE_ISSUED,
            'issued_at' => $now,
            'expires_at' => $now->copy()->addSeconds($this->ttlSeconds()),
        ]);

        $session->forceFill([
            'sequence' => $nextSequence,
            'current_qr_token_id' => $token->id,
        ])->save();

        return [
            'token' => $token,
            'payload' => $payload,
        ];
    }

    public function decryptDisplayPayload(AttendanceQrToken $token): ?string
    {
        if (! is_string($token->encrypted_display_token) || $token->encrypted_display_token === '') {
            return null;
        }

        try {
            return Crypt::decryptString($token->encrypted_display_token);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Generate a 32-byte private capture grant secret and its SHA-256 lookup digest.
     *
     * @return array{grant: string, digest: string}
     */
    public function generateCaptureGrant(): array
    {
        $grant = $this->generateOpaqueSecret();

        return [
            'grant' => $grant,
            'digest' => $this->digest($grant),
        ];
    }
}
