<?php

/**
 * Maps core_npc_sentiment_snapshot: the sentiment vector, labels and engine state of one directed pair.
 *
 * The sentiments worker appends a row after each run that read new events for a pair, and SentimentSeeds writes the
 * NPC -> NPC start rows from bio seeds; the newest surviving row is the current state. NpcSentimentDAO writes and reads the rows with DBAL; the mapping is read-only and declares
 * columns only, so the foreign keys (ON DELETE CASCADE from the cursor event and diary) and the CHECKs stay owned
 * by the release baseline in core/dbmanager/schema, which test schemas run.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_npc_sentiment_snapshot')]
#[ORM\Index(name: 'core_npc_sentiment_snapshot_pair_idx', columns: ['playthrough_id', 'source_character_id', 'target_kind', 'target_character_id', 'id'])]
#[ORM\Index(name: 'core_npc_sentiment_snapshot_event_idx', columns: ['cursor_event_id'])]
#[ORM\Index(name: 'core_npc_sentiment_snapshot_diary_idx', columns: ['cursor_diary_id'])]
#[ORM\Index(name: 'core_npc_sentiment_snapshot_source_idx', columns: ['source_character_id'])]
class AbstractNpcSentimentSnapshot
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    // The NPC whose feelings these are.
    #[ORM\Column(name: 'source_character_id', type: 'integer')]
    protected int $sourceCharacterId;

    // 'player', or 'npc' with target_character_id (Phase 2).
    #[ORM\Column(name: 'target_kind', type: 'text')]
    protected string $targetKind;

    #[ORM\Column(name: 'target_character_id', type: 'integer', nullable: true)]
    protected ?int $targetCharacterId = null;

    #[ORM\Column(name: 'cursor_gamets', type: 'bigint')]
    protected int $cursorGamets;

    #[ORM\Column(name: 'cursor_gametm', type: 'bigint', options: ['default' => 0])]
    protected int $cursorGametm = 0;

    #[ORM\Column(name: 'cursor_event_id', type: 'bigint', nullable: true)]
    protected ?int $cursorEventId = null;

    #[ORM\Column(name: 'cursor_diary_id', type: 'bigint', nullable: true)]
    protected ?int $cursorDiaryId = null;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $state;

    /** @var array<string, int> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $vector;

    /** @var list<array<string, mixed>> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $labels;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    protected int $evaluations = 0;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME, insertable: false, updatable: false, options: ['default' => 'now()'])]
    protected DateTimeImmutable $createdAt;
}
