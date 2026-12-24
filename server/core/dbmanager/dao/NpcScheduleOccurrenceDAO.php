<?php

/**
 * Reserves occurrences of NPC schedules and records what became of them, one open occurrence per NPC at a time.
 *
 * A reservation is the hold a scheduler takes before it may act on one
 * occurrence (schedule, revision, calendar day). It is made under the same
 * per-character lock as schedule writes, after checkUse() reads the schedule
 * inside that lock, so no write can change the revision between the check and
 * the reservation; a later write cancels it as superseded in its own
 * transaction. Each occurrence gets a random token once, kept for as long as
 * the reservation lives, which commands and reports must carry.
 *
 * States: reserved (held; nothing has been sent to the game), deferred (the
 * NPC could not be sent yet; the window does not move), dispatched (the
 * command carrying the token was issued to the game in one exact load
 * session), arrived (the game reported the NPC at the destination with the
 * token, in that same session), missed (interrupted or expired without that report)
 * and cancelled (superseded by a newer revision, or rewound: the game time
 * went back before what was recorded).
 *
 * Reservation and deferral are advisory: they hold the NPC for one
 * occurrence under the character's lock and know nothing of the game
 * session. Native authority is separate: only recordNativeDispatch() makes an
 * occurrence dispatched. A native visit arrival or native terminal Stay makes
 * a dispatched occurrence arrived. Both run inside PlaythroughDAO::withActivePlaythrough(), which
 * holds the active playthrough row shared until they commit, so no save, load
 * or switch can change the playthrough or its load session between the check
 * and the write; both require the exact load session the playthrough records
 * now (stale_session otherwise, an older one included). They must run on the
 * shared connection and do only this database work: the command or report
 * itself travels before or after, never under the lock. The explicit schedule worker uses native replies for these writes.
 *
 * Rows are scoped by the exact playthrough and character, have no foreign
 * keys and are not part of saves. Closed rows beyond MAX_CLOSED_PER_CHARACTER
 * of an owner are deleted on its next reservation.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Managers\ScheduleManager\ScheduleClock;
use Chim\Managers\WorldManager\WorldManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;

final class NpcScheduleOccurrenceDAO
{
    public const ACCEPTED = NpcScheduleDAO::ACCEPTED;
    public const REJECTED = NpcScheduleDAO::REJECTED;

    public const STATE_RESERVED = 'reserved';
    public const STATE_DEFERRED = 'deferred';
    public const STATE_DISPATCHED = 'dispatched';
    public const STATE_ARRIVED = 'arrived';
    public const STATE_MISSED = 'missed';
    public const STATE_CANCELLED = 'cancelled';
    public const OPEN_STATES = [self::STATE_RESERVED, self::STATE_DEFERRED, self::STATE_DISPATCHED];

    // Why the NPC could not be sent when its travel was due.
    public const DEFER_REASONS = ['not_loaded', 'in_combat', 'in_dialogue'];

    // Closed occurrences kept per owner; older ones are deleted on the next reservation.
    public const MAX_CLOSED_PER_CHARACTER = 48;
    public const LIST_LIMIT = 50;

    private const COLUMNS = 'occurrence_id, token, playthrough_id, character_id, schedule_id, revision, day, kind, '
        . 'destination_location_id, destination_key, travel_starts_at, arrives_at, ends_at, claimed_at, state, '
        . 'defer_reason, deferred_at, dispatched_at, arrived_at, cancel_reason';
    private const OPEN_SQL = "('reserved', 'deferred', 'dispatched')";
    private const TOKEN_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const TYPES = ['character' => ParameterType::INTEGER, 'gamets' => ParameterType::INTEGER];

    private readonly NpcScheduleDAO $schedules;

    /**
     * Keeps the shared Doctrine connection; schedule checks and the lock go through NpcScheduleDAO on the same one.
     */
    public function __construct(private readonly Connection $connection)
    {
        $this->schedules = new NpcScheduleDAO($connection);
    }

    /**
     * Reserves the occurrence of this schedule revision that is due at $gamets, or returns the one already reserved.
     *
     * Under the character's lock: checkUse() must answer usable (its reason
     * is the refusal otherwise); then the owner's open occurrences whose
     * window ended are closed as missed, and those reserved or deferred after
     * $gamets as rewound (dispatched ones too, by their dispatch time). The
     * occurrence must be due, travel_starts_at <= $gamets < ends_at (not_due,
     * with the window). The same occurrence still open, dispatched included,
     * is accepted with changed false and its token; one that already
     * arrived or was missed is closed. Another open occurrence of the NPC is
     * npc_busy. Otherwise a new one is reserved with a new token.
     *
     * @return array{outcome: string, reason?: string, changed?: bool, occurrence?: array<string, mixed>, window?: array<string, mixed>}
     * @throws InvalidArgumentException When the owner, the ID, the revision, the game time or the start offset is invalid.
     */
    public function claim(mixed $playthroughId, mixed $characterId, mixed $scheduleId, mixed $revision, mixed $gamets, mixed $startOffset, mixed $session): array
    {
        $this->schedules->checkOwner($playthroughId, $characterId);
        $this->schedules->checkScheduleId($scheduleId);
        if (!is_int($revision) || $revision < 1) {
            throw new InvalidArgumentException('The schedule revision must be a positive integer.');
        }
        $this->checkGamets($gamets);
        if (!is_int($startOffset) || $startOffset < 0 || $startOffset >= WorldManager::GAMETS_PER_DAY) {
            throw new InvalidArgumentException('The calendar start offset must be within one game day.');
        }

        return $this->withSession($playthroughId, $session, function () use ($playthroughId, $characterId, $scheduleId, $revision, $gamets, $startOffset): array {
            $this->schedules->lockCharacter($characterId);
            $use = $this->schedules->checkUse($playthroughId, $characterId, $scheduleId, $revision);
            if (!$use['usable']) {
                return $this->refused($use['reason']);
            }
            $owner = ['playthrough' => $playthroughId, 'character' => $characterId];
            if ($this->connection->fetchOne(
                'SELECT 1 FROM core_bgl_encounter_hold WHERE playthrough_id = :playthrough AND character_id = :character',
                $owner,
                ['character' => ParameterType::INTEGER]
            ) !== false) {
                return $this->refused('npc_busy');
            }
            $this->sweep($owner, $gamets);

            $window = ScheduleClock::occurrenceAt($use['schedule'], $gamets, $startOffset);
            if ($window === null || $window['phase'] === ScheduleClock::PHASE_UPCOMING) {
                return $this->refused('not_due') + ['window' => $window];
            }
            $live = $this->connection->fetchAssociative(
                'SELECT ' . self::COLUMNS . ' FROM core_npc_schedule_occurrence WHERE playthrough_id = :playthrough '
                . "AND character_id = :character AND schedule_id = :id AND revision = :revision AND day = :day AND state <> 'cancelled'",
                $owner + ['id' => $scheduleId, 'revision' => $revision, 'day' => $window['day']],
                self::TYPES + ['id' => ParameterType::INTEGER, 'revision' => ParameterType::INTEGER, 'day' => ParameterType::INTEGER]
            );
            if ($live !== false) {
                $occurrence = $this->view($live);

                return in_array($occurrence['state'], self::OPEN_STATES, true)
                    ? ['outcome' => self::ACCEPTED, 'changed' => false, 'occurrence' => $occurrence]
                    : $this->refused('closed') + ['occurrence' => $occurrence];
            }
            $open = $this->openFor($owner);
            if ($open !== null) {
                return $this->refused('npc_busy') + ['occurrence' => $open];
            }

            $row = $this->connection->fetchAssociative(
                'INSERT INTO core_npc_schedule_occurrence (token, playthrough_id, character_id, schedule_id, revision, day, kind, '
                . 'destination_location_id, destination_key, travel_starts_at, arrives_at, ends_at, claimed_at, state) VALUES '
                . '(:token, :playthrough, :character, :id, :revision, :day, :kind, :destination_location_id, :destination_key, '
                . ":travel_starts_at, :arrives_at, :ends_at, :gamets, 'reserved') RETURNING " . self::COLUMNS,
                $owner + [
                    'token' => $this->newToken(),
                    'id' => $scheduleId,
                    'revision' => $revision,
                    'day' => $window['day'],
                    'kind' => $window['kind'],
                    'destination_location_id' => $use['destination']['location_id'],
                    'destination_key' => $use['destination']['key'],
                    'travel_starts_at' => $window['travel_starts_at'],
                    'arrives_at' => $window['arrives_at'],
                    'ends_at' => $window['ends_at'],
                    'gamets' => $gamets,
                ],
                self::TYPES + ['id' => ParameterType::INTEGER, 'revision' => ParameterType::INTEGER, 'day' => ParameterType::INTEGER]
            );
            $this->connection->executeStatement(
                'DELETE FROM core_npc_schedule_occurrence WHERE occurrence_id IN (SELECT occurrence_id FROM core_npc_schedule_occurrence '
                . 'WHERE playthrough_id = :playthrough AND character_id = :character AND state NOT IN ' . self::OPEN_SQL . ' '
                . 'ORDER BY occurrence_id DESC OFFSET ' . self::MAX_CLOSED_PER_CHARACTER . ')',
                $owner,
                self::TYPES
            );

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'occurrence' => $this->view($row)];
        });
    }

    /**
     * Records that the NPC of an open occurrence could not be sent at $gamets, and why; the window does not move.
     *
     * Under the character's lock, the token must name an open occurrence of
     * exactly this owner (not_found, or closed once swept as missed or
     * rewound at $gamets) whose revision checkUse() still finds usable. One
     * already dispatched is refused as dispatched: the command was issued, so
     * only its arrival or the end of its window closes it.
     *
     * @return array{outcome: string, reason?: string, changed?: bool, occurrence?: array<string, mixed>}
     * @throws InvalidArgumentException When the owner, the token, the game time or the reason is invalid.
     */
    public function defer(mixed $playthroughId, mixed $characterId, mixed $token, mixed $gamets, mixed $reason, mixed $session): array
    {
        $this->checkGamets($gamets);
        if (!in_array($reason, self::DEFER_REASONS, true)) {
            throw new InvalidArgumentException('A deferral reason must be one of: ' . implode(', ', self::DEFER_REASONS) . '.');
        }

        return $this->withSession($playthroughId, $session, fn (): array => $this->onOpen($playthroughId, $characterId, $token, null, $gamets, function (array $occurrence) use ($gamets, $reason): array {
            if ($occurrence['state'] === self::STATE_DISPATCHED) {
                return $this->refused('dispatched') + ['occurrence' => $occurrence];
            }
            if ($occurrence['state'] === self::STATE_DEFERRED && $occurrence['defer_reason'] === $reason) {
                return ['outcome' => self::ACCEPTED, 'changed' => false, 'occurrence' => $occurrence];
            }
            $row = $this->connection->fetchAssociative(
                "UPDATE core_npc_schedule_occurrence SET state = 'deferred', defer_reason = :reason, deferred_at = :gamets "
                . 'WHERE occurrence_id = :id RETURNING ' . self::COLUMNS,
                ['reason' => $reason, 'gamets' => $gamets, 'id' => $occurrence['occurrence_id']],
                ['gamets' => ParameterType::INTEGER, 'id' => ParameterType::INTEGER]
            );

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'occurrence' => $this->view($row)];
        }));
    }

    /**
     * Records that the command carrying the token was issued to the game at $gamets, in load session $session.
     *
     * The worker calls this after the native reply confirms dispatch. It
     * is for the scheduling worker, which records the dispatch here, commits,
     * and only then sends the command, never under the lock; a command that
     * then fails to send leaves the occurrence dispatched until its window
     * ends and it is missed. Inside the playthrough fence, $session must be
     * the load session the playthrough records now (stale_session). Then,
     * under the character's lock, the token must name an occurrence of
     * exactly this owner and $revision (not_found, stale_revision) whose
     * revision checkUse() still finds usable, and which is still open once
     * the owner is swept at $gamets (closed): so $gamets lies in the window,
     * not before the reservation or the deferral. Dispatching again in the
     * same session is accepted with changed false; an occurrence dispatched
     * in another session is stale_session and is never taken over.
     *
     * @return array{outcome: string, reason?: string, changed?: bool, occurrence?: array<string, mixed>}
     * @throws InvalidArgumentException When the owner, the token, the session, the revision or the game time is invalid.
     */
    public function recordNativeDispatch(mixed $playthroughId, mixed $characterId, mixed $token, mixed $session, mixed $revision, mixed $gamets): array
    {
        $this->checkGamets($gamets);

        return $this->inSession($playthroughId, $characterId, $token, $session, $revision, $gamets, function (array $occurrence) use ($session, $gamets): array {
            if ($occurrence['state'] === self::STATE_DISPATCHED) {
                return $this->dispatchedIn($occurrence, $session)
                    ? ['outcome' => self::ACCEPTED, 'changed' => false, 'occurrence' => $occurrence]
                    : $this->refused('stale_session') + ['occurrence' => $occurrence];
            }
            $row = $this->connection->fetchAssociative(
                "UPDATE core_npc_schedule_occurrence SET state = 'dispatched', dispatched_at = :gamets, dispatch_session = :session "
                . 'WHERE occurrence_id = :id RETURNING ' . self::COLUMNS,
                ['gamets' => $gamets, 'session' => $session, 'id' => $occurrence['occurrence_id']],
                ['gamets' => ParameterType::INTEGER, 'id' => ParameterType::INTEGER]
            );

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'occurrence' => $this->view($row)];
        });
    }

    /**
     * Marks a dispatched occurrence arrived from a native report, made at $gamets, of the NPC at its destination at $arrivedAt.
     *
     * A visit arrives when the worker publishes the saved native arrival observation. It checks
     * what recordNativeDispatch() checks, at the report's $gamets, and then:
     * the occurrence must be dispatched (not_dispatched for one only reserved
     * or deferred, since nothing was issued for it), in exactly $session
     * (stale_session), and $arrivedAt must lie from the dispatch up to the
     * report (outside_window).
     *
     * Late reports are refused: the owner is swept at the report's $gamets
     * first, so a report at or after ends_at leaves the occurrence missed and
     * answers closed, even for an arrival observed inside the window. The
     * server cannot tell a late report from a replayed or reordered one, and
     * counting it could credit a visit the game did not finish; since a
     * missed occurrence is never made up, refusing only loses that credit.
     *
     * @return array{outcome: string, reason?: string, changed?: bool, occurrence?: array<string, mixed>}
     * @throws InvalidArgumentException When the owner, the token, the session, the revision or a game time is invalid.
     */
    public function recordNativeArrival(mixed $playthroughId, mixed $characterId, mixed $token, mixed $session, mixed $revision, mixed $arrivedAt, mixed $gamets): array
    {
        $this->checkGamets($arrivedAt);
        $this->checkGamets($gamets);

        return $this->inSession($playthroughId, $characterId, $token, $session, $revision, $gamets, function (array $occurrence) use ($session, $arrivedAt, $gamets): array {
            if ($occurrence['state'] !== self::STATE_DISPATCHED) {
                return $this->refused('not_dispatched') + ['occurrence' => $occurrence];
            }
            if (!$this->dispatchedIn($occurrence, $session)) {
                return $this->refused('stale_session') + ['occurrence' => $occurrence];
            }
            // The sweep at $gamets left the occurrence open only while $gamets < ends_at.
            if ($arrivedAt < $occurrence['dispatched_at'] || $arrivedAt > $gamets) {
                return $this->refused('outside_window') + ['occurrence' => $occurrence];
            }
            $row = $this->connection->fetchAssociative(
                "UPDATE core_npc_schedule_occurrence SET state = 'arrived', arrived_at = :arrived WHERE occurrence_id = :id RETURNING " . self::COLUMNS,
                ['arrived' => $arrivedAt, 'id' => $occurrence['occurrence_id']],
                ['arrived' => ParameterType::INTEGER, 'id' => ParameterType::INTEGER]
            );

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'occurrence' => $this->view($row)];
        });
    }

    /**
     * Closes a Stay after native terminal proof in the dispatch load.
     * The deadline has passed by definition, so do not run the ordinary missed-window sweep.
     */
    public function recordNativeStay(string $playthroughId, int $characterId, string $token, string $session,
        int $revision, int $arrivedAt, int $reportedAt): array
    {
        $this->checkGamets($arrivedAt);
        $this->checkGamets($reportedAt);
        return $this->withSession($playthroughId, $session, fn (): array =>
            $this->onOpen($playthroughId, $characterId, $token, $revision, null,
                function (array $occurrence) use ($arrivedAt, $reportedAt, $session): array {
                    if ($occurrence['kind'] !== 'stay' || $occurrence['state'] !== self::STATE_DISPATCHED
                        || !$this->dispatchedIn($occurrence, $session)) {
                        return $this->refused('not_dispatched_stay');
                    }
                    if ($reportedAt < $occurrence['ends_at'] || $arrivedAt < $occurrence['dispatched_at']
                        || $arrivedAt >= $occurrence['ends_at']) {
                        return $this->refused('outside_window');
                    }
                    $row = $this->connection->fetchAssociative(
                        "UPDATE core_npc_schedule_occurrence SET state = 'arrived', arrived_at = :arrived "
                        . 'WHERE occurrence_id = :id RETURNING ' . self::COLUMNS,
                        ['arrived' => $arrivedAt, 'id' => $occurrence['occurrence_id']],
                        ['arrived' => ParameterType::INTEGER, 'id' => ParameterType::INTEGER]
                    );

                    return ['outcome' => self::ACCEPTED, 'changed' => true, 'occurrence' => $this->view($row)];
                }
            )
        );
    }

    /**
     * Returns the newest occurrences of exactly this owner, at most LIST_LIMIT, newest first.
     *
     * @return list<array<string, mixed>>
     * @throws InvalidArgumentException When the owner is invalid.
     */
    public function listForCharacter(mixed $playthroughId, mixed $characterId): array
    {
        $this->schedules->checkOwner($playthroughId, $characterId);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ' . self::COLUMNS . ' FROM core_npc_schedule_occurrence WHERE playthrough_id = :playthrough AND character_id = :character '
            . 'ORDER BY occurrence_id DESC LIMIT ' . self::LIST_LIMIT,
            ['playthrough' => $playthroughId, 'character' => $characterId],
            self::TYPES
        );

        return array_map(fn (array $row): array => $this->view($row), $rows);
    }

    /**
     * Runs $change on the open occurrence the token names, under the character's lock, after sweeping the owner at $sweepAt if given.
     *
     * Refusals: not_found (no occurrence with this token and owner),
     * stale_revision (it is not of $revision, when given), closed (it is no
     * longer open), or the reason checkUse() gives for its schedule revision,
     * all checked before the sweep so a game time of another playthrough or
     * revision never closes anything.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the owner or the token is invalid.
     */
    private function onOpen(mixed $playthroughId, mixed $characterId, mixed $token, ?int $revision, ?int $sweepAt, callable $change): array
    {
        $this->schedules->checkOwner($playthroughId, $characterId);
        if (!is_string($token) || preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            throw new InvalidArgumentException('An occurrence token must be a lowercase UUID.');
        }

        return $this->connection->transactional(function () use ($playthroughId, $characterId, $token, $revision, $change, $sweepAt): array {
            $this->schedules->lockCharacter($characterId);
            $owner = ['playthrough' => $playthroughId, 'character' => $characterId];
            $found = $this->byToken($owner, $token);
            if ($found === null) {
                return $this->refused('not_found');
            }
            if ($revision !== null && $found['revision'] !== $revision) {
                return $this->refused('stale_revision') + ['occurrence' => $found];
            }
            if (in_array($found['state'], self::OPEN_STATES, true)) {
                $use = $this->schedules->checkUse($playthroughId, $characterId, $found['schedule_id'], $found['revision']);
                if (!$use['usable']) {
                    return $this->refused($use['reason']) + ['occurrence' => $found];
                }
                if ($sweepAt !== null) {
                    $this->sweep($owner, $sweepAt);
                    $found = $this->byToken($owner, $token);
                }
            }

            return in_array($found['state'], self::OPEN_STATES, true) ? $change($found) : $this->refused('closed') + ['occurrence' => $found];
        });
    }

    /**
     * Runs $change like onOpen(), at $revision and sweeping at $gamets, inside the playthrough fence and only in the exact current load session.
     *
     * PlaythroughDAO::withActivePlaythrough() holds the active playthrough row
     * shared until the change commits (inactive_playthrough when it is not the
     * active one), and companionCommentSessionMatches() reads the session
     * under it, so a save, load or switch, which updates that row, waits for
     * the change and cannot slip between the check and the write. The fence
     * is taken before the character's lock, as other playthrough-fenced
     * writers do; nothing holding the character's lock waits for the row.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the owner, the token, the session or the revision is invalid.
     */
    private function inSession(mixed $playthroughId, mixed $characterId, mixed $token, mixed $session, mixed $revision, int $gamets, callable $change): array
    {
        $this->schedules->checkOwner($playthroughId, $characterId);
        if (!is_string($token) || preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            throw new InvalidArgumentException('An occurrence token must be a lowercase UUID.');
        }
        if (!is_string($session) || preg_match(self::TOKEN_PATTERN, $session) !== 1) {
            throw new InvalidArgumentException('A load session must be a lowercase UUID.');
        }
        if (!is_int($revision) || $revision < 1) {
            throw new InvalidArgumentException('The schedule revision must be a positive integer.');
        }

        return $this->withSession($playthroughId, $session, fn (): array =>
            $this->onOpen($playthroughId, $characterId, $token, $revision, $gamets, $change));
    }

    /** Serializes schedule occurrence changes against saves and loads, before taking the character lock. */
    private function withSession(string $playthroughId, mixed $session, callable $change): array
    {
        if (!is_string($session) || preg_match(self::TOKEN_PATTERN, $session) !== 1) {
            throw new InvalidArgumentException('A load session must be a lowercase UUID.');
        }

        $fenced = PlaythroughDAO::withActivePlaythrough($playthroughId, function () use ($playthroughId, $session, $change): array {
            return PlaythroughDAO::companionCommentSessionMatches($playthroughId, $session)
                ? $change()
                : $this->refused('stale_session');
        });

        return $fenced['outcome'] === PlaythroughDAO::ACCEPTED ? $fenced['result'] : $this->refused((string) $fenced['reason']);
    }

    /**
     * Tells whether the occurrence was dispatched in exactly this load session; the session is never part of a view.
     *
     * @param array<string, mixed> $occurrence
     */
    private function dispatchedIn(array $occurrence, string $session): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM core_npc_schedule_occurrence WHERE occurrence_id = :id AND dispatch_session = :session',
            ['id' => $occurrence['occurrence_id'], 'session' => $session],
            ['id' => ParameterType::INTEGER]
        ) !== false;
    }

    /**
     * Retire the exact interrupted operation and its occurrence together, after checking for terminal proof.
     * $seenAt (the run first saw the NPC holding the Stay at its marker) and $followerAt (the game ended it because the
     * NPC follows the player) are kept on the occurrence, so a meeting decided after this run still has that evidence.
     * With $seenAt, $gamets is kept as left_at: the NPC was no longer holding the Stay from then. $refusedAt (the game
     * refused to move the distant NPC there because the player was near) is kept as reach_refused_at, so a meetup is
     * not blamed on it.
     */
    public function interrupt(string $playthroughId, int $characterId, string $session, string $token, int $gamets,
        ?int $seenAt = null, ?int $followerAt = null, ?int $refusedAt = null): bool {
        $result = $this->withSession($playthroughId, $session, function () use ($playthroughId, $characterId, $session, $token, $gamets, $seenAt, $followerAt, $refusedAt): array {
            $this->schedules->lockCharacter($characterId);
            // A delayed release must never remove another load's operation or a replacement token.
            $removed = $this->connection->executeStatement(
                "DELETE FROM core_npc_schedule_execution WHERE playthrough_id = ? AND character_id = ? AND session_id = ?
                    AND execution->'occurrence'->>'token' = ?",
                [$playthroughId, $characterId, $session, $token]
            );
            if ($removed !== 1) {
                return $this->refused('operation_changed');
            }
            if ($seenAt !== null || $followerAt !== null || $refusedAt !== null) {
                $this->connection->executeStatement(
                    'UPDATE core_npc_schedule_occurrence SET seen_at = COALESCE(seen_at, :seen), follower_at = COALESCE(follower_at, :follower), '
                    . 'left_at = COALESCE(left_at, :left), reach_refused_at = COALESCE(reach_refused_at, :refused) '
                    . 'WHERE playthrough_id = :playthrough AND character_id = :character AND token = :token AND state IN ' . self::OPEN_SQL,
                    ['seen' => $seenAt, 'follower' => $followerAt, 'left' => $seenAt === null ? null : $gamets, 'refused' => $refusedAt,
                        'playthrough' => $playthroughId, 'character' => $characterId, 'token' => $token],
                    ['seen' => ParameterType::INTEGER, 'follower' => ParameterType::INTEGER, 'left' => ParameterType::INTEGER,
                        'refused' => ParameterType::INTEGER, 'character' => ParameterType::INTEGER]
                );
            }
            $this->sweep(['playthrough' => $playthroughId, 'character' => $characterId], $gamets, $token, $session);
            return ['outcome' => self::ACCEPTED];
        });
        return $result['outcome'] === self::ACCEPTED;
    }

    /**
     * Closes the owner's open occurrences that $gamets puts behind or ahead of them: missed when the window ended, rewound when recorded later.
     *
     * Dispatched occurrences close the same way. Nothing closes open
     * occurrences when a load happens; that is still to come (see the README).
     *
     * @param array{playthrough: string, character: int} $owner
     */
    private function sweep(array $owner, int $gamets, ?string $interruptedToken = null, ?string $session = null): void
    {
        // A confirmed interruption ends this token immediately, even inside its window.
        $condition = $interruptedToken === null
            ? '(:gamets < GREATEST(claimed_at, deferred_at, dispatched_at) OR :gamets >= ends_at)'
            : 'token = :token AND (dispatch_session IS NULL OR dispatch_session = :session)';
        if ($interruptedToken !== null) {
            $owner += ['token' => $interruptedToken, 'session' => $session];
        }
        // GREATEST skips NULLs, so this is the latest of the reservation, the deferral and the dispatch.
        $this->connection->executeStatement(
            'UPDATE core_npc_schedule_occurrence SET '
            . "state = CASE WHEN :gamets < GREATEST(claimed_at, deferred_at, dispatched_at) THEN 'cancelled' ELSE 'missed' END, "
            . "cancel_reason = CASE WHEN :gamets < GREATEST(claimed_at, deferred_at, dispatched_at) THEN 'rewound' END "
            . 'WHERE playthrough_id = :playthrough AND character_id = :character AND state IN ' . self::OPEN_SQL . ' '
            . 'AND ' . $condition,
            $owner + ['gamets' => $gamets],
            self::TYPES
        );
    }

    /**
     * Returns the owner's open occurrence, or null.
     *
     * @param array{playthrough: string, character: int} $owner
     * @return array<string, mixed>|null
     */
    private function openFor(array $owner): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT ' . self::COLUMNS . ' FROM core_npc_schedule_occurrence '
            . 'WHERE playthrough_id = :playthrough AND character_id = :character AND state IN ' . self::OPEN_SQL,
            $owner,
            self::TYPES
        );

        return $row === false ? null : $this->view($row);
    }

    /**
     * Returns the occurrence with this token and exactly this owner, or null; another owner's token reads as missing.
     *
     * @param array{playthrough: string, character: int} $owner
     * @return array<string, mixed>|null
     */
    private function byToken(array $owner, string $token): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT ' . self::COLUMNS . ' FROM core_npc_schedule_occurrence '
            . 'WHERE token = :token AND playthrough_id = :playthrough AND character_id = :character',
            $owner + ['token' => $token],
            self::TYPES
        );

        return $row === false ? null : $this->view($row);
    }

    /**
     * Requires a game time ScheduleClock accepts.
     *
     * @throws InvalidArgumentException When it is not.
     */
    private function checkGamets(mixed $gamets): void
    {
        if (!is_int($gamets) || $gamets < 0 || $gamets > ScheduleClock::GAMETS_MAX) {
            throw new InvalidArgumentException('A schedule game time must be between 0 and ' . ScheduleClock::GAMETS_MAX . '.');
        }
    }

    /**
     * Returns a new random token in the lowercase UUID form.
     */
    private function newToken(): string
    {
        $hex = bin2hex(random_bytes(16));

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    /**
     * Returns a refusal that wrote nothing of the occurrence asked about.
     *
     * @return array{outcome: string, reason: string}
     */
    private function refused(string $reason): array
    {
        return ['outcome' => self::REJECTED, 'reason' => $reason];
    }

    /**
     * Turns a stored row into typed values.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function view(array $row): array
    {
        $nullable = static fn (mixed $value): ?int => $value === null ? null : (int) $value;

        return [
            'occurrence_id' => (int) $row['occurrence_id'],
            'token' => (string) $row['token'],
            'playthrough_id' => (string) $row['playthrough_id'],
            'character_id' => (int) $row['character_id'],
            'schedule_id' => (int) $row['schedule_id'],
            'revision' => (int) $row['revision'],
            'day' => (int) $row['day'],
            'kind' => (string) $row['kind'],
            'destination_location_id' => (int) $row['destination_location_id'],
            'destination_key' => (string) $row['destination_key'],
            'travel_starts_at' => (int) $row['travel_starts_at'],
            'arrives_at' => (int) $row['arrives_at'],
            'ends_at' => (int) $row['ends_at'],
            'claimed_at' => (int) $row['claimed_at'],
            'state' => (string) $row['state'],
            'defer_reason' => $row['defer_reason'] === null ? null : (string) $row['defer_reason'],
            'deferred_at' => $nullable($row['deferred_at']),
            'dispatched_at' => $nullable($row['dispatched_at']),
            'arrived_at' => $nullable($row['arrived_at']),
            'cancel_reason' => $row['cancel_reason'] === null ? null : (string) $row['cancel_reason'],
        ];
    }
}
