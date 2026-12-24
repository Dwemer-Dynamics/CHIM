<?php

/** Reuses neutral clips across direct conversations with the same resolved voice. */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\Entities\System\TtsConnector;
use Chim\Core\Entities\System\TtsFiller;
use Chim\Drivers\Tts\Audio\VoiceFilter;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Drivers\Tts\NpcVoiceFallback;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use RuntimeException;
use Throwable;

final class FillerVoices {
    // Keep the existing client limit, rotating the selection across the full library.
    private const OFFER_LIMIT = 6;

    /** One bank per effective voice, independent of actor, playthrough and mood. */
    private function __construct(
        private readonly TTSWrapper $tts,
        private readonly AudioCache $cache,
        private readonly string $voice,
        private readonly string $filter,
        private readonly ?string $language,
        private readonly array $clips
    ) {
    }

    /** A normal request never waits for the background job, even during its idle check. */
    public static function beginDialogue(): mixed {
        $directory = AudioCache::getDefaultDirectory();
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return null;
        }
        $lease = @fopen($directory . '/.dialogue.lock', 'c+');
        if (!$lease || !flock($lease, LOCK_SH | LOCK_NB)) {
            return null;
        }
        return $lease;
    }

    /** Resolve locally only. A missing voice must never start a clone or a provider call on admission. */
    public static function forVoice(?int $connectorId, array $proposal, string $filter, string $language): self {
        $connector = $connectorId === null ? null : TtsConnector::findById($connectorId);
        if ($connector === null) {
            throw new RuntimeException('No voice connector.');
        }
        $tts = TTSWrapper::fromConnector($connector);
        $voice = $tts->resolveVoiceId(NpcVoiceFallback::requestedVoice($tts, $proposal)[0]);
        $sample = null;
        if ($voice !== '' && ($tts->getCapabilities()['voice_samples'] ?? false)) {
            $samples = new VoiceSampleCache(VoiceSampleCache::getDefaultDirectory());
            $sample = $samples->currentSha256($voice);
        }
        $identity = hash('sha256', serialize([
            $connectorId, $connector->getDriver(), $connector->getMetadata(), $connector->getUrl(),
            $connector->getApiBadgeId(), $connector->getVoiceField(), $voice, $sample, $filter, VoiceFilterCatalog::graph($filter), $language,
        ]));
        $clips = [];
        foreach (TtsFiller::enabledLines() as $text) {
            $clips[hash('sha256', $identity . '|' . $text) . '.wav'] = $text;
        }
        return new self($tts, new AudioCache(AudioCache::getDefaultDirectory()), $voice, $filter,
            $language === 'auto' ? null : TTSRequest::optionalLanguage($language), $clips);
    }

    /** Only finished WAVs are offered. The client never requests synthesis on a miss. */
    public function available(): array {
        $ready = [];
        foreach ($this->clips as $key => $text) {
            if ($this->cache->exists($key)) {
                $ready[] = ['file' => $key, 'text' => $text];
            }
        }
        shuffle($ready);
        return array_slice($ready, 0, self::OFFER_LIMIT);
    }

    /** One producer across PHP workers. Yield to new dialogue and bound time spent after the reply. */
    public function warm(): void {
        try {
            $missing = array_filter($this->clips, fn (string $key): bool => !$this->cache->exists($key), ARRAY_FILTER_USE_KEY);
            if (!$missing) {
                return;
            }
            $worker = @fopen(AudioCache::getDefaultDirectory() . '/.filler.lock', 'c+');
            $activity = @fopen(AudioCache::getDefaultDirectory() . '/.dialogue.lock', 'c+');
            if (!$worker || !$activity || !flock($worker, LOCK_EX | LOCK_NB)) {
                return;
            }
            $deadline = hrtime(true) + 10_000_000_000;
            $idle = static function () use ($activity, $deadline): bool {
                if (hrtime(true) >= $deadline || !flock($activity, LOCK_EX | LOCK_NB)) {
                    return false;
                }
                return flock($activity, LOCK_UN);
            };
            // A voice with many custom lines should not monopolize the provider.
            foreach (array_slice($missing, 0, self::OFFER_LIMIT, true) as $key => $text) {
                clearstatcache(true, $this->cache->getPath($key));
                if ($this->cache->exists($key)) {
                    continue;
                }
                if (!$idle() || !(new ConfigManager())->isOn(ConfigManager::TTS_FILLER_VOICES)) {
                    return;
                }
                if (!in_array($text, TtsFiller::enabledLines(), true)) {
                    continue;
                }
                // Filtered output gets a separate name so a dry file is never mistaken for a finished clip.
                $filtered = $this->filter !== VoiceFilterCatalog::NONE;
                $dry = $filtered ? hash('sha256', 'dry|' . $key) . '.wav' : $key;
                $request = new TTSRequest($text, $dry, $this->voice, language: $this->language,
                    connectTimeout: 2, readTimeout: 8, totalTimeout: 10);
                $job = $this->tts->open($request, applyTextHook: false, applyPronunciation: false);
                try {
                    while (!$job->isComplete() && $job->getConnection() !== null && !$job->getConnection()->poll()) {
                        usleep(25000);
                        if (!$idle()) {
                            return;
                        }
                    }
                    $result = $this->tts->process($job);
                    if (!$result->isCompleted() || !$result->audioPath) {
                        return;
                    }
                    if (!$idle()) {
                        return;
                    }
                    if ($filtered) {
                        $result = (new VoiceFilter($this->cache))->apply($result, $this->filter);
                    }
                    // Drivers fingerprint their final payload, so their published name can differ from ours.
                    // Publish an atomic alias to the same WAV without copying the recording.
                    if (!$result->audioPath || ($result->cacheKey !== $key
                        && !@link($result->audioPath, $this->cache->getPath($key)) && !$this->cache->exists($key))) {
                        throw new RuntimeException('Cannot publish filler audio.');
                    }
                } finally {
                    $this->tts->close($job);
                }
            }
        } catch (Throwable $failure) {
            Logger::log(Logger::WARN, 'FillerVoices', 'Background voice skipped: ' . $failure::class);
        }
    }
}
