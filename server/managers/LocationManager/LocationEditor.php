<?php

/**
 * Serves the configuration UI's Locations page: one list of game and custom locations, custom location editing and game overrides.
 *
 * The list holds every game location (the catalog the DLL export writes,
 * shared by every playthrough) and the custom locations the active
 * playthrough sees: curated places nobody owns ("Custom (shared)") and its own
 * player places ("Custom (this playthrough)"). It filters by source, name,
 * hold, type tag and cleared. Custom locations are created (at a point on
 * Skyrim's map or at a roster NPC's newest position), renamed, resized,
 * described, tagged, re-parented, promoted to shared and deleted; game
 * locations get overrides (shown name, description, tags, hidden from
 * prompts) that never touch the exported row. Every change is checked
 * completely before the database is used, then runs under the place lock the
 * Utilities window uses, against the revision the page last read; custom
 * changes run only while their playthrough is the active one. IDs and
 * revisions travel as decimal text so a browser never rounds them.
 */
declare(strict_types=1);

namespace Chim\Managers\LocationManager;

use Chim\Core\Entities\System\Location;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\LocalAccess;
use Chim\Lib\SameOriginRequest;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;

final class LocationEditor
{
    // The X-Chim-Request value a page of this server sends with a change.
    public const MARKER = 'locations-edit';

    // A description of MAX_DESCRIPTION characters (up to four bytes each) and the short fields fit within this.
    public const MAX_BODY_BYTES = 8192;

    // The longest description a location may carry, in characters.
    public const MAX_DESCRIPTION = 1000;

    // The most type tags one location may carry, and the longest tag.
    public const MAX_TAGS = 12;
    public const MAX_TAG_LENGTH = 40;

    // The list's sources: everything, game locations, custom locations (both kinds), shared ones, or this playthrough's own.
    public const LIST_SOURCES = ['all', 'game', 'custom', 'shared', 'playthrough'];
    public const LIST_CLEARED = ['cleared', 'not_cleared'];
    // The older list option: game, or named (every custom location).
    public const LIST_KINDS = ['game', 'named'];
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 200;
    public const MAX_OFFSET = 1000000;

    // A point picked on the map must lie on Skyrim's map with some margin, in Tamriel units.
    public const MAP_LIMIT = 400000.0;

    // The most NPCs the "place at an NPC" picker lists.
    public const MAX_NPCS = 100;

    // The largest BIGINT, as text: IDs are compared as text so none is cast with a loss.
    private const MAX_ID = '9223372036854775807';

    private const REVISION_PATTERN = '/\A[1-9][0-9]{0,18}\z/';

    /**
     * Uses the given manager for the rules and the changes themselves.
     */
    public function __construct(private readonly LocationManager $manager)
    {
    }

    /**
     * Creates an editor with the application's LocationManager.
     */
    public static function createDefault(): self
    {
        return new self(LocationManager::createDefault());
    }

    /**
     * Returns why a request is refused before any database work, or null when it may go on.
     *
     * Reads (GET) answer anyone, like the generic /api/v1/edit routes the rest
     * of the configuration UI uses: the game catalog and place names are not
     * secret, and requiring LocalAccess for them refused every browser that
     * reaches the server by a LAN address, a hostname or a proxy. A change
     * needs LocalAccess and must also carry the marker and come from a page of
     * this server (SameOriginRequest).
     *
     * @param array<string, mixed> $server The request's $_SERVER values.
     * @return 'forbidden'|'invalid_origin'|null
     */
    public static function refusal(array $server, string $method): ?string
    {
        if ($method === 'GET') {
            return null;
        }
        if (!LocalAccess::allows($server)) {
            return 'forbidden';
        }

        return SameOriginRequest::check($server, self::MARKER) ? null : 'invalid_origin';
    }

