<?php

declare(strict_types=1);

namespace HiroAi\Hiro;

use HiroAi\Model\ModelInterface;
use HiroAi\ObjectSerializer;

/** JSON in and out of the hand-written layer, with generated models serialized as the generated APIs do. */
final class Json
{
    private function __construct()
    {
    }

    /** A request body: a generated model, an array (`[]` is sent as `{}`), a scalar or null. */
    public static function encode(mixed $body): string
    {
        if ($body instanceof ModelInterface) {
            $body = ObjectSerializer::sanitizeForSerialization($body);
        } elseif ($body === []) {
            $body = new \stdClass();
        }
        return json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** A response body: decoded JSON (objects as arrays), the raw text when it is not JSON, null when empty. */
    public static function decode(string $text): mixed
    {
        if (trim($text) === '') {
            return null;
        }
        try {
            return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $text;
        }
    }

    /**
     * JSON text into a PHP array of an object, or null when it is not one.
     *
     * @return array<string, mixed>|null
     */
    public static function object(string $text): ?array
    {
        $value = self::decode($text);
        return is_array($value) && ($value === [] || !array_is_list($value)) ? $value : null;
    }
}
