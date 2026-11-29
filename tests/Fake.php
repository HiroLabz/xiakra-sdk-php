<?php

declare(strict_types=1);

namespace HiroAi\Tests;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware as GuzzleMiddleware;
use GuzzleHttp\Psr7\Response;
use HiroAi\Hiro\Config;
use HiroAi\Hiro\HiroClient;
use Psr\Http\Message\RequestInterface;

/** A client over a Guzzle MockHandler, with every request the handler saw kept in history. */
final class Fake
{
    public const KEY = 'hiro_sk_test_secret_value';
    public const BASE = 'https://sdk.invalid';

    public readonly MockHandler $mock;
    public readonly HiroClient $client;
    /** @var list<array{request: RequestInterface, response: mixed, error: mixed, options: array<string, mixed>}> */
    public array $history = [];
    /** @var list<int> */
    public array $sleeps = [];

    /** @param list<mixed> $queue */
    public function __construct(array $queue = [], ?Config $config = null)
    {
        $this->mock = new MockHandler($queue);
        $history = &$this->history;
        $sleeps = &$this->sleeps;
        $config ??= new Config(self::KEY, self::BASE, sleep: static function (int $ms) use (&$sleeps): void {
            $sleeps[] = $ms;
        });
        $handler = GuzzleMiddleware::history($history)($this->mock);
        $this->client = new HiroClient($config, $handler);
    }

    public function last(): RequestInterface
    {
        $last = end($this->history);
        if ($last === false) {
            throw new \RuntimeException('No request was made');
        }
        return $last['request'];
    }

    /** @param array<string, string|string[]> $headers */
    public static function json(int $status, mixed $body, array $headers = []): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'] + $headers, is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR));
    }

    public static function sse(string $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'text/event-stream'], $body);
    }
}
