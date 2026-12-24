<?php

/**
 * Copies NPC diary entries (core_npc_diary, every source: asked for, after a wait or sleep, Background Life) into
 * long-term memory, as private memories of their author.
 */
declare(strict_types=1);

namespace Chim\Workers\MemorySources;

use Chim\Core\Entities\System\BglDiary;
use Chim\Core\Entities\System\Npc;

final class BglDiarySource implements MemorySourceInterface
{
    public const SOURCE_TYPE = 'npc_diary';
    // The tags a diary memory carries, by the entry's source.
    private const TAGS = [
        'requested' => 'diary',
        'after_wait' => 'diary, wait',
        'after_sleep' => 'diary, sleep',
        'background_life' => 'diary, background life',
    ];

    /**
     * Returns the source_type of diary memories.
     */
    public function sourceType(): string
    {
        return self::SOURCE_TYPE;
    }

    /**
     * Counts the entries not copied yet, up to one batch more than any run copies at once.
     */
    public function countNew(string $playthroughId): int
    {
        return count(BglDiary::findNotInMemory($playthroughId, self::SOURCE_TYPE, 1000));
    }

    /**
     * Returns the entries not copied yet, oldest first, each owned by its author; source_key is the entry's ID.
     */
    public function newEntries(string $playthroughId, int $limit): array
    {
        $entries = [];
        foreach (BglDiary::findNotInMemory($playthroughId, self::SOURCE_TYPE, $limit) as $row) {
            $name = Npc::findByCharacterId($row['character_id'])?->getCanonicalName() ?? 'Someone';
            $entries[] = [
                'playthrough_id' => $playthroughId,
                'gamets' => $row['gamets'],
                'gametm' => $row['gametm'],
                'source_type' => self::SOURCE_TYPE,
                'source_key' => (string) $row['id'],
                'source_id' => $row['id'],
                'owner_character_id' => $row['character_id'],
                'character_ids' => [$row['character_id']],
                'location_id' => $row['location_id'],
                'text' => "{$name} wrote in their diary: {$row['text']}",
                'tags' => self::TAGS[$row['source']] ?? 'diary',
            ];
        }

        return $entries;
    }
}
