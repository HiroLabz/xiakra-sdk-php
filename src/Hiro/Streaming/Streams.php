<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Streaming;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Request;
use HiroAi\Hiro\Config;
use HiroAi\Hiro\Constants;
use HiroAi\Hiro\Http\Middleware;
use HiroAi\Hiro\Json;
use HiroAi\Hiro\Sse\SseFrame;
use HiroAi\Hiro\Sse\SseStream;
use HiroAi\Model\ChatCompletionRequest;
use HiroAi\Model\ModelInterface;
use HiroAi\Model\WorkflowExecuteRequest;

/**
 * The streaming halves of the API's nine SSE endpoints.
 *
 * The generated method for an SSE endpoint waits for the whole (often open-ended) body; these
 * open the response with Guzzle `stream => true` and yield frames as they arrive. Each call
 * sends the request at once, so a refused stream (402, 404, 429 ...) throws the
 * {@see \HiroAi\Hiro\Errors\ApiError} subclass with `hiroCode` set before any frame. Streams go
 * through the same auth/error middleware as every call, but are one attempt: never retried and
 * never stamped with an automatic `Idempotency-Key` (a caller's key is forwarded).
 */
final class Streams
{
    public function __construct(
        private readonly ClientInterface $http,
        private readonly Config $config,
    ) {
    }

    /**
     * `POST /v1/agent/stream`: an agent run (the `/invoke` contract) as raw frames
     * (`status`, `token`, `tool`, `result`, `done` ...).
     *
     * @param ModelInterface|array<string, mixed> $request A `PlaygroundStreamRequest` or its array form.
     */
    public function agentStream(ModelInterface|array $request, ?string $idempotencyKey = null, ?StreamOptions $options = null): SseStream
    {
        return $this->open('POST', Constants::STREAM_PATH, [], $request, self::key($idempotencyKey), $options);
    }

    /**
     * `POST /v1/chat/completions` with `stream: true`, one {@see ChatCompletionChunk} per frame.
     *
     * `$agentId` is sent as `X-Hiro-Agent-Id` and is required: without it the endpoint answers as
     * the workspace's default agent instead of failing.
     *
     * @param ChatCompletionRequest|array<string, mixed> $request
     */
    public function chatCompletions(ChatCompletionRequest|array $request, string $agentId, ?string $idempotencyKey = null, ?StreamOptions $options = null): ChatCompletionStream
    {
        if (trim($agentId) === '') {
            throw new \InvalidArgumentException(
                'An agent id is required: without it this endpoint answers as the workspace\'s default agent instead of failing.'
            );
        }
        if ($request instanceof ChatCompletionRequest) {
            $request->setStream(true);
        } else {
            $request['stream'] = true;
        }
        $headers = self::key($idempotencyKey) + [Constants::AGENT_SELECTOR_HEADER => $agentId];
        return new ChatCompletionStream($this->open('POST', Constants::CHAT_COMPLETIONS_PATH, [], $request, $headers, $options));
    }

    /**
     * `POST /v1/agents/{agent_id}/workflow/stream`: runs the agent's workflow.
     *
     * @param WorkflowExecuteRequest|array<string, mixed> $request
     */
    public function workflowStream(string $agentId, WorkflowExecuteRequest|array $request, ?string $source = null, ?StreamOptions $options = null): SseStream
    {
        return $this->open('POST', '/v1/agents/' . self::segment($agentId) . '/workflow/stream', ['source' => $source], $request, [], $options);
    }

    /** `GET /v1/agents/{agent_id}/workflow/executions/{execution_id}/stream`: replays events after `$fromEventId`, then follows. */
    public function workflowExecutionStream(string $agentId, string $executionId, ?int $fromEventId = null, ?StreamOptions $options = null): SseStream
    {
        return $this->open(
            'GET',
            '/v1/agents/' . self::segment($agentId) . '/workflow/executions/' . self::segment($executionId) . '/stream',
            ['fromEventId' => $fromEventId],
            null,
            [],
            $options,
        );
    }

    /** `GET /v1/agents/{agent_id}/events/stream`: one agent's signals as raw `agent_event` frames. */
    public function agentEvents(string $agentId, ?string $lastEventId = null, ?StreamOptions $options = null): SseStream
    {
        return $this->open('GET', '/v1/agents/' . self::segment($agentId) . '/events/stream', [], null, self::resume($lastEventId), $options);
    }

    /** `GET /v1/events/stream`: every signal in the workspace as raw `agent_event` frames. */
    public function events(?string $lastEventId = null, ?StreamOptions $options = null): SseStream
    {
        return $this->open('GET', '/v1/events/stream', [], null, self::resume($lastEventId), $options);
    }

