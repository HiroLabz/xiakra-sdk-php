<?php

declare(strict_types=1);

namespace HiroAi\Hiro;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use HiroAi\Configuration;
use HiroAi\Hiro\Agent\AgentHandle;
use HiroAi\Hiro\Errors\AgentIdError;
use HiroAi\Hiro\Http\Middleware;
use HiroAi\Hiro\Streaming\Streams;

/**
 * The Xiakra client: the generated APIs, streams, the agent facade and raw calls, all over one
 * Guzzle client whose middleware adds auth, retries, idempotency and typed errors.
 *
 * ```php
 * $client = HiroClient::fromEnv();                       // HIRO_API_KEY, HIRO_API_BASE
 * $agents = $client->api(\HiroAi\Api\AgentsApi::class);  // any of the generated API classes
 * $roster = $agents->listAgentsV1AgentsGet();
 * ```
 */
final class HiroClient
{
    private readonly ClientInterface $http;
    private readonly Configuration $configuration;

    /**
     * @param callable|null $handler The innermost Guzzle handler (a MockHandler in tests); Guzzle's default when null.
     * @param array<string, mixed> $defaults Guzzle request defaults for every call (see {@see withOptions()}).
     */
    public function __construct(
        private readonly Config $config,
        ?callable $handler = null,
        private readonly array $defaults = [],
        ?\GuzzleHttp\HandlerStack $stack = null,
    ) {
        $stack ??= Middleware::stack($config, $handler);
        $this->http = new Client(['handler' => $stack, 'http_errors' => false] + $defaults + ['timeout' => $config->timeout]);
        $this->stackRef = $stack;
        $this->configuration = (new Configuration())
            ->setHost($config->baseUrl)
            ->setUserAgent(Middleware::userAgent());
    }

    private readonly \GuzzleHttp\HandlerStack $stackRef;

    /** A client from `HIRO_API_KEY`, `HIRO_API_BASE` and `HIRO_PRODUCT`. */
    public static function fromEnv(?callable $handler = null): self
    {
        return new self(Config::fromEnv(), $handler);
    }

    public function config(): Config
    {
        return $this->config;
    }

    /** The Guzzle client every call goes through, middleware included. */
    public function http(): ClientInterface
    {
        return $this->http;
    }

    /**
     * The same client with per-call transport knobs: a timeout in seconds, a cancellation token,
     * extra headers. Use it around a single generated call:
     * `$client->withOptions(timeout: 5)->api(AgentsApi::class)->getAgent...()`.
     *
     * @param array<string, string> $headers
     */
    public function withOptions(?float $timeout = null, ?Cancellation $cancellation = null, array $headers = []): self
    {
        $defaults = $this->defaults;
        if ($timeout !== null) {
            $defaults['timeout'] = $timeout;
        }
        if ($cancellation !== null) {
            $defaults[Middleware::CANCELLATION_OPTION] = $cancellation;
        }
        if ($headers !== []) {
            $defaults['headers'] = $headers + ($defaults['headers'] ?? []);
        }
        return new self($this->config, null, $defaults, $this->stackRef);
    }

    /**
     * One of the generated API classes (`HiroAi\Api\*Api`), wired to this client.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public function api(string $class): object
    {
        if (!str_starts_with(ltrim($class, '\\'), 'HiroAi\\Api\\')) {
            throw new \InvalidArgumentException("{$class} is not a generated API class (HiroAi\\Api\\*Api).");
        }
        return new $class($this->http, $this->configuration);
    }

    /** The nine SSE endpoints, read frame by frame. */
    public function streams(): Streams
    {
        return new Streams($this->http, $this->config);
    }

    /** Any endpoint, through the same pipeline. */
    public function raw(): Raw
    {
        return new Raw($this->http, $this->config);
    }

    /** A handle for one agent, addressed by its id (a UUID, never a slug). */
    public function agent(string $id, ?string $defaultOutputSchema = null): AgentHandle
    {
        return new AgentHandle(self::agentId($id), $this->config, $this->http, false, $defaultOutputSchema);
    }

    /** The same handle for an agent that isolates data per end user: every run needs `user`. */
    public function isolatedAgent(string $id, ?string $defaultOutputSchema = null): AgentHandle
    {
        return new AgentHandle(self::agentId($id), $this->config, $this->http, true, $defaultOutputSchema);
    }

    private static function agentId(string $id): string
    {
        if (preg_match(Constants::UUID_PATTERN, $id) !== 1) {
            throw new AgentIdError(
                "\"{$id}\" is not an agent id. An agent is addressed by its id (a UUID like "
                . '3f1a6c22-0f4e-4b5a-9c3d-2e6f8a1b4c5d), not by its slug or name.'
            );
        }
        return $id;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['config' => $this->config];
    }
}
