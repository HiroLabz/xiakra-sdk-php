<?php

declare(strict_types=1);

namespace HiroAi\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use HiroAi\ApiException;
use HiroAi\Hiro\Cancellation;
use HiroAi\Hiro\Config;
use HiroAi\Hiro\Errors\AbortError;
use HiroAi\Hiro\Errors\ApiError;
use HiroAi\Hiro\Errors\AuthError;
use HiroAi\Hiro\Errors\MissingApiKeyError;
use HiroAi\Hiro\Errors\MissingBaseUrlError;
use HiroAi\Hiro\Errors\NotFoundError;
use HiroAi\Hiro\Errors\PaymentRequiredError;
use HiroAi\Hiro\Errors\RateLimitError;
use HiroAi\Hiro\Errors\TimeoutError;
use HiroAi\Hiro\Errors\ValidationError;
use HiroAi\Hiro\HiroClient;
use HiroAi\Model\HTTPValidationError;
use PHPUnit\Framework\TestCase;

final class ErrorsTest extends TestCase
{
    public function testEnvelopeParsing(): void
    {
        $fake = new Fake([Fake::json(404, ['error' => ['code' => 'not_found', 'message' => 'No such agent.', 'details' => ['id' => 'x']]], ['x-request-id' => 'req_abc'])]);
        try {
            $fake->client->raw()->get('/v1/agents/x');
            self::fail('Expected NotFoundError');
        } catch (NotFoundError $e) {
            self::assertSame(404, $e->status);
            self::assertSame(404, $e->getCode());
            self::assertSame('not_found', $e->hiroCode);
            self::assertSame('No such agent.', $e->getMessage());
            self::assertSame(['id' => 'x'], $e->details);
            self::assertSame('req_abc', $e->requestId);
            self::assertSame(['req_abc'], $e->getHeaders()['x-request-id']);
            self::assertStringContainsString('No such agent.', (string) $e->rawBody);
            self::assertSame('NotFoundError [404 not_found request req_abc]: No such agent.', (string) $e);
            self::assertInstanceOf(ApiException::class, $e, 'still the generated exception type');
        }
    }

    public function testStatusToClassAndRetryAfter(): void
    {
        $cases = [401 => AuthError::class, 403 => AuthError::class, 402 => PaymentRequiredError::class, 404 => NotFoundError::class, 422 => ValidationError::class, 429 => RateLimitError::class, 409 => ApiError::class, 500 => ApiError::class];
        foreach ($cases as $status => $class) {
            $error = ApiError::fromStatus($status, ['error' => ['code' => 'c', 'message' => 'm']]);
            self::assertSame($class, get_class($error), (string) $status);
        }
        $header = ApiError::fromResponse(Fake::json(429, ['error' => ['code' => 'rate_limit_exceeded', 'message' => 'Slow down']], ['Retry-After' => '7']));
        self::assertSame(7.0, $header->retryAfterSeconds);
        $detail = ApiError::fromStatus(429, ['error' => ['code' => 'concurrency_limit_exceeded', 'message' => 'Busy', 'details' => ['retry_after_seconds' => 2.5]]]);
        self::assertSame(2.5, $detail->retryAfterSeconds);
        self::assertSame('RateLimitError [429 concurrency_limit_exceeded]: Busy', (string) $detail);
    }

    public function testBodiesThatAreNotTheEnvelope(): void
    {
        $html = ApiError::fromResponse(new \GuzzleHttp\Psr7\Response(502, [], '<html>502</html>'));
        self::assertSame('http_error', $html->hiroCode);
        self::assertSame('Request failed with status 502', $html->getMessage());
        self::assertSame('<html>502</html>', $html->rawBody);
        self::assertSame('http_error', ApiError::fromStatus(500, '')->hiroCode);
        self::assertSame('http_error', ApiError::fromStatus(422, ['detail' => [['msg' => 'bad']]])->hiroCode);
        self::assertSame('http_error', ApiError::fromStatus(402, ['error' => ['code' => 7]])->hiroCode);
    }

    public function testGeneratedApiStillDecodesThe422Body(): void
    {
        $fake = new Fake([Fake::json(422, ['detail' => [['loc' => ['query', 'limit'], 'msg' => 'too big', 'type' => 'value_error']]])]);
        try {
            $fake->client->api(\HiroAi\Api\AgentsApi::class)->listAgentsV1AgentsGet();
            self::fail('Expected ValidationError');
        } catch (ValidationError $e) {
            self::assertInstanceOf(HTTPValidationError::class, $e->getResponseObject());
        }
    }

