<?php

/**
 * Provides application-facing operations on the faction catalog and on the factions NPCs belong to.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\FactionDAO;
use Chim\Core\Entities\Base\AbstractFaction;
use DateTimeImmutable;

class Faction extends AbstractFaction
{
    /**
     * Stores the factions the game reported and returns their rows by "plugin|local_formid".
     *
     * @param array<string, array{plugin: string, local_formid: string, game_name: string, is_vendor: bool}> $factions By key.
     * @return array<string, array<string, mixed>>
     */
    public static function synchronize(array $factions): array
    {
        return FactionDAO::synchronize($factions);
    }

    /**
     * Stores one batch of the game's faction export and counts what was inserted, updated and already up to date.
     *
     * @param array<string, array{plugin: string, local_formid: string, game_name: string, is_vendor: bool, editor_id: ?string}> $factions By key.
     * @return array{inserted: int, updated: int, unchanged: int}
     */
    public static function import(array $factions): array
    {
        return FactionDAO::import($factions);
    }

    /**
     * Returns how many factions the catalog holds.
     */
    public static function countAll(): int
    {
        return FactionDAO::countAll();
    }

    /**
     * Returns the record of the last complete faction export, or null before the first one.
     *
     * @return array{export_id: ?string, load_order_fingerprint: ?string, game_factions: int, last_full_export_at: ?string}|null
     */
    public static function catalogState(): ?array
    {
        return FactionDAO::catalogState();
    }

    /**
     * Records that a complete faction export finished.
     */
    public static function recordFullExport(?string $exportId, string $fingerprint, int $gameFactions, DateTimeImmutable $now): void
    {
        FactionDAO::recordFullExport($exportId, $fingerprint, $gameFactions, $now);
    }

    /**
     * Replaces the memberships of one NPC with the game's current reading.
     *
     * @param array<int, array{rank: int, crime: bool}> $memberships By faction ID.
     */
    public static function replaceMemberships(int $characterId, array $memberships): void
    {
        FactionDAO::replaceMemberships($characterId, $memberships);
    }

    /**
     * Returns the stored factions of each of these NPCs, by character_id.
     *
     * @param list<int> $characterIds
     * @return array<int, list<array<string, mixed>>>
     */
    public static function findByCharacters(array $characterIds): array
    {
        return FactionDAO::findByCharacters($characterIds);
    }

    /**
     * Returns the stored rows of these plugin and local FormID pairs by "plugin|local_formid".
     *
     * @param array<string, array{plugin: string, local_formid: string}> $factions By key.
     * @return array<string, array<string, mixed>>
     */
    public static function findByForms(array $factions): array
    {
        return FactionDAO::findByForms($factions);
    }

    /**
     * Returns every stored faction with the number of NPCs that belong to it.
     *
     * @return list<array<string, mixed>>
     */
    public static function findAllWithMemberCounts(): array
    {
        return FactionDAO::findAllWithMemberCounts();
    }

    /**
     * Writes the user's name, description or visibility of these factions and returns how many exist.
     *
     * @param list<int> $ids
     * @param array<string, string|null> $values
     */
    public static function saveUserValues(array $ids, array $values): int
    {
        return FactionDAO::saveUserValues($ids, $values);
    }
}
