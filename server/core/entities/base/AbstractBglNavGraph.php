<?php

/**
 * Maps one navmesh graph the game uploaded for Background Life travel times, kept by its signature.
 *
 * plugins is the load order it was built from. frames lists each graph frame
 * as uploaded, {rid, interior}; BglRoutes resolves it through the load order
 * when it builds the graph's route finder. graph is the JSON text of the
 * nodes (flat [frame, x, y, z]) and edges (flat node pairs). last_seen_at is
 * when a game last reported it: the newest one is the one routes use.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_bgl_nav_graph')]
class AbstractBglNavGraph
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 16)]
    protected string $signature;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $plugins = [];

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $frames = [];

    #[ORM\Column(type: 'text')]
    protected string $graph;

    #[ORM\Column(name: 'node_count', type: 'integer')]
    protected int $nodeCount;

    #[ORM\Column(name: 'edge_count', type: 'integer')]
    protected int $edgeCount;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'last_seen_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $lastSeenAt;
}
