<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Sse;

use HiroAi\Hiro\Constants;

/**
 * Server-Sent Events, fed raw chunks as they arrive off the wire.
 *
 * Bytes become lines here (LF, CRLF and lone CR all end a line, and a chunk may end anywhere:
 * mid-line, mid-JSON, or between the CR and LF of one line ending, which is held back until the
 * next chunk resolves it); lines become frames as the C# SDK's `SseEventAccumulator` does:
 * `event:` names the frame, `data:` lines are joined by `\n`, `id:` sets the last event id,
 * comments (`:`) and unknown fields are ignored, and a frame is dispatched on the blank line that
 * ends it. A blank line with no data (a keep-alive gap) dispatches nothing.
 */
final class SseParser
{
    private string $buffer = '';
    private ?string $eventName = null;
    /** @var list<string>|null */
    private ?array $data = null;
    private ?string $lastEventId = null;

    /** @return list<SseFrame> The frames this chunk completed. */
    public function feed(string $chunk): array
    {
        $this->buffer .= $chunk;
        $frames = [];
        for (;;) {
            $cr = strpos($this->buffer, "\r");
            $lf = strpos($this->buffer, "\n");
            if ($cr === false && $lf === false) {
                break;
            }
            if ($cr !== false && ($lf === false || $cr < $lf)) {
                if ($cr === strlen($this->buffer) - 1) {
                    break; // a CR at the end may be the first half of a CRLF
                }
                $end = $cr;
                $width = $this->buffer[$cr + 1] === "\n" ? 2 : 1;
            } else {
                $end = (int) $lf;
                $width = 1;
            }
            $line = substr($this->buffer, 0, $end);
            $this->buffer = substr($this->buffer, $end + $width);
            $frame = $this->line($line);
            if ($frame !== null) {
                $frames[] = $frame;
            }
        }
        return $frames;
    }

    /**
     * Whatever a stream that ended without a final blank line still holds.
     *
     * @return list<SseFrame>
     */
    public function flush(): array
    {
        $frames = [];
        if ($this->buffer !== '') {
            $line = rtrim($this->buffer, "\r");
            $this->buffer = '';
            $frame = $this->line($line);
            if ($frame !== null) {
                $frames[] = $frame;
            }
        }
        $frame = $this->line('');
        if ($frame !== null) {
            $frames[] = $frame;
        }
        return $frames;
    }

    public function lastEventId(): ?string
    {
        return $this->lastEventId;
    }

    private function line(string $line): ?SseFrame
    {
        if ($line === '') {
            if ($this->data === null) {
                $this->eventName = null;
                return null;
            }
            $frame = new SseFrame(
                $this->eventName ?? Constants::SSE_DEFAULT_EVENT,
                implode("\n", $this->data),
                $this->lastEventId,
            );
            $this->eventName = null;
            $this->data = null;
            return $frame;
        }
        if ($line[0] === ':') {
            return null; // a comment, which servers use as a keep-alive
        }
        $colon = strpos($line, ':');
        $field = $colon === false ? $line : substr($line, 0, $colon);
        $value = $colon === false ? '' : substr($line, $colon + 1);
        if (str_starts_with($value, ' ')) {
            $value = substr($value, 1);
        }
        switch ($field) {
            case 'event':
                $this->eventName = $value;
                break;
            case 'data':
                $this->data[] = $value;
                break;
            case 'id':
                if (!str_contains($value, "\0")) {
                    $this->lastEventId = $value;
                }
                break;
        }
        return null;
    }
}
