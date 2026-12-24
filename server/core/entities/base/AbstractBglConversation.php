<?php

/**
 * Maps one conversation Background Life simulated between a roster NPC and someone near it, or a merchant it traded with.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_bgl_conversation')]
#[ORM\Index(name: 'core_bgl_conversation_npc_idx', columns: ['playthrough_id', 'character_id', 'gamets'])]
#[ORM\Index(name: 'core_bgl_conversation_partner_idx', columns: ['playthrough_id', 'partner_character_id', 'gamets'])]
class AbstractBglConversation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(type: 'bigint')]
    protected int $gamets;

    // The roster NPC whose run or deal led to the conversation.
    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    // The other person, when CHIM knows it; null when its registration had not finished.
    #[ORM\Column(name: 'partner_character_id', type: 'integer', nullable: true)]
    protected ?int $partnerCharacterId = null;

    #[ORM\Column(name: 'partner_name', type: 'text')]
    protected string $partnerName;

    // The partner's actor reference (plugin and local FormID), so a pair is found again without a character_id.
    #[ORM\Column(name: 'partner_plugin', type: 'text', nullable: true)]
    protected ?string $partnerPlugin = null;

    #[ORM\Column(name: 'partner_refid', type: 'text', nullable: true)]
    protected ?string $partnerRefid = null;

    #[ORM\Column(name: 'location_id', type: 'bigint', nullable: true)]
    protected ?int $locationId = null;

    // stay: two people at the same place; trade: a deal with a merchant.
    #[ORM\Column(type: 'text')]
    protected string $kind;

    #[ORM\Column(name: 'ledger_id', type: 'bigint', nullable: true)]
    protected ?int $ledgerId = null;

    /** @var list<array{speaker: string, text: string}> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $lines = [];

    #[ORM\Column(type: 'text')]
    protected string $summary;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;
}
