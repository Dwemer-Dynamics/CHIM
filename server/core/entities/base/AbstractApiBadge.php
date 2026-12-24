<?php

/**
 * Represents the persisted credentials for an internal API badge.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_api_badge')]
class AbstractApiBadge
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'text', unique: true)]
    private string $label;

    #[ORM\Column(name: 'api_key', type: 'text')]
    private string $apiKey;

    // The DwemerDistro global key used instead of the local value; null keeps the badge local.
    #[ORM\Column(name: 'shared_key_id', type: 'guid', nullable: true)]
    private ?string $sharedKeyId = null;

    // The provider the global key was bound for; set and cleared together with shared_key_id.
    #[ORM\Column(name: 'shared_provider', type: 'text', nullable: true)]
    private ?string $sharedProvider = null;

    // Changes with every source switch, local edit and connector assignment change.
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $revision = 0;

    /**
     * Creates an API badge with its label and secret key.
     */
    public function __construct(string $label, string $apiKey)
    {
        $this->label = $label;
        $this->apiKey = $apiKey;
    }

    /**
     * Returns the database identifier after the badge is persisted.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the unique badge label.
     */
    public function getLabel(): string
    {
        return $this->label;
    }

    /**
     * Updates the badge label.
     */
    public function setLabel(string $label): void
    {
        $this->label = $label;
    }

    /**
     * Returns the API key for authenticated internal requests.
     */
    public function getApiKey(): string
    {
        return $this->apiKey;
    }

    /**
     * Replaces the API key.
     */
    public function setApiKey(string $apiKey): void
    {
        $this->apiKey = $apiKey;
    }

    /**
     * Returns the global key this badge refers to, or null when it uses its local value.
     */
    public function getSharedKeyId(): ?string
    {
        return $this->sharedKeyId;
    }

    /**
     * Returns the provider the global key was bound for, or null for a local badge.
     */
    public function getSharedProvider(): ?string
    {
        return $this->sharedProvider;
    }

    /**
     * Returns the revision guarded writes compare.
     */
    public function getRevision(): int
    {
        return $this->revision;
    }
}
