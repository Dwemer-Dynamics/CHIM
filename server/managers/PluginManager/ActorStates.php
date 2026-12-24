<?php

/**
 * The short public facts the game sets about actors with CHIM_API.SetActorState, for one load session.
 *
 * The game posts each fact on /api/v1/plugins/actor-state, keyed by the
 * actor's runtime id and <plugin id>.<name>, with a lifetime of 1 to 3600
 * seconds; empty text removes it. When an NPC answers the player, the live
 * facts about the actors near it become their nearby_actors rows' custom
 * state, exactly as a plugin's withNearbyActorCustomState() would set
 * them, so the same bounds, exclusions and hook rules apply.
 *
 * The player takes facts too (rid 00000014, or "player"). They
 * are not a nearby actors row: playerFacts() hands them to the answering NPC's
 * prompt as the player_state section, after player_identity.
 *
 * A lifetime of 0 keeps the fact until the plugin clears it, for the whole
 * playthrough (core_plugin_actor_fact), so it is still there after a game load.
 * Reads return the session's timed facts and the playthrough's kept facts together.
 * clearForAll() removes one key from every actor at once, so a
 * load script can drop what an older save no longer supports and publish again.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Dao\PluginGameDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\GameFile;
use Chim\Lib\Logger;
use Chim\Managers\ContextManager\NearbyActorCustomState;
use Chim\Managers\ReferenceResolver\RuntimeId;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

final class ActorStates
{
    // <plugin id>.<name>, as the game checks it.
    public const KEY_PATTERN = '/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\.[a-z][a-z0-9_]{0,31}\z/';
    public const MAX_TTL_SECONDS = 3600;
    // Facts of one actor under several keys are joined with this, while the line still fits.
    private const JOIN = ' ';
    // The prompt section of the player's facts, the core section it follows, and its first line.
    public const PLAYER_SECTION = 'player_state';
    public const PLAYER_SECTION_AFTER = 'player_identity';
    private const PLAYER_SECTION_HEAD = 'Short public facts about the player right now, as the game sees them:';
    // The game's word for the player, beside rid 00000014.
    private const PLAYER = 'player';

    /**
     * Returns the canonical runtime id of an actor the game named, or null when it names none.
     *
     * Accepts a rid string ("player" is the player's 00000014), or {plugin, refid} as GameRpc calls name actors:
     * plugin "" means refid is the full runtime id; otherwise the plugin's current load order prefix replaces the
     * refid's leading digits.
     */
    public static function ridOf(mixed $rid, mixed $actor): ?string
    {
        if ($rid === self::PLAYER) {
            return RuntimeId::PLAYER;
        }
        if ($rid !== null) {
            return RuntimeId::tryParse($rid)?->value;
        }
        if (!is_array($actor) || !is_string($actor['plugin'] ?? null) || !is_string($actor['refid'] ?? null)) {
            return null;
        }
        $local = RuntimeId::tryParse($actor['refid']);
        if ($local === null) {
            return null;
        }
        if ($actor['plugin'] === '') {
            return $local->value;
        }
        Database::boot();
        $plugin = GameFile::findByReportedName($actor['plugin'])[0] ?? null;
        if ($plugin === null) {
            return null;
        }
        $prefix = strtoupper($plugin->getFormidPrefix());
        $parsed = RuntimeId::tryParse($prefix . substr($local->value, strlen($prefix)));

        return $parsed === null || $parsed->isPlayer() ? null : $parsed->value;
    }

    /**
     * Stores, replaces or (with blank text) removes one fact: for a load session, or with a lifetime of 0 for the
     * playthrough until it is cleared. A removal clears both kinds.
     *
     * @throws InvalidArgumentException When the key, text or lifetime is not allowed.
     */
    public static function set(string $playthroughId, string $sessionId, string $rid, string $key, string $text, int $ttlSeconds): void
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException('key must be <plugin id>.<name>.');
        }
        Database::boot();
        if (NearbyActorCustomState::isBlank($text)) {
            PluginGameDAO::clearActorState($playthroughId, $sessionId, $rid, $key);
            return;
        }
        $line = NearbyActorCustomState::line($text);
        if ($line === '' || $ttlSeconds < 0 || $ttlSeconds > self::MAX_TTL_SECONDS) {
            throw new InvalidArgumentException('text must be 1-' . NearbyActorCustomState::MAX_CHARS . ' characters and ttl_seconds 0-'
                . self::MAX_TTL_SECONDS . ' (0 keeps it until cleared).');
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($ttlSeconds === 0) {
            PluginGameDAO::setActorFact($playthroughId, $sessionId, $rid, $key, $line, $now);
            return;
        }
        PluginGameDAO::clearActorState($playthroughId, $sessionId, $rid, $key);
        PluginGameDAO::setActorState($playthroughId, $sessionId, $rid, $key, $line, $now->modify("+{$ttlSeconds} seconds"), $now);
    }

    /**
     * Removes one key from every actor of the playthrough: the load session's timed facts and the kept ones.
     * Returns how many facts were removed.
     *
     * @throws InvalidArgumentException When the key is not <plugin id>.<name>.
     */
    public static function clearForAll(string $playthroughId, string $sessionId, string $key): int
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException('key must be <plugin id>.<name>.');
        }
        Database::boot();

        return PluginGameDAO::clearActorStateForAll($playthroughId, $sessionId, $key);
    }

    /**
     * Returns the player_state section lines for a load session: a head line, then the player's live facts, newest last.
     *
     * The facts keep to the nearby section's total of NearbyActorCustomState::MAX_TOTAL_CHARS; the oldest go first.
     * Empty when the player has none or the read fails (which only logs).
     *
     * @return list<string>
     */
    public static function playerFacts(string $playthroughId, string $sessionId): array
    {
        try {
            Database::boot();
            $stored = PluginGameDAO::actorStates($playthroughId, $sessionId, [RuntimeId::PLAYER], new DateTimeImmutable('now', new DateTimeZone('UTC')));
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'Plugins', 'Reading the player state failed: ' . $exception::class);
            return [];
        }
        $lines = [];
        $total = 0;
        foreach (array_reverse($stored) as $state) {
            $total += mb_strlen($state['text']);
            if ($total > NearbyActorCustomState::MAX_TOTAL_CHARS) {
                break;
            }
            array_unshift($lines, $state['text']);
        }

        return $lines === [] ? [] : [self::PLAYER_SECTION_HEAD, ...$lines];
    }

    /**
     * Returns the state keys live on one actor in a load session, or null when they could not be read.
     *
     * The action rules require_actor_state and forbid_actor_state read this for the answering NPC. A failing read
     * only logs; the rules then treat every key as not reported.
     *
     * @return list<string>|null
     */
    public static function keysOf(string $playthroughId, string $sessionId, string $rid): ?array
    {
        try {
            Database::boot();
            $stored = PluginGameDAO::actorStates($playthroughId, $sessionId, [$rid], new DateTimeImmutable('now', new DateTimeZone('UTC')));
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'Plugins', 'Reading actor state keys failed: ' . $exception::class);
            return null;
        }

        return array_values(array_unique(array_column($stored, 'state_key')));
    }

    /**
     * Returns the facts for these nearby actor rows by row position, one line each, within the section bound.
     *
     * A row's facts under several keys are joined while the line fits, else the newest is kept. Rows past the
     * section bound get none. A failing read only logs and adds nothing.
     *
     * @param array<int, mixed> $rows The scene actors of the nearby_actors rows, by row position, each with its rid.
     * @return array<int, string>
     */
    public static function nearbyFacts(string $playthroughId, string $sessionId, array $rows): array
    {
        $positions = [];
        foreach ($rows as $position => $row) {
            $rid = is_array($row) ? RuntimeId::tryParse($row['rid'] ?? null) : null;
            if ($rid !== null && !$rid->isPlayer()) {
                $positions[$rid->value][] = $position;
            }
        }
        if ($positions === []) {
            return [];
        }
        try {
            Database::boot();
            $stored = PluginGameDAO::actorStates($playthroughId, $sessionId, array_keys($positions), new DateTimeImmutable('now', new DateTimeZone('UTC')));
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'Plugins', 'Reading actor states failed: ' . $exception::class);
            return [];
        }
        $byRid = [];
        foreach ($stored as $state) {
            $joined = isset($byRid[$state['rid']]) ? NearbyActorCustomState::line($byRid[$state['rid']] . self::JOIN . $state['text']) : '';
            $byRid[$state['rid']] = $joined !== '' ? $joined : $state['text'];
        }
        $facts = [];
        foreach ($byRid as $rid => $line) {
            foreach ($positions[$rid] as $position) {
                $candidate = $facts + [$position => $line];
                ksort($candidate);
                if (NearbyActorCustomState::withinTotal($candidate)) {
                    $facts = $candidate;
                }
            }
        }
        ksort($facts);

        return $facts;
    }
}
