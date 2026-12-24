<?php

/**
 * Lists the maps the Background Life page can draw: one per map worldspace, from manifests or made up automatically.
 *
 * A manifest is one small JSON file per map, text only (never an image):
 * - shipped with chim in data/maps/ (Skyrim and Solstheim), versioned;
 * - added by a user or a mod in cache/bgl-map/maps/, which Git and updates leave alone. A user manifest with the
 *   id of a shipped one replaces it.
 * See data/maps/README.md for the fields. A map whose worldspace is not in the location catalog (its plugin is not
 * loaded, or the location export has not run) is hidden, except Skyrim's, which is always listed.
 *
 * Any other worldspace that is its own map and has placed catalog places gets an automatic map, id
 * ws-<plugin>-<form id>, named after the worldspace and sized to its places, without hold regions. Maps are keyed
 * on plugin + FormID, never on a name, because mods reuse vanilla editor IDs and names.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Core\Entities\System\Location;
use JsonException;

final class BglMapRegistry
{
    // A map id: lower-case letters, digits and dashes; also a folder name under cache/bgl-map.
    public const ID = '/^[a-z0-9][a-z0-9-]{0,63}$/D';
    public const REGIONS = ['holds', 'none'];
    public const LEVELS = [32, 16, 8, 4];
    // Ids that would clash with the folders under cache/bgl-map.
    private const RESERVED_IDS = ['maps', 'terrain'];
    // Largest manifest read, and most user manifests read.
    public const MAX_MANIFEST_BYTES = 16384;
    public const MAX_USER_MANIFESTS = 64;
    // Cells added around an automatic map's places.
    private const AUTO_MARGIN_CELLS = 4;
    private const MAX_NAME = 80;
    private const MAX_ATTRIBUTION = 200;

    /** @var list<array<string, mixed>>|null */
    private ?array $maps = null;
    /** @var array<int, string>|null Manifest map ids by catalog map worldspace ID. */
    private ?array $manifestIds = null;

    /**
     * @param list<array<string, mixed>>|null $worldspaces Rows of Location::allWorldspaces(), read when null.
     * @param list<array<string, mixed>>|null $locations Rows of Location::allLocations(), read when null.
     */
    public function __construct(
        private ?array $worldspaces = null,
        private ?array $locations = null,
        private readonly ?string $shippedDirectory = null,
        private readonly ?string $userDirectory = null,
    ) {
    }

    /**
     * The folder of the manifests shipped with chim.
     */
    public static function shippedDirectory(): string
    {
        return dirname(__DIR__, 2) . '/data/maps';
    }

    /**
     * The folder of user and mod manifests, which Git and updates leave alone.
     */
    public static function userDirectory(): string
    {
        return dirname(__DIR__, 2) . '/cache/bgl-map/maps';
    }

    /**
     * Returns the maps to offer, in order: id, name, where the manifest came from, its worldspace and the catalog's
     * map worldspace ID, cell bounds, tile levels, whether hold regions are drawn, the attribution line, and how
     * many catalog places it has. tiles is null here; withTileCounts() fills it in, since it reads every tile folder.
     *
     * @return list<array{id: string, name: string, order: int, source: string,
     *     worldspace: array{plugin: string, baseid: string, editor_id: ?string}, worldspace_id: ?int,
     *     cells: array{x0: int, y0: int, x1: int, y1: int}, levels: list<int>, regions: string, attribution: string,
     *     places: int, tiles: ?int}>
     */
    public function maps(): array
    {
        if ($this->maps !== null) {
            return $this->maps;
        }
        $this->worldspaces ??= Location::allWorldspaces();
        $this->locations ??= Location::allLocations();

        $placed = [];
        $extent = [];
        foreach ($this->locations as $row) {
            $map = $row['map_worldspace_id'] ?? null;
            if (!is_int($map) || ($row['hidden'] ?? false) || $row['map_x'] === null || $row['map_y'] === null) {
                continue;
            }
            $placed[$map] = ($placed[$map] ?? 0) + 1;
            $cx = (int) floor((float) $row['map_x'] / 4096);
            $cy = (int) floor((float) $row['map_y'] / 4096);
            $box = $extent[$map] ?? [$cx, $cy, $cx, $cy];
            $extent[$map] = [min($box[0], $cx), min($box[1], $cy), max($box[2], $cx), max($box[3], $cy)];
        }

        $maps = [];
        $taken = [];
        foreach ($this->listedManifests() as [$manifest, $row, $worldspaceId]) {
            if ($worldspaceId !== null) {
                $taken[$worldspaceId] = true;
            }
            $lod = is_array($row['lod'] ?? null) ? $row['lod'] : null;
            $maps[] = $this->describe($manifest, $worldspaceId, $placed[$worldspaceId] ?? 0,
                $manifest['cells'] ?? self::cellsOf($extent[$worldspaceId] ?? null, $lod),
                $manifest['levels'] ?? self::levelsOf($lod));
        }

        // An automatic map named like another map or its worldspace (a mod's worldspace called "Tamriel") says its plugin.
        $names = [];
        foreach ($maps as $map) {
            $names[mb_strtolower($map['name'])] = true;
            if ($map['worldspace']['editor_id'] !== null) {
                $names[mb_strtolower($map['worldspace']['editor_id'])] = true;
            }
        }
        $order = 1000;
        foreach ($this->worldspaces as $row) {
            $id = (int) $row['worldspace_id'];
            if (($row['map_worldspace_id'] ?? null) !== $id || isset($taken[$id]) || ($placed[$id] ?? 0) === 0) {
                continue;
            }
            $lod = is_array($row['lod'] ?? null) ? $row['lod'] : null;
            $editorId = $row['editor_id'] ?? null;
            $name = self::text($row['name'] ?? null, self::MAX_NAME) ?? self::text($editorId, self::MAX_NAME) ?? (string) $row['baseid'];
            if (isset($names[mb_strtolower($name)])) {
                $name .= ' (' . pathinfo((string) $row['plugin'], PATHINFO_FILENAME) . ')';
            }
            $names[mb_strtolower($name)] = true;
            $manifest = [
                'id' => self::autoId((string) $row['plugin'], (string) $row['baseid']),
                'name' => $name,
                'order' => $order++,
                'source' => 'auto',
                'worldspace' => ['plugin' => strtolower((string) $row['plugin']), 'baseid' => strtoupper((string) $row['baseid']),
                    'editor_id' => is_string($editorId) ? $editorId : null],
                'regions' => 'none',
                'attribution' => '',
            ];
            $taken[$id] = true;
            $maps[] = $this->describe($manifest, $id, $placed[$id], self::cellsOf($extent[$id] ?? null, $lod), self::levelsOf($lod));
        }

        return $this->maps = $maps;
    }

    /**
     * Adds each map's stored tile count (tiles), reading its tile folder.
     *
     * @param list<array<string, mixed>> $maps Rows of maps().
     * @return list<array<string, mixed>>
     */
    public static function withTileCounts(array $maps): array
    {
        return array_map(static fn (array $map): array => ['tiles' => count(BglMapTiles::list($map['id']))] + $map, $maps);
    }

    /**
     * The enabled manifests whose worldspace the catalog knows (Skyrim's always), in order, one per map worldspace:
     * [manifest, worldspace row or null, map worldspace ID or null]. Reads no location.
     *
     * @return list<array{0: array<string, mixed>, 1: ?array<string, mixed>, 2: ?int}>
     */
    private function listedManifests(): array
    {
        $this->worldspaces ??= Location::allWorldspaces();
        $byKey = [];
        foreach ($this->worldspaces as $row) {
            $byKey[strtolower((string) $row['plugin']) . ':' . strtoupper((string) $row['baseid'])] = $row;
        }
        $manifests = $this->manifests($this->shippedDirectory ?? self::shippedDirectory(), 'shipped');
        foreach ($this->manifests($this->userDirectory ?? self::userDirectory(), 'user') as $id => $manifest) {
            $manifests[$id] = $manifest;
        }
        uasort($manifests, static fn (array $a, array $b): int => [$a['order'], $a['id']] <=> [$b['order'], $b['id']]);
        $listed = [];
        $taken = [];
        foreach ($manifests as $manifest) {
            if (!$manifest['enabled']) {
                continue;
            }
            $row = $byKey[$manifest['worldspace']['plugin'] . ':' . $manifest['worldspace']['baseid']] ?? null;
            $worldspaceId = is_int($row['map_worldspace_id'] ?? null) ? $row['map_worldspace_id'] : null;
            if (($worldspaceId === null && $manifest['id'] !== BglMapTiles::SKYRIM) || ($worldspaceId !== null && isset($taken[$worldspaceId]))) {
                continue;
            }
            if ($worldspaceId !== null) {
                $taken[$worldspaceId] = true;
            }
            $listed[] = [$manifest, $row, $worldspaceId];
        }

        return $listed;
    }

    /**
     * Returns one listed map by id, or null.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        foreach ($this->maps() as $map) {
            if ($map['id'] === $id) {
                return $map;
            }
        }

        return null;
    }

    /**
     * Returns the id of the map that draws a catalog map worldspace: its manifest's, else the automatic id when the
     * worldspace is its own map, else null. Cheap (reads no location), for the roster of every journal read; an
     * automatic map is only listed once it has placed places, so the page may not offer an id this returns.
     */
    public function idForWorldspace(?int $mapWorldspaceId): ?string
    {
        if ($mapWorldspaceId === null) {
            return null;
        }
        if ($this->manifestIds === null) {
            $this->manifestIds = [];
            foreach ($this->listedManifests() as [$manifest, , $worldspaceId]) {
                if ($worldspaceId !== null) {
                    $this->manifestIds[$worldspaceId] = $manifest['id'];
                }
            }
        }
        if (isset($this->manifestIds[$mapWorldspaceId])) {
            return $this->manifestIds[$mapWorldspaceId];
        }
        foreach ($this->worldspaces ?? [] as $row) {
            if ((int) $row['worldspace_id'] === $mapWorldspaceId) {
                return ($row['map_worldspace_id'] ?? null) === $mapWorldspaceId ? self::autoId((string) $row['plugin'], (string) $row['baseid']) : null;
            }
        }

        return null;
    }

    /**
     * Returns the listed map of a worldspace given by plugin and local FormID: the map of its map worldspace, so a
     * walled city that uses its parent's map gives the parent's. Null when no listed map draws it.
     *
     * @return array<string, mixed>|null
     */
    public function findByWorldspace(string $plugin, string $baseid): ?array
    {
        $this->worldspaces ??= Location::allWorldspaces();
        foreach ($this->worldspaces as $row) {
            if (strtolower((string) $row['plugin']) === strtolower($plugin) && strtoupper((string) $row['baseid']) === strtoupper($baseid)) {
                $mapWorldspaceId = is_int($row['map_worldspace_id'] ?? null) ? $row['map_worldspace_id'] : null;
                foreach ($this->maps() as $map) {
                    if ($mapWorldspaceId !== null && $map['worldspace_id'] === $mapWorldspaceId) {
                        return $map;
                    }
                }

                return null;
            }
        }

        return null;
    }

    /**
     * Reads and checks the manifests of a folder, keyed by id. A file that is unreadable, too large or malformed is
     * skipped.
     *
     * @return array<string, array<string, mixed>>
     */
    private function manifests(string $directory, string $source): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $manifests = [];
        $read = 0;
        foreach (scandir($directory) ?: [] as $file) {
            if (!str_ends_with($file, '.json')) {
                continue;
            }
            if ($source === 'user' && ++$read > self::MAX_USER_MANIFESTS) {
                break;
            }
            $path = $directory . '/' . $file;
            if (!is_file($path) || is_link($path) || filesize($path) > self::MAX_MANIFEST_BYTES) {
                continue;
            }
            $manifest = self::check((string) file_get_contents($path), $source);
            if ($manifest !== null) {
                $manifests[$manifest['id']] = $manifest;
            }
        }

        return $manifests;
    }

    /**
     * Checks one manifest's text; returns it normalised, or null when anything required is missing or out of range.
     *
     * @return array<string, mixed>|null
     */
    public static function check(string $json, string $source): ?array
    {
        try {
            $value = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($value) || !is_string($value['id'] ?? null) || preg_match(self::ID, $value['id']) !== 1
            || in_array($value['id'], self::RESERVED_IDS, true)
            || !is_array($value['worldspace'] ?? null)) {
            return null;
        }
        $world = $value['worldspace'];
        $name = self::text($value['name'] ?? null, self::MAX_NAME);
        if ($name === null || !is_string($world['plugin'] ?? null) || preg_match('/^[^\/\\\\\x00-\x1f]{1,128}\.(esm|esp|esl)$/Di', $world['plugin']) !== 1
            || !is_string($world['baseid'] ?? null) || preg_match('/^[0-9a-fA-F]{8}$/D', $world['baseid']) !== 1) {
            return null;
        }
        $regions = $value['regions'] ?? 'none';
        if (!in_array($regions, self::REGIONS, true)) {
            return null;
        }
        $manifest = [
            'id' => $value['id'],
            'name' => $name,
            'order' => is_int($value['order'] ?? null) ? max(-10000, min(10000, $value['order'])) : 100,
            'enabled' => ($value['enabled'] ?? true) !== false,
            'source' => $source,
            'worldspace' => ['plugin' => strtolower($world['plugin']), 'baseid' => strtoupper($world['baseid']),
                'editor_id' => self::text($world['editor_id'] ?? null, 64)],
            'regions' => $regions,
            'attribution' => self::text($value['attribution'] ?? null, self::MAX_ATTRIBUTION) ?? '',
        ];
        if (array_key_exists('cells', $value)) {
            $cells = self::cells($value['cells']);
            if ($cells === null) {
                return null;
            }
            $manifest['cells'] = $cells;
        }
        if (array_key_exists('levels', $value)) {
            $levels = is_array($value['levels']) ? array_values(array_intersect(self::LEVELS, $value['levels'])) : [];
            if ($levels === [] || count($levels) !== count($value['levels'])) {
                return null;
            }
            $manifest['levels'] = $levels;
        }

        return $manifest;
    }

    /**
     * @param array<string, mixed> $manifest
     * @param array{x0: int, y0: int, x1: int, y1: int} $cells
     * @param list<int> $levels
     * @return array<string, mixed>
     */
    private function describe(array $manifest, ?int $worldspaceId, int $places, array $cells, array $levels): array
    {
        return [
            'id' => $manifest['id'],
            'name' => $manifest['name'],
            'order' => $manifest['order'],
            'source' => $manifest['source'],
            'worldspace' => $manifest['worldspace'],
            'worldspace_id' => $worldspaceId,
            'cells' => $cells,
            'levels' => $levels,
            'regions' => $manifest['regions'],
            'attribution' => $manifest['attribution'],
            'places' => $places,
            'tiles' => null,
        ];
    }

    /**
     * @return array{x0: int, y0: int, x1: int, y1: int}|null
     */
    private static function cells(mixed $cells): ?array
    {
        if (!is_array($cells)) {
            return null;
        }
        $values = [];
        foreach (['x0', 'y0', 'x1', 'y1'] as $key) {
            if (!is_int($cells[$key] ?? null) || abs($cells[$key]) > BglMapTiles::MAX_CELL) {
                return null;
            }
            $values[$key] = $cells[$key];
        }

        return $values['x0'] <= $values['x1'] && $values['y0'] <= $values['y1'] ? $values : null;
    }

    /**
     * Cell bounds without a manifest: the box of the places with a margin, else the LOD grid, else one cell.
     *
     * @param array{0: int, 1: int, 2: int, 3: int}|null $extent
     * @param array<string, int>|null $lod
     * @return array{x0: int, y0: int, x1: int, y1: int}
     */
    private static function cellsOf(?array $extent, ?array $lod): array
    {
        if ($extent !== null) {
            $m = self::AUTO_MARGIN_CELLS;

            return ['x0' => $extent[0] - $m, 'y0' => $extent[1] - $m, 'x1' => $extent[2] + $m, 'y1' => $extent[3] + $m];
        }
        if ($lod !== null) {
            return ['x0' => $lod['x0'], 'y0' => $lod['y0'], 'x1' => $lod['x0'] + $lod['stride'] - 1, 'y1' => $lod['y0'] + $lod['stride'] - 1];
        }

        return ['x0' => -1, 'y0' => -1, 'x1' => 0, 'y1' => 0];
    }

    /**
     * Tile levels without a manifest: those within the LOD settings, else all four.
     *
     * @param array<string, int>|null $lod
     * @return list<int>
     */
    private static function levelsOf(?array $lod): array
    {
        if ($lod === null) {
            return self::LEVELS;
        }
        $levels = array_values(array_filter(self::LEVELS, static fn (int $level): bool => $level >= $lod['min_level'] && $level <= $lod['max_level']));

        return $levels === [] ? self::LEVELS : $levels;
    }

    private static function autoId(string $plugin, string $baseid): string
    {
        $stem = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(pathinfo($plugin, PATHINFO_FILENAME))), '-');

        return 'ws-' . substr($stem === '' ? 'plugin' : $stem, 0, 40) . '-' . strtolower($baseid);
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $value));

        return $value === '' || mb_strlen($value) > $max ? null : $value;
    }
}
