<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Streaming;

/** The `error` object of a chunk that failed mid-stream. */
final class ChatCompletionChunkError
{
    public function __construct(
        /** The API's error code, e.g. `plugin_execution_error`. */
        public readonly ?string $code,
        public readonly ?string $message,
        /** OpenAI's error type, e.g. `server_error`. */
        public readonly ?string $type,
    ) {
    }
}
