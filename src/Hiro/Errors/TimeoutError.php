<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Errors;

use HiroAi\Hiro\Constants;

/** The SDK's own clock ran out: a request's timeout, or a stream's idle gap. */
class TimeoutError extends ApiError
{
    public function __construct(public readonly float $timeoutSeconds, ?string $message = null, ?\Throwable $previous = null)
    {
        parent::__construct(
            Constants::TRANSPORT_ERROR_STATUS,
            Constants::TIMEOUT_ERROR_CODE,
            $message ?? sprintf('Request timed out after %ss.', self::format($timeoutSeconds)),
            previous: $previous,
        );
    }

    public static function idle(float $seconds): self
    {
        return new self($seconds, sprintf('Stream idle for %ss: no frame or keep-alive arrived.', self::format($seconds)));
    }

    private static function format(float $seconds): string
    {
        return rtrim(rtrim(sprintf('%.3f', $seconds), '0'), '.');
    }
}
