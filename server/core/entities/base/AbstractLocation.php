<?php

/**
 * Stores one location of the catalog: a game BGSLocation, a curated sub-area or a player's own place.
 *
 * kind says which:
 *
 * - "game": a BGSLocation sent by the DLL export. plugin and baseid identify
 *   it and are unique among game rows only (partial unique index).
 * - "curated": a sub-area created by hand, placed by coordinates.
 * - "player": a place the player created; it belongs to one playthrough.
 *
 * Curated and player rows have no plugin/baseid and may share their parent with other rows.
 * parent_plugin/parent_baseid keep the parent as the
 * game reported it, so the link (parent_location_id) can be made when the
 * parent arrives later. map_worldspace_id, map_x and map_y are the global
 * position computed by the LocationManager from the markers or the hierarchy;
 * position_source says where it came from. Runtime IDs are never an identity:
 * last_seen_rid is kept for tracing only. updated_at is also the revision the
 * location editor compares: every change of a named place's name or radius
 * moves it strictly forward, even within one microsecond.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_location')]
#[ORM\UniqueConstraint(name: 'core_location_game_form_idx', columns: ['plugin', 'baseid'], options: ['where' => "kind = 'game'"])]
#[ORM\Index(name: 'core_location_parent_idx', columns: ['parent_location_id'])]
#[ORM\Index(name: 'core_location_parent_form_idx', columns: ['parent_plugin', 'parent_baseid'])]
class AbstractLocation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'location_id', type: 'bigint')]
    protected ?int $locationId = null;

    #[ORM\Column(type: 'string', length: 16)]
    protected string $kind;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    protected ?string $plugin = null;

    #[ORM\Column(type: 'string', length: 8, nullable: true)]
    protected ?string $baseid = null;

    #[ORM\Column(type: 'text')]
    protected string $name;

    #[ORM\Column(name: 'editor_id', type: 'text', nullable: true)]
    protected ?string $editorId = null;

    #[ORM\Column(name: 'parent_location_id', type: 'bigint', nullable: true)]
    protected ?int $parentLocationId = null;

    #[ORM\Column(name: 'parent_plugin', type: 'string', length: 255, nullable: true)]
    protected ?string $parentPlugin = null;

    #[ORM\Column(name: 'parent_baseid', type: 'string', length: 8, nullable: true)]
    protected ?string $parentBaseid = null;

    #[ORM\Column(name: 'hold_location_id', type: 'bigint', nullable: true)]
    protected ?int $holdLocationId = null;

    /** @var list<string> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true, 'default' => '[]'])]
    protected array $keywords = [];

    /** @var list<string> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true, 'default' => '[]'])]
    protected array $tags = [];

    #[ORM\Column(name: 'map_worldspace_id', type: 'bigint', nullable: true)]
    protected ?int $mapWorldspaceId = null;

    #[ORM\Column(name: 'map_x', type: 'float', nullable: true)]
    protected ?float $mapX = null;

    #[ORM\Column(name: 'map_y', type: 'float', nullable: true)]
    protected ?float $mapY = null;

    #[ORM\Column(name: 'position_source', type: 'string', length: 32, options: ['default' => 'none'])]
    protected string $positionSource = 'none';

    #[ORM\Column(type: 'float', nullable: true)]
    protected ?float $radius = null;

    #[ORM\Column(type: 'string', length: 32)]
    protected string $source;

    #[ORM\Column(name: 'playthrough_id', type: 'guid', nullable: true)]
    protected ?string $playthroughId = null;

    #[ORM\Column(name: 'last_seen_rid', type: 'string', length: 8, nullable: true)]
    protected ?string $lastSeenRid = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /**
     * Returns the stable location ID.
     */
    public function getLocationId(): ?int
    {
        return $this->locationId;
    }

    /**
     * Returns game, curated or player.
     */
    public function getKind(): string
    {
        return $this->kind;
    }

    /**
     * Returns the canonical plugin of a game row, null for other kinds.
     */
    public function getPlugin(): ?string
    {
        return $this->plugin;
    }

    /**
     * Returns the local FormID of a game row, null for other kinds.
     */
    public function getBaseid(): ?string
    {
        return $this->baseid;
    }

    /**
     * Returns the location's name.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Returns the editor ID, when the game reported it.
     */
    public function getEditorId(): ?string
    {
        return $this->editorId;
    }

    /**
     * Returns the parent location's ID, once the parent is known.
     */
    public function getParentLocationId(): ?int
    {
        return $this->parentLocationId;
    }

    /**
     * Returns the ID of the first hold the location belongs to, itself included.
     */
    public function getHoldLocationId(): ?int
    {
        return $this->holdLocationId;
    }

    /**
     * Returns the keyword editor IDs the game reported, such as LocTypeDungeon.
     *
     * @return list<string>
     */
    public function getKeywords(): array
    {
        return $this->keywords;
    }

    /**
     * Returns the tags derived from the keywords, such as Dungeon.
     *
     * @return list<string>
     */
    public function getTags(): array
    {
        return $this->tags;
    }

    /**
     * Returns the map worldspace of the global position, or null without one.
     */
    public function getMapWorldspaceId(): ?int
    {
        return $this->mapWorldspaceId;
    }

    /**
     * Returns the global X coordinate, or null without a position.
     */
    public function getMapX(): ?float
    {
        return $this->mapX;
    }

    /**
     * Returns the global Y coordinate, or null without a position.
     */
    public function getMapY(): ?float
    {
        return $this->mapY;
    }

    /**
     * Returns where the global position came from, such as map_marker or parent.
     */
    public function getPositionSource(): string
    {
        return $this->positionSource;
    }

    /**
     * Returns the playthrough of a player row, null for rows every playthrough shares.
     */
    public function getPlaythroughId(): ?string
    {
        return $this->playthroughId;
    }
}
