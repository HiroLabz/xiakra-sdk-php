<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Errors;

/** A webhook delivery failed verification; answer it with a 400 and do not process it. */
final class SignatureVerificationError extends \RuntimeException
{
}
