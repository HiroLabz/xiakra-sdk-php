<?php

declare(strict_types=1);

namespace HiroAi\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use HiroAi\Api\AgentApi;
use HiroAi\Hiro\Errors\ApiError;
use HiroAi\Hiro\Errors\RateLimitError;
use HiroAi\Model\InvokeRequest;
use PHPUnit\Framework\TestCase;

final class RetryTest extends TestCase
{
    private const AGENT = '22222222-2222-2222-2222-222222222222';

    public function testIdempotentWriteRetriedOn503WithTheSameKey(): void
    {
        $fake = new Fake([Fake::json(503, ['error' => ['code' => 'unavailable', 'message' => 'Busy']]), Fake::json(503, []), Fake::json(200, ['status' => 'completed'])]);
        $result = $fake->client->raw()->post('/v1/agent/invoke', ['message' => 'hi']);
        self::assertSame(['status' => 'completed'], $result);
        self::assertCount(3, $fake->history);
        $keys = array_map(static fn (array $entry): string => $entry['request']->getHeaderLine('Idempotency-Key'), $fake->history);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $keys[0]);
        self::assertSame([$keys[0], $keys[0], $keys[0]], $keys, 'one key per call, not per attempt');
        self::assertSame([250, 500], $fake->sleeps, 'exponential backoff from 250ms');
        foreach ($fake->history as $entry) {
            self::assertSame('{"message":"hi"}', (string) $entry['request']->getBody(), 'the body is resent whole');
        }
    }

    public function testEveryIdempotentRouteGetsAKeyAndCallerKeyWins(): void
    {
        $fake = new Fake(array_fill(0, 6, Fake::json(200, [])));
        $raw = $fake->client->raw();
        $raw->post('/v1/agent/resume', []);
        $raw->post('/v1/documents/extract', []);
        $raw->post('/v1/agents/' . self::AGENT . '/workflow/execute', []);
        $raw->post('/v1/agent/invoke', ['message' => 'x'], ['headers' => ['Idempotency-Key' => 'mine']]);
        $raw->post('/v1/agent/invoke', ['message' => 'x', 'store' => false]);
        $raw->post('/v1/agents', ['name' => 'x']);
        $keys = array_map(static fn (array $e): string => $e['request']->getHeaderLine('Idempotency-Key'), $fake->history);
        self::assertNotSame('', $keys[0]);
        self::assertNotSame('', $keys[1]);
        self::assertNotSame('', $keys[2]);
        self::assertSame('mine', $keys[3]);
        self::assertSame('', $keys[4], 'store:false gets no automatic key');
        self::assertSame('', $keys[5], 'a plain write gets no key');
        self::assertCount(3, array_unique(array_slice($keys, 0, 3)));
    }

    public function testGeneratedInvokeIsStampedAndRetried(): void
    {
        $fake = new Fake([Fake::json(502, []), Fake::json(200, ['status' => 'completed', 'conversation_id' => null, 'thread_id' => null, 'output' => null, 'message' => 'ok'])]);
        try {
            $fake->client->api(AgentApi::class)->invokeV1AgentInvokePost(new InvokeRequest(['message' => 'hi']));
        } catch (\Throwable) {
            // The fixture need not decode into the response model; the transport is what is checked.
        }
        self::assertCount(2, $fake->history);
        self::assertSame(
            $fake->history[0]['request']->getHeaderLine('Idempotency-Key'),
            $fake->history[1]['request']->getHeaderLine('Idempotency-Key'),
        );
        self::assertNotSame('', $fake->history[0]['request']->getHeaderLine('Idempotency-Key'));
    }

    public function testNonIdempotentPostIsNotRetried(): void
    {
        $fake = new Fake([Fake::json(503, ['error' => ['code' => 'unavailable', 'message' => 'Busy']]), Fake::json(200, [])]);
        try {
            $fake->client->raw()->post('/v1/agents', ['name' => 'x']);
            self::fail('Expected the 503');
        } catch (ApiError $e) {
            self::assertSame(503, $e->status);
        }
        self::assertCount(1, $fake->history);
        self::assertSame([], $fake->sleeps);

        $store = new Fake([Fake::json(503, []), Fake::json(200, [])]);
        try {
            $store->client->raw()->post('/v1/agent/invoke', ['message' => 'x', 'store' => false]);
            self::fail('Expected the 503');
        } catch (ApiError) {
        }
        self::assertCount(1, $store->history, 'store:false has no key, so it is not replayed');
    }

    public function testRetryAfterHonouredAndCapped(): void
    {
        $fake = new Fake([
            Fake::json(429, [], ['Retry-After' => '2']),
            Fake::json(429, [], ['Retry-After' => '3600']),
            Fake::json(500, []),
            Fake::json(200, ['ok' => true]),
        ]);
        self::assertSame(['ok' => true], $fake->client->raw()->get('/v1/agents'));
        self::assertSame([2000, 20000, 1000], $fake->sleeps);
    }

    public function testBudgetIsThreeRetries(): void
    {
        $fake = new Fake(array_fill(0, 5, Fake::json(429, ['error' => ['code' => 'rate_limit_exceeded', 'message' => 'Slow']])));
        try {
            $fake->client->raw()->get('/v1/agents');
            self::fail('Expected RateLimitError');
        } catch (RateLimitError $e) {
            self::assertSame('rate_limit_exceeded', $e->hiroCode);
        }
        self::assertCount(4, $fake->history);
    }

    public function testConnectionResetRetriedForReadsOnly(): void
    {
        $request = new Request('GET', Fake::BASE . '/v1/agents');
        $fake = new Fake([new ConnectException('Connection reset by peer', $request), Fake::json(200, ['ok' => 1])]);
        self::assertSame(['ok' => 1], $fake->client->raw()->get('/v1/agents'));
        self::assertCount(2, $fake->history);

        $write = new Fake([new ConnectException('Connection reset by peer', $request), Fake::json(200, [])]);
        $this->expectException(ApiError::class);
        try {
            $write->client->raw()->post('/v1/agents', []);
        } finally {
            self::assertCount(1, $write->history);
        }
    }

    public function testStreamIsNeverRetried(): void
    {
        $fake = new Fake([Fake::json(503, ['error' => ['code' => 'unavailable', 'message' => 'Busy']]), Fake::sse("data: 1\n\n")]);
        try {
            $fake->client->streams()->agentStream(['message' => 'hi'], 'caller-key');
            self::fail('Expected the 503');
        } catch (ApiError $e) {
            self::assertSame(503, $e->status);
        }
        self::assertCount(1, $fake->history);
        self::assertSame([], $fake->sleeps);
        $fake = new Fake([Fake::json(503, []), Fake::sse("data: 1\n\n")]);
        try {
            $fake->client->streams()->events();
        } catch (ApiError) {
        }
        self::assertCount(1, $fake->history, 'not even a GET stream');
    }
}
