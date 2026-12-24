<?php

/**
 * Stores what one subject looks like: an NPC's appearance or a location's look, described from a game frame.
 *
 * subject_kind is 'npc' (subject_id is the NPC's character_id) or 'location'
 * (subject_id is the location catalog id). playthrough_id is the playthrough
 * of an NPC row, because how an NPC looks belongs to one game, and the empty
 * string for a location, whose look every playthrough shares.
 *
 * description is the text made from a frame; authored is the text an author
 * wrote, which prompts show instead while it has content. locked keeps the
 * whole row as it is. gamets is the game time of the described frame.
 * attempted_at and session_id are stamped whenever a frame of the subject is
 * sent to a provider, also when that fails, so the limits can be counted from
 * this table alone.
 *
 * look_session_id, equipment_tm and frame_tm mark an NPC look out of date in
 * one load: equipment_tm is the newest confirmed change of the NPC's worn
 * equipment and frame_tm the time the stored description's frame was taken,
 * both game times of the load look_session_id. Times of different loads are
 * never compared.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_vision_description')]
#[ORM\Index(name: 'core_vision_description_attempt_idx', columns: ['attempted_at'])]
class AbstractVisionDescription
{
    #[ORM\Id]
    #[ORM\Column(name: 'subject_kind', type: 'string', length: 16)]
    protected string $subjectKind;

    #[ORM\Id]
    #[ORM\Column(name: 'subject_id', type: 'bigint')]
    protected int $subjectId;

    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'string', length: 36, options: ['default' => ''])]
    protected string $playthroughId = '';

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $description = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $authored = null;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    protected bool $locked = false;

    #[ORM\Column(type: 'bigint', nullable: true)]
    protected ?int $gamets = null;

    #[ORM\Column(name: 'described_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $describedAt = null;

    #[ORM\Column(name: 'attempted_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $attemptedAt = null;

    #[ORM\Column(name: 'session_id', type: 'string', length: 64, nullable: true)]
    protected ?string $sessionId = null;

    #[ORM\Column(name: 'look_session_id', type: 'string', length: 64, nullable: true)]
    protected ?string $lookSessionId = null;

    #[ORM\Column(name: 'equipment_tm', type: 'bigint', nullable: true)]
    protected ?int $equipmentTm = null;

    #[ORM\Column(name: 'frame_tm', type: 'bigint', nullable: true)]
    protected ?int $frameTm = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME, options: ['default' => new CurrentTimestamp()])]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME, options: ['default' => new CurrentTimestamp()])]
    protected DateTimeImmutable $updatedAt;

    /**
     * Returns the kind of subject: 'npc' or 'location'.
     */
    public function getSubjectKind(): string
    {
        return $this->subjectKind;
    }

    /**
     * Returns the NPC's character_id or the location catalog id.
     */
    public function getSubjectId(): int
    {
        return $this->subjectId;
    }

    /**
     * Returns the playthrough of an NPC row, or '' for a location.
     */
    public function getPlaythroughId(): string
    {
        return $this->playthroughId;
    }

    /**
     * Returns the text made from a frame, or null when none was made yet.
     */
    public function getDescription(): ?string
    {
        return $this->description;
    }

    /**
     * Returns the text an author wrote, or null when there is none.
     */
    public function getAuthored(): ?string
    {
        return $this->authored;
    }

    /**
     * Tells whether an author locked the row against new descriptions.
     */
    public function isLocked(): bool
    {
        return $this->locked;
    }
}