    /** `GET /v1/agents/{agent_id}/plans/{plan_id}/ledger/stream`: a plan's step transitions. */
    public function planLedger(string $agentId, string $planId, ?StreamOptions $options = null): SseStream
    {
        return $this->open('GET', '/v1/agents/' . self::segment($agentId) . '/plans/' . self::segment($planId) . '/ledger/stream', [], null, [], $options);
    }

    /** `GET /v1/dev-space/projects/{dev_project_id}/changes/stream`: a dev-space project's file changes. */
    public function devSpaceChanges(string $devProjectId, ?int $since = null, ?StreamOptions $options = null): SseStream
    {
        return $this->open('GET', '/v1/dev-space/projects/' . self::segment($devProjectId) . '/changes/stream', ['since' => $since], null, [], $options);
    }

    /** `GET /v1/fleet/presence/stream`: fleet presence on connect and on every change. */
    public function fleetPresence(?StreamOptions $options = null): SseStream
    {
        return $this->open('GET', '/v1/fleet/presence/stream', [], null, [], $options);
    }

    /**
     * The company stream as typed signals; ends on the server's `done` frame. Reconnect with the
     * last {@see HiroSignal::$seq} as `$lastEventId`. Frames that are not a signal are skipped.
     *
     * @return \Generator<int, HiroSignal>
     */
    public function streamSignals(?string $lastEventId = null, ?StreamOptions $options = null): \Generator
    {
        return self::signals($this->events($lastEventId, $options));
    }

    /**
     * One agent's stream as typed signals, as {@see streamSignals()}.
     *
     * @return \Generator<int, HiroSignal>
     */
    public function streamAgentSignals(string $agentId, ?string $lastEventId = null, ?StreamOptions $options = null): \Generator
    {
        return self::signals($this->agentEvents($agentId, $lastEventId, $options));
    }

    /** The SSE event name of a signal frame on both event streams. */
    public const SIGNAL_EVENT = 'agent_event';

    /** @return \Generator<int, HiroSignal> */
    private static function signals(SseStream $stream): \Generator
    {
        /** @var SseFrame $frame */
        foreach ($stream as $frame) {
            if ($frame->event === Constants::SSE_DONE_EVENT) {
                return;
            }
            if ($frame->event !== self::SIGNAL_EVENT && $frame->event !== Constants::SSE_DEFAULT_EVENT) {
                continue;
            }
            $signal = HiroSignal::parse($frame->data);
            if ($signal !== null) {
                yield $signal;
            }
        }
    }

    /**
     * Opens one SSE response through the client's middleware.
     *
     * @param array<string, scalar|null> $query
     * @param array<string, string> $headers
     */
    public function open(string $method, string $path, array $query, mixed $body, array $headers, ?StreamOptions $options): SseStream
    {
        $options ??= new StreamOptions();
        $query = array_filter($query, static fn ($value): bool => $value !== null);
        $uri = $this->config->baseUrl . $path . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $headers = [Constants::ACCEPT_HEADER => Constants::SSE_CONTENT_TYPE] + $options->headers + $headers;
        $payload = null;
        if ($body !== null) {
            $headers[Constants::CONTENT_TYPE_HEADER] = Constants::JSON_CONTENT_TYPE;
            $payload = Json::encode($body);
        }
        $idle = $options->idleTimeout ?? $this->config->streamIdleTimeout;
        $response = $this->http->send(new Request($method, $uri, $headers, $payload), [
            'stream' => true,
            // Whole seconds: Guzzle mis-scales a fraction here; SseStream re-arms it exactly.
            'read_timeout' => max(1.0, ceil($idle)),
            // The connect phase is bounded by the client timeout; the body by the idle timeout.
            'timeout' => 0,
            'connect_timeout' => $this->config->timeout,
            Middleware::STREAM_OPTION => true,
            Middleware::CANCELLATION_OPTION => $options->cancellation,
        ]);
        return new SseStream($response, $idle, $options->cancellation);
    }

    /** @return array<string, string> */
    private static function key(?string $idempotencyKey): array
    {
        return $idempotencyKey === null || $idempotencyKey === '' ? [] : [Constants::IDEMPOTENCY_HEADER => $idempotencyKey];
    }

    /** @return array<string, string> */
    private static function resume(?string $lastEventId): array
    {
        return $lastEventId === null ? [] : [Constants::LAST_EVENT_ID_HEADER => $lastEventId];
    }

    private static function segment(string $value): string
    {
        return rawurlencode($value);
    }
}
