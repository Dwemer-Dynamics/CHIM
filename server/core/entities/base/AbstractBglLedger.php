<?php

/**
 * Maps one movement of items or gold a Background Life NPC proposed: work for gold or a sale at the market.
 *
 * status is simulated (checked and accepted, but nothing changed in the
 * game) or refused, with the reason in refusal. Prices and amounts are set by
 * the server, never by the model. A row belongs to the timeline: loading an
 * earlier save deletes the rows after it.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_bgl_ledger')]
#[ORM\Index(name: 'core_bgl_ledger_npc_idx', columns: ['playthrough_id', 'character_id', 'gamets'])]
class AbstractBglLedger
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

    #[ORM\Column(name: 'run_id', type: 'bigint', nullable: true)]
    protected ?int $runId = null;

    #[ORM\Column(type: 'text')]
    protected string $action;

    #[ORM\Column(type: 'text')]
    protected string $status;

    #[ORM\Column(type: 'text', options: ['default' => 'market'])]
    protected string $counterpart = 'market';

    #[ORM\Column(name: 'item_name', type: 'text', nullable: true)]
    protected ?string $itemName = null;

    #[ORM\Column(name: 'item_rid', type: 'text', nullable: true)]
    protected ?string $itemRid = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    protected ?int $count = null;

    #[ORM\Column(name: 'unit_price', type: 'integer', nullable: true)]
    protected ?int $unitPrice = null;

    #[ORM\Column(name: 'gold_delta', type: 'integer', options: ['default' => 0])]
    protected int $goldDelta = 0;

    #[ORM\Column(name: 'gold_before', type: 'integer', nullable: true)]
    protected ?int $goldBefore = null;

    #[ORM\Column(name: 'item_count_before', type: 'integer', nullable: true)]
    protected ?int $itemCountBefore = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $reason = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $refusal = null;

    #[ORM\Column(name: 'merchant_character_id', type: 'integer', nullable: true)]
    protected ?int $merchantCharacterId = null;

    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $transfer = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;
}
