<?php

/**
 * Keeps the server ledger for a Background Life encounter.
 *
 * An encounter belongs to one playthrough and names NPCs by character id.
 * Outcome and loot each have their own operation id. A gate completes only
 * when the caller names that operation and the transition the row is waiting
 * for. A repeated acknowledgement of the same receipt changes nothing. A
 * stale or crossed one is refused and writes nothing. Failure releases the
 * hold and does not copy a native success onto the encounter.
 *
 * Every change runs inside PlaythroughDAO::withActivePlaythrough(), so the
 * active playthrough row stays shared until it commits, and the session has
 * to be the load session that row records. Dispatch also requires the session
 * bound when the encounter was reserved. A later load therefore cannot
 * dispatch the old operation. Nothing here sends a command or calls a provider.
 *
 * The transition and receipt tables are the evidence. The encounter row,
 * participants, holds and loot lines are rewritten from that evidence. A save
 * or load deletes evidence after its game time and rewrites what remains. A
 * load, a switch, or a save that discarded a later game time also releases
 * any encounter still in flight, without adding a successful receipt.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use RuntimeException;

final class BglEncounterDAO
{
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';

    public const STATE_PENDING = 'pending';
    public const STATE_RESOLVING = 'resolving';
    public const STATE_APPLYING = 'applying';
    public const STATE_APPLIED = 'applied';
    public const STATE_LOOT_PENDING = 'loot_pending';
    public const STATE_COMPLETE = 'complete';
    public const STATE_FAILED = 'failed';

    public const GATE_RESOLVE = 'resolve';
    public const GATE_DISPATCH = 'dispatch_outcome';
    public const GATE_APPLY_OUTCOME = 'apply_outcome';
    public const GATE_FAIL_OUTCOME = 'fail_outcome';
    public const GATE_APPLY_LOOT = 'apply_loot';
    public const GATE_FAIL_LOOT = 'fail_loot';
    public const GATE_STOP_LOOT = 'stop_loot';

    public const MAX_PARTICIPANTS = 6;
    public const MAX_LOOT_LINES = 8;
    public const MAX_TERMINAL = 32;

    private const OUTCOMES = ['unhurt', 'minor_wound', 'serious_wound', 'incapacitated', 'surrendered', 'escaped', 'dead'];
    private const RESULTS = ['victory', 'draw', 'interrupted'];
    private const WINNERS = ['aggressor', 'defender', 'none'];
    private const DEFEATED = ['dead', 'incapacitated', 'surrendered'];
    private const IN_FLIGHT = [self::STATE_PENDING, self::STATE_RESOLVING, self::STATE_APPLYING, self::STATE_LOOT_PENDING];
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const ITEM = '/\A[0-9a-f]{1,8}\z/';
    private const GAMETS_MAX = 1000000000000000;

    /**
     * Uses the caller's connection so a save or load can rewind in its own transaction.
     */
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Reserves an outcome and holds every named participant.
     *
     * The encounter starts pending, waiting for the resolve gate. The operation
     * id is new. A participant already held in this playthrough refuses the
     * whole reserve.
     *
     * @param list<array{character_id: int, side: string, intended_outcome: string}> $participants
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    public function reserveOutcome(
        mixed $playthroughId,
        mixed $session,
        mixed $gamets,
        mixed $initiatorId,
        mixed $targetId,
        mixed $plannedResult,
        mixed $plannedWinningSide,
        mixed $participants,
        ?string $observationId = null,
    ): array {
        $playthroughId = $this->playthrough($playthroughId);
        $this->checkGamets($gamets);
        $initiatorId = $this->character($initiatorId, 'initiator');
        $targetId = $this->character($targetId, 'target');
        if ($initiatorId === $targetId) {
            throw new InvalidArgumentException('The initiator and the target must be different NPCs.');
        }
        if (!is_string($plannedResult) || !in_array($plannedResult, self::RESULTS, true)) {
            throw new InvalidArgumentException('The planned result must be victory, draw, or interrupted.');
        }
        if (!is_string($plannedWinningSide) || !in_array($plannedWinningSide, self::WINNERS, true)) {
            throw new InvalidArgumentException('The planned winning side must be aggressor, defender, or none.');
        }
        $roster = $this->roster($participants, $initiatorId, $targetId);

        return $this->withSession($playthroughId, $session, function () use (
            $playthroughId,
            $session,
            $gamets,
            $initiatorId,
            $targetId,
            $plannedResult,
            $plannedWinningSide,
            $roster,
            $observationId,
        ): array {
            $ids = array_column($roster, 'character_id');
            if (!$this->lockForEncounter($playthroughId, $ids, $gamets)) {
                return $this->refused('participant_scheduled');
            }
            if ($this->held($playthroughId, array_column($roster, 'character_id'))) {
                return $this->refused('participant_busy');
            }
            // Bind the reservation to the final game sample, including across worker restarts.
            $operationId = $observationId === null ? $this->newId() : $this->uuid($observationId, 'observation');
            $encounterId = (int) $this->connection->fetchOne(
                'INSERT INTO core_bgl_encounter (playthrough_id, encounter_key, gamets, state, initiator_character_id, '
                . 'target_character_id, planned_result, planned_winning_side, loot_status, outcome_operation_id, '
                . 'expected_transition, bound_session) VALUES (:playthrough, :key, :gamets, :state, :initiator, :target, '
                . ':planned_result, :planned_winning, :loot, :operation, :expected, :session) RETURNING encounter_id',
                [
                    'playthrough' => $playthroughId,
                    'key' => $this->newId(),
                    'gamets' => $gamets,
                    'state' => self::STATE_PENDING,
                    'initiator' => $initiatorId,
                    'target' => $targetId,
                    'planned_result' => $plannedResult,
                    'planned_winning' => $plannedWinningSide,
                    'loot' => 'locked',
                    'operation' => $operationId,
                    'expected' => self::GATE_RESOLVE,
                    'session' => $session,
                ],
                ['gamets' => ParameterType::INTEGER, 'initiator' => ParameterType::INTEGER, 'target' => ParameterType::INTEGER]
            );
            $this->appendTransition($encounterId, $playthroughId, $gamets, $session, $operationId, 'reserve_outcome', [
                'participants' => $roster,
                'planned_result' => $plannedResult,
                'planned_winning_side' => $plannedWinningSide,
            ]);
            $encounter = $this->rematerialize($encounterId);
            $this->pruneTerminal($playthroughId);

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'encounter' => $encounter];
        });
    }

    /** Returns the next available or already-reserved loot operation for this load. */
    public function nextLoot(string $playthroughId, string $sessionId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT e.* FROM core_bgl_encounter e JOIN core_playthrough p ON p.playthrough_id = e.playthrough_id '
            . 'WHERE e.playthrough_id = :playthrough AND p.active AND p.companion_comment_session = :session '
            . "AND ((e.state = 'loot_pending' AND e.bound_session = :session) OR (e.state = 'applied' AND e.dispatch_session = :session AND e.loot_status = 'available')) "
            . "ORDER BY CASE WHEN e.state = 'loot_pending' THEN 0 ELSE 1 END, e.encounter_id LIMIT 1",
            ['playthrough' => $playthroughId, 'session' => $sessionId],
        );

        return $row === false ? null : $this->view($row);
    }

    /** Returns one outcome that can be dispatched or retried in the current load. */
    public function nextOutcome(string $playthroughId, string $sessionId): ?array
    {
        $row = $this->connection->fetchAssociative(
            "SELECT * FROM core_bgl_encounter WHERE playthrough_id = :playthrough AND bound_session = :session "
            . "AND state IN ('resolving', 'applying') ORDER BY encounter_id LIMIT 1",
            ['playthrough' => $playthroughId, 'session' => $sessionId],
        );

        return $row === false ? null : $this->view($row);
    }

    /**
     * Completes the resolve or dispatch gate for the outcome operation.
     *
     * Dispatch binds the session already stored on the encounter. The same
     * gate in that same session is idempotent. Either a new session or the
     * session the encounter was reserved under is refused after the playthrough
     * session has moved, and the row is left as it was.
     *
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    public function advance(mixed $playthroughId, mixed $session, mixed $encounterKey, mixed $operationId, mixed $expectedTransition, mixed $gamets): array
    {
        $this->checkGamets($gamets);
        if (!is_string($expectedTransition) || !in_array($expectedTransition, [self::GATE_RESOLVE, self::GATE_DISPATCH], true)) {
            throw new InvalidArgumentException('The outcome gate must be resolve or dispatch_outcome.');
        }

        return $this->locked($playthroughId, $session, $encounterKey, function (array $row) use ($session, $operationId, $expectedTransition, $gamets): array {
            if (!$this->sameId($operationId, $row['outcome_operation_id'])) {
                return $this->refused($this->sameId($operationId, $row['loot_operation_id']) ? 'crossed' : 'stale_operation', $row);
            }
            if (!in_array($row['state'], self::IN_FLIGHT, true)) {
                return $this->refused('closed', $row);
            }
            if ($row['bound_session'] !== $session) {
                return $this->refused('stale_session', $row);
            }
            $repeat = ($expectedTransition === self::GATE_RESOLVE && $row['state'] === self::STATE_RESOLVING)
                || ($expectedTransition === self::GATE_DISPATCH && $row['state'] === self::STATE_APPLYING && $row['dispatch_session'] === $session);
            if ($repeat) {
                return ['outcome' => self::ACCEPTED, 'changed' => false, 'encounter' => $this->view($row)];
            }
            if ($row['expected_transition'] !== $expectedTransition) {
                return $this->refused(in_array($row['state'], self::IN_FLIGHT, true) ? 'stale_transition' : 'closed', $row);
            }
            if ($gamets < $this->latestEvidence($row['encounter_id'])) {
                return $this->refused('stale_gamets', $row);
            }
            $this->appendTransition($row['encounter_id'], $row['playthrough_id'], $gamets, $session, $row['outcome_operation_id'], $expectedTransition, []);

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'encounter' => $this->rematerialize($row['encounter_id'])];
        });
    }

    /**
     * Records one participant receipt and, once every expected success is present, applies the outcome.
     *
     * apply_outcome stores a receipt only when the intended outcome is the one
     * reserved for that NPC and the applied outcome is that same word.
     * fail_outcome stores a failure and releases the hold. It does not set a
     * result or an applied outcome. A second copy of a stored receipt returns
     * without writing.
     *
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    public function acknowledgeOutcome(
        mixed $playthroughId,
        mixed $session,
        mixed $encounterKey,
        mixed $operationId,
        mixed $expectedTransition,
        mixed $characterId,
        mixed $status,
        mixed $intendedOutcome,
        mixed $appliedOutcome,
        mixed $gamets,
    ): array {
        $this->checkGamets($gamets);
        $characterId = $this->character($characterId, 'character_id');
        $this->checkAcknowledgement($expectedTransition, $status, self::GATE_APPLY_OUTCOME, self::GATE_FAIL_OUTCOME);
        $intendedOutcome = $this->outcomeWord($intendedOutcome, 'intended outcome');
        if ($status === 'applied') {
            $this->outcomeWord($appliedOutcome, 'applied outcome');
        }

        return $this->locked($playthroughId, $session, $encounterKey, function (array $row) use (
            $session,
            $operationId,
            $expectedTransition,
            $characterId,
            $status,
            $intendedOutcome,
            $appliedOutcome,
            $gamets,
        ): array {
            if (!$this->sameId($operationId, $row['outcome_operation_id'])) {
                return $this->refused($this->sameId($operationId, $row['loot_operation_id']) ? 'crossed' : 'stale_operation', $row);
            }
            $participant = $this->participant($row['encounter_id'], $characterId);
            if ($participant === null) {
                return $this->refused('not_participant', $row);
            }
            if ($participant['intended_outcome'] !== $intendedOutcome) {
                return $this->refused('unexpected_outcome', $row);
            }
            $subject = (string) $characterId;
            $detail = $status === 'applied' ? (string) $appliedOutcome : 'failed';
            $duplicate = $this->duplicate($row, $operationId, 'outcome', $subject, $status, $detail);
            if ($duplicate !== null) {
                return $duplicate;
            }
            if (!in_array($row['state'], [self::STATE_PENDING, self::STATE_RESOLVING, self::STATE_APPLYING], true)) {
                return $this->refused('closed', $row);
            }
            if ($row['bound_session'] !== $session) {
                return $this->refused('stale_session', $row);
            }
            if ($gamets < $this->latestEvidence($row['encounter_id'])) {
                return $this->refused('stale_gamets', $row);
            }
            if ($expectedTransition === self::GATE_FAIL_OUTCOME) {
                if ($status !== 'failed') {
                    return $this->refused('crossed', $row);
                }
                $this->insertReceipt($row, $gamets, $session, $row['outcome_operation_id'], 'outcome', $subject, 'failed', 'failed');
                $this->appendTransition($row['encounter_id'], $row['playthrough_id'], $gamets, $session, $row['outcome_operation_id'], self::GATE_FAIL_OUTCOME, []);

                return ['outcome' => self::ACCEPTED, 'changed' => true, 'encounter' => $this->rematerialize($row['encounter_id'])];
            }
            if ($row['expected_transition'] !== self::GATE_APPLY_OUTCOME || $status !== 'applied') {
                return $this->refused($row['expected_transition'] === self::GATE_APPLY_OUTCOME ? 'crossed' : 'stale_transition', $row);
            }
            if ($appliedOutcome !== $intendedOutcome && !($intendedOutcome === 'dead' && $appliedOutcome === 'incapacitated')) {
                return $this->refused('unexpected_outcome', $row);
            }
            $this->insertReceipt($row, $gamets, $session, $row['outcome_operation_id'], 'outcome', $subject, 'applied', $appliedOutcome);
            if ($this->outcomeReceiptsComplete($row['encounter_id'], $row['outcome_operation_id'])) {
                $this->appendTransition($row['encounter_id'], $row['playthrough_id'], $gamets, $session, $row['outcome_operation_id'], self::GATE_APPLY_OUTCOME, []);
            }

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'encounter' => $this->rematerialize($row['encounter_id'])];
        });
    }

    /** Finishes an available loot offer without claiming an item transfer. */
    public function declineLoot(string $playthroughId, string $sessionId, string $encounterKey, int $gamets): array
    {
        $this->checkGamets($gamets);

        return $this->locked($playthroughId, $sessionId, $encounterKey, function (array $row) use ($sessionId, $gamets): array {
            if ($row['state'] !== self::STATE_APPLIED || $row['loot_status'] !== 'available') {
                return $this->refused('loot_unavailable', $row);
            }
            if ($gamets < $this->latestEvidence($row['encounter_id'])) {
                return $this->refused('stale_gamets', $row);
            }
            $this->appendTransition($row['encounter_id'], $row['playthrough_id'], $gamets, $sessionId, $row['outcome_operation_id'], 'decline_loot', []);

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'encounter' => $this->rematerialize($row['encounter_id'])];
        });
    }

    /**
     * Reserves loot lines on an applied encounter and holds its participants again.
     *
     * The loot operation is new. The outcome operation stays the one that
     * applied the encounter. Loot is refused when the outcome is not available
     * or any participant is already held.
     *
     * @param list<array{source_character_id: int, recipient_character_id: int, item_key: string, count: int}> $lines
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    public function reserveLoot(mixed $playthroughId, mixed $session, mixed $encounterKey, mixed $gamets, mixed $lines): array
    {
        $this->checkGamets($gamets);
        $parsed = $this->lootLines($lines);

        return $this->locked($playthroughId, $session, $encounterKey, function (array $row) use ($session, $gamets, $parsed): array {
            if ($row['state'] !== self::STATE_APPLIED || $row['loot_status'] !== 'available') {
                return $this->refused('loot_unavailable', $row);
            }
            if ($gamets < $this->latestEvidence($row['encounter_id'])) {
                return $this->refused('stale_gamets', $row);
            }
            $roster = $this->rosterRows($row['encounter_id']);
            $eligible = $this->eligibleLines($roster, (string) $row['winning_side'], $parsed);
            if ($eligible === null) {
                return $this->refused('loot_unavailable', $row);
            }
            $ids = array_column($roster, 'character_id');
            if (!$this->lockForEncounter($row['playthrough_id'], $ids, $gamets)) {
                return $this->refused('participant_scheduled', $row);
            }
            if ($this->held($row['playthrough_id'], $ids)) {
                return $this->refused('participant_busy', $row);
            }
            $operationId = $this->newId();
            $this->appendTransition($row['encounter_id'], $row['playthrough_id'], $gamets, $session, $operationId, 'reserve_loot', ['lines' => $eligible]);

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'encounter' => $this->rematerialize($row['encounter_id'])];
        });
    }

    /**
     * Records one loot receipt and completes loot only when every reserved line succeeded for its exact count.
     *
     * A failure before any successful line releases the hold and returns the
     * encounter to applied. It writes no applied count. A failure after a
     * successful line is refused, so that success is not rewritten.
     *
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    public function acknowledgeLoot(
        mixed $playthroughId,
        mixed $session,
        mixed $encounterKey,
        mixed $operationId,
        mixed $expectedTransition,
        mixed $sourceId,
        mixed $recipientId,
        mixed $itemKey,
        mixed $status,
        mixed $count,
        mixed $gamets,
    ): array {
        $this->checkGamets($gamets);
        $sourceId = $this->character($sourceId, 'source_character_id');
        $recipientId = $this->character($recipientId, 'recipient_character_id');
        $itemKey = $this->itemKey($itemKey);
        if ($expectedTransition === self::GATE_STOP_LOOT) {
            if (($status === 'partial' && (!is_int($count) || $count < 1 || $count > 999))
                || ($status === 'unknown' && $count !== null) || !in_array($status, ['partial', 'unknown'], true)) {
                throw new InvalidArgumentException('Invalid partial or unknown native loot receipt.');
            }
        } else {
            $this->checkAcknowledgement($expectedTransition, $status, self::GATE_APPLY_LOOT, self::GATE_FAIL_LOOT);
        }
        if ($status === 'applied' && (!is_int($count) || $count < 1 || $count > 999)) {
            throw new InvalidArgumentException('An applied loot count must be from 1 to 999.');
        }

        return $this->locked($playthroughId, $session, $encounterKey, function (array $row) use (
            $session,
            $operationId,
            $expectedTransition,
            $sourceId,
            $recipientId,
            $itemKey,
            $status,
            $count,
            $gamets,
        ): array {
            $subject = $sourceId . ':' . $recipientId . ':' . $itemKey;
            $detail = match ($status) {
                'applied', 'partial' => (string) $count,
                'unknown' => 'unknown',
                default => '0',
            };
            $duplicate = $this->duplicate($row, $operationId, 'loot', $subject, $status, $detail);
            if ($duplicate !== null) {
                return $duplicate;
            }
            if (!$this->sameId($operationId, $row['loot_operation_id'])) {
                return $this->refused($this->sameId($operationId, $row['outcome_operation_id']) ? 'crossed' : 'stale_operation', $row);
            }
            if ($row['state'] !== self::STATE_LOOT_PENDING || $row['bound_session'] !== $session) {
                return $this->refused($row['state'] === self::STATE_LOOT_PENDING ? 'stale_session' : 'closed', $row);
            }
            if ($gamets < $this->latestEvidence($row['encounter_id'])) {
                return $this->refused('stale_gamets', $row);
            }
            $line = $this->lootLine($row['encounter_id'], $sourceId, $recipientId, $itemKey);
            if ($line === null) {
                return $this->refused('not_participant', $row);
            }
            if ($expectedTransition === self::GATE_STOP_LOOT) {
                if ($status === 'partial' && $count === $line['requested_count']) {
                    return $this->refused('unexpected_count', $row);
                }
                $this->insertReceipt($row, $gamets, $session, $row['loot_operation_id'], 'loot', $subject, $status, $detail);
                $this->appendTransition($row['encounter_id'], $row['playthrough_id'], $gamets, $session, $row['loot_operation_id'], self::GATE_STOP_LOOT, []);

                return ['outcome' => self::ACCEPTED, 'changed' => true, 'encounter' => $this->rematerialize($row['encounter_id'])];
            }
            if ($expectedTransition === self::GATE_FAIL_LOOT) {
                if ($status !== 'failed' || $this->hasAppliedLoot($row['loot_operation_id'])) {
                    return $this->refused('crossed', $row);
                }
                $this->insertReceipt($row, $gamets, $session, (string) $row['loot_operation_id'], 'loot', $subject, 'failed', '0');
                $this->appendTransition($row['encounter_id'], $row['playthrough_id'], $gamets, $session, (string) $row['loot_operation_id'], self::GATE_FAIL_LOOT, []);

                return ['outcome' => self::ACCEPTED, 'changed' => true, 'encounter' => $this->rematerialize($row['encounter_id'])];
            }
            if ($status !== 'applied') {
                return $this->refused('crossed', $row);
            }
            if ($count !== $line['requested_count']) {
                return $this->refused('unexpected_count', $row);
            }
            $this->insertReceipt($row, $gamets, $session, (string) $row['loot_operation_id'], 'loot', $subject, 'applied', (string) $count);
            if ($this->lootReceiptsComplete($row['encounter_id'], (string) $row['loot_operation_id'])) {
                $this->appendTransition($row['encounter_id'], $row['playthrough_id'], $gamets, $session, (string) $row['loot_operation_id'], self::GATE_APPLY_LOOT, []);
            }

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'encounter' => $this->rematerialize($row['encounter_id'])];
        });
    }

    /**
     * Deletes encounter evidence after $gamets and releases in-flight rows when this save discarded a future or switched.
     *
     * Called by PlaythroughDAO while it already holds the timeline lock. The
     * playthrough row is locked here so a reserve waits for the cut to commit.
     */
    public function cutForSave(string $playthroughId, int $gamets, bool $switched): void
    {
        $this->lockPlaythrough($playthroughId);
        $release = $switched || $this->hasFuture($playthroughId, $gamets);
        $this->cut($playthroughId, $gamets);
        if ($release) {
            $this->releaseInFlight($playthroughId, $gamets);
        }
    }

    /**
     * Deletes encounter evidence after a load and releases every encounter that load can no longer dispatch.
     */
    public function cutForLoad(string $playthroughId, int $gamets): void
    {
        $this->lockPlaythrough($playthroughId);
        $this->cut($playthroughId, $gamets);
        $this->releaseInFlight($playthroughId, $gamets);
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $change
     * @return array<string, mixed>
     */
    private function locked(mixed $playthroughId, mixed $session, mixed $encounterKey, callable $change): array
    {
        $playthroughId = $this->playthrough($playthroughId);
        $encounterKey = $this->uuid($encounterKey, 'encounter key');

        return $this->withSession($playthroughId, $session, function () use ($playthroughId, $encounterKey, $change): array {
            $row = $this->find($playthroughId, $encounterKey, false);
            if ($row === null) {
                return $this->refused('not_found');
            }
            $this->lockCharacters(array_column($this->rosterRows($row['encounter_id']), 'character_id'));
            $row = $this->find($playthroughId, $encounterKey, true);

            return $row === null ? $this->refused('not_found') : $change($row);
        });
    }

    /**
     * @param callable(): array<string, mixed> $change
     * @return array<string, mixed>
     */
    private function withSession(string $playthroughId, mixed $session, callable $change): array
    {
        $session = $this->uuid($session, 'load session');
        $fenced = PlaythroughDAO::withActivePlaythrough($playthroughId, function () use ($playthroughId, $session, $change): array {
            return PlaythroughDAO::companionCommentSessionMatches($playthroughId, $session) ? $change() : $this->refused('stale_session');
        });

        return $fenced['outcome'] === PlaythroughDAO::ACCEPTED ? $fenced['result'] : $this->refused((string) $fenced['reason']);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function duplicate(array $row, mixed $operationId, string $kind, string $subject, string $status, string $detail): ?array
    {
        if (!is_string($operationId) || preg_match(self::UUID, $operationId) !== 1) {
            throw new InvalidArgumentException('An operation id must be a lowercase UUID.');
        }
        $stored = $this->connection->fetchAssociative(
            'SELECT encounter_id, kind, status, detail FROM core_bgl_encounter_receipt WHERE operation_id = :operation AND subject_key = :subject',
            ['operation' => $operationId, 'subject' => $subject]
        );
        if ($stored === false) {
            return null;
        }
        $same = (int) $stored['encounter_id'] === $row['encounter_id']
            && $stored['kind'] === $kind
            && $stored['status'] === $status
            && $stored['detail'] === $detail;

        return $same
            ? ['outcome' => self::ACCEPTED, 'changed' => false, 'encounter' => $this->view($row)]
            : $this->refused('mismatch', $row);
    }

    /**
     * @param list<array{character_id: int, side: string, intended_outcome: string}> $participants
     * @return list<array{character_id: int, side: string, intended_outcome: string}>
     */
    private function roster(mixed $participants, int $initiatorId, int $targetId): array
    {
        if (!is_array($participants) || count($participants) < 2 || count($participants) > self::MAX_PARTICIPANTS) {
            throw new InvalidArgumentException('An encounter needs from 2 to ' . self::MAX_PARTICIPANTS . ' participants.');
        }
        $roster = [];
        foreach ($participants as $participant) {
            if (!is_array($participant)) {
                throw new InvalidArgumentException('A participant must name a character, a side, and an intended outcome.');
            }
            $characterId = $this->character($participant['character_id'] ?? null, 'character_id');
            $side = $participant['side'] ?? null;
            if ($side !== 'aggressor' && $side !== 'defender') {
                throw new InvalidArgumentException('A participant side must be aggressor or defender.');
            }
            $roster[] = [
                'character_id' => $characterId,
                'side' => $side,
                'intended_outcome' => $this->outcomeWord($participant['intended_outcome'] ?? null, 'intended outcome'),
            ];
        }
        $ids = array_column($roster, 'character_id');
        if (count($ids) !== count(array_unique($ids))) {
            throw new InvalidArgumentException('A participant can be named only once.');
        }
        $byId = [];
        foreach ($roster as $participant) {
            $byId[$participant['character_id']] = $participant;
        }
        if (!isset($byId[$initiatorId], $byId[$targetId]) || $byId[$initiatorId]['side'] !== 'aggressor' || $byId[$targetId]['side'] !== 'defender') {
            throw new InvalidArgumentException('The initiator must be an aggressor and the target a defender.');
        }
        $sides = array_unique(array_column($roster, 'side'));
        if (count($sides) !== 2) {
            throw new InvalidArgumentException('An encounter needs both an aggressor and a defender.');
        }
        usort($roster, static fn (array $left, array $right): int => $left['character_id'] <=> $right['character_id']);

        return $roster;
    }

    /**
     * @param mixed $lines
     * @return list<array{source_character_id: int, recipient_character_id: int, item_key: string, count: int}>
     */
    private function lootLines(mixed $lines): array
    {
        if (!is_array($lines) || $lines === [] || count($lines) > self::MAX_LOOT_LINES) {
            throw new InvalidArgumentException('Loot needs from 1 to ' . self::MAX_LOOT_LINES . ' lines.');
        }
        $parsed = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                throw new InvalidArgumentException('A loot line must name a source, a recipient, an item, and a count.');
            }
            $count = $line['count'] ?? null;
            if (!is_int($count) || $count < 1 || $count > 999) {
                throw new InvalidArgumentException('A loot count must be from 1 to 999.');
            }
            $parsed[] = [
                'source_character_id' => $this->character($line['source_character_id'] ?? null, 'source_character_id'),
                'recipient_character_id' => $this->character($line['recipient_character_id'] ?? null, 'recipient_character_id'),
                'item_key' => $this->itemKey($line['item_key'] ?? null),
                'count' => $count,
            ];
        }
        $subjects = [];
        foreach ($parsed as $line) {
            $subject = $line['source_character_id'] . ':' . $line['recipient_character_id'] . ':' . $line['item_key'];
            if (isset($subjects[$subject])) {
                throw new InvalidArgumentException('A loot line can be reserved only once.');
            }
            $subjects[$subject] = true;
        }

        return $parsed;
    }

    /**
     * @param list<array<string, mixed>> $roster
     * @param list<array{source_character_id: int, recipient_character_id: int, item_key: string, count: int}> $lines
     * @return list<array{source_character_id: int, recipient_character_id: int, item_key: string, count: int}>|null
     */
    private function eligibleLines(array $roster, string $winningSide, array $lines): ?array
    {
        if (!in_array($winningSide, ['aggressor', 'defender'], true)) {
            return null;
        }
        $byId = [];
        foreach ($roster as $participant) {
            $byId[$participant['character_id']] = $participant;
        }
        foreach ($lines as $line) {
            $source = $byId[$line['source_character_id']] ?? null;
            $recipient = $byId[$line['recipient_character_id']] ?? null;
            if ($source === null || $recipient === null) {
                return null;
            }
            $defeated = in_array($source['applied_outcome'], self::DEFEATED, true) && $source['side'] !== $winningSide;
            if (!$defeated || $recipient['side'] !== $winningSide) {
                return null;
            }
        }

        return $lines;
    }

    /**
     * Rewrites one encounter from the transitions and receipts that still exist.
     *
     * @return array<string, mixed>
     */
    private function rematerialize(int $encounterId): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT encounter_id, playthrough_id, encounter_key, gamets, initiator_character_id, target_character_id, outcome_operation_id '
            . 'FROM core_bgl_encounter WHERE encounter_id = :id',
            ['id' => $encounterId],
            ['id' => ParameterType::INTEGER]
        );
        if ($row === false) {
            throw new RuntimeException('The encounter disappeared before it could be rewritten.');
        }
        $transitions = $this->connection->fetchAllAssociative(
            'SELECT gamets, session_id, operation_id, gate, payload FROM core_bgl_encounter_transition '
            . 'WHERE encounter_id = :id ORDER BY gamets, transition_id',
            ['id' => $encounterId],
            ['id' => ParameterType::INTEGER]
        );
        $receipts = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT operation_id, kind, subject_key, status, detail FROM core_bgl_encounter_receipt WHERE encounter_id = :id',
            ['id' => $encounterId],
            ['id' => ParameterType::INTEGER]
        ) as $receipt) {
            $receipts[$receipt['operation_id'] . '|' . $receipt['subject_key']] = $receipt;
        }
        $state = [
            'outcome_operation_id' => (string) $row['outcome_operation_id'],
            'planned_result' => null,
            'planned_winning_side' => null,
            'participants' => [],
            'lines' => [],
            'loot_operation_id' => null,
            'bound_session' => null,
            'dispatch_session' => null,
            'state' => self::STATE_FAILED,
            'loot_override' => null,
        ];
        foreach ($transitions as $transition) {
            $state = $this->fold($state, $transition, $receipts);
        }
        $state = $this->finish($state, $receipts);
        $this->writeState($row, $state);

        return $this->view($this->mustFind((string) $row['playthrough_id'], (string) $row['encounter_key']));
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $transition
     * @param array<string, array<string, mixed>> $receipts
     * @return array<string, mixed>
     */
    private function fold(array $state, array $transition, array $receipts): array
    {
        $payload = $this->payload($transition['payload']);
        $session = (string) $transition['session_id'];
        $operationId = (string) $transition['operation_id'];
        switch ((string) $transition['gate']) {
            case 'reserve_outcome':
                $state['participants'] = [];
                foreach ($payload['participants'] as $participant) {
                    $state['participants'][] = [
                        'character_id' => (int) $participant['character_id'],
                        'side' => (string) $participant['side'],
                        'intended_outcome' => (string) $participant['intended_outcome'],
                    ];
                }
                $state['planned_result'] = $payload['planned_result'];
                $state['planned_winning_side'] = $payload['planned_winning_side'];
                $state['state'] = self::STATE_PENDING;
                $state['bound_session'] = $session;
                $state['dispatch_session'] = null;
                $state['lines'] = [];
                $state['loot_operation_id'] = null;
                $state['loot_override'] = null;
                break;
            case self::GATE_RESOLVE:
                $state['state'] = self::STATE_RESOLVING;
                $state['bound_session'] = $session;
                break;
            case self::GATE_DISPATCH:
                $state['state'] = self::STATE_APPLYING;
                $state['bound_session'] = $session;
                $state['dispatch_session'] = $session;
                break;
            case self::GATE_APPLY_OUTCOME:
                $state['state'] = self::STATE_APPLIED;
                $state['bound_session'] = null;
                $state['loot_override'] = null;
                $state['lines'] = [];
                break;
            case self::GATE_FAIL_OUTCOME:
            case 'release_outcome':
                $state['state'] = self::STATE_FAILED;
                $state['bound_session'] = null;
                $state['dispatch_session'] = null;
                $state['lines'] = [];
                $state['loot_operation_id'] = null;
                $state['loot_override'] = null;
                break;
            case 'decline_loot':
                $state['loot_override'] = 'not_available';
                break;
            case 'reserve_loot':
                $state['state'] = self::STATE_LOOT_PENDING;
                $state['bound_session'] = $session;
                $state['loot_operation_id'] = $operationId;
                $state['loot_override'] = null;
                $state['lines'] = [];
                foreach ($payload['lines'] as $line) {
                    $state['lines'][] = [
                        'source_character_id' => (int) $line['source_character_id'],
                        'recipient_character_id' => (int) $line['recipient_character_id'],
                        'item_key' => (string) $line['item_key'],
                        'count' => (int) $line['count'],
                        'gamets' => (int) $transition['gamets'],
                    ];
                }
                break;
            case self::GATE_APPLY_LOOT:
                $state['state'] = self::STATE_COMPLETE;
                $state['bound_session'] = null;
                break;
            case self::GATE_STOP_LOOT:
                $state['state'] = self::STATE_APPLIED;
                $state['bound_session'] = null;
                $state['lines'] = [];
                $state['loot_override'] = 'not_available';
                break;
            case self::GATE_FAIL_LOOT:
                $state['state'] = self::STATE_APPLIED;
                $state['bound_session'] = null;
                $state['lines'] = [];
                $state['loot_override'] = null;
                break;
            case 'release_loot':
                $state['state'] = self::STATE_APPLIED;
                $state['bound_session'] = null;
                $state['lines'] = [];
                // A save can contain a transfer whose receipt was lost. Never offer that stack again.
                $state['loot_override'] = 'not_available';
                break;
            default:
                throw new RuntimeException('The encounter evidence names an unknown gate.');
        }

        return $state;
    }

    /**
     * Fills native results from receipts. A success state without its receipts is evidence the ledger will not invent.
     *
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $receipts
     * @return array<string, mixed>
     */
    private function finish(array $state, array $receipts): array
    {
        $success = in_array($state['state'], [self::STATE_APPLIED, self::STATE_LOOT_PENDING, self::STATE_COMPLETE], true);
        foreach ($state['participants'] as $index => $participant) {
            $state['participants'][$index]['applied_outcome'] = null;
            if (!$success && $state['state'] !== self::STATE_APPLYING) {
                continue;
            }
            $receipt = $receipts[$state['outcome_operation_id'] . '|' . $participant['character_id']] ?? null;
            if ($receipt === null && !$success) {
                continue;
            }
            if ($receipt === null || $receipt['status'] !== 'applied' || ($receipt['detail'] !== $participant['intended_outcome'] && !($participant['intended_outcome'] === 'dead' && $receipt['detail'] === 'incapacitated'))) {
                throw new RuntimeException('Applied encounter evidence is missing an expected successful receipt.');
            }
            $state['participants'][$index]['applied_outcome'] = $receipt['detail'];
        }
        if ($success) {
            $state['result'] = $state['planned_result'];
            $state['winning_side'] = $state['planned_winning_side'];
        } else {
            $state['result'] = null;
            $state['winning_side'] = null;
        }
        if ($state['state'] === self::STATE_LOOT_PENDING || $state['state'] === self::STATE_COMPLETE) {
            $state['loot_status'] = $state['state'] === self::STATE_COMPLETE ? 'complete' : 'reserved';
            foreach ($state['lines'] as $index => $line) {
                $subject = $line['source_character_id'] . ':' . $line['recipient_character_id'] . ':' . $line['item_key'];
                $receipt = $receipts[$state['loot_operation_id'] . '|' . $subject] ?? null;
                $applied = $receipt !== null && $receipt['status'] === 'applied' && $receipt['detail'] === (string) $line['count'];
                if ($state['state'] === self::STATE_COMPLETE && !$applied) {
                    throw new RuntimeException('Completed loot evidence is missing an expected successful receipt.');
                }
                $state['lines'][$index]['status'] = $applied ? 'applied' : 'pending';
                $state['lines'][$index]['applied_count'] = $applied ? $line['count'] : 0;
            }
        } elseif ($state['state'] === self::STATE_APPLIED) {
            $state['lines'] = [];
            $state['loot_status'] = $state['loot_override'] ?? $this->lootAvailability($state['participants'], (string) $state['winning_side']);
        } else {
            $state['lines'] = [];
            $state['loot_status'] = 'locked';
        }
        $state['hold'] = match ($state['state']) {
            self::STATE_PENDING, self::STATE_RESOLVING, self::STATE_APPLYING => 'outcome',
            self::STATE_LOOT_PENDING => 'loot',
            default => null,
        };
        $state['expected_transition'] = match ($state['state']) {
            self::STATE_PENDING => self::GATE_RESOLVE,
            self::STATE_RESOLVING => self::GATE_DISPATCH,
            self::STATE_APPLYING => self::GATE_APPLY_OUTCOME,
            self::STATE_LOOT_PENDING => self::GATE_APPLY_LOOT,
            default => null,
        };

        return $state;
    }

    /**
     * @param array<string, mixed> $identity
     * @param array<string, mixed> $state
     */
    private function writeState(array $identity, array $state): void
    {
        $encounterId = (int) $identity['encounter_id'];
        $this->connection->executeStatement(
            'UPDATE core_bgl_encounter SET state = :state, planned_result = :planned_result, planned_winning_side = :planned_winning, '
            . 'result = :result, winning_side = :winning, loot_status = :loot_status, loot_operation_id = :loot_operation, '
            . 'expected_transition = :expected, bound_session = :bound_session, dispatch_session = :dispatch_session '
            . 'WHERE encounter_id = :id',
            [
                'state' => $state['state'],
                'planned_result' => $state['planned_result'],
                'planned_winning' => $state['planned_winning_side'],
                'result' => $state['result'],
                'winning' => $state['winning_side'],
                'loot_status' => $state['loot_status'],
                'loot_operation' => $state['loot_operation_id'],
                'expected' => $state['expected_transition'],
                'bound_session' => $state['bound_session'],
                'dispatch_session' => $state['dispatch_session'],
                'id' => $encounterId,
            ],
            ['id' => ParameterType::INTEGER]
        );
        $this->connection->executeStatement('DELETE FROM core_bgl_encounter_loot WHERE encounter_id = :id', ['id' => $encounterId], ['id' => ParameterType::INTEGER]);
        $this->connection->executeStatement('DELETE FROM core_bgl_encounter_hold WHERE encounter_id = :id', ['id' => $encounterId], ['id' => ParameterType::INTEGER]);
        $this->connection->executeStatement('DELETE FROM core_bgl_encounter_participant WHERE encounter_id = :id', ['id' => $encounterId], ['id' => ParameterType::INTEGER]);
        foreach ($state['participants'] as $participant) {
            $this->connection->executeStatement(
                'INSERT INTO core_bgl_encounter_participant (encounter_id, playthrough_id, character_id, side, intended_outcome, applied_outcome) '
                . 'VALUES (:id, :playthrough, :character, :side, :intended, :applied)',
                [
                    'id' => $encounterId,
                    'playthrough' => $identity['playthrough_id'],
                    'character' => $participant['character_id'],
                    'side' => $participant['side'],
                    'intended' => $participant['intended_outcome'],
                    'applied' => $participant['applied_outcome'],
                ],
                ['id' => ParameterType::INTEGER, 'character' => ParameterType::INTEGER]
            );
            if ($state['hold'] !== null) {
                $this->connection->executeStatement(
                    'INSERT INTO core_bgl_encounter_hold (playthrough_id, character_id, encounter_id, hold) VALUES (:playthrough, :character, :id, :hold)',
                    [
                        'playthrough' => $identity['playthrough_id'],
                        'character' => $participant['character_id'],
                        'id' => $encounterId,
                        'hold' => $state['hold'],
                    ],
                    ['id' => ParameterType::INTEGER, 'character' => ParameterType::INTEGER]
                );
            }
        }
        foreach ($state['lines'] as $line) {
            $this->connection->executeStatement(
                'INSERT INTO core_bgl_encounter_loot (encounter_id, playthrough_id, gamets, operation_id, source_character_id, '
                . 'recipient_character_id, item_key, requested_count, applied_count, status) VALUES (:id, :playthrough, :gamets, '
                . ':operation, :source, :recipient, :item, :requested, :applied, :status)',
                [
                    'id' => $encounterId,
                    'playthrough' => $identity['playthrough_id'],
                    'gamets' => (int) $line['gamets'],
                    'operation' => $state['loot_operation_id'],
                    'source' => $line['source_character_id'],
                    'recipient' => $line['recipient_character_id'],
                    'item' => $line['item_key'],
                    'requested' => $line['count'],
                    'applied' => $line['applied_count'],
                    'status' => $line['status'],
                ],
                [
                    'id' => ParameterType::INTEGER,
                    'gamets' => ParameterType::INTEGER,
                    'source' => ParameterType::INTEGER,
                    'recipient' => ParameterType::INTEGER,
                    'requested' => ParameterType::INTEGER,
                    'applied' => ParameterType::INTEGER,
                ]
            );
        }
    }

    private function cut(string $playthroughId, int $gamets): void
    {
        $scope = ['playthrough' => $playthroughId, 'gamets' => $gamets];
        $types = ['gamets' => ParameterType::INTEGER];
        $this->connection->executeStatement(
            'DELETE FROM core_bgl_encounter_receipt WHERE playthrough_id = :playthrough AND gamets > :gamets',
            $scope,
            $types
        );
        $this->connection->executeStatement(
            'DELETE FROM core_bgl_encounter_transition WHERE playthrough_id = :playthrough AND gamets > :gamets',
            $scope,
            $types
        );
        $this->connection->executeStatement(
            'DELETE FROM core_bgl_encounter e WHERE e.playthrough_id = :playthrough AND NOT EXISTS ('
            . 'SELECT 1 FROM core_bgl_encounter_transition t WHERE t.encounter_id = e.encounter_id)',
            ['playthrough' => $playthroughId]
        );
        $ids = $this->connection->fetchFirstColumn(
            'SELECT encounter_id FROM core_bgl_encounter WHERE playthrough_id = :playthrough ORDER BY encounter_id',
            ['playthrough' => $playthroughId]
        );
        foreach ($ids as $id) {
            $this->rematerialize((int) $id);
        }
    }

    private function releaseInFlight(string $playthroughId, int $gamets): void
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT encounter_id, state, outcome_operation_id, loot_operation_id, bound_session FROM core_bgl_encounter '
            . 'WHERE playthrough_id = :playthrough AND state IN (\'pending\', \'resolving\', \'applying\', \'loot_pending\') '
            . 'ORDER BY encounter_id',
            ['playthrough' => $playthroughId]
        );
        foreach ($rows as $row) {
            $latest = $this->latestEvidence((int) $row['encounter_id']);
            if ($latest > $gamets) {
                throw new RuntimeException('Encounter evidence remains after the game-time cut.');
            }
            $loot = $row['state'] === self::STATE_LOOT_PENDING;
            $this->appendTransition(
                (int) $row['encounter_id'],
                $playthroughId,
                $gamets,
                (string) $row['bound_session'],
                $loot ? (string) $row['loot_operation_id'] : (string) $row['outcome_operation_id'],
                $loot ? 'release_loot' : 'release_outcome',
                []
            );
            $this->rematerialize((int) $row['encounter_id']);
        }
    }

    private function hasFuture(string $playthroughId, int $gamets): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM core_bgl_encounter_transition WHERE playthrough_id = :playthrough AND gamets > :gamets '
            . 'UNION ALL SELECT 1 FROM core_bgl_encounter_receipt WHERE playthrough_id = :playthrough AND gamets > :gamets LIMIT 1',
            ['playthrough' => $playthroughId, 'gamets' => $gamets],
            ['gamets' => ParameterType::INTEGER]
        ) !== false;
    }

    private function lockPlaythrough(string $playthroughId): void
    {
        $this->connection->executeStatement(
            'SELECT 1 FROM core_playthrough WHERE playthrough_id = :playthrough FOR NO KEY UPDATE',
            ['playthrough' => $playthroughId]
        );
    }

    /** Locks the schedule owners in stable order before checking for outstanding travel. */
    private function lockForEncounter(string $playthroughId, array $ids, int $gamets): bool
    {
        sort($ids, SORT_NUMERIC);
        $schedules = new NpcScheduleDAO($this->connection);
        foreach ($ids as $id) {
            $schedules->lockCharacter($id);
        }
        $this->lockCharacters($ids);

        return $this->connection->fetchOne(
            "SELECT 1 FROM core_npc_schedule_occurrence WHERE playthrough_id = :playthrough "
            . "AND character_id IN (:characters) AND state IN ('reserved', 'deferred', 'dispatched') AND ends_at > :gamets LIMIT 1",
            ['playthrough' => $playthroughId, 'characters' => $ids, 'gamets' => $gamets],
            ['characters' => ArrayParameterType::INTEGER, 'gamets' => ParameterType::INTEGER]
        ) === false;
    }

    /**
     * @param list<int> $characterIds
     */
    private function lockCharacters(array $characterIds): void
    {
        $ids = array_values(array_unique($characterIds));
        sort($ids);
        foreach ($ids as $characterId) {
            $this->connection->executeStatement(
                "SELECT pg_advisory_xact_lock(hashtext('chim.bgl_encounter'), :character)",
                ['character' => $characterId],
                ['character' => ParameterType::INTEGER]
            );
        }
    }

    /**
     * @param list<int> $characterIds
     */
    private function held(string $playthroughId, array $characterIds): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM core_bgl_encounter_hold WHERE playthrough_id = :playthrough AND character_id IN (:characters) LIMIT 1',
            ['playthrough' => $playthroughId, 'characters' => array_values($characterIds)],
            ['characters' => ArrayParameterType::INTEGER]
        ) !== false;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function appendTransition(int $encounterId, string $playthroughId, int $gamets, string $session, string $operationId, string $gate, array $payload): void
    {
        $this->connection->executeStatement(
            'INSERT INTO core_bgl_encounter_transition (encounter_id, playthrough_id, gamets, session_id, operation_id, gate, payload) '
            . 'VALUES (:id, :playthrough, :gamets, :session, :operation, :gate, CAST(:payload AS jsonb))',
            [
                'id' => $encounterId,
                'playthrough' => $playthroughId,
                'gamets' => $gamets,
                'session' => $session,
                'operation' => $operationId,
                'gate' => $gate,
                'payload' => json_encode((object) $payload, JSON_THROW_ON_ERROR),
            ],
            ['id' => ParameterType::INTEGER, 'gamets' => ParameterType::INTEGER]
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insertReceipt(array $row, int $gamets, string $session, string $operationId, string $kind, string $subject, string $status, string $detail): void
    {
        $this->connection->executeStatement(
            'INSERT INTO core_bgl_encounter_receipt (encounter_id, playthrough_id, gamets, session_id, operation_id, kind, subject_key, status, detail) '
            . 'VALUES (:id, :playthrough, :gamets, :session, :operation, :kind, :subject, :status, :detail)',
            [
                'id' => $row['encounter_id'],
                'playthrough' => $row['playthrough_id'],
                'gamets' => $gamets,
                'session' => $session,
                'operation' => $operationId,
                'kind' => $kind,
                'subject' => $subject,
                'status' => $status,
                'detail' => $detail,
            ],
            ['id' => ParameterType::INTEGER, 'gamets' => ParameterType::INTEGER]
        );
    }

    private function outcomeReceiptsComplete(int $encounterId, string $operationId): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM core_bgl_encounter_participant p WHERE p.encounter_id = :id AND NOT EXISTS ('
            . 'SELECT 1 FROM core_bgl_encounter_receipt r WHERE r.encounter_id = p.encounter_id AND r.operation_id = :operation '
            . "AND r.kind = 'outcome' AND r.status = 'applied' AND r.subject_key = p.character_id::text AND (r.detail = p.intended_outcome OR (p.intended_outcome = 'dead' AND r.detail = 'incapacitated')))",
            ['id' => $encounterId, 'operation' => $operationId],
            ['id' => ParameterType::INTEGER]
        ) === false;
    }

    private function lootReceiptsComplete(int $encounterId, string $operationId): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM core_bgl_encounter_loot l WHERE l.encounter_id = :id AND l.operation_id = :operation AND NOT EXISTS ('
            . 'SELECT 1 FROM core_bgl_encounter_receipt r WHERE r.operation_id = l.operation_id AND r.kind = \'loot\' AND r.status = \'applied\' '
            . 'AND r.subject_key = l.source_character_id::text || \':\' || l.recipient_character_id::text || \':\' || l.item_key '
            . 'AND r.detail = l.requested_count::text)',
            ['id' => $encounterId, 'operation' => $operationId],
            ['id' => ParameterType::INTEGER]
        ) === false;
    }

    private function hasAppliedLoot(string $operationId): bool
    {
        return $this->connection->fetchOne(
            "SELECT 1 FROM core_bgl_encounter_receipt WHERE operation_id = :operation AND kind = 'loot' AND status = 'applied' LIMIT 1",
            ['operation' => $operationId]
        ) !== false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function find(string $playthroughId, string $encounterKey, bool $lock): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT encounter_id, playthrough_id, encounter_key, gamets, state, initiator_character_id, target_character_id, '
            . 'planned_result, planned_winning_side, result, winning_side, loot_status, outcome_operation_id, loot_operation_id, '
            . 'expected_transition, bound_session, dispatch_session FROM core_bgl_encounter '
            . 'WHERE playthrough_id = :playthrough AND encounter_key = :key' . ($lock ? ' FOR UPDATE' : ''),
            ['playthrough' => $playthroughId, 'key' => $encounterKey]
        );

        return $row === false ? null : $this->typed($row);
    }

    /**
     * @return array<string, mixed>
     */
    private function mustFind(string $playthroughId, string $encounterKey): array
    {
        return $this->find($playthroughId, $encounterKey, false)
            ?? throw new RuntimeException('The rewritten encounter could not be read.');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function typed(array $row): array
    {
        $row['encounter_id'] = (int) $row['encounter_id'];
        $row['gamets'] = (int) $row['gamets'];
        $row['initiator_character_id'] = (int) $row['initiator_character_id'];
        $row['target_character_id'] = (int) $row['target_character_id'];
        $row['result'] = $row['result'] === null ? null : (string) $row['result'];
        $row['winning_side'] = $row['winning_side'] === null ? null : (string) $row['winning_side'];
        $row['loot_operation_id'] = $row['loot_operation_id'] === null ? null : (string) $row['loot_operation_id'];
        $row['expected_transition'] = $row['expected_transition'] === null ? null : (string) $row['expected_transition'];
        $row['bound_session'] = $row['bound_session'] === null ? null : (string) $row['bound_session'];
        $row['dispatch_session'] = $row['dispatch_session'] === null ? null : (string) $row['dispatch_session'];

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function view(array $row): array
    {
        return [
            'encounter_key' => (string) $row['encounter_key'],
            'playthrough_id' => (string) $row['playthrough_id'],
            'gamets' => (int) $row['gamets'],
            'state' => (string) $row['state'],
            'outcome_operation_id' => (string) $row['outcome_operation_id'],
            'loot_operation_id' => $row['loot_operation_id'] === null ? null : (string) $row['loot_operation_id'],
            'expected_transition' => $row['expected_transition'] === null ? null : (string) $row['expected_transition'],
            'result' => $row['result'] === null ? null : (string) $row['result'],
            'winning_side' => $row['winning_side'] === null ? null : (string) $row['winning_side'],
            'loot_status' => (string) $row['loot_status'],
            'initiator' => (int) $row['initiator_character_id'],
            'latest_gamets' => $this->latestEvidence((int) $row['encounter_id']),
            'participants' => $this->rosterRows($row['encounter_id']),
            'loot' => $this->lootRows($row['encounter_id']),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rosterRows(int $encounterId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT character_id, side, intended_outcome, applied_outcome FROM core_bgl_encounter_participant '
            . 'WHERE encounter_id = :id ORDER BY character_id',
            ['id' => $encounterId],
            ['id' => ParameterType::INTEGER]
        );
        foreach ($rows as $index => $participant) {
            $rows[$index] = [
                'character_id' => (int) $participant['character_id'],
                'side' => (string) $participant['side'],
                'intended_outcome' => (string) $participant['intended_outcome'],
                'applied_outcome' => $participant['applied_outcome'] === null ? null : (string) $participant['applied_outcome'],
            ];
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lootRows(int $encounterId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT source_character_id, recipient_character_id, item_key, requested_count, applied_count, status '
            . 'FROM core_bgl_encounter_loot WHERE encounter_id = :id ORDER BY loot_id',
            ['id' => $encounterId],
            ['id' => ParameterType::INTEGER]
        );
        foreach ($rows as $index => $line) {
            $rows[$index] = [
                'source_character_id' => (int) $line['source_character_id'],
                'recipient_character_id' => (int) $line['recipient_character_id'],
                'item_key' => (string) $line['item_key'],
                'requested_count' => (int) $line['requested_count'],
                'applied_count' => (int) $line['applied_count'],
                'status' => (string) $line['status'],
            ];
        }

        return $rows;
    }

    /**
     * @return array{character_id: int, side: string, intended_outcome: string, applied_outcome: ?string}|null
     */
    private function participant(int $encounterId, int $characterId): ?array
    {
        foreach ($this->rosterRows($encounterId) as $participant) {
            if ($participant['character_id'] === $characterId) {
                return $participant;
            }
        }

        return null;
    }

    /**
     * @return array{requested_count: int}|null
     */
    private function lootLine(int $encounterId, int $sourceId, int $recipientId, string $itemKey): ?array
    {
        foreach ($this->lootRows($encounterId) as $line) {
            if ($line['source_character_id'] === $sourceId && $line['recipient_character_id'] === $recipientId && $line['item_key'] === $itemKey) {
                return $line;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $participants
     */
    private function lootAvailability(array $participants, string $winningSide): string
    {
        if (!in_array($winningSide, ['aggressor', 'defender'], true)) {
            return 'not_available';
        }
        foreach ($participants as $participant) {
            if (in_array($participant['applied_outcome'], self::DEFEATED, true) && $participant['side'] !== $winningSide) {
                return 'available';
            }
        }

        return 'not_available';
    }

    private function latestEvidence(int $encounterId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT GREATEST('
            . 'COALESCE((SELECT MAX(gamets) FROM core_bgl_encounter_transition WHERE encounter_id = :id), 0), '
            . 'COALESCE((SELECT MAX(gamets) FROM core_bgl_encounter_receipt WHERE encounter_id = :id), 0))',
            ['id' => $encounterId],
            ['id' => ParameterType::INTEGER]
        );
    }

    private function pruneTerminal(string $playthroughId): void
    {
        $this->connection->executeStatement(
            'DELETE FROM core_bgl_encounter WHERE encounter_id IN (SELECT encounter_id FROM core_bgl_encounter '
            . "WHERE playthrough_id = :playthrough AND state IN ('complete', 'failed') "
            . 'ORDER BY gamets DESC, encounter_id DESC OFFSET ' . self::MAX_TERMINAL . ')',
            ['playthrough' => $playthroughId]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('An encounter transition payload is not an object.');
        }

        return $decoded;
    }

    private function checkAcknowledgement(mixed $expectedTransition, mixed $status, string $applyGate, string $failGate): void
    {
        if ($expectedTransition !== $applyGate && $expectedTransition !== $failGate) {
            throw new InvalidArgumentException('The acknowledgement gate is not one this operation can complete.');
        }
        if ($status !== 'applied' && $status !== 'failed') {
            throw new InvalidArgumentException('An acknowledgement status must be applied or failed.');
        }
    }

    private function outcomeWord(mixed $outcome, string $label): string
    {
        if (!is_string($outcome) || !in_array($outcome, self::OUTCOMES, true)) {
            throw new InvalidArgumentException("The {$label} must be one of the encounter outcomes.");
        }

        return $outcome;
    }

    private function itemKey(mixed $itemKey): string
    {
        if (is_string($itemKey) && preg_match(self::ITEM, $itemKey) === 1) {
            return $itemKey;
        }
        $parts = is_string($itemKey) ? explode(':', $itemKey) : [];
        if (count($parts) !== 2 || strlen($parts[0]) > 128
            || trim($parts[0]) !== $parts[0] || strpbrk($parts[0], '/\\') !== false
            || preg_match('/\A[\x20-\x7e]+[.](esm|esp|esl)\z/i', $parts[0]) !== 1
            || preg_match('/\A00(?!000000)[0-9a-f]{6}\z/i', $parts[1]) !== 1
        ) {
            throw new InvalidArgumentException('A loot item needs a plugin and a nonzero local FormID.');
        }

        return strtolower($parts[0] . ':' . $parts[1]);
    }

    private function playthrough(mixed $playthroughId): string
    {
        return $this->uuid($playthroughId, 'playthrough ID');
    }

    private function uuid(mixed $value, string $label): string
    {
        if (!is_string($value) || preg_match(self::UUID, $value) !== 1) {
            throw new InvalidArgumentException("The {$label} must be a lowercase UUID.");
        }

        return $value;
    }

    private function character(mixed $characterId, string $label): int
    {
        if (!is_int($characterId) || $characterId < 1) {
            throw new InvalidArgumentException("The {$label} must be a positive character id.");
        }

        return $characterId;
    }

    private function checkGamets(mixed $gamets): void
    {
        if (!is_int($gamets) || $gamets < 0 || $gamets > self::GAMETS_MAX) {
            throw new InvalidArgumentException('A game time must be between 0 and ' . self::GAMETS_MAX . '.');
        }
    }

    private function sameId(mixed $offered, mixed $stored): bool
    {
        return is_string($offered) && is_string($stored) && $offered === $stored;
    }

    private function newId(): string
    {
        $hex = bin2hex(random_bytes(16));

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array{outcome: string, reason: string, encounter?: array<string, mixed>}
     */
    private function refused(string $reason, ?array $row = null): array
    {
        $refusal = ['outcome' => self::REJECTED, 'reason' => $reason];
        if ($row !== null) {
            $refusal['encounter'] = $this->view($row);
        }

        return $refusal;
    }
}
