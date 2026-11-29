<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Sse;

/** One dispatched Server-Sent Event: its name, its (joined) data and the last event id seen. */
final class SseFrame
{
    public function __construct(
        /** `message` when the event carried no `event:` field, as the SSE spec defines. */
        public readonly string $event,
        /** Every `data:` line of the event, joined by `\n`. */
        public readonly string $data,
        /** The stream's last event id (`id:`) when this frame was dispatched, or null. */
        public readonly ?string $id = null,
    ) {
    }

    /** The data decoded as JSON (objects as arrays); null when it is not JSON. */
    public function json(): mixed
    {
        try {
            return json_decode($this->data, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    /** @return array{0: string, 1: string} The `(event, data)` pair, as the C# SDK yields it. */
    public function pair(): array
    {
        return [$this->event, $this->data];
    }
}
