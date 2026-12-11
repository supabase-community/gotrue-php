<?php

declare(strict_types=1);

namespace Supabase\Auth\Dto;

/**
 * @internal
 */
final class Support
{
    /**
     * @param  array<mixed>  $data
     * @return array<string, mixed>
     */
    public static function stringKeyedArray(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public static function arrayValue(mixed $value): array
    {
        return is_array($value) ? self::stringKeyedArray($value) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listOfArrays(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];

        foreach ($value as $item) {
            if (is_array($item)) {
                $result[] = self::stringKeyedArray($item);
            }
        }

        return $result;
    }

    public static function stringOrNull(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function requiredString(array $data, string $key): string
    {
        $value = self::stringOrNull($data[$key] ?? null);

        if ($value === null) {
            throw new \InvalidArgumentException("Missing required field [{$key}]");
        }

        return $value;
    }

    public static function intValue(mixed $value, int $default = 0): int
    {
        return self::intOrNull($value) ?? $default;
    }

    public static function intOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     */
    public static function firstString(array $data, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = self::stringOrNull($data[$key] ?? null);

            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
