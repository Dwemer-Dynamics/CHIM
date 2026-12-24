<?php

/**
 * Produces speech with a Chatterbox Turbo server (Dwemer-Dynamics/chatterbox restapi.py).
 *
 * The server speaks only with voices already prepared on it, named by their
 * voice ID in "speaker_wav"; an unknown voice is answered with HTTP 404. The
 * driver never uploads samples or changes server settings, and never falls
 * back to another voice. Turbo speaks English and ignores "language", so other
 * languages are refused here instead of being read with an English voice.
 * The reply is one WAV file, checked chunk by chunk before it is published.
 * CHIM computes lip sync only for 16-bit PCM WAV (format tag 1), so the 32-bit
 * float WAV torchaudio saves by default is converted to it, and any other
 * sample format is refused.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Drivers;

use Chim\Drivers\Tts\Audio\Float32WavNormalizer;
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

final class ChatterboxDriver extends AbstractHttpTtsDriver
{
    // FastAPI answers the path without its final slash with a redirect, so the slash is always sent.
    private const SPEECH_PATH = '/tts_to_audio/';
    private const LANGUAGE = 'en';
    // The voice IDs the server accepts (voice_management.normalize_voice_id), without the ".wav" it strips.
    private const VOICE_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D';

    private readonly string $speechUrl;
    /** @var array<string, string> Imported CHIM voice names, in lower case, to server voice IDs. */
    private readonly array $voiceAliases;

    /**
     * Creates the driver and reads the optional imported voice names.
     *
     * @throws TTSConfigurationException When the URL or the imported voice map is unusable.
     */
    public function __construct(
        TTSDriverSettings $settings,
        TTSHttpTransportInterface $transport,
        AudioCacheInterface $audioCache,
    ) {
        parent::__construct($settings, $transport, $audioCache);

        $this->speechUrl = preg_replace('#/tts_to_audio/?$#', '', rtrim($settings->url, '/')) . self::SPEECH_PATH;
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
        return 'chatterbox';
    }

    /**
     * Describes Chatterbox Turbo: English only, no emotion, no sounds, no prompt, no cloning operation.
     *
     * Voices are prepared on the server, so no voice sample is sent with requests.
     */
    public function getCapabilities(): array
    {
        return [
            'languages' => [self::LANGUAGE],
            'supports_emotion' => false,
            'supports_non_verbal_sounds' => false,
            'prompt' => false,
            'cloning' => 'none',
            'voice_samples' => false,
        ];
    }

    /**
     * Returns no tags until the server's handling of them is verified.
     */
    public function getNonVerbalTags(): array
    {
        return [];
    }

    /**
     * Rejects cloning: voices are prepared on the Chatterbox server, not through this driver.
     */
    public function cloneVoice(string $voiceId, string $audio, ?string $text = null): string
    {
        throw new TTSUnsupportedOperationException('The chatterbox driver cannot clone voices; prepare them on the Chatterbox server.');
    }

    /**
     * Rejects voice listing, which this driver does not use.
     */
    public function listVoices(): array
    {
        throw new TTSUnsupportedOperationException('The chatterbox driver cannot list voices.');
    }

    /**
     * Returns the server voice ID for a requested voice.
     *
     * A connector imported from CHIM may map game voice names, such as
     * "femalenord", to server voice IDs under imported_chim_voice_compat.voice_map,
     * looked up without regard to case. Any other voice is a server voice ID and is
     * returned as it is, with its case kept. Resolving a result again returns it
     * unchanged, because the map refuses chained names.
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
     * Requires a plain base URL, because the speech path is appended to it.
     */
    protected function validateSettings(): void
    {
        parent::validateSettings();

        if (parse_url($this->settings->url, PHP_URL_QUERY) !== null || parse_url($this->settings->url, PHP_URL_FRAGMENT) !== null) {
            throw new TTSConfigurationException("{$this->settings->describe()} needs a URL without a query or fragment.");
        }
    }

    /**
     * Returns no settings: the server decides everything that is not in the request.
     */
    protected function getConfigurableOptions(): array
    {
        return [];
    }

    /**
     * Builds the request: the text, the server voice ID, and the language "en".
     *
     * The language checked is the request's, else the connector metadata
     * "language", else "en"; anything but "en" or "en-*" is refused. Request
     * options are not sent; the payload holds only the fields the server documents.
     */
    protected function buildSpeechRequest(TTSRequest $request): TTSHttpRequest
    {
        $voiceId = $this->resolveVoiceId($request->voiceId);
        if ($voiceId === '') {
            throw new TTSRequestException("{$this->settings->describe()} needs a voice prepared on the Chatterbox server for every request.");
        }
        $this->checkVoiceId($voiceId, '');

        $requested = $request->language ?? $this->getStringOption('language', self::LANGUAGE);
        $language = strtolower(str_replace('_', '-', $requested));
        if ($language !== self::LANGUAGE && !str_starts_with($language, self::LANGUAGE . '-')) {
            // Only the start of a metadata value is shown; request languages are already short codes.
            $shown = preg_replace('/[^\x20-\x7e]/', '?', substr($requested, 0, 16));
            throw new TTSRequestException("{$this->settings->describe()} speaks English only; the language \"{$shown}\" is not supported.");
        }

        return new TTSHttpRequest(
            'POST',
            $this->speechUrl,
            ['Content-Type' => 'application/json', 'Accept' => 'audio/wav'],
            $this->encodeJson(['text' => $request->text, 'speaker_wav' => $voiceId, 'language' => self::LANGUAGE]),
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
     * Checks that the reply is audio and one complete WAV file, leaving it as 16-bit PCM.
     *
     * A 32-bit float reply is rewritten as 16-bit PCM in the temporary file,
     * which is published only afterwards; any other format is refused, because
     * CHIM would play it without lip sync.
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
            $format = PcmWavValidator::check($path, $maxBytes);
            if ($format['format'] === PcmWavValidator::FORMAT_FLOAT && $format['bits'] === 32) {
                Float32WavNormalizer::toPcm16($path, $format);
                $format = PcmWavValidator::check($path, $maxBytes);
            }
        } catch (UnexpectedValueException $exception) {
            throw new TTSRequestException(
                "{$this->settings->describe()} returned unusable WAV audio: {$exception->getMessage()}.",
                $status,
                $exception
            );
        }

        if ($format['format'] !== PcmWavValidator::FORMAT_PCM || $format['extensible'] || $format['bits'] !== 16) {
            $kind = ($format['extensible'] ? 'extensible ' : '') . $format['bits'] . '-bit ' . ($format['format'] === PcmWavValidator::FORMAT_FLOAT ? 'float' : 'PCM');
            throw new TTSRequestException(
                "{$this->settings->describe()} returned {$kind} WAV audio, which CHIM cannot lip sync."
                . ' Only 16-bit PCM (format tag 1) or 32-bit float WAV is accepted; have the server save 16-bit PCM'
                . ' (torchaudio.save with encoding="PCM_S", bits_per_sample=16).',
                $status
            );
        }
    }

    /**
     * Explains HTTP 404, which the server returns for a voice that was not prepared on it.
     */
    protected function buildHttpError(int $status, string $body): TTSRequestException
    {
        if ($status !== 404) {
            return parent::buildHttpError($status, $body);
        }

        $detail = $this->findErrorText($body);

        return new TTSRequestException(
            "{$this->settings->describe()} returned HTTP 404" . ($detail === '' ? '' : ": {$detail}")
            . '. Prepare the voice on the Chatterbox server, or check that the URL points at its API.',
            $status
        );
    }

    /**
     * Names the server voice sent.
     */
    protected function describeVoice(array $body): string
    {
        return (string) ($body['speaker_wav'] ?? '');
    }

    /**
     * Refuses a voice ID the server would reject or rewrite.
     *
     * The server strips a final ".wav", so such an ID is refused: it would name
     * the same voice as the ID without it under another cache key.
     *
     * @param string $where Where the ID was found, for the message.
     * @param class-string<TTSRequestException|TTSConfigurationException> $exceptionClass
     * @throws TTSRequestException|TTSConfigurationException
     */
    private function checkVoiceId(string $voiceId, string $where, string $exceptionClass = TTSRequestException::class): void
    {
        if (preg_match(self::VOICE_ID_PATTERN, $voiceId) !== 1 || str_ends_with(strtolower($voiceId), '.wav')) {
            // Only the start of an invalid ID is shown, so a long or binary value stays out of the log.
            $shown = preg_replace('/[^\x20-\x7e]/', '?', substr($voiceId, 0, 64));
            throw new $exceptionClass(
                "The voice \"{$shown}\"{$where} is not a Chatterbox voice ID: use up to 128 letters, digits, dots, dashes or underscores, starting with a letter or digit, without \".wav\"."
            );
        }
    }
}
