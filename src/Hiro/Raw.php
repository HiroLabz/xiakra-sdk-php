<?php

declare(strict_types=1);

namespace HiroAi\Hiro;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Request;
use HiroAi\Hiro\Http\Middleware;
use Psr\Http\Message\ResponseInterface;

/**
 * The escape hatch: any endpoint the API serves, through the same pipeline as the typed surface,
 * so auth, retries, idempotency and {@see Errors\ApiError} mapping behave identically
 * (TypeScript `raw.ts`). The path is passed whole (`/v1/...`, query string included).
 *
 * Options: `timeout` (seconds), `cancellation` ({@see Cancellation}), `headers` (array).
 * Returns the decoded JSON (objects as arrays), the raw text when it is not JSON, or null for an
 * empty body (204).
 */
final class Raw
{
    public function __construct(
        private readonly ClientInterface $http,
        private readonly Config $config,
    ) {
    }

    /** @param array{timeout?: float, cancellation?: Cancellation, headers?: array<string, string>} $options */
    public function get(string $path, array $options = []): mixed
    {
        return $this->request('GET', $path, null, $options);
    }

    /** @param array{timeout?: float, cancellation?: Cancellation, headers?: array<string, string>} $options */
    public function post(string $path, mixed $body = null, array $options = []): mixed
    {
        return $this->request('POST', $path, $body, $options);
    }

    /** @param array{timeout?: float, cancellation?: Cancellation, headers?: array<string, string>} $options */
    public function patch(string $path, mixed $body = null, array $options = []): mixed
    {
        return $this->request('PATCH', $path, $body, $options);
    }

    /** @param array{timeout?: float, cancellation?: Cancellation, headers?: array<string, string>} $options */
    public function put(string $path, mixed $body = null, array $options = []): mixed
    {
        return $this->request('PUT', $path, $body, $options);
    }

    /** @param array{timeout?: float, cancellation?: Cancellation, headers?: array<string, string>} $options */
    public function delete(string $path, mixed $body = null, array $options = []): mixed
    {
        return $this->request('DELETE', $path, $body, $options);
    }

    /** @param array{timeout?: float, cancellation?: Cancellation, headers?: array<string, string>} $options */
    public function request(string $method, string $path, mixed $body = null, array $options = []): mixed
    {
        return Json::decode((string) $this->send($method, $path, $body, $options)->getBody());
    }

    /**
     * The response itself, for a caller that needs its status or headers (`x-request-id`).
     *
     * @param array{timeout?: float, cancellation?: Cancellation, headers?: array<string, string>} $options
     */
    public function send(string $method, string $path, mixed $body = null, array $options = []): ResponseInterface
    {
        $headers = $options['headers'] ?? [];
        $payload = null;
        if ($body !== null) {
            $headers[Constants::CONTENT_TYPE_HEADER] ??= Constants::JSON_CONTENT_TYPE;
            $payload = Json::encode($body); // a string body is sent as a JSON string, as in TypeScript
        }
        $request = new Request(strtoupper($method), $this->config->baseUrl . '/' . ltrim($path, '/'), $headers, $payload);
        $guzzle = [];
        if (isset($options['timeout'])) {
            $guzzle['timeout'] = $options['timeout'];
        }
        if (isset($options['cancellation'])) {
            $guzzle[Middleware::CANCELLATION_OPTION] = $options['cancellation'];
        }
        return $this->http->send($request, $guzzle);
    }
}
