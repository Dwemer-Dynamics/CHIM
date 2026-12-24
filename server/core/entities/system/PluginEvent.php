<?php

/**
 * Gives application code the queue of deferred plugin events without touching the DAO.
 *
 * Objects returned here are copies: changing them changes nothing. Changes
 * go through the static methods, by event id.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\PluginEventDAO;
use Chim\Core\Entities\Base\AbstractPluginEvent;
use DateTimeImmutable;

class PluginEvent extends AbstractPluginEvent
{
    use CopiesMappedEntity;

    /**
     * Adds an event for one plugin, deliverable right away.
     *
     * @param array<string, mixed> $payload
     */
    public static function enqueue(string $pluginId, string $hook, array $payload, DateTimeImmutable $now): void
    {
        PluginEventDAO::add($pluginId, $hook, $payload, $now);
    }

    /**
     * Returns one event, or null when it was delivered or dropped meanwhile.
     */
    public static function find(int $id): ?self
    {
        $event = PluginEventDAO::find($id);

        return $event === null ? null : self::copyOf($event);
    }

    /**
     * Returns the ids of events that may be delivered now, oldest first.
     *
     * @param list<int> $skipIds
     * @return list<int>
     */
    public static function findDueIds(DateTimeImmutable $now, int $limit, array $skipIds = []): array
    {
        return PluginEventDAO::findDueIds($now, $limit, $skipIds);
    }

    /**
     * Counts the events that may be delivered now.
     */
    public static function countDue(DateTimeImmutable $now): int
    {
        return PluginEventDAO::countDue($now);
    }

    /**
     * Counts the events of each plugin, split into waiting and given up.
     *
     * @return array<string, array{waiting: int, failed: int}>
     */
    public static function countByPlugin(): array
    {
        return PluginEventDAO::countByPlugin();
    }

    /**
     * Removes an event after it was delivered or dropped.
     */
    public static function remove(int $id): void
    {
        PluginEventDAO::delete($id);
    }

    /**
     * Counts a failed delivery; after $maxAttempts failures the event is given up.
     */
    public static function recordFailure(int $id, string $error, int $maxAttempts, DateTimeImmutable $now): void
    {
        PluginEventDAO::recordFailure($id, $error, $maxAttempts, $now);
    }

    /**
     * Makes given-up events deliverable again, for one plugin or all; returns how many.
     */
    public static function retryFailed(?string $pluginId, DateTimeImmutable $now): int
    {
        return PluginEventDAO::retryFailed($pluginId, $now);
    }
}
