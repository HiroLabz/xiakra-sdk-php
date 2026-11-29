<?php

declare(strict_types=1);

namespace HiroAi\Tests;

use HiroAi\Api\AgentsApi;
use HiroAi\Api\OpenaiCompatibleApi;
use HiroAi\Hiro\Errors\AgentIdError;
use HiroAi\Hiro\Errors\IsolationError;
use HiroAi\Hiro\Errors\NotFoundError;
use HiroAi\Hiro\Errors\StreamNotStartedError;
use HiroAi\Hiro\Streaming\HiroCompletionSignals;
use HiroAi\Model;
use HiroAi\Model\AgentEventType;
use HiroAi\Model\AgentStatus;
use HiroAi\Model\AgentUpdate;
use HiroAi\Model\ChatCompletionRequest;
use HiroAi\Model\ChatMessage;
use HiroAi\ObjectSerializer;
use PHPUnit\Framework\TestCase;

/** The C# SDK's `ContractTests.cs`: typed chat answer with signals, PATCH omit-unset; plus the agent facade and raw. */
final class ContractTest extends TestCase
{
    private const AGENT = '22222222-2222-2222-2222-222222222222';

    private const AGENT_OUT = '{"id":"22222222-2222-2222-2222-222222222222","slug":"example","name":"Example","description":null,
        "status":"paused","system_prompt":"Kept","memory_enabled":false,"avatar":{"kind":"preset"},
        "approval_required_tools":[],"created_at":"2026-09-24T00:00:00Z","updated_at":"2026-09-24T00:00:00Z"}';

    public function testBufferedChatAnswerIsTypedWithSignals(): void
    {
        $fake = new Fake([Fake::json(200, '{"id":"chatcmpl-1","object":"chat.completion","created":1763000000,"model":"agent",
             "choices":[{"index":0,"message":{"role":"assistant","content":"Done."},"finish_reason":"stop"}],
             "usage":{"prompt_tokens":3,"completion_tokens":2,"total_tokens":5},
             "x_hiro":{"status":"completed","conversation_id":"66666666-6666-6666-6666-666666666666","cache":"exact",
               "events":[{"id":"77777777-7777-7777-7777-777777777777","type":"blocked","occurred_at":"2026-11-24T08:00:00Z",
                 "agent_id":"22222222-2222-2222-2222-222222222222","data":{"kind":"tool","reason":"tool_not_enabled","what":"send_email"}},
                {"type":"run.ended","data":{"outcome":"finished"}},{"no":"type"}]}}')]);
        $answer = $fake->client->api(OpenaiCompatibleApi::class)->chatCompletionsV1ChatCompletionsPost(
            new ChatCompletionRequest(['messages' => [new ChatMessage(['role' => 'user', 'content' => 'hi'])]])
        );
        self::assertInstanceOf(Model\ChatCompletionResponse::class, $answer);
        self::assertSame('Done.', $answer->getChoices()[0]->getMessage()->getContent());
        self::assertSame(5, $answer->getUsage()->getTotalTokens());
        $x = $answer->getXHiro();
        self::assertNotNull($x);
        self::assertSame('completed', $x->getStatus());
        self::assertSame('66666666-6666-6666-6666-666666666666', $x->getConversationId());
        self::assertSame('exact', $x->getCache());
        self::assertCount(3, $x->getEvents());
        $signals = HiroCompletionSignals::of($answer);
        self::assertCount(2, $signals);
        self::assertTrue($signals[0]->is(AgentEventType::BLOCKED));
        self::assertSame('tool_not_enabled', $signals[0]->dataAs(Model\BlockedData::class)?->getReason());
        self::assertSame(self::AGENT, $signals[0]->agentId);
        self::assertNotNull($signals[0]->occurredAt);
        self::assertTrue($signals[1]->is(AgentEventType::RUN_ENDED));
        self::assertSame('POST', $fake->last()->getMethod());
        self::assertSame('/v1/chat/completions', $fake->last()->getUri()->getPath());
    }

    public function testPatchSendsOnlyWhatWasSet(): void
    {
        $fake = new Fake([Fake::json(200, self::AGENT_OUT)]);
        $update = new AgentUpdate(['status' => AgentStatus::PAUSED]);
        $paused = $fake->client->api(AgentsApi::class)->updateAgentV1AgentsAgentIdPatch(self::AGENT, $update);
        self::assertSame('{"status":"paused"}', (string) $fake->last()->getBody());
        self::assertSame('PATCH', $fake->last()->getMethod());
        self::assertSame('Kept', $paused->getSystemPrompt());

        $cleared = new AgentUpdate(['name' => 'Renamed', 'rate_limit_rpm' => 0, 'memory_enabled' => false]);
        self::assertSame(['name' => 'Renamed', 'memory_enabled' => false, 'rate_limit_rpm' => 0], (array) ObjectSerializer::sanitizeForSerialization($cleared), 'explicit 0 and false are sent');
        $nulled = (new AgentUpdate())->setDescription(null);
        self::assertSame('{"description":null}', json_encode($nulled), 'an explicit null clears, and jsonSerialize agrees');
        self::assertSame('{}', json_encode(ObjectSerializer::sanitizeForSerialization(new AgentUpdate())));
    }

    public function testAgentFacadeRunAskResume(): void
    {
        $fake = new Fake([
            Fake::json(200, ['status' => 'completed', 'output' => ['answer' => 42]]),
            Fake::json(200, ['status' => 'needs_input', 'output' => null]),
            Fake::json(200, ['status' => 'completed']),
        ]);
        $agent = $fake->client->agent(self::AGENT);
        $result = $agent->run('hi', ['user' => 'u1', 'conversation' => 'c1', 'tools' => ['search'], 'schema' => 'default', 'idempotencyKey' => 'k1']);
        self::assertSame('completed', $result['status']);
        $request = $fake->last();
        self::assertSame('/v1/agent/invoke', $request->getUri()->getPath());
        self::assertSame(self::AGENT, $request->getHeaderLine('X-Hiro-Agent-Id'));
        self::assertSame('k1', $request->getHeaderLine('Idempotency-Key'));
        self::assertSame([
            'agent_id' => self::AGENT, 'product' => 'hiro-console', 'message' => 'hi',
            'principal' => ['kind' => 'user', 'id' => 'u1'], 'conversation_id' => 'c1',
            'output_schema' => 'default', 'capabilities' => ['search'],
        ], json_decode((string) $request->getBody(), true));

        self::assertNull($agent->ask('again'));
        self::assertNotSame('', $fake->last()->getHeaderLine('Idempotency-Key'), 'run gets an automatic key');

        $agent->resume('c1', 't1', ['choice' => 'a']);
        self::assertSame('/v1/agent/resume', $fake->last()->getUri()->getPath());
        $body = json_decode((string) $fake->last()->getBody(), true);
        self::assertSame(['agent_id' => self::AGENT, 'product' => 'hiro-console', 'conversation_id' => 'c1', 'thread_id' => 't1', 'resume_payload' => ['choice' => 'a']], $body);
    }

    public function testAgentStreamTracksRunIdResultAndStops(): void
    {
        $body = "event: status\ndata: {\"status\":\"running\",\"run_id\":\"run_1\",\"conversation_id\":null,\"thread_id\":null,\"principal_id\":null}\n\n"
            . "event: token\ndata: {\"text\":\"Hel\"}\n\n"
            . "event: result\ndata: {\"status\":\"stopped\",\"message\":\"Hel\"}\n\n"
            . "event: done\ndata: {}\n\n";
        $fake = new Fake([Fake::sse($body), Fake::json(202, ['stopped' => true]), Fake::json(404, ['error' => ['code' => 'not_found', 'message' => 'Run is not running.']])]);
        $stream = $fake->client->agent(self::AGENT)->stream('hi', ['idempotencyKey' => 'sk']);
        self::assertSame('/v1/agent/stream', $fake->last()->getUri()->getPath());
        self::assertSame('sk', $fake->last()->getHeaderLine('Idempotency-Key'));
        self::assertSame(self::AGENT, $fake->last()->getHeaderLine('X-Hiro-Agent-Id'));
        try {
            $stream->stop();
            self::fail('Expected StreamNotStartedError');
        } catch (StreamNotStartedError $e) {
            self::assertSame(422, $e->status);
        }
        $events = [];
        foreach ($stream as $frame) {
            $events[] = $frame->event;
            if ($frame->event === 'status') {
                self::assertSame('run_1', $stream->runId());
                self::assertSame(['stopped' => true], $stream->stop());
                self::assertSame('/v1/agent/stream/run_1/stop', $fake->last()->getUri()->getPath());
            }
        }
        self::assertSame(['status', 'token', 'result', 'done'], $events);
        self::assertSame('stopped', $stream->result()['status'] ?? null);
        $this->expectException(NotFoundError::class);
        $fake->client->agent(self::AGENT)->stopStream('run_1');
    }

    public function testAgentGuards(): void
    {
        try {
            (new Fake())->client->agent('my-agent-slug');
            self::fail('Expected AgentIdError');
        } catch (AgentIdError $e) {
            self::assertStringContainsString('not an agent id', $e->getMessage());
        }
        $fake = new Fake();
        $this->expectException(IsolationError::class);
        try {
            $fake->client->isolatedAgent(self::AGENT)->run('hi');
        } finally {
            self::assertCount(0, $fake->history, 'refused before any request');
        }
    }

    public function testRawEscapeHatch(): void
    {
        $fake = new Fake([Fake::json(200, ['a' => 1]), Fake::json(200, ['b' => 2]), Fake::json(200, []), Fake::json(200, []), new \GuzzleHttp\Psr7\Response(204)]);
        $raw = $fake->client->raw();
        self::assertSame(['a' => 1], $raw->get('/v1/whatever?x=1'));
        self::assertSame('x=1', $fake->history[0]['request']->getUri()->getQuery());
        self::assertSame(['b' => 2], $raw->post('/v1/whatever', ['k' => 'v']));
        $raw->patch('/v1/whatever', ['k' => 0]);
        $raw->put('/v1/whatever', []);
        self::assertNull($raw->delete('/v1/whatever'));
        self::assertSame(['GET', 'POST', 'PATCH', 'PUT', 'DELETE'], array_map(static fn (array $e): string => $e['request']->getMethod(), $fake->history));
        self::assertSame('{"k":"v"}', (string) $fake->history[1]['request']->getBody());
        self::assertSame('{"k":0}', (string) $fake->history[2]['request']->getBody());
        self::assertSame('{}', (string) $fake->history[3]['request']->getBody());
        foreach ($fake->history as $entry) {
            self::assertSame('Bearer ' . Fake::KEY, $entry['request']->getHeaderLine('Authorization'));
        }
    }
}
