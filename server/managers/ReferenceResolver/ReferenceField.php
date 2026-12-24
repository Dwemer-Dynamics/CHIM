<?php

/**
 * Reads a runtime ID from a request that may use the typed reference object or the older plain rid field.
 *
 * New clients send {"speaker": {"reference_type": "actor", "rid": "00000014"}};
 * older clients send {"speaker_rid": "00000014"}. Both are accepted while
 * clients migrate. A stable ID sent by the client, such as character_id, is
 * never read here: stable IDs are always derived from the rid by the resolver.
 */
declare(strict_types=1);

namespace Chim\Managers\ReferenceResolver;

use InvalidArgumentException;

final class ReferenceField
{
    /**
     * Returns the trimmed rid from the typed field or the legacy field, or null when neither is present.
     *
     * When both are present they must carry the same rid, so a request cannot
     * name two different references for one role.
     *
     * @param array<string, mixed> $container The object that holds the fields, such as the dialogue object.
     * @throws InvalidArgumentException When a field is malformed, has another type, or the two fields disagree.
     */
    public static function readRid(
        array $container,
        string $typedField,
        string $legacyField,
        string $referenceType
    ): ?string {
        $legacyRid = null;
        if (array_key_exists($legacyField, $container) && $container[$legacyField] !== null) {
            $legacyRid = self::nonEmptyString($container[$legacyField], $legacyField);
        }

        $typedRid = null;
        if (array_key_exists($typedField, $container) && $container[$typedField] !== null) {
            $typed = $container[$typedField];
            if (!is_array($typed)) {
                throw new InvalidArgumentException("The {$typedField} field must be a reference object.");
            }
            if (($typed['reference_type'] ?? null) !== $referenceType) {
                throw new InvalidArgumentException("The {$typedField} reference_type must be {$referenceType}.");
            }
            $typedRid = self::nonEmptyString($typed['rid'] ?? null, "{$typedField}.rid");
        }

        if ($typedRid !== null && $legacyRid !== null && $typedRid !== $legacyRid) {
            throw new InvalidArgumentException("The {$typedField}.rid and {$legacyField} fields name different references.");
        }

        return $typedRid ?? $legacyRid;
    }

    /**
     * Returns a trimmed non-empty string or rejects the field.
     */
    private static function nonEmptyString(mixed $value, string $field): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("The {$field} field must be a non-empty string.");
        }

        return trim($value);
    }
}
