<?php

/**
 * Maps one merchant of the Background Life catalog: its game reference, place, vendor terms and the goods it held when last read.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_bgl_merchant')]
#[ORM\UniqueConstraint(name: 'core_bgl_merchant_ref', columns: ['playthrough_id', 'plugin', 'refid'])]
class AbstractBglMerchant
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    // The merchant's actor reference: plugin and local FormID, or an empty plugin and the rid of a runtime actor.
    #[ORM\Column(type: 'text')]
    protected string $plugin;

    #[ORM\Column(type: 'text')]
    protected string $refid;

    #[ORM\Column(type: 'text')]
    protected string $name;

    // Set once CHIM knows the merchant (registered for a deal, or already an NPC).
    #[ORM\Column(name: 'character_id', type: 'integer', nullable: true)]
    protected ?int $characterId = null;

    // The catalog location of the merchant's editor location; null when the catalog does not know it.
    #[ORM\Column(name: 'location_id', type: 'bigint', nullable: true)]
    protected ?int $locationId = null;

    #[ORM\Column(name: 'faction_name', type: 'text', nullable: true)]
    protected ?string $factionName = null;

    #[ORM\Column(name: 'hours_start', type: 'integer', nullable: true)]
    protected ?int $hoursStart = null;

    #[ORM\Column(name: 'hours_end', type: 'integer', nullable: true)]
    protected ?int $hoursEnd = null;

    #[ORM\Column(name: 'buys_stolen', type: 'boolean')]
    protected bool $buysStolen = false;

    #[ORM\Column(name: 'buys_non_stolen', type: 'boolean')]
    protected bool $buysNonStolen = true;

    // The goods it held when last read, the most valuable first: name, count and value (plugin and baseid when known);
    // rows stored before counts were kept hold names only. Null until read once.
    /** @var list<array<string, mixed>|string>|null */
    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $goods = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    protected ?int $gold = null;

    #[ORM\Column(name: 'goods_gamets', type: 'bigint', nullable: true)]
    protected ?int $goodsGamets = null;

    // When the game last listed it (bgl.merchant.list).
    #[ORM\Column(name: 'listed_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $listedAt = null;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;
}
