<?php

/**
 * Maps one Player diary receipt: how one trigger (a page operation or a completed time skip) ended, so it is never handled twice.
 *
 * Rows are written only by PlayerDiaryDAO's SQL, so the mapping is
 * read-only. The table's checks and keys are defined in the release schema and described in managers/Diary/PLAYER.md.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_player_diary_receipt')]
#[ORM\UniqueConstraint(name: 'core_player_diary_receipt_scope_key', columns: ['playthrough_id', 'scope_key'])]
#[ORM\Index(name: 'core_player_diary_receipt_trigger_event_idx', columns: ['trigger_event_id'])]
#[ORM\Index(name: 'core_player_diary_receipt_entry_idx', columns: ['entry_id'])]
class AbstractPlayerDiaryReceipt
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

    #[ORM\Column(name: 'request_id', type: 'text', nullable: true)]
    protected ?string $requestId = null;

    #[ORM\Column(type: 'text')]
    protected string $outcome;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $reason = null;

    #[ORM\Column(name: 'entry_id', type: 'bigint', nullable: true)]
    protected ?int $entryId = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'finished_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $finishedAt = null;
}
