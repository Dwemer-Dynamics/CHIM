<?php

/**
 * core()->player(): reads the player's character for a plugin.
 *
 * The player has no chim character id: core never registers the player as an
 * NPC. CoreService::PLAYER stands for the player where a core() helper takes a
 * character. Name, race and level are what the game's last save or load
 * reported for the active playthrough. Sex and visible gear are never stored:
 * they come from the scene observation of the game request being answered, so
 * they are null outside a dialogue request (workers, deferred hooks, routes).
 * The player's inventory and carried gold are never stored either: only the
 * Settings Player page reads them, live from the running game, so no reader
 * gives them.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Database;
use Chim\Lib\PlayerName;
use Chim\Managers\OghmaManager\OghmaWorldState;

final class PlayerReader
{
    /** @var array<string, mixed>|null The checked scene_observation.player of this request; null when the game sent none. */
    private static ?array $observed = null;

    /**
     * Keeps the core service whose active playthrough every read uses.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly CoreService $core)
    {
    }

    /**
     * Keeps what the game read about the player for this request (SceneObservation::canonical()'s "player" part).
     *
     * The router calls it once per dialogue request, before any hook runs.
     *
     * @param array<string, mixed>|null $player
     *
     * @internal Called by the dialogue request; plugins never call it.
     */
    public static function observe(?array $player): void
    {
        self::$observed = $player === [] ? null : $player;
    }

    /**
     * Returns the player's character.
     *
     * - characterId: always CoreService::PLAYER.
     * - name: from the last save or load, else the configured player name, else "Player".
     * - race, level: from the last save or load, or null.
     * - gender: "male" or "female" as the game read it for this request, or null.
     * - equipped: the visible worn and held gear of this request as {name, slot}, or null when not read.
     * - naked: true when the game read the player's gear for this request and nothing is worn in the body slot; null when not read.
     *
     * @return array{characterId: string, name: string, race: string|null, gender: string|null, level: int|null,
     *     equipped: list<array{name: string, slot: string|null}>|null, naked: bool|null}
     */
    public function summary(): array
    {
        $name = null;
        $race = null;
        $level = null;
        $playthrough = $this->core->playthrough();
        if ($playthrough !== null) {
            Database::boot();
            $stored = Database::getEntityManager()->getConnection()->fetchAssociative(
                'SELECT character_name, character_race, character_level FROM core_playthrough WHERE playthrough_id = :playthrough',
                ['playthrough' => $playthrough['id']]
            ) ?: [];
            $name = $stored['character_name'] ?? null;
            $race = $stored['character_race'] ?? null;
            $level = isset($stored['character_level']) ? (int) $stored['character_level'] : null;
        }
        $observed = self::$observed;
        $equipped = $observed === null ? null : array_values(is_array($observed['equipped'] ?? null) ? $observed['equipped'] : []);

        return [
            'characterId' => CoreService::PLAYER,
            'name' => is_string($name) && trim($name) !== '' ? trim($name) : PlayerName::forDisplay(),
            'race' => is_string($race) && trim($race) !== '' ? trim($race) : (is_string($observed['race'] ?? null) ? $observed['race'] : null),
            'gender' => is_string($observed['sex'] ?? null) ? $observed['sex'] : null,
            'level' => $level,
            'equipped' => $equipped,
            'naked' => $equipped === null ? null : !in_array('body', array_column($equipped, 'slot'), true),
        ];
    }

    /**
     * Returns the player's bounty in each hold where the game reported one in the active playthrough, as {hold, bounty}.
     *
     * hold is the hold's name, such as "Whiterun". The game reports bounties only while World Oghma is on, so a hold
     * without a report is left out; 0 means the last report was no bounty. [] without an active playthrough.
     *
     * @return list<array{hold: string, bounty: int}>
     */
    public function bounties(): array
    {
        if ($this->core->playthrough() === null) {
            return [];
        }
        $bounties = [];
        foreach (OghmaWorldState::describe()['holds'] as $hold) {
            if (is_int($hold['bounty'] ?? null)) {
                $bounties[] = ['hold' => (string) $hold['name'], 'bounty' => $hold['bounty']];
            }
        }

        return $bounties;
    }
}
