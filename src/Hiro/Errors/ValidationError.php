<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Errors;

/** 422: the API refused the request body or parameters; `details` names the fields. */
class ValidationError extends ApiError
{
}
