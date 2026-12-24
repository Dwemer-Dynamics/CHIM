<?php

/**
 * Turns a raw position sample of a Background Life NPC into a place: a known location, a global map position and how sure that is.
 *
 * Nothing here reads the database: it receives the location catalog rows once
 * and resolves samples against them, so the rules can be tested on their own.
 *
 * Rules, first match wins:
 * 1. The game named the actor's current location and the catalog knows it:
 *    that location, confidence "reported".
 * 2. Outdoors, in a worldspace with a map, with no known reported location:
 *    the nearest game location with a map position within NEAR_RADIUS,
 *    confidence "near"; none that close gives no location. Places a player
 *    named (curated and player rows) are never used.
 * 3. Otherwise no location, confidence "none". Never (0, 0) and never the
 *    last known place.
 *
 * Map position: outdoors in a worldspace with a map, the sample's own x/y
 * (walled cities share Tamriel's coordinates); indoors, the map position of
 * the resolved location, if any.
 *
 * A sample that moved further than anyone can travel since the previous one
 * is flagged "jump" but still stored: fast travel and teleports do that, and
 * the next tracking pass reads the position again.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Managers\WorldManager\WorldManager;

final class BglPositionResolver
{
    public const CONFIDENCE_REPORTED = 'reported';
    public const CONFIDENCE_NEAR = 'near';
    public const CONFIDENCE_NONE = 'none';

    public const FLAG_JUMP = 'jump';

    // Two exterior cells: close enough to say the actor is at that place.
    public const NEAR_RADIUS = 8192.0;
    // Game time of one game hour on the gamets scale; the game clock owns the value.
    public const GAMETS_PER_HOUR = WorldManager::GAMETS_PER_HOUR;
    // Faster than a horse at full gallop for a whole game hour, with room to spare.
    public const MAX_UNITS_PER_GAME_HOUR = 120000.0;
    // Below this distance a move is never called a jump, however short the time.
    public const MIN_JUMP_DISTANCE = 20000.0;

    /** @var array<string, array{worldspace_id: int, map_worldspace_id: ?int}> */
    private array $worldspaces = [];
    /** @var array<string, array{location_id: int, map_worldspace_id: ?int, map_x: ?float, map_y: ?float}> */
    private array $gameLocations = [];
    /** @var list<array{location_id: int, map_worldspace_id: int, map_x: float, map_y: float}> */
    private array $mappedLocations = [];

    /**
     * Indexes the catalog rows: worldspaces and game locations by plugin + local FormID, and every location with a map position.
     *
     * @param list<array<string, mixed>> $worldspaces Rows of Location::allWorldspaces().
     * @param list<array<string, mixed>> $locations Rows of Location::allLocations().
     */
    public function __construct(array $worldspaces, array $locations)
    {
        foreach ($worldspaces as $worldspace) {
            $this->worldspaces[self::key($worldspace['plugin'], $worldspace['baseid'])] = [
                'worldspace_id' => (int) $worldspace['worldspace_id'],
                'map_worldspace_id' => $worldspace['map_worldspace_id'] === null ? null : (int) $worldspace['map_worldspace_id'],
            ];
        }
        foreach ($locations as $location) {
            $row = [
                'location_id' => (int) $location['location_id'],
                'map_worldspace_id' => $location['map_worldspace_id'] === null ? null : (int) $location['map_worldspace_id'],
                'map_x' => $location['map_x'] === null ? null : (float) $location['map_x'],
                'map_y' => $location['map_y'] === null ? null : (float) $location['map_y'],
            ];
            if ($location['kind'] === 'game' && $location['plugin'] !== null && $location['baseid'] !== null) {
                $this->gameLocations[self::key($location['plugin'], $location['baseid'])] = $row;
            }
            // Only game locations place an NPC: a place a player named belongs to one playthrough and is a spot, not a location.
            if ($location['kind'] === 'game' && $row['map_worldspace_id'] !== null && $row['map_x'] !== null && $row['map_y'] !== null) {
                $this->mappedLocations[] = $row;
            }
        }
    }

    /**
     * Resolves one decoded sample, comparing it with the NPC's previous resolved sample when there is one.
     *
     * @param array{interior: bool, worldspace_plugin: ?string, worldspace_baseid: ?string, x: float, y: float,
     *     reported_location_plugin: ?string, reported_location_baseid: ?string, gamets: int} $sample
     * @param array{gamets: int, map_worldspace_id: ?int, map_x: ?float, map_y: ?float}|null $previous
     * @return array{location_id: ?int, map_worldspace_id: ?int, map_x: ?float, map_y: ?float, confidence: string, flag: ?string}
     */
    public function resolve(array $sample, ?array $previous): array
    {
        $reported = $sample['reported_location_plugin'] === null || $sample['reported_location_baseid'] === null
            ? null
            : ($this->gameLocations[self::key($sample['reported_location_plugin'], $sample['reported_location_baseid'])] ?? null);

        // Outdoors, the sample's own coordinates are a map position when its worldspace has a map.
        $mapWorldspaceId = null;
        if (!$sample['interior'] && $sample['worldspace_plugin'] !== null && $sample['worldspace_baseid'] !== null) {
            $mapWorldspaceId = $this->worldspaces[self::key($sample['worldspace_plugin'], $sample['worldspace_baseid'])]['map_worldspace_id'] ?? null;
        }

        if ($mapWorldspaceId !== null) {
            $place = ['map_worldspace_id' => $mapWorldspaceId, 'map_x' => $sample['x'], 'map_y' => $sample['y']];
            if ($reported !== null) {
                $result = ['location_id' => $reported['location_id'], 'confidence' => self::CONFIDENCE_REPORTED] + $place;
            } else {
                $near = $this->nearest($mapWorldspaceId, $sample['x'], $sample['y']);
                $result = [
                    'location_id' => $near,
                    'confidence' => $near === null ? self::CONFIDENCE_NONE : self::CONFIDENCE_NEAR,
                ] + $place;
            }
        } elseif ($reported !== null) {
            // Indoors (or in a worldspace without a map) the place is the location's own map position.
            $result = [
                'location_id' => $reported['location_id'],
                'confidence' => self::CONFIDENCE_REPORTED,
                'map_worldspace_id' => $reported['map_worldspace_id'],
                'map_x' => $reported['map_x'],
                'map_y' => $reported['map_y'],
            ];
        } else {
            $result = ['location_id' => null, 'confidence' => self::CONFIDENCE_NONE, 'map_worldspace_id' => null, 'map_x' => null, 'map_y' => null];
        }

        return $result + ['flag' => $this->jumped($sample['gamets'], $result, $previous) ? self::FLAG_JUMP : null];
    }

    /**
     * Returns the nearest mapped location in that map worldspace within NEAR_RADIUS, or null.
     */
    private function nearest(int $mapWorldspaceId, float $x, float $y): ?int
    {
        $best = null;
        $bestDistance = self::NEAR_RADIUS;
        foreach ($this->mappedLocations as $location) {
            if ($location['map_worldspace_id'] !== $mapWorldspaceId) {
                continue;
            }
            $distance = hypot($location['map_x'] - $x, $location['map_y'] - $y);
            if ($distance <= $bestDistance) {
                $best = $location['location_id'];
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    /**
     * Tells whether the move from the previous sample is longer than anyone can travel in the game time between them.
     *
     * Only samples with map positions on the same map are compared; a sample
     * older than the previous one is never called a jump.
     *
     * @param array{map_worldspace_id: ?int, map_x: ?float, map_y: ?float} $current
     * @param array{gamets: int, map_worldspace_id: ?int, map_x: ?float, map_y: ?float}|null $previous
     */
    private function jumped(int $gamets, array $current, ?array $previous): bool
    {
        if ($previous === null || $current['map_x'] === null || $previous['map_x'] === null
            || $current['map_worldspace_id'] !== $previous['map_worldspace_id'] || $gamets < $previous['gamets']) {
            return false;
        }
        $distance = hypot($current['map_x'] - $previous['map_x'], $current['map_y'] - $previous['map_y']);
        $hours = ($gamets - $previous['gamets']) / self::GAMETS_PER_HOUR;

        return $distance > self::MIN_JUMP_DISTANCE && $distance > $hours * self::MAX_UNITS_PER_GAME_HOUR;
    }

    /**
     * Builds the lookup key of a plugin + local FormID; plugin names compare without case.
     */
    private static function key(string $plugin, string $baseid): string
    {
        return strtolower($plugin) . '|' . strtoupper($baseid);
    }
}
