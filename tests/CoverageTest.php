<?php

declare(strict_types=1);

namespace HiroAi\Tests;

use GuzzleHttp\Promise\Create;
use HiroAi\Hiro\Config;
use HiroAi\Hiro\Errors\ApiError;
use HiroAi\Hiro\HiroClient;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Every operation in openapi.json, reached once through the generated client and the SDK's real
 * middleware against a recording fake transport; the verb and path template are asserted.
 */
final class CoverageTest extends TestCase
{
    public function testEveryOperationIsReachable(): void
    {
        $spec = json_decode((string) file_get_contents(__DIR__ . '/../openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        $routes = [];
        $expected = [];
        foreach ($spec['paths'] as $path => $item) {
            $template = self::template($path);
            foreach (array_keys($item) as $method) {
                $method = strtoupper($method);
                $expected[$method . ' ' . $template] = true;
                $routes[] = [
                    $method,
                    '#^' . preg_replace('#\\\\\{[^/]+\\\\\}#', '[^/]+', preg_quote($path, '#')) . '$#',
                    $template,
                    substr_count($path, '{'),
                ];
            }
        }
        // A literal segment must win over a template (PUT .../channels/telegram vs .../{channel}).
        usort($routes, static fn (array $a, array $b): int => $a[3] <=> $b[3]);

        $seen = [];
        $authorized = 0;
        $calls = 0;
        $handler = static function (RequestInterface $request) use (&$seen, &$authorized, &$calls, $routes) {
            $calls++;
            $path = $request->getUri()->getPath();
            $match = null;
            foreach ($routes as [$method, $pattern, $template]) {
                if ($method === $request->getMethod() && preg_match($pattern, $path) === 1) {
                    $match = $template;
                    break;
                }
            }
            $seen[$request->getMethod() . ' ' . ($match ?? $path)] = true;
            if ($request->getHeaderLine('Authorization') === 'Bearer ' . Fake::KEY) {
                $authorized++;
            }
            return Create::rejectionFor(new RecordedRequest());
        };
        $client = new HiroClient(new Config(Fake::KEY, Fake::BASE, maxRetries: 0), $handler);

        $failures = [];
        $methods = 0;
        foreach (glob(__DIR__ . '/../src/Api/*Api.php') ?: [] as $file) {
            $class = 'HiroAi\\Api\\' . basename($file, '.php');
            if (!class_exists($class)) {
                $failures[] = "{$class}: not autoloadable";
                continue;
            }
            $api = $client->api($class);
            $reflection = new \ReflectionClass($class);
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if (!str_ends_with($method->getName(), 'WithHttpInfo') || str_ends_with($method->getName(), 'AsyncWithHttpInfo')) {
                    continue;
                }
                $methods++;
                $before = $calls;
                try {
                    $method->invokeArgs($api, self::arguments($method));
                    $failures[] = "{$class}::{$method->getName()}: the transport was not called";
                } catch (ApiError $error) {
                    if (!$error->getCause() instanceof RecordedRequest) {
                        $failures[] = "{$class}::{$method->getName()}: {$error->getMessage()}";
                    }
                } catch (\Throwable $error) {
                    $failures[] = "{$class}::{$method->getName()}: " . get_class($error) . ': ' . $error->getMessage();
                }
                if ($calls !== $before + 1) {
                    $failures[] = "{$class}::{$method->getName()}: expected exactly one request";
                }
            }
        }
        self::assertSame([], $failures, implode("\n", $failures));
        $missing = array_keys(array_diff_key($expected, $seen));
        $unexpected = array_keys(array_diff_key($seen, $expected));
        self::assertSame([], $missing, 'Missing operations: ' . implode(', ', $missing));
        self::assertSame([], $unexpected, 'Unexpected operations: ' . implode(', ', $unexpected));
        // An operation tagged twice is generated in both API classes, so methods >= operations.
        self::assertGreaterThanOrEqual(count($expected), $methods);
        self::assertSame($calls, $authorized, 'Every request carried the bearer key');

        $paths = count(array_unique(array_map(static fn (string $op): string => substr($op, strpos($op, ' ') + 1), array_keys($seen))));
        self::assertSame(count($spec['paths']), $paths);
        fwrite(STDOUT, sprintf("\nPASS %d operations, %d paths\n", count($seen), $paths));
    }

    private static function template(string $path): string
    {
        return (string) preg_replace('#\{[^/]+\}#', '*', $path);
    }

    /** @return list<mixed> */
    private static function arguments(\ReflectionMethod $method): array
    {
        $doc = (string) $method->getDocComment();
        $arguments = [];
        foreach ($method->getParameters() as $parameter) {
            if ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();
                continue;
            }
            $type = 'string';
            if (preg_match('/@param\s+(\S+)\s+\$' . preg_quote($parameter->getName(), '/') . '\b/', $doc, $m) === 1) {
                $type = $m[1];
            }
            $arguments[] = self::sample($type);
        }
        return $arguments;
    }

    private static function sample(string $type): mixed
    {
        $type = trim(str_replace(['|null', 'null|'], '', $type));
        if (str_ends_with($type, '[]')) {
            return [];
        }
        return match ($type) {
            'string' => '11111111-1111-1111-1111-111111111111',
            'int' => 1,
            'float' => 1.0,
            'bool' => false,
            '\SplFileObject' => new \SplFileObject(__FILE__),
            'mixed', 'object', 'array' => ['sample' => true],
            default => self::model($type),
        };
    }

    private static function model(string $type): mixed
    {
        if (str_starts_with($type, 'array<') || str_starts_with($type, 'map[')) {
            return ['sample' => true];
        }
        $class = ltrim($type, '\\');
        if (!class_exists($class)) {
            return 'coverage-value';
        }
        if (method_exists($class, 'getAllowableEnumValues')) {
            return $class::getAllowableEnumValues()[0];
        }
        return new $class();
    }
}
