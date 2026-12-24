<?php

/**
 * Checks the location the game observed and returns its known fields in their canonical form.
 *
 * The game sends only the fields it knows: name, location_rid, cell_rid,
 * interior, hold, weather and, outdoors, the player's position
 * ({worldspace_rid, x, y, z}). A field that is sent must be valid; null is not
 * a value. The rids are runtime FormIDs of the current game session and never
 * identify a location for the server. Other keys, such as passages, text,
 * description or a nested location_id, are not checked here and stay with the caller.
 */
declare(strict_types=1);

namespace Chim\Managers\WorldManager;

use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;

final class LocationObservation
{
    // The weather words the game may send.
    public const WEATHER = ['clear', 'cloudy', 'rain', 'snow'];

    // Skyrim positions are far below this; a larger value is a broken reading, not a place.
    private const MAX_COORDINATE = 10000000.0;

    /**
     * Returns the known fields that were sent, checked and canonical; an empty observation returns [].
     *
     * Names are trimmed, rids are written as eight uppercase hex digits, and
     * interior and weather are kept as they are. No length limit is added to
     * the one the request body already has.
     *
     * @param array<mixed> $location
     * @param string $field The request field that holds the observation, for error messages.
     * @return array{name?: string, location_rid?: string, cell_rid?: string, interior?: bool, hold?: string, weather?: string,
     *     position?: array{worldspace_rid: string, x: float, y: float, z: float}}
     * @throws InvalidArgumentException When the observation is not an object or a known field is invalid.
     */
    public static function canonical(array $location, string $field): array
    {
        if ($location !== [] && array_is_list($location)) {
            throw new InvalidArgumentException("The {$field} field must be an object.");
        }

        $canonical = [];
        foreach (['name', 'hold'] as $key) {
            if (array_key_exists($key, $location)) {
                $text = is_string($location[$key]) ? trim($location[$key]) : '';
                if ($text === '') {
                    throw new InvalidArgumentException("The {$field}.{$key} field must be a non-empty string.");
                }
                $canonical[$key] = $text;
            }
        }
        foreach (['location_rid', 'cell_rid'] as $key) {
            if (array_key_exists($key, $location)) {
                $rid = RuntimeId::tryParse($location[$key]);
                if ($rid === null) {
                    throw new InvalidArgumentException("The {$field}.{$key} field must be a FormID.");
                }
                $canonical[$key] = $rid->value;
            }
        }
        if (array_key_exists('interior', $location)) {
            if (!is_bool($location['interior'])) {
                throw new InvalidArgumentException("The {$field}.interior field must be true or false.");
            }
            $canonical['interior'] = $location['interior'];
        }
        if (array_key_exists('weather', $location)) {
            if (!in_array($location['weather'], self::WEATHER, true)) {
                throw new InvalidArgumentException("The {$field}.weather field must be one of: " . implode(', ', self::WEATHER) . '.');
            }
            $canonical['weather'] = $location['weather'];
        }

        if (array_key_exists('position', $location)) {
            $canonical['position'] = self::position($location['position'], $field);
        }

        return $canonical;
    }

    /**
     * Checks the player's outdoor position: the worldspace and finite coordinates within the game's range.
     *
     * @return array{worldspace_rid: string, x: float, y: float, z: float}
     * @throws InvalidArgumentException When the position is not an object or a value is invalid.
     */
    private static function position(mixed $position, string $field): array
    {
        $worldspace = is_array($position) ? RuntimeId::tryParse($position['worldspace_rid'] ?? null) : null;
        if ($worldspace === null) {
            throw new InvalidArgumentException("The {$field}.position field must be an object with a worldspace_rid FormID.");
        }
        $canonical = ['worldspace_rid' => $worldspace->value];
        foreach (['x', 'y', 'z'] as $axis) {
            // z says nothing about the map, so a position without it is still usable.
            $value = $position[$axis] ?? ($axis === 'z' ? 0.0 : null);
            if (!is_int($value) && !is_float($value) || !is_finite((float) $value) || abs((float) $value) > self::MAX_COORDINATE) {
                throw new InvalidArgumentException("The {$field}.position.{$axis} field must be a finite game coordinate.");
            }
            $canonical[$axis] = (float) $value;
        }

        return $canonical;
    }
}
