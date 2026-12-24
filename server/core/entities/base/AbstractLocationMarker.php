<?php

/**
 * Stores one marker reference of a location, as the game reported it.
 *
 * marker_type is one of the BGSLocationRefType special refs the LocationManager
 * uses (location_center, inside_entrance, boss_treasure, outside_entrance,
 * map_marker), the location's own world_marker / horse_marker, or an
 * outside_door: a load door outside that leads into one of its interiors. The reference
 * is kept by plugin and local FormID; its cell, worldspace and position are kept
 * as sent, so the global position can be computed again when the rules change.
 * A marker in an interior has a cell and no worldspace.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_location_marker')]
#[ORM\UniqueConstraint(name: 'core_location_marker_ref_idx', columns: ['location_id', 'marker_type', 'plugin', 'baseid'])]
class AbstractLocationMarker
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'location_id', type: 'bigint')]
    protected int $locationId;

    #[ORM\Column(name: 'marker_type', type: 'string', length: 32)]
    protected string $markerType;

    #[ORM\Column(type: 'string', length: 255)]
    protected string $plugin;

    #[ORM\Column(type: 'string', length: 8)]
    protected string $baseid;

    #[ORM\Column(name: 'cell_plugin', type: 'string', length: 255, nullable: true)]
    protected ?string $cellPlugin = null;

    #[ORM\Column(name: 'cell_baseid', type: 'string', length: 8, nullable: true)]
    protected ?string $cellBaseid = null;

    #[ORM\Column(type: 'boolean', nullable: true)]
    protected ?bool $interior = null;

    #[ORM\Column(name: 'worldspace_id', type: 'bigint', nullable: true)]
    protected ?int $worldspaceId = null;

    #[ORM\Column(type: 'float', nullable: true)]
    protected ?float $x = null;

    #[ORM\Column(type: 'float', nullable: true)]
    protected ?float $y = null;

    #[ORM\Column(type: 'float', nullable: true)]
    protected ?float $z = null;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    protected bool $disabled = false;

    /** The game's map icon (MARKER_TYPE) of a map marker, when the game sent one. */
    #[ORM\Column(name: 'map_icon', type: 'smallint', nullable: true)]
    protected ?int $mapIcon = null;

    /**
     * Returns the marker type, such as map_marker.
     */
    public function getMarkerType(): string
    {
        return $this->markerType;
    }

    /**
     * Returns the canonical plugin of the reference.
     */
    public function getPlugin(): string
    {
        return $this->plugin;
    }

    /**
     * Returns the local FormID of the reference.
     */
    public function getBaseid(): string
    {
        return $this->baseid;
    }
}
