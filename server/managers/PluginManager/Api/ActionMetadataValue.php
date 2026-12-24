<?php

/**
 * One typed metadata value a versioned action declares and then reads back on ActionCall.
 *
 * Only boolean, integer and string values are declared. The host passes those PHP types
 * through settings. A type the handler cannot receive is refused at registration.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

final class ActionMetadataValue
{
    /**
     * @param bool|int|string $default The value used when nothing is stored.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly bool|int|string $default,
        public readonly ?int $minimum = null,
        public readonly ?int $maximum = null,
        public readonly ?int $minLength = null,
        public readonly ?int $maxLength = null,
    ) {
    }

    /**
     * Declares a boolean the handler reads from settings.
     */
    public static function boolean(string $name, bool $default): self
    {
        return new self($name, 'boolean', $default);
    }

    /**
     * Declares an integer inside inclusive bounds. The handler reads that int from settings.
     */
    public static function integer(string $name, int $default, int $minimum, int $maximum): self
    {
        return new self($name, 'integer', $default, $minimum, $maximum);
    }

    /**
     * Declares a string the handler reads from settings. The length bounds are in characters.
     */
    public static function string(string $name, string $default, int $minLength, int $maxLength): self
    {
        return new self($name, 'string', $default, null, null, $minLength, $maxLength);
    }
}
