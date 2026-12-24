<?php

/**
 * Describes a reference that could not be resolved when its event was recorded.
 *
 * It is kept in the event metadata under "unresolved_references", so a later
 * pass can still turn it into a character_id.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\ReferenceResolver\UnresolvedReason;

final class UnresolvedContextReference
{
    public const FIELD_CHARACTERS_PRESENT = 'characters_present';
    public const FIELD_PARTY = 'party';
    // The location of a location event, resolved by the LocationManager into the event's location_id.
    public const FIELD_LOCATION = 'location';

    /**
     * Keeps the reference as received.
     *
     * @param string $field The event field it belongs to: characters_present, party or location.
     * @param string|null $role The character's role in the event, such as speaker; null in the party.
     */
    public function __construct(
        public readonly string $referenceType,
        public readonly string $rid,
        public readonly string $field,
        public readonly ?string $role,
        public readonly UnresolvedReason $reason,
    ) {
    }

    /**
     * Rebuilds a reference stored in event metadata, or returns null when the stored value is not one.
     *
     * @param mixed $stored One entry of "unresolved_references".
     */
    public static function fromArray(mixed $stored): ?self
    {
        if (!is_array($stored) || !is_string($stored['rid'] ?? null) || !is_string($stored['field'] ?? null)) {
            return null;
        }
        $reason = UnresolvedReason::tryFrom((string) ($stored['reason'] ?? ''));

        return $reason === null ? null : new self(
            (string) ($stored['reference_type'] ?? 'actor'),
            $stored['rid'],
            $stored['field'],
            is_string($stored['role'] ?? null) ? $stored['role'] : null,
            $reason
        );
    }

    /**
     * Tells whether resolving it again may succeed later, such as after the NPC is registered.
     *
     * A malformed rid or an unsupported type never resolves, so it is not tried again.
     */
    public function canResolveLater(): bool
    {
        return in_array($this->reason, [UnresolvedReason::UnknownReference, UnresolvedReason::UnknownPluginPrefix], true);
    }

    /**
     * Returns the reference as stored in event metadata.
     *
     * @return array{reference_type: string, rid: string, field: string, role: string|null, reason: string}
     */
    public function toArray(): array
    {
        return [
            'reference_type' => $this->referenceType,
            'rid' => $this->rid,
            'field' => $this->field,
            'role' => $this->role,
            'reason' => $this->reason->value,
        ];
    }
}
