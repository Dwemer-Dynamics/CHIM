<?php

/**
 * core()->npcs(): reads registered NPCs for a plugin: one profile, a list of ids and names, and an NPC's factions and
 * last known inventory.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Dao\ContextEventDAO;
use Chim\Core\DbManager\Dao\NpcDAO;
use Chim\Core\DbManager\Dao\NpcTaskDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Faction;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcActor;
use Chim\Managers\CharacterManager\ActorIdentity;
use Chim\Managers\FactionManager\FactionCatalog;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use InvalidArgumentException;

final class NpcReader
{
    private const MAX_LIST = 500;
    private const MAX_NAME_LENGTH = 200;

    /**
     * Keeps the core service whose active playthrough every read uses.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly CoreService $core)
    {
    }

    /**
     * Returns the NPC's profile, or null when no NPC has this character id.
     *
     * rid is the game's id in the newest event of the active playthrough that names the NPC, or null. race and gender
     * are the game's own words for the first registered actor. isFollower means the NPC is in party(). isDead means
     * the game reported its death in the active playthrough.
     *
     * It also gives the authored profile texts personality, occupation, appearance and speechStyle ('' when
     * none is stored; appearance and speechStyle are the fields profiles()->update() writes), plugin
     * and basePlugin (the plugin of the placed reference and of the NPC's base record, the mod it comes from; null
     * when the game never sent them), tasks (the open reminder tasks the NPC holds in the active playthrough, oldest
     * first). chim stores no in-game AI package task, so none is given.
     *
     * isChild is true when the race the game sent at registration is a child race by the game's profile
     * (GameProfile::isChildRace(); in Skyrim its editor ID holds "Child"), false for another race, and null when the
     * game sent no race.
     *
     * isEssential tells whether the game marked the first registered actor essential when it last
     * registered it, or null when the game never said (an older game, or an NPC not registered since the upgrade).
     *
     * @return array{characterId: int, name: string, rid: string|null, race: string|null, gender: string|null,
     *     isFollower: bool, isDead: bool, profileId: int|null, bio: string, personality: string, occupation: string,
     *     appearance: string, speechStyle: string, skills: string, plugin: string|null, basePlugin: string|null, tasks: list<string>,
     *     isChild: bool|null,
     *     isEssential: bool|null}|null
     */
    public function get(int $characterId): ?array
    {
        Database::boot();
        $npc = $characterId < 1 ? null : Npc::findByCharacterId($characterId);
        if ($npc === null) {
            return null;
        }
        $actor = NpcActor::findByCharacterId($characterId)[0] ?? null;
        $playthrough = $this->core->playthrough();
        $rid = null;
        $dead = false;
        if ($playthrough !== null) {
            $seen = ContextEvent::findHappened($playthrough['id'], $playthrough['gamets'], $playthrough['gametm'], null, 1, null, $characterId)[0] ?? null;
            foreach ($seen?->getCharactersPresent() ?? [] as $present) {
                if (is_array($present) && ($present['character_id'] ?? null) === $characterId && is_string($present['rid'] ?? null)) {
                    $rid = $present['rid'];
                    break;
                }
            }
            $dead = ContextEventDAO::diedAfter($playthrough['id'], $characterId, 0, 0, $playthrough['gamets']);
        }
        $texts = $npc->getProfileTexts();
        $bio = $texts['bio'] ?? '';
        $tasks = $playthrough === null ? [] : NpcTaskDAO::remindersForPrompt($playthrough['id'], $characterId);

        return [
            'characterId' => $characterId,
            'name' => $npc->getCanonicalName(),
            'rid' => $rid,
            'race' => $actor?->getRace(),
            'gender' => $actor?->getGender(),
            'isFollower' => in_array($characterId, array_column($this->core->party(), 'characterId'), true),
            'isDead' => $dead,
            'profileId' => $npc->getProfileId(),
            'bio' => is_string($bio) ? $bio : '',
            'personality' => is_string($texts['personality'] ?? null) ? $texts['personality'] : '',
            'occupation' => is_string($texts['occupation'] ?? null) ? $texts['occupation'] : '',
            'appearance' => is_string($texts['appearance'] ?? null) ? $texts['appearance'] : '',
            'speechStyle' => is_string($texts['speech_style'] ?? null) ? $texts['speech_style'] : '',
            // Keep the published plugin response shape for older readers. Game skills are separate.
            'skills' => '',
            'plugin' => $actor?->getPlugin(),
            'basePlugin' => $actor?->getBasePlugin(),
            'tasks' => $tasks,
            'isChild' => ActorIdentity::isChildRace($actor?->getRace()),
            'isEssential' => $actor?->isEssential(),
        ];
    }

    /**
     * Returns the factions the game reported for the NPC when it last registered it, or [] when none are stored.
     *
     * Every membership is listed, hidden and secret ones too: name is the name chim shows (the user's, the shipped
     * one or the cleaned game name; '' when the faction has none), gameName the game's own, plugin and formId its
     * record, rank the NPC's rank, crime whether the NPC answers to it for crimes, vendor whether it is a trading
     * faction, and visibility who may hear of it in prompts: public, secret (only the NPC itself) or hidden (no one).
     *
     * @return list<array{name: string, gameName: string, plugin: string, formId: string, rank: int, crime: bool,
     *     vendor: bool, visibility: string}>
     */
    public function factions(int $characterId): array
    {
        if ($characterId < 1) {
            return [];
        }
        Database::boot();

        return array_map(static function (array $row): array {
            $faction = FactionCatalog::describe($row);

            return [
                'name' => $faction['label'],
                'gameName' => (string) $row['game_name'],
                'plugin' => (string) $row['plugin'],
                'formId' => (string) $row['local_formid'],
                'rank' => (int) $row['faction_rank'],
                'crime' => (bool) $row['is_crime'],
                'vendor' => $faction['vendor'],
                'visibility' => $faction['visibility'],
            ];
        }, Faction::findByCharacters([$characterId])[$characterId] ?? []);
    }

    /**
     * Returns the NPC's last known inventory, or null when the game never read it.
     *
     * The game reads the inventory of the NPC the player speaks to, once per line, and chim keeps the newest reading
     * (at most 64 stacks). items are {name, count, equipped}; gold is null when it was among the stacks left out;
     * truncated tells that stacks were left out; gamets is when it was read. It follows saves like the rest of the
     * NPC's game state, so it is as old as the last line spoken to the NPC in the loaded save.
     *
     * @return array{items: list<array{name: string, count: int, equipped: bool}>, gold: int|null, truncated: bool,
     *     gamets: int|null}|null
     */
    public function inventory(int $characterId): ?array
    {
        if ($characterId < 1) {
            return null;
        }
        Database::boot();
        $stored = Npc::findInventory($characterId);
        if ($stored === null || !is_array($stored['items'] ?? null)) {
            return null;
        }
        $items = [];
        foreach ($stored['items'] as $item) {
            if (is_array($item) && is_string($item['name'] ?? null)) {
                $items[] = ['name' => $item['name'], 'count' => (int) ($item['count'] ?? 0), 'equipped' => ($item['equipped'] ?? false) === true];
            }
        }

        return [
            'items' => $items,
            'gold' => is_int($stored['gold'] ?? null) ? $stored['gold'] : null,
            'truncated' => ($stored['truncated'] ?? false) === true,
            'gamets' => is_int($stored['gamets'] ?? null) ? $stored['gamets'] : null,
        ];
    }

    /**
     * Returns registered NPCs as {characterId, name}, ordered by name, then character id.
     *
     * $nameContains keeps the NPCs whose name holds it, ignoring case; '' lists every NPC. Use get() for a full profile.
     *
     * @return list<array{characterId: int, name: string}>
     * @throws InvalidArgumentException When $limit is not 1 to 500, $offset is negative or $nameContains is too long.
     */
    public function list(string $nameContains = '', int $limit = 100, int $offset = 0): array
    {
        if ($limit < 1 || $limit > self::MAX_LIST || $offset < 0) {
            throw new InvalidArgumentException('list() reads 1 to ' . self::MAX_LIST . ' NPCs from an offset of 0 or more.');
        }
        $nameContains = trim($nameContains);
        if (mb_strlen($nameContains) > self::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException('A name is at most ' . self::MAX_NAME_LENGTH . ' characters.');
        }
        Database::boot();

        return array_map(
            static fn (array $row): array => ['characterId' => $row['character_id'], 'name' => $row['canonical_name']],
            NpcDAO::listNames($nameContains, false, $limit, $offset)
        );
    }

    /**
     * Returns the profile of the NPC with this name, ignoring case, or null.
     *
     * Names are not unique: when several NPCs share it, the one with the lowest character id is returned.
     */
    public function byName(string $name): ?array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            return null;
        }
        Database::boot();
        $match = NpcDAO::listNames($name, true, 1, 0)[0] ?? null;

        return $match === null ? null : $this->get($match['character_id']);
    }

    /**
     * Returns the profile of the NPC the game knows by this 8-hex runtime id, or null.
     */
    public function byRid(string $rid): ?array
    {
        $parsed = RuntimeId::tryParse(strtoupper($rid));
        if ($parsed === null || $parsed->isPlayer()) {
            return null;
        }
        Database::boot();
        $resolved = RuntimeReferenceResolver::createDefault()->resolve(ActorReferenceResolver::REFERENCE_TYPE, $parsed->value);

        return $resolved->isResolved() && is_int($resolved->stableId) ? $this->get($resolved->stableId) : null;
    }
}
