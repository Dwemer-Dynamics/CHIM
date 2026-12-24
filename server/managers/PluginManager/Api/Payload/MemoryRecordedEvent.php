<?php

/**
 * Sent with memory.recorded (deferred): core stored new NPC memories.
 *
 * One event per stored batch: a summarized context window, an NPC's individual memory, or entries copied from a
 * memory source. Each memory names the NPC that remembers it (owner_character_id, null when every listed NPC
 * shares it), the NPCs it is about, its type and its text, cut to MAX_TEXT_CHARACTERS.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use Chim\Managers\PluginManager\Api\DeferredEvent;
use InvalidArgumentException;

final class MemoryRecordedEvent implements DeferredEvent
{
    // The longest memory text a handler receives.
    public const MAX_TEXT_CHARACTERS = 1000;

    /**
     * @param string $source Where the memories came from: "context", "individual", "script" (an NPC script's remember), or a memory source's type.
     * @param string $sourceKey The stored batch within that source, for example "120-180" for a context window.
     * @param int $gamets In-game time the batch ends at.
     * @param list<array{id: int, owner_character_id: int|null, character_ids: list<int>, type: string, text: string}> $memories
     */
    public function __construct(
        public readonly string $playthroughId,
        public readonly string $source,
        public readonly string $sourceKey,
        public readonly int $gamets,
        public readonly array $memories,
    ) {
    }

    /**
     * Returns every NPC the memories belong to or are about, each once.
     *
     * @return list<int>
     */
    public function characterIds(): array
    {
        $ids = [];
        foreach ($this->memories as $memory) {
            if ($memory['owner_character_id'] !== null) {
                $ids[] = $memory['owner_character_id'];
            }
            array_push($ids, ...$memory['character_ids']);
        }

        return array_values(array_unique($ids));
    }

    /**
     * Returns the payload as plain values.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'playthrough_id' => $this->playthroughId,
            'source' => $this->source,
            'source_key' => $this->sourceKey,
            'gamets' => $this->gamets,
            'memories' => $this->memories,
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
        $memories = [];
        foreach (DeferredData::array($data, 'memories') as $memory) {
            if (!is_array($memory)) {
                throw new InvalidArgumentException('The stored event field "memories" must list objects.');
            }
            $memories[] = [
                'id' => DeferredData::int($memory, 'id'),
                'owner_character_id' => DeferredData::nullableInt($memory, 'owner_character_id'),
                'character_ids' => array_values(array_map('intval', DeferredData::array($memory, 'character_ids'))),
                'type' => DeferredData::string($memory, 'type'),
                'text' => DeferredData::string($memory, 'text'),
            ];
        }

        return new static(
            DeferredData::string($data, 'playthrough_id'),
            DeferredData::string($data, 'source'),
            DeferredData::string($data, 'source_key'),
            DeferredData::int($data, 'gamets'),
            $memories,
        );
    }
}
