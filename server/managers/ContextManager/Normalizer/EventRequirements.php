<?php

/**
 * Checks the fields an event type requires, for the normalizers.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager\Normalizer;

use Chim\Managers\ContextManager\ContextEventInput;
use InvalidArgumentException;

final class EventRequirements
{
    /**
     * Throws unless the payload field is a non-empty string.
     *
     * @throws InvalidArgumentException When the field is missing, empty, or not text.
     */
    public static function text(ContextEventInput $input, string $field): void
    {
        $value = $input->payload[$field] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("A {$input->typeName} event needs payload.{$field} as non-empty text.");
        }
    }

    /**
     * Throws unless a character with the role takes part in the event.
     *
     * @throws InvalidArgumentException When no character has the role.
     */
    public static function role(ContextEventInput $input, string $role): void
    {
        if (!$input->hasRole($role)) {
            throw new InvalidArgumentException("A {$input->typeName} event needs a character with the role {$role}.");
        }
    }
}
