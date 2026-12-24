<?php

/**
 * Records which Oghma catalog package was imported, in the single row of core_oghma_catalog_state.
 *
 * The row exists from the migration on, with empty values until the first
 * import. The import writes catalog_version, the article and manifest
 * checksums, the row count and imported_at in the same transaction as the
 * articles, so a filled row always describes the articles in the database.
 * Every import and every change to authored additions locks this row first,
 * so they never run at the same time.
 *
 * Generic CRUD never exposes this row; catalog administration has a dedicated status/sync projection.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_oghma_catalog_state')]
class AbstractOghmaCatalogState
{
    #[ORM\Id]
    #[ORM\Column(type: 'smallint')]
    protected int $id = 1;

    #[ORM\Column(name: 'catalog_version', type: 'text', nullable: true)]
    protected ?string $catalogVersion = null;

    #[ORM\Column(name: 'articles_sha256', type: 'string', length: 64, nullable: true)]
    protected ?string $articlesSha256 = null;

    #[ORM\Column(name: 'manifest_sha256', type: 'string', length: 64, nullable: true)]
    protected ?string $manifestSha256 = null;

    #[ORM\Column(name: 'row_count', type: 'integer', nullable: true)]
    protected ?int $rowCount = null;

    #[ORM\Column(name: 'imported_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $importedAt = null;

    /** @var array<string, array<string, mixed>> Supplement packages by name. */
    #[ORM\Column(type: 'json', options: ['jsonb' => true, 'default' => '{}'])]
    protected array $supplements = [];

    /**
     * Returns the imported supplement packages by name, each with catalog_version, checksums, row_count and imported_at.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getSupplements(): array
    {
        return $this->supplements;
    }

    /**
     * Returns the ID of the single row.
     */
    public function getId(): int
    {
        return $this->id;
    }

    /**
     * Returns the imported catalog version, or null before the first import.
     */
    public function getCatalogVersion(): ?string
    {
        return $this->catalogVersion;
    }

    /**
     * Returns the SHA-256 of the imported articles file, or null before the first import.
     */
    public function getArticlesSha256(): ?string
    {
        return $this->articlesSha256;
    }

    /**
     * Returns the SHA-256 of the imported package manifest, or null before the first import.
     */
    public function getManifestSha256(): ?string
    {
        return $this->manifestSha256;
    }

    /**
     * Returns the number of articles in the imported package, or null before the first import.
     */
    public function getRowCount(): ?int
    {
        return $this->rowCount;
    }

    /**
     * Returns when the catalog was last imported, or null before the first import.
     */
    public function getImportedAt(): ?DateTimeImmutable
    {
        return $this->importedAt;
    }
}
