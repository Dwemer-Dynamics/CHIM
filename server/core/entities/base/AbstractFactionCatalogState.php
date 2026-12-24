<?php

/**
 * Records the last complete faction export from the game: when it finished, which export it was and the plugins loaded then.
 *
 * One row (id 1), absent until the first export that reached its final
 * batch. load_order_fingerprint is a SHA-256 of the sorted names of the
 * plugins the manifest had loaded; the game asks whether the current manifest
 * still matches it (FactionExport::syncStatus()) and exports again when it
 * does not.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_faction_catalog_state')]
class AbstractFactionCatalogState
{
    #[ORM\Id]
    #[ORM\Column(type: 'smallint')]
    protected int $id = 1;

    #[ORM\Column(name: 'export_id', type: 'text', nullable: true)]
    protected ?string $exportId = null;

    #[ORM\Column(name: 'load_order_fingerprint', type: 'string', length: 64, nullable: true)]
    protected ?string $loadOrderFingerprint = null;

    #[ORM\Column(name: 'game_factions', type: 'integer', options: ['default' => 0])]
    protected int $gameFactions = 0;

    #[ORM\Column(name: 'last_full_export_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $lastFullExportAt = null;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;
}
