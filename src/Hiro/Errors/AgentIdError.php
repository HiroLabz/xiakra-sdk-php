<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Errors;

/** An agent was addressed by something that is not its id (a slug or name). */
final class AgentIdError extends LocalValidationError
{
}
