<?php

/**
 * The single entry point application code uses to produce speech with a configured TTS connector.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts;

use Chim\Core\Entities\Base\AbstractMediaRequestLog;
use Chim\Core\Entities\System\ApiBadge;
use Chim\Core\Entities\System\MediaRequestLog;
use Chim\Lib\SharedKeyUnavailableException;
use Chim\Core\Entities\System\TtsConnector;
use Chim\Drivers\Tts\Audio\VoiceFilter;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Drivers\Tts\Audio\VoiceSampleConverter;
use Chim\Drivers\Tts\Drivers\CartesiaDriver;
use Chim\Drivers\Tts\Drivers\ChatterboxDriver;
use Chim\Drivers\Tts\Drivers\HiggsTtsDriver;
use Chim\Drivers\Tts\Drivers\InworldDriver;
use Chim\Drivers\Tts\Drivers\OmniVoiceDriver;
use Chim\Drivers\Tts\Drivers\PocketTtsDriver;
use Chim\Drivers\Tts\Drivers\XttsFastApiDriver;
use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\Exception\TTSException;
use Chim\Drivers\Tts\Exception\TTSTimeoutException;
use Chim\Drivers\Tts\Http\CurlTtsTransport;
use Chim\Drivers\Tts\Http\TTSHttpTransportInterface;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\Storage\AudioCacheInterface;
use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use Chim\Drivers\Tts\Storage\VoiceSampleConflictException;
use Chim\Lib\DiagnosticEvents;
use Chim\Lib\Logger;
use Chim\Lib\PronunciationDictionary;
use Chim\Lib\PronunciationScope;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\TtsStudio\StudioFallbackOverrides;
use Chim\Managers\TtsStudio\StudioVoiceBindings;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\TtsTextPayload;
use Chim\Managers\PluginManager\PluginHost;
use InvalidArgumentException;
use Throwable;
use WeakMap;

final class TTSWrapper
{
    /** @var WeakMap<TTSJob, array{tempo?: float, pitch?: float, filter?: string}>|null Voice parameters tts.text asked for, by job. */
    private static ?WeakMap $voiceParams = null;

    /** Lists the installed driver identifiers without opening a provider or reading a credential. */
    public static function driverNames(): array
    {
        return array_keys(self::DRIVERS);
    }

    // Called only by the separate automatic sample worker. One local synthesis at a time, never queued.
    public static function warmGameVoice(TtsConnector $connector, string $voiceId): bool {
        if (!in_array($connector->getDriver(), ['pockettts', 'omnivoice'], true) || $connector->getApiBadgeId() !== null) {
            return false;
        }
        $voiceId = VoiceSampleCache::normalizeVoiceId($voiceId);
        $tts = self::fromConnector($connector);
        if (!($tts->driver instanceof PocketTtsDriver || $tts->driver instanceof OmniVoiceDriver)
            || !$tts->speaksGameVoice($voiceId)) {
            return false;
        }

        // A bounded set of recent successes survives independent HTTP workers. Rate limit failures too.
        $lock = fopen(VoiceSampleCache::getDefaultDirectory() . '/.warm.lock', 'c+');
        if ($lock === false) {
            return false;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return false;
            }
            $recent = json_decode(stream_get_contents($lock, 65536), true);
            $now = time();
            $key = hash('sha256', $connector->getId() . '/' . $tts->resolveVoiceId($voiceId));
            if (($recent['attempt'] ?? 0) > $now - 3 || ($recent[$key] ?? 0) > $now - 1800) {
                return false;
            }
            $recent = is_array($recent) ? array_filter($recent, static fn ($at) => is_int($at) && $at > $now - 1800) : [];
            $recent = array_slice($recent, -128, null, true);
            $recent['attempt'] = $now;
            $request = new TTSRequest('Hi.', 'warm.wav', $voiceId, connectTimeout: 0.3, readTimeout: 4.0,
                totalTimeout: 4.0, maxResponseBytes: 2097152, omitPayloadLogs: true);
            try {
                $ok = $tts->driver->warmVoice($tts->addVoiceSample($request));
                if ($ok) {
                    $recent[$key] = $now;
                }
                return $ok;
            } finally {
                rewind($lock);
                ftruncate($lock, 0);
                fwrite($lock, json_encode($recent, JSON_THROW_ON_ERROR));
            }
        } finally {
            fclose($lock);
        }
    }

    /** Returns the URL a connector of this driver calls: its own, or the driver's default when it has none. */
    public static function effectiveUrl(string $driver, ?string $url): string
    {
        $url = trim((string) $url);

        return $url !== '' ? $url : (string) (self::DRIVERS[strtolower(trim($driver))]['default_url'] ?? '');
    }

    // Driver names stored in core_tts_connector.driver, the classes that handle them,
    // and the URL used when the connector has none (null means a URL is required).
    private const DRIVERS = [
        'pockettts' => ['class' => PocketTtsDriver::class, 'default_url' => null],
        'chatterbox' => ['class' => ChatterboxDriver::class, 'default_url' => null],
        'xtts-fastapi' => ['class' => XttsFastApiDriver::class, 'default_url' => null],
        'higgs' => ['class' => HiggsTtsDriver::class, 'default_url' => HiggsTtsDriver::DEFAULT_URL],
        'omnivoice' => ['class' => OmniVoiceDriver::class, 'default_url' => null],
        'cartesia' => ['class' => CartesiaDriver::class, 'default_url' => CartesiaDriver::DEFAULT_URL],
        'inworld' => ['class' => InworldDriver::class, 'default_url' => InworldDriver::DEFAULT_URL],
    ];

    /**
     * Wraps an already configured driver; use fromConnector() or fromConnectorId().
     */
    private function __construct(
        private readonly TTSDriverInterface $driver,
        private readonly TTSDriverSettings $settings,
        private readonly VoiceSampleCache $voiceSamples,
    ) {
    }

    /**
     * Loads a connector from the database and creates a wrapper for it.
     *
     * @throws TTSConfigurationException When the connector does not exist or is incomplete.
     */
    public static function fromConnectorId(int $connectorId): self
    {
        $connector = TtsConnector::findById($connectorId);
        if ($connector === null) {
            self::rejectConfiguration("TTS connector #{$connectorId} does not exist.");
        }

        Logger::log(Logger::DEBUG, 'TTSWrapper', "Loading connector #{$connectorId}");

        return self::fromConnector($connector);
    }

    /**
     * Creates a wrapper for a connector, selecting the driver named in its "driver" column.
     *
     * The transport, audio cache and voice sample cache are only replaced in
     * tests; by default requests go over the network, audio is stored in the
     * application's audio cache and voice samples come from cache/voices.
     * There is no fallback: an unknown driver or incomplete settings stop here.
     *
     * @throws TTSConfigurationException When the connector cannot be used.
     */
    public static function fromConnector(
        TtsConnector $connector,
        ?TTSHttpTransportInterface $transport = null,
        ?AudioCacheInterface $audioCache = null,
        ?VoiceSampleCache $voiceSamples = null,
    ): self {
        $settings = self::buildSettings($connector);
        $transport ??= new CurlTtsTransport();
        $audioCache ??= new AudioCache(AudioCache::getDefaultDirectory());
        $voiceSamples ??= new VoiceSampleCache(VoiceSampleCache::getDefaultDirectory());

        try {
            $driverClass = self::DRIVERS[$settings->driver]['class'];
            $driver = new $driverClass($settings, $transport, $audioCache);
        } catch (TTSConfigurationException $exception) {
            self::rejectConfiguration($exception->getMessage());
        }

        return new self($driver, $settings, $voiceSamples);
    }

    /**
     * Reads an explicitly configured voice language without opening the driver or applying its default.
     */
    public static function configuredSpeechLanguage(TtsConnector $connector): ?string
    {
        $driver = strtolower(trim((string) $connector->getDriver()));
        $metadata = $connector->getMetadata() ?? [];
        if ($driver === 'omnivoice') {
            $library = $metadata['service_language'] ?? null;

            $resolved = is_string($library) ? OmniVoiceDriver::resolveServiceLanguage($library) : null;

            // Brazilian Portuguese is asked for as Portuguese.
            return $resolved === 'pt-br' ? 'pt' : $resolved;
        }

        $language = TTSRequest::optionalLanguage($metadata['language'] ?? null);
        if ($language === null) {
            return null;
        }

        $code = strtolower(str_replace('_', '-', $language));
        return match ($driver) {
            'xtts-fastapi' => $code === 'zh-cn' ? 'zh' : $code,
            'pockettts', 'cartesia' => $code,
            'chatterbox' => $code === 'en' || str_starts_with($code, 'en-') ? 'en' : null,
            'inworld' => match ($code) {
                'en-us' => 'en',
                'de-de' => 'de',
                'es-es' => 'es',
                'fr-fr' => 'fr',
                'ja-jp' => 'ja',
                'it-it' => 'it',
                'pt-br' => 'pt',
                'pl-pl' => 'pl',
                'ru-ru' => 'ru',
                'zh-cn' => 'zh',
                'ko-kr' => 'ko',
                default => $code,
            },
            default => null,
        };
    }

    /**
     * Stores a voice sample sent by the game, converted to WAV, so providers that speak from samples can use it.
     *
     * The sample replaces any earlier one for the voice, unless $keepExisting is
     * set (the DLL's automatic upload on NPC registration): then it is stored
     * with $autoScore and replaces only an automatic sample that scored lower,
     * never one exported or chosen in TTS Studio; otherwise the result says
     * "kept". It does not depend on a connector: every connector whose
     * provider speaks from samples finds it by the voice name in later requests.
     *
     * @param string $format The game file's type: "fuz", "xwm" or "wav".
     * @param array<string, scalar|null> $details Where the sample came from, such as "source_path".
     * @return array{voice_id: string, path?: string, bytes?: int, duration_seconds?: float, replaced: bool, kept?: true}
     * @throws InvalidArgumentException When the voice name, format or audio is not valid.
     * @throws TTSException When the audio cannot be converted or stored.
     */
    public static function storeVoiceSample(
        string $voiceId,
        string $audio,
        string $format,
        array $details = [],
        ?VoiceSampleCache $voiceSamples = null,
        ?VoiceSampleConverter $converter = null,
        bool $keepExisting = false,
        float $autoScore = 0.0,
    ): array {
        $voiceSamples ??= new VoiceSampleCache(VoiceSampleCache::getDefaultDirectory());
        $converter ??= new VoiceSampleConverter();
        $voiceId = VoiceSampleCache::normalizeVoiceId($voiceId);
        $kept = ['voice_id' => $voiceId, 'replaced' => false, 'kept' => true];
        // Checked before converting, so a voice whose sample stays costs no ffmpeg run.
        if ($keepExisting && !$voiceSamples->wouldReplace($voiceId, $autoScore)) {
            return $kept;
        }

        try {
            $wav = $converter->convert($audio, $format);
            $replaced = $voiceSamples->find($voiceId) !== null;
            $sampleDetails = ['format' => strtolower(trim($format))] + $details;
            if ($keepExisting) {
                // Compared again under the samples lock, so a sample stored meanwhile is not lost.
                $path = $voiceSamples->storeIfBetter($voiceId, $wav, $autoScore, $sampleDetails);
            } else {
                $path = $voiceSamples->store($voiceId, $wav, $sampleDetails);
            }
        } catch (VoiceSampleConflictException) {
            return $kept;
        } catch (InvalidArgumentException | TTSException $exception) {
            Logger::log(Logger::ERROR, 'TTSWrapper', "Voice sample for \"{$voiceId}\" not stored: {$exception->getMessage()}");
            throw $exception;
        }

        // The converter writes 16-bit mono PCM, two bytes for each sample after the 44-byte header.
        $duration = round(max(0, strlen($wav) - 44) / (2 * VoiceSampleConverter::SAMPLE_RATE), 2);
        Logger::log(Logger::INFO, 'TTSWrapper', "Stored voice sample \"{$voiceId}\" (" . strlen($wav) . " bytes, {$duration} s)");

        return [
            'voice_id' => $voiceId,
            'path' => $path,
            'bytes' => strlen($wav),
            'duration_seconds' => $duration,
            'replaced' => $replaced,
        ];
    }

    /**
     * Returns the name of the driver handling this connector.
     */
    public function getDriverName(): string
    {
        return $this->driver->getName();
    }

    /**
     * Returns the character field that holds the voice for this connector, such as "voiceid".
     */
    public function getVoiceField(): string
    {
        return $this->settings->voiceField;
    }

    /**
     * Returns the ID of the connector in use, or null for a connector that is not stored.
     */
    public function getConnectorId(): ?int
    {
        return $this->settings->connectorId;
    }

    /**
     * Returns the provider voice that will speak for a requested voice, such as a Skyrim voice type.
     *
     * Callers put it in audio cache keys, so audio made with another voice is never reused.
     */
    public function resolveVoiceId(string $voiceId): string
    {
        if (trim($voiceId) === '') {
            $voiceId = $this->genderDefaultVoiceId('male');
        }

        return $this->driver->resolveVoiceId($voiceId);
    }

    /**
     * Returns the connector's explicit male or female default voice ID, or '' when it has none.
     *
     * Only the metadata keys default_male_voice_id and default_female_voice_id
     * are read, and only when the value is non-blank text. fallback_male,
     * fallback_female, numbers, and form descriptions are left unused. The
     * ID is not checked against the provider; the caller resolves it with
     * resolveVoiceId().
     *
     * @param string|null $gender "male" or "female"; any other value selects nothing.
     */
    public function genderDefaultVoiceId(?string $gender): string
    {
        $key = match ($gender) {
            'male' => 'default_male_voice_id',
            'female' => 'default_female_voice_id',
            default => null,
        };
        if ($key === null) {
            return '';
        }
        $value = $this->settings->metadata[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return '';
        }

        return trim($value);
    }

    /** A failed sync must not turn a built-in game voice or a local sample into a provider ID. */
    public function isGameVoiceName(string $voiceId): bool {
        $name = strtolower(trim($voiceId));
        foreach (StudioFallbackOverrides::RACES as $race) {
            if ($name === $race['male'] || $name === $race['female']) {
                return true;
            }
        }

        return $this->voiceSamples->find($voiceId) !== null;
    }

    /**
     * Tells whether this connector really speaks a game voice name, such as "malenord", without contacting the provider.
     *
     * True when the connector maps the name explicitly (an identity mapping
     * included), or when its provider speaks from samples and would use one for
     * the name: the same cached sample open() would add.
     */
    public function speaksGameVoice(string $voiceId): bool
    {
        if (trim($voiceId) === '') {
            return false;
        }
        $samplePath = ($this->driver->getCapabilities()['voice_samples'] ?? false) === true ? $this->voiceSamples->find($voiceId) : null;

        return $this->driver->speaksGameVoice($voiceId, $samplePath);
    }

    /**
     * Starts producing audio and returns a job without waiting for it.
     *
     * Other work can be done before the job is processed.
     *
     * @throws TTSException When the request cannot be started.
     */
    public function open(
        TTSRequest $request,
        bool $applyTextHook = true,
        bool $applyPronunciation = true,
        ?PronunciationScope $scope = null,
        ?string $soundTag = null,
        bool $protectInlineTags = false,
    ): TTSJob {
        if ($request->voiceId === '' && $request->voiceSamplePath === null) {
            $maleDefault = $this->genderDefaultVoiceId('male');
            if ($maleDefault !== '') {
                $request = $request->withVoiceId($maleDefault);
            }
        }
        // No scope matches only global rules. applyPronunciation false speaks the written line, scope included.
        $text = $applyPronunciation ? $this->pronunciation()->apply($request->text, $scope) : $request->text;
        $voiceParams = [];
        if ($applyTextHook) {
            $spoken = $this->spokenText($text, $request->voiceId, $request->language);
            $text = $spoken->text;
            $voiceParams = $spoken->voiceParams;
            // Sampling parameters a plugin asked for reach only drivers that send request options.
            if ($spoken->providerParams !== []) {
                $request = $request->withOptions(array_replace($request->options, $spoken->providerParams));
            }
        }
        // Brackets in dialogue can be literal text. Only the approved sound becomes provider markup.
        if ($protectInlineTags) {
            $text = strtr($text, '[]', '()');
        }
        if ($soundTag !== null && trim($text) !== ''
            && preg_match('/^[a-z0-9_]{1,32}$/D', $soundTag) === 1
            && ($this->getCapabilities()['supports_non_verbal_sounds'] ?? false) === true) {
            $text = '[' . $soundTag . '] ' . $text;
        }
        if ($text !== $request->text) {
            $request = $request->withText($text);
        }

        $started = microtime(true);
        try {
            $job = $this->driver->open($this->addVoiceSample($request));
        } catch (TTSException $exception) {
            $this->journalFailure($exception);
            $this->recordCall($request, $started, null, $exception);
            throw $exception;
        }
        if ($voiceParams !== []) {
            self::$voiceParams ??= new WeakMap();
            self::$voiceParams[$job] = $voiceParams;
        }

        return $job;
    }

    /**
     * Waits until the job's audio is published and reports the result.
     *
     * @throws TTSException When the provider, the network, the time limits, or the file write fails.
     */
    public function process(TTSJob $job): TTSProcessResult
    {
        $started = microtime(true) - $job->getSecondsSinceStart();
        try {
            $result = $this->driver->process($job);
        } catch (TTSException $exception) {
            $this->journalFailure($exception);
            $this->recordCall($job->getRequest(), $started, null, $exception, $job->getVoiceUsed());
            throw $exception;
        }
        $this->recordCall($job->getRequest(), $started, $result, null, $job->getVoiceUsed());
        if (is_string($result->audioPath) && $result->audioPath !== '') {
            DiagnosticEvents::recover(DiagnosticEvents::TTS_RECOVERED, ['connector_id' => $this->settings->connectorId]);
        }
        $voiceParams = self::$voiceParams[$job] ?? [];

        return $voiceParams === [] || !$result->isCompleted() ? $result : $this->withVoiceParams($result, $voiceParams);
    }

    /**
     * Applies the tempo, pitch, wobble, muffle and filter a plugin asked for in tts.text to finished speech.
     *
     * A failure is logged and the line keeps its unchanged voice: a voice effect must never cost a line its voice.
     *
     * @param array{tempo?: float, pitch?: float, wobble?: float, muffle?: float, filter?: string} $voiceParams
     */
    private function withVoiceParams(TTSProcessResult $result, array $voiceParams): TTSProcessResult
    {
        try {
            $filter = new VoiceFilter(new AudioCache(AudioCache::getDefaultDirectory()));
            $result = $filter->applyVoiceParams(
                $result,
                $voiceParams['tempo'] ?? 1.0,
                $voiceParams['pitch'] ?? 0.0,
                $voiceParams['wobble'] ?? 0.0,
                $voiceParams['muffle'] ?? 0.0,
            );

            return $filter->apply($result, $voiceParams['filter'] ?? VoiceFilterCatalog::NONE);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'TTSWrapper', 'Plugin voice parameters not applied, speaking the line unchanged: '
                . mb_substr($exception->getMessage(), 0, 300));

            return $result;
        }
    }

    /**
     * Records a speech failure in the diagnostic journal, per connector, without the provider's text.
     *
     * Every caller that opens and processes a job reaches this, NPC dialogue included.
     */
    private function journalFailure(TTSException $exception): void
    {
        $code = DiagnosticEvents::TTS_PROVIDER;
        if ($exception instanceof TTSConfigurationException) {
            $code = DiagnosticEvents::TTS_CONFIG;
        } elseif ($exception instanceof TTSTimeoutException) {
            $code = DiagnosticEvents::TTS_TIMEOUT;
        }
        DiagnosticEvents::failure($code, ['connector_id' => $this->settings->connectorId]);
    }

    /**
     * Stores the spoken text and how the call ended in the speech, transcription and vision log.
     *
     * The text is the one sent to the provider, after pronunciation rules and plugins changed it.
     */
    private function recordCall(TTSRequest $request, float $started, ?TTSProcessResult $result, ?TTSException $error, string $voiceUsed = ''): void
    {
        $details = ['voice' => $request->voiceId, 'voice_used' => $voiceUsed, 'language' => $request->language, 'cache_key' => $request->cacheKey];
        if ($result !== null) {
            $details += ['state' => $result->state->value, 'from_cache' => $result->fromCache, 'http_status' => $result->httpStatus,
                'audio_bytes' => $result->audioBytes];
        }
        $model = $this->settings->metadata['model'] ?? '';
        MediaRequestLog::record(AbstractMediaRequestLog::KIND_TTS, $started, $this->settings->connectorId, $this->getDriverName(),
            is_string($model) ? $model : '', $request->text, null, $details, $error);
    }

    /**
     * Releases the job's connection and temporary file. Safe to call in any state, any number of times.
     */
    public function close(TTSJob $job): void
    {
        $this->driver->close($job);
    }

    /**
     * Produces audio and waits for it, returning the published file path or false when it failed.
     *
     * @param array<string, string> $emotion Uses the keys "emotion" and "intensity".
     */
    public function synthesize(
        string $text,
        string $cacheKey,
        string $mood,
        array $emotion,
        string $voiceId,
        ?float $speed = null,
        ?float $pitch = null,
        ?string $language = null,
        ?PronunciationScope $scope = null,
    ): string|false {
        // Built here rather than by the driver, so the pronunciation rules, the text hook and the voice sample apply as in open().
        return $this->run(new TTSRequest(
            text: $text,
            cacheKey: $cacheKey,
            voiceId: $voiceId,
            mood: $mood,
            emotion: $emotion,
            speed: $speed,
            pitch: $pitch,
            language: $language,
        ), null, $scope);
    }

    /**
     * Gives the request the cached sample of its voice when the provider speaks from samples.
     *
     * A request that already carries a sample, has no voice, or goes to a
     * provider without sample support is left as it is.
     */
    private function addVoiceSample(TTSRequest $request): TTSRequest
    {
        if ($request->voiceSamplePath !== null || $request->voiceId === '' || ($this->driver->getCapabilities()['voice_samples'] ?? false) !== true) {
            return $request;
        }

        $samplePath = $this->voiceSamples->find($request->voiceId);

        return $samplePath === null ? $request : $request->withVoiceSamplePath($samplePath);
    }

    /**
     * Returns the global pronunciation rules (tts.pronunciation.*), read from the settings.
     *
     * Rules that cannot be read are logged and the text is spoken as written:
     * a pronunciation must never cost a line its voice.
     */
    private function pronunciation(): PronunciationDictionary
    {
        try {
            $config = new ConfigManager();

            return PronunciationDictionary::fromRules(
                $config->get(ConfigManager::TTS_PRONUNCIATION_RULES),
                $config->isOn(ConfigManager::TTS_PRONUNCIATION_DEFAULTS)
            );
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'TTSWrapper', 'Pronunciation rules unavailable, speaking the text as written: '
                . mb_substr($exception->getMessage(), 0, 300));

            return PronunciationDictionary::none();
        }
    }

    /**
     * Lets server plugins adjust the text before it is spoken, and ask for voice parameters (the tts.text hook).
     */
    private function spokenText(string $text, string $voiceId, ?string $language): TtsTextPayload
    {
        $payload = new TtsTextPayload($text, $voiceId, $language, $this->driver->getName());
        $plugins = PluginHost::shared();
        if (!$plugins->isUsed(Hooks::TTS_TEXT)) {
            return $payload;
        }

        return $plugins->filter(Hooks::TTS_TEXT, $payload);
    }

    /**
     * Opens a request, waits for its audio, and returns the published path or false when it failed.
     *
     * The completion callback receives the result once the audio is published.
     * The job is closed in every case; failures are logged by the driver.
     *
     * @param callable(TTSProcessResult): void|null $onComplete
     */
    public function run(TTSRequest $request, ?callable $onComplete = null, ?PronunciationScope $scope = null): string|false
    {
        $job = null;
        try {
            $job = $this->open($request, scope: $scope);
            $result = $this->process($job);
            if ($onComplete !== null) {
                $onComplete($result);
            }

            // open() and process() already wrote the journal entry for this outcome.
            return $result->audioPath ?? false;
        } catch (TTSException) {
            return false;
        } finally {
            if ($job !== null) {
                $this->close($job);
            }
        }
    }

    /**
     * Overrides provider settings, such as the model, for the following requests.
     *
     * @param array<string, scalar> $params
     * @throws TTSConfigurationException When a setting is unknown or has the wrong type.
     */
    public function configure(array $params): void
    {
        $this->driver->configure($params);
    }

    /**
     * Describes what the provider can do.
     *
     * @return array<string, mixed>
     */
    public function getCapabilities(): array
    {
        return $this->driver->getCapabilities();
    }

    /**
     * Returns the non-verbal sound tags the provider understands, without brackets.
     *
     * @return array<int, string>
     */
    public function getNonVerbalTags(): array
    {
        return $this->driver->getNonVerbalTags();
    }

    /**
     * Creates a provider voice from a WAV sample and an optional transcript, returning the new voice ID.
     *
     * @throws TTSException When cloning is not supported, the sample is invalid, or the provider rejects it.
     */
    public function cloneVoice(string $voiceId, string $audio, ?string $text = null): string
    {
        return $this->driver->cloneVoice($voiceId, $audio, $text);
    }

    /**
     * Lists the voices the provider offers.
     *
     * @return array<int, array<string, mixed>>
     * @throws TTSException When listing is not supported or the provider cannot be reached.
     */
    public function listVoices(): array
    {
        return $this->driver->listVoices();
    }

    /**
     * Turns the stored connector columns into typed driver settings and resolves the API key.
     *
     * The driver name is checked first, so an unknown driver is reported before
     * anything else is looked up.
     *
     * @throws TTSConfigurationException
     */
    private static function buildSettings(TtsConnector $connector): TTSDriverSettings
    {
        $connectorName = $connector->getId() === null ? 'The TTS connector' : "TTS connector #{$connector->getId()}";
        $driver = strtolower(trim((string) $connector->getDriver()));
        if (!isset(self::DRIVERS[$driver])) {
            self::rejectConfiguration(
                "{$connectorName} uses the unknown driver \"{$connector->getDriver()}\"; supported drivers are "
                . implode(', ', array_keys(self::DRIVERS)) . '.'
            );
        }

        $url = self::effectiveUrl($driver, $connector->getUrl());
        if ($url === '') {
            self::rejectConfiguration("{$connectorName} needs a URL.");
        }

        $voiceField = trim((string) $connector->getVoiceField());
        $metadata = self::readMetadata($connector, $connectorName);
        $studioVoices = StudioVoiceBindings::runtimeMap($connector);
        if ($studioVoices !== []) {
            $compat = $metadata['imported_chim_voice_compat'] ?? [];
            $compat = is_array($compat) ? $compat : [];
            $explicit = $compat['voice_map'] ?? [];
            $explicit = is_array($explicit) ? $explicit : [];
            $claimed = array_change_key_case($explicit, CASE_LOWER);
            $compat['voice_map'] = $explicit + array_diff_key($studioVoices, $claimed);
            $metadata['imported_chim_voice_compat'] = $compat;
        }

        return new TTSDriverSettings(
            driver: $driver,
            url: $url,
            apiKey: self::resolveApiKey($connector, $connectorName),
            connectorId: $connector->getId(),
            label: $connector->getLabel(),
            voiceField: $voiceField === '' ? 'voiceid' : $voiceField,
            metadata: $metadata,
            apiBadgeId: $connector->getApiBadgeId(),
        );
    }

    /**
     * Returns the connector metadata as provider values, without the form descriptions stored beside them.
     *
     * Connector metadata may hold a form description such as
     * {"type": "select", "values": [...], "description": "..."} in place of a value;
     * such entries describe a setting that was never filled in, so they are left
     * out and the driver uses its default.
     *
     * @return array<string, mixed>
     * @throws TTSConfigurationException When the metadata is not a JSON object.
     */
    private static function readMetadata(TtsConnector $connector, string $connectorName): array
    {
        $metadata = $connector->getMetadata() ?? [];
        if ($metadata !== [] && array_is_list($metadata)) {
            self::rejectConfiguration("{$connectorName} has metadata that is not a JSON object.");
        }

        return array_filter(
            $metadata,
            static fn (mixed $value): bool => !(is_array($value) && isset($value['type']) && array_key_exists('description', $value))
        );
    }

    /**
     * Looks up the API key for this connector.
     *
     * A set badge that is missing or empty is always an error. A badge linked
     * to a global key is resolved for this driver at the URL the driver calls;
     * a linked key that cannot be used refuses the connector, with no fallback
     * to a local value. With no badge, the one matching global key is used when
     * there is exactly one; otherwise the key is empty.
     *
     * @throws TTSConfigurationException
     */
    private static function resolveApiKey(TtsConnector $connector, string $connectorName): string
    {
        $badgeId = $connector->getApiBadgeId();
        try {
            $apiKey = ApiBadge::connectorKey($badgeId, 'tts', [
                'driver' => $connector->getDriver(),
                'url' => $connector->getUrl(),
            ]);
        } catch (SharedKeyUnavailableException) {
            if ($badgeId === null) {
                self::rejectConfiguration("{$connectorName} has no API badge, and its matching global key is unavailable for this connector.");
            }
            self::rejectConfiguration("API badge #{$badgeId} used by {$connectorName} is linked to a global key that is unavailable for this connector.");
        }
        if ($badgeId === null) {
            return $apiKey === null ? '' : trim($apiKey);
        }
        if ($apiKey === null) {
            self::rejectConfiguration("{$connectorName} refers to API badge #{$badgeId}, which does not exist.");
        }
        if (trim($apiKey) === '') {
            self::rejectConfiguration("API badge #{$badgeId} used by {$connectorName} has an empty API key.");
        }

        return trim($apiKey);
    }

    /**
     * Logs a configuration problem and stops with a typed exception.
     *
     * @throws TTSConfigurationException
     */
    private static function rejectConfiguration(string $message): never
    {
        Logger::log(Logger::ERROR, 'TTSWrapper', $message);
        DiagnosticEvents::failure(DiagnosticEvents::TTS_CONFIG);

        throw new TTSConfigurationException($message);
    }
}
