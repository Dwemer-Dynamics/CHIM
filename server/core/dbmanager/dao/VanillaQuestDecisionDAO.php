<?php

/**
 * Reads the vanilla quest rules and records one vanilla quest decision per played NPC reply.
 *
 * Every write and every timeline check runs in one short transaction that
 * holds the active playthrough row (PlaythroughDAO::withActivePlaythrough) and
 * requires the request's load session to be the one the server follows. No
 * model or game call ever runs inside one.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class VanillaQuestDecisionDAO
{
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';

    // The hand-kept list is small; more rows than this is a mistake and is not read past.
    private const MAX_RULES = 500;

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application's EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Returns every rule, oldest first, at most 500.
     *
     * @return list<array{rule_kind: string, quest_plugin: ?string, quest_editor_id: ?string, quest_type: ?string,
     *     target_plugin: ?string, target_editor_id: ?string}>
     */
    public static function rules(): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT rule_kind, quest_plugin, quest_editor_id, quest_type, target_plugin, target_editor_id '
            . 'FROM core_vanilla_quest_rule ORDER BY rule_id LIMIT ' . self::MAX_RULES
        );

        return array_map(static fn (array $row): array => [
            'rule_kind' => (string) $row['rule_kind'],
            'quest_plugin' => self::text($row['quest_plugin']),
            'quest_editor_id' => self::text($row['quest_editor_id']),
            'quest_type' => self::text($row['quest_type']),
            'target_plugin' => self::text($row['target_plugin']),
            'target_editor_id' => self::text($row['target_editor_id']),
        ], $rows);
    }

    /**
     * Counts the playthrough's live decisions the game reported as run in the last $seconds seconds.
     *
     * A run the player cancelled, the game refused or a newer decision replaced was never reported, so it
     * does not count.
     */
    public static function runsSince(string $playthroughId, int $seconds): int
    {
        return (int) self::connection()->fetchOne(
            'SELECT COUNT(*) FROM core_vanilla_quest_decision WHERE playthrough_id = :playthrough AND ran_at IS NOT NULL '
            . 'AND ran_at > CURRENT_TIMESTAMP - make_interval(secs => :seconds)',
            ['playthrough' => $playthroughId, 'seconds' => max(0, $seconds)]
        );
    }

    /**
     * Marks one live "run" decision as run by the game, once; answers whether this call marked it.
     *
     * The timeline is checked in the same transaction, and the action ID must be the one the decision sent,
     * so only the game that got the order can report it. A repeated report changes nothing.
     *
     * @return array{outcome: string, marked?: bool, reason?: string}
     */
    public static function markRan(string $playthroughId, string $sessionId, int $messageId, string $actionId): array
    {
        $outcome = PlaythroughDAO::withActivePlaythrough($playthroughId, static function () use ($playthroughId, $sessionId, $messageId, $actionId): array {
            if (!PlaythroughDAO::companionCommentSessionMatches($playthroughId, $sessionId)) {
                return ['outcome' => self::REJECTED, 'reason' => 'inactive_session'];
            }
            $marked = self::connection()->fetchOne(
                'UPDATE core_vanilla_quest_decision SET ran_at = CURRENT_TIMESTAMP WHERE playthrough_id = :playthrough '
                . "AND message_id = :message AND outcome = 'run' AND mode = 'live' AND ran_at IS NULL "
                . "AND result->>'action_id' = :action RETURNING decision_id",
                ['playthrough' => $playthroughId, 'message' => $messageId, 'action' => $actionId]
            );

            return ['outcome' => self::ACCEPTED, 'marked' => $marked !== false];
        });

        return $outcome['outcome'] === PlaythroughDAO::ACCEPTED
            ? $outcome['result']
            : ['outcome' => self::REJECTED, 'reason' => (string) ($outcome['reason'] ?? 'inactive_playthrough')];
    }

    /**
     * Checks the timeline before a decision and returns the stored decision of this reply, if there is one.
     *
     * @return array{outcome: string, existing?: ?array<string, mixed>, reason?: string}
     */
    public static function preflight(string $playthroughId, string $sessionId, int $messageId): array
    {
        $outcome = PlaythroughDAO::withActivePlaythrough($playthroughId, static function () use ($playthroughId, $sessionId, $messageId): array {
            if (!PlaythroughDAO::companionCommentSessionMatches($playthroughId, $sessionId)) {
                return ['outcome' => self::REJECTED, 'reason' => 'inactive_session'];
            }

            return ['outcome' => self::ACCEPTED, 'existing' => self::find(self::connection(), $playthroughId, $messageId)];
        });

        return $outcome['outcome'] === PlaythroughDAO::ACCEPTED
            ? $outcome['result']
            : ['outcome' => self::REJECTED, 'reason' => (string) ($outcome['reason'] ?? 'inactive_playthrough')];
    }

    /**
     * Stores one decision unless this reply already has one, and returns the decision that is stored.
     *
     * The timeline is checked again in the same transaction: a save, load or
     * switch since the preflight refuses it. A concurrent request for the same
     * reply loses the insert and gets the first decision back.
     *
     * @param array{request_id: string, mode: string, outcome: string, reason: ?string, options_count: int,
     *     chosen_info: ?string, chosen_quest: ?string, probability: ?float, result: array<string, mixed>} $decision
     * @return array{outcome: string, decision?: array<string, mixed>, inserted?: bool, reason?: string}
     */
    public static function record(string $playthroughId, string $sessionId, int $messageId, array $decision): array
    {
        $outcome = PlaythroughDAO::withActivePlaythrough($playthroughId, static function () use ($playthroughId, $sessionId, $messageId, $decision): array {
            if (!PlaythroughDAO::companionCommentSessionMatches($playthroughId, $sessionId)) {
                return ['outcome' => self::REJECTED, 'reason' => 'inactive_session'];
            }
            $connection = self::connection();
            // Split speech has several message IDs for one player request. Only one may offer a live action.
            if ($decision['outcome'] === 'run' && $connection->fetchOne(
                "SELECT 1 FROM core_vanilla_quest_decision WHERE playthrough_id = :playthrough AND session_id = :session "
                . "AND request_id = :request AND outcome = 'run' LIMIT 1",
                ['playthrough' => $playthroughId, 'session' => $sessionId, 'request' => $decision['request_id']]
            ) !== false) {
                $decision['outcome'] = 'none';
                $decision['reason'] = 'already_offered';
                $decision['result'] = [];
            }
            $inserted = $connection->fetchOne(
                'INSERT INTO core_vanilla_quest_decision (playthrough_id, session_id, message_id, request_id, mode, outcome, reason, '
                . 'options_count, chosen_info, chosen_quest, probability, result) VALUES (:playthrough, :session, :message, :request, '
                . ':mode, :outcome, :reason, :options, :info, :quest, :probability, CAST(:result AS JSONB)) '
                . 'ON CONFLICT (playthrough_id, message_id) DO NOTHING RETURNING decision_id',
                [
                    'playthrough' => $playthroughId,
                    'session' => $sessionId,
                    'message' => $messageId,
                    'request' => $decision['request_id'],
                    'mode' => $decision['mode'],
                    'outcome' => $decision['outcome'],
                    'reason' => $decision['reason'],
                    'options' => $decision['options_count'],
                    'info' => $decision['chosen_info'],
                    'quest' => $decision['chosen_quest'],
                    'probability' => $decision['probability'],
                    // Always a JSON object, as the table's check requires: an empty result (every outcome
                    // but shadow and run) would otherwise encode as the array [] and the insert would fail.
                    'result' => json_encode((object) $decision['result'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ]
            );
            $stored = self::find($connection, $playthroughId, $messageId);
            if ($stored === null) {
                throw new LogicException('A vanilla quest decision was neither stored nor found.');
            }

            return ['outcome' => self::ACCEPTED, 'decision' => $stored, 'inserted' => $inserted !== false];
        }, serializeDialogue: true);

        return $outcome['outcome'] === PlaythroughDAO::ACCEPTED
            ? $outcome['result']
            : ['outcome' => self::REJECTED, 'reason' => (string) ($outcome['reason'] ?? 'inactive_playthrough')];
    }

    /**
     * Reads the stored decision of one reply.
     *
     * @return array{decision_id: int, session_id: string, mode: string, outcome: string, reason: ?string, result: array<string, mixed>}|null
     */
    private static function find(Connection $connection, string $playthroughId, int $messageId): ?array
    {
        $row = $connection->fetchAssociative(
            'SELECT decision_id, session_id, mode, outcome, reason, result FROM core_vanilla_quest_decision '
            . 'WHERE playthrough_id = :playthrough AND message_id = :message',
            ['playthrough' => $playthroughId, 'message' => $messageId]
        );
        if ($row === false) {
            return null;
        }
        $result = json_decode((string) $row['result'], true);

        return [
            'decision_id' => (int) $row['decision_id'],
            'session_id' => (string) $row['session_id'],
            'mode' => (string) $row['mode'],
            'outcome' => (string) $row['outcome'],
            'reason' => self::text($row['reason']),
            'result' => is_array($result) ? $result : [],
        ];
    }

    /**
     * Returns a nullable text column as a string or null.
     */
    private static function text(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /**
     * Returns the connection behind the shared EntityManager.
     */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
    }
}
