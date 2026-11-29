<?php

declare(strict_types=1);

namespace HiroAi\Tests;

use GuzzleHttp\Psr7\Response;
use HiroAi\Hiro\Cancellation;
use HiroAi\Hiro\Errors\AbortError;
use HiroAi\Hiro\Errors\HiroErrorCodes;
use HiroAi\Hiro\Errors\PaymentRequiredError;
use HiroAi\Hiro\Errors\RateLimitError;
use HiroAi\Hiro\Errors\TimeoutError;
use HiroAi\Hiro\Sse\SseFrame;
use HiroAi\Hiro\Sse\SseParser;
use HiroAi\Hiro\Sse\SseStream;
use HiroAi\Hiro\Streaming\StreamOptions;
use PHPUnit\Framework\TestCase;

final class SseTest extends TestCase
{
    /** @return list<array{0: string, 1: string}> */
    private static function pairs(SseStream $stream): array
    {
        $out = [];
        foreach ($stream as $frame) {
            $out[] = $frame->pair();
        }
        return $out;
    }

    private static function stream(ChunkStream $body, float $idle = 5.0, ?Cancellation $cancel = null): SseStream
    {
        return new SseStream(new Response(200, [], $body), $idle, $cancel);
    }

    public function testMultiLineDataCommentsAndIds(): void
    {
        $parser = new SseParser();
        $frames = $parser->feed(": keep-alive\n\nevent: token\nid: 7\ndata: line one\ndata: line two\ndata:no-space\nretry: 10\nunknown: x\n\n");
        self::assertCount(1, $frames);
        self::assertSame('token', $frames[0]->event);
        self::assertSame("line one\nline two\nno-space", $frames[0]->data);
        self::assertSame('7', $frames[0]->id);
        $frames = $parser->feed("data: {\"a\":1}\n\n");
        self::assertSame('message', $frames[0]->event, 'unnamed event');
        self::assertSame(['a' => 1], $frames[0]->json());
        self::assertSame('7', $frames[0]->id, 'last event id persists');
    }

    public function testCrlfAndLoneCrAreLineEndings(): void
    {
        $parser = new SseParser();
        $frames = $parser->feed("event: a\r\ndata: 1\r\n\r\nevent: b\rdata: 2\r\r");
        // The trailing CR is held back until the next chunk says whether an LF follows.
        $frames = array_merge($frames, $parser->feed('x'), $parser->flush());
        self::assertSame([['a', '1'], ['b', '2']], array_map(static fn (SseFrame $f): array => $f->pair(), $frames));
    }

    public function testPartialChunksSplitMidLineAndMidCrlf(): void
    {
        $wire = "event: status\r\ndata: {\"run_id\":\"r1\",\"text\":\"h\u{e9}llo\"}\r\n\r\nevent: token\r\ndata: tok\r\n\r\n";
        foreach ([1, 2, 3, 5, 7, 13] as $size) {
            $parser = new SseParser();
            $frames = [];
            foreach (str_split($wire, $size) as $chunk) {
                array_push($frames, ...$parser->feed($chunk));
            }
            array_push($frames, ...$parser->flush());
            self::assertSame(
                [['status', "{\"run_id\":\"r1\",\"text\":\"h\u{e9}llo\"}"], ['token', 'tok']],
                array_map(static fn (SseFrame $f): array => $f->pair(), $frames),
                "chunk size {$size}",
            );
        }
    }

    public function testFramesArriveIncrementallyNotBuffered(): void
    {
        $body = new ChunkStream(["event: a\ndata: 1\n", "\n", "event: b\ndata: 2\n\n", "event: c\ndata: 3\n\n"]);
        $stream = self::stream($body);
        foreach ($stream as $frame) {
            self::assertSame('a', $frame->event);
            self::assertSame(2, $body->reads, 'the first frame is yielded after two reads, before the rest of the body');
            break;
        }
        self::assertTrue($body->closed, 'breaking out closes the connection');
    }

    public function testDoneEndsTheStream(): void
    {
        $body = new ChunkStream(["event: token\ndata: x\n\nevent: done\ndata: {}\n\nevent: token\ndata: after\n\n"]);
        self::assertSame([['token', 'x'], ['done', '{}']], self::pairs(self::stream($body)));
        self::assertTrue($body->closed);
    }

    public function testEofWithoutDoneEndsCleanlyAndFlushes(): void
    {
        $body = new ChunkStream(["event: a\ndata: 1\n\n", "event: b\ndata: 2"]);
        self::assertSame([['a', '1'], ['b', '2']], self::pairs(self::stream($body)));
    }

    public function testIdleTimeoutIsTheGapNotTheTotal(): void
    {
        // Frames keep arriving with empty reads between them: no timeout however long it runs.
        $chunks = [];
        for ($i = 0; $i < 5; $i++) {
            $chunks[] = "data: {$i}\n\n";
            $chunks[] = '';
        }
        self::assertCount(5, self::pairs(self::stream(new ChunkStream($chunks), 0.5)));

        // Then silence: the stream times out once the gap passes the idle limit.
        $stream = self::stream(new ChunkStream(["data: 1\n\n"], stallAtEnd: true), 0.05);
        $seen = 0;
        $started = microtime(true);
        try {
            foreach ($stream as $frame) {
                $seen++;
            }
            self::fail('Expected an idle timeout');
        } catch (TimeoutError $error) {
            self::assertSame(1, $seen);
            self::assertSame('timeout', $error->hiroCode);
            self::assertStringContainsString('idle', $error->getMessage());
            self::assertLessThan(2.0, microtime(true) - $started);
        }
    }

