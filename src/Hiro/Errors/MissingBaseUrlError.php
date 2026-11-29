<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Errors;

use HiroAi\Hiro\Constants;

/**
 * No API host was configured. There is no default host, so a key is never sent anywhere the
 * caller did not name (TypeScript `base-url.ts`, ClickUp 14ze67xdcdc).
 */
final class MissingBaseUrlError extends \InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct(
            'No API host. Set ' . Constants::API_BASE_ENV . ' to your hiro-ai API root (for example '
            . 'https://api.example.com), or pass baseUrl. There is no default host, so your key '
            . 'is never sent anywhere you did not name.'
        );
    }
}
