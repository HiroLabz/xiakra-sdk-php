<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Errors;

use HiroAi\Hiro\Constants;

/** No API key was configured. */
final class MissingApiKeyError extends \InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct(
            'No API key. Set ' . Constants::API_KEY_ENV . ' in your environment, or pass apiKey to Config.'
        );
    }
}
