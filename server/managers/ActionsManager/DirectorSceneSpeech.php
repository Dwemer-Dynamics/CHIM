<?php

/**
 * Chooses the audio file name for each spoken Director scene line.
 *
 * The voice is the NPC voice dialogue already uses. The plan stores only the
 * cache file name, the same kind of name dialogue.result puts in speech.audio_file.
 * A missing connector, a failed synthesis, or a name the game cannot use leaves
 * the line as text. The synthesizer is supplied by the caller so a test can
 * answer without a provider.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\Entities\System\Npc;
use Chim\Drivers\Tts\Audio\VoiceFilter;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Drivers\Tts\NpcVoiceFallback;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Lib\Logger;
use Chim\Managers\CharacterManager\NpcDialogueAudio;
use Chim\Managers\CharacterManager\NpcVoice;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Throwable;

final class DirectorSceneSpeech
{
    /** The cache file name on a published line. Empty means the game shows the text only. */
    public const AUDIO_FILE = 'audio_file';

    /** The longest file name the scene player will accept. */
    public const MAX_FILE_BYTES = 128;

    /**
     * Adds audio_file to every line. A line that cannot be voiced keeps an empty name.
     *
     * @param array<string, mixed> $plan
     * @param callable(array{rid: string, character_id: int, name: string, text: string, delivery: array<string, string>}): ?array{cache_key: string, audio_path: string, audio_bytes: int, from_cache: bool} $synthesize
     * @return array<string, mixed>
     */
    public static function attach(array $plan, callable $synthesize): array
    {
        $lines = $plan['lines'] ?? null;
        if (!is_array($lines)) {
            return $plan;
        }
        foreach ($lines as $index => $line) {
            if (!is_array($line)) {
                continue;
            }
            $speaker = [
                'rid' => is_string($line['speaker_rid'] ?? null) ? $line['speaker_rid'] : '',
                'character_id' => is_int($line['speaker_character_id'] ?? null) ? $line['speaker_character_id'] : 0,
                'name' => is_string($line['speaker_name'] ?? null) ? $line['speaker_name'] : '',
                'text' => is_string($line['text'] ?? null) ? $line['text'] : '',
                'delivery' => is_array($line[DirectorScenePerformance::DELIVERY] ?? null) ? $line[DirectorScenePerformance::DELIVERY] : [],
            ];
            $file = '';
            try {
                $audio = $synthesize($speaker);
                $file = self::cacheFile(is_array($audio) ? ($audio['cache_key'] ?? null) : null) ?? '';
            } catch (Throwable $exception) {
                Logger::log(Logger::ERROR, 'DirectorSceneSpeech', 'Scene line sent without audio: ' . $exception::class);
            }
            $lines[$index][self::AUDIO_FILE] = $file;
        }
        $plan['lines'] = $lines;

        return $plan;
    }

    /**
     * Speaks one line with the NPC's stored voice and the connector dialogue uses.
     *
     * Null when no connector is chosen or synthesis does not finish. The caller
     * then publishes the line as text.
     *
     * @param array{rid: string, character_id: int, name: string, text: string, delivery: array<string, string>} $speaker
     * @return array{cache_key: string, audio_path: string, audio_bytes: int, from_cache: bool}|null
     */
    public static function forNpc(array $speaker, string $requestId): ?array
    {
        $characterId = $speaker['character_id'];
        $connectorId = NpcVoice::connectorId($characterId);
        if ($connectorId === null || $speaker['text'] === '') {
            return null;
        }
        $stored = null;
        try {
            $stored = Npc::findVoiceId($characterId);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'DirectorSceneSpeech', "Voice of character {$characterId} unavailable: " . $exception::class);
            $stored = false;
        }
        $details = null;
        try {
            $resolved = RuntimeReferenceResolver::createDefault()->resolve(
                ActorReferenceResolver::REFERENCE_TYPE,
                $speaker['rid'],
                $requestId
            );
            if ($resolved->isResolved() && $resolved->stableId === $characterId && $resolved->rid === $speaker['rid']) {
                $details = $resolved->details;
            }
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'DirectorSceneSpeech', 'Scene speaker was not resolved for a fallback voice: ' . $exception::class);
        }
        $voice = NpcVoiceFallback::choose($stored, null, $details, true);
        $filterId = VoiceFilterCatalog::NONE;
        try {
            $filterId = Npc::findVoiceFilter($characterId);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'DirectorSceneSpeech', "Voice filter of character {$characterId} unavailable: " . $exception::class);
        }
        $filter = $filterId === VoiceFilterCatalog::NONE
            ? null
            : new VoiceFilter(new AudioCache(AudioCache::getDefaultDirectory()));

        return NpcDialogueAudio::synthesize(
            ['dialogue' => ['mood' => '']],
            ['character' => $speaker['name'], ...$speaker['delivery']],
            $speaker['text'],
            $voice,
            $connectorId,
            $filter,
            $filterId,
            $requestId,
        );
    }

    /**
     * Returns a cache file name the scene player can store, or null when it cannot.
     *
     * A directory, a parent segment, or any other character is refused. The
     * filesystem path of the file is never published.
     */
    public static function cacheFile(mixed $name): ?string
    {
        if (!is_string($name) || $name === '' || strlen($name) > self::MAX_FILE_BYTES || str_contains($name, '..')) {
            return null;
        }
        if (preg_match('/\A[A-Za-z0-9_.-]+\z/', $name) !== 1) {
            return null;
        }

        return $name;
    }
}
