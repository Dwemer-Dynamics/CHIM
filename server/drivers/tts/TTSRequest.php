<?php

/**
 * Describes one speech request: the text, how it should sound, where the audio goes, and the limits.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts;

use InvalidArgumentException;

final class TTSRequest
{
    public readonly string $text;
    public readonly string $voiceId;
    public readonly ?string $language;

    /**
     * Creates a request and checks its values.
     *
     * The cache key is the file name the audio is published under, such as
     * "3f2a9c.wav"; the audio cache checks it when the request is opened.
     * The emotion array uses the keys "emotion" and "intensity", as produced by
     * the dialogue reply, for example ['emotion' => 'angry', 'intensity' => 'strong'].
     * Leaving speed, pitch, or language empty uses the connector's defaults.
     * The voice sample path is a WAV file the provider may clone the voice
     * from; TTSWrapper fills it from the voice sample cache for providers that
     * speak from samples.
     *
     * @param array<string, string> $emotion
     * @param array<string, mixed> $options Extra provider parameters for this request only.
     */
    public function __construct(
        string $text,
        public readonly string $cacheKey,
        string $voiceId = '',
        public readonly string $mood = '',
        public readonly array $emotion = [],
        public readonly ?float $speed = null,
        public readonly ?float $pitch = null,
        ?string $language = null,
        public readonly bool $replaceExisting = false,
        public readonly float $connectTimeout = 5.0,
        public readonly float $readTimeout = 30.0,
        public readonly float $totalTimeout = 60.0,
        public readonly int $maxResponseBytes = 16777216,
        public readonly array $options = [],
        public readonly ?string $voiceSamplePath = null,
        public readonly bool $omitPayloadLogs = false,
    ) {
        $this->text = trim($text);
        if ($this->text === '') {
            throw new InvalidArgumentException('A TTS request needs text to speak.');
        }

        $this->voiceId = trim($voiceId);

        $language = trim((string) $language);
        if ($language !== '' && self::optionalLanguage($language) === null) {
            throw new InvalidArgumentException("\"{$language}\" is not a language code such as \"en\" or \"en-US\".");
        }
        $this->language = $language === '' ? null : $language;

        foreach ($emotion as $key => $value) {
            if (!in_array($key, ['emotion', 'intensity'], true) || !is_string($value)) {
                throw new InvalidArgumentException('The emotion may only contain the text values "emotion" and "intensity".');
            }
        }

        if (($speed !== null && $speed <= 0) || ($pitch !== null && $pitch <= 0)) {
            throw new InvalidArgumentException('Speed and pitch must be positive when they are set.');
        }

        if ($connectTimeout <= 0 || $readTimeout <= 0 || $totalTimeout <= 0 || $maxResponseBytes <= 0) {
            throw new InvalidArgumentException('Timeouts and the response size limit must be positive.');
        }
    }

    /**
     * Returns the trimmed language code from an optional hint, or null when the hint is not text,
     * is blank, or is not a language code, so the connector's language is used instead.
     */
    public static function optionalLanguage(mixed $language): ?string
    {
        if (!is_string($language)) {
            return null;
        }
        $language = trim($language);

        return preg_match('/^[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{2,4})?$/', $language) === 1 ? $language : null;
    }

    /**
     * Returns the emotion name, such as "angry", or an empty string when none was given.
     */
    public function getEmotionName(): string
    {
        return strtolower(trim($this->emotion['emotion'] ?? ''));
    }

    /**
     * Returns the emotion strength, such as "strong", or an empty string when none was given.
     */
    public function getEmotionIntensity(): string
    {
        return strtolower(trim($this->emotion['intensity'] ?? ''));
    }

    /**
     * Returns a copy of the request that speaks other text, keeping every other value.
     *
     * @throws InvalidArgumentException When the text is empty.
     */
    public function withText(string $text): self
    {
        return new self(
            text: $text,
            cacheKey: $this->cacheKey,
            voiceId: $this->voiceId,
            mood: $this->mood,
            emotion: $this->emotion,
            speed: $this->speed,
            pitch: $this->pitch,
            language: $this->language,
            replaceExisting: $this->replaceExisting,
            connectTimeout: $this->connectTimeout,
            readTimeout: $this->readTimeout,
            totalTimeout: $this->totalTimeout,
            maxResponseBytes: $this->maxResponseBytes,
            options: $this->options,
            voiceSamplePath: $this->voiceSamplePath,
            omitPayloadLogs: $this->omitPayloadLogs,
        );
    }

    /**
     * Returns a copy of the request that uses another voice, keeping every other value.
     */
    public function withVoiceId(string $voiceId): self
    {
        return new self(
            text: $this->text,
            cacheKey: $this->cacheKey,
            voiceId: $voiceId,
            mood: $this->mood,
            emotion: $this->emotion,
            speed: $this->speed,
            pitch: $this->pitch,
            language: $this->language,
            replaceExisting: $this->replaceExisting,
            connectTimeout: $this->connectTimeout,
            readTimeout: $this->readTimeout,
            totalTimeout: $this->totalTimeout,
            maxResponseBytes: $this->maxResponseBytes,
            options: $this->options,
            voiceSamplePath: $this->voiceSamplePath,
            omitPayloadLogs: $this->omitPayloadLogs,
        );
    }

    /**
     * Returns a copy of the request that publishes its audio under another cache key, keeping every other value.
     *
     * Drivers use it to replace the caller's key with one that also names the
     * provider, voice and settings the audio is made with.
     */
    public function withCacheKey(string $cacheKey): self
    {
        return new self(
            text: $this->text,
            cacheKey: $cacheKey,
            voiceId: $this->voiceId,
            mood: $this->mood,
            emotion: $this->emotion,
            speed: $this->speed,
            pitch: $this->pitch,
            language: $this->language,
            replaceExisting: $this->replaceExisting,
            connectTimeout: $this->connectTimeout,
            readTimeout: $this->readTimeout,
            totalTimeout: $this->totalTimeout,
            maxResponseBytes: $this->maxResponseBytes,
            options: $this->options,
            voiceSamplePath: $this->voiceSamplePath,
            omitPayloadLogs: $this->omitPayloadLogs,
        );
    }

    /**
     * Returns a copy of the request with other extra provider parameters, keeping every other value.
     *
     * Drivers that send request options put them in the provider body, so they also change its cache key.
     *
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): self
    {
        return new self(
            text: $this->text,
            cacheKey: $this->cacheKey,
            voiceId: $this->voiceId,
            mood: $this->mood,
            emotion: $this->emotion,
            speed: $this->speed,
            pitch: $this->pitch,
            language: $this->language,
            replaceExisting: $this->replaceExisting,
            connectTimeout: $this->connectTimeout,
            readTimeout: $this->readTimeout,
            totalTimeout: $this->totalTimeout,
            maxResponseBytes: $this->maxResponseBytes,
            options: $options,
            voiceSamplePath: $this->voiceSamplePath,
            omitPayloadLogs: $this->omitPayloadLogs,
        );
    }

    /**
     * Returns a copy of the request that gives the provider a WAV sample of the voice, keeping every other value.
     */
    public function withVoiceSamplePath(string $voiceSamplePath): self
    {
        return new self(
            text: $this->text,
            cacheKey: $this->cacheKey,
            voiceId: $this->voiceId,
            mood: $this->mood,
            emotion: $this->emotion,
            speed: $this->speed,
            pitch: $this->pitch,
            language: $this->language,
            replaceExisting: $this->replaceExisting,
            connectTimeout: $this->connectTimeout,
            readTimeout: $this->readTimeout,
            totalTimeout: $this->totalTimeout,
            maxResponseBytes: $this->maxResponseBytes,
            options: $this->options,
            voiceSamplePath: $voiceSamplePath,
            omitPayloadLogs: $this->omitPayloadLogs,
        );
    }
}
