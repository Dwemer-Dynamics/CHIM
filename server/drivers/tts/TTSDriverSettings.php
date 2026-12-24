<?php

/**
 * Holds the normalized connector settings a TTS driver needs, including the resolved API key.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts;

use SensitiveParameter;
use SensitiveParameterValue;

final class TTSDriverSettings
{
    // Wrapped so that no dump, export, or serialization of the settings can reveal it.
    private readonly SensitiveParameterValue $apiKey;

    /**
     * Creates the settings.
     *
     * The metadata holds only real provider values; form descriptions stored in
     * the connector are removed by the wrapper before the settings are built.
     * The API badge ID is not secret; it lets cached audio tell accounts apart
     * without the key itself being used.
     *
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public readonly string $driver,
        public readonly string $url,
        #[SensitiveParameter] string $apiKey = '',
        public readonly ?int $connectorId = null,
        public readonly ?string $label = null,
        public readonly string $voiceField = 'voiceid',
        public readonly array $metadata = [],
        public readonly ?int $apiBadgeId = null,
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
     * Returns a metadata value as trimmed text, or the default when it is missing, empty, or not text.
     */
    public function getMetadataString(string $key, string $default = ''): string
    {
        $value = $this->metadata[$key] ?? null;
        if (!is_scalar($value) || trim((string) $value) === '') {
            return $default;
        }

        return trim((string) $value);
    }

    /**
     * Returns a short description of the connector for log and error messages.
     */
    public function describe(): string
    {
        $connector = $this->connectorId === null ? 'TTS connector' : "TTS connector #{$this->connectorId}";

        return "{$connector} ({$this->driver})";
    }
}
