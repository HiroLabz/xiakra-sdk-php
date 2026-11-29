<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Streaming;

/** One entry of {@see ChatCompletionChunk::$choices}. */
final class ChatCompletionChunkChoice
{
    public function __construct(
        public readonly ?int $index,
        public readonly ChatCompletionChunkDelta $delta,
        public readonly ?string $finishReason,
    ) {
    }
}
