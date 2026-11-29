<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Errors;

/** `stop()` was called before the stream's `status` frame (which carries the run id) was read. */
final class StreamNotStartedError extends LocalValidationError
{
}
