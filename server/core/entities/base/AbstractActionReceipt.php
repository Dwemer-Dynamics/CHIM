<?php

/**
 * Maps one terminal report of a marked dialogue.action message.
 *
 * The row's primary key is the queue message it reports, and the database
 * removes the row when that message is deleted. ActionDefinitions::receiptActions() defines
 * the allowed actions. The database checks their format.
 * Application code writes rows through ActionReceiptDAO, not through this mapping.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_action_receipt')]
class AbstractActionReceipt
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: AbstractQueuedMessage::class)]
    #[ORM\JoinColumn(name: 'action_message_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    protected AbstractQueuedMessage $message;

    #[ORM\Column(name: 'origin_request_id', type: 'text')]
    protected string $originRequestId;

    #[ORM\Column(name: 'chain_id', type: 'guid')]
    protected string $chainId;

    #[ORM\Column(name: 'session_id', type: 'guid')]
    protected string $sessionId;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(name: 'owner_rid', type: 'text')]
    protected string $ownerRid;

    // Null only for a narrator action, which has no NPC.
    #[ORM\Column(name: 'character_id', type: 'integer', nullable: true)]
    protected ?int $characterId;

    #[ORM\Column(type: 'text')]
    protected string $action;

    #[ORM\Column(type: 'text')]
    protected string $outcome;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $reason = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;
}
