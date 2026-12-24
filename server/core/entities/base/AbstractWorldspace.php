<?php

/**
 * Stores one worldspace the game reported, and the map worldspace whose coordinates it shares.
 *
 * A worldspace is identified by its plugin and local FormID, like every other
 * game form, so it survives load-order changes. Walled cities (WhiterunWorld,
 * RiftenWorld...) use the map of their parent (Tamriel) and the same
 * coordinates, so positions in them can be compared with positions in Tamriel.
 * map_worldspace_id is computed by the server from parent_worldspace_id and
 * uses_parent_map; a worldspace that does not use its parent's map is its own
 * map.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_worldspace')]
#[ORM\UniqueConstraint(name: 'core_worldspace_form_idx', columns: ['plugin', 'baseid'])]
class AbstractWorldspace
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'worldspace_id', type: 'bigint')]
    protected ?int $worldspaceId = null;

    #[ORM\Column(type: 'string', length: 255)]
    protected string $plugin;

    #[ORM\Column(type: 'string', length: 8)]
    protected string $baseid;

    #[ORM\Column(name: 'editor_id', type: 'text', nullable: true)]
    protected ?string $editorId = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $name = null;

    #[ORM\Column(name: 'parent_plugin', type: 'string', length: 255, nullable: true)]
    protected ?string $parentPlugin = null;

    #[ORM\Column(name: 'parent_baseid', type: 'string', length: 8, nullable: true)]
    protected ?string $parentBaseid = null;

    #[ORM\Column(name: 'uses_parent_map', type: 'boolean', options: ['default' => false])]
    protected bool $usesParentMap = false;

    #[ORM\Column(name: 'map_worldspace_id', type: 'bigint', nullable: true)]
    protected ?int $mapWorldspaceId = null;

    /**
     * The terrain LOD settings the game reported: {"x0", "y0", "stride", "min_level", "max_level"}, or null.
     *
     * @var array<string, int>|null
     */
    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $lod = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /**
     * Returns the worldspace's database ID.
     */
    public function getWorldspaceId(): ?int
    {
        return $this->worldspaceId;
    }

    /**
     * Returns the canonical plugin name, such as skyrim.esm.
     */
    public function getPlugin(): string
    {
        return $this->plugin;
    }

    /**
     * Returns the FormID local to the plugin, such as 0000003C.
     */
    public function getBaseid(): string
    {
        return $this->baseid;
    }

    /**
     * Returns the editor ID, such as Tamriel, when the game reported it.
     */
    public function getEditorId(): ?string
    {
        return $this->editorId;
    }

    /**
     * Returns the full name, such as Skyrim, when it has one.
     */
    public function getName(): ?string
    {
        return $this->name;
    }

    /**
     * Returns the ID of the map worldspace whose coordinates this one uses, once computed.
     */
    public function getMapWorldspaceId(): ?int
    {
        return $this->mapWorldspaceId;
    }
}
