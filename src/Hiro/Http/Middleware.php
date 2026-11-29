<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Http;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use HiroAi\Hiro\Cancellation;
use HiroAi\Hiro\Config;
use HiroAi\Hiro\Constants;
use HiroAi\Hiro\Errors\AbortError;
use HiroAi\Hiro\Errors\ApiError;
use HiroAi\Hiro\Errors\TimeoutError;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The Guzzle middleware every request goes through: generated API calls, raw calls, the agent
 * facade and streams alike. Outermost first:
 *
 * 1. {@see errors()}: a non-2xx answer or a transport failure becomes an {@see ApiError}.
 * 2. {@see headers()}: auth, SDK identity and, once per logical call, the `Idempotency-Key`.
 * 3. {@see retry()}: retries 429/500/502/503/504 and connection failures of replayable calls.
 *
 * Request options read here: `hiro_stream` (true for an SSE call: never retried, never stamped
 * with a key of its own) and `hiro_cancellation` (a {@see Cancellation}).
 */
final class Middleware
{
    public const STREAM_OPTION = 'hiro_stream';
    public const CANCELLATION_OPTION = 'hiro_cancellation';

    private function __construct()
    {
    }

    /** The full stack over `$handler` (Guzzle's default handler when null). */
    public static function stack(Config $config, ?callable $handler = null): \GuzzleHttp\HandlerStack
    {
        $stack = new \GuzzleHttp\HandlerStack($handler ?? \GuzzleHttp\Utils::chooseHandler());
        // Guzzle wraps the first pushed middleware outermost.
        $stack->push(self::errors($config), 'hiro_errors');
        $stack->push(self::headers($config), 'hiro_headers');
        $stack->push(self::retry($config), 'hiro_retry');
        // Guzzle's own redirect and body handling; its http_errors is replaced by errors().
        $stack->push(\GuzzleHttp\Middleware::redirect(), 'allow_redirects');
        $stack->push(\GuzzleHttp\Middleware::prepareBody(), 'prepare_body');
        return $stack;
    }

    /** The route a request addresses, without the base URL's own path or the query string. */
    public static function routeOf(RequestInterface $request, Config $config): string
    {
        $path = $request->getUri()->getPath();
        $basePath = rtrim((string) parse_url($config->baseUrl, PHP_URL_PATH), '/');
        if ($basePath !== '' && str_starts_with($path, $basePath)) {
            $path = substr($path, strlen($basePath));
        }
        return $path === '' ? '/' : $path;
    }

    public static function headers(Config $config): callable
    {
        return static function (callable $handler) use ($config): callable {
            return static function (RequestInterface $request, array $options) use ($handler, $config): PromiseInterface {
                foreach ($config->headers as $name => $value) {
                    $request = $request->withHeader((string) $name, $value);
                }
                if (!$request->hasHeader(Constants::AUTH_HEADER)) {
                    $request = $request->withHeader(
                        Constants::AUTH_HEADER,
                        Constants::AUTH_SCHEME . ' ' . $config->apiKey()
                    );
                }
                if (!$request->hasHeader(Constants::ACCEPT_HEADER)) {
                    $request = $request->withHeader(Constants::ACCEPT_HEADER, Constants::JSON_CONTENT_TYPE);
                }
                // The generator stamps its own User-Agent; the API should see this SDK's.
                $request = $request
                    ->withHeader(Constants::USER_AGENT_HEADER, self::userAgent())
                    ->withHeader(Constants::CLIENT_LANG_HEADER, Constants::SDK_LANGUAGE)
                    ->withHeader(Constants::CLIENT_VERSION_HEADER, Constants::SDK_VERSION)
                    ->withHeader(Constants::CLIENT_RUNTIME_HEADER, 'php/' . PHP_VERSION);
                $stream = ($options[self::STREAM_OPTION] ?? false) === true;
                if (
                    !$stream
                    && $request->getHeaderLine(Constants::IDEMPOTENCY_HEADER) === ''
                    && Idempotency::stampable($request, self::routeOf($request, $config))
                ) {
                    // Once here, outside the retry loop: a fresh key per attempt would make
                    // every retry a new logical request.
                    $request = $request->withHeader(Constants::IDEMPOTENCY_HEADER, Idempotency::newKey());
                }
                return $handler($request, $options);
            };
        };
    }

    public static function userAgent(): string
    {
        return Constants::SDK_PRODUCT . '/' . Constants::SDK_VERSION . ' php/' . PHP_VERSION;
    }

