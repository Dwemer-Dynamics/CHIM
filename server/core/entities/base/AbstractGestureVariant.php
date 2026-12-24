<?php

/**
 * Maps one vanilla gesture variant of the global gesture catalog (core_gesture_variant).
 *
 * The catalog is the same for every playthrough and save, so it has no
 * playthrough_id. Each row is one animation the game could play for a cue,
 * the short name the model may answer with (cue_key, such as "applause").
 * Several rows share a cue only when they show the same gesture, such as the
 * four applause animations.
 *
 * donor_identity is the name the CHIM donor server gave the animation (for
 * example "Applause1"); it never changes, so authored edits survive upgrades.
 * donor_event is the animation event the donor sent to the game.
 *
 * record_match says how the Skyrim.esm IDLE record was found by the offline
 * scan:
 * - "editor_id": a record whose EditorID is the donor event;
 * - "event_only": only a record that plays the donor event, under another
 *   EditorID (record_editor_id), such as TalkingExpressive;
 * - "absent": no stock record; plugin and local_form_id stay empty.
 * An author who later proves another record shows the same gesture sets
 * "equivalent" with that record, so the scan's own result stays distinguishable.
 *
 * An enabled variant must have a valid mapped record and cannot be rejected.
 * Qualification tracks in-game observations independently of the Enabled switch.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_gesture_variant')]
#[ORM\UniqueConstraint(name: 'core_gesture_variant_donor_idx', columns: ['donor_identity'])]
#[ORM\UniqueConstraint(name: 'core_gesture_variant_row_idx', columns: ['donor_row'])]
#[ORM\Index(name: 'core_gesture_variant_cue_idx', columns: ['cue_key'])]
class AbstractGestureVariant
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'cue_key', type: 'text')]
    protected string $cueKey;

    #[ORM\Column(name: 'donor_identity', type: 'text')]
    protected string $donorIdentity;

    #[ORM\Column(name: 'donor_row', type: 'smallint')]
    protected int $donorRow;

    #[ORM\Column(name: 'donor_event', type: 'text')]
    protected string $donorEvent;

    #[ORM\Column(name: 'record_match', type: 'text')]
    protected string $recordMatch;

    #[ORM\Column(name: 'record_editor_id', type: 'text', nullable: true)]
    protected ?string $recordEditorId = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $plugin = null;

    #[ORM\Column(name: 'local_form_id', type: 'text', nullable: true)]
    protected ?string $localFormId = null;

    #[ORM\Column(name: 'record_conditions', type: 'smallint', nullable: true)]
    protected ?int $recordConditions = null;

    #[ORM\Column(name: 'qualification_status', type: 'text', options: ['default' => 'pending'])]
    protected string $qualificationStatus = 'pending';

    #[ORM\Column(name: 'qualification_note', type: 'text', options: ['default' => ''])]
    protected string $qualificationNote = '';

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    protected bool $enabled = false;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /**
     * Returns the database ID.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the cue the model answers with, such as "applause".
     */
    public function getCueKey(): string
    {
        return $this->cueKey;
    }

    /**
     * Returns the donor server's name of the animation, which never changes, such as "Applause1".
     */
    public function getDonorIdentity(): string
    {
        return $this->donorIdentity;
    }

    /**
     * Returns the row of the animation in the donor's list, from 1 to 36.
     */
    public function getDonorRow(): int
    {
        return $this->donorRow;
    }

    /**
     * Returns the animation event the donor sent to the game, such as "IdleApplaud2".
     */
    public function getDonorEvent(): string
    {
        return $this->donorEvent;
    }

    /**
     * Returns how the stock record was found: "editor_id", "event_only", "equivalent" or "absent".
     */
    public function getRecordMatch(): string
    {
        return $this->recordMatch;
    }

    /**
     * Returns the EditorID of the stock IDLE record, or null when there is none.
     */
    public function getRecordEditorId(): ?string
    {
        return $this->recordEditorId;
    }

    /**
     * Returns the plugin holding the record ("Skyrim.esm"), or null when there is none.
     */
    public function getPlugin(): ?string
    {
        return $this->plugin;
    }

    /**
     * Returns the FormID of the record local to its plugin, such as "000D8730", or null when there is none.
     */
    public function getLocalFormId(): ?string
    {
        return $this->localFormId;
    }

    /**
     * Returns how many conditions the stock record carries, or null when there is no record.
     */
    public function getRecordConditions(): ?int
    {
        return $this->recordConditions;
    }

    /**
     * Returns "pending", "qualified" or "rejected": what trying the animation in the game showed.
     */
    public function getQualificationStatus(): string
    {
        return $this->qualificationStatus;
    }

    /**
     * Returns what still has to be checked in the game, or what the check found.
     */
    public function getQualificationNote(): string
    {
        return $this->qualificationNote;
    }

    /**
     * Returns whether the variant may be played.
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Returns when the row was first stored.
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Returns when the row was last changed.
     */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
