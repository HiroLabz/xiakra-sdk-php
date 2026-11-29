<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Webhooks;

use HiroAi\Hiro\Constants;
use HiroAi\Hiro\Errors\SignatureVerificationError;

/**
 * Verify a Xiakra webhook delivery (TypeScript `webhooks.ts`).
 *
 * The signature is `sha256=<hex HMAC-SHA256 of "<timestamp>.<raw body>">`, sent in
 * `x-hiro-signature` with the timestamp in `x-hiro-timestamp`. Verification refuses a blank
 * secret (an empty HMAC key would let every forged delivery pass), compares in constant time
 * (`hash_equals`), and enforces the replay tolerance before anything is parsed.
 */
final class Webhooks
{
    private function __construct()
    {
    }

    /**
     * @param string $payload The raw request body, exactly as received (not re-serialized).
     * @param int|null $now Unix seconds to check the tolerance against (tests); the clock when null.
     * @throws SignatureVerificationError
     */
    public static function constructEvent(
        string $payload,
        ?string $signature,
        ?string $timestamp,
        ?string $secret,
        int $toleranceSeconds = Constants::WEBHOOK_TOLERANCE_S,
        ?int $now = null,
    ): WebhookEvent {
        if ($secret === null || trim($secret) === '') {
            throw new SignatureVerificationError(
                'No webhook signing secret. Verification was asked to trust an empty key, which every forged '
                . 'delivery would pass; set the endpoint\'s signing secret in this environment before verifying.'
            );
        }
        if ($signature === null || trim($signature) === '') {
            throw new SignatureVerificationError(
                'The delivery carries no signature header. An unsigned request is never a Xiakra webhook; '
                . 'reject it with a 400 rather than processing it.'
            );
        }
        if ($timestamp === null || trim($timestamp) === '') {
            throw new SignatureVerificationError('The delivery carries no timestamp header, so its age cannot be checked.');
        }
        if (!is_numeric(trim($timestamp))) {
            throw new SignatureVerificationError('Webhook timestamp is not a number.');
        }
        $age = abs(($now ?? time()) - (int) floor((float) trim($timestamp)));
        if ($age > $toleranceSeconds) {
            throw new SignatureVerificationError(
                "Webhook timestamp is {$age}s old, outside the {$toleranceSeconds}s tolerance. "
                . 'This is either a replayed delivery or a clock skew problem.'
            );
        }
        $expected = Constants::SIGNATURE_PREFIX . hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
        if (!hash_equals($expected, $signature)) {
            throw new SignatureVerificationError(
                'Webhook signature does not match. Check you are using this endpoint\'s own signing secret and '
                . 'verifying the raw request body, not a re-serialized object.'
            );
        }
        try {
            $body = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new SignatureVerificationError('Webhook body is not JSON: ' . $error->getMessage());
        }
        if (!is_array($body)) {
            throw new SignatureVerificationError('Webhook body is not a JSON object.');
        }
        return new WebhookEvent(
            is_string($body['id'] ?? null) ? $body['id'] : null,
            is_string($body['event_type'] ?? null) ? $body['event_type'] : null,
            $body['payload'] ?? null,
            is_bool($body['livemode'] ?? null) ? $body['livemode'] : null,
            $body,
        );
    }

    /**
     * The same, reading the two headers from a header map (any casing, string or list values).
     *
     * @param array<string, string|string[]> $headers
     */
    public static function constructEventFromHeaders(string $payload, array $headers, ?string $secret, int $toleranceSeconds = Constants::WEBHOOK_TOLERANCE_S): WebhookEvent
    {
        $find = static function (string $name) use ($headers): ?string {
            foreach ($headers as $key => $value) {
                if (strcasecmp((string) $key, $name) === 0) {
                    return is_array($value) ? (isset($value[0]) ? (string) $value[0] : null) : $value;
                }
            }
            return null;
        };
        return self::constructEvent($payload, $find(Constants::SIGNATURE_HEADER), $find(Constants::TIMESTAMP_HEADER), $secret, $toleranceSeconds);
    }
}
