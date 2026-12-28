<?php

/**
 * Stores one playthrough seen by the server; exactly one is active at a time.
 *
 * The server keeps a single timeline: NPC history and save points belong to
 * the active playthrough only.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_playthrough')]
class AbstractPlaythrough
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    protected bool $active = false;

    #[ORM\Column(name: 'last_saved_gamets', type: 'bigint', nullable: true)]
    protected ?int $lastSavedGamets = null;

    #[ORM\Column(name: 'last_loaded_gamets', type: 'bigint', nullable: true)]
    protected ?int $lastLoadedGamets = null;

    #[ORM\Column(name: 'last_loaded_session', type: 'guid', nullable: true)]
    protected ?string $lastLoadedSession = null;

    // Written by the timeline on load or when a new playthrough becomes active.
    #[ORM\Column(name: 'companion_comment_session', type: 'guid', nullable: true)]
    protected ?string $companionCommentSession = null;

    // Written only by PlaythroughDAO::updateBackground(), which checks the revision.
    #[ORM\Column(name: 'player_background', type: 'text', options: ['default' => ''])]
    protected string $playerBackground = '';

    // How the player character speaks; written only with the background, under the same revision.
    #[ORM\Column(name: 'player_speech_style', type: 'text', options: ['default' => ''])]
    protected string $playerSpeechStyle = '';

    // Whether the background may be known by all eligible NPCs; written only with the background, under the same revision.
    #[ORM\Column(name: 'player_bio_known_by_all', type: 'boolean', options: ['default' => false])]
    protected bool $playerBioKnownByAll = false;

    // How the player character looks, as the player wrote it; written only with the background, under the same revision.
    #[ORM\Column(name: 'player_appearance', type: 'text', options: ['default' => ''])]
    protected string $playerAppearance = '';

    #[ORM\Column(name: 'background_revision', type: 'bigint', options: ['default' => 0])]
    protected int $backgroundRevision = 0;

    #[ORM\Column(name: 'background_updated_at', type: 'datetime_immutable', nullable: true)]
    protected ?DateTimeImmutable $backgroundUpdatedAt = null;

    // The character the game reported on the last save or load that sent it; written only by the save/load signal.
    #[ORM\Column(name: 'character_name', type: 'text', options: ['default' => ''])]
    protected string $characterName = '';

    #[ORM\Column(name: 'character_race', type: 'text', options: ['default' => ''])]
    protected string $characterRace = '';

    // The lowercase editor ID of the character's voice type; the player's voice while Voice ID is blank.
    #[ORM\Column(name: 'character_voice_type', type: 'text', options: ['default' => ''])]
    protected string $characterVoiceType = '';

    #[ORM\Column(name: 'character_level', type: 'integer', nullable: true)]
    protected ?int $characterLevel = null;

    #[ORM\Column(name: 'last_location', type: 'text', options: ['default' => ''])]
    protected string $lastLocation = '';

    // The SKSE save name of the save last made or loaded, empty when the game did not say.
    #[ORM\Column(name: 'last_save_file', type: 'text', options: ['default' => ''])]
    protected string $lastSaveFile = '';

    // Set on every accepted save or load.
    #[ORM\Column(name: 'last_played_at', type: 'datetimetz_immutable', nullable: true)]
    protected ?DateTimeImmutable $lastPlayedAt = null;

    // The player's own name for this save, at most 80 characters; written only by the save-name route.
    #[ORM\Column(name: 'save_name', type: 'text', nullable: true)]
    protected ?string $saveName = null;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    protected DateTimeImmutable $updatedAt;

    /**
     * Returns the playthrough's UUID.
     */
    public function getPlaythroughId(): string
    {
        return $this->playthroughId;
    }

    /**
     * Tells whether this is the playthrough the server currently follows.
     */
    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * Returns the in-game time of the last save received, if any.
     */
    public function getLastSavedGamets(): ?int
    {
        return $this->lastSavedGamets;
    }

    /**
     * Returns the in-game time of the last load received, if any.
     */
    public function getLastLoadedGamets(): ?int
    {
        return $this->lastLoadedGamets;
    }

    /**
     * Returns the background the player wrote for this playthrough, empty until one is written.
     */
    public function getPlayerBackground(): string
    {
        return $this->playerBackground;
    }

    /**
     * Returns the speech style the player wrote for this playthrough, empty until one is written.
     */
    public function getPlayerSpeechStyle(): string
    {
        return $this->playerSpeechStyle;
    }

    /**
     * Tells whether the player chose to let eligible nearby NPCs know the background; false (private) until chosen.
     */
    public function isPlayerBioKnownByAll(): bool
    {
        return $this->playerBioKnownByAll;
    }

    /**
     * Returns the physical description the player wrote for this playthrough, empty until one is written.
     */
    public function getPlayerAppearance(): string
    {
        return $this->playerAppearance;
    }

    /**
     * Returns how many times the background was changed; an edit must name this value.
     */
    public function getBackgroundRevision(): int
    {
        return $this->backgroundRevision;
    }

    /**
     * Returns when the background was last changed, or null when it never was.
     */
    public function getBackgroundUpdatedAt(): ?DateTimeImmutable
    {
        return $this->backgroundUpdatedAt;
    }

    /**
     * Returns the character name the game last reported, empty until it did.
     */
    public function getCharacterName(): string
    {
        return $this->characterName;
    }

    /**
     * Returns the character's race display name the game last reported, empty until it did.
     */
    public function getCharacterRace(): string
    {
        return $this->characterRace;
    }

    /**
     * Returns the lowercase voice type editor ID the game last reported for the character, empty until it did.
     */
    public function getCharacterVoiceType(): string
    {
        return $this->characterVoiceType;
    }

    /**
     * Returns the character level the game last reported, or null until it did.
     */
    public function getCharacterLevel(): ?int
    {
        return $this->characterLevel;
    }

    /**
     * Returns the location display name the game last reported, empty until it did.
     */
    public function getLastLocation(): string
    {
        return $this->lastLocation;
    }

    /**
     * Returns the SKSE save name of the save last made or loaded, empty when unknown.
     */
    public function getLastSaveFile(): string
    {
        return $this->lastSaveFile;
    }

    /**
     * Returns when a save or load of this playthrough was last accepted, or null before the first.
     */
    public function getLastPlayedAt(): ?DateTimeImmutable
    {
        return $this->lastPlayedAt;
    }

    /**
     * Returns the player's own name for this save, or null when none is set.
     */
    public function getSaveName(): ?string
    {
        return $this->saveName;
    }
}
