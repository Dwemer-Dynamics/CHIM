<?php

/**
 * Maps core_narrator_welcome: the last admitted narrator welcome of one playthrough.
 *
 * NarratorWelcomeDAO writes the single row of a playthrough with one upsert,
 * which admits a welcome for a new load once the cooldown has passed by
 * database time. The mapping is read-only and declares columns only, so the
 * playthrough foreign key stays owned by the release schema.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_narrator_welcome')]
class AbstractNarratorWelcome
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    // The load the welcome was admitted for.
    #[ORM\Column(name: 'session_id', type: 'guid')]
    protected string $sessionId;

    #[ORM\Column(name: 'admitted_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $admittedAt;
}
