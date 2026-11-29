<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Streaming;

use HiroAi\Hiro\Constants;
use HiroAi\Hiro\Sse\SseStream;

/**
 * A streamed chat answer, one {@see ChatCompletionChunk} per frame.
 *
 * Ends at `data: [DONE]`. A frame that is not a readable chunk costs that frame, not the stream;
 * a mid-stream failure arrives as a chunk whose {@see ChatCompletionChunk::$error} is set.
 *
 * @implements \IteratorAggregate<int, ChatCompletionChunk>
 */
final class ChatCompletionStream implements \IteratorAggregate
{
    public function __construct(private readonly SseStream $frames)
    {
    }

    public function frames(): SseStream
    {
        return $this->frames;
    }

    public function cancel(): void
    {
        $this->frames->cancel();
    }

    /** @return \Generator<int, ChatCompletionChunk> */
    public function getIterator(): \Generator
    {
        foreach ($this->frames as $frame) {
            if ($frame->data === '' || $frame->data === Constants::CHAT_DONE_DATA) {
                continue;
            }
            $chunk = ChatCompletionChunk::parse($frame->data);
            if ($chunk !== null) {
                yield $chunk;
            }
        }
    }
}