    /**
     * Checks the list query: source, q, hold, tag, cleared, limit and offset, nothing else.
     *
     * The older kind=game|named is still read, as source game or custom.
     *
     * @param array<mixed> $query The request's $_GET values.
     * @return array{filters: array{source: string, q: ?string, hold: ?int, tag: ?string, cleared: ?string}, limit: int, offset: int}
     * @throws InvalidArgumentException When a parameter is unknown, malformed or out of range.
     */
    public static function readListQuery(array $query): array
    {
        $unknown = array_diff(array_map('strval', array_keys($query)), ['source', 'kind', 'q', 'hold', 'tag', 'cleared', 'limit', 'offset']);
        if ($unknown !== []) {
            throw new InvalidArgumentException('The location list accepts only source, q, hold, tag, cleared, limit and offset.');
        }
        foreach ($query as $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException('Every list option must be given once, as text.');
            }
        }
        $source = $query['source'] ?? null;
        if (isset($query['kind'])) {
            if ($source !== null || !in_array($query['kind'], self::LIST_KINDS, true)) {
                throw new InvalidArgumentException('kind must be game or named, and not given with source.');
            }
            $source = $query['kind'] === 'game' ? 'game' : 'custom';
        }
        $source ??= 'all';
        if (!in_array($source, self::LIST_SOURCES, true)) {
            throw new InvalidArgumentException('source must be all, game, custom, shared or playthrough.');
        }
        $q = $query['q'] ?? '';
        if (!mb_check_encoding($q, 'UTF-8')) {
            throw new InvalidArgumentException('q must be text.');
        }
        $q = trim((string) preg_replace('/\s+/u', ' ', $q));
        if (mb_strlen($q) > LocationPlaceInput::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException('q must have at most ' . LocationPlaceInput::MAX_NAME_LENGTH . ' characters.');
        }
        $cleared = ($query['cleared'] ?? '') === '' ? null : $query['cleared'];
        if ($cleared !== null && !in_array($cleared, self::LIST_CLEARED, true)) {
            throw new InvalidArgumentException('cleared must be cleared or not_cleared.');
        }

