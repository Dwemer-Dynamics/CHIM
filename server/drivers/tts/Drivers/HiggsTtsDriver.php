<?php

/**
 * Produces speech with Higgs TTS 3 through the audio.cpp HTTP API.
 *
 * The speech body is model, input, and either a native voice name or a
 * voice_ref. A service on this machine receives a sample path. A remote
 * service receives that sample inline as base64. With no sample, the voice
 * name is sent so the service can use a voice it already has. Nothing in the
 * body selects a language, and no API key is sent.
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

final class HiggsTtsDriver extends AbstractHttpTtsDriver
{
    public const DEFAULT_URL = 'http://127.0.0.1:8025';
    // Voices installed beside the DwemerDistro Higgs service, read by path only when that service is on this machine.
    public const SERVICE_VOICE_DIRECTORY = '/home/dwemer/higgs-tts/voices';

    private const SPEECH_PATH = '/v1/audio/speech';
    private const VOICES_PATH = '/v1/audio/voices';
    private const DEFAULT_MODEL = 'higgs-v3';
    // The port the donor studio uses for its voice probe.
    private const LIST_CONNECT_TIMEOUT = 3.0;
    private const LIST_TOTAL_TIMEOUT = 5.0;
    private const LIST_READ_TIMEOUT = 5.0;
    private const LIST_MAX_RESPONSE_BYTES = 1048576;
    // Request size the DwemerDistro Higgs service accepts. Inline samples must fit in it.
    private const MAX_INLINE_REQUEST_BYTES = 1048576;
    // A remote upload larger than this is refused before it is read, as the donor reference helper does.
    private const MAX_REMOTE_SAMPLE_BYTES = 67108864;
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];

    private readonly string $baseUrl;

    /**
     * Creates the driver and checks that the endpoint can host the audio.cpp routes.
     *
     * @throws TTSConfigurationException When the URL is not a plain http(s) address.
     */
    public function __construct(
        TTSDriverSettings $settings,
        TTSHttpTransportInterface $transport,
        AudioCacheInterface $audioCache,
    ) {
        parent::__construct($settings, $transport, $audioCache);

        $this->baseUrl = preg_replace(
            '#' . preg_quote(self::SPEECH_PATH, '#') . '$#',
            '',
            rtrim($settings->url, '/')
        );
    }

    /**
     * Returns the driver name stored in core_tts_connector.driver.
     */
    public function getName(): string
    {
        return 'higgs';
    }

    /**
     * Describes Higgs: samples for reference audio, native names otherwise, no emotion, sounds, prompt, or cloning.
     *
     * voice_samples is true so the wrapper attaches the cached upload. The model
     * is the one the next speech request and voice list will name.
     */
    public function getCapabilities(): array
    {
        return [
            'languages' => [],
            'supports_emotion' => false,
            'supports_non_verbal_sounds' => false,
            'prompt' => false,
            'cloning' => 'none',
            'voice_samples' => true,
            'higgs' => [
                'model' => $this->model(),
            ],
        ];
    }

    /**
     * Returns no tags: Higgs is sent plain text.
     */
    public function getNonVerbalTags(): array
    {
        return [];
    }

    /**
     * Rejects cloning: a Higgs voice is a sample sent with the request, or a name the service already has.
     */
    public function cloneVoice(string $voiceId, string $audio, ?string $text = null): string
    {
        throw new TTSUnsupportedOperationException('The higgs driver cannot clone voices.');
    }

    /**
     * Lists the native voices the Higgs service reports for the configured model.
     *
     * The address is GET {base}/v1/audio/voices?model=... Local uploads are not
     * added here. A voice the service does not list can still be spoken by name.
     *
     * @return array<int, array{id: string, name: string}>
     * @throws TTSRequestException When the service cannot be reached or its list cannot be read.
     */
    public function listVoices(): array
    {
        $reply = $this->sendAndWait(new TTSHttpRequest(
            'GET',
            $this->baseUrl . self::VOICES_PATH . '?model=' . rawurlencode($this->model()),
            ['Accept' => 'application/json'],
            '',
            self::LIST_CONNECT_TIMEOUT,
            self::LIST_TOTAL_TIMEOUT,
            self::LIST_MAX_RESPONSE_BYTES
        ), self::LIST_READ_TIMEOUT);

        if ($reply['status'] < 200 || $reply['status'] >= 300) {
            throw $this->buildHttpError($reply['status'], $reply['body']);
        }

        $decoded = json_decode($reply['body'], true);
        if (!is_array($decoded) || (array_key_exists('voices', $decoded) && !is_array($decoded['voices']))) {
            throw new TTSRequestException("{$this->settings->describe()} returned an unreadable voice list.");
        }

        $voices = [];
        foreach ($decoded['voices'] ?? [] as $item) {
            $voice = $this->listedVoice($item);
            if ($voice !== null) {
                $voices[] = $voice;
            }
        }

        return $voices;
    }

    /**
     * Returns the Higgs voice name that will be sent for a requested voice.
     *
     * The result is the sample name with the directory and a trailing .wav
     * removed. An empty or unusable name is returned unchanged so the speech
     * request can refuse it; nothing is substituted.
     */
    public function resolveVoiceId(string $voiceId): string
    {
        return $this->normalizeVoiceName($voiceId) ?? trim($voiceId);
    }

    /**
     * Tells whether a local sample would speak this voice, without contacting Higgs.
     *
     * True when the cached sample, or on this machine the Higgs service voice
     * file, is 16-bit PCM. A remote sample must also fit the inline request
     * cap beside a short body. A native name with no such file is not claimed.
     */
    public function speaksGameVoice(string $voiceId, ?string $cachedSamplePath): bool
    {
        $name = $this->normalizeVoiceName($voiceId);
        if ($name === null) {
            return false;
        }

        $path = $this->readableFile($cachedSamplePath);
        if ($path === null && $this->isLocalService()) {
            $path = $this->readableFile($this->serviceVoicePath($name));
        }
        if ($path === null) {
            return false;
        }

        try {
            $format = PcmWavValidator::check($path, self::MAX_SAMPLE_FILE_BYTES);
        } catch (UnexpectedValueException) {
            return false;
        }
        if ($format['format'] !== PcmWavValidator::FORMAT_PCM || $format['extensible'] || $format['bits'] !== 16) {
            return false;
        }
        if ($this->isLocalService()) {
            return true;
        }

        $size = (int) filesize($path);

        return $size > 44 && $size <= $this->maxInlineBytes([
            'model' => $this->model(),
            'input' => '',
            'voice_ref' => ['type' => 'base64', 'data' => ''],
        ]);
    }

    /**
     * Requires a plain http(s) URL, so the speech and voice routes can be appended.
     */
    protected function validateSettings(): void
    {
        parent::validateSettings();

        $parts = parse_url($this->settings->url);
        if (!is_array($parts)) {
            throw new TTSConfigurationException("{$this->settings->describe()} needs an http or https URL.");
        }
        foreach (['user', 'pass', 'query', 'fragment'] as $part) {
            if (array_key_exists($part, $parts)) {
                throw new TTSConfigurationException("{$this->settings->describe()} needs a URL without a user name, password, query or fragment.");
            }
        }
    }

    /**
     * Returns the settings configure() may change.
     */
    protected function getConfigurableOptions(): array
    {
        return ['model'];
    }

    /**
     * Builds the audio.cpp speech request.
     *
     * The body is the model, the text, and either a voice name or a voice_ref.
     * Request options may add fields but cannot replace those, and language is
     * never sent.
     */
    protected function buildSpeechRequest(TTSRequest $request): TTSHttpRequest
    {
        $core = [
            'model' => $this->model(),
            'input' => $request->text,
        ];
        $body = array_replace($request->options, $core);
        unset($body['voice'], $body['voice_ref'], $body['language']);
        foreach ($this->resolveVoice($request, $core) as $key => $value) {
            $body[$key] = $value;
        }
        $encodedBody = $this->encodeJson($body);
        if (is_array($body['voice_ref'] ?? null) && strlen($encodedBody) > self::MAX_INLINE_REQUEST_BYTES) {
            throw $this->sampleTooLong($this->resolveVoiceId($request->voiceId), 0);
        }

        return new TTSHttpRequest(
            'POST',
            $this->baseUrl . self::SPEECH_PATH,
            ['Content-Type' => 'application/json', 'Accept' => 'audio/wav'],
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
     * Explains an inline voice reference the remote service rejected, without its response body.
     */
    protected function buildSpeechHttpError(TTSJob $job, int $status): TTSRequestException
    {
        if (!$this->isLocalService() && $job->getRequest()->voiceSamplePath !== null) {
            $message = match ($status) {
                413 => 'Higgs rejected the voice sample as too large (HTTP 413). Trim the voice sample and upload it again.',
                400, 415, 422 => "Higgs rejected the uploaded voice sample sent with the request (HTTP {$status}). "
                    . 'Update the remote audio.cpp service to a version that accepts base64 voice references.',
                500 => 'Higgs was unable to process the uploaded voice sample (HTTP 500). '
                    . 'Check that the sample is a valid WAV file and that the remote audio.cpp service supports base64 voice references.',
                default => null,
            };
            if ($message !== null) {
                return new TTSRequestException($message, $status);
            }
        }

        return new TTSRequestException("Higgs returned HTTP {$status}.", $status);
    }

    /**
     * Names the voice sent: a sample file by path, an inline sample by size, or the native voice name.
     */
    protected function describeVoice(array $body): string
    {
        $reference = $body['voice_ref'] ?? null;

        return match (true) {
            is_string($reference) => 'sample ' . $reference,
            is_array($reference) => 'inline sample (' . intdiv(strlen((string) ($reference['data'] ?? '')) * 3, 4) . ' bytes)',
            default => (string) ($body['voice'] ?? ''),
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
     * Returns the model the next request names.
     */
    private function model(): string
    {
        $model = $this->getStringOption('model', self::DEFAULT_MODEL);

        return $model !== '' ? $model : self::DEFAULT_MODEL;
    }

    /**
     * Decides whether the request names a native voice or sends a sample.
     *
     * @param array<string, mixed> $core
     * @return array<string, mixed>
     * @throws TTSRequestException When the voice name or the remote sample is unusable.
     */
    private function resolveVoice(TTSRequest $request, array $core): array
    {
        $name = $this->normalizeVoiceName($request->voiceId);
        if ($name === null) {
            throw new TTSRequestException($this->voiceNameError($request->voiceId));
        }

        $samplePath = $this->readableFile($request->voiceSamplePath);
        if ($samplePath === null && $this->isLocalService()) {
            $samplePath = $this->readableFile($this->serviceVoicePath($name));
        }
        if ($samplePath === null) {
            return ['voice' => $name];
        }
        if ($this->isLocalService()) {
            return ['voice_ref' => $samplePath];
        }

        return ['voice_ref' => ['type' => 'base64', 'data' => base64_encode($this->readInlineSample($name, $samplePath, $core))]];
    }

    /**
     * Returns the voice name Higgs is given, or null when the name cannot be used.
     *
     * A directory is dropped, then one trailing .wav. What remains must not be
     * empty, a dot path, a hidden name, or contain a path or control character.
     */
    private function normalizeVoiceName(string $voiceId): ?string
    {
        $name = $this->voiceStem($voiceId);
        if ($name === '' || $name === '.' || $name === '..' || $name[0] === '.' || strpbrk($name, "/\\") !== false) {
            return null;
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            return null;
        }

        return $name;
    }

    /**
     * Returns the sample stem the donor speech function and reference helper both produce.
     *
     * basename drops the directory and one exact ".wav" suffix. One more
     * trailing .wav is then removed without regard to case, so "a.wav.wav"
     * and "a.WAV" both become "a".
     */
    private function voiceStem(string $voiceId): string
    {
        $name = basename(str_replace('\\', '/', trim($voiceId)), '.wav');
        if (str_ends_with(strtolower($name), '.wav')) {
            $name = substr($name, 0, -4);
        }

        return $name;
    }

    /**
     * Returns the error for a voice name Higgs will not accept.
     */
    private function voiceNameError(string $voiceId): string
    {
        $name = $this->voiceStem($voiceId);

        return $name === '' || $name === '.' || $name === '..'
            ? 'Higgs requires an NPC voice sample or an explicit fallback voice.'
            : 'Voice name is not a valid sample name. Choose a voice without path characters.';
    }

    /**
     * Tells whether the service runs on this machine, so it can read a sample path.
     */
    private function isLocalService(): bool
    {
        return in_array(strtolower((string) parse_url($this->baseUrl, PHP_URL_HOST)), self::LOOPBACK_HOSTS, true);
    }

    /**
     * Returns the Higgs service's own file for a voice name.
     */
    private function serviceVoicePath(string $name): string
    {
        return self::SERVICE_VOICE_DIRECTORY . '/' . $name . '.wav';
    }

    /**
     * Returns a readable file path, or null when the path is missing or unreadable.
     */
    private function readableFile(?string $path): ?string
    {
        if ($path === null || $path === '' || !is_file($path) || !is_readable($path)) {
            return null;
        }

        return $path;
    }

    /**
     * Reads a remote voice sample that fits in the speech request.
     *
     * @param array<string, mixed> $core
     * @throws TTSRequestException
     */
    private function readInlineSample(string $name, string $samplePath, array $core): string
    {
        $size = (int) filesize($samplePath);
        $header = file_get_contents($samplePath, false, null, 0, 12);
        if (!is_string($header) || $size <= 44 || $size > self::MAX_REMOTE_SAMPLE_BYTES || !str_starts_with($header, 'RIFF') || substr($header, 8, 4) !== 'WAVE') {
            throw new TTSRequestException("Voice sample {$name}.wav is unreadable or not a valid WAV file. Upload it again.");
        }

        $maxRaw = $this->maxInlineBytes($core + ['voice_ref' => ['type' => 'base64', 'data' => '']]);
        if ($size > $maxRaw) {
            throw $this->sampleTooLong($name, $maxRaw);
        }

        $bytes = file_get_contents($samplePath);
        if (!is_string($bytes) || strlen($bytes) !== $size) {
            throw new TTSRequestException("Voice sample {$name}.wav is unreadable or not a valid WAV file. Upload it again.");
        }

        return $bytes;
    }

    /**
     * Returns how many raw sample bytes still fit in the request once the other fields are encoded.
     *
     * @param array<string, mixed> $body
     */
    private function maxInlineBytes(array $body): int
    {
        try {
            $envelope = strlen($this->encodeJson($body));
        } catch (TTSRequestException) {
            return 0;
        }

        return intdiv(max(0, self::MAX_INLINE_REQUEST_BYTES - $envelope), 4) * 3;
    }

    /**
     * Builds the error for a voice sample too long to send to a remote service.
     */
    private function sampleTooLong(string $name, int $maxRaw): TTSRequestException
    {
        $seconds = max(1, intdiv(max(0, $maxRaw), 48000));

        return new TTSRequestException(
            "Voice sample {$name}.wav is too long for the remote audio.cpp request limit. Trim it to about {$seconds} seconds and upload it again."
        );
    }

    /**
     * Returns one listed voice, or null when the entry has no name.
     *
     * @return array{id: string, name: string}|null
     */
    private function listedVoice(mixed $item): ?array
    {
        if (is_string($item)) {
            $id = trim($item);
            $name = $id;
        } elseif (is_array($item)) {
            $id = trim((string) ($item['id'] ?? $item['name'] ?? ''));
            $name = trim((string) ($item['name'] ?? $item['id'] ?? ''));
        } else {
            return null;
        }
        if ($id === '') {
            return null;
        }

        return ['id' => $id, 'name' => $name !== '' ? $name : $id];
    }
}
