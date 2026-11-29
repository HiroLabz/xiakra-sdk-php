<?php

declare(strict_types=1);

namespace HiroAi\Tests;

use HiroAi\Hiro\Errors\ApiError;
use HiroAi\Hiro\Errors\HiroErrorCodes;
use HiroAi\Hiro\Streaming\ChatCompletionChunk;
use HiroAi\Hiro\Streaming\ChatCompletionChunkHiro;
use HiroAi\Hiro\Streaming\HiroSignal;
use HiroAi\Model;
use HiroAi\Model\AgentEventOut;
use HiroAi\Model\AgentEventType;
use PHPUnit\Framework\TestCase;

/**
 * Typed signals and the chat chunk's x_hiro, with the C# SDK's `tests/SignalTests.cs` fixtures,
 * each asserting the field a consumer branches on.
 */
final class SignalTest extends TestCase
{
    private const AGENT = '22222222-2222-2222-2222-222222222222';
    private const RUN = '33333333-3333-3333-3333-333333333333';

    /** @return array<string, array{0: string, 1: string, 2: \Closure(HiroSignal): bool}> */
    public static function fixtures(): array
    {
        return [
            'run.started' => ['run.started', '{"origin":"chat","source":"openai_stream","title":"Hi"}',
                static fn (HiroSignal $s): bool => $s->dataAs(Model\RunStartedData::class)?->getSource() === 'openai_stream'],
            'run.ended' => ['run.ended', '{"outcome":"completed","citation_count":1,"citations":[{"document_id":"44444444-4444-4444-4444-444444444444","filename":"policy.pdf","page":3,"scope":"agent"}]}',
                static function (HiroSignal $s): bool {
                    $d = $s->dataAs(Model\RunEndedData::class);
                    return $d !== null && $d->getOutcome() === 'completed' && $d->getCitationCount() === 1
                        && count($d->getCitations()) === 1 && $d->getCitations()[0]->getFilename() === 'policy.pdf'
                        && $d->getCitations()[0]->getPage() === 3;
                }],
            'activity' => ['activity', '{"phase":"started","kind":"knowledge_search","title":"Searching","tool":"search_documents","call_id":"c1","step":1}',
                static function (HiroSignal $s): bool {
                    $d = $s->dataAs(Model\ActivityData::class);
                    return $d !== null && $d->getPhase() === 'started' && $d->getKind() === 'knowledge_search' && $d->getStep() === 1;
                }],
            'plan.updated' => ['plan.updated', '{"total":2,"step":1,"steps":[{"title":"Read","status":"done"},{"title":"Write","status":"pending"}]}',
                static function (HiroSignal $s): bool {
                    $d = $s->dataAs(Model\PlanUpdatedData::class);
                    return $d !== null && $d->getTotal() === 2 && $d->getSteps()[1]->getStatus() === 'pending';
                }],
            'needs_input' => ['needs_input', '{"question":"Which file?","options":["a","b"],"call_id":"c2"}',
                static function (HiroSignal $s): bool {
                    $d = $s->dataAs(Model\NeedsInputData::class);
                    return $d !== null && $d->getQuestion() === 'Which file?' && count($d->getOptions()) === 2;
                }],
            'approval.needed' => ['approval.needed', '{"approval_id":"55555555-5555-5555-5555-555555555555","tool":"send_email"}',
                static function (HiroSignal $s): bool {
                    $d = $s->dataAs(Model\ApprovalData::class);
                    return $d !== null && $d->getTool() === 'send_email' && $d->getApprovalId() === '55555555-5555-5555-5555-555555555555';
                }],
            'approval.resolved' => ['approval.resolved', '{"approval_id":"55555555-5555-5555-5555-555555555555","outcome":"approved"}',
                static fn (HiroSignal $s): bool => $s->dataAs(Model\ApprovalData::class)?->getOutcome() === 'approved'],
            'approval.expired' => ['approval.expired', '{"approval_id":"55555555-5555-5555-5555-555555555555","outcome":"expired"}',
                static fn (HiroSignal $s): bool => $s->dataAs(Model\ApprovalData::class)?->getOutcome() === 'expired'],
            'blocked' => ['blocked', '{"kind":"budget","reason":"budget","code":"budget_exceeded"}',
                static function (HiroSignal $s): bool {
                    $d = $s->dataAs(Model\BlockedData::class);
                    return $d !== null && $d->getKind() === 'budget' && $d->getReason() === 'budget'
                        && $s->getDataString('code') === HiroErrorCodes::BUDGET_EXCEEDED;
                }],
            'integration.status' => ['integration.status', '{"connector":"gmail","connection_id":"conn_1","state":"expired"}',
                static fn (HiroSignal $s): bool => $s->dataAs(Model\IntegrationStatusData::class)?->getState() === 'expired'],
            'security' => ['security', '{"kind":"prompt_injection","severity":"high"}',
                static fn (HiroSignal $s): bool => $s->dataAs(Model\SecurityData::class)?->getSeverity() === 'high'],
            'agent.lifecycle' => ['agent.lifecycle', '{"lifecycle":"published","status":"active","version":4}',
                static fn (HiroSignal $s): bool => $s->dataAs(Model\AgentLifecycleData::class)?->getVersion() === 4],
            'incident.control' => ['incident.control', '{"control":"pause_all_agents","engaged":true,"covers":"workspace"}',
                static function (HiroSignal $s): bool {
                    $d = $s->dataAs(Model\IncidentControlData::class);
                    return $d !== null && $d->getControl() === 'pause_all_agents' && $d->getEngaged() === true;
                }],
            'agent.status' => ['agent.status', '{"state":"working","queue_length":2}',
                static function (HiroSignal $s): bool {
                    $d = $s->dataAs(Model\AgentStatusData::class);
                    return $d !== null && $d->getState() === 'working' && $d->getQueueLength() === 2;
                }],
            'agent.health' => ['agent.health', '{"health":"degraded","previous":"healthy","runs":10,"errors":3,"error_rate":0.3}',
                static function (HiroSignal $s): bool {
                    $d = $s->dataAs(Model\AgentHealthData::class);
                    return $d !== null && $d->getHealth() === 'degraded' && $d->getErrors() === 3;
                }],
            'agent.config' => ['agent.config', '{"parts":["prompt","tools"]}',
                static fn (HiroSignal $s): bool => count($s->dataAs(Model\AgentConfigData::class)?->getParts() ?? []) === 2],
            'budget.warning' => ['budget.warning', '{"level":"hard","limit":"0.01"}',
                static function (HiroSignal $s): bool {
                    $d = $s->dataAs(Model\BudgetWarningData::class);
                    return $d !== null && $d->getLevel() === 'hard' && $d->getLimit() === '0.01';
                }],
            'eval.finished' => ['eval.finished', '{"status":"completed","evaluated":5,"passed":4,"failed":1,"score":0.8,"pass":true}',
                static function (HiroSignal $s): bool {
                    $d = $s->dataAs(Model\EvalFinishedData::class);
                    return $d !== null && $d->getPassed() === 4 && $d->getPass() === true;
                }],
        ];
    }

