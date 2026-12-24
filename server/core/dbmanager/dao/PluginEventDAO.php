<?php

/**
 * Reads and writes the queue of deferred plugin events in core_plugin_events.
 *
 * Plain SQL through DBAL is used for the queue operations, so adding an
 * event never flushes other pending entity changes.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractPluginEvent;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Query;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Throwable;

final class PluginEventDAO
{
    // The wait after a failed delivery doubles with each failure, from one minute up to one hour.
    private const FIRST_RETRY_SECONDS = 60;
    private const LONGEST_RETRY_SECONDS = 3600;
    private const MAX_ERROR_LENGTH = 2000;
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
     * Adds one event for one plugin, deliverable right away.
     *
     * @param array<string, mixed> $payload
     */
    public static function add(string $pluginId, string $hook, array $payload, DateTimeImmutable $now): void
    {
        $time = self::format($now);
        $connection = self::getInstance()->connection();
        // Inside the caller's transaction (an NPC save), a failed insert must not abort that transaction.
        $savepoint = $connection->isTransactionActive();
        if ($savepoint) {
            $connection->executeStatement('SAVEPOINT plugin_event_add');
        }
        try {
            $connection->insert('core_plugin_events', [
                'plugin_id' => $pluginId,
                'hook' => $hook,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'attempts' => 0,
                'available_at' => $time,
                'created_at' => $time,
            ]);
        } catch (Throwable $exception) {
            if ($savepoint) {
                $connection->executeStatement('ROLLBACK TO SAVEPOINT plugin_event_add');
            }
            throw $exception;
        }
        if ($savepoint) {
            $connection->executeStatement('RELEASE SAVEPOINT plugin_event_add');
        }
    }

    /**
     * Returns one event row, or null when it was delivered or dropped meanwhile.
     */
    public static function find(int $id): ?AbstractPluginEvent
    {
        // Always read from the database: another run may have changed or deleted the row since it was loaded.
        return self::getInstance()->entityManager
            ->createQuery('SELECT e FROM ' . AbstractPluginEvent::class . ' e WHERE e.id = :id')
            ->setParameter('id', $id)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /**
     * Returns the ids of events that may be delivered now, oldest first.
     *
     * @param list<int> $skipIds Ids to leave out, such as rows locked by another run.
     * @return list<int>
     */
    public static function findDueIds(DateTimeImmutable $now, int $limit, array $skipIds = []): array
    {
        $skip = $skipIds === [] ? '' : ' AND id NOT IN (' . implode(', ', array_map('intval', $skipIds)) . ')';

        return array_map('intval', self::getInstance()->connection()->fetchFirstColumn(
            'SELECT id FROM core_plugin_events WHERE failed_at IS NULL AND available_at <= :now'
            . $skip . ' ORDER BY id LIMIT ' . max(1, $limit),
            ['now' => self::format($now)]
        ));
    }

    /**
     * Counts the events that may be delivered now.
     */
    public static function countDue(DateTimeImmutable $now): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            'SELECT COUNT(*) FROM core_plugin_events WHERE failed_at IS NULL AND available_at <= :now',
            ['now' => self::format($now)]
        );
    }

    /**
     * Counts the events of each plugin, split into waiting and given up.
     *
     * @return array<string, array{waiting: int, failed: int}>
     */
    public static function countByPlugin(): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT plugin_id, SUM(CASE WHEN failed_at IS NULL THEN 1 ELSE 0 END) AS waiting, '
            . 'SUM(CASE WHEN failed_at IS NULL THEN 0 ELSE 1 END) AS failed '
            . 'FROM core_plugin_events GROUP BY plugin_id ORDER BY plugin_id'
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['plugin_id']] = ['waiting' => (int) $row['waiting'], 'failed' => (int) $row['failed']];
        }

        return $counts;
    }

    /**
     * Deletes an event after it was delivered or dropped.
     */
    public static function delete(int $id): void
    {
        self::getInstance()->connection()->delete('core_plugin_events', ['id' => $id]);
    }

    /**
     * Counts a failed delivery and sets when to try again; after $maxAttempts failures the event is given up.
     */
    public static function recordFailure(int $id, string $error, int $maxAttempts, DateTimeImmutable $now): void
    {
        $connection = self::getInstance()->connection();
        $attempts = (int) $connection->fetchOne('SELECT attempts FROM core_plugin_events WHERE id = :id', ['id' => $id]) + 1;
        $wait = min(self::LONGEST_RETRY_SECONDS, self::FIRST_RETRY_SECONDS * 2 ** ($attempts - 1));
        $connection->update('core_plugin_events', [
            'attempts' => $attempts,
            'last_error' => mb_substr($error, 0, self::MAX_ERROR_LENGTH),
            'available_at' => self::format($now->modify("+{$wait} seconds")),
            'failed_at' => $attempts >= $maxAttempts ? self::format($now) : null,
        ], ['id' => $id]);
    }

    /**
     * Makes the given-up events of a plugin, or of every plugin, deliverable again; returns how many.
     */
    public static function retryFailed(?string $pluginId, DateTimeImmutable $now): int
    {
        $sql = 'UPDATE core_plugin_events SET failed_at = NULL, attempts = 0, available_at = :now WHERE failed_at IS NOT NULL';
        $parameters = ['now' => self::format($now)];
        if ($pluginId !== null) {
            $sql .= ' AND plugin_id = :plugin';
            $parameters['plugin'] = $pluginId;
        }

        return (int) self::getInstance()->connection()->executeStatement($sql, $parameters);
    }

    /**
     * Writes a time the way PreciseDateTimeType stores it, in UTC.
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
     * Returns the configured instance.
     *
     * @throws LogicException When Database::boot() has not configured it.
     */
    private static function getInstance(): self
    {
        return self::$instance ?? throw new LogicException(
            'PluginEventDAO must be configured through Database::boot() before use.'
        );
    }
}
