<?php

/**
 * Stores one NPC profile, identified by its stable character_id.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_npc')]
#[ORM\Index(name: 'core_npc_created_gamets_idx', columns: ['created_gamets'])]
class AbstractNpc
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected ?int $characterId = null;

    #[ORM\Column(name: 'canonical_name', type: 'text')]
    protected string $canonicalName;

    #[ORM\Column(name: 'created_gamets', type: 'bigint', nullable: true)]
    protected ?int $createdGamets = null;

    #[ORM\Column(name: 'npc_favorite', type: 'integer', options: ['default' => 0])]
    protected int $npcFavorite = 0;

    #[ORM\Column(name: 'lock_profile', type: 'integer', options: ['default' => 0])]
    protected int $lockProfile = 0;

    #[ORM\Column(name: 'prompt_head', type: 'text', nullable: true)]
    protected ?string $promptHead = null;

    #[ORM\Column(name: 'npc_static_bio', type: 'text', nullable: true)]
    protected ?string $npcStaticBio = null;

    #[ORM\Column(name: 'oghma_knowledge_tags', type: 'text', nullable: true)]
    protected ?string $oghmaKnowledgeTags = null;

    #[ORM\Column(name: 'emote_moods', type: 'text', nullable: true)]
    protected ?string $emoteMoods = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $personality = null;

    // Start feelings towards other named NPCs, never groups (NpcProfileValues::validateSentimentSeed()); SentimentSeeds starts NPC -> NPC sentiments from them.
    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $sentiments = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $occupation = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $appearance = null;

    // What others commonly know about the NPC, written only by an author; blank keeps it out of other NPCs' prompts.
    #[ORM\Column(name: 'public_summary', type: 'string', length: 240, nullable: true)]
    protected ?string $publicSummary = null;

    // What others can see of the NPC at a glance, written only by an author; blank keeps it out in the same way.
    #[ORM\Column(name: 'public_appearance', type: 'string', length: 480, nullable: true)]
    protected ?string $publicAppearance = null;

    // Retired: no longer edited or sent to the prompt on its own; stored text is shown as expertise after the background.
    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $skills = null;

    #[ORM\Column(name: 'speechstyle', type: 'text', nullable: true)]
    protected ?string $speechStyle = null;

    // A list of {id, text, status} goals, or the free text stored before goals were structured; see NpcProfileValues.
    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected array|string|null $goals = null;

    // Plans for Background Life only. Dialogue goals stay in goals; see NpcProfileValues.
    #[ORM\Column(name: 'background_life_goals', type: 'text', nullable: true)]
    protected ?string $backgroundLifeGoals = null;

    #[ORM\Column(name: 'voiceid', type: 'text', nullable: true)]
    protected ?string $voiceId = null;

    #[ORM\Column(name: 'voicefilter', type: 'text', nullable: true)]
    protected ?string $voiceFilter = null;

    #[ORM\Column(name: 'profile_id', type: 'integer', nullable: true)]
    protected ?int $profileId = null;

    #[ORM\Column(name: 'dynamic_profile', type: 'integer', nullable: true)]
    protected ?int $dynamicProfile = null;

    #[ORM\Column(name: 'gamets_last_updated', type: 'decimal', precision: 20, scale: 6, nullable: true)]
    protected ?string $gameTsLastUpdated = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $core = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $base = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $tags = null;

    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $metadata = null;

    #[ORM\Column(name: 'extended_data', type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $extendedData = null;

    // Data of server plugins, one key per plugin id. Only plugins write it.
    #[ORM\Column(name: 'plugins_data', type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $pluginsData = null;

    // The Soulgaze gallery image (core_soulgaze_image.image_id) the NPC card shows; null shows the race art.
    #[ORM\Column(name: 'portrait_image_id', type: 'string', length: 36, nullable: true)]
    protected ?string $portraitImageId = null;

    /**
     * Returns the stable NPC ID, or null before the NPC is stored.
     */
    public function getCharacterId(): ?int
    {
        return $this->characterId;
    }

    /**
     * Returns the in-game time the NPC was registered, or null when it predates timeline tracking.
     */
    public function getCreatedGamets(): ?int
    {
        return $this->createdGamets;
    }

    /**
     * Returns the NPC's display name. It is never used to identify the NPC.
     */
    public function getCanonicalName(): string
    {
        return $this->canonicalName;
    }

    /**
     * Returns the NPC's Oghma knowledge tags as stored, or null when it has none.
     */
    public function getOghmaKnowledgeTags(): ?string
    {
        return $this->oghmaKnowledgeTags;
    }

    /**
     * Returns the TTS voice name stored for the NPC, or null when none is set.
     */
    public function getVoiceId(): ?string
    {
        return $this->voiceId === null || trim($this->voiceId) === '' ? null : $this->voiceId;
    }

    /**
     * Returns the profile the NPC belongs to, or null when it has none.
     */
    public function getProfileId(): ?int
    {
        return $this->profileId;
    }

    /**
     * Returns the NPC's free-form metadata, or null when none is stored.
     *
     * @return array<string, mixed>|null
     */
    public function getMetadata(): ?array
    {
        return $this->metadata;
    }

    /**
     * Returns the NPC's game-state and generated documents, or null when none is stored.
     *
     * @return array<string, mixed>|null
     */
    public function getExtendedData(): ?array
    {
        return $this->extendedData;
    }

    /**
     * Returns the stored profile texts used to describe the NPC in a prompt, as stored.
     *
     * Sentiment seeds are left out on purpose: the prompt does not use them yet.
     * The retired skills text and the goals are read with getLegacySkills()
     * and getGoals(); Npc::getProfileTexts() combines them for the prompt.
     *
     * @return array<string, string|null>
     */
    public function getProfileTexts(): array
    {
        return [
            'prompt_head' => $this->promptHead,
            'short_description' => $this->core,
            'bio' => $this->npcStaticBio,
            'personality' => $this->personality,
            'occupation' => $this->occupation,
            'appearance' => $this->appearance,
            'speech_style' => $this->speechStyle,
            'oghma_tags' => $this->oghmaKnowledgeTags,
        ];
    }

    /**
     * Returns the text stored in the retired skills column, or null when there is none.
     */
    public function getLegacySkills(): ?string
    {
        return $this->skills;
    }

    /**
     * Returns the stored goals: a list of {id, text, status}, legacy free text, or null.
     *
     * @return array<int|string, mixed>|string|null
     */
    public function getGoals(): array|string|null
    {
        return $this->goals;
    }

    /**
     * Returns the NPC's Background Life goals, or null when none are stored.
     *
     * Dialogue does not read this. Background Life captures it with the rest of a run.
     */
    public function getBackgroundLifeGoals(): ?string
    {
        return $this->backgroundLifeGoals;
    }
}
