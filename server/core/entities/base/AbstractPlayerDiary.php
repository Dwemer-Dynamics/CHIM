<?php

/**
 * Maps one Player diary entry: a private first-person entry the player's character wrote, by hand or after a sleep or a wait.
 *
 * Rows are written only by PlayerDiaryDAO's SQL, so the mapping is
 * read-only. The table's checks and keys are defined in the release schema and described in managers/Diary/PLAYER.md; it is
 * kept apart from NPC diaries and never becomes a memory.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_player_diary')]
#[ORM\UniqueConstraint(name: 'core_player_diary_scope_key', columns: ['playthrough_id', 'scope_key'])]
#[ORM\UniqueConstraint(name: 'core_player_diary_operation_key', columns: ['operation_id'])]
#[ORM\Index(name: 'core_player_diary_read_idx', columns: ['playthrough_id', 'status', 'gamets', 'gametm', 'id'])]
#[ORM\Index(name: 'core_player_diary_last_event_idx', columns: ['last_event_id'])]
#[ORM\Index(name: 'core_player_diary_trigger_event_idx', columns: ['trigger_event_id'])]
class AbstractPlayerDiary
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(name: 'scope_key', type: 'text')]
    protected string $scopeKey;

    #[ORM\Column(name: 'trigger_kind', type: 'text')]
    protected string $triggerKind;

    #[ORM\Column(name: 'trigger_event_id', type: 'bigint', nullable: true)]
    protected ?int $triggerEventId = null;

    #[ORM\Column(name: 'operation_id', type: 'guid')]
    protected string $operationId;

    #[ORM\Column(type: 'text')]
    protected string $status;

    #[ORM\Column(name: 'settings_revision', type: 'bigint')]
    protected int $settingsRevision;

    #[ORM\Column(name: 'connector_id', type: 'integer', nullable: true)]
    protected ?int $connectorId = null;

    #[ORM\Column(name: 'source_digest', type: 'string', length: 64, options: ['fixed' => true])]
    protected string $sourceDigest;

    #[ORM\Column(name: 'source_event_ids', type: 'json', options: ['jsonb' => true])]
    protected array $sourceEventIds = [];

    #[ORM\Column(name: 'source_count', type: 'integer')]
    protected int $sourceCount;

    #[ORM\Column(name: 'last_event_id', type: 'bigint')]
    protected int $lastEventId;

    #[ORM\Column(type: 'bigint')]
    protected int $gamets;

    #[ORM\Column(type: 'bigint')]
    protected int $gametm;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $text = null;

    #[ORM\Column(name: 'started_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $startedAt;

    #[ORM\Column(name: 'written_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $writtenAt = null;
}
