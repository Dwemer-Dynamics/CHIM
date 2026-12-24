<?php

/**
 * The operations every TTS driver offers, so the wrapper can use any provider the same way.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts;

use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\Exception\TTSException;
use Chim\Drivers\Tts\Exception\TTSUnsupportedOperationException;

interface TTSDriverInterface
{
    /**
     * Returns the driver name stored in core_tts_connector.driver, such as "pockettts".
     */
    public function getName(): string;

    /**
     * Starts producing audio and returns a job without waiting for the audio to arrive.
     *
     * When audio for the cache key already exists and the request does not ask
     * for replacement, the returned job is already completed.
     *
     * @throws TTSException When the request cannot be started.
     */
    public function open(TTSRequest $request): TTSJob;

    /**
     * Waits until the job's audio has arrived and is published, then reports the result.
     *
     * @throws TTSException When the provider, the network, the time limits, or the file write fails.
     */
    public function process(TTSJob $job): TTSProcessResult;

    /**
     * Releases the job's connection and temporary file. Safe to call in any state, any number of times.
     */
    public function close(TTSJob $job): void;

    /**
     * Produces audio and waits for it, returning the published file path or false when it failed.
     *
     * The failure is logged. The emotion array uses the keys "emotion" and "intensity".
     *
     * @param array<string, string> $emotion
     */
    public function synthesize(
        string $text,
        string $cacheKey,
        string $mood,
        array $emotion,
        string $voiceId,
        ?float $speed = null,
        ?float $pitch = null,
        ?string $language = null
    ): string|false;

    /**
     * Overrides provider settings, such as the model, for the following requests.
     *
     * @param array<string, scalar> $params
     * @throws TTSConfigurationException When a setting is unknown or has the wrong type.
     */
    public function configure(array $params): void;

    /**
     * Describes what the provider can do: languages, emotion, non-verbal sounds, prompts, and cloning.
     *
     * @return array<string, mixed>
     */
    public function getCapabilities(): array;

    /**
     * Returns the non-verbal sound tags the provider understands, without brackets, such as "laugh".
     *
     * @return array<int, string>
     */
    public function getNonVerbalTags(): array;

    /**
     * Creates a provider voice from a WAV sample and an optional transcript, returning the new voice ID.
     *
     * @throws TTSUnsupportedOperationException When the provider cannot clone voices.
     * @throws TTSException When the sample is invalid or the provider rejects it.
     */
    public function cloneVoice(string $voiceId, string $audio, ?string $text = null): string;

    /**
     * Lists the voices the provider offers, each with at least an "id" and a "name".
     *
     * @return array<int, array<string, mixed>>
     * @throws TTSUnsupportedOperationException When the provider cannot list voices.
     * @throws TTSException When the provider cannot be reached.
     */
    public function listVoices(): array;

    /**
     * Returns the provider voice that will actually speak for a requested voice, such as a Skyrim voice type.
     *
     * Callers use it to keep audio of different provider voices apart in the cache.
     */
    public function resolveVoiceId(string $voiceId): string;

    /**
     * Tells whether a game voice name, such as "malenord", is one this connector really speaks, without contacting the provider.
     *
     * True only when the connector maps the name explicitly, or the provider
     * speaks it from a sample it can use. A fallback voice is chosen only then.
     *
     * @param string|null $cachedSamplePath The voice sample cache's file for the name, when the provider speaks from samples.
     */
    public function speaksGameVoice(string $voiceId, ?string $cachedSamplePath): bool;
}
