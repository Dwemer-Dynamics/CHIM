<?php

/**
 * Maps one stored identity of a final action offer for a single NPC on a single turn.
 *
 * Rows are written only by ActionOfferCaptureDAO. The release schema
 * creates the table, its checks and the request and playthrough deletes.
 * The offers document is action ids, owners and selector modes.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_action_offer_capture')]
#[ORM\UniqueConstraint(name: 'core_action_offer_capture_actor', columns: ['request_id', 'character_id', 'surface'])]
class AbstractActionOfferCapture
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'request_id', type: 'text')]
    protected string $requestId;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(name: 'session_id', type: 'guid')]
    protected string $sessionId;

    #[ORM\Column(name: 'owner_rid', type: 'text')]
    protected string $ownerRid;

    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    #[ORM\Column(type: 'text')]
    protected string $surface;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $offers;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    /** The action the model named when the resolver ran and nothing was sent; null otherwise. */
    #[ORM\Column(name: 'unfulfilled_intent', type: 'text', nullable: true)]
    protected ?string $unfulfilledIntent = null;
}
