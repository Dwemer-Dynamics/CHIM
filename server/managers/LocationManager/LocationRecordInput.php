<?php

/**
 * Checks one location record sent by the DLL and returns it in canonical form.
 *
 * A record describes one BGSLocation as the game sees it: its runtime ID,
 * name, editor ID, parent, keywords, cleared flag and markers. Every runtime
 * ID is normalized to eight uppercase hexadecimal digits; nothing is decoded
 * here, because decoding needs the active load order. The DLL sends no
 * computed coordinates, flags or tags: the server derives them.
 */
declare(strict_types=1);

namespace Chim\Managers\LocationManager;

use Chim\Core\Entities\System\Location;
use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;

final class LocationRecordInput
{
    public const MAX_NAME_LENGTH = 255;
    public const MAX_KEYWORDS = 64;
    public const MAX_MARKERS = 32;
    // The game's map icon types (MARKER_TYPE) run from 0 to 65; anything else is not an icon.
    private const MAX_MAP_ICON = 65;
    // Skyrim positions are far below this; a larger value is a broken reading, not a place.
    private const MAX_COORDINATE = 10000000.0;

    /**
     * Keeps the checked values.
     *
     * @param list<string> $keywords
     * @param list<array{type: string, rid: string, cell_rid: ?string, interior: ?bool,
     *     worldspace: ?array{rid: string, editor_id: ?string, name: ?string, parent_rid: ?string, uses_parent_map: bool},
     *     position: ?array{0: float, 1: float, 2: float}, disabled: bool}> $markers
     */
    private function __construct(
        public readonly string $rid,
        public readonly string $name,
        public readonly ?string $editorId,
        public readonly ?string $parentRid,
        public readonly array $keywords,
        public readonly ?bool $cleared,
        public readonly array $markers,
    ) {
    }

    /**
     * Checks a record and returns it in canonical form.
     *
     * @throws InvalidArgumentException When a field has the wrong type, an invalid runtime ID or is out of range.
     */
    public static function fromArray(mixed $record): self
    {
        if (!is_array($record) || array_is_list($record) && $record !== []) {
            throw new InvalidArgumentException('A location record must be an object.');
        }

        $rid = self::rid($record['rid'] ?? null, 'rid');
        $name = $record['name'] ?? '';
        if (!is_string($name) || mb_strlen($name) > self::MAX_NAME_LENGTH || !mb_check_encoding($name, 'UTF-8')) {
            throw new InvalidArgumentException("The name of location {$rid} must be text of at most 255 characters.");
        }
        if (trim($name) === '') {
            // A location without a name cannot be named to an NPC, so it is not stored.
            throw new InvalidArgumentException("Location {$rid} has no name.");
        }

        $keywords = $record['keywords'] ?? [];
        if (!is_array($keywords) || !array_is_list($keywords) || count($keywords) > self::MAX_KEYWORDS) {
            throw new InvalidArgumentException("The keywords of location {$rid} must be a list of at most 64 editor IDs.");
        }
        foreach ($keywords as $keyword) {
            self::editorId($keyword, "a keyword of location {$rid}");
        }

        $cleared = $record['cleared'] ?? null;
        if ($cleared !== null && !is_bool($cleared)) {
            throw new InvalidArgumentException("The cleared flag of location {$rid} must be true or false.");
        }

        $markers = $record['markers'] ?? [];
        if (!is_array($markers) || !array_is_list($markers) || count($markers) > self::MAX_MARKERS) {
            throw new InvalidArgumentException("The markers of location {$rid} must be a list of at most 32 entries.");
        }

        return new self(
            $rid,
            trim($name),
            self::optionalEditorId($record['editor_id'] ?? null, "the editor ID of location {$rid}"),
            self::optionalRid($record['parent_rid'] ?? null, "parent_rid of location {$rid}"),
            array_values(array_unique($keywords)),
            $cleared,
            array_map(static fn (mixed $marker): array => self::marker($marker, $rid), $markers)
        );
    }

    /**
     * Checks one marker of a location.
     *
     * @return array<string, mixed>
     */
    private static function marker(mixed $marker, string $locationRid): array
    {
        if (!is_array($marker)) {
            throw new InvalidArgumentException("A marker of location {$locationRid} must be an object.");
        }
        $type = $marker['type'] ?? null;
        if (!is_string($type) || !in_array($type, Location::MARKER_TYPES, true)) {
            throw new InvalidArgumentException("A marker of location {$locationRid} has an unknown type; use one of " . implode(', ', Location::MARKER_TYPES) . '.');
        }
        $interior = $marker['interior'] ?? null;
        $disabled = $marker['disabled'] ?? false;
        if ($interior !== null && !is_bool($interior) || !is_bool($disabled)) {
            throw new InvalidArgumentException("The interior and disabled flags of a marker of location {$locationRid} must be true or false.");
        }
        $mapIcon = $marker['map_icon'] ?? null;
        if ($mapIcon !== null && (!is_int($mapIcon) || $mapIcon < 0 || $mapIcon > self::MAX_MAP_ICON)) {
            throw new InvalidArgumentException("The map icon of a marker of location {$locationRid} must be a whole number from 0 to " . self::MAX_MAP_ICON . '.');
        }

        return [
            'type' => $type,
            'rid' => self::rid($marker['rid'] ?? null, "the {$type} of location {$locationRid}"),
            'cell_rid' => self::optionalRid($marker['cell_rid'] ?? null, "the cell of the {$type} of location {$locationRid}"),
            'interior' => $interior,
            'worldspace' => self::worldspace($marker['worldspace'] ?? null, $locationRid),
            'position' => self::position($marker['position'] ?? null, $locationRid),
            'disabled' => $disabled,
            'map_icon' => $mapIcon,
        ];
    }

