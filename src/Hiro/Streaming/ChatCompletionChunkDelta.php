<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Streaming;

/** The `delta` of a chunk choice. */
final class ChatCompletionChunkDelta
{
    public function __construct(
        /** `assistant` on the first chunk, else null. */
        public readonly ?string $role,
        /** The next fragment of the reply; null on role, signal and finish chunks. */
        public readonly ?string $content,
    ) {
    }
}
