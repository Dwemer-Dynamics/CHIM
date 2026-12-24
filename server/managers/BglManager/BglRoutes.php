<?php

/**
 * Gives Background Life travel real walking routes: the navmesh graph the game uploads, and the routes found on it.
 *
 * The CHIM plugin builds the graph of the player's load order once (its
 * navmeshes as nodes, the links an NPC can walk as edges), asks whether the
 * server has its signature and uploads it when not (POST /bgl/nav-graph).
 * store() keeps it as sent; the graph a game reported last is the one routes
 * use. Its frames are resolved to plugin and FormID when its route finder is
 * built, as the load order may reach the server after the graph.
 *
 * between() returns the route between two catalog locations: its length, the
 * hours a walk takes at BglDrive::WALK_UNITS_PER_GAME_HOUR and its line on the
 * map. A route is found once per graph and pair of locations (BglRouteFinder,
 * a few milliseconds) and cached, also when there is none, so travel, prompts
 * and the courier read it from the cache after that. A search that gives up is
 * not cached. Without a graph, or when the graph joins no nodes near both
 * places, there is no route and callers keep the straight distance. A failure
 * is logged and counts as no route, so travel never stops on it.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Core\Entities\System\BglNavGraph;
use Chim\Core\Entities\System\BglNavRoute;
use Chim\Core\Entities\System\Location;
use Chim\Lib\Logger;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use InvalidArgumentException;
use Throwable;

final class BglRoutes
{
    public const SIGNATURE = '/^[0-9a-f]{16}$/D';
    // The largest upload body and graph accepted. Skyrim with its DLC has about 20,000 navmeshes.
    public const MAX_BODY_BYTES = 8388608;
    public const MAX_NODES = 100000;
    public const MAX_EDGES = 400000;
    public const MAX_FRAMES = 20000;
    public const MAX_PLUGINS = 4096;
    // Farthest a node's coordinate may be from 0 in game units.
    private const MAX_COORDINATE = 4194304;
    // A cached route is found again when an end's map position moved more than this many units.
    private const MOVED_UNITS = 1.0;

    /** @var array<string, array{maps: string, finder: ?BglRouteFinder}> Finders built in this process, by graph signature,
     *     with a digest of the worldspace maps they were built on. */
    private static array $finders = [];

    // The newest graph's signature, read once per instance: a prompt asks for up to 25 routes at once.
    private ?string $signature = null;
    private bool $signatureRead = false;

    /** @var array{maps: array<string, int>, digest: string}|null The worldspace maps, read once per instance (see maps()). */
    private ?array $maps = null;

    /**
     * Notes that the game reported a graph; false when the server does not have it and wants the upload.
     *
     * @throws InvalidArgumentException for a malformed signature.
     */
    public function known(string $signature): bool
    {
        if (preg_match(self::SIGNATURE, $signature) !== 1) {
            throw new InvalidArgumentException('signature must be 16 lowercase hexadecimal digits.');
        }

        return BglNavGraph::touch($signature);
    }

    /**
     * Checks and stores an uploaded graph and returns its node and edge counts.
     *
     * Each frame is kept as {rid, interior}; finder() resolves it later.
     *
     * @param array<string, mixed> $input The decoded body: signature, plugins, frames [{rid, interior}], nodes, edges.
     * @return array{nodes: int, edges: int}
     * @throws InvalidArgumentException for a malformed graph.
     */
    public function store(array $input): array
    {
        $signature = $input['signature'] ?? null;
        $plugins = $input['plugins'] ?? null;
        $frames = $input['frames'] ?? null;
        $nodes = $input['nodes'] ?? null;
        $edges = $input['edges'] ?? null;
        if (!is_string($signature) || preg_match(self::SIGNATURE, $signature) !== 1) {
            throw new InvalidArgumentException('signature must be 16 lowercase hexadecimal digits.');
        }
        if (!is_array($plugins) || !array_is_list($plugins) || count($plugins) > self::MAX_PLUGINS
            || array_filter($plugins, static fn (mixed $name): bool => !is_string($name) || $name === '' || strlen($name) > 255) !== []) {
            throw new InvalidArgumentException('plugins must list at most ' . self::MAX_PLUGINS . ' plugin names.');
        }
        if (!is_array($frames) || !array_is_list($frames) || $frames === [] || count($frames) > self::MAX_FRAMES) {
            throw new InvalidArgumentException('frames must list 1 to ' . self::MAX_FRAMES . ' frames.');
        }
        if (!is_array($nodes) || !array_is_list($nodes) || $nodes === [] || count($nodes) % 4 !== 0 || count($nodes) > 4 * self::MAX_NODES) {
            throw new InvalidArgumentException('nodes must be [frame, x, y, z] for 1 to ' . self::MAX_NODES . ' nodes.');
        }
        if (!is_array($edges) || !array_is_list($edges) || count($edges) % 2 !== 0 || count($edges) > 2 * self::MAX_EDGES) {
            throw new InvalidArgumentException('edges must be node pairs, at most ' . self::MAX_EDGES . '.');
        }
        $kept = [];
        foreach ($frames as $index => $frame) {
            if (!is_array($frame) || !is_bool($frame['interior'] ?? null)) {
                throw new InvalidArgumentException("frames[{$index}] must be {\"rid\", \"interior\"}.");
            }
            $kept[] = ['rid' => is_string($frame['rid'] ?? null) ? $frame['rid'] : null, 'interior' => $frame['interior']];
        }
        $nodeCount = intdiv(count($nodes), 4);
        foreach ($nodes as $index => $value) {
            $limit = $index % 4 === 0 ? count($frames) - 1 : self::MAX_COORDINATE;
            if (!is_int($value) || $value > $limit || $value < ($index % 4 === 0 ? 0 : -self::MAX_COORDINATE)) {
                throw new InvalidArgumentException("nodes[{$index}] is not a frame index or a coordinate.");
            }
        }
        foreach ($edges as $index => $value) {
            if (!is_int($value) || $value < 0 || $value >= $nodeCount) {
                throw new InvalidArgumentException("edges[{$index}] is not a node index.");
            }
        }
        BglNavGraph::store([
            'signature' => $signature,
            'plugins' => $plugins,
            'frames' => $kept,
            'graph' => json_encode(['nodes' => $nodes, 'edges' => $edges], JSON_THROW_ON_ERROR),
            'node_count' => $nodeCount,
            'edge_count' => intdiv(count($edges), 2),
        ]);
        unset(self::$finders[$signature]);
        Logger::log(Logger::INFO, 'BglRoutes', sprintf('Stored navmesh graph %s: %d nodes, %d edges, %d frames, %d plugins',
            $signature, $nodeCount, intdiv(count($edges), 2), count($kept), count($plugins)));

        return ['nodes' => $nodeCount, 'edges' => intdiv(count($edges), 2)];
    }

    /**
     * Returns the walking route between two catalog locations on the newest graph, or null when there is none.
     *
     * The points are the two places' map positions as [map worldspace, x, y];
     * both must be on the same map. hours is the walk at
     * BglDrive::WALK_UNITS_PER_GAME_HOUR, never under BglDrive::MIN_ETA_HOURS.
     * It never throws: a failure is logged and returns null.
     *
     * @param array{0: int, 1: float, 2: float} $fromPoint
     * @param array{0: int, 1: float, 2: float} $toPoint
     * @return array{length: float, hours: float, points: list<array{0: int, 1: int}>}|null
     */
    public function between(int $fromLocationId, int $toLocationId, array $fromPoint, array $toPoint): ?array
    {
        if ($fromPoint[0] !== $toPoint[0] || $fromLocationId === $toLocationId) {
            return null;
        }
        try {
            return $this->found($fromLocationId, $toLocationId, $fromPoint, $toPoint);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'BglRoutes', "Route {$fromLocationId} -> {$toLocationId} failed: {$exception->getMessage()}");

            return null;
        }
    }

    /**
     * Returns the route of between(): the cached one, else one searched for and cached.
     *
     * @param array{0: int, 1: float, 2: float} $fromPoint
     * @param array{0: int, 1: float, 2: float} $toPoint
     * @return array{length: float, hours: float, points: list<array{0: int, 1: int}>}|null
     */
    private function found(int $fromLocationId, int $toLocationId, array $fromPoint, array $toPoint): ?array
    {
        $signature = $this->newestSignature();
        if ($signature === null) {
            return null;
        }
        // The maps digest labels the route, so one searched on maps a location export changed since is never reused.
        $ends = [$fromPoint[0], $fromPoint[1], $fromPoint[2], $toPoint[1], $toPoint[2], $this->maps()['digest']];
        $cached = BglNavRoute::find($signature, $fromLocationId, $toLocationId);
        if ($cached !== null && self::sameEnds($cached['ends'], $ends)) {
            return $cached['length'] === null ? null : self::withHours($cached['length'], $cached['points'] ?? []);
        }
        $finder = $this->finder($signature);
        if ($finder === null) {
            return null;
        }
        $started = microtime(true);
        $route = $finder->route($fromPoint[0], $fromPoint[1], $fromPoint[2], $toPoint[1], $toPoint[2]);
        if ($route === false) {
            // The search gave up: the route is unknown, so it is looked for again next time.
            Logger::log(Logger::INFO, 'BglRoutes', sprintf('Route %d -> %d on %s: search gave up after %.1f ms', $fromLocationId, $toLocationId,
                $signature, (microtime(true) - $started) * 1000));

            return null;
        }
        BglNavRoute::store($signature, $fromLocationId, $toLocationId, $ends, $route['length'] ?? null, $route['points'] ?? null);
        Logger::log(Logger::DEBUG, 'BglRoutes', sprintf('Route %d -> %d on %s: %s in %.1f ms', $fromLocationId, $toLocationId, $signature,
            $route === null ? 'none' : round($route['length'] / BglDrive::WALK_UNITS_PER_GAME_HOUR, 1) . ' h', (microtime(true) - $started) * 1000));

        return $route === null ? null : self::withHours($route['length'], $route['points']);
    }

    /**
     * Returns the cached line of the route between two locations on the newest graph, or null; it never searches or throws.
     *
     * @return list<array{0: int, 1: int}>|null
     */
    public function cachedPoints(int $fromLocationId, int $toLocationId): ?array
    {
        try {
            $signature = $this->newestSignature();
            $cached = $signature === null ? null : BglNavRoute::find($signature, $fromLocationId, $toLocationId);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'BglRoutes', "Route line {$fromLocationId} -> {$toLocationId} cannot be read: {$exception->getMessage()}");

            return null;
        }

        return $cached === null || $cached['length'] === null ? null : $cached['points'];
    }

    /**
     * Returns the map each worldspace draws on (its map worldspace, else itself), by lower-cased plugin and upper-cased
     * base id, with a digest of them; read once per instance, like the signature.
     *
     * @return array{maps: array<string, int>, digest: string}
     */
    private function maps(): array
    {
        if ($this->maps === null) {
            $maps = [];
            foreach (Location::allWorldspaces() as $worldspace) {
                $maps[strtolower($worldspace['plugin']) . '|' . strtoupper($worldspace['baseid'])] = $worldspace['map_worldspace_id'] ?? $worldspace['worldspace_id'];
            }
            $this->maps = ['maps' => $maps, 'digest' => md5(json_encode($maps, JSON_THROW_ON_ERROR))];
        }

        return $this->maps;
    }

    /**
     * Returns the signature of the graph a game reported last, read once per instance, or null when there is none.
     */
    private function newestSignature(): ?string
    {
        if (!$this->signatureRead) {
            $this->signature = BglNavGraph::newestSignature();
            $this->signatureRead = true;
        }

        return $this->signature;
    }

    /**
     * Returns the route finder of a graph, built once per process and worldspace maps, or null when the graph is gone or
     * cannot be read.
     *
     * While none of the graph's frames is on a map the catalog knows (the load
     * order or the worldspaces have not reached the server yet) there is no
     * finder and none is kept, so the next call tries again. A worldspace that
     * moves to another map (a new location export) builds the finder again.
     */
    private function finder(string $signature): ?BglRouteFinder
    {
        ['maps' => $maps, 'digest' => $digest] = $this->maps();
        if (isset(self::$finders[$signature]) && self::$finders[$signature]['maps'] === $digest) {
            return self::$finders[$signature]['finder'];
        }
        $started = microtime(true);
        $finder = null;
        $row = BglNavGraph::find($signature);
        try {
            if ($row !== null) {
                $keys = $this->frameKeys($this->resolveFrames($row['frames']), $maps);
                $onMaps = count(array_filter($keys, 'is_int'));
                if ($onMaps === 0) {
                    Logger::log(Logger::INFO, 'BglRoutes', "Navmesh graph {$signature} has no frame on a known map yet; no routes for now");

                    return null;
                }
                $graph = json_decode($row['graph'], true, 4, JSON_THROW_ON_ERROR);
                $finder = new BglRouteFinder($keys, $graph['nodes'], $graph['edges']);
                Logger::log(Logger::INFO, 'BglRoutes', sprintf('Loaded navmesh graph %s: %d nodes in %d connected parts, %d of %d frames on a map, %.0f ms',
                    $signature, $finder->size()['nodes'], $finder->size()['components'], $onMaps, count($keys), (microtime(true) - $started) * 1000));
            }
        } catch (\JsonException|InvalidArgumentException $exception) {
            Logger::log(Logger::ERROR, 'BglRoutes', "Navmesh graph {$signature} cannot be read: {$exception->getMessage()}");
        }

        self::$finders[$signature] = ['maps' => $digest, 'finder' => $finder];

        return $finder;
    }

    /**
     * Returns the map frame each graph frame draws in: the map worldspace of an outdoor frame the catalog knows,
     * else a key of its own, so an interior or an unknown worldspace never shares coordinates with a map.
     *
     * @param list<array{plugin: string, baseid: string, interior: bool}|null> $frames
     * @param array<string, int> $maps The map worldspace of each worldspace, by plugin|baseid.
     * @return list<int|string>
     */
    private function frameKeys(array $frames, array $maps): array
    {
        $keys = [];
        foreach ($frames as $index => $frame) {
            $map = $frame === null || $frame['interior'] ? null : ($maps[strtolower($frame['plugin']) . '|' . strtoupper($frame['baseid'])] ?? null);
            $keys[] = $map ?? 'frame-' . $index;
        }

        return $keys;
    }

    /**
     * Resolves each stored frame {rid, interior} through the current load order to {plugin, baseid, interior}, or null.
     *
     * A frame that does not resolve still joins the graph, but no route starts
     * in it. One plugin is looked up per load-order prefix, as frames share a
     * few plugins.
     *
     * @param list<array{rid?: ?string, interior?: bool}> $frames
     * @return list<array{plugin: string, baseid: string, interior: bool}|null>
     */
    private function resolveFrames(array $frames): array
    {
        $resolver = RuntimeReferenceResolver::createDefault();
        $plugins = [];
        $resolved = [];
        foreach ($frames as $frame) {
            $rid = RuntimeId::tryParse($frame['rid'] ?? null);
            if ($rid === null) {
                $resolved[] = null;
                continue;
            }
            $prefix = $rid->pluginPrefix();
            if (!array_key_exists($prefix, $plugins)) {
                $plugins[$prefix] = $resolver->decode($frame['rid'])?->plugin;
            }
            $resolved[] = $plugins[$prefix] === null ? null
                : ['plugin' => $plugins[$prefix], 'baseid' => $rid->localFormId(), 'interior' => (bool) ($frame['interior'] ?? false)];
        }

        return $resolved;
    }

    /**
     * Tells whether a cached route was found for the same map points, within MOVED_UNITS, on the same worldspace maps.
     *
     * The ends are [map, from x, from y, to x, to y, maps digest]; a route cached without the digest is searched again.
     *
     * @param list<float|int|string> $cached
     * @param list<float|int|string> $ends
     */
    private static function sameEnds(array $cached, array $ends): bool
    {
        if (count($cached) !== count($ends) || (int) $cached[0] !== (int) $ends[0] || $cached[5] !== $ends[5]) {
            return false;
        }
        for ($index = 1; $index < 5; $index++) {
            if (abs((float) $cached[$index] - (float) $ends[$index]) > self::MOVED_UNITS) {
                return false;
            }
        }

        return true;
    }

    /**
     * Adds the walking hours to a route's length and line.
     *
     * @param list<array{0: int, 1: int}> $points
     * @return array{length: float, hours: float, points: list<array{0: int, 1: int}>}
     */
    private static function withHours(float $length, array $points): array
    {
        return ['length' => $length, 'hours' => round(max(BglDrive::MIN_ETA_HOURS, $length / BglDrive::WALK_UNITS_PER_GAME_HOUR), 2),
            'points' => $points];
    }
}
