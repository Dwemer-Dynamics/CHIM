<?php

/**
 * Finds walking routes on the navmesh graph the game uploaded (BglRoutes), in memory and without the database.
 *
 * Each node is one navmesh of the player's load order: its map frame and the
 * approximate centre the game keeps for it. An edge joins two navmeshes an
 * NPC can walk between: neighbours on the ground, or the two sides of a door.
 * A step inside one frame costs the distance between the two centres; a step
 * through a door into another frame (an interior, a walled city on its own map)
 * costs DOOR_COST.
 *
 * A route starts and ends at a map point. Each end snaps to one of the
 * SNAP_CANDIDATES nearest nodes of that map frame, and the pair that shares a
 * connected part of the graph with the shortest snaps wins, so a small island
 * of navmesh next to a town does not hide the town's real network. The search
 * is A* with the straight distance to the goal inside the goal's frame, capped
 * at MAX_EXPANSIONS steps.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use InvalidArgumentException;
use SplPriorityQueue;

final class BglRouteFinder
{
    // Game units a step through a door costs, whatever the frames' coordinates say.
    public const DOOR_COST = 256.0;
    // Nodes of the frame each end of a route may snap to.
    public const SNAP_CANDIDATES = 8;
    // A search that takes more steps than this gives up: the route is unknown, not missing.
    public const MAX_EXPANSIONS = 200000;
    // Most points a route's line keeps for the map, both ends included.
    public const MAX_POINTS = 200;

    /** @var array<int, float> */
    private array $x = [];
    /** @var array<int, float> */
    private array $y = [];
    /** @var array<int, float> */
    private array $z = [];
    /** @var array<int, int|string> The map frame of each node. */
    private array $frame = [];
    /** @var array<int, list<int>> */
    private array $neighbours = [];
    /** @var array<int, int> The connected part of the graph each node is in. */
    private array $component = [];
    /** @var array<int|string, list<int>> */
    private array $nodesByFrame = [];

    /**
     * Builds the graph from the stored lists: nodes as flat [frame, x, y, z] quadruples and edges as flat node pairs.
     *
     * @param list<int|string> $frameKeys The map frame each graph frame draws in, by graph frame index.
     * @param list<int> $nodes
     * @param list<int> $edges
     * @throws InvalidArgumentException when a node names a missing frame or an edge a missing node.
     */
    public function __construct(array $frameKeys, array $nodes, array $edges)
    {
        $count = intdiv(count($nodes), 4);
        for ($node = 0; $node < $count; $node++) {
            $frameIndex = $nodes[$node * 4];
            if (!isset($frameKeys[$frameIndex])) {
                throw new InvalidArgumentException("Node {$node} names frame {$frameIndex}, which the graph does not list.");
            }
            $this->frame[$node] = $frameKeys[$frameIndex];
            $this->x[$node] = (float) $nodes[$node * 4 + 1];
            $this->y[$node] = (float) $nodes[$node * 4 + 2];
            $this->z[$node] = (float) $nodes[$node * 4 + 3];
            $this->neighbours[$node] = [];
            $this->nodesByFrame[$frameKeys[$frameIndex]][] = $node;
        }
        for ($index = 0, $length = count($edges) - 1; $index < $length; $index += 2) {
            [$a, $b] = [$edges[$index], $edges[$index + 1]];
            if (!isset($this->frame[$a], $this->frame[$b])) {
                throw new InvalidArgumentException("Edge {$a}-{$b} names a node the graph does not have.");
            }
            $this->neighbours[$a][] = $b;
            $this->neighbours[$b][] = $a;
        }
        $this->labelComponents();
    }

    /**
     * Returns the number of nodes and of connected parts, for the log.
     *
     * @return array{nodes: int, components: int}
     */
    public function size(): array
    {
        return ['nodes' => count($this->frame), 'components' => count(array_unique($this->component))];
    }

    /**
     * Returns the walking route between two points of one map frame, null when the graph has none, or false when
     * the search gave up at MAX_EXPANSIONS (the route is unknown).
     *
     * The length includes the straight steps from each point to the node it
     * snapped to. points is the route's line on that map, from the first point
     * to the second, at most MAX_POINTS long; nodes in other frames (an
     * interior on the way) are left out of it.
     *
     * @return array{length: float, points: list<array{0: int, 1: int}>}|false|null
     */
    public function route(int|string $frame, float $fromX, float $fromY, float $toX, float $toY): array|false|null
    {
        $starts = $this->nearest($frame, $fromX, $fromY);
        $goals = $this->nearest($frame, $toX, $toY);
        $best = null;
        foreach ($starts as [$start, $startSnap]) {
            foreach ($goals as [$goal, $goalSnap]) {
                if ($this->component[$start] === $this->component[$goal] && ($best === null || $startSnap + $goalSnap < $best[2] + $best[3])) {
                    $best = [$start, $goal, $startSnap, $goalSnap];
                }
            }
        }
        if ($best === null) {
            return null;
        }
        // Both ends share a connected part, so only MAX_EXPANSIONS stops the search short of the goal.
        $path = $this->search($best[0], $best[1]);
        if ($path === null) {
            return false;
        }
        $points = [[(int) round($fromX), (int) round($fromY)]];
        foreach ($path['nodes'] as $node) {
            if ($this->frame[$node] === $frame) {
                $points[] = [(int) round($this->x[$node]), (int) round($this->y[$node])];
            }
        }
        $points[] = [(int) round($toX), (int) round($toY)];

        return ['length' => $best[2] + $path['cost'] + $best[3], 'points' => self::thinned($points)];
    }

    /**
     * Returns the SNAP_CANDIDATES nodes of a frame nearest to a point, each with its distance, nearest first.
     *
     * @return list<array{0: int, 1: float}>
     */
    private function nearest(int|string $frame, float $x, float $y): array
    {
        $found = [];
        foreach ($this->nodesByFrame[$frame] ?? [] as $node) {
            $found[$node] = hypot($this->x[$node] - $x, $this->y[$node] - $y);
        }
        asort($found);
        $nearest = [];
        foreach (array_slice($found, 0, self::SNAP_CANDIDATES, true) as $node => $distance) {
            $nearest[] = [$node, $distance];
        }

        return $nearest;
    }

    /**
     * Runs A* from one node to another and returns the nodes on the way and the cost, or null past MAX_EXPANSIONS.
     *
     * The heuristic is the straight distance to the goal for a node in the
     * goal's frame and zero elsewhere. A door into a cave can make a route
     * shorter than that straight line, so a node is opened again whenever a
     * cheaper way to it turns up.
     *
     * @return array{nodes: list<int>, cost: float}|null
     */
    private function search(int $start, int $goal): ?array
    {
        $cost = [$start => 0.0];
        $previous = [];
        $open = new SplPriorityQueue();
        $open->setExtractFlags(SplPriorityQueue::EXTR_BOTH);
        $open->insert($start, 0.0);
        $goalFrame = $this->frame[$goal];
        for ($expansions = 0; !$open->isEmpty(); $expansions++) {
            if ($expansions > self::MAX_EXPANSIONS) {
                return null;
            }
            ['data' => $node, 'priority' => $priority] = $open->extract();
            if ($node === $goal) {
                break;
            }
            $here = $cost[$node];
            // A stale entry: the node was reached more cheaply after it was queued.
            if (-$priority > $here + $this->estimate($node, $goal, $goalFrame) + 0.001) {
                continue;
            }
            foreach ($this->neighbours[$node] as $next) {
                $step = $this->frame[$next] === $this->frame[$node] ? $this->distance($node, $next) : self::DOOR_COST;
                $through = $here + $step;
                if ($through < ($cost[$next] ?? INF)) {
                    $cost[$next] = $through;
                    $previous[$next] = $node;
                    $open->insert($next, -($through + $this->estimate($next, $goal, $goalFrame)));
                }
            }
        }
        if (!isset($cost[$goal])) {
            return null;
        }
        $nodes = [$goal];
        for ($node = $goal; $node !== $start; $node = $previous[$node]) {
            $nodes[] = $previous[$node];
        }

        return ['nodes' => array_reverse($nodes), 'cost' => $cost[$goal]];
    }

    /**
     * Returns the straight distance from a node to the goal when both are in the goal's frame, else zero.
     */
    private function estimate(int $node, int $goal, int|string $goalFrame): float
    {
        return $this->frame[$node] === $goalFrame ? $this->distance($node, $goal) : 0.0;
    }

    /**
     * Returns the distance between two nodes' centres.
     */
    private function distance(int $a, int $b): float
    {
        return sqrt(($this->x[$a] - $this->x[$b]) ** 2 + ($this->y[$a] - $this->y[$b]) ** 2 + ($this->z[$a] - $this->z[$b]) ** 2);
    }

    /**
     * Gives each node the number of its connected part of the graph, so route() only pairs ends that can reach each other.
     */
    private function labelComponents(): void
    {
        $label = 0;
        foreach (array_keys($this->frame) as $first) {
            if (isset($this->component[$first])) {
                continue;
            }
            $this->component[$first] = $label;
            $stack = [$first];
            while ($stack !== []) {
                $node = array_pop($stack);
                foreach ($this->neighbours[$node] as $next) {
                    if (!isset($this->component[$next])) {
                        $this->component[$next] = $label;
                        $stack[] = $next;
                    }
                }
            }
            $label++;
        }
    }

    /**
     * Keeps at most MAX_POINTS points of a line, evenly spaced, always with both ends.
     *
     * @param list<array{0: int, 1: int}> $points
     * @return list<array{0: int, 1: int}>
     */
    private static function thinned(array $points): array
    {
        $count = count($points);
        if ($count <= self::MAX_POINTS) {
            return $points;
        }
        $kept = [];
        for ($slot = 0; $slot < self::MAX_POINTS; $slot++) {
            $kept[] = $points[(int) round($slot * ($count - 1) / (self::MAX_POINTS - 1))];
        }

        return $kept;
    }
}
