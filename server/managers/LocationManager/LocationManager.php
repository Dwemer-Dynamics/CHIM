<?php

/**
 * Keeps the location catalog: stores the records the DLL exports, links the hierarchy and works out global positions.
 *
 * A record is a BGSLocation as the game sees it. The LocationManager decodes
 * every runtime ID against the active load order, stores the location by
 * plugin and local FormID (so a load-order change finds the same row), keeps
 * its markers as sent, and then recomputes parent links, holds and positions
 * over the whole catalog: a parent may arrive after its child, and a position
 * may come from an ancestor. Nothing is ever resolved by name.
 *
 * It also keeps the places a player names in the game (curated rows every
 * playthrough sees, player rows only their own playthrough sees) and says
 * where an outdoor position is: at such a place, or near the closest location.
 */
declare(strict_types=1);

namespace Chim\Managers\LocationManager;

use Chim\Core\Entities\System\BglNavRoute;
use Chim\Core\Entities\System\Location;
use Chim\Managers\ReferenceResolver\PluginFormId;
use Chim\Managers\ReferenceResolver\ReferenceResolution;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;

final class LocationManager
{
    // The most records one call may carry; the DLL sends larger exports in batches.
    public const MAX_RECORDS = 200;
    // Locations one locations.visited request may name: every game location of a large load order.
    public const MAX_VISITED = 20000;

    // The most places one playthrough may name, and the most places shared by every playthrough.
    public const MAX_PLAYER_PLACES = 100;
    public const MAX_CURATED_PLACES = 500;

    // Skyrim's map worldspace (Tamriel), whose coordinates the configuration page's map uses.
    private const SKYRIM_PLUGIN = 'skyrim.esm';
    private const SKYRIM_WORLDSPACE = '0000003C';

    // How far from the nearest game location a new place still hangs from it rather than from its hold (location.around_radius default).
    private const AROUND_RADIUS = 12288.0;

    /**
     * Uses the given resolver to decode runtime IDs.
     */
    public function __construct(private readonly RuntimeReferenceResolver $resolver)
    {
    }

    /**
     * Creates a manager with the application's reference resolver.
     */
    public static function createDefault(): self
    {
        return new self(RuntimeReferenceResolver::createDefault());
    }

    /**
     * Stores location records and returns what happened to each.
     *
     * A record that is invalid, or whose location cannot be decoded with the
     * active manifest, is refused with a reason and the others are still
     * stored. Valid records are written in one transaction, followed by the
     * recomputation of the hierarchy and positions.
     *
     * @param mixed $records The list from the request body.
     * @param string|null $playthroughId The active playthrough; cleared flags are stored only when it is known.
     * @return array{inserted: int, updated: int, unchanged: int, refused: list<array{rid: ?string, reason: string, error?: string}>,
     *     skipped_markers: int, recomputed: int}
     * @throws InvalidArgumentException When the records are not a list or exceed MAX_RECORDS.
     */
    public function upsertRecords(mixed $records, ?string $playthroughId, DateTimeImmutable $now): array
    {
        if (!is_array($records) || !array_is_list($records) || count($records) > self::MAX_RECORDS) {
            throw new InvalidArgumentException('locations must be a list of at most ' . self::MAX_RECORDS . ' records.');
        }

        $summary = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'refused' => [], 'skipped_markers' => 0, 'recomputed' => 0];
        $accepted = [];
        foreach ($records as $record) {
            try {
                $input = LocationRecordInput::fromArray($record);
            } catch (InvalidArgumentException $exception) {
                $rid = is_array($record) ? RuntimeId::tryParse($record['rid'] ?? null)?->value : null;
                $summary['refused'][] = ['rid' => $rid, 'reason' => 'invalid_record', 'error' => $exception->getMessage()];
                continue;
            }
            $formId = $this->resolver->decode($input->rid);
            if ($formId === null) {
                $summary['refused'][] = ['rid' => $input->rid, 'reason' => $this->decodeFailure($input->rid)];
                continue;
            }
            $accepted[] = [$input, $formId];
        }

        Location::transactional(function () use ($accepted, $playthroughId, $now, &$summary): void {
            foreach ($accepted as [$input, $formId]) {
                $outcome = $this->store($input, $formId, $playthroughId, $now, $summary['skipped_markers']);
                $summary[$outcome]++;
            }
            if ($accepted !== []) {
                $summary['recomputed'] = $this->recompute();
            }
        });

