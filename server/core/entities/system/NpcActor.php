<?php

/**
 * Provides application-facing operations for links between NPC profiles and game actors.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\NpcActorDAO;
use Chim\Core\Entities\Base\AbstractNpcActor;

class NpcActor extends AbstractNpcActor
{
    use CopiesMappedEntity;

    // The plugin stored for actors created at run time (FF rid), which no plugin owns; refid is then the full rid.
    public const RUNTIME_PLUGIN = '';

    /**
     * Returns the link of one actor reference, or null when it is not registered.
     */
    public static function find(string $plugin, string $refId): ?self
    {
        $actor = NpcActorDAO::find($plugin, $refId);

        return $actor === null ? null : self::copyOf($actor);
    }

    /**
     * Returns the actor links stored for a plugin and local FormID; more than one means ambiguous data.
     *
     * @return array<int, self>
     */
    public static function findByPluginAndRefId(string $plugin, string $refId): array
    {
        return array_map(self::copyOf(...), NpcActorDAO::findByPluginAndRefId($plugin, $refId));
    }

    /**
     * Returns the actor references linked to an NPC; empty when it has none.
     *
     * @return array<int, self>
     */
    public static function findByCharacterId(int $characterId): array
    {
        return array_map(self::copyOf(...), NpcActorDAO::findByCharacterId($characterId));
    }

    /**
     * Fills the actor's empty descriptive fields; values already stored are never overwritten.
     */
    public static function fillMissingDescription(
        string $plugin,
        string $refId,
        ?string $race,
        ?string $gender,
        ?string $actorClass,
        ?string $basePlugin,
        ?string $baseFormid,
        ?string $templatePlugin = null,
        ?string $templateFormid = null
    ): void {
        NpcActorDAO::fillMissingDescription(
            $plugin,
            $refId,
            $race,
            $gender,
            $actorClass,
            $basePlugin,
            $baseFormid,
            $templatePlugin,
            $templateFormid
        );
    }

    /**
     * Stores whether the game marks the actor essential now; unlike the description, a later value replaces it.
     */
    public static function setEssential(string $plugin, string $refId, bool $essential): void
    {
        NpcActorDAO::setEssential($plugin, $refId, $essential);
    }

    /**
     * Stores whether the game reports the actor as a vampire now; each registration that says it replaces the flag.
     */
    public static function setVampire(string $plugin, string $refId, bool $vampire): void
    {
        NpcActorDAO::setVampire($plugin, $refId, $vampire);
    }

    /**
     * Runs an editor write of one actor link under the key's lock, in one transaction.
     *
     * Refused (missing_character) without writing when the new owner does not exist.
     *
     * @return array{outcome: string, reason?: string}
     */
    public static function editCurrentLink(string $plugin, string $refId, ?int $newCharacterId, callable $write): array
    {
        return NpcActorDAO::editCurrentLink($plugin, $refId, $newCharacterId, $write);
    }
}
