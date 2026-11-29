<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Streaming;

/**
 * One `chat.completion.chunk` frame from `POST /v1/chat/completions`'s SSE stream.
 *
 * Hand-written, not generated: the spec describes the buffered answer, not the streamed chunk
 * (C# `ChatCompletionChunk.cs`). Xiakra's additions ride in {@see $xHiro}: an agent signal
 * arrives as its own chunk with an empty delta and `x_hiro.event` ({@see signal()}), a paused
 * turn sets `x_hiro.status`/`interrupt`, a cached answer sets `x_hiro.cache`.
 */
final class ChatCompletionChunk
{
    /**
     * @param list<ChatCompletionChunkChoice> $choices
     * @param array<string, mixed> $raw
     */
    public function __construct(
        /** The completion id (`chatcmpl-…`), the same on every chunk of one answer. */
        public readonly ?string $id,
        /** Always `chat.completion.chunk`. */
        public readonly ?string $object,
        /** Unix seconds when the answer started. */
        public readonly ?int $created,
        public readonly ?string $model,
        public readonly array $choices,
        /** Set only when the run failed mid-stream. */
        public readonly ?ChatCompletionChunkError $error,
        /** Xiakra's extension of the chunk; null on a plain text chunk. */
        public readonly ?ChatCompletionChunkHiro $xHiro,
        /** The whole chunk as sent. */
        public readonly array $raw,
    ) {
    }

    /** Reads one chunk's JSON; null when it is not a JSON object. */
    public static function parse(string $json): ?self
    {
        try {
            $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return null;
        }
        $choices = [];
        foreach (is_array($value['choices'] ?? null) ? $value['choices'] : [] as $choice) {
            if (!is_array($choice)) {
                continue;
            }
            $delta = is_array($choice['delta'] ?? null) ? $choice['delta'] : [];
            $choices[] = new ChatCompletionChunkChoice(
                is_int($choice['index'] ?? null) ? $choice['index'] : null,
                new ChatCompletionChunkDelta(self::str($delta['role'] ?? null), self::str($delta['content'] ?? null)),
                self::str($choice['finish_reason'] ?? null),
            );
        }
        $error = is_array($value['error'] ?? null) ? $value['error'] : null;
        $hiro = is_array($value['x_hiro'] ?? null) ? $value['x_hiro'] : null;
        return new self(
            self::str($value['id'] ?? null),
            self::str($value['object'] ?? null),
            is_int($value['created'] ?? null) ? $value['created'] : null,
            self::str($value['model'] ?? null),
            $choices,
            $error === null ? null : new ChatCompletionChunkError(
                self::str($error['code'] ?? null),
                self::str($error['message'] ?? null),
                self::str($error['type'] ?? null),
            ),
            $hiro === null ? null : new ChatCompletionChunkHiro(
                is_array($hiro['event'] ?? null) ? $hiro['event'] : null,
                self::str($hiro['cache'] ?? null),
                self::str($hiro['status'] ?? null),
                is_array($hiro['interrupt'] ?? null) ? $hiro['interrupt'] : null,
                self::str($hiro['conversation_id'] ?? null),
                self::str($hiro['thread_id'] ?? null),
            ),
            $value,
        );
    }

    /** The agent signal this chunk carries (`x_hiro.event`), or null. */
    public function signal(): ?HiroSignal
    {
        return $this->xHiro?->signal();
    }

    /** The first choice's text delta, or null. */
    public function content(): ?string
    {
        return $this->choices[0]->delta->content ?? null;
    }

    /** The first choice's role delta (`assistant` on the first chunk), or null. */
    public function role(): ?string
    {
        return $this->choices[0]->delta->role ?? null;
    }

    /** The first choice's finish reason (`stop`, `length` …) on the last chunk, else null. */
    public function finishReason(): ?string
    {
        return $this->choices[0]->finishReason ?? null;
    }

    private static function str(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
