<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Errors;

/** An isolated agent was run without an end user (`user` or `principal`). */
final class IsolationError extends LocalValidationError
{
}
