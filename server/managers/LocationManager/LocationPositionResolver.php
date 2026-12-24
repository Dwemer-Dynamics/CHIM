<?php

/**
 * Works out, from stored rows only, each location's parent link, hold and position on a global map.
 *
 * Nothing here reads the database: it receives the rows and returns what
 * changed, so the rules can be tested on their own and run again over the
 * whole catalog whenever a batch arrives.
 *
 * Map worldspaces: a worldspace that uses its parent's map (the walled cities
 * in Tamriel) shares its parent's coordinates. The DLL reports that flag; the
 * five vanilla city worldspaces the previous plugin listed are also known here,
 * for a DLL that does not send it.
 *
 * Position of a game location, first match wins:
 * 1. an enabled map marker in a worldspace that has a map;
 * 2. else its world marker, then its horse marker, under the same rule;
 * 3. else its location center, then its outside entrance, outdoors;
 * 4. else the position of the nearest ancestor that has one (up to 16 links);
 * 5. else none, never (0, 0).
 * Curated and player rows keep a position set by hand or from their anchor,
 * and otherwise take their parent's.
 */
declare(strict_types=1);

namespace Chim\Managers\LocationManager;

use Chim\Core\Entities\System\Location;

final class LocationPositionResolver
{
    // A location or worldspace chain deeper than this many parent links is treated as broken (as in the DLL).
    public const MAX_DEPTH = 16;
    public const HOLD_KEYWORD = 'LocTypeHold';

    private const SKYRIM = 'skyrim.esm';
    private const TAMRIEL = '0000003C';
    // WhiterunWorld, RiftenWorld, SolitudeWorld, WindhelmWorld, MarkarthWorld: they share Tamriel's coordinates.
    private const TAMRIEL_CITIES = ['0001A26F', '0001691D', '00037EDF', '00016BB4', '00016D71'];

    // Marker types tried, in order, for a location's own position, and whether they must be outdoors.
    private const OWN_POSITION_RULES = [
        [Location::MARKER_MAP, false, 'map_marker'],
        [Location::MARKER_WORLD, false, 'world_marker'],
        [Location::MARKER_HORSE, false, 'horse_marker'],
        [Location::MARKER_LOCATION_CENTER, true, 'center_marker'],
        [Location::MARKER_OUTSIDE_ENTRANCE, true, 'outside_entrance'],
        // A load door outside that leads into the location: a house or shop with markers only inside stands at its door.
        [Location::MARKER_OUTSIDE_DOOR, true, 'outside_door'],
    ];

    // Position sources a server-side computation must not overwrite on curated and player rows.
    private const KEPT_SOURCES = ['manual', 'anchor'];

    /**
     * Returns the map worldspace of every worldspace, by worldspace ID.
     *
     * @param list<array{worldspace_id: int, plugin: string, baseid: string, parent_plugin: ?string,
     *     parent_baseid: ?string, uses_parent_map: bool}> $worldspaces
     * @return array<int, int>
     */
    public static function mapWorldspaces(array $worldspaces): array
    {
        $byKey = [];
        $byId = [];
        foreach ($worldspaces as $worldspace) {
            $byKey[$worldspace['plugin'] . '|' . $worldspace['baseid']] = $worldspace['worldspace_id'];
            $byId[$worldspace['worldspace_id']] = $worldspace;
        }
        $tamriel = $byKey[self::SKYRIM . '|' . self::TAMRIEL] ?? null;

        // The worldspace whose map this one shows directly, or null when it is its own map.
        $mapParent = static function (array $worldspace) use ($byKey, $tamriel): ?int {
            if ($worldspace['uses_parent_map'] && $worldspace['parent_plugin'] !== null) {
                $parent = $byKey[$worldspace['parent_plugin'] . '|' . $worldspace['parent_baseid']] ?? null;
                if ($parent !== null && $parent !== $worldspace['worldspace_id']) {
                    return $parent;
                }
            }
            if ($tamriel !== null && $worldspace['plugin'] === self::SKYRIM && in_array($worldspace['baseid'], self::TAMRIEL_CITIES, true)) {
                return $tamriel;
            }

            return null;
        };

        $maps = [];
        foreach ($byId as $id => $worldspace) {
            $current = $id;
            for ($depth = 0; $depth < self::MAX_DEPTH; $depth++) {
                $next = $mapParent($byId[$current]);
                if ($next === null) {
                    break;
                }
                $current = $next;
            }
            $maps[$id] = $current;
        }

        return $maps;
    }

