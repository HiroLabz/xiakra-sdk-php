<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Webhooks;

/** A verified webhook delivery. */
final class WebhookEvent
{
    /** @param array<string, mixed> $raw The whole delivery body, decoded. */
    public function __construct(
        public readonly ?string $id,
        public readonly ?string $eventType,
        public readonly mixed $payload,
        public readonly ?bool $livemode,
        public readonly array $raw,
    ) {
    }
}
