<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Streaming;

use HiroAi\Model\Interrupt;

/** The `x_hiro` extension of a streamed chat chunk; nested objects stay raw arrays. */
final class ChatCompletionChunkHiro
{
    private ?HiroSignal $signal = null;
    private bool $signalRead = false;

    /**
     * @param array<string, mixed>|null $event
     * @param array<string, mixed>|null $interrupt
     */
    public function __construct(
        /** One agent signal (activity, plan.updated, needs_input, approval, blocked, run.ended …). */
        public readonly ?array $event,
        /** `exact` or `semantic` when the answer was replayed from the response cache. */
        public readonly ?string $cache,
        /** The run's status when it paused instead of finishing, e.g. `needs_input`. */
        public readonly ?string $status,
        /** The pause: question, options and, for an approval, the token and link. */
        public readonly ?array $interrupt,
        public readonly ?string $conversationId,
        public readonly ?string $threadId,
    ) {
    }

    /** {@see $event} read as a typed signal, or null. */
    public function signal(): ?HiroSignal
    {
        if (!$this->signalRead) {
            $this->signal = HiroSignal::fromArray($this->event);
            $this->signalRead = true;
        }
        return $this->signal;
    }

    /** {@see $interrupt} as the generated model, or null when absent or unreadable. */
    public function toInterrupt(): ?Interrupt
    {
        return $this->interrupt === null ? null : TypeFit::model($this->interrupt, Interrupt::class);
    }
}
