<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Sse;

use HiroAi\Hiro\Cancellation;
use HiroAi\Hiro\Constants;
use HiroAi\Hiro\Errors\ApiError;
use HiroAi\Hiro\Errors\TimeoutError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * An open SSE response, iterated frame by frame as bytes arrive.
 *
 * The body is read incrementally (Guzzle `stream => true`), never buffered whole. Iteration ends
 * on the server's `done` frame (yielded, then the connection is closed), on a chat stream's
 * `data: [DONE]` sentinel, at EOF, or after {@see cancel()}. Under an idle timeout: a gap of
 * `$idleTimeout` seconds with nothing arriving (keep-alive comments count) raises
 * {@see TimeoutError}; the total duration is unlimited. A cancelled {@see Cancellation} raises
 * {@see \HiroAi\Hiro\Errors\AbortError} at the next read.
 *
 * @implements \IteratorAggregate<int, SseFrame>
 */
final class SseStream implements \IteratorAggregate
{
    private const CHUNK_BYTES = 8192;
    /** How long a non-blocking (or test) body is polled between empty reads. */
    private const POLL_MICROSECONDS = 2000;

    private StreamInterface $body;
    private bool $closed = false;
    private bool $started = false;
    private ?string $lastEventId = null;

    public function __construct(
        private readonly ResponseInterface $response,
        private readonly float $idleTimeout,
        private readonly ?Cancellation $cancellation = null,
    ) {
        $this->body = self::withReadTimeout($response->getBody(), $idleTimeout);
    }

    public function response(): ResponseInterface
    {
        return $this->response;
    }

    /** The `x-request-id` the server answered the stream with. */
    public function requestId(): ?string
    {
        return ApiError::requestIdOf($this->response);
    }

    /** The last SSE `id:` seen, to resume a stream from (`Last-Event-ID`). */
    public function lastEventId(): ?string
    {
        return $this->lastEventId;
    }

    /** Stop reading and close the connection; iteration ends quietly at the next frame. */
    public function cancel(): void
    {
        if (!$this->closed) {
            $this->closed = true;
            $this->body->close();
        }
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** @return \Generator<int, SseFrame> */
    public function getIterator(): \Generator
    {
        if ($this->started) {
            throw new \LogicException('An SSE stream can be iterated only once.');
        }
        $this->started = true;
        $parser = new SseParser();
        $last = hrtime(true);
        try {
            while (!$this->closed) {
                $this->cancellation?->throwIfCancelled();
                $chunk = $this->read($last);
                if ($chunk === null) {
                    foreach ($parser->flush() as $frame) {
                        $this->lastEventId = $frame->id;
                        yield $frame;
                    }
                    return;
                }
                if ($chunk === '') {
                    continue;
                }
                $last = hrtime(true);
                foreach ($parser->feed($chunk) as $frame) {
                    $this->lastEventId = $frame->id;
                    yield $frame;
                    if ($this->isClosed()) { // cancel() may have run while the caller held the frame
                        return;
                    }
                    $this->cancellation?->throwIfCancelled();
                    if ($frame->event === Constants::SSE_DONE_EVENT || $frame->data === Constants::CHAT_DONE_DATA) {
                        return;
                    }
                }
            }
        } finally {
            $this->cancel();
        }
    }

    /** The next chunk; '' when nothing arrived yet; null at EOF. */
    private function read(int $last): ?string
    {
        if ($this->body->eof()) {
            return null;
        }
        try {
            $chunk = $this->body->read(self::CHUNK_BYTES);
        } catch (\RuntimeException $error) {
            if ($this->body->getMetadata('timed_out') === true || $this->idle($last)) {
                throw TimeoutError::idle($this->idleTimeout);
            }
            throw ApiError::transport($error);
        }
        if ($chunk !== '') {
            return $chunk;
        }
        if ($this->ended()) { // the read itself may have reached EOF
            return null;
        }
        if ($this->body->getMetadata('timed_out') === true || $this->idle($last)) {
            throw TimeoutError::idle($this->idleTimeout);
        }
        usleep(self::POLL_MICROSECONDS);
        return '';
    }

    private function ended(): bool
    {
        return $this->body->eof();
    }

    private function idle(int $last): bool
    {
        return (hrtime(true) - $last) / 1e9 >= $this->idleTimeout;
    }

    /**
     * Arm the socket's read timeout precisely.
     *
     * Guzzle's `read_timeout` scales the fractional part by 1e5 instead of 1e6, so 0.5s becomes
     * 0.05s; the stream is re-armed here from the real value when it is a PHP stream.
     */
    private static function withReadTimeout(StreamInterface $body, float $seconds): StreamInterface
    {
        $resource = $body->getMetadata('stream_type') !== null ? $body->detach() : null;
        if (!is_resource($resource)) {
            return $body;
        }
        $whole = (int) floor($seconds);
        stream_set_timeout($resource, $whole, (int) round(($seconds - $whole) * 1_000_000));
        return new \GuzzleHttp\Psr7\Stream($resource);
    }
}
