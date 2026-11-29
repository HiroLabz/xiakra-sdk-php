<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Streaming;

use HiroAi\Hiro\Cancellation;

/** Per-stream transport knobs. */
final class StreamOptions
{
    /** @param array<string, string> $headers Extra headers for this stream only. */
    public function __construct(
        /** Seconds of silence (no frame, no keep-alive) before {@see \HiroAi\Hiro\Errors\TimeoutError}; the client default when null. */
        public readonly ?float $idleTimeout = null,
        public readonly ?Cancellation $cancellation = null,
        public readonly array $headers = [],
    ) {
    }
}
