<?php

/**
 * Provides persistence for the navmesh graphs the game uploads and the routes Background Life finds on them.
 *
 * A graph (core_bgl_nav_graph) is kept by its signature; the one a game
 * reported last is the one routes use. At most KEEP_GRAPHS graphs stay, so a
 * few load orders can take turns without uploading again. A route
 * (core_bgl_nav_route) is cached per graph and pair of catalog locations, also
 * when there is none; it goes with its graph.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class BglNavDAO
{
    // Graphs kept, the most recently reported first; older ones are deleted with their routes.
    public const KEEP_GRAPHS = 3;

    private static ?self $instance = null;

    /**
     * Creates a DAO connected to the shared EntityManager.
     */
    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Configures the shared DAO instance.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /**
     * Notes that a game reported the graph now; false when the server does not have it.
     */
    public static function touchGraph(string $signature): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'UPDATE core_bgl_nav_graph SET last_seen_at = NOW() WHERE signature = :signature',
            ['signature' => $signature]
        ) === 1;
    }

    /**
     * Stores a graph (or notes it seen again) and deletes the graphs past KEEP_GRAPHS, oldest reported first.
     *
     * @param array{signature: string, plugins: list<string>, frames: list<?array>, graph: string, node_count: int, edge_count: int} $row
     */
    public static function storeGraph(array $row): void
    {
        $connection = self::getInstance()->connection();
        $connection->transactional(static function (Connection $connection) use ($row): void {
            // The insert and the trim go together, so a failed trim never leaves more graphs than KEEP_GRAPHS.
            $connection->executeStatement(
                'INSERT INTO core_bgl_nav_graph (signature, plugins, frames, graph, node_count, edge_count, created_at, last_seen_at) '
                . 'VALUES (:signature, :plugins, :frames, :graph, :nodes, :edges, NOW(), NOW()) '
                . 'ON CONFLICT (signature) DO UPDATE SET last_seen_at = NOW()',
                [
                    'signature' => $row['signature'],
                    'plugins' => json_encode($row['plugins'], JSON_THROW_ON_ERROR),
                    'frames' => json_encode($row['frames'], JSON_THROW_ON_ERROR),
                    'graph' => $row['graph'],
                    'nodes' => $row['node_count'],
                    'edges' => $row['edge_count'],
                ]
            );
            $connection->executeStatement(
                'DELETE FROM core_bgl_nav_graph WHERE signature NOT IN '
                . '(SELECT signature FROM core_bgl_nav_graph ORDER BY last_seen_at DESC, signature LIMIT ' . self::KEEP_GRAPHS . ')'
            );
        });
    }

    /**
     * Returns the signature of the graph a game reported last, or null when the server has none.
     */
    public static function findNewestSignature(): ?string
    {
        $signature = self::getInstance()->connection()->fetchOne(
            'SELECT signature FROM core_bgl_nav_graph ORDER BY last_seen_at DESC, signature LIMIT 1'
        );

        return is_string($signature) ? $signature : null;
    }

    /**
     * Returns one graph's frames and its graph text, or null when the server does not have it.
     *
     * @return array{signature: string, frames: list<?array>, graph: string}|null
     */
    public static function findGraph(string $signature): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT signature, frames, graph FROM core_bgl_nav_graph WHERE signature = :signature',
            ['signature' => $signature]
        );
        if ($row === false) {
            return null;
        }

        return ['signature' => (string) $row['signature'], 'frames' => json_decode((string) $row['frames'], true, 8, JSON_THROW_ON_ERROR),
            'graph' => (string) $row['graph']];
    }

    /**
     * Returns the cached route between two locations on one graph, or null when it was never looked for.
     *
     * @return array{ends: list<float|int|string>, length: ?float, points: ?list<array{0: int, 1: int}>}|null
     */
    public static function findRoute(string $signature, int $fromLocationId, int $toLocationId): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT ends, length, points FROM core_bgl_nav_route WHERE signature = :signature AND from_location_id = :from AND to_location_id = :to',
            ['signature' => $signature, 'from' => $fromLocationId, 'to' => $toLocationId]
        );
        if ($row === false) {
            return null;
        }

        return [
            'ends' => json_decode((string) $row['ends'], true, 4, JSON_THROW_ON_ERROR),
            'length' => $row['length'] === null ? null : (float) $row['length'],
            'points' => $row['points'] === null ? null : json_decode((string) $row['points'], true, 4, JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Stores the route between two locations on one graph, replacing the one cached before. A graph deleted meanwhile stores nothing.
     *
     * @param list<float|int|string> $ends
     * @param list<array{0: int, 1: int}>|null $points
     */
    public static function storeRoute(string $signature, int $fromLocationId, int $toLocationId, array $ends, ?float $length, ?array $points): void
    {
        self::getInstance()->connection()->executeStatement(
            'INSERT INTO core_bgl_nav_route (signature, from_location_id, to_location_id, ends, length, points, created_at) '
            . 'SELECT :signature, :from, :to, :ends, :length, :points, NOW() WHERE EXISTS '
            . '(SELECT 1 FROM core_bgl_nav_graph WHERE signature = :signature) '
            . 'ON CONFLICT (signature, from_location_id, to_location_id) DO UPDATE SET ends = EXCLUDED.ends, length = EXCLUDED.length, '
            . 'points = EXCLUDED.points, created_at = EXCLUDED.created_at',
            [
                'signature' => $signature,
                'from' => $fromLocationId,
                'to' => $toLocationId,
                'ends' => json_encode($ends, JSON_THROW_ON_ERROR),
                'length' => $length,
                'points' => $points === null ? null : json_encode($points, JSON_THROW_ON_ERROR),
            ]
        );
    }

    /**
     * Deletes every cached route, on every graph, and returns how many there were.
     */
    public static function deleteRoutes(): int
    {
        return (int) self::getInstance()->connection()->executeStatement('DELETE FROM core_bgl_nav_route');
    }

    /**
     * Returns the shared Doctrine connection.
     */
    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    /**
     * Returns the configured DAO.
     */
    private static function getInstance(): self
    {
        return self::$instance ?? throw new LogicException('Database::boot() must be called before using the navmesh graph.');
    }
}
