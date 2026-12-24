<?php

/**
 * Says where a point on a map is in words a scene can use: at a named place, near a location, around it, or in the wilds of a hold.
 *
 * Nothing here reads the database: it receives the locations of one map that
 * have a position of their own and compares distances, so the rules can be
 * tested on their own. Coordinates of different maps are never compared; the
 * caller passes the rows of the map the point is on.
 *
 * Rules, first match wins:
 * 1. Inside the radius of a named place (a curated or player row): "at" that
 *    place. When several hold the point, the one with the nearest centre wins.
 * 2. Else, when the game itself names a location for the point, nothing: the
 *    scene already says where it is.
 * 3. Else the nearest location: "near" within the near radius, "around"
 *    within the around radius, and beyond that "wilds" with the hold of that
 *    location. Without a hold, nothing; a place is never guessed.
 */
declare(strict_types=1);

namespace Chim\Managers\LocationManager;

use Chim\Core\Entities\System\Location;

final class VicinityFinder
{
    public const RELATION_AT = 'at';
    public const RELATION_NEAR = 'near';
    public const RELATION_AROUND = 'around';
    public const RELATION_WILDS = 'wilds';
    public const RELATIONS = [self::RELATION_AT, self::RELATION_NEAR, self::RELATION_AROUND, self::RELATION_WILDS];

    /**
     * Describes the point from the locations of its map, or returns null when nothing can be said.
     *
     * @param list<array{location_id: int, kind: string, name: string, radius: ?float, map_x: ?float, map_y: ?float, hold?: ?string}> $locations
     * @param bool $inGameLocation Whether the game already names a location for the point.
     * @return array{location_id: int, name: string, kind: string, relation: string, distance: float, hold: ?string}|null
     */
    public static function find(array $locations, float $x, float $y, float $nearRadius, float $aroundRadius, bool $inGameLocation): ?array
    {
        $place = self::placeAt($locations, $x, $y);
        if ($place !== null) {
            return self::describe($place['row'], self::RELATION_AT, $place['distance']);
        }
        if ($inGameLocation) {
            return null;
        }

        $nearest = null;
        $nearestDistance = INF;
        foreach ($locations as $location) {
            if ($location['map_x'] === null || $location['map_y'] === null) {
                continue;
            }
            $distance = hypot($location['map_x'] - $x, $location['map_y'] - $y);
            if ($distance < $nearestDistance) {
                $nearest = $location;
                $nearestDistance = $distance;
            }
        }
        if ($nearest === null) {
            return null;
        }
        if ($nearestDistance <= $nearRadius) {
            return self::describe($nearest, self::RELATION_NEAR, $nearestDistance);
        }
        if ($nearestDistance <= $aroundRadius) {
            return self::describe($nearest, self::RELATION_AROUND, $nearestDistance);
        }
        // Far from everything, only the hold is worth naming.
        $hold = $nearest['hold'] ?? null;

        return is_string($hold) && trim($hold) !== '' ? self::describe($nearest, self::RELATION_WILDS, $nearestDistance) : null;
    }

    /**
     * Returns the named place whose radius holds the point, with the distance to its centre, or null when there is none.
     *
     * Game locations have no radius and never match. Among several places the nearest centre wins.
     *
     * @param list<array{location_id: int, kind: string, name: string, radius: ?float, map_x: ?float, map_y: ?float}> $locations
     * @return array{row: array<string, mixed>, distance: float}|null
     */
    public static function placeAt(array $locations, float $x, float $y): ?array
    {
        $best = null;
        foreach ($locations as $location) {
            if ($location['kind'] === Location::KIND_GAME || $location['radius'] === null || $location['map_x'] === null || $location['map_y'] === null) {
                continue;
            }
            $distance = hypot($location['map_x'] - $x, $location['map_y'] - $y);
            if ($distance <= $location['radius'] && ($best === null || $distance < $best['distance'])) {
                $best = ['row' => $location, 'distance' => $distance];
            }
        }

        return $best;
    }

    /**
     * Writes one result in the shape the scene description reads.
     *
     * @param array<string, mixed> $location
     * The description written on the Locations page is added only for a named place the position is at.
     *
     * @return array{location_id: int, name: string, kind: string, relation: string, distance: float, hold: ?string, description?: string}
     */
    private static function describe(array $location, string $relation, float $distance): array
    {
        $hold = $location['hold'] ?? null;
        $description = $location['description'] ?? null;

        return [
            'location_id' => (int) $location['location_id'],
            'name' => (string) $location['name'],
            'kind' => (string) $location['kind'],
            'relation' => $relation,
            'distance' => round($distance, 1),
            'hold' => is_string($hold) && trim($hold) !== '' ? $hold : null,
            ...($relation === self::RELATION_AT && is_string($description) && $description !== '' ? ['description' => $description] : []),
        ];
    }
}
