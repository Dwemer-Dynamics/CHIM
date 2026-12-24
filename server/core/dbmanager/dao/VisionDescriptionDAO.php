<?php

/**
 * Reads and writes stored looks of NPCs and locations (core_vision_description).
 *
 * Plain SQL through DBAL, like the item descriptions, so a write never flushes
 * other pending entity changes. Every write that comes from a described frame
 * is one statement that leaves a locked row alone, so a lock an author sets at
 * the same moment always wins. The keys come already checked from the
 * VisionDescription system entity.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class VisionDescriptionDAO
{
    // Always written in UTC, so stored times also compare correctly as text.
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

    private const KEY = 'subject_kind = :kind AND subject_id = :id AND playthrough_id = :playthrough';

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
     * Returns the row of one subject with plain values, or null when there is none.
     *
     * @return array{description: ?string, authored: ?string, locked: bool, gamets: ?int, described_at: ?string, attempted_at: ?string, session_id: ?string, look_session_id: ?string, equipment_tm: ?int, frame_tm: ?int}|null
     */
    public static function find(string $kind, int $subjectId, string $playthroughId): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT description, authored, locked, gamets, described_at, attempted_at, session_id, look_session_id, equipment_tm, frame_tm '
            . 'FROM core_vision_description WHERE ' . self::KEY,
            ['kind' => $kind, 'id' => $subjectId, 'playthrough' => $playthroughId]
        );
        if ($row === false) {
            return null;
        }

        return [
            'description' => $row['description'],
            'authored' => $row['authored'],
            // PostgreSQL answers a boolean, SQLite 0 or 1.
            'locked' => $row['locked'] === true || $row['locked'] === 1 || $row['locked'] === '1' || $row['locked'] === 't',
            'gamets' => $row['gamets'] === null ? null : (int) $row['gamets'],
            'described_at' => $row['described_at'],
            'attempted_at' => $row['attempted_at'],
            'session_id' => $row['session_id'],
            'look_session_id' => $row['look_session_id'],
            'equipment_tm' => $row['equipment_tm'] === null ? null : (int) $row['equipment_tm'],
            'frame_tm' => $row['frame_tm'] === null ? null : (int) $row['frame_tm'],
        ];
    }

    /**
     * Stamps that a frame of the subject is being sent to a provider; tells whether the row took the stamp.
     *
     * A locked row is not stamped and answers false, so nothing is sent for it.
     */
    public static function stampAttempt(string $kind, int $subjectId, string $playthroughId, string $sessionId, DateTimeImmutable $now): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'INSERT INTO core_vision_description (subject_kind, subject_id, playthrough_id, locked, attempted_at, session_id, created_at, updated_at) '
            . 'VALUES (:kind, :id, :playthrough, :unlocked, :now, :session, :now, :now) '
            . 'ON CONFLICT (subject_kind, subject_id, playthrough_id) DO UPDATE SET attempted_at = excluded.attempted_at, '
            . 'session_id = excluded.session_id, updated_at = excluded.updated_at WHERE core_vision_description.locked = :unlocked',
            ['kind' => $kind, 'id' => $subjectId, 'playthrough' => $playthroughId, 'unlocked' => false, 'now' => self::format($now), 'session' => $sessionId],
            ['unlocked' => ParameterType::BOOLEAN]
        ) > 0;
    }

    /**
     * Stores the text made from a frame on a row that is not locked and not out of date for it; tells whether it was stored.
     *
     * The authored text is never part of this statement, so it cannot change
     * here. A frame of load $sessionId taken at $frameTm is stored only when
     * no confirmed equipment change of that load is as new as the frame, and
     * no newer frame of that load is stored; it then becomes the row's frame
     * of that load. A frame without a time ($frameTm null, an older game) is
     * stored only while no equipment change of its load is recorded, or none
     * at all when its load is unknown; it clears frame_tm, so an earlier
     * frame's time no longer vouches for the text it replaced.
     */
    public static function saveDescription(
        string $kind,
        int $subjectId,
        string $playthroughId,
        string $description,
        int $gamets,
        DateTimeImmutable $now,
        ?string $sessionId = null,
        ?int $frameTm = null
    ): bool {
        $values = ['description' => $description, 'gamets' => $gamets, 'now' => self::format($now), 'kind' => $kind, 'id' => $subjectId,
            'playthrough' => $playthroughId, 'unlocked' => false, 'session' => $sessionId];
        $types = ['unlocked' => ParameterType::BOOLEAN];
        if ($sessionId !== null && $frameTm !== null) {
            // Times of another load are never compared: the frame starts this load's times afresh.
            return self::getInstance()->connection()->executeStatement(
                'UPDATE core_vision_description SET description = :description, gamets = :gamets, described_at = :now, updated_at = :now, '
                . 'equipment_tm = CASE WHEN look_session_id = :session THEN equipment_tm ELSE NULL END, '
                . 'look_session_id = :session, frame_tm = :frame '
                . 'WHERE ' . self::KEY . ' AND locked = :unlocked AND (look_session_id IS NULL OR look_session_id <> :session '
                . 'OR ((equipment_tm IS NULL OR equipment_tm < :frame) AND (frame_tm IS NULL OR frame_tm < :frame)))',
                $values + ['frame' => $frameTm],
                $types + ['frame' => ParameterType::INTEGER]
            ) > 0;
        }

        // A null session compares as unknown, so then any recorded equipment change refuses the frame.
        return self::getInstance()->connection()->executeStatement(
            'UPDATE core_vision_description SET description = :description, gamets = :gamets, described_at = :now, updated_at = :now, frame_tm = NULL '
            . 'WHERE ' . self::KEY . ' AND locked = :unlocked AND (look_session_id IS NULL OR look_session_id <> :session OR equipment_tm IS NULL)',
            $values,
            $types
        ) > 0;
    }

    /**
     * Records a confirmed equipment change of the subject at $equipmentTm in load $sessionId; tells whether the row took it.
     *
     * The row is created when needed. Within one load only a newer change is
     * taken, so a late or repeated report changes nothing; a change of
     * another load replaces the times of the earlier one. A locked row is
     * left alone.
     */
    public static function saveEquipmentChange(string $kind, int $subjectId, string $playthroughId, string $sessionId, int $equipmentTm, DateTimeImmutable $now): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'INSERT INTO core_vision_description (subject_kind, subject_id, playthrough_id, locked, look_session_id, equipment_tm, created_at, updated_at) '
            . 'VALUES (:kind, :id, :playthrough, :unlocked, :session, :tm, :now, :now) '
            . 'ON CONFLICT (subject_kind, subject_id, playthrough_id) DO UPDATE SET '
            . 'frame_tm = CASE WHEN core_vision_description.look_session_id = excluded.look_session_id THEN core_vision_description.frame_tm ELSE NULL END, '
            . 'look_session_id = excluded.look_session_id, equipment_tm = excluded.equipment_tm, updated_at = excluded.updated_at '
            . 'WHERE core_vision_description.locked = :unlocked AND (core_vision_description.look_session_id IS NULL '
            . 'OR core_vision_description.look_session_id <> excluded.look_session_id OR core_vision_description.equipment_tm IS NULL '
            . 'OR core_vision_description.equipment_tm < excluded.equipment_tm)',
            ['kind' => $kind, 'id' => $subjectId, 'playthrough' => $playthroughId, 'unlocked' => false, 'session' => $sessionId, 'tm' => $equipmentTm,
                'now' => self::format($now)],
            ['unlocked' => ParameterType::BOOLEAN, 'tm' => ParameterType::INTEGER]
        ) > 0;
    }

    /**
     * Creates the row when needed and sets its authored text; null removes the authored text.
     */
    public static function saveAuthored(string $kind, int $subjectId, string $playthroughId, ?string $authored, DateTimeImmutable $now): void
    {
        self::getInstance()->connection()->executeStatement(
            'INSERT INTO core_vision_description (subject_kind, subject_id, playthrough_id, locked, authored, created_at, updated_at) '
            . 'VALUES (:kind, :id, :playthrough, :unlocked, :authored, :now, :now) '
            . 'ON CONFLICT (subject_kind, subject_id, playthrough_id) DO UPDATE SET authored = excluded.authored, updated_at = excluded.updated_at',
            ['kind' => $kind, 'id' => $subjectId, 'playthrough' => $playthroughId, 'unlocked' => false, 'authored' => $authored, 'now' => self::format($now)],
            ['unlocked' => ParameterType::BOOLEAN]
        );
    }

    /**
     * Creates the row when needed and locks or unlocks it.
     */
    public static function saveLock(string $kind, int $subjectId, string $playthroughId, bool $locked, DateTimeImmutable $now): void
    {
        self::getInstance()->connection()->executeStatement(
            'INSERT INTO core_vision_description (subject_kind, subject_id, playthrough_id, locked, created_at, updated_at) '
            . 'VALUES (:kind, :id, :playthrough, :locked, :now, :now) '
            . 'ON CONFLICT (subject_kind, subject_id, playthrough_id) DO UPDATE SET locked = excluded.locked, updated_at = excluded.updated_at',
            ['kind' => $kind, 'id' => $subjectId, 'playthrough' => $playthroughId, 'locked' => $locked, 'now' => self::format($now)],
            ['locked' => ParameterType::BOOLEAN]
        );
    }

    /**
     * Lists the stored looks a playthrough's prompts can show: its NPCs and every location, newest change first.
     *
     * A row that only stamped an attempt (no text and not locked) is left out. Names come from core_npc and
     * core_location; a subject removed from them keeps its row with a null name.
     *
     * @return list<array{kind: string, subject_id: int, name: ?string, description: ?string, authored: ?string, locked: bool, gamets: ?int, described_at: ?string, updated_at: string}>
     */
    public static function listForPlaythrough(string $playthroughId, int $limit): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT v.subject_kind, v.subject_id, COALESCE(n.canonical_name, l.name) AS name, v.description, v.authored, v.locked, '
            . 'v.gamets, v.described_at, v.updated_at FROM core_vision_description v '
            . "LEFT JOIN core_npc n ON v.subject_kind = 'npc' AND n.character_id = v.subject_id "
            . "LEFT JOIN core_location l ON v.subject_kind = 'location' AND l.location_id = v.subject_id "
            . "WHERE ((v.subject_kind = 'npc' AND v.playthrough_id = :playthrough) OR (v.subject_kind = 'location' AND v.playthrough_id = '')) "
            . 'AND (v.description IS NOT NULL OR v.authored IS NOT NULL OR v.locked = :locked) '
            . 'ORDER BY v.updated_at DESC, v.subject_kind, v.subject_id LIMIT :limit',
            ['playthrough' => $playthroughId, 'locked' => true, 'limit' => $limit],
            ['locked' => ParameterType::BOOLEAN, 'limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => [
            'kind' => (string) $row['subject_kind'],
            'subject_id' => (int) $row['subject_id'],
            'name' => $row['name'] === null ? null : (string) $row['name'],
            'description' => $row['description'],
            'authored' => $row['authored'],
            'locked' => $row['locked'] === true || $row['locked'] === 1 || $row['locked'] === '1' || $row['locked'] === 't',
            'gamets' => $row['gamets'] === null ? null : (int) $row['gamets'],
            'described_at' => $row['described_at'],
            'updated_at' => (string) $row['updated_at'],
        ], $rows);
    }

    /**
     * Runs the work in one database transaction.
     */
    public static function transactional(callable $work): mixed
    {
        return self::getInstance()->connection()->transactional(static fn (): mixed => $work());
    }

    /**
     * Reads one subject's last change time and holds the row until the transaction ends; null when there is no row.
     */
    public static function lockedUpdatedAt(string $kind, int $subjectId, string $playthroughId): ?string
    {
        $value = self::getInstance()->connection()->fetchOne(
            'SELECT updated_at FROM core_vision_description WHERE ' . self::KEY . ' FOR UPDATE',
            ['kind' => $kind, 'id' => $subjectId, 'playthrough' => $playthroughId]
        );

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * Forgets the text described from frames on a row that is not locked, so a later frame may describe it again.
     *
     * The authored text and the lock stay. Tells whether the row changed.
     */
    public static function forgetDescription(string $kind, int $subjectId, string $playthroughId, DateTimeImmutable $now): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'UPDATE core_vision_description SET description = NULL, gamets = NULL, described_at = NULL, attempted_at = NULL, '
            . 'frame_tm = NULL, updated_at = :now WHERE ' . self::KEY . ' AND locked = :unlocked AND description IS NOT NULL',
            ['kind' => $kind, 'id' => $subjectId, 'playthrough' => $playthroughId, 'unlocked' => false, 'now' => self::format($now)],
            ['unlocked' => ParameterType::BOOLEAN]
        ) > 0;
    }

    /**
     * Counts the subjects whose frame was sent to a provider at or after $since.
     */
    public static function countAttemptsSince(DateTimeImmutable $since): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            'SELECT COUNT(*) FROM core_vision_description WHERE attempted_at >= :since',
            ['since' => self::format($since)]
        );
    }

    /**
     * Counts the subjects whose newest frame was sent during one game session.
     */
    public static function countAttemptsOfSession(string $sessionId): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            'SELECT COUNT(*) FROM core_vision_description WHERE session_id = :session',
            ['session' => $sessionId]
        );
    }

    /**
     * Returns the newest time any frame was sent to a provider, as stored, or null when none ever was.
     */
    public static function newestAttempt(): ?string
    {
        $newest = self::getInstance()->connection()->fetchOne('SELECT MAX(attempted_at) FROM core_vision_description');

        return is_string($newest) ? $newest : null;
    }

    /**
     * Writes a time the way every time of this table is stored.
     */
    private static function format(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }

    /**
     * Returns the database connection behind the shared EntityManager.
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
            'Database::boot() must be called before reading or writing stored looks.'
        );
    }
}
