<?php

declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_profiles')]
class AbstractProfile
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    protected ?int $id = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $label = null;

    #[ORM\Column(name: 'tts_connector_id', type: 'integer', nullable: true)]
    protected ?int $ttsConnectorId = null;

    #[ORM\Column(name: 'itt_connector_id', type: 'integer', nullable: true)]
    protected ?int $ittConnectorId = null;

    #[ORM\Column(name: 'llm_primary_id', type: 'integer', nullable: true)]
    protected ?int $llmPrimaryId = null;

    #[ORM\Column(name: 'llm_secondary_id', type: 'integer', nullable: true)]
    protected ?int $llmSecondaryId = null;

    #[ORM\Column(name: 'llm_tertiary_id', type: 'integer', nullable: true)]
    protected ?int $llmTertiaryId = null;

    #[ORM\Column(name: 'llm_quaternary_id', type: 'integer', nullable: true)]
    protected ?int $llmQuaternaryId = null;

    #[ORM\Column(name: 'llm_formatter_id', type: 'integer', nullable: true)]
    protected ?int $llmFormatterId = null;

    #[ORM\Column(name: 'llm_fallback_id', type: 'integer', nullable: true)]
    protected ?int $llmFallbackId = null;

    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $metadata = null;

    #[ORM\Column(name: 'diary_connector_id', type: 'integer', nullable: true)]
    protected ?int $diaryConnectorId = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    protected ?int $slot = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $prompt = null;

    /**
     * The server-owned role of a protected settings row, or null for an ordinary profile.
     *
     * Only 'npc_defaults' exists. Every NPC inherits its settings below its own
     * and its profile's. The schema keeps the value unique (partial unique
     * index), refuses any change of it or of the row's ID, and the deletion of
     * the row; the edit API never writes it.
     */
    #[ORM\Column(name: 'settings_role', type: 'text', nullable: true)]
    protected ?string $settingsRole = null;

    /**
     * Returns the profile ID, or null before it is stored.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the server-owned settings role ('npc_defaults'), or null for an ordinary profile.
     */
    public function getSettingsRole(): ?string
    {
        return $this->settingsRole;
    }

    /**
     * Returns the LLM connector used first for dialogue, or null when none is chosen.
     */
    public function getLlmPrimaryId(): ?int
    {
        return $this->llmPrimaryId;
    }

    /**
     * Returns the profile's free-form metadata, or null when none is stored.
     *
     * @return array<mixed>|null
     */
    public function getMetadata(): ?array
    {
        return $this->metadata;
    }

    /**
     * Returns the TTS connector that voices dialogue, or null when none is chosen.
     */
    public function getTtsConnectorId(): ?int
    {
        return $this->ttsConnectorId;
    }
}
