<?php

declare(strict_types=1);

namespace HiroAi\Hiro;

use HiroAi\Hiro\Errors\MissingApiKeyError;
use HiroAi\Hiro\Errors\MissingBaseUrlError;

/**
 * Where requests go and how they are made. The API key is readable through {@see apiKey()} but
 * never printed: `var_dump`, `print_r`, `var_export`, `json_encode`, a string cast and an array
 * cast all show `[redacted]` or nothing, and `serialize()` refuses.
 *
 * The key is held in a static WeakMap keyed by the instance rather than in a property, because
 * `var_export` and `(array)` casts bypass `__debugInfo` and print every property's value (a
 * closure's captured variables included); static state is printed by none of them.
 */
final class Config implements \JsonSerializable, \Stringable
{
    private const REDACTED = '[redacted]';

    /** @var \WeakMap<self, string>|null */
    private static ?\WeakMap $keys = null;

    public readonly string $baseUrl;

    /**
     * @param array<string, string> $headers Sent on every request, under the SDK's own headers.
     * @param (\Closure(int): void)|null $sleep How a retry waits, in milliseconds (tests pass a recorder).
     */
    public function __construct(
        string $apiKey,
        string $baseUrl,
        public readonly string $product = Constants::DEFAULT_PRODUCT,
        public readonly float $timeout = Constants::REQUEST_TIMEOUT_S,
        public readonly float $streamIdleTimeout = Constants::STREAM_IDLE_TIMEOUT_S,
        public readonly int $maxRetries = Constants::MAX_RETRIES,
        public readonly int $retryBaseDelayMs = Constants::RETRY_BASE_DELAY_MS,
        public readonly array $headers = [],
        public readonly ?\Closure $sleep = null,
    ) {
        if (trim($apiKey) === '') {
            throw new MissingApiKeyError();
        }
        $base = trim($baseUrl);
        if ($base === '') {
            throw new MissingBaseUrlError();
        }
        $this->baseUrl = rtrim($base, '/');
        self::$keys ??= new \WeakMap();
        self::$keys[$this] = $apiKey;
    }

    /**
     * `HIRO_API_KEY`, `HIRO_API_BASE` and `HIRO_PRODUCT` (default `hiro-console`), each
     * overridable by the matching named argument. There is no default host.
     *
     * @param array<string, string> $headers
     */
    public static function fromEnv(
        ?string $apiKey = null,
        ?string $baseUrl = null,
        ?string $product = null,
        float $timeout = Constants::REQUEST_TIMEOUT_S,
        float $streamIdleTimeout = Constants::STREAM_IDLE_TIMEOUT_S,
        int $maxRetries = Constants::MAX_RETRIES,
        int $retryBaseDelayMs = Constants::RETRY_BASE_DELAY_MS,
        array $headers = [],
        ?\Closure $sleep = null,
    ): self {
        $key = self::first($apiKey, self::env(Constants::API_KEY_ENV));
        if ($key === null) {
            throw new MissingApiKeyError();
        }
        $base = self::first($baseUrl, self::env(Constants::API_BASE_ENV));
        if ($base === null) {
            throw new MissingBaseUrlError();
        }
        return new self(
            $key,
            $base,
            self::first($product, self::env(Constants::PRODUCT_ENV)) ?? Constants::DEFAULT_PRODUCT,
            $timeout,
            $streamIdleTimeout,
            $maxRetries,
            $retryBaseDelayMs,
            $headers,
            $sleep,
        );
    }

    public function apiKey(): string
    {
        return self::$keys[$this] ?? throw new \LogicException('This Config has no API key.');
    }

    /**
     * A copy with these headers merged over the existing ones (later names win, case-insensitively).
     *
     * @param array<string, string> $headers
     */
    public function withHeaders(array $headers): self
    {
        $merged = $this->headers;
        foreach ($headers as $name => $value) {
            foreach (array_keys($merged) as $existing) {
                if (strcasecmp((string) $existing, (string) $name) === 0) {
                    unset($merged[$existing]);
                }
            }
            $merged[$name] = $value;
        }
        return new self(
            $this->apiKey(),
            $this->baseUrl,
            $this->product,
            $this->timeout,
            $this->streamIdleTimeout,
            $this->maxRetries,
            $this->retryBaseDelayMs,
            $merged,
            $this->sleep,
        );
    }

    /** A clone would not carry the key; build a new Config (or use withHeaders()) instead. */
    private function __clone()
    {
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return $this->safeView();
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->safeView();
    }

    public function __toString(): string
    {
        return sprintf(
            'Config(baseUrl=%s, product=%s, apiKey=%s)',
            $this->baseUrl,
            $this->product,
            self::REDACTED,
        );
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('Config holds an API key and cannot be serialized; rebuild it from the environment.');
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('Config cannot be unserialized.');
    }

    /** @return array<string, mixed> */
    private function safeView(): array
    {
        return [
            'apiKey' => self::REDACTED,
            'baseUrl' => $this->baseUrl,
            'product' => $this->product,
            'timeout' => $this->timeout,
            'streamIdleTimeout' => $this->streamIdleTimeout,
            'maxRetries' => $this->maxRetries,
            'retryBaseDelayMs' => $this->retryBaseDelayMs,
            'headers' => array_map(
                static fn (string $value): string => self::REDACTED,
                array_filter($this->headers, static fn ($n): bool => strcasecmp((string) $n, Constants::AUTH_HEADER) === 0, ARRAY_FILTER_USE_KEY),
            ) + $this->headers,
        ];
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        if ($value === false) {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? null;
        }
        return is_string($value) ? $value : null;
    }

    private static function first(?string ...$candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if ($candidate !== null && trim($candidate) !== '') {
                return trim($candidate);
            }
        }
        return null;
    }
}
