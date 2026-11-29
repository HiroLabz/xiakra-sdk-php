<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Agent;

use HiroAi\Hiro\Errors\StreamNotStartedError;
use HiroAi\Hiro\Sse\SseFrame;
use HiroAi\Hiro\Sse\SseStream;

/**
 * A streamed turn: iterate it for frames, and stop it by its run id (TypeScript `agent-stream.ts`).
 *
 * {@see $runId} is set once the opening `status` frame has been read, {@see $result} once the
 * final `result` frame has (with `status: "stopped"` and the partial answer after a stop). A
 * stopped stream still finishes normally: its `result` frame, then `done`.
 *
 * @implements \IteratorAggregate<int, SseFrame>
 */
final class AgentStream implements \IteratorAggregate
{
    private ?string $runId = null;
    /** @var array<string, mixed>|null */
    private ?array $result = null;

    /** @param \Closure(string): mixed $stop */
    public function __construct(
        private readonly SseStream $frames,
        private readonly \Closure $stop,
    ) {
    }

    public function runId(): ?string
    {
        return $this->runId;
    }

    /** @return array<string, mixed>|null The `result` frame's payload, once it has arrived. */
    public function result(): ?array
    {
        return $this->result;
    }

    public function frames(): SseStream
    {
        return $this->frames;
    }

    /**
     * Ask the server to stop this run (`POST /v1/agent/stream/{run_id}/stop`) and keep reading
     * for its final frames.
     *
     * @throws StreamNotStartedError before the `status` frame has been read
     * @throws \HiroAi\Hiro\Errors\NotFoundError once the run has ended
     */
    public function stop(): mixed
    {
        if ($this->runId === null) {
            throw new StreamNotStartedError(
                'This stream has no run id yet. Read at least its first event (the status frame) before calling stop().'
            );
        }
        return ($this->stop)($this->runId);
    }

    /** Close the connection without stopping the run on the server. */
    public function cancel(): void
    {
        $this->frames->cancel();
    }

    /** @return \Generator<int, SseFrame> */
    public function getIterator(): \Generator
    {
        foreach ($this->frames as $frame) {
            if ($frame->event === 'status' && $this->runId === null) {
                $data = $frame->json();
                $runId = is_array($data) ? ($data['run_id'] ?? null) : null;
                if (is_string($runId) && $runId !== '') {
                    $this->runId = $runId;
                }
            } elseif ($frame->event === 'result') {
                $data = $frame->json();
                $this->result = is_array($data) ? $data : null;
            }
            yield $frame;
        }
    }
}
