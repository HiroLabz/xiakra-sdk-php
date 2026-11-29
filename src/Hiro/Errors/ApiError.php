<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Errors;

use HiroAi\ApiException;
use HiroAi\Hiro\Constants;
use Psr\Http\Message\ResponseInterface;

/**
 * Every failed call: the API's own code and message, and the context a bug report needs.
 *
 * The backend answers one `{"error": {"code", "message", "details"}}` envelope whose message
 * tells a caller what to do next, so it is kept verbatim. `getCode()` stays the HTTP status
 * (as on the generated {@see ApiException} this extends, so `catch (ApiException $e)` keeps
 * working); the API's string code is {@see $hiroCode}. Status 0 means no HTTP answer at all
 * (connection failure, timeout, cancellation).
 */
class ApiError extends ApiException
{
    /**
     * @param array<string, mixed>|null $details
     * @param array<string, string[]> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $hiroCode,
        string $message,
        public readonly ?array $details = null,
        public readonly ?string $requestId = null,
        public readonly ?float $retryAfterSeconds = null,
        array $headers = [],
        public readonly ?string $rawBody = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $headers, $rawBody);
        if ($previous !== null) {
            // ApiException's constructor takes no previous; keep the cause reachable.
            $this->cause = $previous;
        }
    }

    private ?\Throwable $cause = null;

    /** The transport failure behind a status-0 error, when there was one. */
    public function getCause(): ?\Throwable
    {
        return $this->cause;
    }

    /** @return array<string, string[]> */
    public function getHeaders(): array
    {
        $headers = $this->getResponseHeaders();
        return is_array($headers) ? $headers : [];
    }

    /** True when the API's code is exactly `$code` (see {@see HiroErrorCodes}). */
    public function hasHiroCode(string $code): bool
    {
        return $this->hiroCode === $code;
    }

    /** `NotFoundError [404 not_found request req_abc]: No such agent.` */
    public function __toString(): string
    {
        $id = $this->requestId === null ? '' : " request {$this->requestId}";
        $name = (new \ReflectionClass($this))->getShortName();
        return "{$name} [{$this->status} {$this->hiroCode}{$id}]: {$this->getMessage()}";
    }

    /** The error a non-2xx response stands for, with the subclass its status maps to. */
    public static function fromResponse(ResponseInterface $response): self
    {
        $raw = (string) $response->getBody();
        $decoded = json_decode($raw, true);
        return self::fromStatus(
            $response->getStatusCode(),
            $decoded === null && $raw !== 'null' ? $raw : $decoded,
            self::requestIdOf($response),
            self::seconds($response->getHeaderLine(Constants::RETRY_AFTER_HEADER)),
            $response->getHeaders(),
            $raw,
        );
    }

    /** @param array<string, string[]> $headers */
    public static function fromStatus(
        int $status,
        mixed $body,
        ?string $requestId = null,
        ?float $retryAfterSeconds = null,
        array $headers = [],
        ?string $rawBody = null,
    ): self {
        $envelope = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : [];
        $details = is_array($envelope['details'] ?? null) ? $envelope['details'] : null;
        $code = is_string($envelope['code'] ?? null) ? $envelope['code'] : Constants::DEFAULT_ERROR_CODE;
        $message = is_string($envelope['message'] ?? null)
            ? $envelope['message']
            : "Request failed with status {$status}";
        $retry = $retryAfterSeconds ?? self::seconds($details[Constants::RETRY_AFTER_DETAIL] ?? null);
        $class = match ($status) {
            401, 403 => AuthError::class,
            402 => PaymentRequiredError::class,
            404 => NotFoundError::class,
            422 => ValidationError::class,
            429 => RateLimitError::class,
            default => self::class,
        };
        return new $class($status, $code, $message, $details, $requestId, $retry, $headers, $rawBody);
    }

    /** A connection reset, DNS failure or TLS error as the SDK's own error type. */
    public static function transport(\Throwable $cause): self
    {
        return new self(
            Constants::TRANSPORT_ERROR_STATUS,
            Constants::TRANSPORT_ERROR_CODE,
            $cause->getMessage(),
            previous: $cause,
        );
    }

    /** `x-request-id`, however this deployment spells it; null when it sends none. */
    public static function requestIdOf(ResponseInterface $response): ?string
    {
        foreach (Constants::REQUEST_ID_HEADERS as $name) {
            $value = $response->getHeaderLine($name);
            if ($value !== '') {
                return $value;
            }
        }
        return null;
    }

    private static function seconds(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric(trim($value))) {
            return (float) trim($value);
        }
        return null;
    }
}
