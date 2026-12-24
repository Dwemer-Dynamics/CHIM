<?php

/**
 * Produces speech with the maintained XTTS FastAPI server (abeiro/xtts-api-server), started without streaming mode.
 *
 * The server speaks only with voices already prepared in its speakers folder,
 * named in "speaker_wav": a "<voice>.wav" sample or a "<voice>" folder of
 * samples. It reads any value ending in ".wav", absolute paths included, as a
 * sample path, so only plain voice names are sent: no separators, control
 * characters, leading dot or ".wav". The driver never uploads samples or changes
 * server settings, and never falls back to another voice or language.
 *
 * In streaming mode the server plays the speech on its own speakers and
 * answers with a file named "silence.wav"; that reply is refused. The reply is
 * one WAV file, checked chunk by chunk before it is published. CHIM computes
 * lip sync only for 16-bit PCM WAV (format tag 1), so the 32-bit float WAV
 * torchaudio saves by default is converted to it, and any other sample format
 * is refused.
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

final class XttsFastApiDriver extends AbstractHttpTtsDriver
{
    // FastAPI answers the path without its final slash with a redirect, so the slash is always sent.
    private const SPEECH_PATH = '/tts_to_audio/';
    private const DEFAULT_LANGUAGE = 'en';
    // The codes of tts_funcs.supported_languages, the only ones the server speaks.
    private const LANGUAGES = ['ar', 'pt', 'zh-cn', 'cs', 'nl', 'en', 'fr', 'de', 'it', 'pl', 'ru', 'es', 'tr', 'ja', 'ko', 'hu', 'hi'];
    private const MAX_VOICE_ID_BYTES = 128;
    // The file the server returns in streaming mode instead of the speech.
    private const STREAM_MODE_FILE = 'silence.wav';

    private readonly string $speechUrl;
    /** @var array<string, string> Imported CHIM voice names, in lower case, to server voice names. */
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
        return 'xtts-fastapi';
    }

    /**
     * Describes XTTS: its own languages, no emotion, no sounds, no prompt, no cloning operation.
     *
     * Voices are prepared on the server, so no voice sample is sent with requests.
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
     * Returns no tags: XTTS reads text only.
     */
    public function getNonVerbalTags(): array
    {
        return [];
    }

    /**
     * Rejects cloning: voices are prepared in the XTTS server's speakers folder, not through this driver.
     */
    public function cloneVoice(string $voiceId, string $audio, ?string $text = null): string
    {
        throw new TTSUnsupportedOperationException('The xtts-fastapi driver cannot clone voices; prepare them on the XTTS server.');
    }

    /**
     * Rejects voice listing, which this driver does not use.
     */
    public function listVoices(): array
    {
        throw new TTSUnsupportedOperationException('The xtts-fastapi driver cannot list voices.');
    }

    /**
     * Returns the server voice name for a requested voice.
     *
     * A connector imported from CHIM may map game voice names, such as
     * "femalenord", to server voice names under imported_chim_voice_compat.voice_map,
     * looked up without regard to case. Any other voice is a server voice name and
     * is returned as it is, with its case kept. Resolving a result again returns it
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
     * Builds the request: the text, the server voice name, and a supported language code.
     *
     * The language is the request's, else the connector metadata "language",
     * else "en". It must be one of the server's codes, compared without regard
     * to case and with "_" read as "-"; a regional code such as "en-US" is
     * refused rather than guessed. Request options are not sent; the payload
     * holds only the fields the server documents.
     */
    protected function buildSpeechRequest(TTSRequest $request): TTSHttpRequest
    {
        $voiceId = $this->resolveVoiceId($request->voiceId);
        if ($voiceId === '') {
            throw new TTSRequestException("{$this->settings->describe()} needs a voice prepared on the XTTS server for every request.");
        }
        $this->checkVoiceId($voiceId, '');

        $requested = $request->language ?? $this->getStringOption('language', self::DEFAULT_LANGUAGE);
        $language = strtolower(str_replace('_', '-', trim($requested)));
        if (!in_array($language, self::LANGUAGES, true)) {
            // Only the start of a metadata value is shown; request languages are already short codes.
            $shown = preg_replace('/[^\x20-\x7e]/', '?', substr($requested, 0, 16));
            throw new TTSRequestException(
                "{$this->settings->describe()} cannot speak the language \"{$shown}\"; XTTS speaks " . implode(', ', self::LANGUAGES) . '.'
            );
        }

        return new TTSHttpRequest(
            'POST',
            $this->speechUrl,
            ['Content-Type' => 'application/json', 'Accept' => 'audio/wav'],
            $this->encodeJson(['text' => $request->text, 'speaker_wav' => $voiceId, 'language' => $language]),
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
     * Checks that the reply is the speech, as audio and one complete WAV file, leaving it as 16-bit PCM.
     *
     * A reply named "silence.wav" comes from streaming mode and is refused. A
     * 32-bit float reply is rewritten as 16-bit PCM in the temporary file,
     * which is published only afterwards; any other format is refused, because
     * CHIM would play it without lip sync.
     */
    protected function finishAudio(TTSJob $job): void
    {
        $connection = $job->getConnection();
        $status = $connection?->getStatusCode();
        if ($this->namesStreamModeFile((string) $connection?->getHeader('Content-Disposition'))) {
            throw new TTSRequestException(
                "{$this->settings->describe()} returned " . self::STREAM_MODE_FILE . ', which the XTTS server sends in streaming mode'
                . ' while it plays the speech on its own speakers. Start it without --streaming-mode or --streaming-mode-improve.',
                $status
            );
        }
        $contentType = (string) $connection?->getContentType();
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
                . ' Only 16-bit PCM (format tag 1) or 32-bit float WAV is accepted.',
                $status
            );
        }
    }

    /**
     * Explains HTTP 500 for a voice the server could not find or read, which it reports as an internal error.
     */
    protected function buildHttpError(int $status, string $body): TTSRequestException
    {
        $detail = $this->findErrorText($body);
        if ($status !== 500 || preg_match('/not found|no wav files|valid WAV samples|XTTS-compatible WAV/i', $detail) !== 1) {
            return parent::buildHttpError($status, $body);
        }

        return new TTSRequestException(
            "{$this->settings->describe()} returned HTTP 500: {$detail}. Prepare the voice in the XTTS server's speakers folder.",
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
     * Returns whether a Content-Disposition value names the streaming mode file, as filename or RFC 5987 filename*.
     *
     * Every filename parameter is checked, ignoring case and any folder part.
     */
    private function namesStreamModeFile(string $disposition): bool
    {
        $names = [];
        preg_match_all('/(?:^|;)\s*filename\s*=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^;]*))/i', $disposition, $plain, PREG_SET_ORDER);
        foreach ($plain as $match) {
            $names[] = isset($match[2]) ? trim($match[2], " \t\"") : preg_replace('/\\\\(.)/s', '$1', $match[1]);
        }
        preg_match_all("/(?:^|;)\s*filename\*\s*=\s*[^']*'[^']*'([^;]*)/i", $disposition, $extended, PREG_SET_ORDER);
        foreach ($extended as $match) {
            $names[] = rawurldecode(trim($match[1]));
        }

        foreach ($names as $name) {
            if (strtolower(basename(str_replace('\\', '/', $name))) === self::STREAM_MODE_FILE) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refuses a voice name the server would read as a sample path or resolve outside its speakers folder.
     *
     * Names are opaque, case kept, up to 128 bytes of UTF-8. Slashes,
     * backslashes and ":" (a Windows drive) would make it a path, a leading
     * dot names "." or ".." or a hidden file, and ".wav" makes the server read
     * it as a sample file instead of a voice name.
     *
     * @param string $where Where the name was found, for the message.
     * @param class-string<TTSRequestException|TTSConfigurationException> $exceptionClass
     * @throws TTSRequestException|TTSConfigurationException
     */
    private function checkVoiceId(string $voiceId, string $where, string $exceptionClass = TTSRequestException::class): void
    {
        if (
            $voiceId === ''
            || strlen($voiceId) > self::MAX_VOICE_ID_BYTES
            || !mb_check_encoding($voiceId, 'UTF-8')
            || preg_match('#[/\\\\:\p{Cc}]#u', $voiceId) === 1
            || str_starts_with($voiceId, '.')
            || str_ends_with(strtolower($voiceId), '.wav')
        ) {
            // Only the start of an invalid name is shown, so a long or binary value stays out of the log.
            $shown = preg_replace('/[^\x20-\x7e]/', '?', substr($voiceId, 0, 64));
            throw new $exceptionClass(
                "The voice \"{$shown}\"{$where} is not an XTTS voice name: use the name of a voice prepared on the server,"
                . ' up to 128 bytes, without slashes, backslashes, ":", control characters, a leading dot or ".wav".'
            );
        }
    }
}