        return $summary;
    }

    /**
     * Recomputes map worldspaces, parent links, holds and positions over the whole catalog.
     *
     * Only rows whose computed values change are written. Returns how many locations changed. When a stored worldspace
     * moves to another map, the cached Background Life routes are dropped: the route finder places navmesh frames by these maps.
     */
    public function recompute(): int
    {
        $worldspaces = Location::allWorldspaces();
        $maps = LocationPositionResolver::mapWorldspaces($worldspaces);
        $mapsChanged = false;
        foreach ($worldspaces as $worldspace) {
            $map = $maps[$worldspace['worldspace_id']] ?? null;
            if ($map !== $worldspace['map_worldspace_id']) {
                Location::updateMapWorldspace($worldspace['worldspace_id'], $map);
                $mapsChanged = $mapsChanged || $worldspace['map_worldspace_id'] !== null;
            }
        }
        if ($mapsChanged) {
            BglNavRoute::forgetAll();
        }

        $changes = LocationPositionResolver::compute(Location::allLocations(), Location::allMarkersByLocation(), $maps);
        foreach ($changes as $locationId => $computed) {
            Location::updateComputed(
                $locationId,
                $computed['parent_location_id'],
                $computed['hold_location_id'],
                $computed['map_worldspace_id'],
                $computed['map_x'],
                $computed['map_y'],
                $computed['position_source']
            );
        }

        return count($changes);
    }

    /**
     * Resolves the runtime ID of a BGSLocation to its stable location ID.
     */
    public function resolveRid(mixed $rid, ?string $requestId = null): ReferenceResolution
    {
        return $this->resolver->resolve(LocationReferenceResolver::REFERENCE_TYPE, $rid, $requestId);
    }

    /**
     * Describes one location for the prompt and the UI: its name, parents up to the hold, hold and position.
     *
     * @return array{location_id: int, kind: string, name: string, tags: list<string>, parents: list<array{location_id: int, name: string}>,
     *     hold: ?array{location_id: int, name: string}, position: ?array{map_worldspace_id: int, x: float, y: float, source: string},
     *     cleared: ?bool}|null Null when the location does not exist.
     */
    public function describe(int $locationId, ?string $playthroughId = null): ?array
    {
        $location = Location::findRow($locationId);
        if ($location === null) {
            return null;
        }

        $parents = [];
        $seen = [$locationId => true];
        $current = $location['parent_location_id'];
        while ($current !== null && !isset($seen[$current]) && count($parents) < LocationPositionResolver::MAX_DEPTH) {
            $seen[$current] = true;
            $parent = Location::findRow($current);
            if ($parent === null) {
                break;
            }
            $parents[] = ['location_id' => $parent['location_id'], 'name' => $parent['name']];
            $current = $parent['parent_location_id'];
        }

        $hold = null;
        if ($location['hold_location_id'] !== null) {
            $holdRow = $location['hold_location_id'] === $locationId ? $location : Location::findRow($location['hold_location_id']);
            // A hold hidden from prompts on the Locations page is not named.
            $hold = $holdRow === null || $holdRow['hidden'] ? null : ['location_id' => $holdRow['location_id'], 'name' => $holdRow['name']];
        }

        $position = $location['map_worldspace_id'] === null || $location['map_x'] === null || $location['map_y'] === null ? null : [
            'map_worldspace_id' => $location['map_worldspace_id'],
            'x' => $location['map_x'],
            'y' => $location['map_y'],
            'source' => $location['position_source'],
        ];

        return [
            'location_id' => $locationId,
            'kind' => $location['kind'],
            'name' => $location['name'],
            'tags' => $location['tags'],
            'parents' => $parents,
            'hold' => $hold,
            'position' => $position,
            'cleared' => $playthroughId === null ? null : Location::findCleared($playthroughId, $locationId),
        ];
    }

    /**
     * Applies a named-place request: names the spot the player stands on, renames or removes a place, or only looks.
     *
     * A place is a curated row (every playthrough sees it) or a player row
     * (only its playthrough does), centred on the player's position with a
     * radius. Whatever the action, the answer says which named place holds
     * the position afterwards. A refusal changes nothing.
     *
     * @return array{status: int, body: array<string, mixed>} The HTTP status and the answer for the game.
     */
    public function applyPlace(LocationPlaceInput $input, DateTimeImmutable $now): array
    {
        return Location::transactional(function () use ($input, $now): array {
            // Changes wait for each other, so the count and name checks below see every committed place.
            if ($input->action !== LocationPlaceInput::ACTION_LOOK) {
                Location::lockPlaces();
            }
            $refusal = match ($input->action) {
                LocationPlaceInput::ACTION_CREATE => $this->createPlace($input, $now),
                LocationPlaceInput::ACTION_RENAME => $this->renamePlace($input, $now),
                LocationPlaceInput::ACTION_REMOVE => $this->removePlace($input),
                LocationPlaceInput::ACTION_UPDATE => $this->updatePlaceFromGame($input, $now),
                default => null,
            };
            if ($refusal !== null) {
                return ['status' => $refusal === 'unknown_place' ? 404 : 409, 'body' => ['error' => $refusal]];
            }

            $here = $this->placeAt($input->worldspace['rid'], $input->x, $input->y, $input->playthroughId);
            $outcome = match ($input->action) {
                LocationPlaceInput::ACTION_CREATE => 'created',
                LocationPlaceInput::ACTION_RENAME => 'renamed',
                LocationPlaceInput::ACTION_REMOVE => 'removed',
                LocationPlaceInput::ACTION_UPDATE => 'updated',
                default => $here === null ? 'none' : 'found',
            };
            $playerPlaces = array_filter(
                Location::visiblePlaces($input->playthroughId),
                static fn (array $place): bool => $place['kind'] === Location::KIND_PLAYER
            );

            return ['status' => 200, 'body' => [
                'type' => 'locations.place.result',
                'outcome' => $outcome,
                'here' => $here,
                // How many places of its own the playthrough has, and how many it may have.
                'count' => count($playerPlaces),
                'limit' => self::MAX_PLAYER_PLACES,
            ]];
        });
    }

    /**
     * Returns the named place whose radius holds a position, as a playthrough sees it, or null.
     *
     * @return array{location_id: int, name: string, kind: string, radius: float}|null
     */
    public function placeAt(string $worldspaceRid, float $x, float $y, ?string $playthroughId): ?array
    {
        $mapWorldspaceId = $this->knownMapWorldspace($worldspaceRid);
        if ($mapWorldspaceId === null) {
            return null;
        }
        $place = VicinityFinder::placeAt(Location::positionedInMap($mapWorldspaceId, $playthroughId), $x, $y);
        if ($place === null) {
            return null;
        }
        $item = Location::findEditorItem($place['row']['location_id'], $playthroughId);
        $tags = $item['tags'] ?? [];

        return [
            'location_id' => $place['row']['location_id'],
            'name' => $place['row']['name'],
            'kind' => $place['row']['kind'],
            'radius' => $place['row']['radius'],
            // What the Utilities window shows of the place: its types, description, parent and hold, and whether
            // Background Life can send NPCs there (typed City, Town or Home and hanging from a game location).
            'tags' => $tags,
            'description' => $item['description'] ?? null,
            'parent' => $item['parent']['name'] ?? null,
            'hold' => $item['hold']['name'] ?? null,
            'bgl_place' => array_intersect(LocationTags::BGL_PLACE_TAGS, $tags) !== [] && ($item['parent']['kind'] ?? null) === Location::KIND_GAME,
        ];
    }

    /**
     * Says where an outdoor position is in words a scene can use: at a named place, near or around a location, or in the wilds of a hold.
     *
     * The game reports a location for most outdoor spots: in open country it
     * is usually the hold itself. A hold says nothing about which place is
     * close, so a reported location that is a hold (in the catalog, its own
     * hold) counts as no location, and the nearest location is named. A
     * reported location the catalog does not know yet still counts as one.
     *
     * @param array{worldspace_rid: string, x: float, y: float} $position The position as LocationObservation checked it.
     * @param bool $gameNamesLocation Whether the game reported a location for the position.
     * @param int|null $gameLocationId That location in the catalog, when it is known.
     * @return array{location_id: int, name: string, kind: string, relation: string, distance: float, hold: ?string}|null
     */
    public function vicinity(
        array $position,
        ?string $playthroughId,
        float $nearRadius,
        float $aroundRadius,
        bool $gameNamesLocation,
        ?int $gameLocationId = null
    ): ?array {
        $mapWorldspaceId = $this->knownMapWorldspace($position['worldspace_rid']);
        if ($mapWorldspaceId === null) {
            return null;
        }
        $inGameLocation = $gameNamesLocation;
        if ($gameNamesLocation && $gameLocationId !== null) {
            $reported = Location::findRow($gameLocationId);
            $inGameLocation = $reported === null || $reported['hold_location_id'] !== $gameLocationId;
        }

        return VicinityFinder::find(
            Location::positionedInMap($mapWorldspaceId, $playthroughId),
            $position['x'],
            $position['y'],
            $nearRadius,
            $aroundRadius,
            $inGameLocation
        );
    }

    /**
     * Stores a new place at the request's position; returns why it was refused, or null when it was stored.
     *
     * The caller holds the place lock. The count is checked against the
     * places of the same kind the playthrough sees, and the name against the
     * places that could be seen together with the new one (namesInUse()). The
     * parent is the game location the player is in, when the catalog knows
     * it, and the hold is the parent's. Nothing else in the catalog changes.
     */
    private function createPlace(LocationPlaceInput $input, DateTimeImmutable $now): ?string
    {
        $places = Location::visiblePlaces($input->playthroughId);
        $sameKind = array_filter($places, static fn (array $place): bool => $place['kind'] === $input->kind);
        $limit = $input->kind === Location::KIND_PLAYER ? self::MAX_PLAYER_PLACES : self::MAX_CURATED_PLACES;
        if (count($sameKind) >= $limit) {
            return 'place_limit';
        }
        if (self::nameTaken($this->namesInUse((string) $input->kind, $places), (string) $input->name, null)) {
            return 'name_taken';
        }

        $worldspaceId = $this->worldspaceOfPlace($input->worldspace, $now);
        $mapWorldspaceId = $worldspaceId === null
            ? null
            : (LocationPositionResolver::mapWorldspaces(Location::allWorldspaces())[$worldspaceId] ?? null);
        if ($mapWorldspaceId === null) {
            return 'no_map_position';
        }
        $parent = $input->locationRid === null ? null : $this->resolver->decode($input->locationRid);
        $parentId = $parent === null ? null : (Location::findGameLocationIds($parent->plugin, $parent->baseId)[0] ?? null);
        // Out in the wilds the game names no location (or only the hold): the nearest game location, or its hold,
        // becomes the parent, as for a place created on the Locations page.
        if ($parentId === null || Location::findHoldIds([$parentId])[$parentId] === $parentId) {
            $parentId = $this->nearestParent($mapWorldspaceId, $input->x, $input->y, $input->playthroughId) ?? $parentId;
        }
        $parentRow = $parentId === null ? null : Location::findRow($parentId);
        $tags = $input->tags === null ? [] : $this->canonicalTags($input->tags);
        if ($tags === null) {
            return 'unknown_tag';
        }

        $locationId = Location::insertPlace([
            'kind' => $input->kind,
            'name' => $input->name,
            'radius' => $input->radius,
            'parent_location_id' => $parentId,
            // The same hold the next full recomputation gives it: the parent's, since a place has no hold keyword.
            'hold_location_id' => $parentRow['hold_location_id'] ?? null,
            'map_worldspace_id' => $mapWorldspaceId,
            'map_x' => $input->x,
            'map_y' => $input->y,
            'source' => Location::SOURCE_UTILITIES,
            'playthrough_id' => $input->kind === Location::KIND_PLAYER ? $input->playthroughId : null,
        ], $now);
        if ($tags !== []) {
            Location::updateCustomLocation($locationId, $input->playthroughId, ['tags' => $tags], $now);
        }
        if ($input->setsDescription && $input->description !== null) {
            Location::saveOverride($locationId, ['name' => null, 'description' => $input->description, 'tags' => null, 'hidden' => false], $now);
        }

        return null;
    }

    /**
     * Changes the name, size, types or description of a place the playthrough sees, from the game; returns why it was refused, or null.
     *
     * The same rules as a rename (name) and the Locations page (types) apply.
     * The caller holds the place lock.
     */
    private function updatePlaceFromGame(LocationPlaceInput $input, DateTimeImmutable $now): ?string
    {
        $places = Location::visiblePlaces($input->playthroughId);
        $place = array_values(array_filter($places, static fn (array $row): bool => $row['location_id'] === $input->locationId))[0] ?? null;
        if ($place === null) {
            return 'unknown_place';
        }
        $columns = [];
        if ($input->name !== null && $input->name !== $place['name']) {
            if (self::nameTaken($this->namesInUse($place['kind'], $places), $input->name, $input->locationId)) {
                return 'name_taken';
            }
            $columns['name'] = $input->name;
        }
        if ($input->radius !== null && $input->radius !== (float) $place['radius']) {
            $columns['radius'] = $input->radius;
        }
        if ($input->tags !== null) {
            $tags = $this->canonicalTags($input->tags);
            if ($tags === null) {
                return 'unknown_tag';
            }
            $columns['tags'] = $tags;
        }
        // The row's updated_at is the page's revision, so it moves on even when only the description changes.
        Location::updateCustomLocation((int) $input->locationId, $input->playthroughId, $columns, $now);
        if ($input->setsDescription) {
            Location::saveOverride((int) $input->locationId, ['name' => null, 'description' => $input->description, 'tags' => null, 'hidden' => false], $now);
        }

        return null;
    }

    /**
     * Returns the worldspace a new place stands in, inserting it when the catalog does not have it yet, or null when its rid cannot be decoded.
     *
     * A stored worldspace is used as it is: only the location export updates
     * what the game reports about it. The insert lets a place be named before
     * any export ran.
     *
     * @param array{rid: string, editor_id: ?string, name: ?string, parent_rid: ?string, uses_parent_map: bool} $worldspace
     */
    private function worldspaceOfPlace(array $worldspace, DateTimeImmutable $now): ?int
    {
        $formId = $this->resolver->decode($worldspace['rid']);
        if ($formId === null) {
            return null;
        }
        $parent = $worldspace['parent_rid'] === null ? null : $this->resolver->decode($worldspace['parent_rid']);

        return Location::insertWorldspaceIfMissing(
            $formId->plugin,
            $formId->baseId,
            $worldspace['editor_id'],
            $worldspace['name'],
            $parent?->plugin,
            $parent?->baseId,
            $worldspace['uses_parent_map'],
            $now,
            static fn (int $id): ?int => LocationPositionResolver::mapWorldspaces(Location::allWorldspaces())[$id] ?? null
        );
    }

    /**
     * Returns the places whose names a place of this kind must not repeat.
     *
     * A player place is seen with the curated places and its own playthrough's
     * places. A curated place is seen by every playthrough, so its name is
     * checked against the places of all of them.
     *
     * @param list<array<string, mixed>> $visible The places the requesting playthrough sees.
     * @return list<array<string, mixed>>
     */
    private function namesInUse(string $kind, array $visible): array
    {
        return $kind === Location::KIND_CURATED ? Location::allPlaces() : $visible;
    }

    /**
     * Renames a place the playthrough sees; returns why it was refused, or null when it was renamed.
     */
    private function renamePlace(LocationPlaceInput $input, DateTimeImmutable $now): ?string
    {
        $places = Location::visiblePlaces($input->playthroughId);
        $place = array_values(array_filter($places, static fn (array $row): bool => $row['location_id'] === $input->locationId))[0] ?? null;
        if ($place === null) {
            // A game location, a place of another playthrough or an unknown ID all answer the same.
            return 'unknown_place';
        }
        if (self::nameTaken($this->namesInUse($place['kind'], $places), (string) $input->name, $input->locationId)) {
            return 'name_taken';
        }
        Location::renamePlace((int) $input->locationId, (string) $input->name, $now);

        return null;
    }

    /**
     * Removes a place the playthrough sees; returns why it was refused, or null when it was removed.
     */
    private function removePlace(LocationPlaceInput $input): ?string
    {
        if (!in_array($input->locationId, array_column(Location::visiblePlaces($input->playthroughId), 'location_id'), true)) {
            return 'unknown_place';
        }
        Location::deletePlace((int) $input->locationId);

        return null;
    }

    /**
     * Changes the name and radius of a named place from the location editor; returns the place afterwards, or why it was refused.
     *
     * The caller runs this inside Playthrough::withActivePlaythrough() for the
     * same playthrough. The place lock is taken first, so the lookup, the
     * revision check, the name check and the write all see the same places,
     * also against renames from the Utilities window. Names follow the same
     * rule as a rename there (namesInUse()); a refusal never tells which
     * place holds the name. Unchanged values keep the revision.
     *
     * @param string $expectedRevision The revision the editor last read.
     * @return array{error: 'unknown_location'|'stale_revision'|'name_taken'}|array{item: array<string, mixed>}
     */
    public function editPlace(int $locationId, string $playthroughId, string $expectedRevision, string $name, float $radius, DateTimeImmutable $now): array
    {
        Location::lockPlaces();
        $place = Location::findEditorRow($locationId, $playthroughId);
        if ($place === null || $place['kind'] === Location::KIND_GAME) {
            // A game location, a place of another playthrough or an unknown ID all answer the same.
            return ['error' => 'unknown_location'];
        }
        if ($place['revision'] !== $expectedRevision) {
            return ['error' => 'stale_revision'];
        }
        if (self::nameTaken($this->namesInUse($place['kind'], Location::visiblePlaces($playthroughId)), $name, $locationId)) {
            return ['error' => 'name_taken'];
        }
        if ($place['name'] === $name && $place['radius'] === $radius) {
            return ['item' => $place];
        }
        if (!Location::updatePlace($locationId, $playthroughId, $name, $radius, $now)) {
            return ['error' => 'unknown_location'];
        }

        return ['item' => Location::findEditorRow($locationId, $playthroughId) ?? throw new LogicException('An edited place disappeared under the place lock.')];
    }

    /**
     * Records a complete export from the game: called for the final batch of the Utilities window export.
     *
     * The plugins the manifest has loaded now are kept as a fingerprint, so
     * syncStatus() can tell when the load order changed since.
     */
    public function recordFullExport(?string $exportId, DateTimeImmutable $now): void
    {
        Location::recordFullExport($exportId, self::loadOrderFingerprint(Location::loadedGameFileNames()), Location::countGameLocations(), $now);
    }

    /**
     * Says whether the game should export its locations again, and why.
     *
     * - empty: no game location is stored;
     * - never_exported: some are (from first-entry upserts) but no export ever reached its final batch;
     * - load_order_changed: the plugins the latest manifest loaded differ from those of the last complete export.
     * Before any manifest the load order is unknown, so only "empty" and "never_exported" can be said.
     *
     * @return array{game_locations: int, last_full_export_at: ?string, load_order_changed: bool, needs_sync: bool,
     *     reason: 'empty'|'never_exported'|'load_order_changed'|null}
     */
    public function syncStatus(): array
    {
        $count = Location::countGameLocations();
        $state = Location::catalogState();
        $loaded = Location::loadedGameFileNames();
        $changed = $state !== null && $state['load_order_fingerprint'] !== null && $loaded !== []
            && !hash_equals($state['load_order_fingerprint'], self::loadOrderFingerprint($loaded));
        $reason = null;
        if ($count === 0) {
            $reason = 'empty';
        } elseif ($state === null || $state['last_full_export_at'] === null) {
            $reason = 'never_exported';
        } elseif ($changed) {
            $reason = 'load_order_changed';
        }

        return [
            'game_locations' => $count,
            'last_full_export_at' => $state['last_full_export_at'] ?? null,
            'load_order_changed' => $changed,
            'needs_sync' => $reason !== null,
            'reason' => $reason,
        ];
    }

    /**
     * Returns the fingerprint of a set of loaded plugins: the SHA-256 of their sorted names, one per line.
     *
     * Rows are kept by plugin and local FormID, so only which plugins are
     * loaded matters, not their order.
     *
     * @param list<string> $pluginNames
     */
    public static function loadOrderFingerprint(array $pluginNames): string
    {
        $names = array_values(array_unique($pluginNames));
        sort($names, SORT_STRING);

        return hash('sha256', implode("\n", $names));
    }

    /**
     * Creates a custom location from the configuration page and returns it, or why it was refused.
     *
     * The same rules as naming a place in the game apply (count, name, lock);
     * the centre comes from a point on Skyrim's map or a roster NPC's newest
     * position. Without a chosen parent, the nearest game location (or the
     * hold of the nearest one) becomes the parent, so the place has a hold and
     * a game location Background Life can send NPCs to. The caller runs this
     * inside Playthrough::withActivePlaythrough().
     *
     * @param array{kind: string, name: string, radius: float, description: ?string, tags: list<string>, parent_location_id: ?int,
     *     position: array{source: 'map', x: float, y: float}|array{source: 'npc', character_id: int}} $values
     * @return array{error: string}|array{location_id: int}
     */
    public function createCustom(string $playthroughId, array $values, DateTimeImmutable $now): array
    {
        return Location::transactional(function () use ($playthroughId, $values, $now): array {
            Location::lockPlaces();
            $places = Location::visiblePlaces($playthroughId);
            $sameKind = array_filter($places, static fn (array $place): bool => $place['kind'] === $values['kind']);
            if (count($sameKind) >= ($values['kind'] === Location::KIND_PLAYER ? self::MAX_PLAYER_PLACES : self::MAX_CURATED_PLACES)) {
                return ['error' => 'place_limit'];
            }
            if (self::nameTaken($this->namesInUse($values['kind'], $places), $values['name'], null)) {
                return ['error' => 'name_taken'];
            }
            $centre = $this->centreOf($playthroughId, $values['position']);
            if ($centre === null) {
                return ['error' => 'no_map_position'];
            }
            $tags = $this->canonicalTags($values['tags']);
            if ($tags === null) {
                return ['error' => 'unknown_tag'];
            }
            $parentId = $values['parent_location_id'];
            if ($parentId !== null && !$this->isGameLocation($parentId)) {
                return ['error' => 'unknown_parent'];
            }
            $parentId ??= $this->nearestParent($centre['map_worldspace_id'], $centre['x'], $centre['y'], $playthroughId);
            $parentRow = $parentId === null ? null : Location::findRow($parentId);
            $locationId = Location::insertPlace([
                'kind' => $values['kind'],
                'name' => $values['name'],
                'radius' => $values['radius'],
                'parent_location_id' => $parentId,
                'hold_location_id' => $parentRow['hold_location_id'] ?? null,
                'map_worldspace_id' => $centre['map_worldspace_id'],
                'map_x' => $centre['x'],
                'map_y' => $centre['y'],
                'source' => Location::SOURCE_UI,
                'playthrough_id' => $values['kind'] === Location::KIND_PLAYER ? $playthroughId : null,
            ], $now);
            if ($tags !== []) {
                Location::updateCustomLocation($locationId, $playthroughId, ['tags' => $tags], $now);
            }
            if ($values['description'] !== null) {
                Location::saveOverride($locationId, ['name' => null, 'description' => $values['description'], 'tags' => null, 'hidden' => false], $now);
            }

            return ['location_id' => $locationId];
        });
    }

    /**
     * Changes a custom location from the configuration page: any of name, radius, description, tags, parent, and promotion to shared.
     *
     * Runs under the place lock against the revision the page read, like
     * editPlace(). Promotion turns a player place into a curated one every
     * playthrough sees, so its name is then checked against every place and
     * the curated cap applies. The caller runs this inside
     * Playthrough::withActivePlaythrough().
     *
     * @param array{expected_revision: string, name?: string, radius?: float, description?: ?string, tags?: list<string>,
     *     parent_location_id?: ?int, kind?: string} $change
     * @return array{error: string}|array{location_id: int}
     */
    public function editCustom(int $locationId, string $playthroughId, array $change, DateTimeImmutable $now): array
    {
        return Location::transactional(function () use ($locationId, $playthroughId, $change, $now): array {
            Location::lockPlaces();
            $item = Location::findEditorItem($locationId, $playthroughId);
            if ($item === null || $item['kind'] === Location::KIND_GAME) {
                return ['error' => 'unknown_location'];
            }
            if ($item['revision'] !== $change['expected_revision']) {
                return ['error' => 'stale_revision'];
            }
            $columns = [];
            $kind = $item['kind'];
            if (($change['kind'] ?? null) === Location::KIND_CURATED && $kind === Location::KIND_PLAYER) {
                $curated = array_filter(Location::visiblePlaces($playthroughId), static fn (array $place): bool => $place['kind'] === Location::KIND_CURATED);
                if (count($curated) >= self::MAX_CURATED_PLACES) {
                    return ['error' => 'place_limit'];
                }
                $kind = Location::KIND_CURATED;
                $columns['kind'] = Location::KIND_CURATED;
                $columns['playthrough_id'] = null;
            } elseif (isset($change['kind']) && $change['kind'] !== $kind) {
                // A shared place is never moved back into one playthrough.
                return ['error' => 'invalid_kind'];
            }
            $name = $change['name'] ?? $item['name'];
            if (($name !== $item['name'] || $kind !== $item['kind'])
                && self::nameTaken($this->namesInUse($kind, Location::visiblePlaces($playthroughId)), $name, $locationId)) {
                return ['error' => 'name_taken'];
            }
            if ($name !== $item['name']) {
                $columns['name'] = $name;
            }
            if (isset($change['radius']) && $change['radius'] !== $item['radius']) {
                $columns['radius'] = $change['radius'];
            }
            if (isset($change['tags'])) {
                $tags = $this->canonicalTags($change['tags']);
                if ($tags === null) {
                    return ['error' => 'unknown_tag'];
                }
                if (!self::sameTags($tags, $item['tags'])) {
                    $columns['tags'] = $tags;
                }
            }
            if (array_key_exists('parent_location_id', $change) && $change['parent_location_id'] !== self::idOf($item['parent'])) {
                $parentId = $change['parent_location_id'];
                if ($parentId !== null && !$this->isGameLocation($parentId)) {
                    return ['error' => 'unknown_parent'];
                }
                $columns['parent_location_id'] = $parentId;
                $columns['hold_location_id'] = $parentId === null ? null : (Location::findRow($parentId)['hold_location_id'] ?? null);
            }
            $descriptionChanged = array_key_exists('description', $change) && $change['description'] !== $item['description'];
            if ($columns === [] && !$descriptionChanged) {
                return ['location_id' => $locationId];
            }
            // The row's updated_at is the revision, so it moves on even when only the description changed.
            if (!Location::updateCustomLocation($locationId, $playthroughId, $columns, $now)) {
                return ['error' => 'unknown_location'];
            }
            if ($descriptionChanged) {
                Location::saveOverride($locationId, ['name' => null, 'description' => $change['description'], 'tags' => null, 'hidden' => false], $now);
            }

            return ['location_id' => $locationId];
        });
    }

    /**
     * Deletes a custom location from the configuration page, against the revision the page read.
     *
     * @return array{error: string}|array{deleted: true}
     */
    public function deleteCustom(int $locationId, string $playthroughId, string $expectedRevision): array
    {
        return Location::transactional(function () use ($locationId, $playthroughId, $expectedRevision): array {
            Location::lockPlaces();
            $item = Location::findEditorItem($locationId, $playthroughId);
            if ($item === null || $item['kind'] === Location::KIND_GAME) {
                return ['error' => 'unknown_location'];
            }
            if ($item['revision'] !== $expectedRevision) {
                return ['error' => 'stale_revision'];
            }

            return Location::deleteCustomLocation($locationId, $playthroughId) ? ['deleted' => true] : ['error' => 'unknown_location'];
        });
    }

    /**
     * Writes the overrides of a game location: a shown name, a description, type tags and whether prompts leave it out.
     *
     * The game location's own row is never changed, so the overrides survive
     * every re-export. A null name or tags goes back to the game's own. Runs
     * under the place lock against the overrides' revision.
     *
     * @param array{expected_revision: string, name: ?string, description: ?string, tags: ?list<string>, hidden: bool} $change
     * @return array{error: string}|array{location_id: int}
     */
    public function editOverride(int $locationId, array $change, DateTimeImmutable $now): array
    {
        return Location::transactional(function () use ($locationId, $change, $now): array {
            Location::lockPlaces();
            $item = Location::findEditorItem($locationId, null);
            if ($item === null || $item['kind'] !== Location::KIND_GAME) {
                return ['error' => 'unknown_location'];
            }
            if ($item['revision'] !== $change['expected_revision']) {
                return ['error' => 'stale_revision'];
            }
            $tags = $change['tags'] === null ? null : $this->canonicalTags($change['tags']);
            if ($change['tags'] !== null && $tags === null) {
                return ['error' => 'unknown_tag'];
            }
            // A name or tag list equal to the game's own (in any order) is no override: it follows the game from then on.
            $name = $change['name'] === $item['game_name'] ? null : $change['name'];
            if ($tags !== null && self::sameTags($tags, $item['game_tags'] ?? [])) {
                $tags = null;
            }
            $stored = Location::findOverride($locationId);
            $unchanged = $stored !== null ? $stored['name'] === $name && $stored['description'] === $change['description']
                && $stored['tags'] === $tags && $stored['hidden'] === $change['hidden']
                : $name === null && $change['description'] === null && $tags === null && !$change['hidden'];
            if (!$unchanged) {
                Location::saveOverride($locationId, ['name' => $name, 'description' => $change['description'], 'tags' => $tags, 'hidden' => $change['hidden']], $now);
            }

            return ['location_id' => $locationId];
        });
    }

    /**
     * Returns the type tags a location may carry: the custom types and every tag the game's location keywords give.
     *
     * @return list<string>
     */
    public static function allowedTags(): array
    {
        $tags = array_fill_keys(LocationTags::CUSTOM_TAGS, true);
        foreach (Location::editorTags(null) as $tag) {
            $tags[$tag] = true;
        }
        $tags = array_map('strval', array_keys($tags));
        sort($tags, SORT_NATURAL | SORT_FLAG_CASE);

        return $tags;
    }

    /**
     * Returns the tags in the server's own spelling, or null when one is not a custom type or a tag the game uses.
     *
     * Matching ignores case, so "home" is stored as "Home" and Background Life, which compares exact tags, sees it.
     *
     * @param list<string> $tags
     * @return list<string>|null
     */
    private function canonicalTags(array $tags): ?array
    {
        if ($tags === []) {
            return [];
        }
        $allowed = [];
        foreach (self::allowedTags() as $tag) {
            $allowed[mb_strtolower($tag)] ??= $tag;
        }
        $canonical = [];
        foreach ($tags as $tag) {
            $known = $allowed[mb_strtolower($tag)] ?? null;
            if ($known === null) {
                return null;
            }
            if (!in_array($known, $canonical, true)) {
                $canonical[] = $known;
            }
        }

        return $canonical;
    }

    /**
     * Tells whether two tag lists hold the same tags, whatever their order.
     *
     * @param list<string> $a
     * @param list<string> $b
     */
    private static function sameTags(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return $a === $b;
    }

    /**
     * Returns where a new custom location is centred, or null when that point is on no map the catalog knows.
     *
     * @param array{source: 'map', x: float, y: float}|array{source: 'npc', character_id: int} $position
     * @return array{map_worldspace_id: int, x: float, y: float}|null
     */
    private function centreOf(string $playthroughId, array $position): ?array
    {
        if ($position['source'] === 'npc') {
            $npc = Location::latestNpcMapPosition($playthroughId, $position['character_id']);

            return $npc === null ? null : ['map_worldspace_id' => $npc['map_worldspace_id'], 'x' => $npc['map_x'], 'y' => $npc['map_y']];
        }
        // A point picked on the page's map of Skyrim is in Tamriel's coordinates.
        $map = Location::findMapWorldspaceId(self::SKYRIM_PLUGIN, self::SKYRIM_WORLDSPACE);

        return $map === null ? null : ['map_worldspace_id' => $map, 'x' => $position['x'], 'y' => $position['y']];
    }

    /**
     * Returns the game location a new custom location should hang from: the nearest one that is not a hold, or that nearest location's hold.
     *
     * Only game locations with a position of their own on the same map count.
     * Within the "around" distance the nearest such location is used; further
     * away its hold, so the place still has one. Null when the map has none.
     */
    private function nearestParent(int $mapWorldspaceId, float $x, float $y, string $playthroughId): ?int
    {
        $best = null;
        $bestDistance = INF;
        foreach (Location::positionedInMap($mapWorldspaceId, $playthroughId) as $row) {
            if ($row['kind'] !== Location::KIND_GAME) {
                continue;
            }
            $distance = hypot($row['map_x'] - $x, $row['map_y'] - $y);
            if ($distance < $bestDistance) {
                $best = $row;
                $bestDistance = $distance;
            }
        }
        if ($best === null) {
            return null;
        }
        $hold = Location::findHoldIds([$best['location_id']])[$best['location_id']] ?? null;
        if ($hold === $best['location_id'] || $bestDistance > self::AROUND_RADIUS) {
            return $hold;
        }

        return $best['location_id'];
    }

    /**
     * Tells whether an ID is a game location.
     */
    private function isGameLocation(int $locationId): bool
    {
        return (Location::findRow($locationId)['kind'] ?? null) === Location::KIND_GAME;
    }

    /**
     * Stores the game locations the player has been to in a playthrough: with $complete the list replaces the stored
     * one (sent after each load), otherwise it adds to it (a location just entered). Runtime IDs that do not decode
     * or name no stored game location are skipped. Returns how many locations were stored.
     *
     * @throws InvalidArgumentException When $rids is not a list of at most MAX_VISITED strings.
     */
    public function recordVisited(string $playthroughId, mixed $rids, bool $complete): int
    {
        if (!is_array($rids) || !array_is_list($rids) || count($rids) > self::MAX_VISITED) {
            throw new InvalidArgumentException('rids must be a list of at most ' . self::MAX_VISITED . ' location IDs.');
        }
        $ids = [];
        foreach ($rids as $rid) {
            if (!is_string($rid)) {
                throw new InvalidArgumentException('Every visited location ID must be a string.');
            }
            $formId = $this->resolver->decode($rid);
            if ($formId !== null) {
                array_push($ids, ...Location::findGameLocationIds($formId->plugin, $formId->baseId));
            }
        }
        Location::saveVisited($playthroughId, $ids, $complete);

        return count(array_unique($ids));
    }

    /**
     * Returns the ID of an editor item's parent or hold reference, or null.
     *
     * @param array{location_id: string}|null $reference
     */
    private static function idOf(?array $reference): ?int
    {
        return $reference === null ? null : (int) $reference['location_id'];
    }

    /**
     * Tells whether another place in the list already has this name, ignoring case.
     *
     * @param list<array<string, mixed>> $places
     * @param int|null $exceptId The place being renamed, which may keep its own name.
     */
    private static function nameTaken(array $places, string $name, ?int $exceptId): bool
    {
        $wanted = mb_strtolower($name);
        foreach ($places as $place) {
            if ($place['location_id'] !== $exceptId && mb_strtolower($place['name']) === $wanted) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the map worldspace of a worldspace the catalog already knows, from its runtime ID, or null.
     */
    private function knownMapWorldspace(string $worldspaceRid): ?int
    {
        $formId = $this->resolver->decode($worldspaceRid);

        return $formId === null ? null : Location::findMapWorldspaceId($formId->plugin, $formId->baseId);
    }

    /**
     * Stores one decoded record: its worldspaces, the location and its markers, and its cleared flag.
     *
     * @return 'inserted'|'updated'|'unchanged'
     */
    private function store(LocationRecordInput $input, PluginFormId $formId, ?string $playthroughId, DateTimeImmutable $now, int &$skippedMarkers): string
    {
        $parent = $input->parentRid === null ? null : $this->resolver->decode($input->parentRid);
        $saved = Location::saveGameLocation($formId->plugin, $formId->baseId, [
            'name' => $input->name,
            'editor_id' => $input->editorId,
            'parent_plugin' => $parent?->plugin,
            'parent_baseid' => $parent?->baseId,
            'keywords' => $input->keywords,
            'tags' => LocationTags::fromKeywords($input->keywords),
            'last_seen_rid' => $input->rid,
        ], $now);

        $markers = [];
        foreach ($input->markers as $marker) {
            $reference = $this->resolver->decode($marker['rid']);
            if ($reference === null) {
                // A runtime (FF) or unknown reference cannot be found again in another session.
                $skippedMarkers++;
                continue;
            }
            $key = $marker['type'] . '|' . $reference->plugin . '|' . $reference->baseId;
            if (isset($markers[$key])) {
                continue;
            }
            $cell = $marker['cell_rid'] === null ? null : $this->resolver->decode($marker['cell_rid']);
            $markers[$key] = [
                'marker_type' => $marker['type'],
                'plugin' => $reference->plugin,
                'baseid' => $reference->baseId,
                'cell_plugin' => $cell?->plugin,
                'cell_baseid' => $cell?->baseId,
                'interior' => $marker['interior'],
                'worldspace_id' => $marker['worldspace'] === null ? null : $this->storeWorldspace($marker['worldspace'], $now),
                'x' => $marker['position'][0] ?? null,
                'y' => $marker['position'][1] ?? null,
                'z' => $marker['position'][2] ?? null,
                'disabled' => $marker['disabled'],
                'map_icon' => $marker['map_icon'],
            ];
        }
        $markersChanged = Location::replaceMarkers($saved['location_id'], array_values($markers));

        if ($playthroughId !== null && $input->cleared !== null) {
            Location::saveCleared($playthroughId, $saved['location_id'], $input->cleared, $now);
        }

        return $saved['outcome'] === 'unchanged' && $markersChanged ? 'updated' : $saved['outcome'];
    }

    /**
     * Stores the worldspace of a marker and returns its ID, or null when its runtime ID cannot be decoded.
     *
     * @param array{rid: string, editor_id: ?string, name: ?string, parent_rid: ?string, uses_parent_map: bool} $worldspace
     */
    private function storeWorldspace(array $worldspace, DateTimeImmutable $now): ?int
    {
        $formId = $this->resolver->decode($worldspace['rid']);
        if ($formId === null) {
            return null;
        }
        $parent = $worldspace['parent_rid'] === null ? null : $this->resolver->decode($worldspace['parent_rid']);

        return Location::saveWorldspace(
            $formId->plugin,
            $formId->baseId,
            $worldspace['editor_id'],
            $worldspace['name'],
            $parent?->plugin,
            $parent?->baseId,
            $worldspace['uses_parent_map'],
            $now,
            $worldspace['lod'] ?? null
        );
    }

    /**
     * Says why a valid runtime ID could not be decoded: a form created while the game runs, or no loaded plugin owns it.
     */
    private function decodeFailure(string $rid): string
    {
        return RuntimeId::tryParse($rid)?->isRuntime() === true ? 'runtime_form' : 'unknown_plugin_prefix';
    }
}
