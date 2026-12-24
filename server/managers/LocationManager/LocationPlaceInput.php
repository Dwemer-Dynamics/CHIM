<?php

/**
 * Checks a named-place request from the game before anything is stored.
 *
 * The request names a place at the player's position, renames, updates or
 * removes one, or only asks which place is there. Everything in it comes from
 * the game and is not trusted: the action and kind must be known words, the
 * name is cleaned and limited, the radius and coordinates must be finite and
 * within range, types and description follow the Locations page's rules
 * (LocationEditor::tags() and description()), and every runtime ID must be
 * hexadecimal text.
 */
declare(strict_types=1);

namespace Chim\Managers\LocationManager;

use Chim\Core\Entities\System\Location;
use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;

final class LocationPlaceInput
{
    public const ACTION_LOOK = 'look';
    public const ACTION_CREATE = 'create';
    public const ACTION_RENAME = 'rename';
    public const ACTION_REMOVE = 'remove';
    // Changes any of the name, size, types and description of the place with location_id.
    public const ACTION_UPDATE = 'update';
    public const ACTIONS = [self::ACTION_LOOK, self::ACTION_CREATE, self::ACTION_RENAME, self::ACTION_REMOVE, self::ACTION_UPDATE];

    // The kinds a request may create; a game location only comes from the export.
    public const KINDS = [Location::KIND_PLAYER, Location::KIND_CURATED];

    public const MAX_NAME_LENGTH = 80;
    // Game units: from a few steps around the player to two exterior cells.
    public const MIN_RADIUS = 256.0;
    public const MAX_RADIUS = 8192.0;

    // Skyrim positions are far below this; a larger value is a broken reading, not a place.
    private const MAX_COORDINATE = 10000000.0;
    // A playthrough ID as the game and the location editor send it.
    public const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /**
     * Keeps the checked values; fields an action does not use are null.
     *
     * @param array{rid: string, editor_id: ?string, name: ?string, parent_rid: ?string, uses_parent_map: bool} $worldspace
     */
    private function __construct(
        public readonly string $action,
        public readonly string $playthroughId,
        public readonly float $x,
        public readonly float $y,
        public readonly array $worldspace,
        public readonly ?string $kind,
        public readonly ?string $name,
        public readonly ?float $radius,
        public readonly ?int $locationId,
        public readonly ?string $locationRid,
        // Types given with create or update; null when the request does not set them.
        public readonly ?array $tags = null,
        // Whether the request sets the description, and to what (null clears it).
        public readonly bool $setsDescription = false,
        public readonly ?string $description = null,
    ) {
    }

    /**
     * Checks a request body and returns it in canonical form.
     *
     * @throws InvalidArgumentException When a field is missing, has the wrong type or is out of range.
     */
    public static function fromArray(mixed $input): self
    {
        if (!is_array($input) || ($input['type'] ?? null) !== 'locations.place') {
            throw new InvalidArgumentException('The request type must be locations.place.');
        }
        $action = $input['action'] ?? null;
        if (!is_string($action) || !in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException('The action must be one of: ' . implode(', ', self::ACTIONS) . '.');
        }
        $playthroughId = $input['playthrough_id'] ?? null;
        if (!is_string($playthroughId) || preg_match(self::UUID_PATTERN, $playthroughId) !== 1) {
            throw new InvalidArgumentException('The playthrough_id must be a lowercase UUID.');
        }
        $position = $input['position'] ?? null;
        if (!is_array($position)) {
            throw new InvalidArgumentException('The position must be an object with x, y and a worldspace.');
        }

        $creates = $action === self::ACTION_CREATE;
        $updates = $action === self::ACTION_UPDATE;
        $names = $creates || $action === self::ACTION_RENAME || ($updates && array_key_exists('name', $input));
        $changesOne = $action === self::ACTION_RENAME || $action === self::ACTION_REMOVE || $updates;
        $describes = $creates || $updates;
        if ($updates && !array_key_exists('name', $input) && !array_key_exists('radius', $input) && !array_key_exists('tags', $input)
            && !array_key_exists('description', $input)) {
            throw new InvalidArgumentException('An update must change the name, the radius, the tags or the description.');
        }
        $kind = $input['kind'] ?? null;
        if ($creates && (!is_string($kind) || !in_array($kind, self::KINDS, true))) {
            throw new InvalidArgumentException('The kind must be one of: ' . implode(', ', self::KINDS) . '.');
        }
        $locationId = $input['location_id'] ?? null;
        if ($changesOne && (!is_int($locationId) || $locationId < 1)) {
            throw new InvalidArgumentException('The location_id must be a positive integer.');
        }
        $locationRid = $input['location_rid'] ?? null;
        if ($locationRid !== null && RuntimeId::tryParse($locationRid) === null) {
            throw new InvalidArgumentException('The location_rid must be a runtime FormID in hexadecimal text.');
        }

        return new self(
            $action,
            $playthroughId,
            self::coordinate($position['x'] ?? null, 'x'),
            self::coordinate($position['y'] ?? null, 'y'),
            self::worldspace($position['worldspace'] ?? null),
            $creates ? $kind : null,
            $names ? self::name($input['name'] ?? null) : null,
            $creates || ($updates && array_key_exists('radius', $input)) ? self::radius($input['radius'] ?? null) : null,
            $changesOne ? $locationId : null,
            $locationRid === null ? null : RuntimeId::tryParse($locationRid)->value,
            $describes && array_key_exists('tags', $input) ? LocationEditor::tags($input['tags']) : null,
            $describes && array_key_exists('description', $input),
            $describes && array_key_exists('description', $input) ? LocationEditor::description($input['description']) : null,
        );
    }

