<?php

/**
 * Maps core_narrator_quest_comment: the shared quest comment cooldown and in-flight reservation of one playthrough.
 *
 * NarratorQuestCommentDAO writes the single row of a playthrough with atomic
 * statements: a reservation while one comment is being generated, and the
 * database time of the last comment that generated text. The mapping is
 * read-only and declares columns only. The release schema creates
 * the table with its playthrough foreign key, as:
 *
 *     CREATE TABLE core_narrator_quest_comment (
 *         playthrough_id UUID NOT NULL PRIMARY KEY REFERENCES core_playthrough (playthrough_id) ON DELETE CASCADE,
 *         commented_at TIMESTAMP(6) WITH TIME ZONE NULL,
 *         ticket UUID NULL,
 *         reserved_at TIMESTAMP(6) WITH TIME ZONE NULL
 *     )
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_narrator_quest_comment')]
class AbstractNarratorQuestComment
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    // When the last quest comment generated text; the cooldown counts from here.
    #[ORM\Column(name: 'commented_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $commentedAt = null;

    // The comment being generated now, with when it was admitted; both are null when none is.
    #[ORM\Column(name: 'ticket', type: 'guid', nullable: true)]
    protected ?string $ticket = null;

    #[ORM\Column(name: 'reserved_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $reservedAt = null;
}
