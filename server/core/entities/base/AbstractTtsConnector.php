<?php

/**
 * Represents the persisted settings for one TTS connector.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_tts_connector')]
class AbstractTtsConnector
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    protected ?int $id = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $driver = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $label = null;

    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $metadata = null;

    #[ORM\Column(name: 'api_badge_id', type: 'integer', nullable: true)]
    protected ?int $apiBadgeId = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $url = null;

    #[ORM\Column(name: 'voice_field', type: 'text', nullable: true)]
    protected ?string $voiceField = null;

    /**
     * Returns the connector ID, or null before the connector is stored.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the name of the driver that handles this connector, such as "pockettts".
     */
    public function getDriver(): ?string
    {
        return $this->driver;
    }

    /**
     * Returns the human-readable connector label.
     */
    public function getLabel(): ?string
    {
        return $this->label;
    }

    /**
     * Returns the provider settings stored as JSON.
     *
     * @return array<mixed>|null
     */
    public function getMetadata(): ?array
    {
        return $this->metadata;
    }

    /**
     * Returns the ID of the API badge holding the provider key, if any.
     */
    public function getApiBadgeId(): ?int
    {
        return $this->apiBadgeId;
    }

    /**
     * Returns the provider endpoint URL.
     */
    public function getUrl(): ?string
    {
        return $this->url;
    }

    /**
     * Returns the name of the character field that holds the voice for this connector.
     */
    public function getVoiceField(): ?string
    {
        return $this->voiceField;
    }

    /**
     * Replaces the provider settings stored as JSON.
     *
     * @param array<mixed>|null $metadata
     */
    public function setMetadata(?array $metadata): void
    {
        $this->metadata = $metadata;
    }
}
