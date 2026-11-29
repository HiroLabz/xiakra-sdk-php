<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Errors;

use HiroAi\Hiro\Constants;

/**
 * The caller's own {@see \HiroAi\Hiro\Cancellation} fired: a cancellation, not a failure.
 *
 * Distinct from {@see TimeoutError} on purpose, so a cancelled call is never logged as latency.
 */
class AbortError extends ApiError
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct(
            Constants::TRANSPORT_ERROR_STATUS,
            Constants::ABORT_ERROR_CODE,
            'Request cancelled by the caller.',
            previous: $previous,
        );
    }
}
