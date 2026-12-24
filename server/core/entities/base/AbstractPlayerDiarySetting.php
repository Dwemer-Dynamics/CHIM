<?php

/**
 * Maps the Player diary switches and the standing consent for automatic entries of one playthrough.
 *
 * Rows are written only by PlayerDiaryDAO's SQL, so the mapping is
 * read-only. A playthrough without a row has every switch off; see
 * managers/Diary/PLAYER.md.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_player_diary_setting')]
class AbstractPlayerDiarySetting
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    protected bool $enabled = false;

    #[ORM\Column(name: 'after_sleep', type: 'boolean', options: ['default' => false])]
    protected bool $afterSleep = false;

    #[ORM\Column(name: 'after_wait', type: 'boolean', options: ['default' => false])]
    protected bool $afterWait = false;

    #[ORM\Column(name: 'standing_consent', type: 'string', length: 64, nullable: true, options: ['fixed' => true])]
    protected ?string $standingConsent = null;

    #[ORM\Column(name: 'consent_granted_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $consentGrantedAt = null;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    protected int $revision = 0;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $updatedAt = null;
}
