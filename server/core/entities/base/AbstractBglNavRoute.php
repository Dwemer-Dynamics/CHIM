<?php

/**
 * Maps one route found on a navmesh graph between two catalog locations, or the finding that there is none.
 *
 * ends holds the map points the route was found for: [worldspace, from x,
 * from y, to x, to y]; a location whose map position moved since is routed
 * again. length is in game units, null when the graph joins no nodes near
 * both points. points is the route's line on the map, [[x, y], ...].
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_bgl_nav_route')]
class AbstractBglNavRoute
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 16)]
    protected string $signature;

    #[ORM\Id]
    #[ORM\Column(name: 'from_location_id', type: 'bigint')]
    protected int $fromLocationId;

    #[ORM\Id]
    #[ORM\Column(name: 'to_location_id', type: 'bigint')]
    protected int $toLocationId;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $ends = [];

    #[ORM\Column(type: 'float', nullable: true)]
    protected ?float $length = null;

    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $points = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;
}
