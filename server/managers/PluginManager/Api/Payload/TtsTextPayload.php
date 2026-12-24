<?php

/**
 * Filtered by tts.text: the text a voice is about to speak, for pronunciation fixes and similar changes.
 *
 * The cache key was chosen from the original text, so a filter must give the
 * same result every time for the same text. withVoiceParams() asks for
 * another tempo, pitch or voice filter for this one line, and a wobble or
 * muffle (for example a drunk slur); chim applies
 * them with ffmpeg after the voice is made, so every driver gets them.
 * withProviderParams() passes sampling parameters to the provider;
 * only drivers that send request options (PocketTTS, Higgs, Inworld) use them,
 * and a value the connector itself sets wins.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use InvalidArgumentException;

final class TtsTextPayload
{
    /**
     * Keeps the text with the voice and language it will be spoken in.
     *
     * @param array{tempo?: float, pitch?: float, wobble?: float, muffle?: float, filter?: string} $voiceParams Set by withVoiceParams().
     * @param array{temperature?: float, top_p?: float, top_k?: int} $providerParams Set by withProviderParams().
     */
    public function __construct(
        public readonly string $text,
        public readonly string $voiceId,
        public readonly ?string $language,
        public readonly string $driver,
        public readonly array $voiceParams = [],
        public readonly array $providerParams = [],
    ) {
    }

    /**
     * Returns a copy with other text.
     *
     * @throws InvalidArgumentException When the text is empty.
     */
    public function withText(string $text): self
    {
        if (trim($text) === '') {
            throw new InvalidArgumentException('The text to speak cannot be empty.');
        }

        return new self($text, $this->voiceId, $this->language, $this->driver, $this->voiceParams, $this->providerParams);
    }

    /**
     * Returns a copy that speaks this line with other voice parameters; given keys replace earlier ones.
     *
     * - tempo: 0.5 to 2.0 (1.0 is normal speed).
     * - pitch: -12 to 12 semitones (0 is the voice's own pitch).
     * - wobble: 0 to 1, a slow pitch drift and volume sway such as a drunk slur; 0 adds none.
     * - muffle: 0 to 1, a low-pass filter from 9 kHz (just above 0) down to 2.2 kHz (1); 0 adds none.
     * - filter: a voice filter id of the NPC voice filter list (VoiceFilterCatalog), added on top of the NPC's own filter.
     *
     * @param array<string, mixed> $params
     * @throws InvalidArgumentException For an unknown key or a value out of range.
     */
    public function withVoiceParams(array $params): self
    {
        $voiceParams = $this->voiceParams;
        foreach ($params as $key => $value) {
            $voiceParams[$key] = match ($key) {
                'tempo' => self::number($value, 0.5, 2.0, 'tempo'),
                'pitch' => self::number($value, -12.0, 12.0, 'pitch'),
                'wobble' => self::number($value, 0.0, 1.0, 'wobble'),
                'muffle' => self::number($value, 0.0, 1.0, 'muffle'),
                'filter' => is_string($value) && VoiceFilterCatalog::isKnown($value)
                    ? $value
                    : throw new InvalidArgumentException('filter is one of: ' . implode(', ', VoiceFilterCatalog::ids()) . '.'),
                default => throw new InvalidArgumentException("Unknown voice parameter '{$key}'; use tempo, pitch, wobble, muffle or filter."),
            };
        }

        return new self($this->text, $this->voiceId, $this->language, $this->driver, $voiceParams, $this->providerParams);
    }

    /**
     * Returns a copy that sends sampling parameters to the voice provider for this line; given keys replace earlier ones.
     *
     * - temperature: 0 to 2.
     * - top_p: 0 to 1.
     * - top_k: a whole number from 1 to 1000.
     *
     * Drivers that send no request options ignore them, and a connector's own setting of the same name wins.
     *
     * @param array<string, mixed> $params
     * @throws InvalidArgumentException For an unknown key or a value out of range.
     */
    public function withProviderParams(array $params): self
    {
        $providerParams = $this->providerParams;
        foreach ($params as $key => $value) {
            $providerParams[$key] = match ($key) {
                'temperature' => self::number($value, 0.0, 2.0, 'temperature'),
                'top_p' => self::number($value, 0.0, 1.0, 'top_p'),
                'top_k' => is_int($value) && $value >= 1 && $value <= 1000
                    ? $value
                    : throw new InvalidArgumentException('top_k is a whole number from 1 to 1000.'),
                default => throw new InvalidArgumentException("Unknown provider parameter '{$key}'; use temperature, top_p or top_k."),
            };
        }

        return new self($this->text, $this->voiceId, $this->language, $this->driver, $this->voiceParams, $providerParams);
    }

    /**
     * Returns a voice parameter as a float within its range.
     *
     * @throws InvalidArgumentException When the value is not a number in the range.
     */
    private static function number(mixed $value, float $min, float $max, string $name): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException("{$name} is a number from {$min} to {$max}.");
        }

        return (float) $value;
    }
}