    private static function stored(int $seq, string $type, string $data): string
    {
        return '{"seq":' . $seq . ',"id":"66666666-6666-6666-6666-' . str_pad((string) $seq, 12, '0', STR_PAD_LEFT)
            . '","occurred_at":"2026-11-12T08:00:00Z","type":"' . $type . '","livemode":true,"agent_id":"' . self::AGENT
            . '","run_id":"' . self::RUN . '","root_run_id":"' . self::RUN . '","conversation_id":null,"incident_id":null,"data":' . $data . '}';
    }

    public function testEveryEnumValueHasAFixture(): void
    {
        $covered = array_keys(self::fixtures());
        foreach (AgentEventType::getAllowableEnumValues() as $type) {
            self::assertContains($type, $covered, "Fixture for {$type}");
            self::assertArrayHasKey($type, HiroSignal::KNOWN_TYPES, "Mapped: {$type}");
        }
    }

    /** @dataProvider fixtures */
    public function testStoredSignalReadsBackTyped(string $type, string $data, \Closure $check): void
    {
        $signal = HiroSignal::parse(self::stored(7, $type, $data));
        self::assertNotNull($signal);
        self::assertSame($type, $signal->type);
        self::assertSame($type, $signal->knownType);
        self::assertTrue($signal->is($type));
        self::assertNotNull($signal->data, "{$type}: typed data");
        self::assertTrue($check($signal), "{$type}: data fields");
        self::assertSame(7, $signal->seq);
        self::assertTrue($signal->livemode);
        self::assertSame(self::AGENT, $signal->agentId);
        self::assertSame(self::RUN, $signal->runId);
        self::assertSame(self::RUN, $signal->rootRunId);
        self::assertNull($signal->conversationId);
        self::assertEquals(new \DateTimeImmutable('2026-11-12T08:00:00+00:00'), $signal->occurredAt);
    }