        return [
            'filters' => [
                'source' => $source,
                'q' => $q === '' ? null : $q,
                'hold' => ($query['hold'] ?? '') === '' ? null : self::readId($query['hold']),
                'tag' => ($query['tag'] ?? '') === '' ? null : self::tag($query['tag']),
                'cleared' => $cleared,
            ],
            'limit' => self::boundedNumber($query['limit'] ?? null, 'limit', 1, self::MAX_LIMIT, self::DEFAULT_LIMIT),
            'offset' => self::boundedNumber($query['offset'] ?? null, 'offset', 0, self::MAX_OFFSET, 0),
        ];
    }

    /**
     * Checks a location ID from the path: decimal text from 1 to the largest BIGINT, without sign, spaces or leading zeros.
     *
     * The range is checked on the text, so a huge ID is refused instead of being cast to another one.
     *
     * @throws InvalidArgumentException When the text is not such an ID.
     */
    public static function readId(string $segment): int
    {
        $valid = preg_match('/\A[1-9][0-9]{0,18}\z/', $segment) === 1
            && (strlen($segment) < strlen(self::MAX_ID) || strcmp($segment, self::MAX_ID) <= 0);
        if (!$valid) {
            throw new InvalidArgumentException('The location ID must be a positive whole number in decimal text.');
        }

        return (int) $segment;
    }

    /**
     * Checks a change body for one location: the playthrough, the revision read, and the fields to change.
     *
     * For a custom location: any of name, radius, description, tags,
     * parent_location_id and kind ("curated" promotes a player place to
     * shared); playthrough_id must be the active playthrough. For a game
     * location's overrides: exactly name (null for the game's own),
     * description, tags (null for the game's own) and hidden; playthrough_id
     * may be null. Which shape applies is decided once the location is read.
     * The body of the earlier editor (name and radius) is still a valid
     * custom change.
     *
     * @return array{playthrough_id: ?string, expected_revision: string, fields: array<string, mixed>}
     * @throws InvalidArgumentException When the body or a field is not usable.
     */
    public static function readPatch(string|false $body): array
    {
        $values = self::readBody($body, 3);
        $allowed = ['playthrough_id', 'expected_revision', 'name', 'radius', 'description', 'tags', 'parent_location_id', 'kind', 'hidden'];
        $keys = array_map('strval', array_keys($values));
        if (array_diff($keys, $allowed) !== [] || !in_array('playthrough_id', $keys, true) || !in_array('expected_revision', $keys, true)) {
            throw new InvalidArgumentException('The request body must have playthrough_id and expected_revision, and only: ' . implode(', ', $allowed) . '.');
        }
        $fields = [];
        if (array_key_exists('name', $values)) {
            $fields['name'] = $values['name'] === null ? null : LocationPlaceInput::name($values['name']);
        }
        if (array_key_exists('radius', $values)) {
            $fields['radius'] = LocationPlaceInput::radius($values['radius']);
        }
        if (array_key_exists('description', $values)) {
            $fields['description'] = self::description($values['description']);
        }
        if (array_key_exists('tags', $values)) {
            $fields['tags'] = $values['tags'] === null ? null : self::tags($values['tags']);
        }
        if (array_key_exists('parent_location_id', $values)) {
            $fields['parent_location_id'] = self::optionalId($values['parent_location_id'], 'parent_location_id');
        }
        if (array_key_exists('kind', $values)) {
            if ($values['kind'] !== Location::KIND_CURATED) {
                throw new InvalidArgumentException('kind can only be changed to curated (shared by every playthrough).');
            }
            $fields['kind'] = Location::KIND_CURATED;
        }
        if (array_key_exists('hidden', $values)) {
            if (!is_bool($values['hidden'])) {
                throw new InvalidArgumentException('hidden must be true or false.');
            }
            $fields['hidden'] = $values['hidden'];
        }

        return [
            'playthrough_id' => self::playthrough($values['playthrough_id'], true),
            'expected_revision' => self::revision($values['expected_revision']),
            'fields' => $fields,
        ];
    }

    /**
     * Checks a create body: playthrough_id, kind, name, radius and position, with optional description, tags and parent_location_id.
     *
     * position is {"source": "map", "x", "y"} (a point on Skyrim's map, in
     * Tamriel units) or {"source": "npc", "character_id"} (that NPC's newest
     * tracked position).
     *
     * @return array{playthrough_id: string, values: array<string, mixed>}
     * @throws InvalidArgumentException When the body or a field is not usable.
     */
    public static function readCreate(string|false $body): array
    {
        $values = self::readBody($body, 3);
        $required = ['playthrough_id', 'kind', 'name', 'radius', 'position'];
        $keys = array_map('strval', array_keys($values));
        if (array_diff($keys, [...$required, 'description', 'tags', 'parent_location_id']) !== [] || array_diff($required, $keys) !== []) {
            throw new InvalidArgumentException('The request body must have ' . implode(', ', $required) . ', and may have description, tags and parent_location_id.');
        }
        if (!in_array($values['kind'], LocationPlaceInput::KINDS, true)) {
            throw new InvalidArgumentException('kind must be player or curated.');
        }

        return [
            'playthrough_id' => (string) self::playthrough($values['playthrough_id'], false),
            'values' => [
                'kind' => $values['kind'],
                'name' => LocationPlaceInput::name($values['name']),
                'radius' => LocationPlaceInput::radius($values['radius']),
                'description' => self::description($values['description'] ?? null),
                'tags' => self::tags($values['tags'] ?? []),
                'parent_location_id' => self::optionalId($values['parent_location_id'] ?? null, 'parent_location_id'),
                'position' => self::position($values['position']),
            ],
        ];
    }

    /**
     * Checks a delete body: exactly playthrough_id and expected_revision.
     *
     * @return array{playthrough_id: string, expected_revision: string}
     * @throws InvalidArgumentException When the body is not usable.
     */
    public static function readDelete(string|false $body): array
    {
        $values = self::readBody($body, 2);
        $keys = array_map('strval', array_keys($values));
        sort($keys);
        if ($keys !== ['expected_revision', 'playthrough_id']) {
            throw new InvalidArgumentException('The request body must have exactly: expected_revision, playthrough_id.');
        }

        return [
            'playthrough_id' => (string) self::playthrough($values['playthrough_id'], false),
            'expected_revision' => self::revision($values['expected_revision']),
        ];
    }

    /**
     * Checks a description: null, or text of at most MAX_DESCRIPTION characters; line breaks are kept, other control characters refused.
     *
     * Runs of spaces and tabs become one space, more than one empty line
     * becomes one, and the ends are trimmed; empty text means no description.
     *
     * @throws InvalidArgumentException When it is not such text.
     */
    public static function description(mixed $description): ?string
    {
        if ($description === null) {
            return null;
        }
        if (!is_string($description) || !mb_check_encoding($description, 'UTF-8')) {
            throw new InvalidArgumentException('The description must be text.');
        }
        $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $description);
        if (preg_match('/[\p{Cf}\p{Zl}\p{Zp}]|(?!\n)\p{Cc}/u', $text) === 1) {
            throw new InvalidArgumentException('The description must not contain control characters other than line breaks.');
        }
        $text = trim((string) preg_replace(['/ +/u', '/ *\n */u', '/\n{3,}/u'], [' ', "\n", "\n\n"], $text));
        if (mb_strlen($text) > self::MAX_DESCRIPTION) {
            throw new InvalidArgumentException('The description must have at most ' . self::MAX_DESCRIPTION . ' characters.');
        }

        return $text === '' ? null : $text;
    }

    /**
     * Checks a list of type tags: at most MAX_TAGS, each a short word or phrase; repeats (ignoring case) are dropped.
     *
     * Whether each tag is one the server knows is checked under the lock (LocationManager::allowedTags()).
     *
     * @return list<string>
     * @throws InvalidArgumentException When it is not such a list.
     */
    public static function tags(mixed $tags): array
    {
        if (!is_array($tags) || !array_is_list($tags) || count($tags) > self::MAX_TAGS) {
            throw new InvalidArgumentException('tags must be a list of at most ' . self::MAX_TAGS . ' tags.');
        }
        $clean = [];
        $seen = [];
        foreach ($tags as $tag) {
            $tag = self::tag($tag);
            $key = mb_strtolower($tag);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $clean[] = $tag;
            }
        }

        return $clean;
    }

    /**
     * Checks one type tag: a letter or digit first, then letters, digits, spaces, apostrophes or hyphens, up to MAX_TAG_LENGTH characters.
     *
     * @throws InvalidArgumentException When it is not such a tag.
     */
    public static function tag(mixed $tag): string
    {
        $pattern = '/\A[\p{L}\p{N}][\p{L}\p{N} \'\-]{0,' . (self::MAX_TAG_LENGTH - 1) . '}\z/u';
        if (!is_string($tag) || preg_match($pattern, $tag) !== 1) {
            throw new InvalidArgumentException('A tag must be a short word or phrase of letters, digits, spaces, apostrophes or hyphens.');
        }

        return trim($tag);
    }

    /**
     * Returns one page of the list with the active playthrough it was read for, the filter choices and the sync state.
     *
     * The active playthrough, the total, the page and the choices come from
     * one read-only snapshot (Location::editorSnapshot()), so they agree.
     *
     * @param array{source: string, q: ?string, hold: ?int, tag: ?string, cleared: ?string} $filters
     * @return array<string, mixed>
     */
    public function page(array $filters, int $limit, int $offset): array
    {
        return Location::editorSnapshot(function () use ($filters, $limit, $offset): array {
            $playthroughId = Playthrough::findActiveId();
            // Without a playthrough there are no player places to list.
            $page = $filters['source'] === 'playthrough' && $playthroughId === null
                ? ['total' => 0, 'items' => []]
                : Location::editorList($filters, $playthroughId, $limit, $offset);

            return ['playthrough_id' => $playthroughId] + $page + [
                'holds' => Location::editorHolds(),
                'tags' => Location::editorTags($playthroughId),
                'custom_tags' => LocationTags::CUSTOM_TAGS,
                'sync' => $this->manager->syncStatus(),
                'limits' => ['player' => LocationManager::MAX_PLAYER_PLACES, 'curated' => LocationManager::MAX_CURATED_PLACES],
            ];
        });
    }

    /**
     * Returns one location the active playthrough sees, with that playthrough, or null when it does not see it.
     *
     * @return array{playthrough_id: ?string, item: array<string, mixed>}|null
     */
    public function read(int $locationId): ?array
    {
        return Location::editorSnapshot(static function () use ($locationId): ?array {
            $playthroughId = Playthrough::findActiveId();
            $item = Location::findEditorItem($locationId, $playthroughId);

            return $item === null ? null : ['playthrough_id' => $playthroughId, 'item' => $item];
        });
    }

    /**
     * Returns the NPCs whose newest tracked position can centre a new custom location, for the active playthrough.
     *
     * @return array{playthrough_id: ?string, npcs: list<array{character_id: string, name: string}>}
     */
    public function npcs(): array
    {
        return Location::editorSnapshot(static function (): array {
            $playthroughId = Playthrough::findActiveId();
            $npcs = $playthroughId === null ? [] : Location::npcsWithPosition($playthroughId, self::MAX_NPCS);

            return ['playthrough_id' => $playthroughId, 'npcs' => $npcs];
        });
    }

    /**
     * Creates a custom location and answers like read(), with status 201.
     *
     * 409 inactive_playthrough, place_limit, name_taken, no_map_position (no
     * map known for the point, or the NPC has no tracked position),
     * unknown_parent or unknown_tag; nothing changed then.
     *
     * @param array{playthrough_id: string, values: array<string, mixed>} $request From readCreate().
     * @return array{status: int, body: array<string, mixed>}
     */
    public function create(array $request, DateTimeImmutable $now): array
    {
        $playthroughId = $request['playthrough_id'];
        $outcome = Playthrough::withActivePlaythrough(
            $playthroughId,
            fn (): array => $this->manager->createCustom($playthroughId, $request['values'], $now)
        );
        if ($outcome['outcome'] !== Playthrough::ACCEPTED) {
            return ['status' => 409, 'body' => ['error' => 'inactive_playthrough']];
        }

        return $this->answer($outcome['result'], $playthroughId, 201);
    }

    /**
     * Applies a checked change to one location and returns the HTTP status with the answer.
     *
     * A custom location takes the custom fields and needs the active
     * playthrough; a game location takes its four override fields, with or
     * without one. 200 answers like read(). 404 unknown_location covers an
     * unknown ID and a place of another playthrough alike. 409 is
     * inactive_playthrough, stale_revision, name_taken, place_limit,
     * unknown_parent, unknown_tag or invalid_kind; 400 a body whose fields do
     * not fit the location. Nothing changes on a refusal.
     *
     * @param array{playthrough_id: ?string, expected_revision: string, fields: array<string, mixed>} $change From readPatch().
     * @return array{status: int, body: array<string, mixed>}
     */
    public function update(int $locationId, array $change, DateTimeImmutable $now): array
    {
        $playthroughId = $change['playthrough_id'];
        $fields = $change['fields'];
        $kind = Location::findRow($locationId)['kind'] ?? null;
        if ($kind === Location::KIND_GAME) {
            $keys = array_keys($fields);
            sort($keys);
            if ($keys !== ['description', 'hidden', 'name', 'tags']) {
                return ['status' => 400, 'body' => ['error' => 'A game location takes exactly name, description, tags and hidden.']];
            }
            $result = $this->manager->editOverride($locationId, ['expected_revision' => $change['expected_revision']] + $fields, $now);

            return $this->answer($result, Playthrough::findActiveId(), 200);
        }
        if (array_key_exists('hidden', $fields) || (array_key_exists('name', $fields) && $fields['name'] === null)
            || (array_key_exists('tags', $fields) && $fields['tags'] === null)) {
            return ['status' => 400, 'body' => ['error' => 'A custom location needs a name and a tag list, and cannot be hidden.']];
        }
        if ($playthroughId === null) {
            return ['status' => 409, 'body' => ['error' => 'inactive_playthrough']];
        }
        $outcome = Playthrough::withActivePlaythrough(
            $playthroughId,
            fn (): array => $this->manager->editCustom($locationId, $playthroughId, ['expected_revision' => $change['expected_revision']] + $fields, $now)
        );
        if ($outcome['outcome'] !== Playthrough::ACCEPTED) {
            return ['status' => 409, 'body' => ['error' => 'inactive_playthrough']];
        }

        return $this->answer($outcome['result'], $playthroughId, 200);
    }

    /**
     * Deletes a custom location; 200 {"deleted": "<id>"}, or 404/409 as update() says.
     *
     * @param array{playthrough_id: string, expected_revision: string} $request From readDelete().
     * @return array{status: int, body: array<string, mixed>}
     */
    public function delete(int $locationId, array $request): array
    {
        $playthroughId = $request['playthrough_id'];
        $outcome = Playthrough::withActivePlaythrough(
            $playthroughId,
            fn (): array => $this->manager->deleteCustom($locationId, $playthroughId, $request['expected_revision'])
        );
        if ($outcome['outcome'] !== Playthrough::ACCEPTED) {
            return ['status' => 409, 'body' => ['error' => 'inactive_playthrough']];
        }
        $result = $outcome['result'];
        if (isset($result['error'])) {
            return ['status' => $result['error'] === 'unknown_location' ? 404 : 409, 'body' => ['error' => $result['error']]];
        }

        return ['status' => 200, 'body' => ['deleted' => (string) $locationId]];
    }

    /**
     * Turns a manager result into the HTTP answer: the location as read() shows it, or the refusal.
     *
     * @param array<string, mixed> $result
     * @return array{status: int, body: array<string, mixed>}
     */
    private function answer(array $result, ?string $playthroughId, int $status): array
    {
        if (isset($result['error'])) {
            return ['status' => $result['error'] === 'unknown_location' ? 404 : 409, 'body' => ['error' => $result['error']]];
        }
        $item = Location::findEditorItem((int) $result['location_id'], $playthroughId);
        if ($item === null) {
            return ['status' => 404, 'body' => ['error' => 'unknown_location']];
        }

        return ['status' => $status, 'body' => ['playthrough_id' => $playthroughId, 'item' => $item]];
    }

    /**
     * Decodes a bounded JSON object body of at most the given depth.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException When it is not such an object.
     */
    private static function readBody(string|false $body, int $depth): array
    {
        if ($body === false || $body === '' || strlen($body) > self::MAX_BODY_BYTES || !str_starts_with(ltrim($body), '{')) {
            throw new InvalidArgumentException('The request body must be a JSON object of at most ' . self::MAX_BODY_BYTES . ' bytes.');
        }
        try {
            $values = json_decode($body, true, $depth, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The request body must be one JSON object of the documented shape.');
        }
        if (!is_array($values) || ($values !== [] && array_is_list($values))) {
            throw new InvalidArgumentException('The request body must be one JSON object of the documented shape.');
        }

        return $values;
    }

    /**
     * Checks a playthrough ID: a lowercase UUID, or null when that is allowed.
     *
     * @throws InvalidArgumentException When it is neither.
     */
    private static function playthrough(mixed $value, bool $nullable): ?string
    {
        if ($value === null && $nullable) {
            return null;
        }
        if (!is_string($value) || preg_match(LocationPlaceInput::UUID_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException('The playthrough_id must be a lowercase UUID.');
        }

        return $value;
    }

    /**
     * Checks a revision: the decimal text the location was read with.
     *
     * @throws InvalidArgumentException When it is not such text.
     */
    private static function revision(mixed $value): string
    {
        if (!is_string($value) || preg_match(self::REVISION_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException('The expected_revision must be the revision text the location was read with.');
        }

        return $value;
    }

    /**
     * Checks an optional location ID given as decimal text, or null.
     *
     * @throws InvalidArgumentException When it is neither.
     */
    private static function optionalId(mixed $value, string $field): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException("{$field} must be a location ID as decimal text, or null.");
        }

        return self::readId($value);
    }

    /**
     * Checks where a new custom location is centred: a point on Skyrim's map or a roster NPC.
     *
     * @return array{source: 'map', x: float, y: float}|array{source: 'npc', character_id: int}
     * @throws InvalidArgumentException When it is neither.
     */
    private static function position(mixed $position): array
    {
        $refusal = 'position must be {"source": "map", "x", "y"} or {"source": "npc", "character_id"}.';
        if (!is_array($position) || !is_string($position['source'] ?? null)) {
            throw new InvalidArgumentException($refusal);
        }
        $keys = array_map('strval', array_keys($position));
        sort($keys);
        if ($position['source'] === 'map' && $keys === ['source', 'x', 'y']) {
            foreach (['x', 'y'] as $axis) {
                $value = $position[$axis];
                if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || abs((float) $value) > self::MAP_LIMIT) {
                    throw new InvalidArgumentException("position.x and position.y must be numbers on Skyrim's map.");
                }
            }

            return ['source' => 'map', 'x' => (float) $position['x'], 'y' => (float) $position['y']];
        }
        if ($position['source'] === 'npc' && $keys === ['character_id', 'source'] && is_string($position['character_id'])) {
            return ['source' => 'npc', 'character_id' => self::readId($position['character_id'])];
        }

        throw new InvalidArgumentException($refusal);
    }

    /**
     * Reads an optional whole number from the query as plain decimal text within a range, or returns the default.
     *
     * @throws InvalidArgumentException When the value is not such text or is out of range.
     */
    private static function boundedNumber(mixed $value, string $field, int $min, int $max, int $default): int
    {
        if ($value === null) {
            return $default;
        }
        // At most seven digits: the largest bound is 1000000, so the cast below cannot overflow.
        if (!is_string($value) || preg_match('/\A(0|[1-9][0-9]{0,6})\z/', $value) !== 1 || (int) $value < $min || (int) $value > $max) {
            throw new InvalidArgumentException("{$field} must be a whole number from {$min} to {$max}.");
        }

        return (int) $value;
    }
}