    /**
     * Checks the worldspace of a marker; null when the marker is in an interior or the worldspace is unknown.
     *
     * lod is the worldspace's terrain LOD settings when the game sent readable ones, else null: a malformed value
     * is dropped rather than refusing the location.
     *
     * @return array{rid: string, editor_id: ?string, name: ?string, parent_rid: ?string, uses_parent_map: bool,
     *     lod: ?array{x0: int, y0: int, stride: int, min_level: int, max_level: int}}|null
     */
    private static function worldspace(mixed $worldspace, string $locationRid): ?array
    {
        if ($worldspace === null) {
            return null;
        }
        if (!is_array($worldspace)) {
            throw new InvalidArgumentException("The worldspace of a marker of location {$locationRid} must be an object.");
        }
        $name = $worldspace['name'] ?? null;
        if ($name !== null && (!is_string($name) || mb_strlen($name) > self::MAX_NAME_LENGTH || !mb_check_encoding($name, 'UTF-8'))) {
            throw new InvalidArgumentException("The worldspace name of a marker of location {$locationRid} must be text of at most 255 characters.");
        }
        $usesParentMap = $worldspace['uses_parent_map'] ?? false;
        if (!is_bool($usesParentMap)) {
            throw new InvalidArgumentException("uses_parent_map of a worldspace of location {$locationRid} must be true or false.");
        }

        return [
            'rid' => self::rid($worldspace['rid'] ?? null, "a worldspace of location {$locationRid}"),
            'editor_id' => self::optionalEditorId($worldspace['editor_id'] ?? null, "a worldspace editor ID of location {$locationRid}"),
            'name' => $name === null || trim($name) === '' ? null : trim($name),
            'parent_rid' => self::optionalRid($worldspace['parent_rid'] ?? null, "the parent worldspace of location {$locationRid}"),
            'uses_parent_map' => $usesParentMap,
            'lod' => self::lod($worldspace['lod'] ?? null),
        ];
    }

    /**
     * Checks a worldspace's LOD settings (LODSettings\<EditorID>.lod): the south-west cell, the stride in cells and
     * the lowest and highest level, each a level of 4, 8, 16 or 32. Returns null for anything else.
     *
     * @return array{x0: int, y0: int, stride: int, min_level: int, max_level: int}|null
     */
    private static function lod(mixed $lod): ?array
    {
        if (!is_array($lod)) {
            return null;
        }
        $values = [];
        foreach (['x0', 'y0', 'stride', 'min_level', 'max_level'] as $key) {
            if (!is_int($lod[$key] ?? null)) {
                return null;
            }
            $values[$key] = $lod[$key];
        }
        $levels = [4, 8, 16, 32];
        if (abs($values['x0']) > 1024 || abs($values['y0']) > 1024 || $values['stride'] < 1 || $values['stride'] > 2048
            || !in_array($values['min_level'], $levels, true) || !in_array($values['max_level'], $levels, true)
            || $values['min_level'] > $values['max_level']) {
            return null;
        }

        return $values;
    }

    /**
     * Checks a position: three finite numbers, x, y and z.
     *
     * @return array{0: float, 1: float, 2: float}|null
     */
    private static function position(mixed $position, string $locationRid): ?array
    {
        if ($position === null) {
            return null;
        }
        if (!is_array($position) || !array_is_list($position) || count($position) !== 3) {
            throw new InvalidArgumentException("The position of a marker of location {$locationRid} must be [x, y, z].");
        }
        foreach ($position as $value) {
            if (!is_int($value) && !is_float($value) || !is_finite((float) $value) || abs((float) $value) > self::MAX_COORDINATE) {
                throw new InvalidArgumentException("The position of a marker of location {$locationRid} must hold finite game coordinates.");
            }
        }

        return [(float) $position[0], (float) $position[1], (float) $position[2]];
    }

    /**
     * Checks a required runtime ID and returns it as eight uppercase digits.
     */
    private static function rid(mixed $rid, string $what): string
    {
        $parsed = RuntimeId::tryParse($rid);
        if ($parsed === null) {
            throw new InvalidArgumentException("The {$what} must be a runtime FormID in hexadecimal text, such as 0001BDF1.");
        }

        return $parsed->value;
    }

    /**
     * Checks a runtime ID that may be missing; null and an absent field mean "none".
     */
    private static function optionalRid(mixed $rid, string $what): ?string
    {
        return $rid === null ? null : self::rid($rid, $what);
    }

    /**
     * Checks an editor ID: printable ASCII without spaces, at most 255 characters.
     */
    private static function editorId(mixed $editorId, string $what): string
    {
        if (!is_string($editorId) || preg_match('/^[\x21-\x7E]{1,255}$/D', $editorId) !== 1) {
            throw new InvalidArgumentException("The {$what} must be an editor ID of printable characters without spaces.");
        }

        return $editorId;
    }

    /**
     * Checks an editor ID that may be missing or empty.
     */
    private static function optionalEditorId(mixed $editorId, string $what): ?string
    {
        return $editorId === null || $editorId === '' ? null : self::editorId($editorId, $what);
    }
}