    /**
     * Cleans a place name: runs of spaces become one space, and the result must be 1 to 80 characters without control characters.
     *
     * @throws InvalidArgumentException When the name is not usable.
     */
    public static function name(mixed $name): string
    {
        if (!is_string($name) || !mb_check_encoding($name, 'UTF-8')) {
            throw new InvalidArgumentException('The name must be text.');
        }
        // Line breaks and other control characters could break the scene description apart.
        if (preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $name) === 1) {
            throw new InvalidArgumentException('The name must not contain control characters or line breaks.');
        }
        $clean = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($clean === '' || mb_strlen($clean) > self::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException('The name must have 1 to ' . self::MAX_NAME_LENGTH . ' characters.');
        }

        return $clean;
    }

    /**
     * Checks the radius of a place, in game units; the location editor uses the same range.
     *
     * @throws InvalidArgumentException When the radius is not a finite number in range.
     */
    public static function radius(mixed $radius): float
    {
        if (!is_int($radius) && !is_float($radius) || !is_finite((float) $radius)
            || (float) $radius < self::MIN_RADIUS || (float) $radius > self::MAX_RADIUS) {
            throw new InvalidArgumentException('The radius must be a number from ' . (int) self::MIN_RADIUS . ' to ' . (int) self::MAX_RADIUS . ' game units.');
        }

        return (float) $radius;
    }

    /**
     * Checks one coordinate of the player's position.
     */
    private static function coordinate(mixed $value, string $axis): float
    {
        if (!is_int($value) && !is_float($value) || !is_finite((float) $value) || abs((float) $value) > self::MAX_COORDINATE) {
            throw new InvalidArgumentException("The position {$axis} must be a finite game coordinate.");
        }

        return (float) $value;
    }

    /**
     * Checks the worldspace the player stands in, in the shape a location marker reports it.
     *
     * @return array{rid: string, editor_id: ?string, name: ?string, parent_rid: ?string, uses_parent_map: bool}
     */
    private static function worldspace(mixed $worldspace): array
    {
        if (!is_array($worldspace)) {
            throw new InvalidArgumentException('The position needs a worldspace object; a place can only be named outdoors.');
        }
        $rid = RuntimeId::tryParse($worldspace['rid'] ?? null);
        $parentRid = $worldspace['parent_rid'] ?? null;
        if ($rid === null || ($parentRid !== null && RuntimeId::tryParse($parentRid) === null)) {
            throw new InvalidArgumentException('The worldspace rid and parent_rid must be runtime FormIDs in hexadecimal text.');
        }
        $editorId = $worldspace['editor_id'] ?? null;
        if ($editorId !== null && (!is_string($editorId) || preg_match('/^[\x21-\x7E]{1,255}$/D', $editorId) !== 1)) {
            throw new InvalidArgumentException('The worldspace editor_id must be printable characters without spaces.');
        }
        $name = $worldspace['name'] ?? null;
        if ($name !== null && (!is_string($name) || mb_strlen($name) > LocationRecordInput::MAX_NAME_LENGTH || !mb_check_encoding($name, 'UTF-8'))) {
            throw new InvalidArgumentException('The worldspace name must be text of at most 255 characters.');
        }
        $usesParentMap = $worldspace['uses_parent_map'] ?? false;
        if (!is_bool($usesParentMap)) {
            throw new InvalidArgumentException('The worldspace uses_parent_map must be true or false.');
        }

        return [
            'rid' => $rid->value,
            'editor_id' => $editorId,
            'name' => $name === null || trim($name) === '' ? null : trim($name),
            'parent_rid' => $parentRid === null ? null : RuntimeId::tryParse($parentRid)->value,
            'uses_parent_map' => $usesParentMap,
        ];
    }
}
