<?php

/**
 * Maps one letter between an NPC and the player, in either direction; letters are not books.
 *
 * A null author or recipient is the player. delivery is stored, delivered or
 * read. The courier's progress is kept in core_bgl_letter_courier_receipt,
 * so it follows saves and loads. A letter becomes a memory shared by its
 * author and recipient; one from the player only once the NPC received it.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_bgl_letter')]
#[ORM\Index(name: 'core_bgl_letter_time_idx', columns: ['playthrough_id', 'gamets'])]
class AbstractBglLetter
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(type: 'bigint')]
    protected int $gamets;

    #[ORM\Column(name: 'author_character_id', type: 'integer', nullable: true)]
    protected ?int $authorCharacterId = null;

    #[ORM\Column(name: 'recipient_character_id', type: 'integer', nullable: true)]
    protected ?int $recipientCharacterId = null;

    #[ORM\Column(type: 'text')]
    protected string $title;

    #[ORM\Column(type: 'text')]
    protected string $body;

    #[ORM\Column(type: 'text')]
    protected string $delivery;

    #[ORM\Column(name: 'run_id', type: 'bigint', nullable: true)]
    protected ?int $runId = null;

    // The letter this one answers, in either direction; null when it answers none.
    #[ORM\Column(name: 'in_reply_to', type: 'bigint', nullable: true)]
    protected ?int $inReplyTo = null;

    // The courier fee in gold a letter from the player costs; 0 for a letter from an NPC.
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    protected int $fee = 0;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;
}
