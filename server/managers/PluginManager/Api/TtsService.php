<?php

/**
 * tts(): lets a plugin voice a line with the user's TTS connectors.
 *
 * Lines use the speaker's own voice, connector and voice filter, as core's dialogue does, and pass the tts.text hook.
 * Synthesis blocks until the audio is made, so call synthesize() in workers, routes and deferred hooks; inside a
 * filter, event or action the game waits on it throws a LogicException.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

interface TtsService
{
    /**
     * Voices one line and returns its audio file in chim's dialogue audio cache, or null when no voice could be made.
     *
     * $speaker is a character id or GameService::NARRATOR (the shipped narrator's voice). $text is 1 to 500
     * characters. file is the cache file name the game fetches, as in dialogue results; path is where chim keeps it.
     *
     * @return array{file: string, path: string, bytes: int}|null
     * @throws \InvalidArgumentException When the speaker or the text is not acceptable.
     * @throws \LogicException When called inside a filter, event or action the game waits on.
     */
    public function synthesize(int|string $speaker, string $text): ?array;

    /**
     * Voices one line with a connector and voice the plugin chooses, and returns its audio file as synthesize() does.
     *
     * $connectorSetting names a setting of type tts_connector; a setting holding 0 uses the Global NPC voice
     * connector. $voice is that connector's voice id, at most 200 characters; '' uses the connector's default voice.
     * $text is 1 to 500 characters. Returns null when no connector is chosen or synthesis fails.
     *
     * @return array{file: string, path: string, bytes: int}|null
     * @throws \InvalidArgumentException When the setting, the voice or the text is not acceptable.
     * @throws \LogicException When called inside a filter, event or action the game waits on.
     */
    public function synthesizeWith(string $connectorSetting, string $voice, string $text): ?array;

    /**
     * Speaks one fixed line in game without the LLM; the same as game()->say().
     *
     * @param array{delay_seconds?: int, voice?: bool} $options
     * @throws \InvalidArgumentException When the speaker, the text or an option is not acceptable.
     */
    public function speak(int|string $speaker, string $text, array $options = []): bool;
}
