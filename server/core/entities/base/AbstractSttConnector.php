<?php

/**
 * Represents the persisted settings for one STT (speech-to-text) connector.
 *
 * The metadata holds the provider settings: model (required for some drivers)
 * and language (optional). timeout_seconds is ignored. The key stays in
 * the API badge; see drivers/stt/PLAN.md.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_stt_connector')]
class AbstractSttConnector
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

    /**
     * Returns the connector ID, or null before the connector is stored.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the name of the driver that handles this connector, such as "openai".
     */
    public function getDriver(): ?string
    {
        return $this->driver;
    }

    /**
     * Returns the provider settings stored as JSON, such as model and language.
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
     * Returns the provider's exact transcription endpoint URL.
     */
    public function getUrl(): ?string
    {
        return $this->url;
    }
}
