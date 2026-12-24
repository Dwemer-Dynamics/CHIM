<?php

/**
 * One plugin's TtsService: voices fixed lines with the speaker's own voice, or with a connector and voice the plugin
 * chooses, for tts() and game()->say().
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Drivers\Tts\Audio\VoiceFilter;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Lib\Logger;
use Chim\Managers\CharacterManager\NpcDialogueAudio;
use Chim\Managers\CharacterManager\NpcVoice;
use Chim\Managers\PluginManager\Api\GameService;
use Chim\Managers\PluginManager\Api\TtsService;
use Chim\Managers\Narrator\NarratorAuthoring;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class HostTtsService implements TtsService
{
    public const MAX_TEXT_CHARACTERS = 500;
    private const MAX_VOICE_CHARACTERS = 200;

    /**
     * @param \Closure(): GameService $game Returns the plugin's game service, for speak().
     * @param (\Closure(string, string): int)|null $connectorOf Returns the connector id a tts_connector setting holds;
     *        null when the service has no plugin settings (game()->say()), which refuses synthesizeWith().
     */
    public function __construct(private readonly string $pluginId, private readonly \Closure $game, private readonly ?\Closure $connectorOf = null)
    {
    }

    /**
     * Voices one line with the NPC's or the narrator's voice; null when no connector is set or synthesis fails.
     */
    public function synthesize(int|string $speaker, string $text): ?array
    {
        if (PluginHost::inSynchronousHook()) {
            throw new LogicException('Voicing a line blocks until the audio is made, so tts()->synthesize() and a voiced game()->say()'
                . " cannot run in a filter, event or action the game waits on. Pass ['voice' => false] to say(), or call it from a"
                . ' deferred event, a worker or a route.');
        }
        $text = self::checkedText($text);
        if (is_string($speaker) && $speaker !== GameService::NARRATOR) {
            throw new InvalidArgumentException('The speaker is a character id or GameService::NARRATOR.');
        }
        Database::boot();
        if (is_int($speaker) && ($speaker < 1 || Npc::findByCharacterId($speaker) === null)) {
            throw new InvalidArgumentException("Character {$speaker} is not a registered NPC.");
        }

        return $this->voiced(static fn (string $requestId): ?array
            => is_int($speaker) ? self::npcAudio($speaker, $text, $requestId) : self::narratorAudio($text));
    }

    /**
     * Voices one line with the connector a tts_connector setting names and the voice the plugin gives.
     */
    public function synthesizeWith(string $connectorSetting, string $voice, string $text): ?array
    {
        if (PluginHost::inSynchronousHook()) {
            throw new LogicException('Voicing a line blocks until the audio is made, so tts()->synthesizeWith() cannot run in a filter,'
                . ' event or action the game waits on. Call it from a deferred event, a worker or a route.');
        }
        if ($this->connectorOf === null) {
            throw new LogicException('This TTS service has no plugin settings to read a connector from; use $context->tts().');
        }
        $text = self::checkedText($text);
        $voice = trim($voice);
        if (!mb_check_encoding($voice, 'UTF-8') || mb_strlen($voice) > self::MAX_VOICE_CHARACTERS || preg_match('/\p{Cc}/u', $voice) === 1) {
            throw new InvalidArgumentException('A voice id takes at most ' . self::MAX_VOICE_CHARACTERS . ' characters on one line.');
        }
        $selected = ($this->connectorOf)($connectorSetting, 'tts_connector');
        Database::boot();
        $connectorId = $selected > 0 ? $selected : NpcVoice::forProfile(null)['connector_id'];
        if ($connectorId === null) {
            return null;
        }

        return $this->voiced(static fn (): ?array => self::connectorAudio($connectorId, $voice, $text, 'plugin-voice'));
    }

    /**
     * Runs one voice call under a plugin request id and returns its audio file, or null when it made none or failed.
     *
     * The voice call's row in the speech log carries this id as its request, so it shows which plugin made it.
     *
     * @param \Closure(string): (array{cache_key: string, audio_path: string, audio_bytes: int, from_cache: bool}|null) $make
     * @return array{file: string, path: string, bytes: int}|null
     */
    private function voiced(\Closure $make): ?array
    {
        $requestId = 'plugin-' . $this->pluginId . '-' . bin2hex(random_bytes(6));
        $outerRequestId = Logger::requestId();
        Logger::setRequestId($requestId);
        try {
            $audio = $make($requestId);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'Plugins', "Plugin '{$this->pluginId}' line {$requestId} has no voice: " . $exception::class);

            return null;
        } finally {
            Logger::setRequestId($outerRequestId);
        }

        return $audio === null ? null : ['file' => $audio['cache_key'], 'path' => $audio['audio_path'], 'bytes' => $audio['audio_bytes']];
    }

    /**
     * Speaks one fixed line in game through game()->say().
     */
    public function speak(int|string $speaker, string $text, array $options = []): bool
    {
        return ($this->game)()->say($speaker, $text, $options);
    }

    /**
     * Returns the line trimmed, or throws when it is empty, too long or not UTF-8.
     *
     * @throws InvalidArgumentException When the text is not acceptable.
     */
    public static function checkedText(string $text): string
    {
        $text = trim($text);
        if ($text === '' || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > self::MAX_TEXT_CHARACTERS) {
            throw new InvalidArgumentException('A line takes 1 to ' . self::MAX_TEXT_CHARACTERS . ' characters of valid UTF-8.');
        }

        return $text;
    }

    /**
     * Voices the line with the NPC's stored voice, connector and voice filter.
     *
     * @return array{cache_key: string, audio_path: string, audio_bytes: int, from_cache: bool}|null
     */
    private static function npcAudio(int $characterId, string $text, string $requestId): ?array
    {
        $connectorId = NpcVoice::connectorId($characterId);
        if ($connectorId === null) {
            return null;
        }
        $voiceId = Npc::findVoiceId($characterId);
        $voice = ['voice_id' => is_string($voiceId) ? $voiceId : '', 'fallback_voice_id' => null];
        $filterId = Npc::findVoiceFilter($characterId);
        $filter = $filterId === VoiceFilterCatalog::NONE ? null : new VoiceFilter(new AudioCache(AudioCache::getDefaultDirectory()));
        $name = Npc::findByCharacterId($characterId)?->getCanonicalName() ?? '';

        return NpcDialogueAudio::synthesize(
            ['dialogue' => ['mood' => '']],
            ['character' => $name, 'emotion' => '', 'emotion_intensity' => ''],
            $text,
            $voice,
            $connectorId,
            $filter,
            $filterId,
            $requestId
        );
    }

    /**
     * Voices the line with the shipped narrator's voice into the shared dialogue audio cache, as Interact narration does.
     *
     * @return array{cache_key: string, audio_path: string, audio_bytes: int, from_cache: bool}|null
     */
    private static function narratorAudio(string $text): ?array
    {
        $settings = NarratorAuthoring::defaultSettings();
        $connectorId = NpcVoice::forProfile($settings['profile_id'])['connector_id'];
        if ($connectorId === null) {
            return null;
        }

        return self::connectorAudio($connectorId, $settings['voice'], $text, 'plugin-narration');
    }

    /**
     * Voices the line with one connector and voice id into the shared dialogue audio cache, without a voice filter.
     *
     * $cacheLabel keeps lines voiced for different purposes apart in the cache.
     *
     * @return array{cache_key: string, audio_path: string, audio_bytes: int, from_cache: bool}|null
     */
    private static function connectorAudio(int $connectorId, string $voice, string $text, string $cacheLabel): ?array
    {
        $tts = TTSWrapper::fromConnectorId($connectorId);
        $job = $tts->open(new TTSRequest(
            text: $text,
            cacheKey: hash('sha256', $cacheLabel . '|' . $text . '|' . $connectorId . '|' . $voice) . '.wav',
            voiceId: $tts->resolveVoiceId($voice),
        ));
        try {
            $result = $tts->process($job);
        } finally {
            $tts->close($job);
        }

        return $result->isCompleted() && $result->audioPath !== null ? [
            'cache_key' => $result->cacheKey,
            'audio_path' => $result->audioPath,
            'audio_bytes' => $result->audioBytes,
            'from_cache' => $result->fromCache,
        ] : null;
    }
}
