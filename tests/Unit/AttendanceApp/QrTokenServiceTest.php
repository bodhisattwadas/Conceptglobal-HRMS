<?php

namespace Tests\Unit\AttendanceApp;

use App\Exceptions\AttendanceAppException;
use App\Services\AttendanceApp\QrTokenService;
use Tests\TestCase;

class QrTokenServiceTest extends TestCase
{
    public function test_parses_valid_versioned_opaque_payload_and_produces_consistent_digest(): void
    {
        $service = app(QrTokenService::class);
        $secret = $service->generateOpaqueSecret();
        $payload = 'hrms-att:v1:'.$secret;

        $parsed = $service->parseAndDigest($payload);

        $this->assertSame($payload, $parsed['payload']);
        $this->assertSame($secret, $parsed['raw']);
        $this->assertSame(hash('sha256', $payload), $parsed['digest']);
        $this->assertSame(64, strlen($parsed['digest']));
    }

    public function test_rejects_urls_malformed_and_oversized_qr_payloads(): void
    {
        $service = app(QrTokenService::class);

        $invalidPayloads = [
            '',
            'https://evil.example.com/phish',
            'hrms-att:v1:short',
            'hrms-att:v2:'.str_repeat('a', 43),
            'hrms-att:v1:'.str_repeat('a', 140),
            'hrms-att:v1:'.str_repeat('a', 40).' space',
            'hrms-att:v1:'.str_repeat('a', 40).'?!',
        ];

        foreach ($invalidPayloads as $bad) {
            try {
                $service->parseAndDigest($bad);
                $this->fail("Expected QR_FORMAT_INVALID for payload: {$bad}");
            } catch (AttendanceAppException $e) {
                $this->assertSame('QR_FORMAT_INVALID', $e->errorCode);
                $this->assertSame(400, $e->status);
            }
        }
    }
}
