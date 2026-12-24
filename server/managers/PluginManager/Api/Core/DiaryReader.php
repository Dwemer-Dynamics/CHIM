<?php

/**
 * core()->diaries(): reads the newest diary entries of the active playthrough, the NPCs' and the player's.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Dao\PlayerDiaryDAO;
use Chim\Core\DbManager\Dao\RequestedDiaryDAO;
use Chim\Core\DbManager\Database;
use Chim\Managers\PluginManager\Api\Payload\DiaryPublishedEvent;
use InvalidArgumentException;

final class DiaryReader
{
    private const MAX_LIMIT = 20;

    /**
     * Keeps the core service whose active playthrough every read uses.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly CoreService $core)
    {
    }

    /**
     * Returns the newest written entries, newest first, in the shape of diary.published.
     *
     * $characterId reads one NPC's diary, CoreService::PLAYER the player's, and null every NPC's and the player's.
     * source is requested, wait or player (DiaryPublishedEvent), or background_life for an entry Background Life wrote.
     * characterId is null for the player's entries. Texts are cut to 4,000 characters.
     *
     * @return list<array{entryId: int, source: string, characterId: int|null, gamets: int, text: string}>
     * @throws InvalidArgumentException When $limit is not 1 to 20, or $characterId is a text other than CoreService::PLAYER.
     */
    public function recent(int|string|null $characterId = null, int $limit = 10): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('recent() reads 1 to ' . self::MAX_LIMIT . ' entries.');
        }
        if (is_string($characterId) && $characterId !== CoreService::PLAYER) {
            throw new InvalidArgumentException('A diary belongs to an NPC (its character id) or CoreService::PLAYER.');
        }
        $playthrough = $this->core->playthrough();
        if ($playthrough === null || (is_int($characterId) && $characterId < 1)) {
            return [];
        }
        Database::boot();
        $entries = [];
        if ($characterId !== CoreService::PLAYER) {
            foreach (RequestedDiaryDAO::recentWritten($playthrough['id'], $characterId, $playthrough['gamets'], $limit) as $row) {
                $entries[] = [
                    'entryId' => $row['id'],
                    'source' => match ($row['source']) {
                        RequestedDiaryDAO::PROVENANCE_AFTER_WAIT, RequestedDiaryDAO::PROVENANCE_AFTER_SLEEP => DiaryPublishedEvent::WAIT,
                        RequestedDiaryDAO::PROVENANCE_BACKGROUND_LIFE => RequestedDiaryDAO::PROVENANCE_BACKGROUND_LIFE,
                        default => DiaryPublishedEvent::REQUESTED,
                    },
                    'characterId' => $row['character_id'],
                    'gamets' => $row['gamets'],
                    'text' => $row['text'],
                ];
            }
        }
        if ($characterId === null || $characterId === CoreService::PLAYER) {
            foreach (PlayerDiaryDAO::recentWritten($playthrough['id'], $playthrough['gamets'], $limit) as $row) {
                $entries[] = ['entryId' => $row['id'], 'source' => DiaryPublishedEvent::PLAYER, 'characterId' => null, 'gamets' => $row['gamets'], 'text' => $row['text']];
            }
        }
        // Both lists are newest first; merged, the newest $limit of them are kept.
        usort($entries, static fn (array $a, array $b): int => $b['gamets'] <=> $a['gamets']);

        return array_slice($entries, 0, $limit);
    }
}
