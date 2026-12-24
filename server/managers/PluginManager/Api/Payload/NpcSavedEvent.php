<?php

/**
 * Sent with npc.saved (deferred): an NPC's record was saved and some of the fields the save was given changed.
 *
 * The NPC editor's Save, the edit API (PATCH /api/v1/edit/npc/{id}, which the assistant uses), MCP edits and a
 * plugin's profiles()->update() save this way; that plugin does not get its own save back. Imports, biography
 * generation, restoring a profile version and the game's own registration do not. fields lists the changed record fields by the names the NPC editor and the edit
 * API use (canonical_name, npc_static_bio, appearance, speechstyle, plugins_data, ...), so a handler can merge its own
 * data only when a field it cares about moved.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use Chim\Managers\PluginManager\Api\DeferredEvent;
use InvalidArgumentException;

final class NpcSavedEvent implements DeferredEvent
{
    /**
     * @param list<string> $fields The record fields whose value changed, sorted.
     */
    public function __construct(
        public readonly int $characterId,
        public readonly string $name,
        public readonly array $fields,
    ) {
    }

    /**
     * Returns the payload as plain values.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'character_id' => $this->characterId,
            'name' => $this->name,
            'fields' => $this->fields,
        ];
    }

    /**
     * Rebuilds the payload from toArray().
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException When a field is missing or of the wrong type.
     */
    public static function fromArray(array $data): static
    {
        $fields = DeferredData::array($data, 'fields');
        if (!array_is_list($fields) || array_filter($fields, 'is_string') !== $fields) {
            throw new InvalidArgumentException('The stored event field "fields" must be a list of texts.');
        }

        return new static(DeferredData::int($data, 'character_id'), DeferredData::string($data, 'name'), $fields);
    }
}