    public static function retry(Config $config): callable
    {
        $sleep = $config->sleep ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };
        return static function (callable $handler) use ($config, $sleep): callable {
            $attempt = static function (RequestInterface $request, array $options, int $number) use (
                &$attempt,
                $handler,
                $config,
                $sleep,
            ): PromiseInterface {
                $cancellation = self::cancellationOf($options);
                $cancellation?->throwIfCancelled();
                $replayable = ($options[self::STREAM_OPTION] ?? false) !== true
                    && Idempotency::isReplayable($request, self::routeOf($request, $config));
                $again = static function (int $delay) use (&$attempt, $request, $options, $number, $sleep, $cancellation): PromiseInterface {
                    $sleep($delay);
                    $cancellation?->throwIfCancelled();
                    $request->getBody()->isSeekable() && $request->getBody()->rewind();
                    return $attempt($request, $options, $number + 1);
                };
                return $handler($request, $options)->then(
                    static function (ResponseInterface $response) use ($replayable, $number, $config, $again) {
                        if (
                            $replayable
                            && $number < $config->maxRetries
                            && in_array($response->getStatusCode(), Constants::RETRYABLE_STATUSES, true)
                        ) {
                            return $again(self::retryDelay($response, $number, $config->retryBaseDelayMs));
                        }
                        return $response;
                    },
                    static function ($reason) use ($replayable, $number, $config, $again) {
                        if (
                            $replayable
                            && $number < $config->maxRetries
                            && $reason instanceof ConnectException
                            && !self::isTimeout($reason)
                        ) {
                            return $again(self::backoff($number, $config->retryBaseDelayMs));
                        }
                        return Create::rejectionFor($reason);
                    },
                );
            };
            return static fn (RequestInterface $request, array $options): PromiseInterface => $attempt($request, $options, 0);
        };
    }

    /** `Retry-After` seconds when the server sent them, else exponential backoff; both capped. */
    public static function retryDelay(ResponseInterface $response, int $attempt, int $baseMs): int
    {
        $header = trim($response->getHeaderLine(Constants::RETRY_AFTER_HEADER));
        if ($header !== '' && is_numeric($header) && (float) $header >= 0) {
            return (int) min((float) $header * 1000, Constants::MAX_RETRY_DELAY_MS);
        }
        return self::backoff($attempt, $baseMs);
    }

    public static function backoff(int $attempt, int $baseMs): int
    {
        return (int) min($baseMs * (2 ** $attempt), Constants::MAX_RETRY_DELAY_MS);
    }

    public static function errors(Config $config): callable
    {
        return static function (callable $handler) use ($config): callable {
            return static function (RequestInterface $request, array $options) use ($handler, $config): PromiseInterface {
                $cancellation = self::cancellationOf($options);
                $timeout = is_numeric($options['timeout'] ?? null) ? (float) $options['timeout'] : $config->timeout;
                try {
                    $promise = $handler($request, $options);
                } catch (ApiError $error) {
                    return Create::rejectionFor($error);
                }
                return $promise->then(
                    static function (ResponseInterface $response) {
                        $status = $response->getStatusCode();
                        if ($status < 200 || $status >= 300) {
                            throw ApiError::fromResponse($response);
                        }
                        return $response;
                    },
                    static function ($reason) use ($cancellation, $timeout) {
                        if ($reason instanceof ApiError) {
                            return Create::rejectionFor($reason);
                        }
                        if ($cancellation?->isCancelled() === true) {
                            return Create::rejectionFor(new AbortError($reason instanceof \Throwable ? $reason : null));
                        }
                        if ($reason instanceof RequestException && $reason->getResponse() !== null) {
                            return Create::rejectionFor(ApiError::fromResponse($reason->getResponse()));
                        }
                        if ($reason instanceof ConnectException && self::isTimeout($reason)) {
                            return Create::rejectionFor(new TimeoutError($timeout, null, $reason));
                        }
                        if ($reason instanceof \Throwable) {
                            return Create::rejectionFor(ApiError::transport($reason));
                        }
                        return Create::rejectionFor($reason);
                    },
                );
            };
        };
    }

    /** @param array<string, mixed> $options */
    public static function cancellationOf(array $options): ?Cancellation
    {
        $value = $options[self::CANCELLATION_OPTION] ?? null;
        return $value instanceof Cancellation ? $value : null;
    }

    /** cURL error 28, or the stream handler's own timeout wording. */
    public static function isTimeout(ConnectException $error): bool
    {
        $context = $error->getHandlerContext();
        if (($context['errno'] ?? null) === 28) {
            return true;
        }
        return stripos($error->getMessage(), 'timed out') !== false;
    }
}
