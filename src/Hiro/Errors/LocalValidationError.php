<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Errors;

/**
 * A mistake the SDK catches before any request, carrying the 422 the API would answer, so
 * code that handles the server's refusal handles the local one unchanged.
 */
abstract class LocalValidationError extends ValidationError
{
    public function __construct(string $message)
    {
        parent::__construct(422, 'bad_request', $message);
    }
}
