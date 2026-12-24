<?php

/**
 * Runs the request lifecycle shared by TTS drivers that talk to a provider over HTTP.
 *
 * Each driver describes how to build its provider request and how received bytes
 * become audio; this class opens the request, waits for the reply, writes the
 * audio to a temporary file, publishes it under the cache key, and cleans up.
 *
 * The audio is published under a key derived from the caller's key and from
 * everything that decides how it sounds: driver, connector, endpoint, the
 * request body actually sent, the voice sample bytes, the API badge and an
 * optional "cache_revision". Audio made another way is never reused.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Drivers;

use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\Exception\TTSException;
use Chim\Drivers\Tts\Exception\TTSFileException;
use Chim\Drivers\Tts\Exception\TTSRequestException;
use Chim\Drivers\Tts\Exception\TTSTimeoutException;
use Chim\Drivers\Tts\Http\TTSHttpRequest;
use Chim\Drivers\Tts\Http\TTSHttpTransportInterface;
use Chim\Drivers\Tts\Storage\AudioCacheInterface;
use Chim\Drivers\Tts\TTSDriverInterface;
use Chim\Drivers\Tts\TTSDriverSettings;
use Chim\Drivers\Tts\TTSJob;
use Chim\Drivers\Tts\TTSJobState;
use Chim\Drivers\Tts\TTSProcessResult;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Lib\Logger;
use JsonException;

abstract class AbstractHttpTtsDriver implements TTSDriverInterface
{
    // How long one read waits for audio before the time limits are checked again.
    private const READ_WAIT_SECONDS = 0.1;
    // Provider error text included in messages is cut to this length.
    private const MAX_ERROR_DETAIL_LENGTH = 300;
    // Changing it retires every earlier cache key, for when the key rules themselves change.
    private const CACHE_IDENTITY_VERSION = 'tts-cache-1';
    // Voice sample files larger than this are refused, so every sample is hashed whole; game samples are far smaller.
    protected const MAX_SAMPLE_FILE_BYTES = 16777216;
    // Request headers that change the audio returned; all others, including credentials, stay out of the key.
    private const CACHE_IDENTITY_HEADERS = ['accept', 'content-type'];

    /** @var array<string, scalar> Settings changed with configure(). */
    private array $configuredOptions = [];

    /**
     * Creates the driver and checks that the connector settings are usable.
     *
     * @throws TTSConfigurationException When the settings are incomplete.
     */
    public function __construct(
        protected readonly TTSDriverSettings $settings,
        private readonly TTSHttpTransportInterface $transport,
        private readonly AudioCacheInterface $audioCache,
    ) {
        $this->validateSettings();
    }

    /**
     * Builds the provider request that produces audio for a speech request.
     *
     * @throws TTSRequestException When the request cannot be expressed for this provider.
     */
    abstract protected function buildSpeechRequest(TTSRequest $request): TTSHttpRequest;

    // Only the two local voice services can prime their model. Discard audio without opening a cache job.
    final public function warmVoice(TTSRequest $request): bool {
        if (!($this instanceof PocketTtsDriver || $this instanceof OmniVoiceDriver) || $this->settings->getApiKey() !== '') {
            return false;
        }
        $http = $this->buildSpeechRequest($request);
        if (!preg_match('~^http://(?:127\.0\.0\.1|localhost|\[::1\]):[0-9]{1,5}/(?:v1/audio/speech|tts_to_audio)$~iD', $http->url)) {
            return false;
        }
        $connection = $this->transport->open($http);
        try {
            while (!$connection->isFinished()) {
                $connection->read(self::READ_WAIT_SECONDS);
            }

            return $connection->getError() === null && $connection->getStatusCode() === 200;
        } finally {
            $connection->close();
        }
    }

    /**
     * Turns bytes received from a successful reply into audio written to the job's file.
     *
     * @throws TTSException When the bytes are not valid provider output.
     */
    abstract protected function receiveAudio(TTSJob $job, string $data): void;

    /**
     * Checks the complete reply and finishes the audio file before it is published.
     *
     * @throws TTSException When the reply did not contain usable audio.
     */
    abstract protected function finishAudio(TTSJob $job): void;

    /**
     * Returns the names of the settings configure() may change.
     *
     * @return array<int, string>
     */
    abstract protected function getConfigurableOptions(): array;

    /**
     * Starts producing audio and returns a job without waiting for the audio to arrive.
     *
     * The provider request is built first, because the cache key the audio is
     * published under is derived from it. Existing audio for that key is reused
     * unless the request asks for replacement. Anything created before a
     * failure is released again.
     */
    public function open(TTSRequest $request): TTSJob
    {
        $requestedKey = $request->cacheKey;
        try {
            // The caller's key is checked before anything is derived from it.
            $this->audioCache->getPath($requestedKey);
            $httpRequest = $this->buildSpeechRequest($request);
            $body = json_decode($httpRequest->body, true);
            $sampleDigests = $this->digestSampleFiles(is_array($body) ? $this->listSampleFiles($body) : []);
            $request = $request->withCacheKey($this->buildCacheKey($requestedKey, $httpRequest, $body, $sampleDigests));

            if (!$request->replaceExisting && $this->audioCache->exists($request->cacheKey)) {
                $this->log(Logger::DEBUG, 'Reusing cached audio', array_filter(
                    ['cache_key' => $request->cacheKey, 'requested_cache_key' => $requestedKey, 'voice' => $request->omitPayloadLogs ? '' : $request->voiceId],
                    static fn (string $value): bool => $value !== ''
                ));

                return TTSJob::fromCache($request, $this->audioCache->getPath($request->cacheKey));
            }

            $voiceUsed = is_array($body) ? $this->describeVoice($body) : '';
            $this->logHttpRequest($httpRequest, $request->cacheKey, $requestedKey, $request->omitPayloadLogs);
            $temporaryPath = $this->audioCache->createTemporaryFile($request->cacheKey);
        } catch (TTSException $exception) {
            $this->log(Logger::ERROR, 'Unable to start speech', [
                'cache_key' => $requestedKey,
                'error' => $request->omitPayloadLogs ? $exception::class : $exception->getMessage(),
            ]);
            throw $exception;
        }

        $connection = null;
        try {
            $connection = $this->transport->open($httpRequest);
            $job = new TTSJob($request, $connection, $temporaryPath);
            $job->setVoiceUsed($voiceUsed);
            $job->setSampleDigests($sampleDigests);
        } catch (TTSException $exception) {
            $connection?->close();
            $this->audioCache->discard($temporaryPath);
            $this->log(Logger::ERROR, 'Unable to start speech', [
                'cache_key' => $request->cacheKey,
                'error' => $request->omitPayloadLogs ? $exception::class : $exception->getMessage(),
            ]);
            throw $exception;
        }

        try {
            $this->startAudio($job);
        } catch (TTSException $exception) {
            $job->fail($exception);
            $this->release($job);
            $this->logResult($job, $exception);
            throw $exception;
        }

        return $job;
    }

    /**
     * Waits until the job's audio has arrived and is published, then reports the result.
     *
     * Audio is written to the temporary file while it arrives. Only a complete,
     * valid reply is published under the cache key; on any failure the job keeps
     * the reason, its temporary file is removed, and the exception is thrown.
     * A voice sample the provider read by path must still hold the bytes the
     * cache key was made from, or the audio could be filed under the wrong voice.
     */
    public function process(TTSJob $job): TTSProcessResult
    {
        if ($job->getState() === TTSJobState::Failed) {
            throw $job->getFailure();
        }
        if ($job->isComplete()) {
            return $job->buildResult();
        }

        try {
            $this->receiveReply($job);
            $this->checkReply($job);
            $this->finishAudio($job);
            $job->closeFile();
            $job->closeConnection();
            $this->checkSampleFiles($job);
            $job->complete($this->audioCache->publish(
                (string) $job->getTemporaryPath(),
                $job->getCacheKey(),
                $job->getRequest()->replaceExisting
            ));
        } catch (TTSException $exception) {
            $job->fail($exception);
            $this->release($job);
            $this->logResult($job, $exception);
            throw $exception;
        }

        $this->logResult($job);

        return $job->buildResult();
    }

    /**
     * Releases the job's connection and temporary file, cancelling it when it is still open.
     *
     * Published audio is never removed.
     */
    public function close(TTSJob $job): void
    {
        if ($job->getState() === TTSJobState::Open) {
            $job->cancel();
            $this->logResult($job);
        }

        $this->release($job);
    }

    /**
     * Produces audio and waits for it, returning the published file path or false when it failed.
     *
     * The job is closed in every case; the failure itself was already logged by open() or process().
     */
    public function synthesize(
        string $text,
        string $cacheKey,
        string $mood,
        array $emotion,
        string $voiceId,
        ?float $speed = null,
        ?float $pitch = null,
        ?string $language = null
    ): string|false {
        $request = new TTSRequest(
            text: $text,
            cacheKey: $cacheKey,
            voiceId: $voiceId,
            mood: $mood,
            emotion: $emotion,
            speed: $speed,
            pitch: $pitch,
            language: $language,
        );

        $job = null;
        try {
            $job = $this->open($request);

            return $this->process($job)->audioPath ?? false;
        } catch (TTSException) {
            return false;
        } finally {
            if ($job !== null) {
                $this->close($job);
            }
        }
    }

    /**
     * Overrides provider settings for the following requests.
     *
     * Only the settings listed by the driver can be changed, and only to text,
     * number, or true/false values.
     */
    public function configure(array $params): void
    {
        $allowed = $this->getConfigurableOptions();
        foreach ($params as $name => $value) {
            if (!in_array($name, $allowed, true)) {
                throw new TTSConfigurationException(
                    "The {$this->getName()} driver has no setting \"{$name}\"; available settings are "
                    . implode(', ', $allowed) . '.'
                );
            }
            if (!is_scalar($value)) {
                throw new TTSConfigurationException("The setting \"{$name}\" must be text, a number, or true/false.");
            }
        }

        $this->configuredOptions = array_replace($this->configuredOptions, $params);
    }

    /**
     * Returns the requested voice unchanged; drivers that translate voice names override this.
     */
    public function resolveVoiceId(string $voiceId): string
    {
        return $voiceId;
    }

    /**
     * Speaks no game voice by default; drivers with a voice map or voice samples override this.
     */
    public function speaksGameVoice(string $voiceId, ?string $cachedSamplePath): bool
    {
        return false;
    }

    /**
     * Checks the settings every HTTP driver needs. Drivers may add their own checks.
     *
     * @throws TTSConfigurationException
     */
    protected function validateSettings(): void
    {
        $scheme = strtolower((string) parse_url($this->settings->url, PHP_URL_SCHEME));
        $host = (string) parse_url($this->settings->url, PHP_URL_HOST);
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new TTSConfigurationException("{$this->settings->describe()} needs an http or https URL.");
        }
    }

    /**
     * Prepares the job's file before audio arrives. Drivers that write a header override this.
     *
     * @throws TTSException
     */
    protected function startAudio(TTSJob $job): void
    {
    }

    /**
     * Says, for the log, which voice a request body asks the provider for, such as "alba" or a sample file.
     *
     * Drivers name the voice field of their own payload; an empty text leaves it out of the log.
     *
     * @param array<mixed> $body
     */
    protected function describeVoice(array $body): string
    {
        return '';
    }

    /**
     * Returns a copy of a request body that is safe to log. Drivers remove audio data here.
     *
     * @param array<mixed> $body
     * @return array<mixed>
     */
    protected function prepareBodyForLog(array $body): array
    {
        return $body;
    }

    /**
     * Returns a copy of a request body for the cache key, with audio data replaced by its digest.
     *
     * Drivers that send voice samples override this: file names and base64 text
     * must never decide the key, only the audio bytes.
     *
     * @param array<mixed> $body
     * @return array<mixed>
     */
    protected function prepareBodyForCacheIdentity(array $body): array
    {
        return $body;
    }

    /**
     * Returns the voice sample files a request body names by path, for providers that read them themselves.
     *
     * Their bytes are hashed into the cache key and checked again before the audio is published.
     *
     * @param array<mixed> $body
     * @return array<int, string>
     */
    protected function listSampleFiles(array $body): array
    {
        return [];
    }

    /**
     * Returns the query parameters of the speech URL whose values decide the audio, such as "output_format".
     *
     * Only these values enter the cache key; other parameters count by name
     * alone, because their values may be credentials. Drivers that put an
     * audio setting in the URL list it here; none may list a secret.
     *
     * @return array<int, string>
     */
    protected function listCacheIdentityQueryNames(): array
    {
        return [];
    }

    /**
     * Returns, in lower case, further request headers whose values decide the audio, such as an API version.
     *
     * They join "accept" and "content-type" in the cache key. Drivers list only
     * headers they set to a fixed, non-secret value; "authorization" is never
     * taken, and a key that would hold the API key is refused anyway.
     *
     * @return array<int, string>
     */
    protected function listCacheIdentityHeaderNames(): array
    {
        return [];
    }

    /**
     * Returns the digest of voice sample bytes sent inline, in the same form as for sample files.
     */
    protected function digestSampleBytes(string $bytes): string
    {
        return hash('sha256', $bytes);
    }

    /**
     * Returns a text setting: from configure(), then the connector metadata, then the default.
     */
    protected function getStringOption(string $name, string $default): string
    {
        $value = $this->configuredOptions[$name] ?? null;
        if (is_scalar($value) && trim((string) $value) !== '') {
            return trim((string) $value);
        }

        return $this->settings->getMetadataString($name, $default);
    }

    /**
     * Returns a number setting: from configure(), then the connector metadata, then the default.
     */
    protected function getFloatOption(string $name, float $default): float
    {
        $value = $this->configuredOptions[$name] ?? $this->settings->metadata[$name] ?? null;

        return is_numeric($value) ? (float) $value : $default;
    }

    /**
     * Encodes a request body as JSON, keeping text and slashes readable for the provider.
     *
     * @param array<mixed> $body
     * @throws TTSRequestException When the body contains values JSON cannot represent.
     */
    protected function encodeJson(array $body): string
    {
        try {
            return json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new TTSRequestException(
                'The speech request could not be encoded as JSON; check the text for invalid characters.',
                null,
                $exception
            );
        }
    }

    /**
     * Sends a request and waits for its complete reply, for operations such as listing voices.
     *
     * The connection is always released. Replies with an error status are
     * returned too, so the caller can explain them.
     *
     * @return array{status: int, body: string}
     * @throws TTSRequestException When the network fails.
     * @throws TTSTimeoutException When the reply stops arriving or takes too long.
     */
    protected function sendAndWait(TTSHttpRequest $httpRequest, float $readTimeout): array
    {
        $this->logHttpRequest($httpRequest, null);
        $connection = $this->transport->open($httpRequest);
        $startedAt = microtime(true);
        $lastActivityAt = $startedAt;
        $body = '';

        try {
            while (true) {
                $data = $connection->read(self::READ_WAIT_SECONDS);
                if ($data !== '') {
                    $body .= $data;
                    $lastActivityAt = microtime(true);
                }
                if ($connection->isFinished()) {
                    break;
                }

                $this->checkTimeouts(
                    microtime(true) - $startedAt,
                    microtime(true) - $lastActivityAt,
                    $httpRequest->totalTimeout,
                    $readTimeout
                );
            }

            if ($connection->getError() !== null) {
                throw new TTSRequestException(
                    "{$this->settings->describe()} could not be reached: {$this->redact($connection->getError())}"
                );
            }

            return ['status' => $connection->getStatusCode(), 'body' => $body];
        } finally {
            $connection->close();
        }
    }

    /**
     * Builds the error for a provider reply with an unsuccessful status, including its own explanation.
     */
    protected function buildHttpError(int $status, string $body): TTSRequestException
    {
        $detail = $this->findErrorText($body);

        return new TTSRequestException(
            "{$this->settings->describe()} returned HTTP {$status}" . ($detail === '' ? '.' : ": {$detail}"),
            $status
        );
    }

    /**
     * Builds a speech error with access to the job's original request.
     */
    protected function buildSpeechHttpError(TTSJob $job, int $status): TTSRequestException
    {
        return $this->buildHttpError($status, $job->getErrorBody());
    }

    /**
     * Extracts a short, key-free explanation from a provider error reply.
     *
     * JSON replies are searched for a message; other replies are used as text.
     */
    protected function findErrorText(string $body): string
    {
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $error = $decoded['error'] ?? $decoded;
            $candidates = is_array($error)
                ? [$error['message'] ?? null, $error['detail'] ?? null, $decoded['message'] ?? null, $decoded['detail'] ?? null]
                : [$error];
            foreach ($candidates as $candidate) {
                if (is_string($candidate) && trim($candidate) !== '') {
                    return $this->shorten($this->redact(trim($candidate)));
                }
            }
        }

        $text = trim(preg_replace('/\s+/', ' ', strip_tags($body)) ?? '');

        return $this->shorten($this->redact($text));
    }

    /**
     * Replaces the API key with a placeholder wherever it appears in a text.
     */
    protected function redact(string $text): string
    {
        $apiKey = $this->settings->getApiKey();

        return $apiKey === '' ? $text : str_replace($apiKey, '[redacted]', $text);
    }

    /**
     * Writes a log entry about this connector, with the connector and driver always included.
     *
     * @param array<string, mixed> $details
     */
    protected function log(int $level, string $message, array $details = []): void
    {
        Logger::log($level, 'TTSDriver', [
            'message' => $message,
            'connector' => $this->settings->describe(),
        ] + $details);
    }

    /**
     * Reads the provider reply until the transfer ends, passing audio to the driver as it arrives.
     *
     * Bytes of an unsuccessful reply are kept as the error text instead.
     *
     * @throws TTSException
     */
    private function receiveReply(TTSJob $job): void
    {
        $connection = $job->getConnection();
        $request = $job->getRequest();

        while (true) {
            $data = $connection->read(self::READ_WAIT_SECONDS);
            if ($data !== '') {
                $job->recordReceived(strlen($data));
                if ($this->isSuccessStatus($connection->getStatusCode())) {
                    $this->receiveAudio($job, $data);
                } else {
                    $job->appendErrorBody($data);
                }
            }
            if ($connection->isFinished()) {
                return;
            }

            $this->checkTimeouts(
                $job->getSecondsSinceStart(),
                $job->getSecondsSinceActivity(),
                $request->totalTimeout,
                $request->readTimeout
            );
        }
    }

    /**
     * Checks that the transfer ended without a network error, with a successful status, and with audio.
     *
     * @throws TTSException
     */
    private function checkReply(TTSJob $job): void
    {
        $connection = $job->getConnection();
        if ($connection->getError() !== null) {
            throw new TTSRequestException(
                "{$this->settings->describe()} could not deliver the audio: {$this->redact($connection->getError())}",
                $connection->getStatusCode() ?: null
            );
        }

        $status = $connection->getStatusCode();
        if (!$this->isSuccessStatus($status)) {
            throw $this->buildSpeechHttpError($job, $status);
        }

        if ($job->getAudioBytes() === 0) {
            throw new TTSRequestException("{$this->settings->describe()} returned no audio.", $status);
        }
    }

    /**
     * Stops a transfer that has run too long in total or has received nothing for too long.
     *
     * @throws TTSTimeoutException
     */
    private function checkTimeouts(float $elapsed, float $idle, float $totalTimeout, float $readTimeout): void
    {
        if ($elapsed > $totalTimeout) {
            throw new TTSTimeoutException(
                "{$this->settings->describe()} did not finish within {$totalTimeout} seconds."
            );
        }
        if ($idle > $readTimeout) {
            throw new TTSTimeoutException(
                "{$this->settings->describe()} sent nothing for {$readTimeout} seconds."
            );
        }
    }

    /**
     * Returns whether an HTTP status means success.
     */
    private function isSuccessStatus(int $status): bool
    {
        return $status >= 200 && $status < 300;
    }

    /**
     * Builds the cache key the audio is published under: a SHA-256 followed by ".wav".
     *
     * It covers the caller's key and what decides the sound: driver, connector,
     * endpoint (without user, password, or query values that are not audio
     * selectors), the body as sent with
     * audio data reduced to digests, the voice sample digests, the API badge ID
     * and the optional "cache_revision" metadata. The API key is never part of
     * it; a request that would put it there is refused.
     *
     * @param array<string, string> $sampleDigests
     * @throws TTSConfigurationException When the API key would become part of the key.
     * @throws TTSRequestException When the identity cannot be encoded.
     */
    private function buildCacheKey(string $requestedKey, TTSHttpRequest $httpRequest, mixed $body, array $sampleDigests): string
    {
        $revision = $this->settings->getMetadataString('cache_revision');
        $identity = $this->encodeJson([
            'version' => self::CACHE_IDENTITY_VERSION,
            'requested_key' => $requestedKey,
            'driver' => $this->getName(),
            'connector' => $this->settings->connectorId,
            'endpoint' => $this->describeEndpoint($httpRequest),
            'body' => is_array($body) ? $this->sortKeys($this->prepareBodyForCacheIdentity($body)) : $httpRequest->body,
            'samples' => array_values($sampleDigests),
            'api_badge' => $this->settings->apiBadgeId,
            'revision' => $revision === '' ? null : $revision,
        ]);

        $apiKey = $this->settings->getApiKey();
        if ($apiKey !== '' && str_contains($identity, $apiKey)) {
            throw new TTSConfigurationException(
                "{$this->settings->describe()} sends its API key outside the request headers, so its audio cannot be cached."
            );
        }

        return hash('sha256', $identity) . '.wav';
    }

    /**
     * Describes where a request goes, leaving out everything that may carry a secret.
     *
     * User name and password are dropped. Query parameters stay by name, so
     * another provider operation still gets another key; only the values of
     * listCacheIdentityQueryNames() are kept. Only headers that change the
     * returned audio are kept: "accept", "content-type" and those of
     * listCacheIdentityHeaderNames(), never "authorization".
     *
     * @return array<string, mixed>
     */
    private function describeEndpoint(TTSHttpRequest $httpRequest): array
    {
        $parts = parse_url($httpRequest->url) ?: [];
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $selectors = $this->listCacheIdentityQueryNames();
        $query = [];
        foreach (explode('&', (string) ($parts['query'] ?? '')) as $pair) {
            [$name, $value] = array_map('rawurldecode', explode('=', $pair, 2) + [1 => '']);
            if ($name !== '') {
                $query[] = in_array($name, $selectors, true) ? [$name, $value] : [$name];
            }
        }
        sort($query);

        $headerNames = array_diff(
            array_merge(self::CACHE_IDENTITY_HEADERS, $this->listCacheIdentityHeaderNames()),
            ['authorization']
        );
        $headers = [];
        foreach ($httpRequest->getHeaders() as $name => $value) {
            if (in_array(strtolower($name), $headerNames, true)) {
                $headers[strtolower($name)] = trim($value);
            }
        }
        ksort($headers);

        return [
            'method' => $httpRequest->method,
            'scheme' => $scheme,
            'host' => strtolower((string) ($parts['host'] ?? '')),
            'port' => $parts['port'] ?? ($scheme === 'https' ? 443 : 80),
            'path' => ($parts['path'] ?? '') === '' ? '/' : $parts['path'],
            'query' => $query,
            'headers' => $headers,
        ];
    }

    /**
     * Returns the parameter names of a URL query, without their values.
     *
     * @return array<int, string>
     */
    private function listQueryNames(string $query): array
    {
        $names = [];
        foreach (explode('&', $query) as $pair) {
            $name = rawurldecode(explode('=', $pair, 2)[0]);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Returns a value with the keys of every object sorted, so equal bodies always encode the same way.
     *
     * Lists keep their order, because it is part of their meaning.
     */
    private function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $value = array_map(fn (mixed $item): mixed => $this->sortKeys($item), $value);
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    /**
     * Returns the digest of each voice sample file, keyed by its path.
     *
     * @param array<int, string> $paths
     * @return array<string, string>
     * @throws TTSRequestException When a sample cannot be read.
     */
    private function digestSampleFiles(array $paths): array
    {
        $digests = [];
        foreach ($paths as $path) {
            $digests[$path] = $this->digestSampleFile($path);
        }

        return $digests;
    }

    /**
     * Returns the digest of a voice sample file's bytes, in the same form as digestSampleBytes().
     *
     * The whole file is hashed. A file above the sample limit is refused rather
     * than partly hashed, and the size is taken from the open file so a file
     * swapped between the check and the read is noticed.
     *
     * @throws TTSRequestException When the file cannot be read, is too large, or changes while read.
     */
    private function digestSampleFile(string $path): string
    {
        $name = basename($path);
        $file = @fopen($path, 'rb');
        if ($file === false) {
            throw new TTSRequestException("The voice sample {$name} could not be read.");
        }

        try {
            $size = fstat($file)['size'] ?? null;
            if (!is_int($size)) {
                throw new TTSRequestException("The voice sample {$name} could not be read.");
            }
            if ($size > self::MAX_SAMPLE_FILE_BYTES) {
                throw new TTSRequestException(
                    "The voice sample {$name} is larger than " . intdiv(self::MAX_SAMPLE_FILE_BYTES, 1048576) . ' MB.'
                );
            }
            $context = hash_init('sha256');
            // One byte past the limit is allowed, so a file that grew after fstat() is caught below.
            $read = hash_update_stream($context, $file, self::MAX_SAMPLE_FILE_BYTES + 1);
        } finally {
            fclose($file);
        }
        if ($read !== $size) {
            throw new TTSRequestException("The voice sample {$name} changed while it was read.");
        }

        return hash_final($context);
    }

    /**
     * Checks that the voice samples the provider read by path still hold the bytes the cache key names.
     *
     * A sample replaced, removed or grown past the limit while the audio was
     * made means the audio may come from either version, so it is not
     * published under this key.
     *
     * @throws TTSFileException
     */
    private function checkSampleFiles(TTSJob $job): void
    {
        foreach ($job->getSampleDigests() as $path => $digest) {
            try {
                $current = $this->digestSampleFile($path);
            } catch (TTSRequestException) {
                $current = null;
            }
            if ($current !== $digest) {
                throw new TTSFileException(
                    'The voice sample ' . basename($path) . ' was replaced while the audio was made; the audio is not cached.'
                );
            }
        }
    }

    /**
     * Returns a request address that is safe to log: without user, password or query values.
     */
    private function describeUrlForLog(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '(unreadable URL)';
        }

        $query = array_map(static fn (string $name): string => "{$name}=…", $this->listQueryNames((string) ($parts['query'] ?? '')));

        return "{$parts['scheme']}://{$parts['host']}"
            . (isset($parts['port']) ? ":{$parts['port']}" : '')
            . ($parts['path'] ?? '')
            . ($query === [] ? '' : '?' . implode('&', $query));
    }

    /**
     * Closes the connection and file of a job and removes its temporary file.
     *
     * A cleanup problem is logged rather than thrown, so it never hides the
     * failure that led to the cleanup.
     */
    private function release(TTSJob $job): void
    {
        $job->closeConnection();

        try {
            $job->closeFile();
        } catch (TTSFileException $exception) {
            $this->log(Logger::ERROR, 'Unable to close the temporary audio file', ['error' => $exception->getMessage()]);
        }

        $temporaryPath = $job->getTemporaryPath();
        if ($temporaryPath === null) {
            return;
        }

        try {
            $this->audioCache->discard($temporaryPath);
        } catch (TTSFileException $exception) {
            $this->log(Logger::ERROR, 'Unable to remove the temporary audio file', ['error' => $exception->getMessage()]);
        }
    }

    /**
     * Logs a provider request, leaving out the headers that carry the API key, URL secrets, and any audio data.
     */
    private function logHttpRequest(TTSHttpRequest $httpRequest, ?string $cacheKey, ?string $requestedKey = null, bool $omitPayload = false): void
    {
        $body = $omitPayload ? null : json_decode($httpRequest->body, true);

        $this->log(Logger::DEBUG, 'Sending request', array_filter([
            'cache_key' => $cacheKey,
            'requested_cache_key' => $requestedKey,
            'method' => $httpRequest->method,
            'url' => $omitPayload ? null : $this->describeUrlForLog($httpRequest->url),
            'body' => is_array($body) ? $this->prepareBodyForLog($body) : null,
        ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * Logs how a job ended: its state, voice, status, duration, and byte counts, plus the error when it failed.
     */
    private function logResult(TTSJob $job, ?TTSException $failure = null): void
    {
        $result = $job->buildResult();

        $private = $job->getRequest()->omitPayloadLogs;
        $voice = $job->getRequest()->voiceId;
        $this->log($failure === null ? Logger::DEBUG : Logger::ERROR, 'Speech ' . $result->state->value, array_filter([
            'cache_key' => $result->cacheKey,
            // The voice the caller asked for, and what was sent for it (a sample, a named voice or the default).
            'voice' => $private || $voice === '' ? null : $voice,
            'voice_used' => $private || $job->getVoiceUsed() === '' ? null : $job->getVoiceUsed(),
            'http_status' => $result->httpStatus,
            'duration' => round($result->durationSeconds, 3),
            'bytes_received' => $result->bytesReceived,
            'audio_bytes' => $result->audioBytes,
            'error' => $failure === null ? null : ($job->getRequest()->omitPayloadLogs ? $failure::class : $failure->getMessage()),
        ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * Cuts a text to the length allowed in error messages.
     */
    private function shorten(string $text): string
    {
        return mb_strlen($text) > self::MAX_ERROR_DETAIL_LENGTH
            ? mb_substr($text, 0, self::MAX_ERROR_DETAIL_LENGTH) . '…'
            : $text;
    }
}