    public function testTransportTimeoutAndCancellation(): void
    {
        $request = new Request('GET', Fake::BASE . '/v1/agents');
        $fake = new Fake(array_fill(0, 4, new ConnectException('Connection reset by peer', $request)));
        try {
            $fake->client->raw()->get('/v1/agents');
            self::fail('Expected a transport error');
        } catch (ApiError $e) {
            self::assertSame(0, $e->status);
            self::assertSame('transport_error', $e->hiroCode);
            self::assertInstanceOf(ConnectException::class, $e->getCause());
        }

        $fake = new Fake([new ConnectException('cURL error 28: Operation timed out', $request, null, ['errno' => 28])]);
        try {
            $fake->client->raw()->get('/v1/agents', ['timeout' => 1.5]);
            self::fail('Expected a timeout');
        } catch (TimeoutError $e) {
            self::assertSame('timeout', $e->hiroCode);
            self::assertSame(1.5, $e->timeoutSeconds);
            self::assertCount(1, $fake->history, 'a timeout is not retried');
        }
        self::assertSame(1.5, $fake->history[0]['options']['timeout'], 'per-call timeout reaches the transport');

        $token = new Cancellation();
        $token->cancel();
        $fake = new Fake([Fake::json(200, [])]);
        try {
            $fake->client->withOptions(cancellation: $token)->api(\HiroAi\Api\AgentsApi::class)->listAgentsV1AgentsGet();
            self::fail('Expected cancellation');
        } catch (AbortError $e) {
            self::assertSame('request_cancelled', $e->hiroCode);
            self::assertCount(0, $fake->history, 'nothing is sent once cancelled');
        }

        $fake = new Fake([Fake::json(200, [])]);
        $fake->client->withOptions(timeout: 2.0)->api(\HiroAi\Api\AgentsApi::class)->listAgentsV1AgentsGet();
        self::assertSame(2.0, $fake->history[0]['options']['timeout']);
    }

    public function testConfigRedactsTheKey(): void
    {
        $config = new Config(Fake::KEY, Fake::BASE . '/', headers: ['X-Custom' => 'v']);
        self::assertSame(Fake::KEY, $config->apiKey());
        self::assertSame(Fake::BASE, $config->baseUrl);
        self::assertSame('hiro-console', $config->product);
        $views = [
            print_r($config, true),
            var_export($config, true),
            json_encode($config, JSON_THROW_ON_ERROR),
            (string) $config,
            print_r((array) $config, true),
            print_r(new HiroClient($config), true),
        ];
        ob_start();
        var_dump($config);
        $views[] = (string) ob_get_clean();
        foreach ($views as $view) {
            self::assertStringNotContainsString(Fake::KEY, $view);
            self::assertStringNotContainsString('secret_value', $view);
        }
        self::assertStringContainsString('[redacted]', print_r($config, true));
        try {
            serialize($config);
            self::fail('Expected serialize() to refuse');
        } catch (\LogicException $e) {
            self::assertStringNotContainsString(Fake::KEY, $e->getMessage());
        }
    }

    public function testConfigFromEnvironment(): void
    {
        $saved = [getenv('HIRO_API_KEY'), getenv('HIRO_API_BASE'), getenv('HIRO_PRODUCT')];
        try {
            putenv('HIRO_API_KEY=hiro_sk_env');
            putenv('HIRO_API_BASE=https://env.invalid/');
            putenv('HIRO_PRODUCT');
            $config = Config::fromEnv();
            self::assertSame('hiro_sk_env', $config->apiKey());
            self::assertSame('https://env.invalid', $config->baseUrl);
            self::assertSame('hiro-console', $config->product);
            putenv('HIRO_PRODUCT=dojo');
            self::assertSame('dojo', Config::fromEnv()->product);
            self::assertSame('override', Config::fromEnv(product: 'override')->product);
            putenv('HIRO_API_BASE');
            try {
                Config::fromEnv();
                self::fail('Expected no default host');
            } catch (MissingBaseUrlError $e) {
                self::assertStringContainsString('HIRO_API_BASE', $e->getMessage());
            }
            putenv('HIRO_API_KEY');
            $this->expectException(MissingApiKeyError::class);
            Config::fromEnv(baseUrl: 'https://x.invalid');
        } finally {
            foreach (['HIRO_API_KEY', 'HIRO_API_BASE', 'HIRO_PRODUCT'] as $i => $name) {
                putenv($saved[$i] === false ? $name : "{$name}={$saved[$i]}");
            }
        }
    }

    public function testHeadersOnEveryRequest(): void
    {
        $fake = new Fake([Fake::json(200, [])]);
        $fake->client->api(\HiroAi\Api\AgentsApi::class)->listAgentsV1AgentsGet();
        $request = $fake->last();
        self::assertSame('Bearer ' . Fake::KEY, $request->getHeaderLine('Authorization'));
        self::assertMatchesRegularExpression('#^xiakra-sdk-php/0\.1\.0 php/8\.#', $request->getHeaderLine('User-Agent'));
        self::assertSame('php', $request->getHeaderLine('X-Hiro-Lang'));
        self::assertSame('0.1.0', $request->getHeaderLine('X-Hiro-Package-Version'));
        self::assertStringStartsWith('php/', $request->getHeaderLine('X-Hiro-Runtime'));
        self::assertSame('https://sdk.invalid/v1/agents', (string) $request->getUri()->withQuery(''));
    }
}
