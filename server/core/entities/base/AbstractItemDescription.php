<?php

/**
 * Stores one supplied item description: what a base object of a plugin looks like, from the pinned catalog package.
 *
 * Rows are shared by every NPC and playthrough. The explicit catalog import
 * writes the package text exactly as the package gives it; authored text lives
 * in core_item_description_custom under the same key, and so does the text
 * ItemVision generates for a key no catalog covers; nothing else writes this
 * table. plugin is the canonical plugin name (as core_game_files stores it)
 * and baseid the FormID local to that plugin; reported_plugin keeps the name
 * as the package wrote it. row_sha256 is the package checksum of the row, so
 * a later import can tell which rows changed.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_item_description')]
class AbstractItemDescription
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 255)]
    protected string $plugin;

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 8)]
    protected string $baseid;

    #[ORM\Column(name: 'reported_plugin', type: 'text')]
    protected string $reportedPlugin;

    #[ORM\Column(type: 'text')]
    protected string $name;

    #[ORM\Column(type: 'text')]
    protected string $description;

    // Pipe-separated tags the catalog gives the item, such as "alcohol"; empty for most items.
    #[ORM\Column(type: 'text', options: ['default' => ''])]
    protected string $tags = '';

    #[ORM\Column(name: 'catalog_version', type: 'text')]
    protected string $catalogVersion;

    #[ORM\Column(name: 'row_sha256', type: 'string', length: 64)]
    protected string $rowSha256;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME, options: ['default' => new CurrentTimestamp()])]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME, options: ['default' => new CurrentTimestamp()])]
    protected DateTimeImmutable $updatedAt;

    /**
     * Returns the canonical plugin name, such as skyrim.esm.
     */
    public function getPlugin(): string
    {
        return $this->plugin;
    }

    /**
     * Returns the FormID local to the plugin, such as 00012EB7.
     */
    public function getBaseid(): string
    {
        return $this->baseid;
    }

    /**
     * Returns the plugin name as the package wrote it, such as Skyrim.esm.
     */
    public function getReportedPlugin(): string
    {
        return $this->reportedPlugin;
    }

    /**
     * Returns the object's name in the package; prompts use the name the game reports instead.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Returns the supplied description text.
     */
    public function getDescription(): string
    {
        return $this->description;
    }

    /**
     * Returns the catalog version that last wrote the row.
     */
    public function getCatalogVersion(): string
    {
        return $this->catalogVersion;
    }

    /**
     * Returns the package checksum of the row.
     */
    public function getRowSha256(): string
    {
        return $this->rowSha256;
    }
}
