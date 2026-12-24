<?php

/**
 * Maps core_npc_sentiment_recalculation: a pending recalculation of one directed sentiment pair.
 *
 * NpcSentimentRecalculationDAO writes and reads the rows with DBAL; the mapping is read-only and declares columns
 * only, so the foreign keys (ON DELETE SET NULL from the cursor event and diary), the expression index and the
 * CHECKs stay owned by the release baseline in core/dbmanager/schema, which test schemas run.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_npc_sentiment_recalculation')]
#[ORM\Index(name: 'core_npc_sentiment_recalculation_event_idx', columns: ['cursor_event_id'])]
#[ORM\Index(name: 'core_npc_sentiment_recalculation_diary_idx', columns: ['cursor_diary_id'])]
#[ORM\Index(name: 'core_npc_sentiment_recalculation_source_idx', columns: ['source_character_id'])]
class AbstractNpcSentimentRecalculation
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(name: 'source_character_id', type: 'integer')]
    protected int $sourceCharacterId;

    #[ORM\Column(name: 'target_kind', type: 'text')]
    protected string $targetKind;

    #[ORM\Column(name: 'target_character_id', type: 'integer', nullable: true)]
    protected ?int $targetCharacterId = null;

    #[ORM\Column(name: 'cursor_event_id', type: 'bigint', nullable: true)]
    protected ?int $cursorEventId = null;

    #[ORM\Column(name: 'cursor_diary_id', type: 'bigint', nullable: true)]
    protected ?int $cursorDiaryId = null;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $state;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    protected int $evaluations = 0;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    protected int $requests = 0;

    #[ORM\Column(name: 'estimated_evaluations', type: 'integer', nullable: true)]
    protected ?int $estimatedEvaluations = null;

    #[ORM\Column(name: 'estimated_requests', type: 'integer', nullable: true)]
    protected ?int $estimatedRequests = null;

    #[ORM\Column(name: 'requested_at', type: PreciseDateTimeType::NAME, insertable: false, updatable: false, options: ['default' => 'now()'])]
    protected DateTimeImmutable $requestedAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME, insertable: false, updatable: false, options: ['default' => 'now()'])]
    protected DateTimeImmutable $updatedAt;
}
