<?php

/**
 * Runs the server side of Background Life (BGL): the roster the game mirrors, and the positions of roster NPCs.
 *
 * Phase 1 only observes. The roster is read from each NPC's own bgl.enabled
 * setting, so it follows saves with the NPC row. The game sends its cosave
 * copy after a load; the server answers with its own list, which wins, and
 * says what differed. Positions come from package changes, from tracking
 * calls and from requests; each sample is stored as the game reported it and
 * resolved to a place by BglPositionResolver. See PLAN.md in this folder.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Core\Entities\System\BglHistory;
use Chim\Core\Entities\System\BglLedger;
use Chim\Core\Entities\System\BglPosition;
use Chim\Core\Entities\System\BglRun;
use Chim\Core\Entities\System\BglTask;
use Chim\Core\Entities\System\Location;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcActor;
use Chim\Core\Entities\System\GameFile;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\LocationManager\LocationTags;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Workers\BglLife\BglLifeWorker;
use DomainException;
use InvalidArgumentException;

final class BglManager
{
    public const SOURCES = ['package', 'request', 'rpc'];
    // How often a travelling driven NPC's position is due: a quarter of a game hour.
    public const TRAVEL_TRACK_GAMETS = 104167;
    // Most samples one request may carry.
    public const MAX_SAMPLES = 100;
    // Longest package procedure name kept.
    private const MAX_PROCEDURE_LENGTH = 64;
    // Most journal entries one read returns.
    public const MAX_JOURNAL = 200;
    // Longest thought the player may plant in an NPC (inception).
    public const MAX_INCEPTION = 500;
    // The worldspace the UI map draws: Skyrim's Tamriel. Walled cities and other worldspaces that use its map share it.
    public const SKYRIM_MAP_PLUGIN = 'skyrim.esm';
    public const SKYRIM_MAP_BASEID = '0000003C';

    private ?BglPositionResolver $positionResolver = null;

    /**
     * Uses the given reference resolver and settings.
     */
    public function __construct(
        private readonly RuntimeReferenceResolver $references,
        private readonly ConfigManager $config,
    ) {
    }

    /**
     * Creates the manager with the application's resolvers and settings.
     */
    public static function createDefault(): self
    {
        return new self(RuntimeReferenceResolver::createDefault(), new ConfigManager());
    }

    /**
     * Returns the roster: every BGL NPC with the actor references the game knows it by and its modes.
     *
     * @return list<array{character_id: int, name: string, actors: list<array{plugin: string, refid: string}>,
     *     schedule: string, control: string, relation: string}>
     */
    public function roster(): array
    {
        $roster = [];
        foreach (BglPosition::findRoster() as $npc) {
            $actors = [];
            foreach (NpcActor::findByCharacterId($npc['character_id']) as $actor) {
                $actors[] = ['plugin' => $actor->getPlugin(), 'refid' => $actor->getRefId()];
            }
            $roster[] = $npc + [
                'actors' => $actors,
                'schedule' => (string) $this->config->getForCharacter(ConfigManager::BGL_SCHEDULE, $npc['character_id']),
                'control' => (string) $this->config->getForCharacter(ConfigManager::BGL_CONTROL, $npc['character_id']),
                'relation' => (string) $this->config->getForCharacter(ConfigManager::BGL_RELATION, $npc['character_id']),
            ];
        }

        return $roster;
    }

    /**
     * Selects references to ask the game about. Position rows only prioritize candidates.
     * Admission still requires an actor-relative witness for the active load.
     *
     * @return list<int>
     */
    public function encounterCandidates(string $playthroughId, int $initiatorId): array
    {
        $consent = $this->config->valuesForCharacterNow(
            $initiatorId, ConfigManager::BGL_ENCOUNTER_INITIATE, ConfigManager::BGL_ENCOUNTER_PARTICIPATE,
        );
        if ($consent[ConfigManager::BGL_ENCOUNTER_INITIATE] !== true || $consent[ConfigManager::BGL_ENCOUNTER_PARTICIPATE] !== true) {
            return [];
        }
        $roster = array_column(BglPosition::findRoster(), 'character_id');
        if (!in_array($initiatorId, $roster, true)) {
            return [];
        }
        $positions = BglPosition::findLatest($playthroughId, $roster);
        $anchor = $positions[$initiatorId] ?? [];
        usort($roster, static function (int $left, int $right) use ($anchor, $positions): int {
            $rank = static function (int $id) use ($anchor, $positions): array {
                $row = $positions[$id] ?? [];
                $sameCell = isset($anchor['cell_plugin'], $anchor['cell_baseid'])
                    && ($row['cell_plugin'] ?? null) === $anchor['cell_plugin']
                    && ($row['cell_baseid'] ?? null) === $anchor['cell_baseid'];

                return [$sameCell ? 0 : 1, -(int) ($row['gamets'] ?? 0), $id];
            };

            return $rank($left) <=> $rank($right);
        });
        $candidates = [$initiatorId];
        foreach ($roster as $id) {
            if ($id !== $initiatorId && $this->config->valuesForCharacterNow($id, ConfigManager::BGL_ENCOUNTER_PARTICIPATE)[ConfigManager::BGL_ENCOUNTER_PARTICIPATE] === true
                && $this->encounterBindings([$id]) !== null
            ) {
                $candidates[] = $id;
                if (count($candidates) === BglEncounterBroker::MAX_ACTORS) {
                    break;
                }
            }
        }

        return count($candidates) > 1 ? $candidates : [];
    }

    /**
     * Resolves each encounter participant through the active load order in both directions.
     *
     * @param list<int> $characterIds
     * @return array<int, array{plugin: string, refid: string, rid: string}>|null
     */
    public function encounterBindings(array $characterIds): ?array
    {
        $bindings = [];
        foreach ($characterIds as $characterId) {
            if (isset($bindings[$characterId])) {
                return null;
            }
            $actors = NpcActor::findByCharacterId($characterId);
            if (count($actors) !== 1) {
                return null;
            }
            $refid = $actors[0]->getRefId();
            $plugin = GameFile::findByCanonicalName($actors[0]->getPlugin());
            if ($plugin === null || preg_match('/\A00[0-9A-F]{6}\z/', $refid) !== 1) {
                return null;
            }
            if ($plugin->isLight() && !str_starts_with($refid, '00000')) {
                return null;
            }
            $prefix = strtoupper($plugin->getFormidPrefix());
            $width = $plugin->isLight() ? 3 : 6;
            $rid = RuntimeId::tryParse($prefix . substr($refid, -$width));
            if ($rid === null || $rid->isRuntime() || $rid->isPlayer() || $rid->pluginPrefix() !== $prefix) {
                return null;
            }
            $resolved = $this->references->resolve(ActorReferenceResolver::REFERENCE_TYPE, $rid->value);
            if ($resolved->stableId !== $characterId || $resolved->formId?->plugin !== $plugin->getCanonicalName()) {
                return null;
            }
            $bindings[$characterId] = ['plugin' => $plugin->getCanonicalName(), 'refid' => $refid, 'rid' => $rid->value];
        }

        return $bindings;
    }

    /**
     * Compares the game's cosave copy of the roster with the server's, by plugin + refid.
     *
     * The server's roster wins; the differences are returned so the game can
     * fix its copy and the log can show what happened.
     *
     * @param mixed $mirror The npcs list the game sent: [{plugin, refid}, ...]; plugin is empty for a runtime actor.
     * @param list<array{actors: list<array{plugin: string, refid: string}>}> $roster
     * @return array{added: list<array{plugin: string, refid: string}>, removed: list<array{plugin: string, refid: string}>}
     */
    public function compareMirror(mixed $mirror, array $roster): array
    {
        if (!is_array($mirror) || !array_is_list($mirror)) {
            throw new InvalidArgumentException('npcs must be a list of {plugin, refid}.');
        }
        $key = static fn (string $plugin, string $refid): string => strtolower($plugin) . '|' . strtoupper($refid);
        $game = [];
        foreach ($mirror as $entry) {
            if (!is_array($entry) || !is_string($entry['plugin'] ?? null) || !is_string($entry['refid'] ?? null)
                || preg_match('/^[0-9A-Fa-f]{1,8}$/', $entry['refid']) !== 1) {
                // An actor created at run time has an empty plugin and its full rid as refid, as the server stores it.
                throw new InvalidArgumentException('Each roster entry needs a plugin name and a hexadecimal refid.');
            }
            $game[$key($entry['plugin'], $entry['refid'])] = ['plugin' => $entry['plugin'], 'refid' => strtoupper($entry['refid'])];
        }
        $server = [];
        foreach ($roster as $npc) {
            foreach ($npc['actors'] as $actor) {
                $server[$key($actor['plugin'], $actor['refid'])] = $actor;
            }
        }

        return [
            'added' => array_values(array_diff_key($server, $game)),
            'removed' => array_values(array_diff_key($game, $server)),
        ];
    }

    /**
     * Stores position samples of roster NPCs for the playthrough and returns what was stored and refused.
     *
     * Each sample is refused alone, with a reason, when it is malformed or
     * its actor is not a BGL NPC; the others are stored. $alsoAllowed names
     * NPCs off the roster whose samples are stored too (bgl-track's scheduled NPCs).
     *
     * @param mixed $samples The samples list of a bgl.positions request or of a tracking answer.
     * @param list<int> $alsoAllowed
     * @return array{stored: int, refused: list<array{index: int, reason: string}>, character_ids: list<int>}
     */
    public function recordPositions(string $playthroughId, string $source, mixed $samples, array $alsoAllowed = []): array
    {
        if (!in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException('source must be one of: ' . implode(', ', self::SOURCES) . '.');
        }
        if (!is_array($samples) || !array_is_list($samples) || count($samples) > self::MAX_SAMPLES) {
            throw new InvalidArgumentException('samples must be a list of at most ' . self::MAX_SAMPLES . ' samples.');
        }
        $rosterIds = [...array_column(BglPosition::findRoster(), 'character_id'), ...$alsoAllowed];

        $stored = 0;
        $refused = [];
        $characterIds = [];
        foreach ($samples as $index => $sample) {
            try {
                $row = $this->decodeSample($sample);
            } catch (InvalidArgumentException $exception) {
                $refused[] = ['index' => $index, 'reason' => $exception->getMessage()];
                continue;
            }
            if (!in_array($row['character_id'], $rosterIds, true)) {
                $refused[] = ['index' => $index, 'reason' => 'not_on_roster'];
                continue;
            }
            $row += ['playthrough_id' => $playthroughId, 'source' => $source];
            BglPosition::transactional(function () use ($row, $playthroughId): void {
                $previous = BglPosition::findPrevious($playthroughId, $row['character_id'], $row['gamets']);
                BglPosition::insert($row + $this->resolver()->resolve($row, $previous));
            });
            $stored++;
            $characterIds[] = $row['character_id'];
        }

        return ['stored' => $stored, 'refused' => $refused, 'character_ids' => array_values(array_unique($characterIds))];
    }

    /**
     * Checks one sample with the same field rules as recordPositions and returns its raw columns, before the place is resolved.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException The reason recordPositions would refuse that sample.
     */
    public function validatedPosition(mixed $sample): array
    {
        return $this->decodeSample($sample);
    }

    /**
     * Returns the catalog location of one position sample of any actor, roster or not, without storing it; null when it has none.
     *
     * The sample is checked with the same field rules as recordPositions, except that the actor need not be known to CHIM.
     */
    public function placeOfSample(mixed $sample): ?int
    {
        try {
            $row = $this->decodeSample($sample, false);
        } catch (InvalidArgumentException) {
            return null;
        }
        $place = $this->resolver()->resolve($row, null);

        return is_int($place['location_id'] ?? null) ? $place['location_id'] : null;
    }

    /**
     * Returns the roster NPCs whose newest position is older than their refresh age, oldest first.
     *
     * An NPC with no position at all is due first. Nothing is due before the
     * playthrough has a game time. Hourly tracking only shortens that NPC's
     * own age; it does not read the game and it does not apply before a game time exists.
     *
     * @return list<array{character_id: int, actors: list<array{plugin: string, refid: string}>}>
     */
    public function duePositions(string $playthroughId): array
    {
        $newest = BglPosition::findNewestGamets($playthroughId);
        if ($newest === null) {
            return [];
        }
        $roster = $this->roster();
        $latest = BglPosition::findLatest($playthroughId, array_column($roster, 'character_id'));
        $ages = $this->trackAges();

        $drive = null;
        $due = [];
        foreach ($roster as $npc) {
            if ($npc['actors'] === []) {
                continue;
            }
            $last = isset($latest[$npc['character_id']]) ? (int) $latest[$npc['character_id']]['gamets'] : null;
            $maxAge = $this->trackHours($npc['control'], $npc['character_id'], $ages)['effective'] * BglPositionResolver::GAMETS_PER_HOUR;
            // A driven NPC on its way somewhere is read every quarter game hour, so its arrival is seen soon after it happens.
            if ($npc['control'] === 'drive') {
                $state = ($drive ??= new BglDrive($this->config))->state($playthroughId, $npc['character_id']);
                if (($state['action'] ?? null) === BglDrive::TRAVEL && ($state['status'] ?? null) === BglHistory::EXECUTED) {
                    $maxAge = min($maxAge, self::TRAVEL_TRACK_GAMETS);
                }
            }
            if ($last === null || $newest - $last >= $maxAge) {
                $due[] = ['character_id' => $npc['character_id'], 'actors' => $npc['actors'], 'last' => $last ?? -1];
            }
        }
        usort($due, static fn (array $a, array $b): int => $a['last'] <=> $b['last']);

        return array_map(static fn (array $npc): array => ['character_id' => $npc['character_id'], 'actors' => $npc['actors']], $due);
    }

    /**
     * Returns the NPCs off the roster whose schedule the game runs now, or that are on a travel they agreed to in
     * conversation (BglDrive::isRequested()), and whose position is due, oldest first.
     *
     * An NPC counts while it has a live schedule execution row in the current
     * load, or while its drive state is such a travel. It is due with no sample, with one older than the trip's start,
     * or with one older than a quarter game hour while travelling and one game
     * hour while staying. Ages are measured like duePositions, so a paused game costs nothing.
     *
     * @return list<array{character_id: int, actors: list<array{plugin: string, refid: string}>, scheduled: true}>
     */
    public function dueScheduledPositions(string $playthroughId): array
    {
        $newest = BglPosition::findNewestGamets($playthroughId);
        if ($newest === null) {
            return [];
        }
        $rosterIds = array_column(BglPosition::findRoster(), 'character_id');
        $running = array_values(array_filter(
            [...BglPosition::findScheduledActors($playthroughId), ...$this->requestedTravellers($playthroughId)],
            static fn (array $row): bool => !in_array($row['character_id'], $rosterIds, true)
        ));
        // An NPC on both lists is asked for once.
        $running = array_values(array_column($running, null, 'character_id'));
        $latest = BglPosition::findLatest($playthroughId, array_column($running, 'character_id'));

        $due = [];
        foreach ($running as $row) {
            $last = isset($latest[$row['character_id']]) ? (int) $latest[$row['character_id']]['gamets'] : null;
            $maxAge = str_starts_with($row['phase'], 'travel') ? self::TRAVEL_TRACK_GAMETS : BglPositionResolver::GAMETS_PER_HOUR;
            if ($last === null || $last < $row['travel_starts_at'] || $newest - $last >= $maxAge) {
                $due[] = ['character_id' => $row['character_id'], 'actors' => [['plugin' => $row['plugin'], 'refid' => $row['refid']]],
                    'scheduled' => true, 'last' => $last ?? -1];
            }
        }
        usort($due, static fn (array $a, array $b): int => $a['last'] <=> $b['last']);

        return array_map(static function (array $npc): array {
            unset($npc['last']);
            return $npc;
        }, $due);
    }

    /**
     * Returns the NPCs on a travel they agreed to in conversation, in the shape of BglPosition::findScheduledActors().
     *
     * @return list<array{character_id: int, plugin: string, refid: string, phase: string, travel_starts_at: int}>
     */
    private function requestedTravellers(string $playthroughId): array
    {
        $travellers = [];
        $states = BglHistory::findLatest($playthroughId, [BglDrive::TRAVEL, BglDrive::STAY, BglDrive::RELEASE],
            [BglHistory::PROPOSED, BglHistory::EXECUTED]);
        foreach ($states as $characterId => $state) {
            if ($state['status'] !== BglHistory::EXECUTED || !BglDrive::isRequested($state)) {
                continue;
            }
            $actor = NpcActor::findByCharacterId($characterId)[0] ?? null;
            if ($actor !== null) {
                $travellers[] = ['character_id' => $characterId, 'plugin' => $actor->getPlugin(), 'refid' => $actor->getRefId(),
                    'phase' => BglDrive::TRAVEL, 'travel_starts_at' => (int) ($state['args']['started_gamets'] ?? $state['gamets'])];
            }
        }

        return $travellers;
    }

    /**
     * Queues a run of a roster NPC now, ignoring its period and the player's presence (the UI's Run now).
     *
     * A second request while one is pending returns the pending task. The
     * bgl-life worker carries it out on its next pass, within the LLM budget.
     *
     * @return array{task_id: int, created: bool}
     * @throws DomainException not_on_roster, or no_game_time before the playthrough has any event.
     */
    public function requestRun(string $playthroughId, int $characterId): array
    {
        if (!in_array($characterId, array_column(BglPosition::findRoster(), 'character_id'), true)) {
            throw new DomainException('not_on_roster');
        }
        $moment = BglRun::findNewestMoment($playthroughId);
        if ($moment === null) {
            throw new DomainException('no_game_time');
        }
        $task = BglTask::addManualRun($playthroughId, $characterId, $moment['gamets']);

        return ['task_id' => $task['id'], 'created' => $task['created']];
    }

    /**
     * Queues one letter from a roster NPC whose Send Letters setting is on. The next bgl-life pass writes it; nothing is delivered in game.
     *
     * A second request while one is pending returns that task. A pending Run now is a different task and is left alone.
     * The letter stays delivery stored, with a null recipient, which means the player.
     *
     * @return array{task_id: int, created: bool}
     * @throws DomainException not_on_roster, may_not_write when its Send Letters setting is off, or no_game_time.
     */
    public function requestLetter(string $playthroughId, int $characterId): array
    {
        if (!in_array($characterId, array_column(BglPosition::findRoster(), 'character_id'), true)) {
            throw new DomainException('not_on_roster');
        }
        $schedule = (string) $this->config->getForCharacter(ConfigManager::BGL_SCHEDULE, $characterId);
        $relation = (string) $this->config->getForCharacter(ConfigManager::BGL_RELATION, $characterId);
        // bgl.letters is per NPC and on when unset. Off refuses a new request; a pending Run now is untouched.
        if (!BglLifeWorker::mayWrite($schedule, $relation)
            || $this->config->getForCharacter(ConfigManager::BGL_LETTERS, $characterId) !== true) {
            throw new DomainException('may_not_write');
        }
        $moment = BglRun::findNewestMoment($playthroughId);
        if ($moment === null) {
            throw new DomainException('no_game_time');
        }
        $task = BglTask::addLetterRequest($playthroughId, $characterId, $moment['gamets']);

        return ['task_id' => $task['id'], 'created' => $task['created']];
    }

    /**
     * Plants a thought in a roster NPC (inception) and queues a run now, so its next thought and action follow it.
     *
     * The thought replaces a pending one of the same NPC. The run that uses
     * it marks it done; an invalid answer leaves it pending for the next run.
     * Like a Run now, the run ignores the period and the player's presence.
     *
     * @return array{inception_id: int, task_id: int}
     * @throws InvalidArgumentException When the text is empty or longer than MAX_INCEPTION characters.
     * @throws DomainException not_on_roster, or no_game_time before the playthrough has any event.
     */
    public function requestInception(string $playthroughId, int $characterId, string $text): array
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '' || mb_strlen($text) > self::MAX_INCEPTION) {
            throw new InvalidArgumentException('The thought must be 1 to ' . self::MAX_INCEPTION . ' characters.');
        }
        $run = $this->requestRun($playthroughId, $characterId);
        $moment = BglRun::findNewestMoment($playthroughId);
        $inceptionId = BglTask::addInception($playthroughId, $characterId, (int) ($moment['gamets'] ?? 0), $text);

        return ['inception_id' => $inceptionId, 'task_id' => $run['task_id']];
    }

    /**
     * Returns the custom locations Background Life can send NPCs to, placed on Skyrim's map, for the map view.
     *
     * Those typed City, Town or Home on the Locations page that the playthrough
     * sees (shared ones and its own), are not hidden from prompts and have a
     * position on Skyrim's map. x and y are in Tamriel units.
     *
     * @return list<array{location_id: int, name: string, kind: string, tags: list<string>, x: float, y: float}>
     */
    public function mapPlaces(string $playthroughId): array
    {
        $skyrimMap = Location::findMapWorldspaceId(self::SKYRIM_MAP_PLUGIN, self::SKYRIM_MAP_BASEID);
        if ($skyrimMap === null) {
            return [];
        }
        $places = [];
        foreach (Location::allLocations() as $row) {
            if ($row['kind'] === Location::KIND_GAME || $row['hidden'] || $row['map_worldspace_id'] !== $skyrimMap
                || $row['map_x'] === null || $row['map_y'] === null
                || ($row['kind'] === Location::KIND_PLAYER && $row['playthrough_id'] !== $playthroughId)
                || array_intersect(LocationTags::BGL_PLACE_TAGS, $row['tags']) === []) {
                continue;
            }
            $places[] = ['location_id' => $row['location_id'], 'name' => $row['name'], 'kind' => $row['kind'], 'tags' => $row['tags'],
                'x' => $row['map_x'], 'y' => $row['map_y']];
        }

        return $places;
    }

    /**
     * Returns the location catalog drawn on one Background Life map: every place the playthrough sees on that map
     * worldspace, and every hold when the map draws hold regions.
     *
     * Game locations, curated ones and this playthrough's own custom places,
     * not hidden from prompts. own is true when the place has a position of its
     * own, false when it took its parent's (position_source parent), such as a
     * house that has markers only inside and no outside door. A hold is listed
     * even without a position, so the map can name it. Nothing is written.
     *
     * @param ?int $mapWorldspaceId The map worldspace (BglMapRegistry worldspace_id); null lists nothing.
     * @param bool $withHolds List the holds without a position too (maps with hold regions).
     * map_icon is the game's map icon of the place's map marker (an enabled one first, then by Location::mapIconRank), or null.
     * discovered says whether the player has been to the place, or to a place it lies in (core_location_visited). It is
     * left out when bgl.map_reveal_all is on, or while the game has reported no visit for the playthrough, so the map
     * then shows every place.
     *
     * @return list<array{id: int, name: string, tags: list<string>, parent: ?int, hold: ?int, x: ?float, y: ?float, own: bool, map_icon: ?int}>
     */
    public function mapCatalog(string $playthroughId, ?int $mapWorldspaceId, bool $withHolds = true): array
    {
        if ($mapWorldspaceId === null) {
            return [];
        }
        $rows = array_values(array_filter(Location::allLocations(), static fn (array $row): bool => !$row['hidden']
            && ($row['kind'] !== Location::KIND_PLAYER || $row['playthrough_id'] === $playthroughId)));
        $holds = $withHolds ? array_fill_keys(array_filter(array_column($rows, 'hold_location_id'), 'is_int'), true) : [];
        $icons = [];
        foreach (Location::allMarkersByLocation() as $locationId => $markers) {
            $best = null;
            foreach ($markers as $marker) {
                if ($marker['marker_type'] !== 'map_marker' || $marker['map_icon'] === null) {
                    continue;
                }
                // Enabled before disabled, then the city icon before a town, castle or the city's stables; stored order breaks ties.
                $key = [$marker['disabled'] ? 1 : 0, Location::mapIconRank($marker['map_icon'])];
                if ($best === null || $key < $best[0]) {
                    $best = [$key, $marker['map_icon']];
                }
            }
            if ($best !== null) {
                $icons[$locationId] = $best[1];
            }
        }
        $places = [];
        foreach ($rows as $row) {
            $id = $row['location_id'];
            $onMap = $row['map_worldspace_id'] === $mapWorldspaceId && $row['map_x'] !== null && $row['map_y'] !== null;
            if (!$onMap && !isset($holds[$id])) {
                continue;
            }
            $places[] = [
                'id' => $id,
                'name' => $row['name'],
                'tags' => $row['tags'],
                'parent' => $row['parent_location_id'],
                'hold' => isset($holds[$id]) ? $id : ($withHolds ? $row['hold_location_id'] : null),
                'x' => $onMap ? round((float) $row['map_x']) : null,
                'y' => $onMap ? round((float) $row['map_y']) : null,
                'own' => $onMap && !in_array($row['position_source'], ['parent', 'none'], true),
                'map_icon' => $icons[$id] ?? null,
            ];
        }
        $found = $this->discovered($playthroughId, array_column($places, 'id'));
        if ($found === null) {
            return $places;
        }
        foreach ($places as &$place) {
            $place['discovered'] = $place['hold'] === $place['id'] || $found[$place['id']];
        }
        unset($place);

        return $places;
    }

    /**
     * Says which of the places the player has discovered: been to it, or to any place it lies in (a house in Whiterun).
     *
     * Returns null when every place counts as discovered: bgl.map_reveal_all
     * is on, or the game has reported no visit for the playthrough yet.
     *
     * @param list<int> $locationIds
     * @return array<int, bool>|null
     */
    public function discovered(string $playthroughId, array $locationIds): ?array
    {
        $visited = $this->config->get(ConfigManager::BGL_MAP_REVEAL_ALL) === true ? [] : array_fill_keys(Location::visitedIds($playthroughId), true);
        if ($visited === []) {
            return null;
        }
        $rows = array_filter(Location::allLocations(), static fn (array $row): bool => !$row['hidden']
            && ($row['kind'] !== Location::KIND_PLAYER || $row['playthrough_id'] === $playthroughId));
        $parents = array_column($rows, 'parent_location_id', 'location_id');
        $found = [];
        foreach ($locationIds as $locationId) {
            $id = $locationId;
            $found[$locationId] = false;
            for ($depth = 0; $depth < 16 && $id !== null; $depth++) {
                if (isset($visited[$id])) {
                    $found[$locationId] = true;
                    break;
                }
                $id = $parents[$id] ?? null;
            }
        }

        return $found;
    }

    /**
     * Describes each roster NPC for the UI: its modes, where it was last seen, its last run, whether Run now waits, its economy and drive state, and its position refresh ages.
     *
     * @return list<array<string, mixed>>
     */
    public function overview(string $playthroughId): array
    {
        $roster = $this->roster();
        $ids = array_column($roster, 'character_id');
        $positions = BglPosition::findLatest($playthroughId, $ids);
        $runs = BglRun::findLast($playthroughId, $ids);
        $pending = array_column(BglTask::findPendingManualRuns($playthroughId), 'character_id');
        $pendingLetters = array_fill_keys(array_column(BglTask::findPendingLetterRequests($playthroughId), 'character_id'), true);
        $inceptions = BglTask::findPendingInceptions($playthroughId);
        $moment = BglRun::findNewestMoment($playthroughId);
        $suspended = $moment === null ? [] : BglLedger::findSuspended($playthroughId, $ids, $moment['gamets'] - BglEconomy::DAY_GAMETS);
        $drives = BglHistory::findLatest($playthroughId, [BglDrive::TRAVEL, BglDrive::STAY, BglDrive::RELEASE], [BglHistory::PROPOSED, BglHistory::EXECUTED]);
        $skyrimMap = Location::findMapWorldspaceId(self::SKYRIM_MAP_PLUGIN, self::SKYRIM_MAP_BASEID);
        $maps = new BglMapRegistry();
        $ages = $this->trackAges();
        $routes = new BglRoutes();
        $overview = [];
        foreach ($roster as $npc) {
            $id = $npc['character_id'];
            $position = $positions[$id] ?? null;
            $locationId = isset($position['location_id']) ? (int) $position['location_id'] : null;
            $run = $runs[$id] ?? null;
            $trackHours = $this->trackHours($npc['control'], $id, $ages);
            $overview[] = [
                'character_id' => $id,
                'name' => $npc['name'],
                'schedule' => $npc['schedule'],
                'control' => $npc['control'],
                'relation' => $npc['relation'],
                'place' => $locationId === null ? null : (Location::findRow($locationId)['name'] ?? null),
                // The catalog place the newest position resolved to (the map pins the NPC at its door), or null.
                'location_id' => $locationId,
                'seen' => $position === null ? null : WorldManager::clock((int) $position['gamets']) + [
                    'gamets' => (int) $position['gamets'],
                    'near_player' => in_array($position['loaded'], [true, 1, 't', '1', 'true'], true),
                ],
                // Where the newest position is on a map: x and y in game units, whether that map is Skyrim's, and the
                // id of the Background Life map that draws it (BglMapRegistry), or null when none does.
                'map' => self::mapPosition($position, $skyrimMap, $maps),
                // The AI package the game said the NPC was running at that sample; CHIM.esp packages are Background Life's own.
                'package' => self::packageOf($position),
                'last_run' => $run === null ? null : WorldManager::clock($run['gamets']) + $run,
                'run_pending' => in_array($id, $pending, true),
                // Any roster NPC (BglLifeWorker::mayWrite). letter_consent is this NPC's bgl.letters, true when unset.
                'may_write' => BglLifeWorker::mayWrite($npc['schedule'], $npc['relation']),
                'letter_consent' => $this->config->getForCharacter(ConfigManager::BGL_LETTERS, $id) === true,
                'letter_pending' => isset($pendingLetters[$id]),
                // The thought planted with Inception that the next run follows, or null.
                'inception' => isset($inceptions[$id]) ? $inceptions[$id]['text'] : null,
                'economy' => (string) $this->config->getForCharacter(ConfigManager::BGL_ECONOMY, $id),
                'job' => (string) $this->config->getForCharacter(ConfigManager::BGL_JOB, $id),
                // Nominal is the observed or driven age. Effective is that age after this NPC's hourly cap.
                'track_hours' => $trackHours['nominal'],
                'track_hours_effective' => $trackHours['effective'],
                // The anomaly guard stopped the NPC's trading during the last game day.
                'trading_suspended' => in_array($id, $suspended, true),
                // Drive mode: what the server has the NPC do now (travel or stay, and where), or null when nothing.
                'drive' => isset($drives[$id]) && $drives[$id]['action'] !== BglDrive::RELEASE
                    ? ['action' => $drives[$id]['action'], 'place' => $drives[$id]['args']['place'] ?? null, 'status' => $drives[$id]['status'],
                        'home' => !empty($drives[$id]['args']['return_home']),
                        'intent' => $drives[$id]['action'] === BglDrive::STAY ? BglNeeds::activityOf($drives[$id]) : null,
                        // The line of a travel's navmesh route on the map, [[x, y], ...] from start to destination, or null.
                        'route' => self::routeOf($drives[$id], $routes)] : null,
            ];
        }

        return $overview;
    }

    /**
     * Returns the cached route line of an executed travel that started on a navmesh route, or null.
     *
     * @param array<string, mixed> $drive A row of BglHistory::findLatest().
     * @return list<array{0: int, 1: int}>|null
     */
    private static function routeOf(array $drive, BglRoutes $routes): ?array
    {
        $from = $drive['args']['route_from_location_id'] ?? null;
        $to = $drive['args']['location_id'] ?? null;
        if ($drive['action'] !== BglDrive::TRAVEL || $drive['status'] !== BglHistory::EXECUTED || !is_int($from) || !is_int($to)) {
            return null;
        }

        return $routes->cachedPoints($from, $to);
    }

    /**
     * Returns where a position is on a map, or null when it has none.
     *
     * Outdoors the map position is the sample's own x and y; indoors it is
     * the map position of the resolved location (BglPositionResolver), so an
     * NPC inside a house is drawn at its town.
     *
     * @param array<string, mixed>|null $position A row of BglPosition::findLatest().
     * @return array{skyrim: bool, map_id: ?string, x: float, y: float, interior: bool, confidence: string}|null
     */
    public static function mapPosition(?array $position, ?int $skyrimMap, BglMapRegistry $maps): ?array
    {
        if ($position === null || $position['map_worldspace_id'] === null || $position['map_x'] === null || $position['map_y'] === null) {
            return null;
        }

        return [
            'skyrim' => $skyrimMap !== null && (int) $position['map_worldspace_id'] === $skyrimMap,
            'map_id' => $maps->idForWorldspace((int) $position['map_worldspace_id']),
            'x' => (float) $position['map_x'],
            'y' => (float) $position['map_y'],
            'interior' => in_array($position['interior'], [true, 1, 't', '1', 'true'], true),
            'confidence' => (string) $position['confidence'],
        ];
    }

    /**
     * Returns the package of a position row for the UI: procedure, plugin, local FormID, its target and whether it is Background Life's.
     *
     * @param array<string, mixed>|null $position
     * @return array{procedure: ?string, editor_id: ?string, plugin: ?string, baseid: ?string, target_plugin: ?string, target_baseid: ?string, bgl: bool}|null
     */
    private static function packageOf(?array $position): ?array
    {
        $package = is_array($position['package'] ?? null) ? $position['package'] : null;
        if ($package === null) {
            return null;
        }
        $text = static fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;

        return [
            'procedure' => $text($package['procedure'] ?? null),
            'editor_id' => $text($package['editor_id'] ?? null),
            'plugin' => $text($package['plugin'] ?? null),
            'baseid' => $text($package['baseid'] ?? null),
            'target_plugin' => $text($package['target_plugin'] ?? null),
            'target_baseid' => $text($package['target_baseid'] ?? null),
            'bgl' => strtolower((string) ($package['plugin'] ?? '')) === 'chim.esp',
        ];
    }

    /**
     * Returns the playthrough's thoughts, diary entries, letters and deals, newest first, with names and in-game dates.
     *
     * A deal (a ledger row) gets its text from BglEconomy::describe(), a move (a drive row of the log) from BglDrive::describe().
     *
     * @return list<array<string, mixed>>
     */
    public function journal(string $playthroughId, ?int $characterId, int $limit): array
    {
        $names = array_column(BglPosition::findRoster(), 'name', 'character_id');
        $entries = BglRun::findJournal($playthroughId, $characterId, max(1, min(self::MAX_JOURNAL, $limit)));
        foreach ($entries as &$entry) {
            $clock = WorldManager::clock($entry['gamets']);
            $entry['date'] = $clock['date'];
            $entry['time'] = $clock['time'];
            $entry['name'] = $entry['character_id'] === null ? null
                : ($names[$entry['character_id']] ?? Npc::findByCharacterId($entry['character_id'])?->getCanonicalName());
            if ($entry['kind'] === 'deal') {
                $merchant = ($entry['merchant_character_id'] ?? null) === null ? null
                    : ($names[$entry['merchant_character_id']] ?? Npc::findByCharacterId($entry['merchant_character_id'])?->getCanonicalName());
                $entry['text'] = BglEconomy::describe($entry, $entry['name'] ?? 'Someone', $merchant);
            } elseif ($entry['kind'] === 'move') {
                $entry['text'] = BglDrive::describe($entry, $entry['name'] ?? 'Someone');
            } elseif ($entry['kind'] === 'letter' && $entry['recipient_character_id'] !== null) {
                // A letter the player wrote: the NPC it went to, by name.
                $entry['recipient_name'] = $names[$entry['recipient_character_id']]
                    ?? Npc::findByCharacterId($entry['recipient_character_id'])?->getCanonicalName();
            }
        }
        unset($entry);

        return $entries;
    }

    /**
     * Checks one raw sample and decodes its runtime IDs to stable references.
     *
     * @return array<string, mixed> The raw columns of core_bgl_position plus character_id.
     */
    private function decodeSample(mixed $sample, bool $knownActor = true): array
    {
        if (!is_array($sample)) {
            throw new InvalidArgumentException('not_an_object');
        }
        $actor = $this->references->resolve(ActorReferenceResolver::REFERENCE_TYPE, $sample['rid'] ?? null);
        $resolved = $actor->isResolved() && is_int($actor->stableId);
        if ($knownActor && !$resolved) {
            throw new InvalidArgumentException('unknown_actor');
        }
        if (!is_int($sample['gamets'] ?? null) || $sample['gamets'] < 0) {
            throw new InvalidArgumentException('invalid_gamets');
        }
        foreach (['x', 'y', 'z'] as $axis) {
            if (!is_int($sample[$axis] ?? null) && !is_float($sample[$axis] ?? null) || !is_finite((float) $sample[$axis])) {
                throw new InvalidArgumentException('invalid_position');
            }
        }
        $interior = ($sample['interior'] ?? false) === true;
        $worldspace = $this->decodeOptional($sample['worldspace_rid'] ?? null, 'invalid_worldspace');
        if (!$interior && $worldspace === null) {
            throw new InvalidArgumentException('missing_worldspace');
        }
        $cell = $this->decodeOptional($sample['cell_rid'] ?? null, 'invalid_cell');
        $location = $this->decodeOptional($sample['location_rid'] ?? null, 'invalid_location');

        return [
            'character_id' => $resolved ? $actor->stableId : null,
            'gamets' => $sample['gamets'],
            'loaded' => ($sample['loaded'] ?? false) === true,
            'interior' => $interior,
            'worldspace_plugin' => $worldspace[0] ?? null,
            'worldspace_baseid' => $worldspace[1] ?? null,
            'cell_plugin' => $cell[0] ?? null,
            'cell_baseid' => $cell[1] ?? null,
            'x' => (float) $sample['x'],
            'y' => (float) $sample['y'],
            'z' => (float) $sample['z'],
            'reported_location_plugin' => $location[0] ?? null,
            'reported_location_baseid' => $location[1] ?? null,
            'package' => $this->decodePackage($sample['package'] ?? null),
        ];
    }

    /**
     * Decodes an optional rid to [plugin, local FormID]; null stays null, an invalid one is refused.
     *
     * A runtime (FF) form has no stable reference and is treated as unknown.
     *
     * @return array{0: string, 1: string}|null
     */
    private function decodeOptional(mixed $rid, string $reason): ?array
    {
        if ($rid === null) {
            return null;
        }
        if (!is_string($rid)) {
            throw new InvalidArgumentException($reason);
        }
        $formId = $this->references->decode($rid);

        return $formId === null ? null : [$formId->plugin, $formId->baseId];
    }

    /**
     * Keeps the package fields the map and later phases need, decoded where they are references.
     *
     * @return array{plugin: ?string, baseid: ?string, procedure: ?string, editor_id: ?string, target_plugin: ?string, target_baseid: ?string}|null
     */
    private function decodePackage(mixed $package): ?array
    {
        if ($package === null) {
            return null;
        }
        if (!is_array($package)) {
            throw new InvalidArgumentException('invalid_package');
        }
        $form = $this->decodeOptional($package['rid'] ?? null, 'invalid_package');
        $target = $this->decodeOptional($package['target_rid'] ?? null, 'invalid_package');
        $procedure = $package['procedure'] ?? null;
        if ($procedure !== null && (!is_string($procedure) || preg_match('/^[A-Za-z][A-Za-z0-9 _-]*$/', $procedure) !== 1)) {
            throw new InvalidArgumentException('invalid_package');
        }

        // The package's EditorID, when the game knows one; anything else is dropped rather than refusing the sample.
        $editorId = is_string($package['editor_id'] ?? null) && preg_match('/^[A-Za-z0-9_]{1,128}$/', $package['editor_id']) === 1
            ? $package['editor_id'] : null;

        return [
            'plugin' => $form[0] ?? null,
            'baseid' => $form[1] ?? null,
            'procedure' => $procedure === null ? null : substr($procedure, 0, self::MAX_PROCEDURE_LENGTH),
            'editor_id' => $editorId,
            'target_plugin' => $target[0] ?? null,
            'target_baseid' => $target[1] ?? null,
        ];
    }

    /**
     * Returns the global observed and driven refresh ages, in game hours.
     *
     * @return array{observe: int, drive: int}
     */
    private function trackAges(): array
    {
        return [
            'observe' => (int) $this->config->get(ConfigManager::BGL_TRACK_MAX_AGE_HOURS),
            'drive' => (int) $this->config->get(ConfigManager::BGL_TRACK_DRIVE_MAX_AGE_HOURS),
        ];
    }

    /**
     * Returns the game hours before this NPC's position is due again, and the same hours after hourly tracking.
     *
     * The nominal age is the observed or driven refresh. This NPC's own
     * bgl.track.hourly, off unless set on the NPC, caps that age at one game
     * hour and never lengthens a shorter one.
     *
     * @param array{observe: int, drive: int} $ages
     * @return array{nominal: int, effective: int}
     */
    private function trackHours(string $control, int $characterId, array $ages): array
    {
        $nominal = $control === 'drive' ? $ages['drive'] : $ages['observe'];
        $hourly = $this->config->getForCharacter(ConfigManager::BGL_TRACK_HOURLY, $characterId) === true;

        return ['nominal' => $nominal, 'effective' => $hourly ? min($nominal, 1) : $nominal];
    }

    /**
     * Builds the position resolver from the location catalog once per manager.
     */
    private function resolver(): BglPositionResolver
    {
        return $this->positionResolver ??= new BglPositionResolver(Location::allWorldspaces(), Location::allLocations());
    }
}
