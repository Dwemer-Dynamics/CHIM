<?php

/**
 * Records the last complete location export from the game: when it finished, which export it was and the plugins loaded then.
 *
 * One row (id 1), absent until the first export that reached its final
 * batch. load_order_fingerprint is a SHA-256 of the sorted names of the
 * plugins the manifest had loaded; the game asks whether the current manifest
 * still matches it (LocationManager::syncStatus()) and exports again when it
 * does not.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_location_catalog_state')]
class AbstractLocationCatalogState
{
    #[ORM\Id]
    #[ORM\Column(type: 'smallint')]
    protected int $id = 1;

    #[ORM\Column(name: 'export_id', type: 'text', nullable: true)]
    protected ?string $exportId = null;

    #[ORM\Column(name: 'load_order_fingerprint', type: 'string', length: 64, nullable: true)]
    protected ?string $loadOrderFingerprint = null;

    #[ORM\Column(name: 'game_locations', type: 'integer', options: ['default' => 0])]
    protected int $gameLocations = 0;

    #[ORM\Column(name: 'last_full_export_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $lastFullExportAt = null;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /**
     * Returns the fingerprint of the plugins loaded when the last complete export finished.
     */
    public function getLoadOrderFingerprint(): ?string
    {
        return $this->loadOrderFingerprint;
    }
}
