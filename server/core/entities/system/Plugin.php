<?php

/**
 * Gives application code the rows of installed server plugins without touching the DAO.
 *
 * Objects returned here are copies: they describe a row but changing them
 * changes nothing. Changes go through the static methods, by plugin id.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\PluginDAO;
use Chim\Core\Entities\Base\AbstractPlugin;
use DateTimeImmutable;

class Plugin extends AbstractPlugin
{
    use CopiesMappedEntity;

    /**
     * Returns one plugin, or null when no scan has found it.
     */
    public static function find(string $id): ?self
    {
        $plugin = PluginDAO::find($id);

        return $plugin === null ? null : self::copyOf($plugin);
    }

    /**
     * Returns every plugin, ordered by id.
     *
     * @return list<self>
     */
    public static function findAll(): array
    {
        return array_values(array_map(self::copyOf(...), PluginDAO::findAll()));
    }

    /**
     * Stores a newly found plugin, with an optional reason for its state.
     */
    public static function create(
        string $id,
        string $name,
        string $version,
        string $state,
        ?string $reason,
        DateTimeImmutable $now,
    ): self {
        $plugin = new AbstractPlugin($id, $name, $version, $state, $now);
        if ($reason !== null) {
            $plugin->setState($state, $reason, $now);
        }

        return self::copyOf(PluginDAO::add($plugin));
    }

    /**
     * Changes the state of a plugin; a reason is kept as its last error.
     */
    public static function changeState(string $id, string $state, ?string $reason, DateTimeImmutable $now): void
    {
        PluginDAO::update($id, static fn (AbstractPlugin $row) => $row->setState($state, $reason, $now));
    }

    /**
     * Records the name and version an install or upgrade brought.
     */
    public static function changeVersion(string $id, string $name, string $version, DateTimeImmutable $now): void
    {
        PluginDAO::update($id, static fn (AbstractPlugin $row) => $row->setNameAndVersion($name, $version, $now));
    }

    /**
     * Points a plugin at a new active copy, with its source and, for a mod copy, its hash and store folder.
     */
    public static function changeCopy(string $id, string $source, ?string $folderHash, ?string $storePath, DateTimeImmutable $now): void
    {
        PluginDAO::update($id, static fn (AbstractPlugin $row) => $row->setCopy($source, $folderHash, $storePath, $now));
    }

    /**
     * Records or clears the user's choice to keep a plugin off.
     */
    public static function changeUserDisabled(string $id, bool $userDisabled, DateTimeImmutable $now): void
    {
        PluginDAO::update($id, static fn (AbstractPlugin $row) => $row->setUserDisabled($userDisabled, $now));
    }

    /**
     * Records the reason code of a plugin's state; null clears it.
     */
    public static function changeStateReason(string $id, ?string $reason, DateTimeImmutable $now): void
    {
        PluginDAO::update($id, static fn (AbstractPlugin $row) => $row->setStateReason($reason, $now));
    }

    /**
     * Records that a sync from the game listed a plugin.
     */
    public static function markSeen(string $id, DateTimeImmutable $now): void
    {
        PluginDAO::update($id, static fn (AbstractPlugin $row) => $row->setLastSeenAt($now));
    }

    /**
     * Counts one failure and returns the plugin as it is afterwards.
     */
    public static function recordFailure(string $id, string $error, DateTimeImmutable $now, int $windowSeconds): self
    {
        return self::copyOf(PluginDAO::update(
            $id,
            static fn (AbstractPlugin $row) => $row->addFailure($error, $now, $windowSeconds)
        ));
    }

    /**
     * Replaces the saved settings of a plugin.
     *
     * @param array<string, mixed> $settings
     */
    public static function changeSettings(string $id, array $settings, DateTimeImmutable $now): void
    {
        PluginDAO::update($id, static fn (AbstractPlugin $row) => $row->setSettings($settings, $now));
    }

    /**
     * Deletes the row of an uninstalled plugin.
     */
    public static function remove(string $id): void
    {
        PluginDAO::remove($id);
    }

    /**
     * Forgets the failures and the last error of a plugin.
     */
    public static function resetFailures(string $id, DateTimeImmutable $now): void
    {
        PluginDAO::update($id, static fn (AbstractPlugin $row) => $row->clearFailures($now));
    }
}
