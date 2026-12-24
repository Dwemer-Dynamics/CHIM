<?php

/**
 * Reads typed fields from the stored array of a deferred payload; used by the fromArray() methods.
 *
 * A queued row can outlive the chim that stored it, so payloads only grow: a field added later is missing from
 * an older row and reads as its default ("", 0, false, [] or null), and fields a newer chim added are ignored.
 * A field that is present with the wrong type is still refused.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use InvalidArgumentException;

final class DeferredData
{
    /**
     * Returns a text field, or $default when the row has no such field.
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException When the field is not a text.
     */
    public static function string(array $data, string $field, string $default = ''): string
    {
        if (!array_key_exists($field, $data)) {
            return $default;
        }

        return is_string($data[$field]) ? $data[$field] : throw self::invalid($field, 'a text');
    }

    /**
     * Returns a text field that may be null.
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException When the field is neither a text nor null.
     */
    public static function nullableString(array $data, string $field): ?string
    {
        return ($data[$field] ?? null) === null ? null : self::string($data, $field);
    }

    /**
     * Returns a whole number field, or $default when the row has no such field.
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException When the field is not a whole number.
     */
    public static function int(array $data, string $field, int $default = 0): int
    {
        if (!array_key_exists($field, $data)) {
            return $default;
        }

        return is_int($data[$field]) ? $data[$field] : throw self::invalid($field, 'a whole number');
    }

    /**
     * Returns a whole number field that may be null.
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException When the field is neither a whole number nor null.
     */
    public static function nullableInt(array $data, string $field): ?int
    {
        return ($data[$field] ?? null) === null ? null : self::int($data, $field);
    }

    /**
     * Returns a true/false field, or $default when the row has no such field.
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException When the field is not a boolean.
     */
    public static function bool(array $data, string $field, bool $default = false): bool
    {
        if (!array_key_exists($field, $data)) {
            return $default;
        }

        return is_bool($data[$field]) ? $data[$field] : throw self::invalid($field, 'true or false');
    }

    /**
     * Returns a list or object field, or [] when the row has no such field.
     *
     * @param array<string, mixed> $data
     * @return array<mixed>
     * @throws InvalidArgumentException When the field is not an array.
     */
    public static function array(array $data, string $field): array
    {
        if (!array_key_exists($field, $data)) {
            return [];
        }

        return is_array($data[$field]) ? $data[$field] : throw self::invalid($field, 'a list or an object');
    }

    /**
     * Builds the error for a field of the wrong type.
     */
    private static function invalid(string $field, string $expected): InvalidArgumentException
    {
        return new InvalidArgumentException("The stored event field \"{$field}\" must be {$expected}.");
    }
}
