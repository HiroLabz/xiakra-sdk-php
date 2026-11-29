<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Streaming;

use HiroAi\Model\ModelInterface;

/**
 * Whether decoded JSON fits a generated model's declared types.
 *
 * The generated `ObjectSerializer::deserialize` coerces (`"many"` becomes `0` for an int), so a
 * signal whose data no longer fits its model would decode into a wrong typed value. This check
 * runs first, so such data keeps the typed view null and stays readable raw, as in C#.
 *
 * @internal
 */
final class TypeFit
{
    private function __construct()
    {
    }

    public static function fits(mixed $value, string $type): bool
    {
        if ($value === null || $type === 'mixed') {
            return true;
        }
        if (str_ends_with($type, '[]')) {
            if (!is_array($value) || !array_is_list($value)) {
                return false;
            }
            $inner = substr($type, 0, -2);
            foreach ($value as $item) {
                if (!self::fits($item, $inner)) {
                    return false;
                }
            }
            return true;
        }
        if (str_starts_with($type, 'array<') || str_starts_with($type, 'map[')) {
            return is_array($value);
        }
        switch ($type) {
            case 'int':
            case 'integer':
                return is_int($value);
            case 'float':
            case 'number':
            case 'double':
                return is_int($value) || is_float($value);
            case 'bool':
            case 'boolean':
                return is_bool($value);
            case 'string':
                return is_string($value);
            case 'object':
            case 'array':
                return is_array($value);
            case '\DateTime':
                return is_string($value) && strtotime($value) !== false;
        }
        if (!class_exists($type)) {
            return true;
        }
        if (method_exists($type, 'getAllowableEnumValues')) {
            return in_array($value, $type::getAllowableEnumValues(), true);
        }
        if (!is_subclass_of($type, ModelInterface::class) || !is_array($value) || ($value !== [] && array_is_list($value))) {
            return false;
        }
        $wire = $type::attributeMap();
        foreach ($type::openAPITypes() as $property => $propertyType) {
            $name = $wire[$property] ?? $property;
            if (array_key_exists($name, $value) && !self::fits($value[$name], $propertyType)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The generated model for `$data`, or null when it does not fit or fails the model's checks.
     *
     * @template T of ModelInterface
     * @param array<string, mixed> $data
     * @param class-string<T> $class
     * @return T|null
     */
    public static function model(array $data, string $class): ?ModelInterface
    {
        if (!self::fits($data, $class)) {
            return null;
        }
        try {
            $object = json_decode(json_encode($data === [] ? new \stdClass() : $data, JSON_THROW_ON_ERROR));
            $model = \HiroAi\ObjectSerializer::deserialize($object, '\\' . ltrim($class, '\\'));
        } catch (\Throwable) {
            return null;
        }
        return $model instanceof $class && $model->valid() ? $model : null;
    }
}
