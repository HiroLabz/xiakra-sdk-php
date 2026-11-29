<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Streaming;

use HiroAi\Model\ChatCompletionResponse;
use HiroAi\Model\HiroCompletionExtension;
use HiroAi\ObjectSerializer;

/**
 * The buffered chat answer's signals, read the way a streamed chunk's `x_hiro.event` is.
 *
 * `POST /v1/chat/completions` without `stream` carries the run's signals in `x_hiro.events`,
 * oldest first. The generated {@see HiroCompletionExtension::getEvents()} holds them as plain
 * values; {@see of()} reads each into a {@see HiroSignal}, skipping any that is not one. (PHP has
 * no partial classes, so this sits beside the generated model instead of on it, as in C#.)
 */
final class HiroCompletionSignals
{
    private function __construct()
    {
    }

    /** @return list<HiroSignal> */
    public static function of(HiroCompletionExtension|ChatCompletionResponse|null $source): array
    {
        $extension = $source instanceof ChatCompletionResponse ? $source->getXHiro() : $source;
        if ($extension === null || $extension->getEvents() === null) {
            return [];
        }
        $signals = [];
        foreach ($extension->getEvents() as $entry) {
            $plain = json_decode(json_encode(ObjectSerializer::sanitizeForSerialization($entry), JSON_THROW_ON_ERROR), true);
            $signal = is_array($plain) ? HiroSignal::fromArray($plain) : null;
            if ($signal !== null) {
                $signals[] = $signal;
            }
        }
        return $signals;
    }
}
