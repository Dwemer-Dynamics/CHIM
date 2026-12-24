<?php

/**
 * Builds the roster the game's own Background Life page shows, for one load of the active playthrough.
 *
 * The game sends its playthrough and load session; the roster is read only
 * while that load is the one the server follows, checked before and after
 * the read. Each NPC row is a reduced copy of BglManager::overview(): its
 * modes, what Background Life has it do now, where and when it was last
 * seen, its map position and its last run, plus the actor references the
 * game uses to find it and read its live position. No free text the NPC
 * wrote (thoughts, letters, inceptions) is included. Nothing is written.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Core\Entities\System\NpcActor;
use Chim\Core\Entities\System\Playthrough;
use InvalidArgumentException;
use JsonException;
use stdClass;

final class BglGameRoster
{
    public const TYPE = 'bgl.game.roster';

    // The type and two UUIDs fit well within this.
    public const MAX_BODY_BYTES = 256;

    // Most NPCs one answer lists; the answer says when more were left out.
    public const MAX_NPCS = 200;

    // Most actor references listed per NPC.
    public const MAX_ACTORS = 4;

    // The only keys a request may have; all are required.
    private const KEYS = ['type', 'playthrough_id', 'session_id'];

    public const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /**
     * Uses the given Background Life manager for the roster overview.
     */
    public function __construct(private readonly BglManager $manager)
    {
    }

    /**
     * Creates the reader on the shared database set up by Database::boot().
     */
    public static function createDefault(): self
    {
        return new self(BglManager::createDefault());
    }

    /**
     * Reads one raw JSON body into the load it names, or refuses it.
     *
     * Unknown keys, missing keys, a wrong type and ids that are not
     * lowercase UUIDs are refused; the refusal never repeats a sent value.
     *
     * @return array{playthrough_id: string, session_id: string}
     * @throws InvalidArgumentException When the body is not an exact request.
     */
    public static function parseRequest(string $body): array
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('bad_request');
        }
        try {
            $decoded = json_decode($body, false, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('bad_request', 0, $exception);
        }
        if (!$decoded instanceof stdClass) {
            throw new InvalidArgumentException('bad_request');
        }
        $fields = get_object_vars($decoded);
        $keys = array_keys($fields);
        if (array_diff($keys, self::KEYS) !== [] || array_diff(self::KEYS, $keys) !== [] || $fields['type'] !== self::TYPE) {
            throw new InvalidArgumentException('bad_request');
        }
        foreach (['playthrough_id', 'session_id'] as $key) {
            if (!is_string($fields[$key]) || preg_match(self::UUID_PATTERN, $fields[$key]) !== 1) {
                throw new InvalidArgumentException('bad_request');
            }
        }

        return ['playthrough_id' => $fields['playthrough_id'], 'session_id' => $fields['session_id']];
    }

    /**
     * Returns the roster answer for the load, or null when it is not the load the server follows.
     *
     * The active session is read before and after the roster, so a save or
     * load that lands during the read refuses the answer instead of mixing games.
     *
     * @return array{type: string, playthrough_id: string, session_id: string, npcs: list<array<string, mixed>>, truncated: bool}|null
     */
    public function read(string $playthroughId, string $sessionId): ?array
    {
        if (!self::isActive($playthroughId, $sessionId)) {
            return null;
        }
        $overview = $this->manager->overview($playthroughId);
        $truncated = count($overview) > self::MAX_NPCS;
        $npcs = [];
        foreach (array_slice($overview, 0, self::MAX_NPCS) as $row) {
            $npcs[] = self::npc($row, NpcActor::findByCharacterId((int) $row['character_id']));
        }
        if (!self::isActive($playthroughId, $sessionId)) {
            return null;
        }

        return ['type' => self::TYPE, 'playthrough_id' => $playthroughId, 'session_id' => $sessionId, 'npcs' => $npcs, 'truncated' => $truncated];
    }

    /**
     * Returns one NPC row for the game from an overview row and the NPC's actors.
     *
     * state is "travel" or "stay" while Background Life drives the NPC there,
     * else "own": the same three states as the web page's map markers.
     *
     * @param array<string, mixed> $row A row of BglManager::overview().
     * @param list<NpcActor> $actors
     * @return array<string, mixed>
     */
    public static function npc(array $row, array $actors): array
    {
        $references = [];
        foreach (array_slice($actors, 0, self::MAX_ACTORS) as $actor) {
            $references[] = ['plugin' => $actor->getPlugin(), 'refid' => $actor->getRefId()];
        }
        $drive = is_array($row['drive'] ?? null) ? $row['drive'] : null;
        $state = 'own';
        if ($drive !== null) {
            $state = $drive['action'] === BglDrive::TRAVEL ? 'travel' : 'stay';
        }
        $seen = is_array($row['seen'] ?? null) ? $row['seen'] : null;
        $map = is_array($row['map'] ?? null) ? $row['map'] : null;
        $run = is_array($row['last_run'] ?? null) ? $row['last_run'] : null;

        return [
            'character_id' => (int) $row['character_id'],
            'name' => (string) $row['name'],
            'actors' => $references,
            'schedule' => (string) $row['schedule'],
            'control' => (string) $row['control'],
            'relation' => (string) $row['relation'],
            'state' => $state,
            'drive' => $drive === null ? null : [
                'action' => (string) $drive['action'],
                'place' => is_string($drive['place'] ?? null) ? $drive['place'] : null,
                'status' => (string) $drive['status'],
                'home' => (bool) ($drive['home'] ?? false),
                'intent' => is_string($drive['intent'] ?? null) ? $drive['intent'] : null,
            ],
            'place' => is_string($row['place'] ?? null) ? $row['place'] : null,
            'seen' => $seen === null ? null : [
                'date' => (string) $seen['date'],
                'time' => (string) $seen['time'],
                'gamets' => (int) $seen['gamets'],
                'near_player' => (bool) $seen['near_player'],
            ],
            'map' => $map === null ? null : [
                'skyrim' => (bool) $map['skyrim'],
                // The Background Life map that draws it (GET /bgl/maps), or null; the in-game map switches to it.
                'map_id' => is_string($map['map_id'] ?? null) ? $map['map_id'] : null,
                'x' => (float) $map['x'],
                'y' => (float) $map['y'],
                'interior' => (bool) $map['interior'],
            ],
            'last_run' => $run === null ? null : [
                'date' => (string) $run['date'],
                'time' => (string) $run['time'],
                'status' => (string) $run['status'],
                'trigger' => (string) $run['trigger'],
            ],
            'run_pending' => (bool) ($row['run_pending'] ?? false),
        ];
    }

    /**
     * Returns whether the playthrough and session are the load the server follows now.
     */
    public static function isActive(string $playthroughId, string $sessionId): bool
    {
        $active = Playthrough::findActiveSession();

        return $active !== null && $active['playthrough_id'] === $playthroughId && $active['session_id'] === $sessionId;
    }
}