    public function testUnknownAndIllFittingSignalsStayRaw(): void
    {
        $unknown = HiroSignal::parse(self::stored(99, 'agent.mood', '{"mood":"happy"}'));
        self::assertNotNull($unknown);
        self::assertNull($unknown->knownType);
        self::assertNull($unknown->data);
        self::assertSame('happy', $unknown->getDataString('mood'));

        $misfit = HiroSignal::parse(self::stored(100, 'agent.status', '{"queue_length":"many"}'));
        self::assertNotNull($misfit);
        self::assertTrue($misfit->is(AgentEventType::AGENT_STATUS));
        self::assertNull($misfit->data);
        self::assertSame('many', $misfit->rawData['queue_length']);

        self::assertNull(HiroSignal::parse('not json'));
        self::assertNull(HiroSignal::parse('{"no":"type"}'));
        self::assertNull(HiroSignal::parse('[1,2]'));
    }

    public function testListRouteEventConvertsToTheSameSignal(): void
    {
        $event = new AgentEventOut([
            'seq' => 5,
            'id' => '77777777-7777-7777-7777-777777777777',
            'occurred_at' => new \DateTime('2026-11-12T08:00:00Z'),
            'type' => AgentEventType::BUDGET_WARNING,
            'livemode' => true,
            'agent_id' => self::AGENT,
            'data' => ['level' => 'soft', 'limit' => '5.00'],
        ]);
        $signal = HiroSignal::fromEvent($event);
        self::assertNotNull($signal);
        self::assertSame('soft', $signal->dataAs(Model\BudgetWarningData::class)?->getLevel());
        self::assertSame(5, $signal->seq);
        self::assertSame('budget.warning', $signal->type);
        self::assertEquals(new \DateTimeImmutable('2026-11-12T08:00:00Z'), $signal->occurredAt);
    }

    public function testTypedSignalStreams(): void
    {
        $body = ": keep-alive\n\n"
            . "event: agent_event\nid: 1\ndata: " . self::stored(1, 'blocked', '{"kind":"budget","reason":"budget","code":"budget_exceeded"}') . "\n\n"
            . "event: agent_event\nid: 2\ndata: " . self::stored(2, 'budget.warning', '{"level":"hard","limit":"0.01"}') . "\n\n"
            . "event: agent_event\nid: 3\ndata: {broken\n\n"
            . "event: done\ndata: {\"reason\":\"timeout\"}\n\n"
            . "event: agent_event\nid: 4\ndata: " . self::stored(4, 'agent.status', '{"state":"idle"}') . "\n\n";
        $fake = new Fake([Fake::sse($body), Fake::sse($body)]);
        $signals = iterator_to_array($fake->client->streams()->streamAgentSignals(self::AGENT, '0'), false);
        $request = $fake->last();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/agents/' . self::AGENT . '/events/stream', $request->getUri()->getPath());
        self::assertSame('0', $request->getHeaderLine('Last-Event-ID'));
        self::assertCount(2, $signals, 'broken frame skipped, done ends it');
        self::assertTrue($signals[0]->is(AgentEventType::BLOCKED));
        self::assertSame('hard', $signals[1]->dataAs(Model\BudgetWarningData::class)?->getLevel());

        $company = iterator_to_array($fake->client->streams()->streamSignals(), false);
        self::assertSame('/v1/events/stream', $fake->last()->getUri()->getPath());
        self::assertFalse($fake->last()->hasHeader('Last-Event-ID'));
        self::assertCount(2, $company);
    }

