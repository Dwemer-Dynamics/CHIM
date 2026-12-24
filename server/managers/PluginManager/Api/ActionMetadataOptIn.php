<?php

/**
 * Optional editable metadata on one versioned action declaration.
 *
 * Absent on older and legacy providers. When present, enabled, label, description and summary
 * are editable, plus only the typed values listed here. The owner and the wire name are not part
 * of this object: registration supplies those and they stay fixed.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

final class ActionMetadataOptIn
{
    /** How many typed values one action may declare. */
    public const MAX_VALUES = 8;

    /** @var list<ActionMetadataValue> */
    private array $values;

    /**
     * @param list<ActionMetadataValue> $values Typed values the handler receives. Empty keeps the four text fields only.
     */
    public function __construct(
        public readonly string $summary,
        public readonly string $description,
        public readonly bool $enabled = true,
        array $values = [],
    ) {
        $this->values = array_values($values);
    }

    /**
     * Returns the typed values in declaration order.
     *
     * @return list<ActionMetadataValue>
     */
    public function values(): array
    {
        return $this->values;
    }
}
