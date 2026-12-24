<?php

/**
 * Sent with playthrough.copied (deferred): the user stored a copy of a playthrough's NPC data, or restored one.
 *
 * Copies hold core's NPC runtime data only. A plugin that keeps playthrough data of its own can store its own
 * snapshot under copyId on "created", and put it back on "restored".
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use Chim\Managers\PluginManager\Api\DeferredEvent;
use InvalidArgumentException;

final class PlaythroughCopiedEvent implements DeferredEvent
{
    public const CREATED = 'created';
    public const RESTORED = 'restored';

    /**
     * @param string $copyId The copy, as the Playthrough copies page lists it.
     * @param string $operation CREATED or RESTORED.
     */
    public function __construct(
        public readonly string $playthroughId,
        public readonly string $copyId,
        public readonly string $label,
        public readonly string $operation,
    ) {
    }

    /**
     * Returns the payload as plain values.
     *
     * @return array{playthrough_id: string, copy_id: string, label: string, operation: string}
     */
    public function toArray(): array
    {
        return ['playthrough_id' => $this->playthroughId, 'copy_id' => $this->copyId, 'label' => $this->label, 'operation' => $this->operation];
    }

    /**
     * Rebuilds the payload from toArray().
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException When a field is missing or of the wrong type.
     */
    public static function fromArray(array $data): static
    {
        return new static(
            DeferredData::string($data, 'playthrough_id'),
            DeferredData::string($data, 'copy_id'),
            DeferredData::string($data, 'label'),
            DeferredData::string($data, 'operation'),
        );
    }
}
