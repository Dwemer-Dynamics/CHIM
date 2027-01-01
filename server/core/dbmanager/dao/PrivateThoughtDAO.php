<?php

/**
 * Stores and reads the private thought an NPC kept about one of its own spoken dialogue lines.
 *
 * Thoughts live in core_npc_private_thought, a table of their own keyed by
 * the dialogue event (ON DELETE CASCADE), so no entity, edit API, search,
 * plugin payload or event projection ever reads them by accident, and a
 * rollback, prune or delete of the event removes its thought with it.
 *
 * A thought is attached once: one per event, and one per playthrough, request
 * and owner. The insert reads the event in the same statement and only accepts
 * a dialogue line of that playthrough and request, spoken by the owner, that
 * is still pending or is heard. Heard means spoken and confirmed by the game
 * with reason played, which the game sends when the line starts, or is shown
 * without audio; it does not mean the line played to its end. A missing,
 * deleted, cancelled, assumed, interrupted or foreign event inserts nothing,
 * so a late reply can never trip the foreign key or land on the wrong line.
 * When a pending line closes unheard, a trigger deletes its thought in the same transaction.
 *
 * Reads join the event again and return a thought only while that line is heard.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class PrivateThoughtDAO
{
    // A line that counts as heard: spoken and confirmed by the game as played (started or shown, not played to its end).
    private const HEARD_SQL = "e.dialogue_status = 'spoken' "
        . "AND e.context_metadata ->> 'speech_confirmation' = 'confirmed' "
        . "AND e.context_metadata ->> 'reason' = 'played'";

    // The event belongs to the thought: same playthrough and request, a dialogue line said by the owner.
    private const OWNED_SQL = "e.event_type = 'dialogue' AND e.playthrough_id = t.playthrough_id "
        . 'AND e.request_id = t.request_id AND e.characters_present @> CAST(:speaker AS JSONB)';

    private static ?self $instance = null;

    /**
     * Creates a DAO connected to the shared EntityManager.
     */
    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Configures the shared DAO instance.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /**
     * Tells whether the shared DAO instance has been configured.
     */
    public static function isConfigured(): bool
    {
        return self::$instance !== null;
    }

    /**
     * Attaches a thought to one dialogue event once; returns whether it was stored.
     *
     * The event row is read with FOR SHARE in the same statement, which
     * conflicts with both a delete and the update that closes the line. A
     * close or delete that came first is waited for and the row is checked
     * again, so a line closed unheard or deleted inserts nothing instead of
     * failing the foreign key. A close that comes later waits for this
     * insert to commit, and the purge trigger then sees and deletes the
     * thought. An event that already has a thought, or a request whose owner
     * already stored one, keeps the first.
     */
    public static function attach(
        int $eventId,
        string $playthroughId,
        string $requestId,
        int $ownerCharacterId,
        string $ownerName,
        string $thought
    ): bool {
        return self::connection()->executeStatement(
            'INSERT INTO core_npc_private_thought '
            . '(event_id, playthrough_id, request_id, owner_character_id, owner_name, thought, created_at) '
            // Parameters in a SELECT list are untyped, so they are cast to the column types.
            . 'SELECT e.id, e.playthrough_id, e.request_id, CAST(:owner AS INTEGER), CAST(:name AS TEXT), CAST(:thought AS TEXT), NOW() '
            . 'FROM core_context_event e '
            . "WHERE e.id = :id AND e.event_type = 'dialogue' AND e.playthrough_id = CAST(:playthrough AS UUID) "
            . 'AND e.request_id = :request AND e.characters_present @> CAST(:speaker AS JSONB) '
            . "AND (e.dialogue_status = 'pending' OR (" . self::HEARD_SQL . ')) '
            . 'FOR SHARE OF e '
            . 'ON CONFLICT DO NOTHING',
            [
                'id' => $eventId,
                'playthrough' => $playthroughId,
                'request' => $requestId,
                'owner' => $ownerCharacterId,
                'name' => $ownerName,
                'thought' => $thought,
                'speaker' => self::speaker($ownerCharacterId),
            ],
            ['id' => ParameterType::INTEGER, 'owner' => ParameterType::INTEGER]
        ) === 1;
    }

    /**
     * Returns the owner's thoughts on the given events, newest event first, by event ID, at most $limit.
     *
     * Only events of this playthrough that the owner said and that were heard
     * count; any other ID is ignored, so the caller cannot widen the read.
     *
     * @param list<int> $eventIds
     * @return array<int, string>
     */
    public static function findForOwner(string $playthroughId, int $ownerCharacterId, array $eventIds, int $limit): array
    {
        if ($eventIds === [] || $limit < 1) {
            return [];
        }
        $rows = self::connection()->fetchAllKeyValue(
            'SELECT t.event_id, t.thought FROM core_npc_private_thought t '
            . 'JOIN core_context_event e ON e.id = t.event_id '
            . 'WHERE t.event_id IN (:ids) AND t.playthrough_id = CAST(:playthrough AS UUID) '
            . 'AND t.owner_character_id = :owner AND ' . self::OWNED_SQL . ' AND ' . self::HEARD_SQL . ' '
            . 'ORDER BY t.event_id DESC LIMIT :limit',
            [
                'ids' => $eventIds,
                'playthrough' => $playthroughId,
                'owner' => $ownerCharacterId,
                'speaker' => self::speaker($ownerCharacterId),
                'limit' => $limit,
            ],
            ['ids' => ArrayParameterType::INTEGER, 'owner' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );
        $thoughts = [];
        foreach ($rows as $eventId => $thought) {
            $thoughts[(int) $eventId] = (string) $thought;
        }

        return $thoughts;
    }

    /**
     * Returns the owner and thought of one heard event of a playthrough, for the local viewer, or null.
     *
     * The owner's character ID is checked against the event's speaker, so the
     * stored name is only shown for the line that NPC said.
     *
     * @return array{owner: string, text: string}|null
     */
    public static function findForViewer(string $playthroughId, int $eventId): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT t.owner_name, t.thought FROM core_npc_private_thought t '
            . 'JOIN core_context_event e ON e.id = t.event_id '
            . 'WHERE t.event_id = :id AND t.playthrough_id = CAST(:playthrough AS UUID) '
            . "AND e.event_type = 'dialogue' AND e.playthrough_id = t.playthrough_id AND e.request_id = t.request_id "
            . "AND e.characters_present @> jsonb_build_array(jsonb_build_object('role', 'speaker', 'character_id', t.owner_character_id)) "
            . 'AND ' . self::HEARD_SQL,
            ['id' => $eventId, 'playthrough' => $playthroughId],
            ['id' => ParameterType::INTEGER]
        );
        if ($row === false) {
            return null;
        }

        return [
            'owner' => (string) $row['owner_name'],
            'text' => (string) $row['thought'],
        ];
    }

    /**
     * Returns the owner and thought for each heard event in $eventIds of a playthrough, keyed by event ID.
     *
     * Accepts an optional connection so callers inside an existing read snapshot can reuse it directly.
     * Only heard dialogue lines spoken by each thought's owner are returned.
     *
     * @param list<int> $eventIds
     * @return array<int, array{owner: string, text: string}>
     */
    public static function findForViewerBatch(string $playthroughId, array $eventIds, ?Connection $connection = null): array
    {
        if ($eventIds === []) {
            return [];
        }
        $db = $connection ?? self::connection();
        $rows = $db->fetchAllAssociative(
            'SELECT t.event_id, t.owner_name, t.thought FROM core_npc_private_thought t '
            . 'JOIN core_context_event e ON e.id = t.event_id '
            . 'WHERE t.event_id IN (:ids) AND t.playthrough_id = CAST(:playthrough AS UUID) '
            . "AND e.event_type = 'dialogue' AND e.playthrough_id = t.playthrough_id AND e.request_id = t.request_id "
            . "AND e.characters_present @> jsonb_build_array(jsonb_build_object('role', 'speaker', 'character_id', t.owner_character_id)) "
            . 'AND ' . self::HEARD_SQL,
            ['ids' => $eventIds, 'playthrough' => $playthroughId],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $thoughts = [];
        foreach ($rows as $row) {
            $thoughts[(int) $row['event_id']] = [
                'owner' => (string) $row['owner_name'],
                'text' => (string) $row['thought'],
            ];
        }

        return $thoughts;
    }

    /**
     * Encodes the characters_present entry that marks the owner as the line's speaker.
     */
    private static function speaker(int $ownerCharacterId): string
    {
        return json_encode([['role' => 'speaker', 'character_id' => $ownerCharacterId]], JSON_THROW_ON_ERROR);
    }

    /**
     * Returns the database connection of the configured DAO.
     */
    private static function connection(): Connection
    {
        $dao = self::$instance ?? throw new LogicException('Database::boot() must be called before private thoughts are used.');

        return $dao->entityManager->getConnection();
    }
}
