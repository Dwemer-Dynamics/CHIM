<?php

/**
 * Represents the persisted settings for one LLM connector.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_llm_connector')]
class AbstractLlmConnector
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    protected ?int $id = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $label = null;

    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $metadata = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $url = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $model = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $provider = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $driver = null;

    #[ORM\Column(name: 'reasoning_model', type: 'integer', nullable: true)]
    protected ?int $reasoningModel = null;

    #[ORM\Column(name: 'max_tokens', type: 'integer', nullable: true)]
    protected ?int $maxTokens = null;

    #[ORM\Column(name: 'enforce_json', type: 'integer', options: ['default' => 1])]
    protected int $enforceJson = 1;

    #[ORM\Column(name: 'prefill_json', type: 'integer', options: ['default' => 0])]
    protected int $prefillJson = 0;

    #[ORM\Column(name: 'api_badge_id', type: 'integer', nullable: true)]
    protected ?int $apiBadgeId = null;

    #[ORM\Column(name: 'json_schema', type: 'integer', nullable: true)]
    protected ?int $jsonSchema = null;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    protected int $turbo = 0;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 4, nullable: true)]
    protected ?string $temperature = null;

    #[ORM\Column(name: 'presence_penalty', type: 'decimal', precision: 10, scale: 4, nullable: true)]
    protected ?string $presencePenalty = null;

    #[ORM\Column(name: 'frequency_penalty', type: 'decimal', precision: 10, scale: 4, nullable: true)]
    protected ?string $frequencyPenalty = null;

    #[ORM\Column(name: 'repetition_penalty', type: 'decimal', precision: 10, scale: 4, nullable: true)]
    protected ?string $repetitionPenalty = null;

    #[ORM\Column(name: 'top_p', type: 'decimal', precision: 10, scale: 4, nullable: true)]
    protected ?string $topP = null;

    #[ORM\Column(name: 'top_k', type: 'integer', nullable: true)]
    protected ?int $topK = null;

    #[ORM\Column(name: 'min_p', type: 'decimal', precision: 10, scale: 4, nullable: true)]
    protected ?string $minP = null;

    #[ORM\Column(name: 'top_a', type: 'decimal', precision: 10, scale: 4, nullable: true)]
    protected ?string $topA = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $service = null;

    /**
     * Returns the database identifier after the connector is persisted.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the human-readable connector label.
     */
    public function getLabel(): ?string
    {
        return $this->label;
    }

    /**
     * Returns the free-form connector metadata.
     */
    public function getMetadata(): ?array
    {
        return $this->metadata;
    }

    /**
     * Returns the provider endpoint URL.
     */
    public function getUrl(): ?string
    {
        return $this->url;
    }

    /**
     * Returns the provider model identifier.
     */
    public function getModel(): ?string
    {
        return $this->model;
    }

    /**
     * Returns the upstream provider preference, when one is configured.
     */
    public function getProvider(): ?string
    {
        return $this->provider;
    }

    /**
     * Returns the driver name that selects the request adapter.
     */
    public function getDriver(): ?string
    {
        return $this->driver;
    }

    /**
     * Returns whether the model is configured as a reasoning model.
     */
    public function getReasoningModel(): ?int
    {
        return $this->reasoningModel;
    }

    /**
     * Returns the maximum number of generated tokens.
     */
    public function getMaxTokens(): ?int
    {
        return $this->maxTokens;
    }

    /**
     * Returns whether JSON output should be requested from the provider.
     */
    public function getEnforceJson(): int
    {
        return $this->enforceJson;
    }

    /**
     * Returns whether the assistant reply should be prefilled with an opening brace.
     */
    public function getPrefillJson(): int
    {
        return $this->prefillJson;
    }

    /**
     * Returns the identifier of the API badge that holds the API key.
     */
    public function getApiBadgeId(): ?int
    {
        return $this->apiBadgeId;
    }

    /**
     * Returns whether a JSON schema should be submitted with requests.
     */
    public function getJsonSchema(): ?int
    {
        return $this->jsonSchema;
    }

    /**
     * Returns whether streamed replies are raced across several upstream providers (1) or sent to one (0).
     */
    public function getTurbo(): int
    {
        return $this->turbo;
    }

    /**
     * Returns the sampling temperature as stored by the database.
     */
    public function getTemperature(): ?string
    {
        return $this->temperature;
    }

    /**
     * Returns the presence penalty as stored by the database.
     */
    public function getPresencePenalty(): ?string
    {
        return $this->presencePenalty;
    }

    /**
     * Returns the frequency penalty as stored by the database.
     */
    public function getFrequencyPenalty(): ?string
    {
        return $this->frequencyPenalty;
    }

    /**
     * Returns the repetition penalty as stored by the database.
     */
    public function getRepetitionPenalty(): ?string
    {
        return $this->repetitionPenalty;
    }

    /**
     * Returns the nucleus sampling value as stored by the database.
     */
    public function getTopP(): ?string
    {
        return $this->topP;
    }

    /**
     * Returns the top-k sampling value.
     */
    public function getTopK(): ?int
    {
        return $this->topK;
    }

    /**
     * Returns the min-p sampling value as stored by the database.
     */
    public function getMinP(): ?string
    {
        return $this->minP;
    }

    /**
     * Returns the top-a sampling value as stored by the database.
     */
    public function getTopA(): ?string
    {
        return $this->topA;
    }

    /**
     * Returns the service family this connector belongs to.
     */
    public function getService(): ?string
    {
        return $this->service;
    }
}