    public function testChatStream(): void
    {
        $event = '{"id":"66666666-6666-6666-6666-666666666666","type":"run.ended","occurred_at":"2026-11-12T08:00:00+00:00","agent_id":"' . self::AGENT
            . '","run_id":"' . self::RUN . '","conversation_id":null,"data":{"outcome":"completed","citation_count":1,"citations":[{"document_id":null,"filename":"faq.md","page":null,"scope":"workspace"}]}}';
        $chunk = static fn (string $delta, ?string $finish, ?string $xHiro): string =>
            'data: {"id":"chatcmpl-abc","object":"chat.completion.chunk","created":1794470400,"model":"agent",'
            . '"choices":[{"index":0,"delta":' . $delta . ',"finish_reason":' . ($finish === null ? 'null' : '"' . $finish . '"') . '}]'
            . ($xHiro === null ? '' : ',"x_hiro":' . $xHiro) . "}\n\n";
        $body = $chunk('{"role":"assistant"}', null, null)
            . $chunk('{}', null, '{"event":' . $event . '}')
            . $chunk('{"content":"Hello"}', null, null)
            . $chunk('{"content":"Which file?"}', null, '{"status":"needs_input","interrupt":{"kind":"question","question":"Which file?","options":["a"]},"conversation_id":"77777777-7777-7777-7777-777777777777","thread_id":"None"}')
            . $chunk('{}', 'stop', null)
            . "data: [DONE]\n\n";
        $fake = new Fake([Fake::sse($body), Fake::sse("event: error\ndata: {\"error\":{\"message\":\"Tool failed\",\"type\":\"server_error\",\"param\":null,\"code\":\"plugin_execution_error\",\"request_id\":null}}\n\n")]);
        /** @var list<ChatCompletionChunk> $chunks */
        $chunks = iterator_to_array($fake->client->streams()->chatCompletions(['messages' => []], self::AGENT), false);
        self::assertCount(5, $chunks);
        self::assertSame('assistant', $chunks[0]->role());
        self::assertSame('chatcmpl-abc', $chunks[0]->id);
        self::assertSame('agent', $chunks[0]->model);
        self::assertSame('chat.completion.chunk', $chunks[0]->object);
        self::assertSame(1794470400, $chunks[0]->created);
        self::assertNull($chunks[0]->signal());
        $ended = $chunks[1]->signal();
        self::assertNotNull($ended);
        self::assertTrue($ended->is(AgentEventType::RUN_ENDED));
        self::assertNull($ended->seq);
        self::assertNull($ended->livemode);
        self::assertNull($ended->conversationId);
        self::assertSame(self::RUN, $ended->runId);
        $endedData = $ended->dataAs(Model\RunEndedData::class);
        self::assertNotNull($endedData);
        self::assertSame(1, $endedData->getCitationCount());
        self::assertSame('faq.md', $endedData->getCitations()[0]->getFilename());
        self::assertEquals(new \DateTimeImmutable('2026-11-12T08:00:00Z'), $ended->occurredAt);
        self::assertSame('Hello', $chunks[2]->content());
        self::assertNull($chunks[2]->signal());
        $pause = $chunks[3]->xHiro;
        self::assertNotNull($pause);
        self::assertSame('needs_input', $pause->status);
        self::assertSame('None', $pause->threadId);
        self::assertSame('Which file?', $pause->interrupt['question'] ?? null);
        self::assertSame('Which file?', $pause->toInterrupt()?->getQuestion());
        self::assertSame('stop', $chunks[4]->finishReason());

        $failed = [];
        foreach ($fake->client->streams()->chatCompletions(['messages' => []], self::AGENT) as $chunk) {
            $failed[] = $chunk->error;
        }
        self::assertCount(1, $failed);
        self::assertNotNull($failed[0]);
        self::assertSame('plugin_execution_error', $failed[0]->code);
        self::assertSame('server_error', $failed[0]->type);
    }

    public function testInterruptWithoutRequiredFieldIsNull(): void
    {
        $hiro = new ChatCompletionChunkHiro(null, null, null, ['kind' => 'approval', 'tool' => 'send_email'], null, null);
        self::assertNull($hiro->toInterrupt());
    }

    public function testChatRequiresAnAgentId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Fake())->client->streams()->chatCompletions(['messages' => []], ' ');
    }

    public function testRefusalsCarryTheHiroCodeBufferedAndStreamed(): void
    {
        foreach ([[402, HiroErrorCodes::BUDGET_EXCEEDED], [429, HiroErrorCodes::RATE_LIMIT_EXCEEDED], [409, HiroErrorCodes::AGENTS_PAUSED]] as [$status, $code]) {
            $refusal = Fake::json($status, ['error' => ['message' => 'Refused', 'type' => 'invalid_request_error', 'param' => null, 'code' => $code, 'request_id' => 'req_1']]);
            $fake = new Fake(array_fill(0, 8, $refusal));
            try {
                iterator_to_array($fake->client->streams()->chatCompletions(['messages' => []], self::AGENT));
                self::fail('Expected a refused streamed chat');
            } catch (ApiError $e) {
                self::assertSame($status, $e->getCode());
                self::assertSame($code, $e->hiroCode);
                self::assertTrue($e->hasHiroCode($code));
                self::assertSame('Refused', $e->getMessage());
            }
            try {
                $fake->client->api(\HiroAi\Api\AgentsApi::class)->listAgentsV1AgentsGet();
                self::fail('Expected a refused buffered call');
            } catch (ApiError $e) {
                self::assertSame($status, $e->status);
                self::assertSame($code, $e->hiroCode);
            }
        }
    }
}