    /**
     * Computes parent link, hold and position for every location and returns those that differ from the stored values.
     *
     * @param list<array<string, mixed>> $locations Rows as Location::allLocations() returns them.
     * @param array<int, list<array<string, mixed>>> $markersByLocation Markers as Location::allMarkersByLocation() returns them.
     * @param array<int, int> $mapWorldspaces Worldspace ID => map worldspace ID.
     * @return array<int, array{parent_location_id: ?int, hold_location_id: ?int, map_worldspace_id: ?int,
     *     map_x: ?float, map_y: ?float, position_source: string}> Changed rows by location ID.
     */
    public static function compute(array $locations, array $markersByLocation, array $mapWorldspaces): array
    {
        $byId = [];
        $gameByKey = [];
        foreach ($locations as $location) {
            $byId[$location['location_id']] = $location;
            if ($location['kind'] === Location::KIND_GAME) {
                $gameByKey[$location['plugin'] . '|' . $location['baseid']] = $location['location_id'];
            }
        }

        // Parent links first: every later step walks them.
        $parents = [];
        foreach ($byId as $id => $location) {
            $parents[$id] = self::parentOf($location, $gameByKey, $byId);
        }

        $own = [];
        foreach ($byId as $id => $location) {
            $own[$id] = self::ownPosition($location, $markersByLocation[$id] ?? [], $mapWorldspaces);
        }

        $changes = [];
        foreach ($byId as $id => $location) {
            $position = $own[$id] ?? self::inheritedPosition($id, $parents, $own);
            $computed = [
                'parent_location_id' => $parents[$id],
                'hold_location_id' => self::holdOf($id, $parents, $byId),
                'map_worldspace_id' => $position['map_worldspace_id'] ?? null,
                'map_x' => $position['map_x'] ?? null,
                'map_y' => $position['map_y'] ?? null,
                'position_source' => $position['position_source'] ?? 'none',
            ];
            if (!self::sameComputed($location, $computed)) {
                $changes[$id] = $computed;
            }
        }

        return $changes;
    }

    /**
     * Finds the parent of a location: a game row's parent comes from the FormID the game reported.
     *
     * Curated and player rows keep the parent set by hand. A location is never its own parent.
     *
     * @param array<string, mixed> $location
     * @param array<string, int> $gameByKey
     * @param array<int, array<string, mixed>> $byId
     */
    private static function parentOf(array $location, array $gameByKey, array $byId): ?int
    {
        if ($location['kind'] !== Location::KIND_GAME) {
            $parent = $location['parent_location_id'];
            return $parent !== null && isset($byId[$parent]) && $parent !== $location['location_id'] ? $parent : null;
        }
        if ($location['parent_plugin'] === null || $location['parent_baseid'] === null) {
            return null;
        }
        $parent = $gameByKey[$location['parent_plugin'] . '|' . $location['parent_baseid']] ?? null;

        return $parent === $location['location_id'] ? null : $parent;
    }

    /**
     * Returns the position a location has from its own markers, or the kept one of a hand-placed row.
     *
     * @param array<string, mixed> $location
     * @param list<array<string, mixed>> $markers
     * @param array<int, int> $mapWorldspaces
     * @return array{map_worldspace_id: int, map_x: float, map_y: float, position_source: string}|null
     */
    private static function ownPosition(array $location, array $markers, array $mapWorldspaces): ?array
    {
        if ($location['kind'] !== Location::KIND_GAME) {
            if (in_array($location['position_source'], self::KEPT_SOURCES, true) && $location['map_worldspace_id'] !== null
                && $location['map_x'] !== null && $location['map_y'] !== null) {
                return [
                    'map_worldspace_id' => $location['map_worldspace_id'],
                    'map_x' => $location['map_x'],
                    'map_y' => $location['map_y'],
                    'position_source' => $location['position_source'],
                ];
            }

            return null;
        }

        foreach (self::OWN_POSITION_RULES as [$type, $mustBeOutdoors, $source]) {
            foreach ($markers as $marker) {
                if ($marker['marker_type'] !== $type || $marker['disabled'] || $marker['x'] === null || $marker['y'] === null) {
                    continue;
                }
                if ($mustBeOutdoors && $marker['interior'] !== false) {
                    continue;
                }
                $map = $marker['worldspace_id'] === null ? null : ($mapWorldspaces[$marker['worldspace_id']] ?? null);
                if ($map === null) {
                    continue;
                }

                return ['map_worldspace_id' => $map, 'map_x' => $marker['x'], 'map_y' => $marker['y'], 'position_source' => $source];
            }
        }

        return null;
    }

    /**
     * Takes the position of the nearest ancestor that has one of its own.
     *
     * @param array<int, ?int> $parents
     * @param array<int, ?array<string, mixed>> $own
     * @return array<string, mixed>|null
     */
    private static function inheritedPosition(int $id, array $parents, array $own): ?array
    {
        $current = $parents[$id] ?? null;
        for ($depth = 0; $current !== null && $depth < self::MAX_DEPTH; $depth++) {
            if ($current === $id) {
                return null;
            }
            if (($own[$current] ?? null) !== null) {
                return ['position_source' => 'parent'] + $own[$current];
            }
            $current = $parents[$current] ?? null;
        }

        return null;
    }

    /**
     * Finds the first location with the hold keyword, starting from the location itself.
     *
     * @param array<int, ?int> $parents
     * @param array<int, array<string, mixed>> $byId
     */
    private static function holdOf(int $id, array $parents, array $byId): ?int
    {
        $current = $id;
        for ($depth = 0; $current !== null && $depth <= self::MAX_DEPTH; $depth++) {
            if (in_array(self::HOLD_KEYWORD, $byId[$current]['keywords'], true)) {
                return $current;
            }
            $current = $parents[$current] ?? null;
            if ($current === $id) {
                return null;
            }
        }

        return null;
    }

    /**
     * Tells whether the stored computed values already equal the new ones.
     *
     * @param array<string, mixed> $location
     * @param array<string, mixed> $computed
     */
    private static function sameComputed(array $location, array $computed): bool
    {
        foreach ($computed as $column => $value) {
            $stored = $location[$column];
            if (is_float($value) || is_float($stored)) {
                if ($value === null || $stored === null || abs((float) $value - (float) $stored) > 0.001) {
                    return false;
                }
                continue;
            }
            if ($stored !== $value) {
                return false;
            }
        }

        return true;
    }
}
