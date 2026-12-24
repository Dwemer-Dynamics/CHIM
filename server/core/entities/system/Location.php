<?php

/**
 * Provides application-facing operations for the location catalog: worldspaces, locations, markers and state.
 *
 * Locations are identified by their stable location_id. A game location is
 * found again by its plugin and local FormID, never by a runtime FormID or by
 * its name. The LocationManager decides what to store; this class only gives
 * it access to the tables.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\LocationDAO;
use Chim\Core\Entities\Base\AbstractLocation;
use DateTimeImmutable;

class Location extends AbstractLocation
{
    // What a row is: a game BGSLocation, a curated sub-area, or a place one player created.
    public const KIND_GAME = 'game';
    public const KIND_CURATED = 'curated';
    public const KIND_PLAYER = 'player';

    // Who wrote a row: the game export, or the player naming a place in the Utilities window.
    public const SOURCE_UTILITIES = 'utilities';
    // A custom location created on the configuration page.
    public const SOURCE_UI = 'ui';

    // The markers a location may have: its five BGSLocationRefType special refs, its own world and horse markers, and
    // the load doors outside that lead into one of its interiors (outside_door), which place a house or shop at its door.
    public const MARKER_LOCATION_CENTER = 'location_center';
    public const MARKER_INSIDE_ENTRANCE = 'inside_entrance';
    public const MARKER_BOSS_TREASURE = 'boss_treasure';
    public const MARKER_OUTSIDE_ENTRANCE = 'outside_entrance';
    public const MARKER_MAP = 'map_marker';
    public const MARKER_WORLD = 'world_marker';
    public const MARKER_HORSE = 'horse_marker';
    public const MARKER_OUTSIDE_DOOR = 'outside_door';

    // Location keywords of a town or city: placeOf() names the nearest such location as the town.
    public const TOWN_KEYWORDS = ['LocTypeCity', 'LocTypeTown'];
    // How many parents placeOf() follows; the catalog's chains are a few levels deep.
    private const MAX_PARENT_DEPTH = 16;

    public const MARKER_TYPES = [
        self::MARKER_LOCATION_CENTER,
        self::MARKER_INSIDE_ENTRANCE,
        self::MARKER_BOSS_TREASURE,
        self::MARKER_OUTSIDE_ENTRANCE,
        self::MARKER_MAP,
        self::MARKER_WORLD,
        self::MARKER_HORSE,
        self::MARKER_OUTSIDE_DOOR,
    ];

    /**
     * Runs the work in one database transaction, so a batch is stored whole or not at all.
     */
    public static function transactional(callable $work): mixed
    {
        return LocationDAO::transactional($work);
    }

    /**
     * Stores or updates a worldspace and returns its ID.
     */
    public static function saveWorldspace(
        string $plugin,
        string $baseid,
        ?string $editorId,
        ?string $name,
        ?string $parentPlugin,
        ?string $parentBaseid,
        bool $usesParentMap,
        DateTimeImmutable $now,
        ?array $lod = null
    ): int {
        return LocationDAO::saveWorldspace($plugin, $baseid, $editorId, $name, $parentPlugin, $parentBaseid, $usesParentMap, $now, $lod);
    }

    /**
     * Returns every worldspace with its parent and map worldspace.
     *
     * @return list<array<string, mixed>>
     */
    public static function allWorldspaces(): array
    {
        return LocationDAO::allWorldspaces();
    }

    /**
     * Writes the map worldspace computed for one worldspace.
     */
    public static function updateMapWorldspace(int $worldspaceId, ?int $mapWorldspaceId): void
    {
        LocationDAO::updateMapWorldspace($worldspaceId, $mapWorldspaceId);
    }

    /**
     * Stores or updates a game location and says whether it was inserted, updated or unchanged.
     *
     * @param array<string, mixed> $values
     * @return array{location_id: int, outcome: string}
     */
    public static function saveGameLocation(string $plugin, string $baseid, array $values, DateTimeImmutable $now): array
    {
        return LocationDAO::saveGameLocation($plugin, $baseid, $values, $now);
    }

    /**
     * Replaces the markers of a location; true when the set changed.
     *
     * @param list<array<string, mixed>> $markers
     */
    public static function replaceMarkers(int $locationId, array $markers): bool
    {
        return LocationDAO::replaceMarkers($locationId, $markers);
    }

    /**
     * Stores whether a location is cleared in one playthrough.
     */
    public static function saveCleared(string $playthroughId, int $locationId, bool $cleared, DateTimeImmutable $now): void
    {
        LocationDAO::saveState($playthroughId, $locationId, $cleared, $now);
    }

    /**
     * Returns whether a location is cleared in a playthrough, or null when never observed there.
     */
    public static function findCleared(string $playthroughId, int $locationId): ?bool
    {
        return LocationDAO::findCleared($playthroughId, $locationId);
    }

    /**
     * Stores the locations the player has been to in one playthrough; $complete replaces the stored set.
     *
     * @param list<int> $locationIds
     */
    public static function saveVisited(string $playthroughId, array $locationIds, bool $complete): void
    {
        LocationDAO::saveVisited($playthroughId, $locationIds, $complete);
    }

    /**
     * Returns the IDs of the locations the player has been to in one playthrough.
     *
     * @return list<int>
     */
    public static function visitedIds(string $playthroughId): array
    {
        return LocationDAO::visitedIds($playthroughId);
    }

    /**
     * Returns the game location IDs stored for a plugin and local FormID.
     *
     * @return list<int>
     */
    public static function findGameLocationIds(string $plugin, string $baseid): array
    {
        return LocationDAO::findGameLocationIds($plugin, $baseid);
    }

    /**
     * Returns every location with what computing its parent, hold and position needs.
     *
     * @return list<array<string, mixed>>
     */
    public static function allLocations(): array
    {
        return LocationDAO::allLocations();
    }

    /**
     * Returns one location as an array, or null when it does not exist.
     *
     * @return array<string, mixed>|null
     */
    public static function findRow(int $locationId): ?array
    {
        return LocationDAO::findLocation($locationId);
    }

    /**
     * Tells whether $outer is $inner or one of its parents: one way, so a city does not count as being in its inn.
     */
    public static function isWithin(int $inner, int $outer): bool
    {
        return LocationDAO::isWithin($inner, $outer);
    }

    /**
     * Tells where a location sits in the catalog: its parent, the town it is in and its hold, or null when unknown.
     *
     * Each part is {locationId, name} with the shown name, or null when the catalog does not know it. The town is the
     * location itself or its nearest parent marked LocTypeCity or LocTypeTown. Used by core()->world() and the
     * "place" of a location event that game.event.recorded hands to plugins.
     *
     * @return array{parent: array{locationId: int, name: string}|null, town: array{locationId: int, name: string}|null,
     *     hold: array{locationId: int, name: string}|null}|null
     */
    public static function placeOf(int $locationId): ?array
    {
        $row = LocationDAO::findLocation($locationId);
        if ($row === null) {
            return null;
        }
        $named = static fn (?array $location): ?array => $location === null ? null
            : ['locationId' => (int) $location['location_id'], 'name' => (string) $location['name']];
        $parent = $row['parent_location_id'] === null ? null : LocationDAO::findLocation($row['parent_location_id']);
        // Walk up from the location itself; the seen list stops a damaged chain that loops.
        $town = null;
        $seen = [];
        for ($current = $row; $current !== null && count($seen) < self::MAX_PARENT_DEPTH;) {
            if (array_intersect(self::TOWN_KEYWORDS, $current['keywords']) !== []) {
                $town = $current;
                break;
            }
            $seen[$current['location_id']] = true;
            $next = $current['parent_location_id'];
            $current = $next === null || isset($seen[$next]) ? null : LocationDAO::findLocation($next);
        }
        $hold = $row['hold_location_id'] === null ? null : LocationDAO::findLocation($row['hold_location_id']);

        return ['parent' => $named($parent), 'town' => $named($town), 'hold' => $named($hold)];
    }

    /**
     * Returns the hold of each of the given locations, by location ID; null for a location outside any hold.
     *
     * @param array<int, int> $locationIds
     * @return array<int, int|null>
     */
    public static function findHoldIds(array $locationIds): array
    {
        return LocationDAO::findHoldIds($locationIds);
    }

    /**
     * Returns the outdoor, mapped game locations a narrator action may move the player to. See LocationDAO.
     *
     * @return list<array{name: string, location_plugin: string, location_id: string, marker_plugin: string, marker_id: string}>
     */
    public static function teleportDestinations(): array
    {
        return LocationDAO::teleportDestinations();
    }

    /**
     * Returns every marker, grouped by location ID.
     *
     * @return array<int, list<array<string, mixed>>>
     */
    public static function allMarkersByLocation(): array
    {
        return LocationDAO::allMarkersByLocation();
    }

    /**
     * Ranks a game map icon for choosing a place's icon among its map markers, lower first: a city or a hold
     * capital, then a town or settlement, then a castle, then anything else (a city's stables or docks).
     * LocationDAO::MAP_ICON_RANK_SQL orders the same way.
     */
    public static function mapIconRank(int $icon): int
    {
        if ($icon === 1 || ($icon >= 36 && $icon <= 52 && $icon % 2 === 0)) {
            return 0;
        }
        if (in_array($icon, [2, 3, 54], true)) {
            return 1;
        }

        return $icon >= 35 && $icon <= 51 ? 2 : 3;
    }

    /**
     * Writes the computed parent link, hold and global position of one location.
     */
    public static function updateComputed(
        int $locationId,
        ?int $parentLocationId,
        ?int $holdLocationId,
        ?int $mapWorldspaceId,
        ?float $mapX,
        ?float $mapY,
        string $positionSource
    ): void {
        LocationDAO::updateComputed($locationId, $parentLocationId, $holdLocationId, $mapWorldspaceId, $mapX, $mapY, $positionSource);
    }

    /**
     * Returns the map worldspace of a worldspace by plugin and local FormID, or null when none is known.
     */
    public static function findMapWorldspaceId(string $plugin, string $baseid): ?int
    {
        return LocationDAO::findMapWorldspaceId($plugin, $baseid);
    }

    /**
     * Holds the named-place lock until the current transaction ends, so count and name checks cannot race.
     */
    public static function lockPlaces(): void
    {
        LocationDAO::lockPlaces();
    }

    /**
     * Inserts a worldspace a named place stands in when it is not stored yet, with its map worldspace, and returns its ID.
     *
     * An existing worldspace is never changed here; only the location export updates it.
     *
     * @param callable(int): ?int $mapOf Works out the map worldspace of the new row from its ID.
     */
    public static function insertWorldspaceIfMissing(
        string $plugin,
        string $baseid,
        ?string $editorId,
        ?string $name,
        ?string $parentPlugin,
        ?string $parentBaseid,
        bool $usesParentMap,
        DateTimeImmutable $now,
        callable $mapOf
    ): int {
        return LocationDAO::insertWorldspaceIfMissing($plugin, $baseid, $editorId, $name, $parentPlugin, $parentBaseid, $usesParentMap, $now, $mapOf);
    }

    /**
     * Returns every named place of every playthrough.
     *
     * @return list<array<string, mixed>>
     */
    public static function allPlaces(): array
    {
        return LocationDAO::allPlaces();
    }

    /**
     * Stores a named place (a curated or player row placed by hand) and returns its ID.
     *
     * @param array<string, mixed> $values
     */
    public static function insertPlace(array $values, DateTimeImmutable $now): int
    {
        return LocationDAO::insertPlace($values, $now);
    }

    /**
     * Renames a named place; a game location is left as it is.
     */
    public static function renamePlace(int $locationId, string $name, DateTimeImmutable $now): void
    {
        LocationDAO::renamePlace($locationId, $name, $now);
    }

    /**
     * Deletes a named place; a game location is left as it is.
     */
    public static function deletePlace(int $locationId): void
    {
        LocationDAO::deletePlace($locationId);
    }

    /**
     * Returns the named places a playthrough sees: every curated row and its own player rows.
     *
     * @return list<array<string, mixed>>
     */
    public static function visiblePlaces(?string $playthroughId): array
    {
        return LocationDAO::visiblePlaces($playthroughId);
    }

    /**
     * Returns the locations of one map with a position of their own that a playthrough sees.
     *
     * @return list<array<string, mixed>>
     */
    public static function positionedInMap(int $mapWorldspaceId, ?string $playthroughId): array
    {
        return LocationDAO::positionedInMap($mapWorldspaceId, $playthroughId);
    }

    /**
     * Runs the location editor's reads in one read-only snapshot; refused inside another transaction.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function editorSnapshot(callable $work): mixed
    {
        return LocationDAO::editorSnapshot($work);
    }

    /**
     * Returns one page of the location editor's list ("game" or "named") and the list's total.
     *
     * Revisions are null for game locations and for every row read without a
     * playthrough; only a named place read with one carries its revision text.
     *
     * @param 'game'|'named' $kind
     * @return array{total: int, items: list<array<string, mixed>>}
     */
    public static function editorPage(string $kind, ?string $playthroughId, int $limit, int $offset): array
    {
        return LocationDAO::editorPage($kind, $playthroughId, $limit, $offset);
    }

    /**
     * Returns one location as the editor shows it, or null when the playthrough does not see it.
     *
     * The revision is null as in editorPage().
     *
     * @return array<string, mixed>|null
     */
    public static function findEditorRow(int $locationId, ?string $playthroughId): ?array
    {
        return LocationDAO::findEditorRow($locationId, $playthroughId);
    }

    /**
     * Changes the name and radius of a named place the playthrough sees; game locations are left as they are.
     */
    public static function updatePlace(int $locationId, string $playthroughId, string $name, float $radius, DateTimeImmutable $now): bool
    {
        return LocationDAO::updatePlace($locationId, $playthroughId, $name, $radius, $now);
    }

    /**
     * Returns the number of locations of each kind.
     *
     * @return array<string, int>
     */
    public static function countByKind(): array
    {
        return LocationDAO::countByKind();
    }

    /**
     * Returns one page of the unified location list (game and custom locations) and how many rows match the filters.
     *
     * @param array{source: string, q: ?string, hold: ?int, tag: ?string, cleared: ?string} $filters
     * @return array{total: int, items: list<array<string, mixed>>}
     */
    public static function editorList(array $filters, ?string $playthroughId, int $limit, int $offset): array
    {
        return LocationDAO::editorList($filters, $playthroughId, $limit, $offset);
    }

    /**
     * Returns one location as the unified editor shows it, or null when the playthrough does not see it.
     *
     * @return array<string, mixed>|null
     */
    public static function findEditorItem(int $locationId, ?string $playthroughId): ?array
    {
        return LocationDAO::findEditorItem($locationId, $playthroughId);
    }

    /**
     * Returns the holds the location list can be filtered by.
     *
     * @return list<array{location_id: string, name: string}>
     */
    public static function editorHolds(): array
    {
        return LocationDAO::editorHolds();
    }

    /**
     * Returns every type tag in use on the locations a playthrough sees.
     *
     * @return list<string>
     */
    public static function editorTags(?string $playthroughId): array
    {
        return LocationDAO::editorTags($playthroughId);
    }

    /**
     * Returns the number of game locations in the catalog.
     */
    public static function countGameLocations(): int
    {
        return LocationDAO::countGameLocations();
    }

    /**
     * Returns the sorted names of the plugins the active manifest has loaded.
     *
     * @return list<string>
     */
    public static function loadedGameFileNames(): array
    {
        return LocationDAO::loadedGameFileNames();
    }

    /**
     * Returns the record of the last complete export, or null before the first one.
     *
     * @return array{export_id: ?string, load_order_fingerprint: ?string, game_locations: int, last_full_export_at: ?string}|null
     */
    public static function catalogState(): ?array
    {
        return LocationDAO::catalogState();
    }

    /**
     * Records that a complete export finished.
     */
    public static function recordFullExport(?string $exportId, string $fingerprint, int $gameLocations, DateTimeImmutable $now): void
    {
        LocationDAO::recordFullExport($exportId, $fingerprint, $gameLocations, $now);
    }

    /**
     * Returns the overrides of one location, or null when none were ever written.
     *
     * @return array{name: ?string, description: ?string, tags: ?list<string>, hidden: bool, revision: string}|null
     */
    public static function findOverride(int $locationId): ?array
    {
        return LocationDAO::findOverride($locationId);
    }

    /**
     * Writes the overrides of one location; the caller holds the place lock.
     *
     * @param array{name: ?string, description: ?string, tags: ?list<string>, hidden: bool} $values
     */
    public static function saveOverride(int $locationId, array $values, DateTimeImmutable $now): void
    {
        LocationDAO::saveOverride($locationId, $values, $now);
    }

    /**
     * Changes a custom location the playthrough sees; the caller holds the place lock.
     *
     * @param array<string, mixed> $columns
     */
    public static function updateCustomLocation(int $locationId, string $playthroughId, array $columns, DateTimeImmutable $now): bool
    {
        return LocationDAO::updateCustomLocation($locationId, $playthroughId, $columns, $now);
    }

    /**
     * Deletes a custom location the playthrough sees; the caller holds the place lock.
     */
    public static function deleteCustomLocation(int $locationId, string $playthroughId): bool
    {
        return LocationDAO::deleteCustomLocation($locationId, $playthroughId);
    }

    /**
     * Returns the newest map position of an NPC in a playthrough, or null.
     *
     * @return array{name: string, map_worldspace_id: int, map_x: float, map_y: float, interior: bool}|null
     */
    public static function latestNpcMapPosition(string $playthroughId, int $characterId): ?array
    {
        return LocationDAO::latestNpcMapPosition($playthroughId, $characterId);
    }

    /**
     * Returns the NPCs with a tracked map position in a playthrough, newest first.
     *
     * @return list<array{character_id: string, name: string}>
     */
    public static function npcsWithPosition(string $playthroughId, int $limit): array
    {
        return LocationDAO::npcsWithPosition($playthroughId, $limit);
    }
}
