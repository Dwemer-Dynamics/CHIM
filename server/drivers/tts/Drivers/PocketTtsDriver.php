<?php

/**
 * Produces speech with PocketTTS, either through the audio.cpp API or the older Python API.
 *
 * The audio.cpp API ("/v1/audio/speech") takes a named voice or a voice sample
 * reference; the older API ("/tts_to_audio") takes the speaker name. Both reply
 * with WAV audio, which is written to the cache file as it arrives.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Drivers;

use Chim\Drivers\Tts\Audio\PcmWavValidator;
use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\Exception\TTSRequestException;
use Chim\Drivers\Tts\Exception\TTSUnsupportedOperationException;
use Chim\Drivers\Tts\Http\TTSHttpRequest;
use Chim\Drivers\Tts\Http\TTSHttpTransportInterface;
use Chim\Drivers\Tts\Storage\AudioCacheInterface;
use Chim\Drivers\Tts\TTSDriverSettings;
use Chim\Drivers\Tts\TTSJob;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Lib\Logger;
use UnexpectedValueException;

final class PocketTtsDriver extends AbstractHttpTtsDriver
{
    public const FORMAT_AUDIO_CPP = 'audio_cpp';
    public const FORMAT_LEGACY = 'legacy';

    private const AUDIO_CPP_PATH = '/v1/audio/speech';
    private const LEGACY_PATH = '/tts_to_audio';
    // The port the DwemerDistro audio.cpp runtime listens on, used when neither metadata nor URL path decide.
    private const AUDIO_CPP_PORT = 8086;
    private const DEFAULT_MODEL = 'pocket-tts';
    private const DEFAULT_VOICE = 'alba';
    // Request size accepted by the DwemerDistro audio.cpp service; inline voice samples must fit in it.
    private const MAX_INLINE_REQUEST_BYTES = 1048576;
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];

    private readonly string $apiFormat;
    private readonly string $baseUrl;
    /** @var array<int, string> */
    private readonly array $voiceDirectories;

    /**
     * Creates the driver and works out which PocketTTS API the connector points to.
     *
     * @throws TTSConfigurationException When the URL, API format, or voice directories are invalid.
     */
    public function __construct(
        TTSDriverSettings $settings,
        TTSHttpTransportInterface $transport,
        AudioCacheInterface $audioCache,
    ) {
        parent::__construct($settings, $transport, $audioCache);

        $this->apiFormat = $this->detectApiFormat();
        $this->baseUrl = preg_replace(
            '#(?:' . preg_quote(self::AUDIO_CPP_PATH, '#') . '|' . preg_quote(self::LEGACY_PATH, '#') . ')$#',
            '',
            rtrim($settings->url, '/')
        );
        $this->voiceDirectories = $this->readVoiceDirectories();
    }

    /**
     * Returns the driver name stored in core_tts_connector.driver.
     */
    public function getName(): string
    {
        return 'pockettts';
    }

    /**
     * Returns the API format in use, "audio_cpp" or "legacy".
     */
    public function getApiFormat(): string
    {
        return $this->apiFormat;
    }

    /**
     * Describes PocketTTS: one configured language, no emotion, no sounds, no prompt, no cloning operation.
     *
     * The audio.cpp API speaks any voice from a WAV sample sent with the request
     * ("voice_samples"), so the wrapper hands it samples from the voice sample
     * cache. The older API only knows speakers uploaded to it beforehand.
     */
    public function getCapabilities(): array
    {
        return [
            'languages' => [$this->getStringOption('language', 'en')],
            'supports_emotion' => false,
            'supports_non_verbal_sounds' => false,
            'prompt' => false,
            'cloning' => 'none',
            'voice_samples' => $this->apiFormat === self::FORMAT_AUDIO_CPP,
            'pockettts' => [
                'api_format' => $this->apiFormat,
                'model' => $this->getStringOption('model', self::DEFAULT_MODEL),
            ],
        ];
    }

    /**
     * Returns no tags: PocketTTS reads bracketed sounds aloud instead of performing them.
     */
    public function getNonVerbalTags(): array
    {
        return [];
    }

    /**
     * Rejects cloning: PocketTTS voices come from sample files, not from a provider operation.
     */
    public function cloneVoice(string $voiceId, string $audio, ?string $text = null): string
    {
        throw new TTSUnsupportedOperationException('The pockettts driver cannot clone voices.');
    }

    /**
     * Rejects voice listing until the PocketTTS voice listing endpoints are verified.
     */
    public function listVoices(): array
    {
        throw new TTSUnsupportedOperationException('The pockettts driver cannot list voices.');
    }

    /**
     * Tells whether audio.cpp on this machine would speak the game voice from a sample it can use.
     *
     * The sample is the one a request would take: "<voice>.wav" in a voice
     * directory, then the cached sample. It must be a complete 16-bit PCM WAV
     * file (the integer encoding audio.cpp's WAV reader takes, as
     * VoiceSampleConverter writes) small enough for the cache key to hash, so
     * a compressed or cut file leaves the provider default instead of a
     * failed line. A remote service gets samples inline,
     * and whether one fits depends on each line's text, so it never qualifies;
     * nor does the older API, which knows only speakers uploaded to it.
     */
    public function speaksGameVoice(string $voiceId, ?string $cachedSamplePath): bool
    {
        // Read exactly as resolveAudioCppVoice() reads the request's voice, so both find the same sample.
        $name = preg_replace('/\.wav$/i', '', $voiceId);
        if ($this->apiFormat !== self::FORMAT_AUDIO_CPP || !$this->isLocalService() || !$this->isSampleName($name)) {
            return false;
        }
        $samplePath = $this->findVoiceSample($name) ?? $cachedSamplePath;
        if ($samplePath === null || !is_file($samplePath)) {
            return false;
        }
        try {
            $format = PcmWavValidator::check($samplePath, self::MAX_SAMPLE_FILE_BYTES);
        } catch (UnexpectedValueException) {
            return false;
        }

        // audio.cpp reads plain (not extensible) integer PCM only at 16 bits.
        return $format['format'] === PcmWavValidator::FORMAT_PCM && !$format['extensible'] && $format['bits'] === 16;
    }

    /**
     * Returns the settings configure() may change.
     */
    protected function getConfigurableOptions(): array
    {
        return ['model', 'language', 'default_voice'];
    }

    /**
     * Builds the speech request in the format of the configured API.
     *
     * Request options add provider parameters but never replace the text, voice,
     * model, or language chosen here.
     */
    protected function buildSpeechRequest(TTSRequest $request): TTSHttpRequest
    {
        $language = strtolower(str_replace('_', '-', $request->language ?? $this->getStringOption('language', 'en')));

        if ($this->apiFormat === self::FORMAT_AUDIO_CPP) {
            $url = $this->baseUrl . self::AUDIO_CPP_PATH;
            $body = [
                'model' => $this->getStringOption('model', self::DEFAULT_MODEL),
                'input' => $request->text,
                'language' => $language,
            ];
            $body = array_replace($request->options, $body + $this->resolveAudioCppVoice($request, $body));
        } else {
            $url = $this->baseUrl . self::LEGACY_PATH;
            $body = array_replace($request->options, [
                'text' => $request->text,
                'speaker_wav' => $request->voiceId !== ''
                    ? $request->voiceId
                    : $this->getStringOption('default_voice', self::DEFAULT_VOICE),
                'language' => $language,
            ]);
        }

        $encodedBody = $this->encodeJson($body);
        if (is_array($body['voice_ref'] ?? null) && strlen($encodedBody) > self::MAX_INLINE_REQUEST_BYTES) {
            throw $this->buildSampleTooLongError($request->voiceId, 0);
        }

        $headers = ['Content-Type' => 'application/json', 'Accept' => 'audio/wav'];
        if ($this->settings->getApiKey() !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->settings->getApiKey();
        }

        return new TTSHttpRequest(
            'POST',
            $url,
            $headers,
            $encodedBody,
            $request->connectTimeout,
            $request->totalTimeout,
            $request->maxResponseBytes
        );
    }

    /**
     * Writes the received WAV bytes straight to the audio file.
     */
    protected function receiveAudio(TTSJob $job, string $data): void
    {
        $job->writeAudio($data);
    }

    /**
     * Checks that the reply was declared as audio, when the service declared a type at all.
     */
    protected function finishAudio(TTSJob $job): void
    {
        $contentType = (string) $job->getConnection()?->getContentType();
        if ($contentType !== '' && !str_starts_with($contentType, 'audio/') && !str_starts_with($contentType, 'application/octet-stream')) {
            throw new TTSRequestException(
                "{$this->settings->describe()} returned \"{$contentType}\" instead of audio.",
                $job->getConnection()?->getStatusCode()
            );
        }
    }

    /**
     * Names the voice sent: a sample file by path, an inline sample by size, or the named voice or speaker.
     */
    protected function describeVoice(array $body): string
    {
        $reference = $body['voice_ref'] ?? null;

        return match (true) {
            is_string($reference) => 'sample ' . $reference,
            is_array($reference) => 'inline sample (' . intdiv(strlen((string) ($reference['data'] ?? '')) * 3, 4) . ' bytes)',
            default => (string) ($body['voice'] ?? $body['speaker_wav'] ?? ''),
        };
    }

    /**
     * Replaces inline voice sample data with its size, so audio never reaches the log.
     */
    protected function prepareBodyForLog(array $body): array
    {
        if (is_array($body['voice_ref'] ?? null)) {
            $body['voice_ref']['data'] = '(' . strlen((string) ($body['voice_ref']['data'] ?? '')) . ' characters omitted)';
        }

        return $body;
    }

    /**
     * Replaces the voice sample in the body with what identifies its audio, for the cache key.
     *
     * An inline sample becomes the digest of its decoded bytes. A sample sent by
     * path becomes a marker only: its file is hashed by the shared code, so the
     * file name never decides the key.
     */
    protected function prepareBodyForCacheIdentity(array $body): array
    {
        $reference = $body['voice_ref'] ?? null;
        if (is_string($reference)) {
            $body['voice_ref'] = ['type' => 'file'];
        } elseif (is_array($reference)) {
            $data = (string) ($reference['data'] ?? '');
            $bytes = base64_decode($data, true);
            $body['voice_ref'] = ['type' => 'inline', 'sample' => $this->digestSampleBytes($bytes === false ? $data : $bytes)];
        }

        return $body;
    }

    /**
     * Returns the sample file a local service reads by path, so its bytes are part of the cache key.
     */
    protected function listSampleFiles(array $body): array
    {
        $reference = $body['voice_ref'] ?? null;

        return is_string($reference) ? [$reference] : [];
    }

    /**
     * Chooses the API format from the metadata, then the URL path, then the audio.cpp port.
     *
     * @throws TTSConfigurationException When the metadata names an unknown format.
     */
    private function detectApiFormat(): string
    {
        $configured = strtolower($this->settings->getMetadataString('api_format'));
        if ($configured !== '') {
            if (!in_array($configured, [self::FORMAT_AUDIO_CPP, self::FORMAT_LEGACY], true)) {
                throw new TTSConfigurationException(
                    "{$this->settings->describe()} uses the unknown api_format \"{$configured}\"; use audio_cpp or legacy."
                );
            }

            return $configured;
        }

        $url = rtrim($this->settings->url, '/');

        return match (true) {
            str_ends_with($url, self::AUDIO_CPP_PATH) => self::FORMAT_AUDIO_CPP,
            str_ends_with($url, self::LEGACY_PATH) => self::FORMAT_LEGACY,
            parse_url($url, PHP_URL_PORT) === self::AUDIO_CPP_PORT => self::FORMAT_AUDIO_CPP,
            default => self::FORMAT_LEGACY,
        };
    }

    /**
     * Reads the directories searched for voice samples from the metadata "voice_directories".
     *
     * The value may be a list or a comma-separated text.
     *
     * @return array<int, string>
     * @throws TTSConfigurationException When an entry is not an absolute directory path.
     */
    private function readVoiceDirectories(): array
    {
        $value = $this->settings->metadata['voice_directories'] ?? [];
        $entries = is_string($value) ? explode(',', $value) : (is_array($value) ? $value : [$value]);

        $directories = [];
        foreach ($entries as $entry) {
            if (!is_string($entry) || trim($entry) === '') {
                continue;
            }
            $directory = rtrim(trim($entry), '/');
            if (!str_starts_with($directory, '/')) {
                throw new TTSConfigurationException(
                    "{$this->settings->describe()} lists \"{$entry}\" in voice_directories; use absolute paths."
                );
            }
            $directories[] = $directory;
        }

        return $directories;
    }

    /**
     * Decides how the audio.cpp request names its voice.
     *
     * A sample "<voice>.wav" found in a voice directory is used as the reference,
     * then the sample the request carries (from the voice sample cache): by path
     * for a service on this machine, inline as base64 for a remote one. Without
     * a sample, a remote service gets the voice name, since it may hold voices of
     * its own; a local service gets the default voice.
     *
     * @param array<string, mixed> $body The request body built so far, used to size an inline sample.
     * @return array<string, mixed>
     * @throws TTSRequestException When the voice name or sample is unusable.
     */
    private function resolveAudioCppVoice(TTSRequest $request, array $body): array
    {
        $voiceId = $request->voiceId;
        $name = preg_replace('/\.wav$/i', '', $voiceId);
        $defaultVoice = $this->getStringOption('default_voice', self::DEFAULT_VOICE);
        if ($name === '') {
            return ['voice' => $defaultVoice];
        }
        if (!$this->isSampleName($name)) {
            throw new TTSRequestException("The voice \"{$voiceId}\" is not a valid sample name; voices cannot contain path characters.");
        }

        $samplePath = $this->findVoiceSample($name) ?? $this->checkRequestSample($request->voiceSamplePath, $request->omitPayloadLogs);
        $isLocalService = $this->isLocalService();

        if ($samplePath === null) {
            $this->log(Logger::INFO, 'No voice sample found; using the default voice', ['voice' => $name, 'default_voice' => $defaultVoice]);
            if (!$isLocalService) {
                return ['voice' => $name];
            }
            if (!$request->omitPayloadLogs) {
                $this->log(Logger::INFO, 'No voice sample found; using the default voice', ['voice' => $name, 'default_voice' => $defaultVoice]);
            }

            return ['voice' => $defaultVoice];
        }

        if ($isLocalService) {
            $this->log(Logger::INFO, 'Using local voice sample', ['voice' => $name, 'sample' => $samplePath]);
            return ['voice_ref' => $samplePath];
        }

        return ['voice_ref' => ['type' => 'base64', 'data' => base64_encode($this->readInlineSample($name, $samplePath, $body))]];
    }

    /**
     * Tells whether a voice name can name a sample file: not empty, no path characters, no leading dot, no control characters.
     */
    private function isSampleName(string $name): bool
    {
        return $name !== '' && strpbrk($name, '/\\') === false && $name[0] !== '.' && preg_match('/[\x00-\x1f\x7f]/', $name) !== 1;
    }

    /**
     * Tells whether the service runs on this machine, so it reads samples by path.
     */
    private function isLocalService(): bool
    {
        return in_array(strtolower((string) parse_url($this->baseUrl, PHP_URL_HOST)), self::LOOPBACK_HOSTS, true);
    }

    /**
     * Returns the first readable "<name>.wav" in the voice directories, or null when there is none.
     */
    private function findVoiceSample(string $name): ?string
    {
        foreach ($this->voiceDirectories as $directory) {
            $path = "{$directory}/{$name}.wav";
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Returns the sample path the request carries when it is a readable file, or null otherwise.
     */
    private function checkRequestSample(?string $samplePath, bool $omitPayloadLogs): ?string
    {
        if ($samplePath === null || $samplePath === '') {
            return null;
        }
        if (!is_file($samplePath) || !is_readable($samplePath)) {
            if (!$omitPayloadLogs) {
                $this->log(Logger::ERROR, 'The cached voice sample is not readable', ['sample' => basename($samplePath)]);
            }

            return null;
        }

        return $samplePath;
    }

    /**
     * Reads a voice sample to send inline, checking that it is a WAV file that fits in the request.
     *
     * The room left for the sample is what remains of the request limit once the
     * rest of the body is encoded, allowing for the base64 growth of a third.
     *
     * @param array<string, mixed> $body
     * @throws TTSRequestException
     */
    private function readInlineSample(string $name, string $samplePath, array $body): string
    {
        $envelope = $this->encodeJson($body + ['voice_ref' => ['type' => 'base64', 'data' => '']]);
        $maxSampleBytes = intdiv(max(0, self::MAX_INLINE_REQUEST_BYTES - strlen($envelope)), 4) * 3;

        $size = (int) filesize($samplePath);
        if ($size > $maxSampleBytes) {
            throw $this->buildSampleTooLongError($name, $maxSampleBytes);
        }

        $bytes = file_get_contents($samplePath);
        if (!is_string($bytes) || strlen($bytes) <= 44 || !str_starts_with($bytes, 'RIFF') || substr($bytes, 8, 4) !== 'WAVE') {
            throw new TTSRequestException("The voice sample {$name}.wav is unreadable or not a valid WAV file.");
        }

        return $bytes;
    }

    /**
     * Builds the error for a voice sample too long to send to a remote service.
     *
     * The suggested length assumes 24 kHz, 16-bit mono audio.
     */
    private function buildSampleTooLongError(string $name, int $maxSampleBytes): TTSRequestException
    {
        $limit = $maxSampleBytes > 0
            ? ' Trim it to about ' . max(1, intdiv($maxSampleBytes, 48000)) . ' seconds.'
            : '';

        return new TTSRequestException(
            "The voice sample {$name}.wav is too long for the remote audio.cpp request limit.{$limit}"
        );
    }
}
