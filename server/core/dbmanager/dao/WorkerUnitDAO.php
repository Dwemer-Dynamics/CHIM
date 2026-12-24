<?php

/**
 * Locks units of background work and slows down retries of the ones that keep failing.
 *
 * Locks are PostgreSQL session advisory locks keyed by the worker name and a
 * number, so two runs never work on the same unit at once and a crashed run
 * releases its locks when its connection closes.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class WorkerUnitDAO
{
    // The wait after a failure doubles with each failure, from one minute up to one hour.
    private const FIRST_RETRY_SECONDS = 60;
    private const LONGEST_RETRY_SECONDS = 3600;
    private const MAX_ERROR_LENGTH = 2000;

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
     * Takes the lock of a unit without waiting, and tells whether it was free.
     */
    public static function tryLock(string $worker, int $unit): bool
    {
        return (bool) self::getInstance()->connection()->fetchOne(
            'SELECT pg_try_advisory_lock(hashtext(:worker), :unit)',
            ['worker' => $worker, 'unit' => $unit]
        );
    }

    /**
     * Releases a lock taken with tryLock().
     */
    public static function unlock(string $worker, int $unit): void
    {
        self::getInstance()->connection()->fetchOne(
            'SELECT pg_advisory_unlock(hashtext(:worker), :unit)',
            ['worker' => $worker, 'unit' => $unit]
        );
    }

    /**
     * Returns the keys of the worker's units that failed and must not be retried yet.
     *
     * @return array<int, string>
     */
    public static function findWaitingKeys(string $worker): array
    {
        return self::getInstance()->connection()->fetchFirstColumn(
            'SELECT unit_key FROM core_worker_unit WHERE worker = :worker AND retry_after > NOW()',
            ['worker' => $worker]
        );
    }

    /**
     * Counts a failure of a unit and sets when it may be tried again.
     */
    public static function recordFailure(string $worker, string $unitKey, string $error): void
    {
        self::getInstance()->connection()->executeStatement(
            'INSERT INTO core_worker_unit (worker, unit_key, failures, last_error, retry_after, updated_at) '
            . "VALUES (:worker, :unit, 1, :error, NOW() + make_interval(secs => :first), NOW()) "
            . 'ON CONFLICT (worker, unit_key) DO UPDATE SET failures = core_worker_unit.failures + 1, '
            . 'last_error = EXCLUDED.last_error, updated_at = NOW(), '
            . 'retry_after = NOW() + make_interval(secs => LEAST(:longest, :first * POWER(2, core_worker_unit.failures)))',
            [
                'worker' => $worker,
                'unit' => $unitKey,
                'error' => mb_substr($error, 0, self::MAX_ERROR_LENGTH),
                'first' => self::FIRST_RETRY_SECONDS,
                'longest' => self::LONGEST_RETRY_SECONDS,
            ]
        );
    }

    /**
     * Forgets the failures of a unit after it succeeded.
     */
    public static function clear(string $worker, string $unitKey): void
    {
        self::getInstance()->connection()->executeStatement(
            'DELETE FROM core_worker_unit WHERE worker = :worker AND unit_key = :unit',
            ['worker' => $worker, 'unit' => $unitKey]
        );
    }

    /**
     * Returns the database connection behind the shared EntityManager.
     */
    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    /** A shared marker per waiting priority. The generation itself uses the exclusive unit zero. */
    public static function markWaiting(string $model, int $priority, bool $waiting): void
    {
        $function = $waiting ? 'pg_try_advisory_lock_shared' : 'pg_advisory_unlock_shared';
        self::getInstance()->connection()->fetchOne("SELECT {$function}(hashtext(?), ?)", [$model, $priority]);
    }

    /** Look only at this database's two-key advisory locks. Disconnected waiters disappear automatically. */
    public static function higherPriorityWaiting(string $model, int $priority): bool
    {
        return $priority > 1 && (bool) self::getInstance()->connection()->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND granted
                AND database = (SELECT oid FROM pg_database WHERE datname = current_database())
                AND classid = hashtext(?)::oid AND objsubid = 2 AND objid > 0 AND objid < CAST(? AS oid))",
            [$model, $priority]
        );
    }

    /**
     * Returns the configured DAO.
     */
    private static function getInstance(): self
    {
        return self::$instance ?? throw new LogicException(
            'Database::boot() must be called before background work is locked or recorded.'
        );
    }
}
