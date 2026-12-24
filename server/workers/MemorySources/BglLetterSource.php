<?php

/**
 * Copies Background Life letters into long-term memory, shared by everyone the letter involves.
 *
 * A letter between an NPC and the player is remembered by that NPC; the
 * player is implied in every memory, so only NPCs are listed.
 */
declare(strict_types=1);

namespace Chim\Workers\MemorySources;

use Chim\Core\Entities\System\BglLetter;
use Chim\Core\Entities\System\Npc;
use Chim\Lib\PlayerName;

final class BglLetterSource implements MemorySourceInterface
{
    public const SOURCE_TYPE = 'bgl_letter';

    /**
     * Returns the source_type of letter memories.
     */
    public function sourceType(): string
    {
        return self::SOURCE_TYPE;
    }

    /**
     * Counts the letters not copied yet, up to one batch more than any run copies at once.
     */
    public function countNew(string $playthroughId): int
    {
        return count(BglLetter::findNotInMemory($playthroughId, self::SOURCE_TYPE, 1000));
    }

    /**
     * Returns the letters not copied yet, oldest first, shared by their NPCs; source_key is the letter's ID.
     */
    public function newEntries(string $playthroughId, int $limit): array
    {
        $entries = [];
        foreach (BglLetter::findNotInMemory($playthroughId, self::SOURCE_TYPE, $limit) as $row) {
            $characterIds = array_values(array_filter([$row['author_character_id'], $row['recipient_character_id']], 'is_int'));
            sort($characterIds);
            $entries[] = [
                'playthrough_id' => $playthroughId,
                'gamets' => $row['gamets'],
                'gametm' => 0,
                'source_type' => self::SOURCE_TYPE,
                'source_key' => (string) $row['id'],
                'source_id' => $row['id'],
                'owner_character_id' => null,
                'character_ids' => array_values(array_unique($characterIds)),
                'location_id' => null,
                'text' => self::name($row['author_character_id']) . ' wrote a letter to ' . self::name($row['recipient_character_id'])
                    . ", titled \"{$row['title']}\": {$row['body']}",
                'tags' => 'letter, background life',
            ];
        }

        return $entries;
    }

    /**
     * Returns the canonical name of an NPC, or the player's name for null.
     */
    private static function name(?int $characterId): string
    {
        return $characterId === null ? PlayerName::forDisplay()
            : (Npc::findByCharacterId($characterId)?->getCanonicalName() ?? 'someone');
    }
}
