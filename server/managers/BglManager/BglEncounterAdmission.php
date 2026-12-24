<?php

/**
 * Decides whether one Background Life encounter step is allowed. It never starts one.
 *
 * The donor gates are separate: participation, initiation, a lethal outcome, and loot
 * (HerikaServer lib/background_life_encounters.php at 6b45d9fa). Master enablement is
 * the NPC's own bgl.enabled. Nearby and combat-snapshot freshness use the donor's
 * six game hours. Busy is an encounter still in pending, resolving, applying or
 * loot_pending. Schedule is a run in travelling, waiting, active or releasing, or a
 * pending travel or ensure. Party is the donor cycle's with-the-player skip: an NPC
 * in the player's party is not given a background encounter. The recorded event's party
 * column is not read here.
 *
 * A pass is only consent. queued and executed stay false: nothing is stored, sent
 * to the game, or treated as a finished fight or a finished theft.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\LocationManager\LocationPlaceInput;
use Chim\Managers\Narrator\NarratorAuthoring;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\WorldManager\WorldManager;
use InvalidArgumentException;

final class BglEncounterAdmission
{
    public const PARTICIPATE = 'participate';
    public const INITIATE = 'initiate';
    public const LETHAL = 'lethal';
    public const LOOT = 'loot';
    public const STEPS = [self::PARTICIPATE, self::INITIATE, self::LETHAL, self::LOOT];

    public const NEARBY_HOURS = 6.0;
    public const SNAPSHOT_HOURS = 6.0;

    // chimBglEncounterIsActiveForNpc: these states still hold the actor.
    public const BUSY_STATES = ['pending', 'resolving', 'applying', 'loot_pending'];

    // chimBglEncounterNpcHasSchedule: phase, or a pending travel/ensure.
    public const SCHEDULE_PHASES = ['travelling', 'waiting', 'active', 'releasing'];
    public const SCHEDULE_PENDING = ['travel', 'ensure'];

    public const ADMITTED = 'admitted';
    public const INVALID_SCOPE = 'invalid_scope';
    public const PLAYTHROUGH_MISMATCH = 'playthrough_mismatch';
    public const INVALID_ACTOR = 'invalid_actor';
    public const PLAYER = 'player';
    public const NARRATOR = 'narrator';
    public const NOT_ENABLED = 'not_enabled';
    public const PARTICIPATE_OFF = 'participate_off';
    public const INITIATE_OFF = 'initiate_off';
    public const LETHAL_OFF = 'lethal_off';
    public const LOOT_OFF = 'loot_off';
    public const DEAD = 'dead';
    public const STALE_NEARBY = 'stale_nearby';
    public const PROXIMITY_UNKNOWN = 'proximity_unknown';
    public const STALE_SNAPSHOT = 'stale_snapshot';
    public const STATS_UNKNOWN = 'stats_unknown';
    public const BUSY = 'busy';
    public const PARTY = 'party';
    public const SCHEDULE = 'schedule';
    public const ESSENTIAL = 'essential';
    public const PROTECTED = 'protected';
    public const SAME_ACTOR = 'same_actor';

    private const ACTOR_KEYS = [
        'character_id', 'playthrough_id', 'rid', 'name', 'metadata', 'dead', 'essential', 'protected',
        'stats_known', 'encounter_state', 'in_party', 'schedule_phase', 'schedule_pending',
        'inventory_gamets', 'equipment_gamets', 'stats_gamets',
    ];

    private const CASE_KEYS = [
        'step', 'playthrough_id', 'session_id', 'gamets', 'observed_gamets', 'player_name', 'actor', 'target',
    ];

    private const PREFERENCE_KEYS = [
        self::PARTICIPATE => ConfigManager::BGL_ENCOUNTER_PARTICIPATE,
        self::INITIATE => ConfigManager::BGL_ENCOUNTER_INITIATE,
        self::LETHAL => ConfigManager::BGL_ENCOUNTER_LETHAL,
        self::LOOT => ConfigManager::BGL_ENCOUNTER_LOOT,
    ];

    public function __construct(private readonly ConfigManager $config = new ConfigManager())
    {
    }

    /**
     * Returns the four consents stored on one NPC. A missing or invalid value is off.
     *
     * Only that NPC's metadata is read. A profile or global row cannot turn these on.
     *
     * @param array<string, mixed>|null $metadata
     * @return array{participate: bool, initiate: bool, lethal: bool, loot: bool}
     */
    public function preferences(?array $metadata): array
    {
        $metadata ??= [];
        $flags = [];
        foreach (self::PREFERENCE_KEYS as $step => $key) {
            $flags[$step] = $this->config->appliedOverride($key, $metadata) === true;
        }

        return $flags;
    }

    /** Applies initiation policy after binding the two participants to the verified game sample. */
    public function admitObservedInitiation(array $case, array $observation): array
    {
        $this->requireKeys($case, self::CASE_KEYS);
        if ($case['step'] !== self::INITIATE) {
            throw new InvalidArgumentException('A proximity observation is for initiation.');
        }
        if (($observation['state'] ?? null) !== BglEncounterBroker::ACCEPTED
            || ($observation['playthrough_id'] ?? null) !== $case['playthrough_id']
            || ($observation['session_id'] ?? null) !== $case['session_id']
            || ($observation['gamets'] ?? null) !== $case['gamets']
        ) {
            return $this->decision(self::INITIATE, false, self::INVALID_SCOPE, 'actor');
        }
        $rows = $observation['actors'] ?? [];
        if (!is_array($rows) || ($rows[0]['anchor_distance'] ?? null) !== 0.0) {
            return $this->decision(self::INITIATE, false, self::PROXIMITY_UNKNOWN, 'actor');
        }
        $target = null;
        foreach (array_slice($rows, 1) as $row) {
            if (($row['rid'] ?? null) === ($case['target']['rid'] ?? null)) {
                $target = $row;
                break;
            }
        }
        foreach (['actor' => $rows[0], 'target' => $target] as $subject => $row) {
            $distance = $row['anchor_distance'] ?? null;
            if (($row['status'] ?? null) !== BglEncounterBroker::STATUS_OBSERVED
                || ($row['rid'] ?? null) !== ($case[$subject]['rid'] ?? null)
                || !is_float($distance) || !is_finite($distance) || $distance < 0.0 || $distance > 4096.0
            ) {
                return $this->decision(self::INITIATE, false, self::PROXIMITY_UNKNOWN, $subject);
            }
            if (!is_bool($row['is_dead'] ?? null) || !is_bool($row['is_essential'] ?? null) || !is_bool($row['is_protected'] ?? null) || !is_bool($row['in_party'] ?? null)) {
                return $this->decision(self::INITIATE, false, self::STATS_UNKNOWN, $subject);
            }
            if (!is_array($row['inventory'] ?? null) || !is_array($row['equipment'] ?? null)) {
                return $this->decision(self::INITIATE, false, self::STALE_SNAPSHOT, $subject);
            }
            $case[$subject] = array_replace($case[$subject], [
                'dead' => $row['is_dead'], 'essential' => $row['is_essential'], 'protected' => $row['is_protected'],
                'in_party' => $row['in_party'], 'stats_known' => true, 'stats_gamets' => $observation['gamets'],
                'inventory_gamets' => $observation['gamets'], 'equipment_gamets' => $observation['gamets'],
            ]);
        }
        $case['observed_gamets'] = $observation['gamets'];

        return $this->admit($case);
    }

    /**
     * Admits or refuses one step for the actors named in the case.
     *
     * @param array<string, mixed> $case
     * @return array{admitted: bool, step: string, reason: string, subject: ?string, queued: false, executed: false}
     */
    public function admit(array $case): array
    {
        $this->requireKeys($case, self::CASE_KEYS);
        $step = $case['step'];
        if (!is_string($step) || !in_array($step, self::STEPS, true)) {
            throw new InvalidArgumentException('Encounter step must be participate, initiate, lethal or loot.');
        }
        $playthrough = $this->uuid($case['playthrough_id'], 'playthrough_id');
        $this->uuid($case['session_id'], 'session_id');
        $gamets = $this->gamets($case['gamets'], 'gamets');
        $observed = $this->gamets($case['observed_gamets'], 'observed_gamets');
        $playerName = $this->playerName($case['player_name']);
        $actor = $this->actor($case['actor'], 'actor');
        if ($step === self::INITIATE) {
            if (!is_array($case['target'])) {
                throw new InvalidArgumentException('An initiation names a target actor.');
            }
            $target = $this->actor($case['target'], 'target');
        } elseif ($case['target'] !== null) {
            throw new InvalidArgumentException('Only an initiation names a target actor.');
        } else {
            $target = null;
        }

        $refusal = $this->actorDecision($step, $actor, $playthrough, $playerName, $gamets, $observed, true);
        if ($refusal !== null) {
            return $this->decision($step, false, $refusal, 'actor');
        }
        if ($target !== null) {
            if ($target['character_id'] === $actor['character_id'] || $target['rid'] === $actor['rid']) {
                return $this->decision($step, false, self::SAME_ACTOR, 'target');
            }
            $targetRefusal = $this->actorDecision(self::PARTICIPATE, $target, $playthrough, $playerName, $gamets, $observed, false);
            if ($targetRefusal === null && !$target['stats_known']) {
                $targetRefusal = self::STATS_UNKNOWN;
            } elseif ($targetRefusal === null && !$this->snapshotFresh($target, $gamets)) {
                $targetRefusal = self::STALE_SNAPSHOT;
            }

            return $targetRefusal === null
                ? $this->decision($step, true, self::ADMITTED, null)
                : $this->decision($step, false, $targetRefusal, 'target');
        }

        return $this->decision($step, true, self::ADMITTED, null);
    }

    /**
     * Applies one actor's gates for a step. Nearby freshness belongs to the actor who saw the others.
     *
     * @param array<string, mixed> $actor
     */
    private function actorDecision(
        string $step,
        array $actor,
        string $playthrough,
        string $playerName,
        int $gamets,
        int $observed,
        bool $sawNearby,
    ): ?string {
        if (!is_string($actor['playthrough_id']) || preg_match(LocationPlaceInput::UUID_PATTERN, $actor['playthrough_id']) !== 1) {
            return self::INVALID_SCOPE;
        }
        if ($actor['playthrough_id'] !== $playthrough) {
            return self::PLAYTHROUGH_MISMATCH;
        }
        // The narrator's legacy NPC record keeps the stable internal name and is never bound to a game actor; a
        // bound actor is a real NPC whatever its name, and a narrator's configurable display name is no identity.
        if ($actor['rid'] === null && $actor['name'] === NarratorAuthoring::DEFAULT_NAME) {
            return self::NARRATOR;
        }
        if ($actor['rid'] === null) {
            return self::INVALID_ACTOR;
        }
        if ($actor['rid']->isPlayer() || strcasecmp($actor['name'], $playerName) === 0) {
            return self::PLAYER;
        }
        $flags = $this->preferences($actor['metadata']);
        if ($this->config->appliedOverride(ConfigManager::BGL_ENABLED, $actor['metadata']) !== true) {
            return self::NOT_ENABLED;
        }
        if (($step === self::PARTICIPATE || $step === self::INITIATE || $step === self::LETHAL) && !$flags[self::PARTICIPATE]) {
            return self::PARTICIPATE_OFF;
        }
        if ($step === self::INITIATE && !$flags[self::INITIATE]) {
            return self::INITIATE_OFF;
        }
        if ($step === self::LETHAL && !$flags[self::LETHAL]) {
            return self::LETHAL_OFF;
        }
        if ($step === self::LOOT && !$flags[self::LOOT]) {
            return self::LOOT_OFF;
        }
        if ($actor['dead']) {
            return self::DEAD;
        }
        if ($sawNearby && ($step === self::PARTICIPATE || $step === self::INITIATE)
            && !$this->within($gamets, $observed, self::NEARBY_HOURS)) {
            return self::STALE_NEARBY;
        }
        if ($step === self::INITIATE || $step === self::LETHAL) {
            if (!$actor['stats_known']) {
                return self::STATS_UNKNOWN;
            }
            if (!$this->snapshotFresh($actor, $gamets)) {
                return self::STALE_SNAPSHOT;
            }
        }
        if ($step === self::LOOT && !$this->within($gamets, $actor['inventory_gamets'], self::SNAPSHOT_HOURS)) {
            return self::STALE_SNAPSHOT;
        }
        if ($this->busy($actor['encounter_state'])) {
            return self::BUSY;
        }
        if ($actor['in_party']) {
            return self::PARTY;
        }
        if ($this->scheduled($actor['schedule_phase'], $actor['schedule_pending'])) {
            return self::SCHEDULE;
        }
        if ($step === self::LETHAL && $actor['essential']) {
            return self::ESSENTIAL;
        }
        if ($step === self::LETHAL && $actor['protected']) {
            return self::PROTECTED;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $actor
     */
    private function snapshotFresh(array $actor, int $gamets): bool
    {
        foreach (['inventory_gamets', 'equipment_gamets', 'stats_gamets'] as $field) {
            if (!$this->within($gamets, $actor[$field], self::SNAPSHOT_HOURS)) {
                return false;
            }
        }

        return true;
    }

    private function within(int $gamets, int $sample, float $limitHours): bool
    {
        return $sample > 0 && $sample <= $gamets
            && ($gamets - $sample) / WorldManager::GAMETS_PER_HOUR <= $limitHours;
    }

    private function busy(mixed $state): bool
    {
        return is_string($state) && in_array($state, self::BUSY_STATES, true);
    }

    private function scheduled(mixed $phase, mixed $pending): bool
    {
        return (is_string($phase) && in_array($phase, self::SCHEDULE_PHASES, true))
            || (is_string($pending) && in_array($pending, self::SCHEDULE_PENDING, true));
    }

    /**
     * @return array{admitted: bool, step: string, reason: string, subject: ?string, queued: false, executed: false}
     */
    private function decision(string $step, bool $admitted, string $reason, ?string $subject): array
    {
        return [
            'admitted' => $admitted,
            'step' => $step,
            'reason' => $reason,
            'subject' => $subject,
            'queued' => false,
            'executed' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function actor(mixed $actor, string $label): array
    {
        if (!is_array($actor)) {
            throw new InvalidArgumentException("Encounter {$label} must be an object.");
        }
        $this->requireKeys($actor, self::ACTOR_KEYS);
        if (!is_int($actor['character_id']) || $actor['character_id'] < 1) {
            throw new InvalidArgumentException("Encounter {$label} needs a positive character id.");
        }
        if (!is_string($actor['name']) || trim($actor['name']) === '' || strlen($actor['name']) > 200) {
            throw new InvalidArgumentException("Encounter {$label} needs a name.");
        }
        if ($actor['metadata'] !== null && !is_array($actor['metadata'])) {
            throw new InvalidArgumentException("Encounter {$label} metadata must be an object or null.");
        }
        foreach (['dead', 'essential', 'protected', 'stats_known', 'in_party'] as $flag) {
            if (!is_bool($actor[$flag])) {
                throw new InvalidArgumentException("Encounter {$label} {$flag} must be true or false.");
            }
        }
        foreach (['encounter_state', 'schedule_phase', 'schedule_pending'] as $field) {
            if ($actor[$field] !== null && !is_string($actor[$field])) {
                throw new InvalidArgumentException("Encounter {$label} {$field} must be text or null.");
            }
        }
        foreach (['inventory_gamets', 'equipment_gamets', 'stats_gamets'] as $field) {
            $actor[$field] = $this->gamets($actor[$field], "{$label}.{$field}");
        }
        $rid = RuntimeId::tryParse($actor['rid']);
        if ($rid !== null && $rid->value === '00000000') {
            $rid = null;
        }
        $actor['rid'] = $rid;
        $actor['name'] = trim($actor['name']);
        $actor['metadata'] ??= [];

        return $actor;
    }

    private function uuid(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match(LocationPlaceInput::UUID_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException("Encounter {$field} must be a lowercase UUID.");
        }

        return $value;
    }

    private function gamets(mixed $value, string $field): int
    {
        if (!is_int($value) || $value < 0) {
            throw new InvalidArgumentException("Encounter {$field} must be a non-negative integer.");
        }

        return $value;
    }

    private function playerName(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > 200) {
            throw new InvalidArgumentException('Encounter player_name must be text.');
        }

        return trim($value);
    }

    /**
     * @param array<mixed> $input
     * @param list<string> $keys
     */
    private function requireKeys(array $input, array $keys): void
    {
        $sent = array_map('strval', array_keys($input));
        sort($sent);
        $expected = $keys;
        sort($expected);
        if ($sent !== $expected) {
            throw new InvalidArgumentException('Unexpected encounter admission fields.');
        }
    }
}
