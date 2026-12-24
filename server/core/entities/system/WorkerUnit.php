<?php

/**
 * Provides the locks of background work units and the record of the ones that keep failing.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\WorkerUnitDAO;
use Chim\Core\Entities\Base\AbstractWorkerUnit;

class WorkerUnit extends AbstractWorkerUnit
{
    /**
     * Takes the lock of a unit without waiting, and tells whether it was free.
     */
    public static function tryLock(string $worker, int $unit): bool
    {
        return WorkerUnitDAO::tryLock($worker, $unit);
    }

    /**
     * Releases a lock taken with tryLock().
     */
    public static function unlock(string $worker, int $unit): void
    {
        WorkerUnitDAO::unlock($worker, $unit);
    }

    /**
     * Returns the keys of the worker's failed units that must not be retried yet.
     *
     * @return array<int, string>
     */
    public static function findWaitingKeys(string $worker): array
    {
        return WorkerUnitDAO::findWaitingKeys($worker);
    }

    /**
     * Counts a failure of a unit; each failure doubles the wait before the next try, up to one hour.
     */
    public static function recordFailure(string $worker, string $unitKey, string $error): void
    {
        WorkerUnitDAO::recordFailure($worker, $unitKey, $error);
    }

    /**
     * Forgets the failures of a unit after it succeeded.
     */
    public static function clear(string $worker, string $unitKey): void
    {
        WorkerUnitDAO::clear($worker, $unitKey);
    }
}
