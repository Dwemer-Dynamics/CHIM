<?php

/**
 * Reads and replaces the one journal-stat snapshot of a playthrough (core_skyrim_stat_snapshot).
 *
 * Plain SQL through DBAL, so a write never flushes other pending entity
 * changes. The caller holds the active-playthrough lock and has already
 * checked that the session is the current load.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Managers\Skyrim\SkyrimStatsReport;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use InvalidArgumentException;
use JsonException;
use LogicException;
use RuntimeException;

final class SkyrimStatSnapshotDAO
{
    // Written in UTC with microseconds, so a later read can format the same instant.
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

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
     * Inserts the snapshot or replaces the one this playthrough already has.
     *
     * One statement, so two reports for the same playthrough cannot leave two rows.
     *
     * @param array<string, int|string|null> $counters
     */
    public static function replace(string $playthroughId, string $sessionId, array $counters, DateTimeImmutable $capturedAt): void
    {
        $connection = self::getInstance()->entityManager->getConnection();
        $countersSql = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'CAST(:counters AS JSONB)' : ':counters';
        $connection->executeStatement(
            'INSERT INTO core_skyrim_stat_snapshot (playthrough_id, session_id, captured_at, counters) '
            . 'VALUES (:playthrough, :session, :captured, ' . $countersSql . ') '
            . 'ON CONFLICT (playthrough_id) DO UPDATE SET session_id = excluded.session_id, '
            . 'captured_at = excluded.captured_at, counters = excluded.counters',
            [
                'playthrough' => $playthroughId,
                'session' => $sessionId,
                'captured' => $capturedAt->setTimezone(new DateTimeZone('UTC'))->format(self::TIME_FORMAT),
                'counters' => json_encode($counters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ]
        );
    }

    /**
     * Returns the snapshot stored for this playthrough and load, or null when that load has none.
     *
     * A row for another session is left unread. A row whose counters are neither
     * the legacy labels nor the full catalog is refused rather than returned.
     *
     * @return array{captured_at: DateTimeImmutable, counters: array<string, int|string|null>}|null
     */
    public static function findForSession(string $playthroughId, string $sessionId): ?array
    {
        $row = self::getInstance()->entityManager->getConnection()->fetchAssociative(
            'SELECT captured_at, counters FROM core_skyrim_stat_snapshot '
            . 'WHERE playthrough_id = :playthrough AND session_id = :session',
            ['playthrough' => $playthroughId, 'session' => $sessionId]
        );
        if ($row === false) {
            return null;
        }
        $captured = self::capturedAt($row['captured_at'] ?? null);
        $decoded = $row['counters'] ?? null;
        if (is_string($decoded)) {
            try {
                $decoded = json_decode($decoded, true, SkyrimStatsReport::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new RuntimeException('Stored stats counters are unreadable.', 0, $exception);
            }
        }
        try {
            $counters = SkyrimStatsReport::storedCounters($decoded);
        } catch (InvalidArgumentException $exception) {
            throw new RuntimeException('Stored stats counters are unreadable.', 0, $exception);
        }

        return ['captured_at' => $captured, 'counters' => $counters];
    }

    /**
     * Returns the snapshot of this playthrough from whichever load sent it last, or null when it has none.
     *
     * @return array{captured_at: DateTimeImmutable, counters: array<string, int|string|null>}|null
     */
    public static function findLatest(string $playthroughId): ?array
    {
        $session = self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT session_id FROM core_skyrim_stat_snapshot WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId]
        );

        return is_string($session) ? self::findForSession($playthroughId, $session) : null;
    }

    /**
     * Returns the shared DAO, or fails when the database layer was not booted.
     */
    private static function getInstance(): self
    {
        return self::$instance ?? throw new LogicException(
            'SkyrimStatSnapshotDAO::configure() must be called before a stat snapshot is used.'
        );
    }

    /**
     * Parses the stored UTC time. An unreadable value means the row cannot be shown.
     */
    private static function capturedAt(mixed $stored): DateTimeImmutable
    {
        if (!is_string($stored) || $stored === '') {
            throw new RuntimeException('Stored stats time is unreadable.');
        }
        try {
            return new DateTimeImmutable($stored);
        } catch (Exception $exception) {
            throw new RuntimeException('Stored stats time is unreadable.', 0, $exception);
        }
    }
}
