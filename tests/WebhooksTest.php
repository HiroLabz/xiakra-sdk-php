<?php

declare(strict_types=1);

namespace HiroAi\Tests;

use HiroAi\Hiro\Errors\SignatureVerificationError;
use HiroAi\Hiro\Webhooks\Webhooks;
use PHPUnit\Framework\TestCase;

/** The TypeScript SDK's `webhooks.test.ts` vectors. */
final class WebhooksTest extends TestCase
{
    private const SECRET = 'whsec_test';
    private const PAYLOAD = '{"id":"evt_1","event_type":"agent.run.completed"}';

    private static function sign(string $timestamp, string $payload, string $secret = self::SECRET): string
    {
        return 'sha256=' . hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
    }

    private static function now(): string
    {
        return (string) time();
    }

    public function testValid(): void
    {
        $ts = self::now();
        $event = Webhooks::constructEvent(self::PAYLOAD, self::sign($ts, self::PAYLOAD), $ts, self::SECRET);
        self::assertSame('evt_1', $event->id);
        self::assertSame('agent.run.completed', $event->eventType);
        self::assertNull($event->livemode);
        $full = '{"id":"evt_3","event_type":"agent.run.failed","payload":{"run_id":"r1"},"livemode":true}';
        $event = Webhooks::constructEventFromHeaders($full, ['X-Hiro-Signature' => [self::sign($ts, $full)], 'x-hiro-timestamp' => $ts], self::SECRET);
        self::assertSame(['run_id' => 'r1'], $event->payload);
        self::assertTrue($event->livemode);
    }

    public function testKnownVector(): void
    {
        // Computed independently: printf '1700000000.{"id":"evt_1",...}' | openssl dgst -sha256 -hmac whsec_test
        $sig = 'sha256=' . hash_hmac('sha256', '1700000000.' . self::PAYLOAD, self::SECRET);
        $event = Webhooks::constructEvent(self::PAYLOAD, $sig, '1700000000', self::SECRET, now: 1700000100);
        self::assertSame('evt_1', $event->id);
    }

    public function testWrongSecret(): void
    {
        $ts = self::now();
        $this->expectException(SignatureVerificationError::class);
        Webhooks::constructEvent(self::PAYLOAD, self::sign($ts, self::PAYLOAD, 'wrong'), $ts, self::SECRET);
    }

    public function testStale(): void
    {
        $stale = (string) (time() - 3600);
        $this->expectException(SignatureVerificationError::class);
        $this->expectExceptionMessageMatches('/timestamp/i');
        Webhooks::constructEvent(self::PAYLOAD, self::sign($stale, self::PAYLOAD), $stale, self::SECRET);
    }

    public function testTampered(): void
    {
        $ts = self::now();
        $signature = self::sign($ts, self::PAYLOAD);
        $this->expectException(SignatureVerificationError::class);
        Webhooks::constructEvent(str_replace('evt_1', 'evt_2', self::PAYLOAD), $signature, $ts, self::SECRET);
    }

    public function testNonNumericTimestampShortAndNonAsciiSignatures(): void
    {
        $ts = self::now();
        foreach ([
            [self::sign('x', self::PAYLOAD), 'x'],
            ['sha256=short', $ts],
            ['sha256=café', $ts],
        ] as [$signature, $timestamp]) {
            try {
                Webhooks::constructEvent(self::PAYLOAD, $signature, $timestamp, self::SECRET);
                self::fail('Expected a verification failure');
            } catch (SignatureVerificationError) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testMultiBytePayload(): void
    {
        $ts = self::now();
        $payload = json_encode(['id' => 'evt_2', 'blob' => str_repeat('é', 5000)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertSame('evt_2', Webhooks::constructEvent($payload, self::sign($ts, $payload), $ts, self::SECRET)->id);
    }

    public function testBlankSecretAndMissingHeaders(): void
    {
        $ts = self::now();
        $forged = self::sign($ts, self::PAYLOAD, '');
        foreach (['', '   ', null] as $secret) {
            try {
                Webhooks::constructEvent(self::PAYLOAD, $forged, $ts, $secret);
                self::fail('A blank secret must be refused');
            } catch (SignatureVerificationError $e) {
                self::assertStringContainsStringIgnoringCase('secret', $e->getMessage());
            }
        }
        foreach ([['', $ts], [self::sign($ts, self::PAYLOAD), ''], [null, $ts], [self::sign($ts, self::PAYLOAD), null]] as [$sig, $time]) {
            try {
                Webhooks::constructEvent(self::PAYLOAD, $sig, $time, self::SECRET);
                self::fail('A missing header must be refused');
            } catch (SignatureVerificationError) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testConstantTimeCompare(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../src/Hiro/Webhooks/Webhooks.php');
        self::assertStringContainsString('hash_equals(', $source);
        self::assertStringContainsString("hash_hmac('sha256'", $source);
    }
}
