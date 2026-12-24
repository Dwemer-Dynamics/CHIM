<?php

/**
 * Maps core_narrator_quest_occurrence: each quest objective state a playthrough already considered for a comment.
 *
 * NarratorQuestCommentDAO inserts a row with ON CONFLICT DO NOTHING the first
 * time an objective is offered in a state (displayed, completed or failed),
 * whatever is decided about it then, so the same objective is never offered
 * twice in one state, while its completion or failure is still offered after
 * its display. The row has no game time, so loading an
 * earlier save never brings an objective back. The mapping is read-only and
 * declares columns only. The release schema creates the table
 * with its playthrough foreign key, as:
 *
 *     CREATE TABLE core_narrator_quest_occurrence (
 *         playthrough_id UUID NOT NULL REFERENCES core_playthrough (playthrough_id) ON DELETE CASCADE,
 *         objective_state VARCHAR(9) NOT NULL CHECK (objective_state IN ('displayed', 'completed', 'failed')),
 *         plugin VARCHAR(255) NOT NULL,
 *         baseid VARCHAR(8) NOT NULL,
 *         objective_index INTEGER NOT NULL,
 *         instance_id BIGINT NOT NULL,
 *         seen_at TIMESTAMP(6) WITH TIME ZONE NOT NULL,
 *         PRIMARY KEY (playthrough_id, objective_state, plugin, baseid, objective_index, instance_id)
 *     )
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_narrator_quest_occurrence')]
class AbstractNarratorQuestOccurrence
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    // Whether the objective was displayed, completed or failed.
    #[ORM\Id]
    #[ORM\Column(name: 'objective_state', type: 'string', length: 9)]
    protected string $objectiveState;

    // The objective, in the canonical form of a quest.objective_displayed payload.
    #[ORM\Id]
    #[ORM\Column(name: 'plugin', type: 'string', length: 255)]
    protected string $plugin;

    #[ORM\Id]
    #[ORM\Column(name: 'baseid', type: 'string', length: 8)]
    protected string $baseid;

    #[ORM\Id]
    #[ORM\Column(name: 'objective_index', type: 'integer')]
    protected int $objectiveIndex;

    #[ORM\Id]
    #[ORM\Column(name: 'instance_id', type: 'bigint')]
    protected int $instanceId;

    #[ORM\Column(name: 'seen_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $seenAt;
}
