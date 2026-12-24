<?php

/**
 * Holds the normalized connector settings a driver needs, including the resolved API key.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm;

use SensitiveParameter;
use SensitiveParameterValue;

final class DriverSettings
{
    // Wrapped so that no dump, export, or serialization of the settings can reveal it.
    private readonly SensitiveParameterValue $apiKey;

    /**
     * Creates the settings.
     *
     * The API key is marked sensitive and stored wrapped, so it never appears in
     * stack traces, dumps, JSON output, or exported values.
     *
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public readonly string $driver,
        public readonly string $url,
        public readonly string $model,
        #[SensitiveParameter] string $apiKey = '',
        public readonly ?int $connectorId = null,
        public readonly ?string $label = null,
        public readonly ?string $provider = null,
        public readonly ?string $service = null,
        public readonly ?int $maxTokens = null,
        public readonly ?float $temperature = null,
        public readonly ?float $topP = null,
        public readonly ?int $topK = null,
        public readonly ?float $minP = null,
        public readonly ?float $topA = null,
        public readonly ?float $presencePenalty = null,
        public readonly ?float $frequencyPenalty = null,
        public readonly ?float $repetitionPenalty = null,
        public readonly bool $enforceJson = true,
        public readonly bool $prefillJson = false,
        public readonly bool $jsonSchema = false,
        public readonly bool $reasoningModel = false,
        public readonly array $metadata = [],
        public readonly bool $turbo = false,
    ) {
        $this->apiKey = new SensitiveParameterValue($apiKey);
    }

    /**
     * Returns the API key, or an empty string when the connector has none.
     */
    public function getApiKey(): string
    {
        return $this->apiKey->getValue();
    }

    /**
     * Returns every setting except the API key, so it can be stored with a logged request.
     *
     * @return array<string, mixed>
     */
    public function toSnapshot(): array
    {
        return [
            'connector_id' => $this->connectorId,
            'label' => $this->label,
            'driver' => $this->driver,
            'url' => $this->url,
            'model' => $this->model,
            'provider' => $this->provider,
            'service' => $this->service,
            'max_tokens' => $this->maxTokens,
            'temperature' => $this->temperature,
            'top_p' => $this->topP,
            'top_k' => $this->topK,
            'min_p' => $this->minP,
            'top_a' => $this->topA,
            'presence_penalty' => $this->presencePenalty,
            'frequency_penalty' => $this->frequencyPenalty,
            'repetition_penalty' => $this->repetitionPenalty,
            'enforce_json' => $this->enforceJson,
            'prefill_json' => $this->prefillJson,
            'json_schema' => $this->jsonSchema,
            'reasoning_model' => $this->reasoningModel,
            'metadata' => $this->metadata,
            'turbo' => $this->turbo,
        ];
    }

    /**
     * Returns a short description of the connector for log and error messages.
     */
    public function describe(): string
    {
        $connector = $this->connectorId === null ? 'LLM connector' : "LLM connector #{$this->connectorId}";

        return "{$connector} ({$this->driver}, {$this->model})";
    }
}
