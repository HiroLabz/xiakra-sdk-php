<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Agent;

use HiroAi\Hiro\Config;
use HiroAi\Hiro\Constants;
use HiroAi\Hiro\Errors\IsolationError;
use HiroAi\Hiro\Raw;
use HiroAi\Hiro\Streaming\StreamOptions;
use HiroAi\Hiro\Streaming\Streams;

/**
 * One agent's run surface, bound to its id (TypeScript `agent.ts`, core subset).
 *
 * Every request names the agent twice: `agent_id` in the run body and the `X-Hiro-Agent-Id`
 * header on every call the handle makes. Run options (all optional), mirroring TypeScript:
 *
 * - `user` (end user id, becomes `principal`), `principal`, `session`, `channel`
 * - `conversation` or `newConversation` (the API refuses both together)
 * - `store` (`false` keeps no content; no automatic idempotency key, so no retry)
 * - `module`, `schema` (saved schema name or inline JSON Schema array), `tools`, `knowledge`,
 *   `model`, `temperature`, `systemPrompt`, `attachments`
 * - `idempotencyKey` (else `run`/`resume` get one automatically and are retried under it)
 * - `timeout` (seconds; the idle gap for `stream`), `cancellation`
 *
 * @phpstan-type RunOptions array<string, mixed>
 */
final class AgentHandle
{
    private readonly Raw $raw;
    private readonly Streams $streams;

    public function __construct(
        public readonly string $id,
        private readonly Config $config,
        \GuzzleHttp\ClientInterface $http,
        public readonly bool $isolated = false,
        private readonly ?string $defaultOutputSchema = null,
    ) {
        $this->raw = new Raw($http, $config);
        $this->streams = new Streams($http, $config);
    }

    /**
     * Run a turn and return the whole envelope: status, ids, interrupt, output, citations.
     *
     * @param RunOptions $options
     * @return array<string, mixed>
     */
    public function run(string $message, array $options = []): array
    {
        $result = $this->raw->post(Constants::INVOKE_PATH, $this->runBody($message, $options), $this->transport($options));
        return is_array($result) ? $result : [];
    }

    /**
     * Run a turn and return only the structured output; null when it paused or was blocked.
     *
     * @param RunOptions $options
     */
    public function ask(string $message, array $options = []): mixed
    {
        return $this->run($message, $options)['output'] ?? null;
    }

    /**
     * Run a turn and read its frames as they arrive; {@see AgentStream::stop()} ends it.
     *
     * @param RunOptions $options
     */
    public function stream(string $message, array $options = []): AgentStream
    {
        $key = isset($options['idempotencyKey']) && is_string($options['idempotencyKey']) ? $options['idempotencyKey'] : null;
        $frames = $this->streams->agentStream(
            $this->runBody($message, $options),
            $key,
            new StreamOptions(
                isset($options['timeout']) ? (float) $options['timeout'] : null,
                $options['cancellation'] ?? null,
                [Constants::AGENT_SELECTOR_HEADER => $this->id],
            ),
        );
        return new AgentStream($frames, fn (string $runId): mixed => $this->stopStream($runId));
    }

    /** `POST /v1/agent/stream/{run_id}/stop`: 202 while running, 404 once it is not. */
    public function stopStream(string $runId): mixed
    {
        return $this->raw->post(Constants::STREAM_PATH . '/' . rawurlencode($runId) . '/stop', null, $this->transport([]));
    }

    /**
     * Answer a human-in-the-loop pause, addressed by conversation and thread. A string answer is
     * sent as `message`, an array as `resume_payload`. An approval gate is answered through the
     * approvals API instead (this route refuses it with a 422).
     *
     * @param string|array<string, mixed> $answer
     * @param RunOptions $options
     * @return array<string, mixed>
     */
    public function resume(string $conversation, string $thread, string|array $answer, array $options = []): array
    {
        $this->assertEndUser($options);
        $body = self::defined([
            'agent_id' => $this->id,
            'product' => $this->config->product,
            'module' => $options['module'] ?? null,
            'conversation_id' => $conversation,
            'thread_id' => $thread,
            'principal' => self::principalFor($options),
        ] + $this->runFields($options) + (is_string($answer) ? ['message' => $answer] : ['resume_payload' => $answer]));
        $result = $this->raw->post(Constants::RESUME_PATH, $body, $this->transport($options));
        return is_array($result) ? $result : [];
    }

    /**
     * @param RunOptions $options
     * @return array<string, mixed>
     */
    public function runBody(string $message, array $options = []): array
    {
        $this->assertEndUser($options);
        return self::defined([
            'agent_id' => $this->id,
            'product' => $this->config->product,
            'message' => $message,
            'module' => $options['module'] ?? null,
            'principal' => self::principalFor($options),
            'channel' => $options['channel'] ?? null,
            'conversation_id' => $options['conversation'] ?? null,
            'session_id' => $options['session'] ?? null,
            'new_conversation' => $options['newConversation'] ?? null,
            'store' => $options['store'] ?? null,
            'model' => $options['model'] ?? null,
            'temperature' => $options['temperature'] ?? null,
            'system_prompt' => $options['systemPrompt'] ?? null,
            'attachments' => $options['attachments'] ?? null,
        ] + $this->runFields($options));
    }

    /**
     * @param RunOptions $options
     * @return array<string, mixed>
     */
    private function runFields(array $options): array
    {
        $schema = ($options['schema'] ?? null) ?: $this->defaultOutputSchema;
        return [
            'output_schema' => is_string($schema) ? $schema : null,
            'output_schema_inline' => is_array($schema) ? $schema : null,
            'capabilities' => isset($options['tools']) ? array_values((array) $options['tools']) : null,
            'knowledge' => $options['knowledge'] ?? null,
        ];
    }

    /**
     * @param RunOptions $options
     * @return array{timeout?: float, cancellation?: \HiroAi\Hiro\Cancellation, headers: array<string, string>}
     */
    private function transport(array $options): array
    {
        $transport = ['headers' => [Constants::AGENT_SELECTOR_HEADER => $this->id]];
        if (isset($options['idempotencyKey']) && is_string($options['idempotencyKey'])) {
            $transport['headers'][Constants::IDEMPOTENCY_HEADER] = $options['idempotencyKey'];
        }
        if (isset($options['timeout'])) {
            $transport['timeout'] = (float) $options['timeout'];
        }
        if (($options['cancellation'] ?? null) instanceof \HiroAi\Hiro\Cancellation) {
            $transport['cancellation'] = $options['cancellation'];
        }
        return $transport;
    }

    /**
     * @param RunOptions $options
     * @return array<string, mixed>|null
     */
    private static function principalFor(array $options): ?array
    {
        if (isset($options['principal']) && is_array($options['principal'])) {
            return $options['principal'];
        }
        $user = isset($options['user']) && is_string($options['user']) ? trim($options['user']) : '';
        return $user === '' ? null : ['kind' => Constants::DEFAULT_PRINCIPAL_KIND, 'id' => $user];
    }

    /** @param RunOptions $options */
    private function assertEndUser(array $options): void
    {
        if (!$this->isolated) {
            return;
        }
        $id = self::principalFor($options)['id'] ?? null;
        if (is_string($id) && trim($id) !== '') {
            return;
        }
        throw new IsolationError(
            "Agent \"{$this->id}\" isolates data per end user. Pass ['user' => '<your end user id>'] "
            . 'to this call so it reads and writes only that user\'s data.'
        );
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function defined(array $values): array
    {
        return array_filter($values, static fn ($value): bool => $value !== null);
    }
}
