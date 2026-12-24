<?php

/**
 * Provides persistence for the letters the player and Background Life NPCs send each other by courier.
 *
 * A letter is a core_bgl_letter row; a null author or recipient is the
 * player. What happened to it since is a list of receipts in
 * core_bgl_letter_courier_receipt, one per state and each with the game time
 * it happened, so loading an earlier save takes back whatever came after it.
 * A letter from the player is requested (a courier was sent for it),
 * collected (the courier took it and the fee), then received by the NPC once
 * the travel time has passed. A letter from an NPC can be read by the player.
 * Either can be discussed, the first time it comes up face to face.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use LogicException;

final class BglLetterDAO
{
    // Receipt states of the letters the player writes, and of the letters both sides talk about.
    public const REQUESTED = 'requested';
    public const COLLECTED = 'collected';
    public const RECEIVED = 'received';
    public const READ = 'read';
    public const DISCUSSED = 'discussed';
    private const STATES = [self::REQUESTED, self::COLLECTED, self::RECEIVED, self::READ, self::DISCUSSED];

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
     * Stores a letter the player wrote to an NPC and returns its ID.
     *
     * @param array{playthrough_id: string, gamets: int, recipient_character_id: int, title: string, body: string,
     *     in_reply_to: ?int, fee: int} $row
     */
    public static function insertPlayerLetter(array $row): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            'INSERT INTO core_bgl_letter (playthrough_id, gamets, author_character_id, recipient_character_id, title, body, '
            . "delivery, run_id, in_reply_to, fee, created_at) VALUES (:playthrough_id, :gamets, NULL, :recipient_character_id, "
            . ":title, :body, 'stored', NULL, :in_reply_to, :fee, NOW()) RETURNING id",
            $row,
            ['gamets' => ParameterType::INTEGER, 'recipient_character_id' => ParameterType::INTEGER, 'fee' => ParameterType::INTEGER]
        );
    }

    /**
     * Returns one letter of the playthrough as {id, author_character_id, recipient_character_id, gamets, title, body}, or null.
     *
     * @return array{id: int, author_character_id: ?int, recipient_character_id: ?int, gamets: int, title: string, body: string}|null
     */
    public static function findLetter(string $playthroughId, int $letterId): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT id, author_character_id, recipient_character_id, gamets, title, body FROM core_bgl_letter '
            . 'WHERE playthrough_id = :playthrough AND id = :id',
            ['playthrough' => $playthroughId, 'id' => $letterId],
            ['id' => ParameterType::INTEGER]
        );

        return $row === false ? null : [
            'id' => (int) $row['id'],
            'author_character_id' => $row['author_character_id'] === null ? null : (int) $row['author_character_id'],
            'recipient_character_id' => $row['recipient_character_id'] === null ? null : (int) $row['recipient_character_id'],
            'gamets' => (int) $row['gamets'],
            'title' => (string) $row['title'],
            'body' => (string) $row['body'],
        ];
    }

    /**
     * Tells whether a letter of the playthrough already has this title, whatever its case.
     */
    public static function titleTaken(string $playthroughId, string $title): bool
    {
        return self::getInstance()->connection()->fetchOne(
            'SELECT 1 FROM core_bgl_letter WHERE playthrough_id = :playthrough AND lower(title) = lower(:title) LIMIT 1',
            ['playthrough' => $playthroughId, 'title' => $title]
        ) !== false;
    }

    /**
     * Tells whether a letter from the player to this NPC is still waiting for the courier to collect it.
     */
    public static function hasLetterAwaitingCourier(string $playthroughId, int $characterId): bool
    {
        return self::getInstance()->connection()->fetchOne(
            'SELECT 1 FROM core_bgl_letter l WHERE l.playthrough_id = :playthrough AND l.author_character_id IS NULL '
            . 'AND l.recipient_character_id = :character AND ' . self::lacks('l', self::COLLECTED) . ' LIMIT 1',
            ['playthrough' => $playthroughId, 'character' => $characterId],
            ['character' => ParameterType::INTEGER]
        ) !== false;
    }

    /**
     * Counts the letters the player wrote after the given game time.
     */
    public static function countPlayerLettersSince(string $playthroughId, int $gamets): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            'SELECT COUNT(*) FROM core_bgl_letter WHERE playthrough_id = :playthrough AND author_character_id IS NULL AND gamets > :gamets',
            ['playthrough' => $playthroughId, 'gamets' => $gamets],
            ['gamets' => ParameterType::INTEGER]
        );
    }

    /**
     * Returns the player's letters the courier has not collected yet, oldest first.
     *
     * requested_seconds is how many real seconds ago a courier was first asked for the letter, or null when none was yet.
     *
     * @return list<array{id: int, recipient_character_id: int, recipient: string, fee: int, requested_seconds: ?int}>
     */
    public static function findAwaitingCourier(string $playthroughId, int $gamets, int $limit): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT l.id, l.recipient_character_id, n.canonical_name AS recipient, l.fee, '
            . 'EXTRACT(EPOCH FROM (NOW() - r.created_at)) AS requested_seconds FROM core_bgl_letter l '
            . 'JOIN core_npc n ON n.character_id = l.recipient_character_id '
            . "LEFT JOIN core_bgl_letter_courier_receipt r ON r.letter_id = l.id AND r.state = 'requested' AND r.gamets <= :gamets "
            . 'WHERE l.playthrough_id = :playthrough AND l.author_character_id IS NULL AND l.recipient_character_id IS NOT NULL '
            . 'AND l.gamets <= :gamets AND ' . self::lacks('l', self::COLLECTED) . ' ORDER BY l.gamets, l.id LIMIT :limit',
            ['playthrough' => $playthroughId, 'gamets' => $gamets, 'limit' => max(1, $limit)],
            ['gamets' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'recipient_character_id' => (int) $row['recipient_character_id'],
            'recipient' => (string) $row['recipient'],
            'fee' => (int) $row['fee'],
            'requested_seconds' => $row['requested_seconds'] === null ? null : (int) $row['requested_seconds'],
        ], $rows);
    }

    /**
     * Returns the collected letters whose travel time has passed and that their NPC has not received yet, oldest first.
     *
     * due_gamets is when the letter arrives: the collection's game time plus $delayGamets. $offset skips that many
     * letters of the list, for a caller that reads it page by page.
     *
     * @return list<array{id: int, recipient_character_id: int, due_gamets: int}>
     */
    public static function findDueDeliveries(string $playthroughId, int $gamets, int $delayGamets, int $limit, int $offset = 0): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT l.id, l.recipient_character_id, c.gamets + :delay AS due_gamets FROM core_bgl_letter l '
            . "JOIN core_bgl_letter_courier_receipt c ON c.letter_id = l.id AND c.state = 'collected' "
            . 'WHERE l.playthrough_id = :playthrough AND l.author_character_id IS NULL AND l.recipient_character_id IS NOT NULL '
            . 'AND c.gamets + :delay <= :gamets AND ' . self::lacks('l', self::RECEIVED) . ' ORDER BY c.gamets, l.id LIMIT :limit OFFSET :offset',
            ['playthrough' => $playthroughId, 'gamets' => $gamets, 'delay' => $delayGamets, 'limit' => max(1, $limit), 'offset' => max(0, $offset)],
            ['gamets' => ParameterType::INTEGER, 'delay' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'recipient_character_id' => (int) $row['recipient_character_id'],
            'due_gamets' => (int) $row['due_gamets'],
        ], $rows);
    }

    /**
     * Records one receipt of a letter in the active load; false when the load changed or the receipt already exists.
     *
     * A receipt is never earlier than its letter. A repeated receipt is not a second row.
     */
    public static function addReceipt(string $playthroughId, string $sessionId, int $letterId, int $gamets, string $state): bool
    {
        if ($letterId < 1 || $gamets < 0 || !in_array($state, self::STATES, true)) {
            throw new InvalidArgumentException('Invalid letter receipt.');
        }
        $result = PlaythroughDAO::withActivePlaythrough($playthroughId, static function () use ($playthroughId, $sessionId, $letterId, $gamets, $state): bool {
            if (!PlaythroughDAO::companionCommentSessionMatches($playthroughId, $sessionId)) {
                return false;
            }

            return self::insertReceipt(self::getInstance()->connection(), $playthroughId, $sessionId, [$letterId], $gamets, $state) === 1;
        });

        return $result['outcome'] === PlaythroughDAO::ACCEPTED && $result['result'] === true;
    }

    /**
     * Returns the letters from the player this NPC received and has not answered yet, oldest first.
     *
     * A letter counts as answered once the NPC wrote to the player after receiving it, or wrote a letter that names it.
     *
     * @return list<array{id: int, title: string, body: string, received_gamets: int}>
     */
    public static function findUnansweredFromPlayer(string $playthroughId, int $characterId, int $gamets, int $limit): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT l.id, l.title, l.body, r.gamets AS received_gamets FROM core_bgl_letter l '
            . "JOIN core_bgl_letter_courier_receipt r ON r.letter_id = l.id AND r.state = 'received' AND r.gamets <= :gamets "
            . 'WHERE l.playthrough_id = :playthrough AND l.author_character_id IS NULL AND l.recipient_character_id = :character '
            . 'AND NOT ' . self::answered('l', 'r') . ' ORDER BY r.gamets, l.id LIMIT :limit',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'gamets' => $gamets, 'limit' => max(1, $limit)],
            ['character' => ParameterType::INTEGER, 'gamets' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'body' => (string) $row['body'],
            'received_gamets' => (int) $row['received_gamets'],
        ], $rows);
    }

    /**
     * Returns the letters from the player this NPC received after $sinceGamets, answered or not, newest first.
     *
     * @return list<array{id: int, title: string, body: string, received_gamets: int}>
     */
    public static function findRecentFromPlayer(string $playthroughId, int $characterId, int $gamets, int $sinceGamets, int $limit): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT l.id, l.title, l.body, r.gamets AS received_gamets FROM core_bgl_letter l '
            . "JOIN core_bgl_letter_courier_receipt r ON r.letter_id = l.id AND r.state = 'received' AND r.gamets <= :gamets AND r.gamets > :since "
            . 'WHERE l.playthrough_id = :playthrough AND l.author_character_id IS NULL AND l.recipient_character_id = :character '
            . 'ORDER BY r.gamets DESC, l.id DESC LIMIT :limit',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'gamets' => $gamets, 'since' => $sinceGamets, 'limit' => max(1, $limit)],
            ['character' => ParameterType::INTEGER, 'gamets' => ParameterType::INTEGER, 'since' => ParameterType::INTEGER,
                'limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'body' => (string) $row['body'],
            'received_gamets' => (int) $row['received_gamets'],
        ], $rows);
    }

    /**
     * Returns the letters between the player and this NPC that have not been talked through face to face, newest first.
     *
     * A letter from the player counts once the NPC received it. A letter that was first discussed less than
     * $windowGamets ago stays, so the whole conversation keeps it. status is received (to the NPC), read (the
     * player read the NPC's letter) or sent (the NPC does not know yet whether it arrived).
     *
     * @return list<array{id: int, from_player: bool, gamets: int, title: string, body: string, status: string}>
     */
    public static function findCorrespondence(string $playthroughId, int $characterId, int $gamets, int $windowGamets, int $limit): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT * FROM (SELECT l.id, l.author_character_id IS NULL AS from_player, '
            . 'CASE WHEN l.author_character_id IS NULL THEN rc.gamets ELSE l.gamets END AS at_gamets, l.title, l.body, '
            . "CASE WHEN l.author_character_id IS NULL THEN 'received' WHEN rd.letter_id IS NOT NULL THEN 'read' ELSE 'sent' END AS status "
            . 'FROM core_bgl_letter l '
            . "LEFT JOIN core_bgl_letter_courier_receipt rc ON rc.letter_id = l.id AND rc.state = 'received' AND rc.gamets <= :gamets "
            . "LEFT JOIN core_bgl_letter_courier_receipt rd ON rd.letter_id = l.id AND rd.state = 'read' AND rd.gamets <= :gamets "
            . "LEFT JOIN core_bgl_letter_courier_receipt ds ON ds.letter_id = l.id AND ds.state = 'discussed' AND ds.gamets <= :gamets "
            . 'WHERE l.playthrough_id = :playthrough AND l.gamets <= :gamets '
            . 'AND ((l.author_character_id IS NULL AND l.recipient_character_id = :character AND rc.letter_id IS NOT NULL) '
            . 'OR (l.author_character_id = :character AND l.recipient_character_id IS NULL)) '
            . 'AND (ds.letter_id IS NULL OR ds.gamets > :since)) AS letters ORDER BY at_gamets DESC, id DESC LIMIT :limit',
            ['playthrough' => $playthroughId, 'character' => $characterId, 'gamets' => $gamets,
                'since' => $gamets - $windowGamets, 'limit' => max(1, $limit)],
            ['character' => ParameterType::INTEGER, 'gamets' => ParameterType::INTEGER, 'since' => ParameterType::INTEGER,
                'limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'from_player' => self::isTrue($row['from_player']),
            'gamets' => (int) $row['at_gamets'],
            'title' => (string) $row['title'],
            'body' => (string) $row['body'],
            'status' => (string) $row['status'],
        ], $rows);
    }

    /**
     * Marks letters as discussed at this game time in the active load; one already discussed keeps its first time.
     *
     * Written while a dialogue prompt is built, so it takes no timeline lock: the receipt is checked against the
     * active playthrough and its load session in the same statement.
     *
     * @param list<int> $letterIds
     */
    public static function markDiscussed(string $playthroughId, string $sessionId, array $letterIds, int $gamets): int
    {
        if ($letterIds === []) {
            return 0;
        }
        $connection = self::getInstance()->connection();

        return self::insertReceipt($connection, $playthroughId, $sessionId, array_values($letterIds), $gamets, self::DISCUSSED, true);
    }

    /**
     * Marks the newest unread letter from an NPC with this title as read by the player; returns its ID, or null.
     *
     * The game names the note after the letter's title, so a book the player reads with that title is the letter.
     */
    public static function markReadByTitle(string $playthroughId, string $sessionId, string $title, int $gamets): ?int
    {
        $connection = self::getInstance()->connection();
        $id = $connection->fetchOne(
            'SELECT l.id FROM core_bgl_letter l WHERE l.playthrough_id = :playthrough AND l.author_character_id IS NOT NULL '
            . 'AND l.recipient_character_id IS NULL AND l.gamets <= :gamets AND lower(l.title) = lower(:title) '
            . 'AND ' . self::lacks('l', self::READ) . ' ORDER BY l.gamets DESC, l.id DESC LIMIT 1',
            ['playthrough' => $playthroughId, 'gamets' => $gamets, 'title' => trim($title)],
            ['gamets' => ParameterType::INTEGER]
        );
        if ($id === false || $id === null) {
            return null;
        }

        return self::insertReceipt($connection, $playthroughId, $sessionId, [(int) $id], $gamets, self::READ, true) === 1 ? (int) $id : null;
    }

    /**
     * Inserts one receipt per letter, skipping a state a letter already has; returns how many were added.
     *
     * With $checkActive the statement itself checks that the playthrough is active and the load session matches,
     * for callers that hold no timeline lock.
     *
     * @param list<int> $letterIds
     */
    private static function insertReceipt(
        Connection $connection,
        string $playthroughId,
        string $sessionId,
        array $letterIds,
        int $gamets,
        string $state,
        bool $checkActive = false,
    ): int {
        return $connection->executeStatement(
            'INSERT INTO core_bgl_letter_courier_receipt (letter_id, playthrough_id, session_id, gamets, state, created_at) '
            . 'SELECT l.id, l.playthrough_id, :session, :gamets, :state, NOW() FROM core_bgl_letter l '
            . 'WHERE l.playthrough_id = :playthrough AND l.id IN (:letters) AND l.gamets <= :gamets '
            . ($checkActive ? 'AND EXISTS (SELECT 1 FROM core_playthrough p WHERE p.playthrough_id = l.playthrough_id '
                . 'AND p.active AND p.companion_comment_session = :session) ' : '')
            . 'ON CONFLICT (letter_id, state) DO NOTHING',
            ['playthrough' => $playthroughId, 'session' => $sessionId, 'letters' => $letterIds, 'gamets' => $gamets, 'state' => $state],
            ['letters' => ArrayParameterType::INTEGER, 'gamets' => ParameterType::INTEGER]
        );
    }

    /**
     * Returns the SQL condition "this letter has no receipt of this state", for the letter alias given.
     */
    private static function lacks(string $alias, string $state): string
    {
        return "NOT EXISTS (SELECT 1 FROM core_bgl_letter_courier_receipt x WHERE x.letter_id = {$alias}.id AND x.state = '{$state}')";
    }

    /**
     * Returns the SQL condition "the NPC answered this letter from the player", for the letter and its received receipt.
     */
    public static function answered(string $letter, string $received): string
    {
        return 'EXISTS (SELECT 1 FROM core_bgl_letter a WHERE a.playthrough_id = ' . $letter . '.playthrough_id '
            . 'AND a.author_character_id = ' . $letter . '.recipient_character_id AND a.recipient_character_id IS NULL '
            . 'AND (a.in_reply_to = ' . $letter . '.id OR a.gamets >= ' . $received . '.gamets))';
    }

    /**
     * Reads a PostgreSQL boolean as PHP's, whatever form the driver returns.
     */
    private static function isTrue(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }

    /**
     * Returns the shared Doctrine DBAL connection.
     */
    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    /**
     * Returns the configured DAO.
     */
    private static function getInstance(): self
    {
        return self::$instance ?? throw new LogicException(
            'Database::boot() must be called before using Background Life letters.'
        );
    }
}
