<?php

/**
 * Maps one NPC diary entry: one the player asked for (requested), one written after a wait or a sleep (after_wait,
 * after_sleep) or one the NPC wrote in Background Life (background_life).
 *
 * Rows are written only by RequestedDiaryDAO's and BglDAO's SQL, so the mapping is read-only. The table, its checks
 * per source and partial unique keys live in the release schema. See managers/Diary/README.md. Every written entry
 * can become a private memory of its author (memory source_type npc_diary).
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_npc_diary')]
#[ORM\UniqueConstraint(name: 'core_npc_diary_operation_key', columns: ['operation_id'])]
#[ORM\Index(name: 'core_npc_diary_read_idx', columns: ['playthrough_id', 'character_id', 'gamets', 'gametm', 'id'])]
#[ORM\Index(name: 'core_npc_diary_time_idx', columns: ['playthrough_id', 'gamets', 'id'])]
#[ORM\Index(name: 'core_npc_diary_last_event_idx', columns: ['last_event_id'])]
#[ORM\Index(name: 'core_npc_diary_wait_event_idx', columns: ['wait_event_id'])]
class AbstractNpcDiary
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    #[ORM\Column(type: 'text')]
    protected string $source;

    #[ORM\Column(type: 'text')]
    protected string $status;

    #[ORM\Column(type: 'bigint')]
    protected int $gamets;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    protected int $gametm = 0;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $text = null;

    #[ORM\Column(name: 'location_id', type: 'bigint', nullable: true)]
    protected ?int $locationId = null;

    #[ORM\Column(name: 'run_id', type: 'bigint', nullable: true)]
    protected ?int $runId = null;

    #[ORM\Column(name: 'connector_id', type: 'integer', nullable: true)]
    protected ?int $connectorId = null;

    #[ORM\Column(name: 'operation_id', type: 'guid', nullable: true)]
    protected ?string $operationId = null;

    #[ORM\Column(name: 'wait_id', type: 'guid', nullable: true)]
    protected ?string $waitId = null;

    #[ORM\Column(name: 'wait_event_id', type: 'bigint', nullable: true)]
    protected ?int $waitEventId = null;

    #[ORM\Column(name: 'session_id', type: 'guid', nullable: true)]
    protected ?string $sessionId = null;

    #[ORM\Column(name: 'consent_id', type: 'guid', nullable: true)]
    protected ?string $consentId = null;

    #[ORM\Column(name: 'destination_digest', type: 'string', length: 64, nullable: true, options: ['fixed' => true])]
    protected ?string $destinationDigest = null;

    #[ORM\Column(name: 'source_digest', type: 'string', length: 64, nullable: true, options: ['fixed' => true])]
    protected ?string $sourceDigest = null;

    #[ORM\Column(name: 'source_event_ids', type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $sourceEventIds = null;

    #[ORM\Column(name: 'source_count', type: 'integer', nullable: true)]
    protected ?int $sourceCount = null;

    #[ORM\Column(name: 'first_event_id', type: 'bigint', nullable: true)]
    protected ?int $firstEventId = null;

    #[ORM\Column(name: 'last_event_id', type: 'bigint', nullable: true)]
    protected ?int $lastEventId = null;

    #[ORM\Column(name: 'started_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $startedAt;

    #[ORM\Column(name: 'written_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $writtenAt = null;
}