    public function testCancellationTokenAndCancel(): void
    {
        $token = new Cancellation();
        $stream = self::stream(new ChunkStream(["data: 1\n\n", "data: 2\n\n", "data: 3\n\n"]), 5.0, $token);
        $seen = 0;
        try {
            foreach ($stream as $frame) {
                $seen++;
                $token->cancel();
            }
            self::fail('Expected cancellation');
        } catch (AbortError $error) {
            self::assertSame(1, $seen);
            self::assertSame('request_cancelled', $error->hiroCode);
        }
        self::assertTrue($stream->isClosed());

        $stream = self::stream(new ChunkStream(["data: 1\n\n", "data: 2\n\n"]));
        $seen = 0;
        foreach ($stream as $frame) {
            $seen++;
            $stream->cancel();
        }
        self::assertSame(1, $seen, 'cancel() ends iteration quietly');
    }

    public function testRefusedStreamRaisesApiErrorWithCode(): void
    {
        $refusals = [
            [402, HiroErrorCodes::BUDGET_EXCEEDED, PaymentRequiredError::class],
            [429, HiroErrorCodes::RATE_LIMIT_EXCEEDED, RateLimitError::class],
        ];
        foreach ($refusals as [$status, $code, $class]) {
            $fake = new Fake([Fake::json($status, ['error' => ['code' => $code, 'message' => 'Refused']], ['x-request-id' => 'req_9', 'Retry-After' => '3'])]);
            try {
                $fake->client->streams()->fleetPresence();
                self::fail('Expected a refused stream');
            } catch (\HiroAi\Hiro\Errors\ApiError $error) {
                self::assertInstanceOf($class, $error);
                self::assertSame($status, $error->status);
                self::assertSame($code, $error->hiroCode);
                self::assertSame('Refused', $error->getMessage());
                self::assertSame('req_9', $error->requestId);
            }
            self::assertCount(1, $fake->history, 'a stream is never retried');
        }
    }

    public function testAllNineStreamingEndpoints(): void
    {
        $body = "event: x\ndata: {}\n\n";
        $fake = new Fake(array_map(static fn (): Response => Fake::sse($body), range(1, 9)));
        $s = $fake->client->streams();
        $agent = '22222222-2222-2222-2222-222222222222';
        $calls = [
            ['POST', '/v1/agent/stream', static fn () => $s->agentStream(['message' => 'hi'], 'caller-key')],
            ['POST', '/v1/chat/completions', static fn () => $s->chatCompletions(['messages' => []], $agent)->frames()],
            ['POST', "/v1/agents/{$agent}/workflow/stream", static fn () => $s->workflowStream($agent, [], 'api')],
            ['GET', "/v1/agents/{$agent}/workflow/executions/e1/stream", static fn () => $s->workflowExecutionStream($agent, 'e1', 3)],
            ['GET', "/v1/agents/{$agent}/events/stream", static fn () => $s->agentEvents($agent, '7')],
            ['GET', '/v1/events/stream', static fn () => $s->events()],
            ['GET', "/v1/agents/{$agent}/plans/p1/ledger/stream", static fn () => $s->planLedger($agent, 'p1')],
            ['GET', '/v1/dev-space/projects/d1/changes/stream', static fn () => $s->devSpaceChanges('d1', 5)],
            ['GET', '/v1/fleet/presence/stream', static fn () => $s->fleetPresence()],
        ];
        foreach ($calls as $i => [$method, $path, $open]) {
            $stream = $open();
            self::assertSame([['x', '{}']], self::pairs($stream), $path);
            $request = $fake->history[$i]['request'];
            self::assertSame($method, $request->getMethod());
            self::assertSame($path, $request->getUri()->getPath());
            self::assertSame('text/event-stream', $request->getHeaderLine('Accept'));
            self::assertSame('Bearer ' . Fake::KEY, $request->getHeaderLine('Authorization'));
            self::assertTrue($fake->history[$i]['options']['stream']);
        }
        self::assertSame('caller-key', $fake->history[0]['request']->getHeaderLine('Idempotency-Key'), 'caller key forwarded');
        self::assertSame('', $fake->history[5]['request']->getHeaderLine('Idempotency-Key'), 'no automatic key on a stream');
        self::assertStringContainsString('"stream":true', (string) $fake->history[1]['request']->getBody());
        self::assertSame($agent, $fake->history[1]['request']->getHeaderLine('X-Hiro-Agent-Id'));
        self::assertSame('source=api', $fake->history[2]['request']->getUri()->getQuery());
        self::assertSame('fromEventId=3', $fake->history[3]['request']->getUri()->getQuery());
        self::assertSame('7', $fake->history[4]['request']->getHeaderLine('Last-Event-ID'));
        self::assertSame('since=5', $fake->history[7]['request']->getUri()->getQuery());
    }

    public function testStreamOptionsIdleTimeoutReachesTheStream(): void
    {
        $fake = new Fake([new Response(200, [], new ChunkStream(["data: 1\n\n"], stallAtEnd: true))]);
        $this->expectException(TimeoutError::class);
        foreach ($fake->client->streams()->events(null, new StreamOptions(idleTimeout: 0.05)) as $frame) {
            self::assertSame('1', $frame->data);
        }
    }
}
