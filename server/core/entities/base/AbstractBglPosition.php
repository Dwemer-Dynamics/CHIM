<?php

/**
 * Maps one position sample of a Background Life NPC: what the game reported, and the place the server resolved from it.
 *
 * The raw part (worldspace, cell, x/y/z, the actor's current location and
 * package) is stored as the game sent it, decoded to plugin + local FormID.
 * The resolved part (location_id, map position, confidence) is the server's
 * reading of it and can be recomputed. A sample belongs to one playthrough and
 * one game time, so loading an earlier save deletes the samples after it.
 * character_id is not a foreign key, so deleting an NPC is never blocked.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_bgl_position')]
#[ORM\Index(name: 'core_bgl_position_npc_idx', columns: ['playthrough_id', 'character_id', 'gamets'])]
class AbstractBglPosition
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    #[ORM\Column(type: 'bigint')]
    protected int $gamets;

    // package, request, rpc or predicted.
    #[ORM\Column(type: 'text')]
    protected string $source;

    #[ORM\Column(type: 'boolean')]
    protected bool $loaded = false;

    #[ORM\Column(type: 'boolean')]
    protected bool $interior = false;

    #[ORM\Column(name: 'worldspace_plugin', type: 'text', nullable: true)]
    protected ?string $worldspacePlugin = null;

    #[ORM\Column(name: 'worldspace_baseid', type: 'text', nullable: true)]
    protected ?string $worldspaceBaseid = null;

    #[ORM\Column(name: 'cell_plugin', type: 'text', nullable: true)]
    protected ?string $cellPlugin = null;

    #[ORM\Column(name: 'cell_baseid', type: 'text', nullable: true)]
    protected ?string $cellBaseid = null;

    #[ORM\Column(type: 'float')]
    protected float $x = 0.0;

    #[ORM\Column(type: 'float')]
    protected float $y = 0.0;

    #[ORM\Column(type: 'float')]
    protected float $z = 0.0;

    // The location the game said the actor is in, decoded; kept even when the catalog does not know it yet.
    #[ORM\Column(name: 'reported_location_plugin', type: 'text', nullable: true)]
    protected ?string $reportedLocationPlugin = null;

    #[ORM\Column(name: 'reported_location_baseid', type: 'text', nullable: true)]
    protected ?string $reportedLocationBaseid = null;

    // The package the actor runs: {rid, plugin, baseid, procedure, target_rid}; null when not reported.
    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $package = null;

    #[ORM\Column(name: 'location_id', type: 'bigint', nullable: true)]
    protected ?int $locationId = null;

    #[ORM\Column(name: 'map_worldspace_id', type: 'bigint', nullable: true)]
    protected ?int $mapWorldspaceId = null;

    #[ORM\Column(name: 'map_x', type: 'float', nullable: true)]
    protected ?float $mapX = null;

    #[ORM\Column(name: 'map_y', type: 'float', nullable: true)]
    protected ?float $mapY = null;

    // reported (the game named a known location), near (closest location within reach) or none.
    #[ORM\Column(type: 'text')]
    protected string $confidence = 'none';

    // Why the sample looks wrong (such as an impossible jump), or null; a flagged sample is kept.
    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $flag = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;
}
