<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Http;

use HiroAi\Hiro\Constants;
use Psr\Http\Message\RequestInterface;

/**
 * Which requests may carry an automatic `Idempotency-Key`, and which may be replayed.
 *
 * Mirrors TypeScript `http.ts`: reads are always replayable; a write is replayable only on the
 * four routes that answer a repeated key with the stored result (`/v1/agent/invoke`,
 * `/v1/agent/resume`, `/v1/documents/extract`, `POST /v1/agents/{id}/workflow/execute`) and
 * only while it carries a key. Retrying any other write would run, and bill, it twice.
 */
final class Idempotency
{
    private function __construct()
    {
    }

    /** Whether the SDK may stamp and replay writes to this route. */
    public static function honours(string $route): bool
    {
        return in_array($route, Constants::IDEMPOTENT_PATHS, true)
            || preg_match(Constants::WORKFLOW_EXECUTE_PATTERN, $route) === 1;
    }

    /** Whether re-sending this request cannot duplicate a side effect. */
    public static function isReplayable(RequestInterface $request, string $route): bool
    {
        if (in_array(strtoupper($request->getMethod()), Constants::REPLAYABLE_METHODS, true)) {
            return true;
        }
        return self::honours($route) && $request->getHeaderLine(Constants::IDEMPOTENCY_HEADER) !== '';
    }

    /** Whether this write gets an automatic key: an idempotent route, and not a `store: false` run. */
    public static function stampable(RequestInterface $request, string $route): bool
    {
        if (in_array(strtoupper($request->getMethod()), Constants::REPLAYABLE_METHODS, true)) {
            return false;
        }
        return self::honours($route) && !self::keepsNothing($request);
    }

    /**
     * Whether the body asks the API to store nothing.
     *
     * The API refuses an `Idempotency-Key` beside `store: false` (its replay store would keep the
     * reply), so such a run gets no automatic key and is therefore not replayed either.
     */
    public static function keepsNothing(RequestInterface $request): bool
    {
        $body = $request->getBody();
        if (!$body->isSeekable()) {
            return false;
        }
        $text = (string) $body;
        $body->rewind();
        $parsed = json_decode($text, true);
        return is_array($parsed) && ($parsed[Constants::STORE_FIELD] ?? null) === false;
    }

    /** A random (version 4) UUID: one per logical call, never per attempt. */
    public static function newKey(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
