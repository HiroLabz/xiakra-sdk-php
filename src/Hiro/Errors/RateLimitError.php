<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Errors;

/** 429: too many requests or runs; `retryAfterSeconds` says when to try again. */
class RateLimitError extends ApiError
{
}
