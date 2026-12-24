<?php

/**
 * Produces speech, clones voices, and lists voices with the Inworld TTS API.
 *
 * Inworld streams audio as lines of JSON, each holding a base64 piece of WAV
 * audio. The driver strips the header of every piece, writes the raw audio to
 * the cache file as it arrives, and writes one correct WAV header at the end.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Drivers;

use Chim\Drivers\Tts\DeliveryCues;
use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\Exception\TTSRequestException;
use Chim\Drivers\Tts\Http\TTSHttpRequest;
use Chim\Drivers\Tts\TTSJob;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Lib\Logger;

final class InworldDriver extends AbstractHttpTtsDriver
{
    public const DEFAULT_URL = 'https://api.inworld.ai';

    private const DEFAULT_MODEL = 'inworld-tts-2';
    // The older model reads emotion and sound tags aloud instead of performing them.
    private const MODEL_WITHOUT_TAGS = 'inworld-tts-1';
    private const SAMPLE_RATE = 22050;
    private const WAV_HEADER_BYTES = 44;
    private const MIN_SPEED = 0.5;
    private const MAX_SPEED = 1.5;
    private const MAX_TEMPERATURE = 2.0;
    private const MAX_CLONE_AUDIO_BYTES = 8388608;
    private const MAX_VOICE_NAME_LENGTH = 100;
    private const MAX_VOICE_PAGES = 20;
    private const OPERATION_CONNECT_TIMEOUT = 5.0;
    private const OPERATION_READ_TIMEOUT = 30.0;
    private const OPERATION_TOTAL_TIMEOUT = 120.0;
    private const OPERATION_MAX_RESPONSE_BYTES = 4194304;

    // Moods that Inworld performs as a delivery style rather than an emotion.
    private const DELIVERY_MOODS = ['whispering', 'laughing'];
    // Short language codes and the regional codes Inworld expects.
    private const LANGUAGES = [
        'en' => 'en-US',
        'zh' => 'zh-CN',
        'ko' => 'ko-KR',
        'ja' => 'ja-JP',
        'ru' => 'ru-RU',
        'it' => 'it-IT',
        'es' => 'es-ES',
        'pt' => 'pt-BR',
        'de' => 'de-DE',
        'fr' => 'fr-FR',
        'ar' => 'ar-SA',
        'pl' => 'pl-PL',
        'nl' => 'nl-NL',
        'hi' => 'hi-IN',
        'he' => 'he-IL',
    ];

    /**
     * Returns the driver name stored in core_tts_connector.driver.
     */
    public function getName(): string
    {
        return 'inworld';
    }

    /**
     * Describes Inworld; emotion and sound tags depend on the model in use.
     */
    public function getCapabilities(): array
    {
        $understandsTags = $this->modelUnderstandsTags();

        return [
            'languages' => array_keys(self::LANGUAGES),
            'supports_emotion' => $understandsTags,
            'supports_non_verbal_sounds' => $understandsTags,
            'prompt' => false,
            'cloning' => 'audio+text',
            'voice_samples' => false,
            'inworld' => [
                'model_id' => $this->getModelId(),
                'emotions' => $understandsTags ? DeliveryCues::EMOTIONS : [],
                'delivery_moods' => $understandsTags ? self::DELIVERY_MOODS : [],
            ],
        ];
    }

    /**
     * Returns the sound tags the model performs.
     *
     * Sounds enabled in the connector's tag dictionary are used when it has any;
     * otherwise the sounds Inworld documents.
     */
    public function getNonVerbalTags(): array
    {
        if (!$this->modelUnderstandsTags()) {
            return [];
        }

        $dictionary = $this->settings->metadata['PARALINGUISTIC_TAGS_DICTIONARY'] ?? null;
        if (is_string($dictionary)) {
            $dictionary = json_decode($dictionary, true);
        }

        $tags = [];
        foreach (is_array($dictionary['tags'] ?? null) ? $dictionary['tags'] : [] as $entry) {
            if (is_array($entry) && ($entry['type'] ?? '') === 'sound' && ($entry['on'] ?? true) === true && is_string($entry['tag'] ?? null)) {
                $tags[] = strtolower(trim($entry['tag'], " []\t"));
            }
        }

        return $tags === [] ? DeliveryCues::NON_VERBAL_TAGS : array_values(array_unique(array_filter($tags)));
    }

    /**
     * Creates an Inworld voice in the connector's workspace from a WAV sample.
     *
     * The voice ID argument is the display name of the new voice. The sample is
     * sent as base64 and never logged. Returns the voice ID Inworld assigned.
     */
    public function cloneVoice(string $voiceId, string $audio, ?string $text = null): string
    {
        $displayName = trim($voiceId);
        if ($displayName === '' || mb_strlen($displayName) > self::MAX_VOICE_NAME_LENGTH) {
            throw new TTSRequestException('A cloned voice needs a name of 1 to ' . self::MAX_VOICE_NAME_LENGTH . ' characters.');
        }
        if (strlen($audio) <= self::WAV_HEADER_BYTES || !str_starts_with($audio, 'RIFF') || substr($audio, 8, 4) !== 'WAVE') {
            throw new TTSRequestException("The sample for voice \"{$displayName}\" is not a valid WAV file.");
        }
        if (strlen($audio) > self::MAX_CLONE_AUDIO_BYTES) {
            throw new TTSRequestException(
                "The sample for voice \"{$displayName}\" is larger than " . intdiv(self::MAX_CLONE_AUDIO_BYTES, 1048576) . ' MB.'
            );
        }

        $workspace = $this->getWorkspace();
        if ($workspace === '') {
            throw new TTSConfigurationException("{$this->settings->describe()} needs a workspace to clone voices.");
        }

        $sample = ['audioData' => base64_encode($audio)];
        if ($text !== null && trim($text) !== '') {
            $sample['transcription'] = trim($text);
        }

        $reply = $this->sendAndWait(new TTSHttpRequest(
            'POST',
            $this->getBaseUrl() . '/voices/v1/workspaces/' . rawurlencode($workspace) . '/voices:clone',
            $this->buildHeaders(),
            $this->encodeJson([
                'displayName' => $displayName,
                'langCode' => $this->mapLanguage($this->getStringOption('language', 'en-US')),
                'voiceSamples' => [$sample],
                'description' => "Voice created by CHIM for {$displayName}",
            ]),
            self::OPERATION_CONNECT_TIMEOUT,
            self::OPERATION_TOTAL_TIMEOUT,
            self::OPERATION_MAX_RESPONSE_BYTES
        ), self::OPERATION_READ_TIMEOUT);

        if ($reply['status'] < 200 || $reply['status'] >= 300) {
            throw $this->buildHttpError($reply['status'], $reply['body']);
        }

        $newVoiceId = json_decode($reply['body'], true)['voice']['voiceId'] ?? null;
        if (!is_string($newVoiceId) || $newVoiceId === '') {
            throw new TTSRequestException("{$this->settings->describe()} did not return the ID of the cloned voice.");
        }

        $this->log(Logger::INFO, 'Voice cloned', [
            'voice' => $displayName,
            'voice_id' => $newVoiceId,
            'sample_bytes' => strlen($audio),
        ]);

        return $newVoiceId;
    }

    /**
     * Lists the voices available to the API key, following the pages of the reply.
     *
     * When a workspace is configured, voices cloned in other workspaces are left
     * out. Paging stops after a fixed number of pages.
     */
    public function listVoices(): array
    {
        $workspace = $this->getWorkspace();
        $voices = [];
        $pageToken = '';

        for ($page = 0; $page < self::MAX_VOICE_PAGES; $page++) {
            $query = http_build_query(
                array_filter(['pageSize' => 500, 'pageToken' => $pageToken], static fn (mixed $value): bool => $value !== ''),
                '',
                '&',
                PHP_QUERY_RFC3986
            );
            $reply = $this->sendAndWait(new TTSHttpRequest(
                'GET',
                $this->getBaseUrl() . '/voices/v1/voices?' . $query,
                $this->buildHeaders(),
                '',
                self::OPERATION_CONNECT_TIMEOUT,
                self::OPERATION_TOTAL_TIMEOUT,
                self::OPERATION_MAX_RESPONSE_BYTES
            ), self::OPERATION_READ_TIMEOUT);

            if ($reply['status'] < 200 || $reply['status'] >= 300) {
                throw $this->buildHttpError($reply['status'], $reply['body']);
            }

            $decoded = json_decode($reply['body'], true);
            // A partial lookup cannot prove a voice is missing. Sync may otherwise buy a duplicate clone.
            if (!is_array($decoded['voices'] ?? null) || !array_is_list($decoded['voices'])
                || !is_string($decoded['nextPageToken'] ?? '')) {
                throw new TTSRequestException("{$this->settings->describe()} returned an unreadable voice list.");
            }

            foreach ($decoded['voices'] as $row) {
                if (!is_string($row['voiceId'] ?? null) || trim($row['voiceId']) === '') {
                    throw new TTSRequestException("{$this->settings->describe()} returned a voice without an ID.");
                }
                if ($this->belongsToWorkspace($row, $workspace)) {
                    $voices[] = [
                        'id' => (string) ($row['voiceId'] ?? ''),
                        'name' => (string) ($row['displayName'] ?? $row['voiceId'] ?? ''),
                        'language' => (string) ($row['langCode'] ?? ''),
                        'source' => (string) ($row['source'] ?? ''),
                        'description' => (string) ($row['description'] ?? ''),
                    ];
                }
            }

            $pageToken = trim((string) ($decoded['nextPageToken'] ?? ''));
            if ($pageToken === '') {
                return $voices;
            }
        }

        throw new TTSRequestException("{$this->settings->describe()} returned more voice pages than can be checked.");
    }

    /**
     * Returns the Inworld voice ID for a requested voice.
     *
     * A connector imported from CHIM keeps a map from Skyrim voice types, such as
     * "femalenord", to Inworld voice IDs under imported_chim_voice_compat.voice_map.
     * The exact name is looked up first, then the name without regard to case.
     * A voice that is not in the map is an Inworld voice ID already and is sent as
     * it is; no other voice is put in its place. No voice means the default voice.
     */
    public function resolveVoiceId(string $voiceId): string
    {
        $voiceId = trim($voiceId);
        if ($voiceId === '') {
            return $this->getStringOption('default_voice', '');
        }

        $voiceMap = $this->getImportedVoiceMap();
        if (isset($voiceMap[$voiceId])) {
            return $voiceMap[$voiceId];
        }
        foreach ($voiceMap as $voiceType => $mappedVoiceId) {
            if (strcasecmp((string) $voiceType, $voiceId) === 0) {
                return $mappedVoiceId;
            }
        }

        return $voiceId;
    }

    /**
     * Tells whether the imported voice map names the game voice, exactly or without regard to case.
     *
     * An unmapped name would be sent as an Inworld voice ID, which is not a voice this connector speaks.
     */
    public function speaksGameVoice(string $voiceId, ?string $cachedSamplePath): bool
    {
        $voiceId = trim($voiceId);
        if ($voiceId === '') {
            return false;
        }
        foreach (array_keys($this->getImportedVoiceMap()) as $voiceType) {
            if (strcasecmp((string) $voiceType, $voiceId) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Requires the API key, which Inworld needs for every request.
     */
    protected function validateSettings(): void
    {
        parent::validateSettings();

        if ($this->settings->getApiKey() === '') {
            throw new TTSConfigurationException("{$this->settings->describe()} needs an API badge with the Inworld API key.");
        }
    }

    /**
     * Returns the settings configure() may change.
     */
    protected function getConfigurableOptions(): array
    {
        return ['model_id', 'language', 'speed', 'temperature', 'workspace', 'default_voice'];
    }

    /**
     * Builds the streaming speech request.
     *
     * The voice is an Inworld voice ID; the speed is limited to the range Inworld
     * accepts. Request options add parameters but never replace the ones set here.
     */
    protected function buildSpeechRequest(TTSRequest $request): TTSHttpRequest
    {
        $voiceId = $this->resolveVoiceId($request->voiceId);
        if ($voiceId === '') {
            throw new TTSRequestException("{$this->settings->describe()} needs a voice ID for every request.");
        }

        $speed = $request->speed ?? $this->getFloatOption('speed', 1.0);
        $temperature = $this->getFloatOption('temperature', 1.0);

        $body = array_replace($request->options, [
            'text' => $this->spokenLine($request),
            'voiceId' => $voiceId,
            'modelId' => $this->getModelId(),
            'language' => $this->mapLanguage($request->language ?? $this->getStringOption('language', 'en-US')),
            'audioConfig' => [
                'audioEncoding' => 'LINEAR16',
                'sampleRateHertz' => self::SAMPLE_RATE,
                'speakingRate' => min(self::MAX_SPEED, max(self::MIN_SPEED, $speed)),
            ],
            'temperature' => min(self::MAX_TEMPERATURE, max(0.0, $temperature)),
        ]);

        return new TTSHttpRequest(
            'POST',
            $this->getBaseUrl() . '/tts/v1/voice:stream',
            $this->buildHeaders(),
            $this->encodeJson($body),
            $request->connectTimeout,
            $request->totalTimeout,
            $request->maxResponseBytes
        );
    }

    /**
     * Names the Inworld voice ID sent.
     */
    protected function describeVoice(array $body): string
    {
        return (string) ($body['voiceId'] ?? '');
    }

    /**
     * Replaces voice sample data in a clone request with its size, so audio never reaches the log.
     */
    protected function prepareBodyForLog(array $body): array
    {
        foreach (is_array($body['voiceSamples'] ?? null) ? array_keys($body['voiceSamples']) : [] as $index) {
            $data = (string) ($body['voiceSamples'][$index]['audioData'] ?? '');
            $body['voiceSamples'][$index]['audioData'] = '(' . strlen($data) . ' characters omitted)';
        }

        return $body;
    }

    /**
     * Reserves room for the WAV header, which is written once the audio length is known.
     */
    protected function startAudio(TTSJob $job): void
    {
        $job->writeAudio(str_repeat("\0", self::WAV_HEADER_BYTES));
    }

    /**
     * Splits the received text into complete lines and writes the audio of each.
     *
     * An incomplete last line is kept until the rest of it arrives.
     */
    protected function receiveAudio(TTSJob $job, string $data): void
    {
        $lines = explode("\n", $job->takeTextBuffer() . $data);
        $job->keepTextBuffer(array_pop($lines));

        foreach ($lines as $line) {
            $this->writeStreamLine($job, $line);
        }
    }

    /**
     * Writes the last line, checks that audio arrived, and fills in the WAV header.
     */
    protected function finishAudio(TTSJob $job): void
    {
        $this->writeStreamLine($job, $job->takeTextBuffer());

        $audioBytes = $job->getAudioBytes() - self::WAV_HEADER_BYTES;
        if ($audioBytes <= 0) {
            throw new TTSRequestException(
                "{$this->settings->describe()} returned no audio.",
                $job->getConnection()?->getStatusCode()
            );
        }

        $job->overwriteStart($this->buildWavHeader($audioBytes));
    }

    /**
     * Decodes one line of the stream and writes its audio.
     *
     * Lines may carry an SSE "data:" prefix; event names and comments are skipped.
     * An error line stops the job, because the audio would be incomplete.
     *
     * @throws TTSRequestException
     */
    private function writeStreamLine(TTSJob $job, string $line): void
    {
        $line = trim($line);
        if (str_starts_with($line, 'data:')) {
            $line = trim(substr($line, 5));
        }
        if ($line === '' || $line === '[DONE]' || str_starts_with($line, ':') || str_starts_with($line, 'event:')) {
            return;
        }

        $chunk = json_decode($line, true);
        if (!is_array($chunk)) {
            throw new TTSRequestException("{$this->settings->describe()} sent an unreadable piece of audio.");
        }
        if (isset($chunk['error'])) {
            $detail = $this->findErrorText($line);
            throw new TTSRequestException(
                "{$this->settings->describe()} stopped with an error" . ($detail === '' ? '.' : ": {$detail}")
            );
        }

        $encodedAudio = $chunk['result']['audioContent'] ?? null;
        if (!is_string($encodedAudio)) {
            return;
        }

        $audio = base64_decode($encodedAudio, true);
        if ($audio === false) {
            throw new TTSRequestException("{$this->settings->describe()} sent audio that is not valid base64.");
        }

        $job->writeAudio($this->stripWavHeader($audio));
    }

    /**
     * Returns the raw audio of a WAV piece, or the bytes unchanged when they have no WAV header.
     *
     * The header is walked chunk by chunk to the "data" chunk, because its size is
     * not always 44 bytes.
     */
    private function stripWavHeader(string $audio): string
    {
        if (!str_starts_with($audio, 'RIFF') || substr($audio, 8, 4) !== 'WAVE') {
            return $audio;
        }

        $offset = 12;
        while ($offset + 8 <= strlen($audio)) {
            $chunkId = substr($audio, $offset, 4);
            $chunkSize = unpack('V', substr($audio, $offset + 4, 4))[1];
            if ($chunkId === 'data') {
                return substr($audio, $offset + 8);
            }
            $offset += 8 + $chunkSize + ($chunkSize % 2);
        }

        return '';
    }

    /**
     * Builds the header of a 16-bit mono WAV file holding the given number of audio bytes.
     */
    private function buildWavHeader(int $audioBytes): string
    {
        $channels = 1;
        $bitsPerSample = 16;
        $blockAlign = $channels * intdiv($bitsPerSample, 8);

        return 'RIFF' . pack('V', 36 + $audioBytes) . 'WAVE'
            . 'fmt ' . pack('VvvVVvv', 16, 1, $channels, self::SAMPLE_RATE, self::SAMPLE_RATE * $blockAlign, $blockAlign, $bitsPerSample)
            . 'data' . pack('V', $audioBytes);
    }

    /**
     * Recognise short delivery cues even after the dialogue wrapper made brackets literal.
     * Only known directions become model instructions. Leave ordinary parenthetical speech intact.
     */
    private function spokenLine(TTSRequest $request): string {
        $text = DeliveryCues::extract($request->text, $delivery);
        if ($text === '') {
            throw new TTSRequestException('No spoken words remain after delivery directions.');
        }
        if (!$this->modelUnderstandsTags()) {
            return $text;
        }
        if ($delivery !== '') {
            return "[{$delivery}] {$text}";
        }
        // Preserve an approved sound prefix when there is no explicit written delivery.
        if (str_starts_with($text, '[')) {
            return $text;
        }
        $mood = strtolower(trim($request->mood));
        if (in_array($mood, ['whisper', 'whispers', 'whipser'], true)) {
            $mood = 'whispering';
        }
        if (in_array($mood, self::DELIVERY_MOODS, true)) {
            return "[{$mood}] {$text}";
        }

        if (!in_array($request->getEmotionIntensity(), ['moderate', 'strong'], true)) {
            return $text;
        }

        $emotion = DeliveryCues::emotion($request->getEmotionName()) ?? '';

        return $emotion === '' ? $text : "[{$emotion}] {$text}";
    }

    /**
     * Converts a language code to the regional form Inworld expects, such as "en" to "en-US".
     *
     * Unknown codes fall back to English and are logged.
     */
    private function mapLanguage(string $language): string
    {
        $normalized = str_replace('_', '-', trim($language));
        if (preg_match('/^([A-Za-z]{2})-([A-Za-z]{2})$/', $normalized, $matches) === 1) {
            return strtolower($matches[1]) . '-' . strtoupper($matches[2]);
        }

        $mapped = self::LANGUAGES[strtolower($normalized)] ?? null;
        if ($mapped === null) {
            $this->log(Logger::INFO, 'Unknown language; using en-US', ['language' => $language]);

            return 'en-US';
        }

        return $mapped;
    }

    /**
     * Returns whether a voice row belongs to the workspace, or true when no workspace is configured.
     *
     * Voices without any workspace information are Inworld's own and are kept.
     *
     * @param array<string, mixed> $row
     */
    private function belongsToWorkspace(array $row, string $workspace): bool
    {
        $voiceId = (string) ($row['voiceId'] ?? '');
        if ($workspace === '' || !str_contains($voiceId, '__')) {
            return true;
        }

        return str_starts_with($voiceId, "{$workspace}__");
    }

    /**
     * Returns the request headers, including the Inworld credential.
     *
     * @return array<string, string>
     */
    private function buildHeaders(): array
    {
        return [
            'Authorization' => 'Basic ' . $this->settings->getApiKey(),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
    }

    /**
     * Returns the imported map from Skyrim voice types to Inworld voice IDs, keeping only text entries.
     *
     * The compatibility block may be stored as an object or as JSON text.
     *
     * @return array<string, string>
     */
    private function getImportedVoiceMap(): array
    {
        $compat = $this->settings->metadata['imported_chim_voice_compat'] ?? null;
        if (is_string($compat)) {
            $compat = json_decode($compat, true);
        }
        $stored = is_array($compat) && is_array($compat['voice_map'] ?? null) ? $compat['voice_map'] : [];

        $voiceMap = [];
        foreach ($stored as $voiceType => $mappedVoiceId) {
            if (is_string($mappedVoiceId) && trim($mappedVoiceId) !== '' && trim((string) $voiceType) !== '') {
                $voiceMap[trim((string) $voiceType)] = trim($mappedVoiceId);
            }
        }

        return $voiceMap;
    }

    /**
     * Returns the configured workspace name without a "workspaces/" prefix.
     */
    private function getWorkspace(): string
    {
        $workspace = $this->getStringOption('workspace', '');
        if (str_starts_with($workspace, 'workspaces/')) {
            $workspace = substr($workspace, strlen('workspaces/'));
        }

        return trim($workspace, '/ ');
    }

    /**
     * Returns the configured model, or Inworld's current default model.
     */
    private function getModelId(): string
    {
        return $this->getStringOption('model_id', self::DEFAULT_MODEL);
    }

    /**
     * Returns whether the model performs emotion and sound tags.
     */
    private function modelUnderstandsTags(): bool
    {
        return $this->getModelId() !== self::MODEL_WITHOUT_TAGS;
    }

    /**
     * Returns the API address without a trailing slash.
     */
    private function getBaseUrl(): string
    {
        return rtrim($this->settings->url, '/');
    }
}
