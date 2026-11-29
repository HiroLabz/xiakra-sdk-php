<?php

declare(strict_types=1);

namespace HiroAi\Hiro;

use HiroAi\Hiro\Errors\AbortError;

/**
 * A caller's cancellation token, PHP's stand-in for an AbortSignal / CancellationToken.
 *
 * PHP runs one call at a time, so the token is checked at every point the SDK regains control:
 * before each attempt, after each retry backoff, and between every read of a stream. Cancel it
 * from a stream loop's body, a signal handler (`pcntl_signal`), or a progress callback; the next
 * check raises {@see AbortError}. A buffered request already on the wire is bounded by its
 * timeout, not interrupted (see README "Known gaps").
 */
final class Cancellation
{
    private bool $cancelled = false;

    public function cancel(): void
    {
        $this->cancelled = true;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled;
    }

    /** @throws AbortError */
    public function throwIfCancelled(): void
    {
        if ($this->cancelled) {
            throw new AbortError();
        }
    }
}
