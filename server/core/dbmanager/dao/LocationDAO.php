<?php

/**
 * Reads and writes the location catalog: worldspaces, locations, their markers and their per-playthrough state.
 *
 * Plain SQL through DBAL is used, so an export batch never flushes other
 * pending entity changes, and the same statements run on PostgreSQL and on the
 * in-memory SQLite database of the tests. Every value is a bound parameter.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use RuntimeException;

final class LocationDAO
{
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

    // Orders a location's map markers (alias m) for its icon as Location::mapIconRank does: a city or hold capital,
    // then a town or settlement, then a castle, then anything else.
    public const MAP_ICON_RANK_SQL = 'CASE WHEN m.map_icon = 1 OR (m.map_icon BETWEEN 36 AND 52 AND m.map_icon % 2 = 0) THEN 0 '
        . 'WHEN m.map_icon IN (2, 3, 54) THEN 1 WHEN m.map_icon BETWEEN 35 AND 51 THEN 2 ELSE 3 END';

    // The advisory lock taken while named places change: a class for the location catalog, and one key for places.
    private const PLACE_LOCK_CLASS = 27;
    private const PLACE_LOCK_KEY = 1;

    // The location columns a game record writes; the computed ones are written by updateComputed().
    private const GAME_COLUMNS = ['name', 'editor_id', 'parent_plugin', 'parent_baseid', 'keywords', 'tags', 'last_seen_rid'];

    // The named places one playthrough sees: curated places nobody owns, and its own player places.
    private const VISIBLE_NAMED = "((kind = 'curated' AND playthrough_id IS NULL) OR (kind = 'player' AND playthrough_id = :playthrough))";

    // The columns the location editor shows; updated_at becomes the row's revision.
    private const EDITOR_COLUMNS = 'location_id, kind, name, plugin, baseid, radius, updated_at';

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
     * Runs the work in one database transaction.
     */
    public static function transactional(callable $work): mixed
    {
        return self::getInstance()->connection()->transactional(static fn (): mixed => $work());
    }

    /**
     * Stores a worldspace by plugin and local FormID, or updates what the game reported about it, and returns its ID.
     *
     * The map worldspace is not written here; recomputeMapWorldspaces() works it out once every worldspace is known.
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
        $connection = self::getInstance()->connection();
        $values = [
            'editor_id' => $editorId,
            'name' => $name,
            'parent_plugin' => $parentPlugin,
            'parent_baseid' => $parentBaseid,
            'uses_parent_map' => $usesParentMap ? 1 : 0,
            'updated_at' => $now->format(self::TIME_FORMAT),
        ];
        // LOD settings are kept until the game sends new ones; an older plugin that sends none leaves them as they are.
        if ($lod !== null) {
            $values['lod'] = json_encode($lod, JSON_THROW_ON_ERROR);
        }
        $id = self::findWorldspaceId($plugin, $baseid);
        if ($id !== null) {
            $connection->update('core_worldspace', $values, ['worldspace_id' => $id]);
            return $id;
        }
        $connection->insert('core_worldspace', ['plugin' => $plugin, 'baseid' => $baseid, 'created_at' => $values['updated_at']] + $values);

        return (int) $connection->lastInsertId();
    }

    /**
     * Returns the ID of the worldspace with this plugin and local FormID, or null when it is not stored.
     */
    public static function findWorldspaceId(string $plugin, string $baseid): ?int
    {
        $id = self::getInstance()->connection()->fetchOne(
            'SELECT worldspace_id FROM core_worldspace WHERE plugin = :plugin AND baseid = :baseid',
            ['plugin' => $plugin, 'baseid' => $baseid]
        );

        return $id === false ? null : (int) $id;
    }

    /**
     * Returns every worldspace with what computing its map worldspace needs.
     *
     * @return list<array{worldspace_id: int, plugin: string, baseid: string, parent_plugin: ?string,
     *     parent_baseid: ?string, uses_parent_map: bool, map_worldspace_id: ?int, editor_id: ?string, name: ?string}>
     */
    public static function allWorldspaces(): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT worldspace_id, plugin, baseid, editor_id, name, parent_plugin, parent_baseid, uses_parent_map, map_worldspace_id, lod '
            . 'FROM core_worldspace ORDER BY worldspace_id'
        );

        return array_map(static fn (array $row): array => [
            'worldspace_id' => (int) $row['worldspace_id'],
            'plugin' => (string) $row['plugin'],
            'baseid' => (string) $row['baseid'],
            'editor_id' => $row['editor_id'] === null ? null : (string) $row['editor_id'],
            'name' => $row['name'] === null ? null : (string) $row['name'],
            'parent_plugin' => $row['parent_plugin'] === null ? null : (string) $row['parent_plugin'],
            'parent_baseid' => $row['parent_baseid'] === null ? null : (string) $row['parent_baseid'],
            'uses_parent_map' => (bool) $row['uses_parent_map'],
            'map_worldspace_id' => $row['map_worldspace_id'] === null ? null : (int) $row['map_worldspace_id'],
            'lod' => is_string($row['lod'] ?? null) ? json_decode($row['lod'], true) : null,
        ], $rows);
    }

    /**
     * Writes the map worldspace computed for one worldspace.
     */
    public static function updateMapWorldspace(int $worldspaceId, ?int $mapWorldspaceId): void
    {
        self::getInstance()->connection()->update(
            'core_worldspace',
            ['map_worldspace_id' => $mapWorldspaceId],
            ['worldspace_id' => $worldspaceId]
        );
    }

    /**
     * Stores a game location by plugin and local FormID, or updates it, and says whether anything changed.
     *
     * @param array{name: string, editor_id: ?string, parent_plugin: ?string, parent_baseid: ?string,
     *     keywords: list<string>, tags: list<string>, last_seen_rid: string} $values
     * @return array{location_id: int, outcome: 'inserted'|'updated'|'unchanged'}
     */
    public static function saveGameLocation(string $plugin, string $baseid, array $values, DateTimeImmutable $now): array
    {
        $connection = self::getInstance()->connection();
        $row = [];
        foreach (self::GAME_COLUMNS as $column) {
            $value = $values[$column];
            $row[$column] = is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : $value;
        }
        $stored = $connection->fetchAssociative(
            'SELECT location_id, ' . implode(', ', self::GAME_COLUMNS) . " FROM core_location WHERE kind = 'game' AND plugin = :plugin AND baseid = :baseid",
            ['plugin' => $plugin, 'baseid' => $baseid]
        );
        $timestamp = $now->format(self::TIME_FORMAT);
        if ($stored === false) {
            $connection->insert('core_location', $row + [
                'kind' => 'game',
                'plugin' => $plugin,
                'baseid' => $baseid,
                'source' => 'dll_harvest',
                'position_source' => 'none',
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);

            return ['location_id' => (int) $connection->lastInsertId(), 'outcome' => 'inserted'];
        }

        $locationId = (int) $stored['location_id'];
        if (self::sameRow($stored, $row)) {
            return ['location_id' => $locationId, 'outcome' => 'unchanged'];
        }
        $connection->update('core_location', $row + ['updated_at' => $timestamp], ['location_id' => $locationId]);

        return ['location_id' => $locationId, 'outcome' => 'updated'];
    }

    /**
     * Replaces the markers of one location with the given set and says whether the set changed.
     *
     * @param list<array{marker_type: string, plugin: string, baseid: string, cell_plugin: ?string, cell_baseid: ?string,
     *     interior: ?bool, worldspace_id: ?int, x: ?float, y: ?float, z: ?float, disabled: bool, map_icon: ?int}> $markers
     */
    public static function replaceMarkers(int $locationId, array $markers): bool
    {
        $connection = self::getInstance()->connection();
        $stored = array_map(
            self::markerKey(...),
            $connection->fetchAllAssociative(
                'SELECT marker_type, plugin, baseid, cell_plugin, cell_baseid, interior, worldspace_id, x, y, z, disabled, map_icon '
                . 'FROM core_location_marker WHERE location_id = :id',
                ['id' => $locationId]
            )
        );
        $wanted = array_map(self::markerKey(...), $markers);
        sort($stored);
        sort($wanted);
        if ($stored === $wanted) {
            return false;
        }

        $connection->executeStatement('DELETE FROM core_location_marker WHERE location_id = :id', ['id' => $locationId]);
        foreach ($markers as $marker) {
            $connection->insert('core_location_marker', [
                'location_id' => $locationId,
                'marker_type' => $marker['marker_type'],
                'plugin' => $marker['plugin'],
                'baseid' => $marker['baseid'],
                'cell_plugin' => $marker['cell_plugin'],
                'cell_baseid' => $marker['cell_baseid'],
                'interior' => $marker['interior'] === null ? null : ($marker['interior'] ? 1 : 0),
                'worldspace_id' => $marker['worldspace_id'],
                'x' => $marker['x'],
                'y' => $marker['y'],
                'z' => $marker['z'],
                'disabled' => $marker['disabled'] ? 1 : 0,
                'map_icon' => $marker['map_icon'] ?? null,
            ]);
        }

        return true;
    }

    /**
     * Stores the locations the player has been to in one playthrough. With $complete the given set replaces the
     * stored one (the game's list after a load); otherwise the given locations are added (one just entered).
     *
     * @param list<int> $locationIds
     */
    public static function saveVisited(string $playthroughId, array $locationIds, bool $complete): void
    {
        $connection = self::getInstance()->connection();
        $connection->transactional(static function (Connection $connection) use ($playthroughId, $locationIds, $complete): void {
            if ($complete) {
                $connection->executeStatement('DELETE FROM core_location_visited WHERE playthrough_id = :playthrough', ['playthrough' => $playthroughId]);
            }
            foreach (array_values(array_unique($locationIds)) as $locationId) {
                $connection->executeStatement(
                    'INSERT INTO core_location_visited (playthrough_id, location_id) VALUES (:playthrough, :location) ON CONFLICT DO NOTHING',
                    ['playthrough' => $playthroughId, 'location' => $locationId]
                );
            }
        });
    }

    /**
     * Returns the IDs of the locations the player has been to in one playthrough.
     *
     * @return list<int>
     */
    public static function visitedIds(string $playthroughId): array
    {
        return array_map('intval', self::getInstance()->connection()->fetchFirstColumn(
            'SELECT location_id FROM core_location_visited WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId]
        ));
    }

    /**
     * Stores whether a location is cleared in one playthrough; the last observation wins.
     */
    public static function saveState(string $playthroughId, int $locationId, bool $cleared, DateTimeImmutable $now): void
    {
        $connection = self::getInstance()->connection();
        $values = ['cleared' => $cleared ? 1 : 0, 'updated_at' => $now->format(self::TIME_FORMAT)];
        $keys = ['playthrough_id' => $playthroughId, 'location_id' => $locationId];
        if ($connection->update('core_location_state', $values, $keys) === 0) {
            $connection->insert('core_location_state', $keys + $values);
        }
    }

    /**
     * Returns whether a location is cleared in a playthrough, or null when it was never observed there.
     */
    public static function findCleared(string $playthroughId, int $locationId): ?bool
    {
        $cleared = self::getInstance()->connection()->fetchOne(
            'SELECT cleared FROM core_location_state WHERE playthrough_id = :playthrough AND location_id = :id',
            ['playthrough' => $playthroughId, 'id' => $locationId]
        );

        return $cleared === false ? null : (bool) $cleared;
    }

    /**
     * Returns the IDs of the game locations with this plugin and local FormID (at most one, by the unique index).
     *
     * @return list<int>
     */
    public static function findGameLocationIds(string $plugin, string $baseid): array
    {
        return array_map('intval', self::getInstance()->connection()->fetchFirstColumn(
            "SELECT location_id FROM core_location WHERE kind = 'game' AND plugin = :plugin AND baseid = :baseid",
            ['plugin' => $plugin, 'baseid' => $baseid]
        ));
    }

    /**
     * Returns every location with what computing its parent, hold and position needs.
     *
     * @return list<array{location_id: int, kind: string, plugin: ?string, baseid: ?string, name: string,
     *     parent_location_id: ?int, parent_plugin: ?string, parent_baseid: ?string, hold_location_id: ?int,
     *     keywords: list<string>, map_worldspace_id: ?int, map_x: ?float, map_y: ?float, position_source: string,
     *     tags: list<string>, description: ?string, hidden: bool, playthrough_id: ?string}> Name and tags are the
     *     shown ones: the Locations page's override over the location's own.
     */
    public static function allLocations(): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT l.location_id, l.kind, l.plugin, l.baseid, COALESCE(c.name, l.name) AS name, l.name AS own_name, l.parent_location_id, '
            . 'l.parent_plugin, l.parent_baseid, l.hold_location_id, l.keywords, COALESCE(c.tags, l.tags) AS tags, c.description, c.hidden, '
            . 'l.map_worldspace_id, l.map_x, l.map_y, l.position_source, l.playthrough_id FROM core_location l '
            . 'LEFT JOIN core_location_custom c ON c.location_id = l.location_id ORDER BY l.location_id'
        );

        return array_map(static fn (array $row): array => self::locationRow($row) + self::shownValues($row) + [
            'playthrough_id' => $row['playthrough_id'] === null ? null : (string) $row['playthrough_id'],
        ], $rows);
    }

    /**
     * Returns one location by its stable ID, or null when it does not exist.
     *
     * @return array<string, mixed>|null The same shape as allLocations(), plus editor_id, tags and playthrough_id.
     */
    public static function findLocation(int $locationId): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT l.location_id, l.kind, l.plugin, l.baseid, COALESCE(c.name, l.name) AS name, l.name AS own_name, l.editor_id, l.parent_location_id, '
            . 'l.parent_plugin, l.parent_baseid, l.hold_location_id, l.keywords, COALESCE(c.tags, l.tags) AS tags, c.description, c.hidden, '
            . 'l.map_worldspace_id, l.map_x, l.map_y, l.position_source, l.playthrough_id '
            . 'FROM core_location l LEFT JOIN core_location_custom c ON c.location_id = l.location_id WHERE l.location_id = :id',
            ['id' => $locationId]
        );
        if ($row === false) {
            return null;
        }

        return self::locationRow($row) + self::shownValues($row) + [
            'editor_id' => $row['editor_id'] === null ? null : (string) $row['editor_id'],
            'playthrough_id' => $row['playthrough_id'] === null ? null : (string) $row['playthrough_id'],
        ];
    }

    /**
     * Tells whether $outer is $inner itself or one of its parents, up to 16 levels.
     *
     * One way only: a destination counts as reached when the player's place is
     * inside it, never when the player is merely in a place that contains it.
     */
    public static function isWithin(int $inner, int $outer): bool
    {
        if ($inner === $outer) {
            return true;
        }

        return self::getInstance()->connection()->fetchOne(
            'WITH RECURSIVE up (location_id, depth) AS ('
            . 'SELECT parent_location_id, 1 FROM core_location WHERE location_id = :inner AND parent_location_id IS NOT NULL '
            . 'UNION ALL SELECT l.parent_location_id, up.depth + 1 FROM core_location l JOIN up ON l.location_id = up.location_id '
            . 'WHERE l.parent_location_id IS NOT NULL AND up.depth < 16) '
            . 'SELECT 1 FROM up WHERE location_id = :outer LIMIT 1',
            ['inner' => $inner, 'outer' => $outer]
        ) !== false;
    }

    /**
     * Returns the hold of each of the given locations, by location ID, in one read; null for a location outside any hold.
     *
     * A location that does not exist has no entry.
     *
     * @param array<int, int> $locationIds
     * @return array<int, int|null>
     */
    public static function findHoldIds(array $locationIds): array
    {
        if ($locationIds === []) {
            return [];
        }
        $rows = self::getInstance()->connection()->fetchAllKeyValue(
            'SELECT location_id, hold_location_id FROM core_location WHERE location_id IN (:ids)',
            ['ids' => array_values($locationIds)],
            ['ids' => ArrayParameterType::INTEGER]
        );

        return array_map(static fn (mixed $holdId): ?int => $holdId === null ? null : (int) $holdId, $rows);
    }

    /**
     * Returns every marker, grouped by location ID.
     *
     * @return array<int, list<array{marker_type: string, interior: ?bool, worldspace_id: ?int, x: ?float, y: ?float, disabled: bool, map_icon: ?int}>>
     */
    public static function allMarkersByLocation(): array
    {
        $grouped = [];
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT location_id, marker_type, interior, worldspace_id, x, y, disabled, map_icon FROM core_location_marker ORDER BY id'
        );
        foreach ($rows as $row) {
            $grouped[(int) $row['location_id']][] = [
                'marker_type' => (string) $row['marker_type'],
                'interior' => $row['interior'] === null ? null : (bool) $row['interior'],
                'worldspace_id' => $row['worldspace_id'] === null ? null : (int) $row['worldspace_id'],
                'x' => $row['x'] === null ? null : (float) $row['x'],
                'y' => $row['y'] === null ? null : (float) $row['y'],
                'disabled' => (bool) $row['disabled'],
                'map_icon' => $row['map_icon'] === null ? null : (int) $row['map_icon'],
            ];
        }

        return $grouped;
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
        self::getInstance()->connection()->update('core_location', [
            'parent_location_id' => $parentLocationId,
            'hold_location_id' => $holdLocationId,
            'map_worldspace_id' => $mapWorldspaceId,
            'map_x' => $mapX,
            'map_y' => $mapY,
            'position_source' => $positionSource,
        ], ['location_id' => $locationId]);
    }

    /**
     * Returns the map worldspace of the worldspace with this plugin and local FormID, or null when none is known.
     */
    public static function findMapWorldspaceId(string $plugin, string $baseid): ?int
    {
        $id = self::getInstance()->connection()->fetchOne(
            'SELECT map_worldspace_id FROM core_worldspace WHERE plugin = :plugin AND baseid = :baseid',
            ['plugin' => $plugin, 'baseid' => $baseid]
        );

        return $id === false || $id === null ? null : (int) $id;
    }

    /**
     * Serializes named-place changes until the current transaction ends, so two requests cannot both pass the count and name checks.
     *
     * One lock for every place change: a curated name is checked against the
     * places of every playthrough, so a per-playthrough lock would not be
     * enough. Places change rarely, so the wait is short. SQLite, used by the
     * tests, already lets only one transaction write at a time.
     */
    public static function lockPlaces(): void
    {
        $connection = self::getInstance()->connection();
        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $connection->executeStatement('SELECT pg_advisory_xact_lock(:class, :key)', ['class' => self::PLACE_LOCK_CLASS, 'key' => self::PLACE_LOCK_KEY]);
        }
    }

    /**
     * Inserts a worldspace a named place stands in, only when it is not stored yet, and returns its ID.
     *
     * An existing row is returned as it is: only the location export updates
     * what the game reports about a worldspace. A new row gets its map
     * worldspace right away, so positions on it can be compared at once.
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
        $id = self::findWorldspaceId($plugin, $baseid);
        if ($id !== null) {
            return $id;
        }
        $id = self::saveWorldspace($plugin, $baseid, $editorId, $name, $parentPlugin, $parentBaseid, $usesParentMap, $now);
        self::updateMapWorldspace($id, $mapOf($id));

        return $id;
    }

    /**
     * Returns every named place of every playthrough, for checks that span them all, such as a curated name.
     *
     * @return list<array{location_id: int, kind: string, name: string, radius: ?float, map_worldspace_id: ?int,
     *     map_x: ?float, map_y: ?float}>
     */
    public static function allPlaces(): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            "SELECT location_id, kind, name, radius, map_worldspace_id, map_x, map_y FROM core_location WHERE kind IN ('curated', 'player') ORDER BY location_id"
        );

        return array_map(self::placeRow(...), $rows);
    }

    /**
     * Stores a named place, a curated or player row placed by hand, and returns its ID.
     *
     * @param array{kind: string, name: string, radius: float, parent_location_id: ?int, hold_location_id: ?int, map_worldspace_id: int,
     *     map_x: float, map_y: float, source: string, playthrough_id: ?string} $values
     */
    public static function insertPlace(array $values, DateTimeImmutable $now): int
    {
        $connection = self::getInstance()->connection();
        $timestamp = $now->format(self::TIME_FORMAT);
        $connection->insert('core_location', $values + [
            'keywords' => '[]',
            'tags' => '[]',
            'position_source' => 'manual',
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        return (int) $connection->lastInsertId();
    }

    /**
     * Renames a named place; game locations are never touched.
     */
    public static function renamePlace(int $locationId, string $name, DateTimeImmutable $now): void
    {
        // The caller holds the place lock, so the revision read here cannot move before the write.
        self::getInstance()->connection()->executeStatement(
            "UPDATE core_location SET name = :name, updated_at = :now WHERE location_id = :id AND kind <> 'game'",
            ['name' => $name, 'now' => self::nextRevisionTime($locationId, $now), 'id' => $locationId]
        );
    }

    /**
     * Deletes a named place; game locations are never touched.
     */
    public static function deletePlace(int $locationId): void
    {
        self::getInstance()->connection()->executeStatement(
            "DELETE FROM core_location WHERE location_id = :id AND kind <> 'game'",
            ['id' => $locationId]
        );
    }

    /**
     * Returns the named places a playthrough sees: every curated row and its own player rows.
     *
     * Without a playthrough only the curated rows are returned.
     *
     * @return list<array{location_id: int, kind: string, name: string, radius: ?float, map_worldspace_id: ?int,
     *     map_x: ?float, map_y: ?float}>
     */
    public static function visiblePlaces(?string $playthroughId): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT location_id, kind, name, radius, map_worldspace_id, map_x, map_y FROM core_location '
            . "WHERE kind = 'curated' OR (kind = 'player' AND playthrough_id = :playthrough) ORDER BY location_id",
            ['playthrough' => $playthroughId]
        );

        return array_map(self::placeRow(...), $rows);
    }

    /**
     * Returns the game locations a narrator may move the player to: each with one enabled map marker outdoors (in a
     * worldspace, not an interior), not hidden from prompts, named by its shown name. One row per location, its
     * lowest map marker; ordered by location ID.
     *
     * @return list<array{name: string, location_plugin: string, location_id: string, marker_plugin: string, marker_id: string}>
     */
    public static function teleportDestinations(): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT DISTINCT ON (l.location_id) COALESCE(c.name, l.name) AS name, l.plugin AS location_plugin, '
            . 'l.baseid AS location_id, m.plugin AS marker_plugin, m.baseid AS marker_id '
            . 'FROM core_location l JOIN core_location_marker m ON m.location_id = l.location_id '
            . 'LEFT JOIN core_location_custom c ON c.location_id = l.location_id '
            . "WHERE l.kind = 'game' AND m.marker_type = 'map_marker' AND m.disabled = FALSE "
            . 'AND m.worldspace_id IS NOT NULL AND COALESCE(m.interior, FALSE) = FALSE '
            . 'AND COALESCE(c.hidden, FALSE) = FALSE '
            . 'ORDER BY l.location_id, m.plugin, m.baseid'
        );

        return array_map(static fn (array $row): array => [
            'name' => (string) $row['name'],
            'location_plugin' => (string) $row['location_plugin'],
            'location_id' => (string) $row['location_id'],
            'marker_plugin' => (string) $row['marker_plugin'],
            'marker_id' => (string) $row['marker_id'],
        ], $rows);
    }

    /**
     * Returns the locations of one map that have a position of their own and that a playthrough sees, with their hold's name.
     *
     * A position inherited from a parent is left out: it says where the parent is, not the location.
     *
     * @return list<array{location_id: int, kind: string, name: string, radius: ?float, map_worldspace_id: ?int,
     *     map_x: ?float, map_y: ?float, hold: ?string}>
     */
    public static function positionedInMap(int $mapWorldspaceId, ?string $playthroughId): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT l.location_id, l.kind, COALESCE(c.name, l.name) AS name, l.radius, l.map_worldspace_id, l.map_x, l.map_y, '
            . 'c.description, COALESCE(hc.name, h.name) AS hold '
            . 'FROM core_location l LEFT JOIN core_location_custom c ON c.location_id = l.location_id '
            . 'LEFT JOIN core_location h ON h.location_id = l.hold_location_id LEFT JOIN core_location_custom hc ON hc.location_id = h.location_id '
            . 'WHERE l.map_worldspace_id = :map AND l.map_x IS NOT NULL AND l.map_y IS NOT NULL '
            . "AND l.position_source NOT IN ('none', 'parent') AND (l.kind <> 'player' OR l.playthrough_id = :playthrough) "
            // A location hidden from prompts is never named as where a position is.
            . 'AND COALESCE(c.hidden, FALSE) = FALSE '
            . 'ORDER BY l.location_id',
            ['map' => $mapWorldspaceId, 'playthrough' => $playthroughId]
        );

        return array_map(
            static fn (array $row): array => self::placeRow($row) + [
                'hold' => $row['hold'] === null ? null : (string) $row['hold'],
                'description' => $row['description'] === null ? null : (string) $row['description'],
            ],
            $rows
        );
    }

    /**
     * Returns one page of the location editor's list and how many rows the whole list has.
     *
     * "game" is the catalog the export writes, which every playthrough
     * shares; "named" is the curated places nobody owns and the player places
     * of exactly this playthrough (none without one). Rows are ordered by name,
     * then ID, so paging is stable while nothing is renamed. A revision is
     * given only to a named place read with a playthrough (see editorRow());
     * run it inside editorSnapshot() so the total and the page agree.
     *
     * @param 'game'|'named' $kind
     * @return array{total: int, items: list<array{location_id: string, kind: string, name: string, plugin: ?string,
     *     baseid: ?string, radius: ?float, revision: ?string}>}
     */
    public static function editorPage(string $kind, ?string $playthroughId, int $limit, int $offset): array
    {
        $connection = self::getInstance()->connection();
        [$where, $parameters, $types] = $kind === 'game'
            ? ["kind = 'game'", [], []]
            : [self::VISIBLE_NAMED, ['playthrough' => $playthroughId], ['playthrough' => ParameterType::STRING]];
        $total = (int) $connection->fetchOne('SELECT COUNT(*) FROM core_location WHERE ' . $where, $parameters, $types);
        $rows = $connection->fetchAllAssociative(
            'SELECT ' . self::EDITOR_COLUMNS . ' FROM core_location WHERE ' . $where
            . ' ORDER BY name ASC, location_id ASC LIMIT :limit OFFSET :offset',
            $parameters + ['limit' => $limit, 'offset' => $offset],
            $types + ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER]
        );

        return ['total' => $total, 'items' => array_map(static fn (array $row): array => self::editorRow($row, $playthroughId), $rows)];
    }

    /**
     * Returns one location as the editor shows it, or null when it does not exist or the playthrough does not see it.
     *
     * Game locations are seen by everyone; a named place only as in editorPage().
     * The revision follows editorRow(): text only for a named place read with
     * a playthrough, which is the only case editPlace() reads.
     *
     * @return array{location_id: string, kind: string, name: string, plugin: ?string, baseid: ?string, radius: ?float, revision: ?string}|null
     */
    public static function findEditorRow(int $locationId, ?string $playthroughId): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT ' . self::EDITOR_COLUMNS . " FROM core_location WHERE location_id = :id AND (kind = 'game' OR " . self::VISIBLE_NAMED . ')',
            ['id' => $locationId, 'playthrough' => $playthroughId],
            ['id' => ParameterType::INTEGER, 'playthrough' => ParameterType::STRING]
        );

        return $row === false ? null : self::editorRow($row, $playthroughId);
    }

    /**
     * Changes the name and radius of a named place this playthrough sees and moves its revision on; true when a row changed.
     *
     * The statement itself never touches a game location or a place outside
     * the playthrough's view, whatever the caller checked before. The caller
     * holds the place lock.
     */
    public static function updatePlace(int $locationId, string $playthroughId, string $name, float $radius, DateTimeImmutable $now): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'UPDATE core_location SET name = :name, radius = :radius, updated_at = :now '
            . "WHERE location_id = :id AND kind <> 'game' AND " . self::VISIBLE_NAMED,
            ['name' => $name, 'radius' => $radius, 'now' => self::nextRevisionTime($locationId, $now),
                'id' => $locationId, 'playthrough' => $playthroughId],
            ['id' => ParameterType::INTEGER, 'playthrough' => ParameterType::STRING]
        ) === 1;
    }

    /**
     * Returns one page of the unified location list and how many rows match, with the filters applied in SQL.
     *
     * The list holds every game location and the custom locations the
     * playthrough sees (curated places nobody owns, and its own player places).
     * Names, tags and hidden come from the overrides (core_location_custom)
     * over the location's own values. Run it inside editorSnapshot().
     *
     * @param array{source: string, q: ?string, hold: ?int, tag: ?string, cleared: ?string} $filters Checked by LocationEditor::readListQuery().
     * @return array{total: int, items: list<array<string, mixed>>}
     */
    public static function editorList(array $filters, ?string $playthroughId, int $limit, int $offset): array
    {
        $connection = self::getInstance()->connection();
        [$where, $parameters, $types] = self::listWhere($filters, $playthroughId);
        $from = ' FROM core_location l LEFT JOIN core_location_custom c ON c.location_id = l.location_id '
            . 'LEFT JOIN core_location_state s ON s.location_id = l.location_id AND s.playthrough_id = :playthrough ';
        $total = (int) $connection->fetchOne('SELECT COUNT(*)' . $from . 'WHERE ' . $where, $parameters, $types);
        $ids = array_map('intval', $connection->fetchFirstColumn(
            'SELECT l.location_id' . $from . 'WHERE ' . $where
            . ' ORDER BY COALESCE(c.name, l.name) ASC, l.location_id ASC LIMIT :limit OFFSET :offset',
            $parameters + ['limit' => $limit, 'offset' => $offset],
            $types + ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER]
        ));

        return ['total' => $total, 'items' => self::editorItems($ids, $playthroughId)];
    }

    /**
     * Returns one location as the unified editor shows it, or null when it does not exist or the playthrough does not see it.
     *
     * @return array<string, mixed>|null The shape of editorItems().
     */
    public static function findEditorItem(int $locationId, ?string $playthroughId): ?array
    {
        $visible = self::getInstance()->connection()->fetchOne(
            "SELECT location_id FROM core_location WHERE location_id = :id AND (kind = 'game' OR " . self::VISIBLE_NAMED . ')',
            ['id' => $locationId, 'playthrough' => $playthroughId],
            ['id' => ParameterType::INTEGER, 'playthrough' => ParameterType::STRING]
        );

        return $visible === false ? null : (self::editorItems([$locationId], $playthroughId)[0] ?? null);
    }

    /**
     * Returns the holds the list can be filtered by: every location that is its own hold, with its shown name.
     *
     * @return list<array{location_id: string, name: string}>
     */
    public static function editorHolds(): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT l.location_id, COALESCE(c.name, l.name) AS name FROM core_location l '
            . 'LEFT JOIN core_location_custom c ON c.location_id = l.location_id '
            . 'WHERE l.hold_location_id = l.location_id ORDER BY 2 ASC, l.location_id ASC'
        );

        return array_map(static fn (array $row): array => ['location_id' => (string) $row['location_id'], 'name' => (string) $row['name']], $rows);
    }

    /**
     * Returns every type tag in use on the locations a playthrough sees, sorted, for the type filter.
     *
     * @return list<string>
     */
    public static function editorTags(?string $playthroughId): array
    {
        $tags = [];
        $lists = self::getInstance()->connection()->fetchFirstColumn(
            'SELECT DISTINCT COALESCE(c.tags, l.tags) FROM core_location l LEFT JOIN core_location_custom c ON c.location_id = l.location_id '
            . "WHERE l.kind = 'game' OR " . self::visibleNamed('l'),
            ['playthrough' => $playthroughId],
            ['playthrough' => ParameterType::STRING]
        );
        foreach ($lists as $list) {
            foreach (self::jsonList($list) as $tag) {
                $tags[$tag] = true;
            }
        }
        $tags = array_keys($tags);
        sort($tags, SORT_NATURAL | SORT_FLAG_CASE);

        return array_values(array_map('strval', $tags));
    }

    /**
     * Returns the number of game locations in the catalog.
     */
    public static function countGameLocations(): int
    {
        return (int) self::getInstance()->connection()->fetchOne("SELECT COUNT(*) FROM core_location WHERE kind = 'game'");
    }

    /**
     * Returns the names of the plugins the active manifest has loaded, sorted, or an empty list before any manifest.
     *
     * A plugin missing from the latest manifest keeps its row with an empty FormID prefix.
     *
     * @return list<string>
     */
    public static function loadedGameFileNames(): array
    {
        $names = array_map('strval', self::getInstance()->connection()->fetchFirstColumn(
            "SELECT canonical_name FROM core_game_files WHERE formid_prefix <> '' ORDER BY canonical_name"
        ));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * Returns the record of the last complete export, or null before the first one.
     *
     * @return array{export_id: ?string, load_order_fingerprint: ?string, game_locations: int, last_full_export_at: ?string}|null
     */
    public static function catalogState(): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT export_id, load_order_fingerprint, game_locations, last_full_export_at FROM core_location_catalog_state WHERE id = 1'
        );
        if ($row === false) {
            return null;
        }

        return [
            'export_id' => $row['export_id'] === null ? null : (string) $row['export_id'],
            'load_order_fingerprint' => $row['load_order_fingerprint'] === null ? null : (string) $row['load_order_fingerprint'],
            'game_locations' => (int) $row['game_locations'],
            'last_full_export_at' => $row['last_full_export_at'] === null ? null : self::isoTime($row['last_full_export_at']),
        ];
    }

    /**
     * Records that a complete export finished: its ID, the plugins loaded then (as a fingerprint) and the catalog size.
     */
    public static function recordFullExport(?string $exportId, string $fingerprint, int $gameLocations, DateTimeImmutable $now): void
    {
        $connection = self::getInstance()->connection();
        $values = [
            'export_id' => $exportId,
            'load_order_fingerprint' => $fingerprint,
            'game_locations' => $gameLocations,
            'last_full_export_at' => $now->format(self::TIME_FORMAT),
            'updated_at' => $now->format(self::TIME_FORMAT),
        ];
        if ($connection->update('core_location_catalog_state', $values, ['id' => 1]) === 0) {
            $connection->insert('core_location_catalog_state', ['id' => 1] + $values);
        }
    }

    /**
     * Returns the overrides of one location, or null when none were ever written.
     *
     * @return array{name: ?string, description: ?string, tags: ?list<string>, hidden: bool, revision: string}|null
     */
    public static function findOverride(int $locationId): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT name, description, tags, hidden, updated_at FROM core_location_custom WHERE location_id = :id',
            ['id' => $locationId],
            ['id' => ParameterType::INTEGER]
        );
        if ($row === false) {
            return null;
        }

        return [
            'name' => $row['name'] === null ? null : (string) $row['name'],
            'description' => $row['description'] === null ? null : (string) $row['description'],
            'tags' => $row['tags'] === null ? null : self::jsonList($row['tags']),
            'hidden' => (bool) $row['hidden'],
            'revision' => (string) self::microseconds($row['updated_at']),
        ];
    }

    /**
     * Writes the overrides of one location and moves their revision forward; a reset keeps the row with every value empty.
     *
     * The row is never deleted, so its revision only ever grows. The caller holds the place lock.
     *
     * @param array{name: ?string, description: ?string, tags: ?list<string>, hidden: bool} $values
     */
    public static function saveOverride(int $locationId, array $values, DateTimeImmutable $now): void
    {
        $connection = self::getInstance()->connection();
        $stored = $connection->fetchOne(
            'SELECT updated_at FROM core_location_custom WHERE location_id = :id',
            ['id' => $locationId],
            ['id' => ParameterType::INTEGER]
        );
        $wanted = self::microseconds($now);
        if ($stored !== false && $stored !== null) {
            $wanted = max($wanted, self::microseconds($stored) + 1);
        }
        $row = [
            'name' => $values['name'],
            'description' => $values['description'],
            'tags' => $values['tags'] === null ? null : json_encode(array_values($values['tags']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'hidden' => $values['hidden'] ? 1 : 0,
            'updated_at' => self::timeText($wanted),
        ];
        if ($stored === false) {
            $connection->insert('core_location_custom', ['location_id' => $locationId] + $row);
            return;
        }
        $connection->update('core_location_custom', $row, ['location_id' => $locationId]);
    }

    /**
     * Changes a custom location this playthrough sees and moves its revision on; true when a row changed.
     *
     * Only the columns given are written. The statement never touches a game
     * location or a place outside the playthrough's view. The caller holds the
     * place lock.
     *
     * @param array<string, mixed> $columns Any of name, radius, tags (list), parent_location_id, hold_location_id, kind, playthrough_id.
     */
    public static function updateCustomLocation(int $locationId, string $playthroughId, array $columns, DateTimeImmutable $now): bool
    {
        $set = [];
        $parameters = ['id' => $locationId, 'playthrough' => $playthroughId, 'now' => self::nextRevisionTime($locationId, $now)];
        $types = ['id' => ParameterType::INTEGER, 'playthrough' => ParameterType::STRING];
        foreach ($columns as $column => $value) {
            if (!in_array($column, ['name', 'radius', 'tags', 'parent_location_id', 'hold_location_id', 'kind', 'playthrough_id'], true)) {
                throw new LogicException('A custom location column cannot be written here.');
            }
            $set[] = "{$column} = :v_{$column}";
            $parameters['v_' . $column] = $column === 'tags' ? json_encode(array_values($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : $value;
        }

        return self::getInstance()->connection()->executeStatement(
            'UPDATE core_location SET ' . implode(', ', [...$set, 'updated_at = :now'])
            . " WHERE location_id = :id AND kind <> 'game' AND " . self::VISIBLE_NAMED,
            $parameters,
            $types
        ) === 1;
    }

    /**
     * Deletes a custom location this playthrough sees; game locations are never touched. True when a row was deleted.
     */
    public static function deleteCustomLocation(int $locationId, string $playthroughId): bool
    {
        return self::getInstance()->connection()->executeStatement(
            "DELETE FROM core_location WHERE location_id = :id AND kind <> 'game' AND " . self::VISIBLE_NAMED,
            ['id' => $locationId, 'playthrough' => $playthroughId],
            ['id' => ParameterType::INTEGER, 'playthrough' => ParameterType::STRING]
        ) === 1;
    }

    /**
     * Returns the newest map position of an NPC in a playthrough, or null when it has none on a map.
     *
     * @return array{name: string, map_worldspace_id: int, map_x: float, map_y: float, interior: bool}|null
     */
    public static function latestNpcMapPosition(string $playthroughId, int $characterId): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT n.canonical_name AS name, p.map_worldspace_id, p.map_x, p.map_y, p.interior FROM core_bgl_position p '
            . 'JOIN core_npc n ON n.character_id = p.character_id '
            . 'WHERE p.playthrough_id = :playthrough AND p.character_id = :character ORDER BY p.gamets DESC, p.id DESC LIMIT 1',
            ['playthrough' => $playthroughId, 'character' => $characterId],
            ['character' => ParameterType::INTEGER]
        );
        if ($row === false || $row['map_worldspace_id'] === null || $row['map_x'] === null || $row['map_y'] === null) {
            return null;
        }

        return [
            'name' => (string) $row['name'],
            'map_worldspace_id' => (int) $row['map_worldspace_id'],
            'map_x' => (float) $row['map_x'],
            'map_y' => (float) $row['map_y'],
            'interior' => in_array($row['interior'], [true, 1, '1', 't', 'true'], true),
        ];
    }

    /**
     * Returns the NPCs with a tracked position in a playthrough, newest first, as the place picker lists them.
     *
     * @return list<array{character_id: string, name: string}>
     */
    public static function npcsWithPosition(string $playthroughId, int $limit): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT p.character_id, n.canonical_name AS name FROM core_bgl_position p JOIN core_npc n ON n.character_id = p.character_id '
            . 'WHERE p.playthrough_id = :playthrough AND p.map_x IS NOT NULL AND p.map_y IS NOT NULL '
            . 'GROUP BY p.character_id, n.canonical_name ORDER BY MAX(p.gamets) DESC, p.character_id LIMIT :limit',
            ['playthrough' => $playthroughId, 'limit' => $limit],
            ['limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => ['character_id' => (string) $row['character_id'], 'name' => (string) $row['name']], $rows);
    }

    /**
     * Builds the unified editor's items, in the order of the given IDs.
     *
     * Names, tags and hidden are the shown values: the override over the
     * location's own. A custom location carries a revision only when read
     * with a playthrough (its updated_at); a game location's revision is its
     * overrides' (or "1" before the first override), since only they are
     * edited.
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private static function editorItems(array $ids, ?string $playthroughId): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT l.location_id, l.kind, l.name AS own_name, c.name AS override_name, l.plugin, l.baseid, l.editor_id, l.radius, '
            . 'l.updated_at, c.updated_at AS custom_updated_at, l.tags AS own_tags, c.tags AS override_tags, c.description, c.hidden, '
            . 'l.parent_location_id, COALESCE(pc.name, p.name) AS parent_name, p.kind AS parent_kind, l.hold_location_id, '
            . 'COALESCE(hc.name, h.name) AS hold_name, s.cleared, l.map_worldspace_id, l.map_x, l.map_y, l.position_source, '
            // The game map icon of the location's map marker, an enabled one first, then the city icon before a town,
            // castle or the city's stables. A location without one that is the inside of a same-named place
            // (Abandoned Shack in Abandoned Shack) shows that place's icon.
            . "COALESCE((SELECT m.map_icon FROM core_location_marker m WHERE m.location_id = l.location_id AND m.marker_type = 'map_marker' "
            . 'AND m.map_icon IS NOT NULL ORDER BY m.disabled, ' . self::MAP_ICON_RANK_SQL . ', m.id LIMIT 1), '
            . "CASE WHEN lower(p.name) = lower(l.name) THEN (SELECT m.map_icon FROM core_location_marker m WHERE m.location_id = p.location_id "
            . "AND m.marker_type = 'map_marker' AND m.map_icon IS NOT NULL ORDER BY m.disabled, " . self::MAP_ICON_RANK_SQL . ', m.id LIMIT 1) END) AS map_icon '
            . 'FROM core_location l LEFT JOIN core_location_custom c ON c.location_id = l.location_id '
            . 'LEFT JOIN core_location p ON p.location_id = l.parent_location_id LEFT JOIN core_location_custom pc ON pc.location_id = p.location_id '
            . 'LEFT JOIN core_location h ON h.location_id = l.hold_location_id LEFT JOIN core_location_custom hc ON hc.location_id = h.location_id '
            . 'LEFT JOIN core_location_state s ON s.location_id = l.location_id AND s.playthrough_id = :playthrough '
            . 'WHERE l.location_id IN (:ids)',
            ['ids' => $ids, 'playthrough' => $playthroughId],
            ['ids' => ArrayParameterType::INTEGER, 'playthrough' => ParameterType::STRING]
        );
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['location_id']] = $row;
        }
        $items = [];
        foreach ($ids as $id) {
            if (!isset($byId[$id])) {
                continue;
            }
            $row = $byId[$id];
            $game = $row['kind'] === 'game';
            $ownTags = self::jsonList($row['own_tags']);
            $overrideTags = $row['override_tags'] === null ? null : self::jsonList($row['override_tags']);
            $revision = null;
            if ($game) {
                $revision = $row['custom_updated_at'] === null ? '1' : (string) self::microseconds($row['custom_updated_at']);
            } elseif ($playthroughId !== null) {
                $revision = (string) self::microseconds($row['updated_at']);
            }
            $items[] = [
                'location_id' => (string) $id,
                'kind' => (string) $row['kind'],
                'name' => (string) ($row['override_name'] ?? $row['own_name']),
                'game_name' => $game ? (string) $row['own_name'] : null,
                'plugin' => $row['plugin'] === null ? null : (string) $row['plugin'],
                'baseid' => $row['baseid'] === null ? null : (string) $row['baseid'],
                'editor_id' => $row['editor_id'] === null ? null : (string) $row['editor_id'],
                'radius' => $row['radius'] === null ? null : (float) $row['radius'],
                'tags' => $overrideTags ?? $ownTags,
                'game_tags' => $game ? $ownTags : null,
                'description' => $row['description'] === null ? null : (string) $row['description'],
                'hidden' => $row['hidden'] !== null && (bool) $row['hidden'],
                'overridden' => $game && ($row['override_name'] !== null || $row['override_tags'] !== null || $row['description'] !== null
                    || ($row['hidden'] !== null && (bool) $row['hidden'])),
                'parent' => $row['parent_location_id'] === null ? null
                    : ['location_id' => (string) $row['parent_location_id'], 'name' => (string) $row['parent_name'], 'kind' => (string) $row['parent_kind']],
                'hold' => $row['hold_location_id'] === null ? null
                    : ['location_id' => (string) $row['hold_location_id'], 'name' => (string) $row['hold_name']],
                'cleared' => $row['cleared'] === null ? null : (bool) $row['cleared'],
                'map_icon' => $row['map_icon'] === null ? null : (int) $row['map_icon'],
                'position' => $row['map_worldspace_id'] === null || $row['map_x'] === null || $row['map_y'] === null ? null : [
                    'map_worldspace_id' => (string) $row['map_worldspace_id'],
                    'x' => round((float) $row['map_x'], 1),
                    'y' => round((float) $row['map_y'], 1),
                    'source' => (string) $row['position_source'],
                ],
                'revision' => $revision,
            ];
        }

        return $items;
    }

    /**
     * Builds the WHERE clause of the unified list from its checked filters.
     *
     * @param array{source: string, q: ?string, hold: ?int, tag: ?string, cleared: ?string} $filters
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private static function listWhere(array $filters, ?string $playthroughId): array
    {
        $parameters = ['playthrough' => $playthroughId];
        $types = ['playthrough' => ParameterType::STRING];
        $where = [match ($filters['source']) {
            'game' => "l.kind = 'game'",
            'shared' => "(l.kind = 'curated' AND l.playthrough_id IS NULL)",
            'playthrough' => "(l.kind = 'player' AND l.playthrough_id = :playthrough)",
            'custom' => self::visibleNamed('l'),
            default => "(l.kind = 'game' OR " . self::visibleNamed('l') . ')',
        }];
        if ($filters['q'] !== null) {
            $where[] = "(LOWER(COALESCE(c.name, l.name)) LIKE :q ESCAPE '!' OR LOWER(l.name) LIKE :q ESCAPE '!' OR LOWER(COALESCE(l.editor_id, '')) LIKE :q ESCAPE '!')";
            $parameters['q'] = '%' . self::likeText(mb_strtolower($filters['q'])) . '%';
        }
        if ($filters['hold'] !== null) {
            $where[] = 'l.hold_location_id = :hold';
            $parameters['hold'] = $filters['hold'];
            $types['hold'] = ParameterType::INTEGER;
        }
        if ($filters['tag'] !== null) {
            // A JSON list's text holds each tag as a quoted JSON string on both PostgreSQL and SQLite.
            $where[] = "CAST(COALESCE(c.tags, l.tags) AS TEXT) LIKE :tag ESCAPE '!'";
            $parameters['tag'] = '%' . self::likeText(json_encode($filters['tag'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) . '%';
        }
        if ($filters['cleared'] === 'cleared') {
            $where[] = 's.cleared = :cleared';
            $parameters['cleared'] = true;
            $types['cleared'] = ParameterType::BOOLEAN;
        } elseif ($filters['cleared'] === 'not_cleared') {
            $where[] = '(s.cleared IS NULL OR s.cleared = :cleared)';
            $parameters['cleared'] = false;
            $types['cleared'] = ParameterType::BOOLEAN;
        }

        return [implode(' AND ', $where), $parameters, $types];
    }

    /**
     * Returns the named-place visibility rule for a table alias.
     */
    private static function visibleNamed(string $alias): string
    {
        return "(({$alias}.kind = 'curated' AND {$alias}.playthrough_id IS NULL) OR ({$alias}.kind = 'player' AND {$alias}.playthrough_id = :playthrough))";
    }

    /**
     * Escapes the LIKE wildcards of a text with "!".
     */
    private static function likeText(string $text): string
    {
        return strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }

    /**
     * Returns a stored timestamp as ISO 8601 text in UTC.
     */
    private static function isoTime(mixed $time): string
    {
        $parsed = $time instanceof DateTimeImmutable ? $time : new DateTimeImmutable((string) $time);

        return $parsed->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Returns microseconds since 1970 as the UTC text both PostgreSQL and SQLite keep exactly.
     */
    private static function timeText(int $microseconds): string
    {
        $time = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', intdiv($microseconds, 1000000), $microseconds % 1000000));
        if ($time === false) {
            throw new LogicException('A location revision time could not be built.');
        }

        return $time->setTimezone(new DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }

    /**
     * Returns the number of locations of each kind, for the status command.
     *
     * @return array<string, int>
     */
    public static function countByKind(): array
    {
        $counts = [];
        foreach (self::getInstance()->connection()->fetchAllAssociative('SELECT kind, COUNT(*) AS n FROM core_location GROUP BY kind ORDER BY kind') as $row) {
            $counts[(string) $row['kind']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * Converts a database row to the location shape the manager works with.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function locationRow(array $row): array
    {
        return [
            'location_id' => (int) $row['location_id'],
            'kind' => (string) $row['kind'],
            'plugin' => $row['plugin'] === null ? null : (string) $row['plugin'],
            'baseid' => $row['baseid'] === null ? null : (string) $row['baseid'],
            'name' => (string) $row['name'],
            'parent_location_id' => $row['parent_location_id'] === null ? null : (int) $row['parent_location_id'],
            'parent_plugin' => $row['parent_plugin'] === null ? null : (string) $row['parent_plugin'],
            'parent_baseid' => $row['parent_baseid'] === null ? null : (string) $row['parent_baseid'],
            'hold_location_id' => $row['hold_location_id'] === null ? null : (int) $row['hold_location_id'],
            'keywords' => self::jsonList($row['keywords']),
            'map_worldspace_id' => $row['map_worldspace_id'] === null ? null : (int) $row['map_worldspace_id'],
            'map_x' => $row['map_x'] === null ? null : (float) $row['map_x'],
            'map_y' => $row['map_y'] === null ? null : (float) $row['map_y'],
            'position_source' => (string) $row['position_source'],
        ];
    }

    /**
     * Returns the values the overrides change for a row read with core_location_custom c: tags, description and hidden.
     *
     * The name is already the shown one in the row (COALESCE(c.name, l.name)); own_name is the location's own,
     * which names set earlier (such as bgl.home) still match after a rename on the Locations page.
     *
     * @param array<string, mixed> $row
     * @return array{own_name: string, tags: list<string>, description: ?string, hidden: bool}
     */
    private static function shownValues(array $row): array
    {
        return [
            'own_name' => (string) ($row['own_name'] ?? $row['name']),
            'tags' => self::jsonList($row['tags']),
            'description' => $row['description'] === null ? null : (string) $row['description'],
            'hidden' => $row['hidden'] !== null && (bool) $row['hidden'],
        ];
    }

    /**
     * Runs the editor's reads (active playthrough, total and page, or one row) in one read-only snapshot.
     *
     * PostgreSQL gets REPEATABLE READ, READ ONLY as the first statement of a
     * new transaction, so every read sees the same committed state; that
     * statement is only valid at the start of a real transaction, so a caller
     * already inside one (where it would become a savepoint) is refused. A
     * SQLite transaction already reads one consistent state. Like
     * LocationCatalogReadDAO::read().
     *
     * @template T
     * @param callable(): T $work Only reads.
     * @return T
     * @throws LogicException When a transaction is already active.
     * @throws RuntimeException On a platform other than PostgreSQL or SQLite.
     */
    public static function editorSnapshot(callable $work): mixed
    {
        $connection = self::getInstance()->connection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Location editor reads need their own transaction.');
        }

        return $connection->transactional(static function (Connection $connection) use ($work): mixed {
            $platform = $connection->getDatabasePlatform();
            if ($platform instanceof PostgreSQLPlatform) {
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } elseif (!$platform instanceof SQLitePlatform) {
                throw new RuntimeException('Location editor reads require PostgreSQL or SQLite.');
            }

            return $work();
        });
    }

    /**
     * Converts a database row to the shape the location editor answers with.
     *
     * The ID stays decimal text, so a browser never rounds it. updated_at
     * becomes the revision, its microseconds since 1970 in UTC as text, only
     * for a named place read with a playthrough: a game location is never
     * edited here and a curated place cannot be changed while no playthrough
     * is active, so both carry null and no page offers an editor for them.
     *
     * @param array<string, mixed> $row
     * @return array{location_id: string, kind: string, name: string, plugin: ?string, baseid: ?string, radius: ?float, revision: ?string}
     */
    private static function editorRow(array $row, ?string $playthroughId): array
    {
        return [
            'location_id' => (string) $row['location_id'],
            'kind' => (string) $row['kind'],
            'name' => (string) $row['name'],
            'plugin' => $row['plugin'] === null ? null : (string) $row['plugin'],
            'baseid' => $row['baseid'] === null ? null : (string) $row['baseid'],
            'radius' => $row['radius'] === null ? null : (float) $row['radius'],
            'revision' => $row['kind'] === 'game' || $playthroughId === null ? null : (string) self::microseconds($row['updated_at']),
        ];
    }

    /**
     * Returns the updated_at a change of a named place writes: now, or one microsecond after the stored value when now is not later.
     *
     * The revision is updated_at, so it must move forward on every change,
     * even when two changes fall in the same microsecond or the clock went
     * back; a rename back to an old name still gets a new revision. The value
     * is written in the UTC text both PostgreSQL and SQLite keep exactly.
     */
    private static function nextRevisionTime(int $locationId, DateTimeImmutable $now): string
    {
        $stored = self::getInstance()->connection()->fetchOne(
            'SELECT updated_at FROM core_location WHERE location_id = :id',
            ['id' => $locationId],
            ['id' => ParameterType::INTEGER]
        );
        $wanted = self::microseconds($now);
        if ($stored !== false && $stored !== null) {
            $wanted = max($wanted, self::microseconds($stored) + 1);
        }
        $time = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', intdiv($wanted, 1000000), $wanted % 1000000));
        if ($time === false) {
            throw new LogicException('A location revision time could not be built.');
        }

        return $time->setTimezone(new DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }

    /**
     * Returns a stored or PHP timestamp as whole microseconds since 1970 in UTC.
     *
     * PostgreSQL answers in the session's time zone and drops trailing zeros
     * of the fraction; the instant parsed is the same either way.
     */
    private static function microseconds(mixed $time): int
    {
        $parsed = $time instanceof DateTimeImmutable ? $time : new DateTimeImmutable((string) $time);

        return (int) $parsed->format('U') * 1000000 + (int) $parsed->format('u');
    }

    /**
     * Converts a database row to the shape named places and nearby locations are compared in.
     *
     * @param array<string, mixed> $row
     * @return array{location_id: int, kind: string, name: string, radius: ?float, map_worldspace_id: ?int, map_x: ?float, map_y: ?float}
     */
    private static function placeRow(array $row): array
    {
        return [
            'location_id' => (int) $row['location_id'],
            'kind' => (string) $row['kind'],
            'name' => (string) $row['name'],
            'radius' => $row['radius'] === null ? null : (float) $row['radius'],
            'map_worldspace_id' => $row['map_worldspace_id'] === null ? null : (int) $row['map_worldspace_id'],
            'map_x' => $row['map_x'] === null ? null : (float) $row['map_x'],
            'map_y' => $row['map_y'] === null ? null : (float) $row['map_y'],
        ];
    }

    /**
     * Decodes a JSON list column; anything that is not a list of strings reads as empty.
     *
     * @return list<string>
     */
    private static function jsonList(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }

    /**
     * Tells whether a stored location row already holds the values of a record.
     *
     * JSON columns are compared decoded, because PostgreSQL rewrites JSONB text.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $row
     */
    private static function sameRow(array $stored, array $row): bool
    {
        foreach ($row as $column => $value) {
            $current = $stored[$column];
            if ($column === 'keywords' || $column === 'tags') {
                if (self::jsonList($current) !== self::jsonList($value)) {
                    return false;
                }
                continue;
            }
            if (($current === null ? null : (string) $current) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Writes a marker as one comparable string, so a stored set and a new one can be compared.
     *
     * @param array<string, mixed> $marker
     */
    private static function markerKey(array $marker): string
    {
        $number = static fn (mixed $value): string => $value === null ? '' : sprintf('%.3F', (float) $value);
        $flag = static fn (mixed $value): string => $value === null ? '' : ((bool) $value ? '1' : '0');

        return implode('|', [
            $marker['marker_type'], $marker['plugin'], $marker['baseid'],
            $marker['cell_plugin'] ?? '', $marker['cell_baseid'] ?? '', $flag($marker['interior']),
            $marker['worldspace_id'] === null ? '' : (string) (int) $marker['worldspace_id'],
            $number($marker['x']), $number($marker['y']), $number($marker['z']), $flag($marker['disabled']),
            ($marker['map_icon'] ?? null) === null ? '' : (string) (int) $marker['map_icon'],
        ]);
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
            'Database::boot() must be called before reading or writing locations.'
        );
    }
}
