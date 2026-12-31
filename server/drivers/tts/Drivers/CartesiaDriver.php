<?php

/**
 * Produces speech with the Cartesia API (POST /tts/bytes, model sonic-3.6).
 *
 * Cartesia is a remote, authenticated provider: the connector's API badge holds
 * the key, sent only as a bearer token over HTTPS, and the API version is fixed
 * in the Cartesia-Version header, which is part of the cache key. Each request
 * names a voice by its Cartesia voice ID, an explicit language and an
 * uncompressed 24 kHz 16-bit PCM WAV output. Because /tts/bytes streams WAV
 * audio before its final length is known, streaming placeholder sizes in the
 * RIFF and data headers are finalized to the received length before the reply
 * is checked chunk by chunk and published; cut replies with finite sizes are
 * still refused rather than cached.
 *
 * The driver never creates, clones, lists or changes voices on the account.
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
use UnexpectedValueException;

final class CartesiaDriver extends AbstractHttpTtsDriver
{
    public const DEFAULT_URL = 'https://api.cartesia.ai';

    private const SPEECH_PATH = '/tts/bytes';
    private const API_VERSION = '2026-08-14';
    private const MODEL_ID = 'sonic-3.6';
    private const SAMPLE_RATE = 24000;
    // Bound chunk scanning to match PcmWavValidator when finalizing a streamed WAV header.
    private const MAX_WAV_CHUNKS = 32;
    // Cartesia voice IDs are opaque; this only bounds what is sent and logged.
    private const MAX_VOICE_ID_BYTES = 128;
    // The range Cartesia accepts for generation_config.speed.
    private const MIN_SPEED = 0.6;
    private const MAX_SPEED = 1.5;
    // Cartesia's base language codes for sonic-3.6; any other code, regional ones included, is refused rather than read in another language.
    private const LANGUAGES = [
        'en', 'de', 'es', 'fr', 'ja', 'pt', 'zh', 'hi', 'ko', 'it', 'nl', 'pl', 'ru', 'sv', 'tr',
        'tl', 'bg', 'ro', 'ar', 'cs', 'el', 'fi', 'hr', 'ms', 'sk', 'da', 'ta', 'uk', 'hu', 'no',
        'vi', 'bn', 'th', 'he', 'ka', 'id', 'te', 'gu', 'kn', 'ml', 'mr', 'pa', 'or', 'ur',
    ];

    private readonly string $speechUrl;
    /** @var array<string, string> Imported CHIM voice names, in lower case, to Cartesia voice IDs. */
    private readonly array $voiceAliases;

    /**
     * Creates the driver and reads the optional imported voice names.
     *
     * @throws TTSConfigurationException When the URL, the API key, the metadata or the imported voice map is unusable.
     */
    public function __construct(
        TTSDriverSettings $settings,
        TTSHttpTransportInterface $transport,
        AudioCacheInterface $audioCache,
    ) {
        parent::__construct($settings, $transport, $audioCache);

        $this->speechUrl = preg_replace('#/tts/bytes/?$#', '', rtrim($settings->url, '/')) . self::SPEECH_PATH;
        $this->voiceAliases = ImportedVoiceMap::read(
            $settings,
            fn (string $voiceId) => $this->checkVoiceId($voiceId, ' in imported_chim_voice_compat.voice_map', TTSConfigurationException::class)
        );
    }

    /**
     * Returns the driver name stored in core_tts_connector.driver.
     */
    public function getName(): string
    {
        return 'cartesia';
    }

    /**
     * Describes Cartesia as used here: the accepted languages, no emotion, no sounds, no prompt, no cloning.
     *
     * Voices live on the Cartesia account, so no voice sample is sent with requests.
     */
    public function getCapabilities(): array
    {
        return [
            'languages' => self::LANGUAGES,
            'supports_emotion' => false,
            'supports_non_verbal_sounds' => false,
            'prompt' => false,
            'cloning' => 'none',
            'voice_samples' => false,
        ];
    }

    /**
     * Returns no tags: this driver sends plain text only.
     */
    public function getNonVerbalTags(): array
    {
        return [];
    }

    /**
     * Rejects cloning: voices are created on the Cartesia account, not through this driver.
     */
    public function cloneVoice(string $voiceId, string $audio, ?string $text = null): string
    {
        throw new TTSUnsupportedOperationException('The cartesia driver cannot clone voices; create them on the Cartesia account.');
    }

    /**
     * Rejects voice listing, which this driver does not use.
     */
    public function listVoices(): array
    {
        throw new TTSUnsupportedOperationException('The cartesia driver cannot list voices.');
    }

    /**
     * Returns the Cartesia voice ID for a requested voice.
     *
     * A connector imported from CHIM may map game voice names to Cartesia voice
     * IDs under imported_chim_voice_compat.voice_map, looked up without regard to
     * case. Any other voice is taken as a Cartesia voice ID, unchanged.
     */
    public function resolveVoiceId(string $voiceId): string
    {
        $voiceId = trim($voiceId);

        return $this->voiceAliases[strtolower($voiceId)] ?? $voiceId;
    }

    /**
     * Tells whether imported_chim_voice_compat.voice_map names the game voice, an identity mapping included.
     */
    public function speaksGameVoice(string $voiceId, ?string $cachedSamplePath): bool
    {
        return isset($this->voiceAliases[strtolower(trim($voiceId))]);
    }

    /**
     * Requires an API key, a plain HTTPS URL, and usable language and speed metadata.
     *
     * The URL may not carry a user name, password, query or fragment, so the
     * key travels only in the Authorization header and nothing secret can sit
     * in the address that is logged or hashed.
     */
    protected function validateSettings(): void
    {
        parent::validateSettings();

        $describe = $this->settings->describe();
        if ($this->settings->getApiKey() === '') {
            throw new TTSConfigurationException("{$describe} needs an API badge with the Cartesia API key.");
        }

        $parts = parse_url($this->settings->url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            throw new TTSConfigurationException("{$describe} needs an https URL, such as " . self::DEFAULT_URL . '.');
        }
        foreach (['user', 'pass', 'query', 'fragment'] as $part) {
            if (array_key_exists($part, $parts)) {
                throw new TTSConfigurationException("{$describe} needs a URL without a user name, password, query or fragment.");
            }
        }

        $language = $this->settings->getMetadataString('language');
        if ($language !== '') {
            $this->normalizeLanguage($language, TTSConfigurationException::class);
        }
        $speed = $this->settings->metadata['speed'] ?? null;
        if ($speed !== null) {
            if (!is_int($speed) && !is_float($speed) && !(is_string($speed) && is_numeric($speed))) {
                throw new TTSConfigurationException("{$describe} has a metadata \"speed\" that is not a number.");
            }
            $this->checkSpeed((float) $speed, TTSConfigurationException::class);
        }
    }

    /**
     * Returns no settings: the model, version and output format are fixed by the driver.
     */
    protected function getConfigurableOptions(): array
    {
        return [];
    }

    /**
     * Adds the Cartesia-Version header to the cache key, since another API version may sound different.
     */
    protected function listCacheIdentityHeaderNames(): array
    {
        return ['cartesia-version'];
    }

    /**
     * Builds the request: model, transcript, voice ID, language, the WAV output format and, when set, the speed.
     *
     * The language is the request's, else the connector metadata "language",
     * else "en". The speed is the request's, else the metadata "speed"; it is
     * left out when neither is set, and refused outside 0.6 to 1.5.
     */
    protected function buildSpeechRequest(TTSRequest $request): TTSHttpRequest
    {
        $voiceId = $this->resolveVoiceId($request->voiceId);
        if ($voiceId === '') {
            throw new TTSRequestException("{$this->settings->describe()} needs a Cartesia voice ID for every request.");
        }
        $this->checkVoiceId($voiceId, '');

        $body = [
            'model_id' => self::MODEL_ID,
            'transcript' => $request->text,
            'voice' => $voiceId,
            'language' => $this->normalizeLanguage(
                $request->language ?? $this->settings->getMetadataString('language', 'en'),
                TTSRequestException::class
            ),
            'output_format' => ['container' => 'wav', 'encoding' => 'pcm_s16le', 'sample_rate' => self::SAMPLE_RATE],
        ];
        $speed = $request->speed ?? (is_numeric($this->settings->metadata['speed'] ?? null) ? (float) $this->settings->metadata['speed'] : null);
        if ($speed !== null) {
            $this->checkSpeed($speed, TTSRequestException::class);
            $body['generation_config'] = ['speed' => $speed];
        }

        return new TTSHttpRequest(
            'POST',
            $this->speechUrl,
            [
                'Authorization' => 'Bearer ' . $this->settings->getApiKey(),
                'Cartesia-Version' => self::API_VERSION,
                'Content-Type' => 'application/json',
            ],
            $this->encodeJson($body),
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
     * Checks that the reply is one complete 16-bit PCM WAV file at 24 kHz.
     *
     * Cartesia's /tts/bytes streams WAV audio with placeholder RIFF and data
     * chunk sizes; those sentinels are rewritten to the actual received length
     * so both PcmWavValidator and the game's WAV reader accept the cached file.
     * Replies with finite sizes that disagree with the bytes received are still
     * refused.
     */
    protected function finishAudio(TTSJob $job): void
    {
        $status = $job->getConnection()?->getStatusCode();
        $contentType = (string) $job->getConnection()?->getContentType();
        if ($contentType !== '' && !str_starts_with($contentType, 'audio/') && !str_starts_with($contentType, 'application/octet-stream')) {
            throw new TTSRequestException("{$this->settings->describe()} returned \"{$contentType}\" instead of audio.", $status);
        }

        // Closing flushes the file so it can be read back; process() closes it again safely.
        $job->closeFile();
        $path = (string) $job->getTemporaryPath();
        $maxBytes = $job->getRequest()->maxResponseBytes;
        try {
            $this->finalizeStreamingWavHeader($path, $maxBytes);
            $format = PcmWavValidator::check($path, $maxBytes);
        } catch (UnexpectedValueException $exception) {
            throw new TTSRequestException(
                "{$this->settings->describe()} returned unusable WAV audio: {$exception->getMessage()}.",
                $status,
                $exception
            );
        }

        if ($format['format'] !== PcmWavValidator::FORMAT_PCM || $format['extensible'] || $format['bits'] !== 16 || $format['rate'] !== self::SAMPLE_RATE) {
            $kind = ($format['extensible'] ? 'extensible ' : '') . $format['bits'] . '-bit '
                . ($format['format'] === PcmWavValidator::FORMAT_FLOAT ? 'float' : 'PCM') . " at {$format['rate']} Hz";
            throw new TTSRequestException(
                "{$this->settings->describe()} returned {$kind} WAV audio instead of the 16-bit PCM at 24000 Hz it was asked for.",
                $status
            );
        }
    }

    /**
     * Rewrites streaming placeholder sizes in a completed WAV reply to match the received bytes.
     *
     * Only recognized streaming sentinels (zero, or near INT32_MAX / UINT32_MAX)
     * in the RIFF header and final data chunk are updated. Files that are not
     * RIFF/WAVE or carry a real finite size mismatch are left untouched so
     * PcmWavValidator rejects them with its usual reason.
     *
     * @throws UnexpectedValueException When an updated header cannot be written back to disk.
     */
    private function finalizeStreamingWavHeader(string $path, int $maxBytes): void
    {
        $file = @fopen($path, 'r+b');
        if ($file === false) {
            return;
        }

        try {
            $size = fstat($file)['size'] ?? null;
            if (!is_int($size) || $size < 12 || $size > $maxBytes || $size > 0xFFFFFFFF) {
                return;
            }

            $header = fread($file, 12);
            if (!is_string($header) || strlen($header) !== 12 || !str_starts_with($header, 'RIFF') || substr($header, 8, 4) !== 'WAVE') {
                return;
            }

            $riffSize = unpack('V', substr($header, 4, 4))[1];
            $actualRiffSize = $size - 8;
            $riffIsPlaceholder = self::isStreamingPlaceholder($riffSize);
            if ($riffSize !== $actualRiffSize && !$riffIsPlaceholder) {
                return;
            }

            $position = 12;
            $dataSizeOffset = null;
            $dataChunkSize = null;
            $dataPayloadOffset = null;
            for ($count = 0; $position < $size && $count < self::MAX_WAV_CHUNKS; $count++) {
                if ($size - $position < 8) {
                    return;
                }
                $chunkHeader = fread($file, 8);
                if (!is_string($chunkHeader) || strlen($chunkHeader) !== 8) {
                    return;
                }
                $id = substr($chunkHeader, 0, 4);
                $chunkSize = unpack('V', substr($chunkHeader, 4, 4))[1];
                if (preg_match('/^[\x20-\x7e]{4}$/', $id) !== 1) {
                    return;
                }

                if ($id === 'data') {
                    $dataSizeOffset = $position + 4;
                    $dataChunkSize = $chunkSize;
                    $dataPayloadOffset = $position + 8;
                    break;
                }

                $next = $position + 8 + $chunkSize + ($chunkSize % 2);
                if ($next > $size || fseek($file, $next) !== 0) {
                    return;
                }
                $position = $next;
            }

            if ($dataSizeOffset === null || $dataChunkSize === null || $dataPayloadOffset === null) {
                return;
            }

            $dataIsPlaceholder = self::isStreamingPlaceholder($dataChunkSize);
            if (!$riffIsPlaceholder && !$dataIsPlaceholder) {
                return;
            }

            // Update only the placeholder fields so a concrete but truncated data size still fails validation.
            if ($riffIsPlaceholder) {
                self::writeUint32At($file, 4, $actualRiffSize);
            }
            if ($dataIsPlaceholder) {
                self::writeUint32At($file, $dataSizeOffset, $size - $dataPayloadOffset);
            }
            if (!fflush($file)) {
                throw new UnexpectedValueException('the audio file could not be updated');
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * Tells whether a 32-bit WAV size field is a streaming placeholder rather than a real audio length.
     *
     * Streaming WAV writers emit 0 or values near INT32_MAX / UINT32_MAX (such as
     * 0xFFFFFFFF, 0x7FFFFFFF, or those minus the header size), far above any TTS reply.
     */
    private static function isStreamingPlaceholder(int $declaredSize): bool
    {
        return $declaredSize === 0
            || ($declaredSize >= 0x7FFFF000 && $declaredSize <= 0x7FFFFFFF)
            || ($declaredSize >= 0xFFFFF000 && $declaredSize <= 0xFFFFFFFF);
    }

    /**
     * Writes an unsigned 32-bit little-endian integer at an exact byte offset in the temporary file.
     *
     * @param resource $file
     * @throws UnexpectedValueException When the file cannot be updated.
     */
    private static function writeUint32At($file, int $offset, int $value): void
    {
        if (fseek($file, $offset) !== 0 || @fwrite($file, pack('V', $value)) !== 4) {
            throw new UnexpectedValueException('the audio file could not be updated');
        }
    }

    /**
     * Names the voice ID sent.
     */
    protected function describeVoice(array $body): string
    {
        return (string) ($body['voice'] ?? '');
    }

    /**
     * Returns a language code this driver sends, in lower case, or throws for any other.
     *
     * "_" is read as "-"; regional codes such as "en-US" are refused, not guessed.
     *
     * @param class-string<TTSRequestException|TTSConfigurationException> $exceptionClass
     * @throws TTSRequestException|TTSConfigurationException
     */
    private function normalizeLanguage(string $language, string $exceptionClass): string
    {
        $code = str_replace('_', '-', strtolower(trim($language)));
        if (!in_array($code, self::LANGUAGES, true)) {
            $shown = preg_replace('/[^\x20-\x7e]/', '?', substr($language, 0, 16));
            throw new $exceptionClass(
                "{$this->settings->describe()} cannot speak the language \"{$shown}\"; use one of " . implode(', ', self::LANGUAGES) . '.'
            );
        }

        return $code;
    }

    /**
     * Refuses a speed outside the range Cartesia accepts, rather than clamping it.
     *
     * @param class-string<TTSRequestException|TTSConfigurationException> $exceptionClass
     * @throws TTSRequestException|TTSConfigurationException
     */
    private function checkSpeed(float $speed, string $exceptionClass): void
    {
        if (!is_finite($speed) || $speed < self::MIN_SPEED || $speed > self::MAX_SPEED) {
            throw new $exceptionClass("{$this->settings->describe()} accepts a speed from 0.6 to 1.5, not {$speed}.");
        }
    }

    /**
     * Refuses a voice ID that is empty, too long, not UTF-8 or holds control characters.
     *
     * Cartesia voice IDs are otherwise opaque and sent as they are.
     *
     * @param string $where Where the ID was found, for the message.
     * @param class-string<TTSRequestException|TTSConfigurationException> $exceptionClass
     * @throws TTSRequestException|TTSConfigurationException
     */
    private function checkVoiceId(string $voiceId, string $where, string $exceptionClass = TTSRequestException::class): void
    {
        if (
            $voiceId === ''
            || strlen($voiceId) > self::MAX_VOICE_ID_BYTES
            || !mb_check_encoding($voiceId, 'UTF-8')
            || preg_match('/[\x00-\x1f\x7f]/', $voiceId) === 1
            || trim($voiceId) !== $voiceId
        ) {
            // Only the start of an invalid ID is shown, so a long or binary value stays out of the log.
            $shown = preg_replace('/[^\x20-\x7e]/', '?', substr($voiceId, 0, 64));
            throw new $exceptionClass(
                "The voice \"{$shown}\"{$where} is not a Cartesia voice ID: use the ID of a voice on the Cartesia account,"
                . ' up to 128 bytes, without control characters or surrounding spaces.'
            );
        }
    }
}
