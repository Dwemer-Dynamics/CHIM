<?php

/**
 * The single entry point application code uses to send requests to a configured LLM connector.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm;

use Chim\Core\Entities\System\ApiBadge;
use Chim\Lib\SharedKeyUnavailableException;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Drivers\Llm\Drivers\DecisionModelCatalog;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Drivers\Llm\Drivers\OpenAiJsonDriver;
use Chim\Drivers\Llm\Drivers\OpenRouterJsonDriver;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\Exception\DriverException;
use Chim\Drivers\Llm\Exception\DriverRequestException;
use Chim\Drivers\Llm\Exception\DriverTimeoutException;
use Chim\Drivers\Llm\Http\CurlTransport;
use Chim\Drivers\Llm\Http\HttpTransportInterface;
use Chim\Drivers\Llm\Logging\DatabaseLlmRequestRecorder;
use Chim\Drivers\Llm\Logging\LlmRequestRecorder;
use Chim\Lib\DiagnosticEvents;
use Chim\Lib\Logger;
use Closure;
use Throwable;
use WeakMap;

final class LLMWrapper
{
    /** Lists the installed driver identifiers for connector forms without constructing a provider. */
    public static function driverNames(): array
    {
        return array_keys(self::DRIVERS);
    }

    // Driver names stored in core_llm_connector.driver and the classes that handle them.
    private const DRIVERS = [
        'openaijson' => OpenAiJsonDriver::class,
        'openrouterjson' => OpenRouterJsonDriver::class,
    ];

    /** @var WeakMap<StreamHandle, int> Log entry of every request that is still running. */
    private WeakMap $logEntries;

    /** @var WeakMap<StreamHandle, ModelSlot> Released on close, abandonment or a completed stream. */
    private WeakMap $slots;

    /** @var WeakMap<StreamHandle, string> Request id copied for a later diagnostic line. */
    private WeakMap $diagnosticRequestIds;

    /**
     * Wraps an already configured driver; use fromConnector() or fromConnectorId().
     */
    private function __construct(
        private readonly LLMDriverInterface $driver,
        private readonly DriverSettings $settings,
        private readonly LlmRequestRecorder $recorder
    ) {
        $this->logEntries = new WeakMap();
        $this->slots = new WeakMap();
        $this->diagnosticRequestIds = new WeakMap();
    }

    /**
     * Loads a connector from the database and creates a wrapper for it.
     *
     * @throws DriverConfigurationException When the connector does not exist or is incomplete.
     */
    public static function fromConnectorId(int $connectorId, ?LlmRequestRecorder $recorder = null, ?HttpTransportInterface $transport = null): self
    {
        $connector = LlmConnector::findById($connectorId);
        if ($connector === null) {
            self::rejectConfiguration("LLM connector #{$connectorId} does not exist.");
        }

        Logger::log(Logger::DEBUG, "LLMWrapper", "Loading connector #{$connectorId}");

        return self::fromConnector($connector, $transport, $recorder);
    }

    /** Validates the dialogue endpoint and driver without starting a provider request. */
    public static function forDialogue(
        ?int $connectorId,
        ?LlmRequestRecorder $recorder = null,
        ?HttpTransportInterface $transport = null,
    ): self
    {
        $connector = $connectorId === null || $connectorId <= 0 ? null : LlmConnector::findById($connectorId);
        if ($connector === null) {
            self::rejectConfiguration('The selected dialogue connector is invalid or missing.');
        }
        $url = trim((string) $connector->getUrl());
        $parts = parse_url($url);
        if (self::isDecisionOnly($connector->getModel(), $parts ?: [])) {
            self::rejectConfiguration('The selected connector is a decision router and cannot generate dialogue.');
        }
        if (!is_array($parts)
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            self::rejectConfiguration('The selected dialogue connector needs a full HTTP or HTTPS endpoint without credentials or a fragment.');
        }

        return self::fromConnector($connector, $transport, $recorder);
    }

    /**
     * Identifies decision connectors: a known decision model or the legacy alias, any HTTPS URL whose path ends in
     * /decisions, or the legacy OpenRouter decisions endpoint.
     *
     * A plain HTTP URL makes a connector a decision connector only through its model, so a chat connector on a local
     * server is never sent to the decision driver, and a decision connector is never asked for dialogue.
     */
    public static function isDecisionOnly(?string $model, array $endpoint): bool
    {
        $model = strtolower(trim((string) $model));
        if ($model === DecisionModelDriver::ROUTER_MODEL || DecisionModelCatalog::has($model)) {
            return true;
        }
        $path = (string) ($endpoint['path'] ?? '');

        return (strtolower((string) ($endpoint['scheme'] ?? '')) === 'https' && ($endpoint['host'] ?? '') !== ''
                && preg_match('#/decisions/?$#i', $path) === 1)
            || (strtolower($endpoint['host'] ?? '') === 'openrouter.ai' && $path === '/api/alpha/decisions');
    }

    /**
     * Loads a decision connector from the database and creates its decision model driver.
     *
     * @throws DriverConfigurationException When the connector does not exist or is not a usable decision connector.
     */
    public static function forDecisionConnectorId(int $connectorId, ?HttpTransportInterface $transport = null): DecisionModelDriver
    {
        $connector = $connectorId <= 0 ? null : LlmConnector::findById($connectorId);
        if ($connector === null) {
            self::rejectConfiguration("LLM connector #{$connectorId} does not exist.");
        }

        return self::forDecisionConnector($connector, $transport);
    }

    /**
     * Creates the decision model driver for a decision connector; the transport is only replaced in tests.
     *
     * This is a separate path from the chat drivers: no request recorder, and only connectors that
     * isDecisionOnly() accepts. The connector's driver column must still name a known driver.
     *
     * @throws DriverConfigurationException When the connector is not a usable decision connector.
     */
    public static function forDecisionConnector(LlmConnector $connector, ?HttpTransportInterface $transport = null): DecisionModelDriver
    {
        $parts = parse_url(trim((string) $connector->getUrl()));
        if (!self::isDecisionOnly($connector->getModel(), is_array($parts) ? $parts : [])) {
            self::rejectConfiguration('The selected connector is not a decision connector.');
        }
        $settings = self::buildSettings($connector);

        try {
            return new DecisionModelDriver($settings, $transport ?? new CurlTransport());
        } catch (DriverConfigurationException $exception) {
            self::rejectConfiguration($exception->getMessage());
        }
    }

    /**
     * Creates a wrapper for a connector, selecting the driver named in its "driver" column.
     *
     * The transport is only replaced in tests; by default requests go over the network.
     * There is no fallback: an unknown driver or incomplete settings stop here.
     * Every request is recorded in the LLM request log unless another recorder is given.
     *
     * @throws DriverConfigurationException When the connector cannot be used.
     */
    public static function fromConnector(
        LlmConnector $connector,
        ?HttpTransportInterface $transport = null,
        ?LlmRequestRecorder $recorder = null
    ): self {
        $settings = self::buildSettings($connector);
        $transport ??= new CurlTransport();

        try {
            $driverClass = self::DRIVERS[$settings->driver];
            $driver = new $driverClass($settings, $transport);
        } catch (DriverConfigurationException $exception) {
            self::rejectConfiguration($exception->getMessage());
        }

        return new self($driver, $settings, $recorder ?? new DatabaseLlmRequestRecorder());
    }

    /**
     * Removes the credential this wrapper actually uses from synthetic test diagnostics.
     *
     * Diagnostic text is withheld for credential-bearing URLs and for keys too
     * short to redact without replacing ordinary text. No key leaves the wrapper.
     */
    public function redactConnectorTestText(string $text): ?string
    {
        $endpoint = parse_url($this->settings->url);
        if (!is_array($endpoint)
            || isset($endpoint['user']) || isset($endpoint['pass']) || !empty($endpoint['query'])) {
            return null;
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        $key = $this->settings->getApiKey();
        if ($key === '') {
            return $text;
        }
        if (strlen($key) < 8) {
            return null;
        }
        $encoded = base64_encode($key);
        $variants = [$key, rawurlencode($key), urlencode($key), $encoded, rtrim(strtr($encoded, '+/', '-_'), '=')];

        return str_replace(array_unique($variants), '[redacted]', $text);
    }

    /**
     * Returns the name of the driver handling this connector.
     */
    public function getDriverName(): string
    {
        return $this->driver->getName();
    }

    /**
     * Sends the request and returns a handle without waiting for the reply.
     *
     * Other work can be done before the reply is processed.
     *
     * @throws DriverException When the request cannot be sent.
     */
    public function open(LLMRequest $request): StreamHandle
    {
        $seconds = $request->totalTimeout;
        $slot = ModelSlot::enter($this->settings,
            $request->meta['schedule_as'] ?? $request->meta['purpose'] ?? '', $seconds, $request->cancelWhen);
        if ($slot !== null) {
            $request = $request->withTimeLimit($seconds)->withMeta(['single_model' => true]);
        }
        try {
            $stream = $this->driver->open($request);
            if ($slot !== null) {
                $this->slots[$stream] = $slot;
            }
        } catch (DriverException $exception) {
            $logId = $this->recorder->started($request, $this->settings, null);
            if ($logId !== null) {
                $this->recorder->finished($logId, null, $exception, 0.0);
            }
            DiagnosticEvents::failure(self::llmDiagnosticCode($exception), self::llmDiagnosticIds($request, $logId) + ['connector_id' => $this->settings->connectorId]);
            throw $exception;
        }

        $logId = $this->recorder->started($request, $this->settings, $stream->getRequestBody());
        if ($logId !== null) {
            $this->logEntries[$stream] = $logId;
        }
        $requestId = $request->meta['request_id'] ?? null;
        $this->diagnosticRequestIds[$stream] = is_string($requestId) ? $requestId : '';

        return $stream;
    }

    /**
     * Reads whatever reply data has arrived and reports what became available.
     *
     * @throws DriverException On network, provider, timeout, or response validation failures.
     */
    public function process(StreamHandle $stream): StreamResult
    {
        ($this->slots[$stream] ?? null)?->yieldIfNeeded();
        try {
            $result = $this->driver->process($stream);
        } catch (DriverException $exception) {
            $this->finishLog($stream, $exception);
            throw $exception;
        }

        if ($stream->isComplete()) {
            $logId = $this->logEntries[$stream] ?? null;
            $ids = [
                'request_id' => $this->diagnosticRequestIds[$stream] ?? null,
                'llm_log_id' => is_int($logId) ? $logId : null,
                'connector_id' => $this->settings->connectorId,
            ];
            $this->finishLog($stream, null);
            DiagnosticEvents::recover(DiagnosticEvents::LLM_RECOVERED, $ids);
        }

        return $result;
    }

    /**
     * Releases the request's connection. Safe to call in any state, any number of times.
     */
    public function close(StreamHandle $stream): void
    {
        $this->driver->close($stream);
        $this->finishLog($stream, null);
    }

    /**
     * Gives up on a running request for the caller's own reason, logging it as that failure, and releases its connection.
     *
     * Unlike close(), which records a request the caller stopped wanting as cancelled,
     * the request log and diagnostics show the given failure, so connector health
     * counts it. Nothing more of the abandoned reply is read.
     */
    public function abandon(StreamHandle $stream, DriverException $reason): void
    {
        $this->finishLog($stream, $reason);
        $this->driver->close($stream);
    }

    /**
     * Sends a non-streamed request and waits for the complete reply.
     *
     * @throws DriverException When the request fails or the reply is invalid.
     */
    public function fastRequest(LLMRequest $request, ?Closure $afterSend = null): LLMResponse
    {
        $stream = $this->open($request->withStreaming(false));

        try {
            // Let a waiting dialogue turn prepare speech or context while the reply is in flight.
            if ($afterSend !== null && !$stream->getConnection()->isFinished()) {
                $afterSend();
            }
            while (!$stream->isComplete()) {
                $this->process($stream);
            }
        } finally {
            $this->close($stream);
        }

        return $stream->getResponse()
            ?? throw new DriverRequestException("The request to {$this->settings->describe()} was cancelled.");
    }

    /**
     * Completes the log entry of a request, once; later calls for the same request do nothing.
     */
    private function finishLog(StreamHandle $stream, ?Throwable $error): void
    {
        ($this->slots[$stream] ?? null)?->release();
        unset($this->slots[$stream]);
        if (!isset($this->logEntries[$stream]) && !isset($this->diagnosticRequestIds[$stream])) {
            return;
        }

        $logId = $this->logEntries[$stream] ?? null;
        unset($this->logEntries[$stream]);
        $ids = [
            'request_id' => $this->diagnosticRequestIds[$stream] ?? null,
            'llm_log_id' => $logId,
            'connector_id' => $this->settings->connectorId,
        ];
        unset($this->diagnosticRequestIds[$stream]);
        if ($logId !== null) {
            $this->recorder->finished($logId, $stream, $error, $stream->getSecondsSinceStart());
        }
        if ($error !== null) {
            DiagnosticEvents::failure(self::llmDiagnosticCode($error), $ids);
        }
    }

    /**
     * Names the diagnostic code for a provider failure without copying the provider's text.
     */
    private static function llmDiagnosticCode(Throwable $error): string
    {
        if ($error instanceof DriverTimeoutException) {
            return DiagnosticEvents::LLM_TIMEOUT;
        }
        if ($error instanceof DriverConfigurationException) {
            return DiagnosticEvents::LLM_CONFIG;
        }

        return DiagnosticEvents::LLM_PROVIDER;
    }

    /**
     * Offers the request and log ids already kept for this call.
     *
     * @return array{request_id: mixed, llm_log_id: int|null}
     */
    private static function llmDiagnosticIds(LLMRequest $request, ?int $logId): array
    {
        return [
            'request_id' => $request->meta['request_id'] ?? null,
            'llm_log_id' => $logId,
        ];
    }

    /**
     * Opens a request and processes it until it finishes, passing each update to a callback.
     *
     * The callback receives every step that produced something new. Returning false
     * from it cancels the request. The connection is always released, also when
     * an exception is thrown.
     *
     * The optional step callback is called after every step that left the request
     * running, also when nothing new arrived, so the caller can act on its own
     * work between updates. It returns the longest time the next step may wait
     * for reply data, or null for the request's own wait.
     *
     * @param callable(StreamResult): (bool|null) $onUpdate
     * @param (callable(): (float|null))|null $onStep
     * @return LLMResponse|null The validated reply, or null when the request was cancelled.
     * @throws DriverException On network, provider, timeout, or response validation failures.
     */
    public function run(LLMRequest $request, callable $onUpdate, ?callable $onStep = null): ?LLMResponse
    {
        try {
            $stream = $this->open($request);
        } catch (\Chim\Drivers\Llm\Exception\ModelDeferred) {
            // Direct dialogue, greetings and barks use null for a cancelled stream.
            return null;
        }

        try {
            while (!$stream->isComplete()) {
                $result = $this->process($stream);
                if ($result->hasUpdates() && $onUpdate($result) === false) {
                    $this->close($stream);
                }
                if ($onStep !== null && !$stream->isComplete()) {
                    $stream->limitWait($onStep());
                }
            }

            return $stream->getResponse();
        } catch (\Chim\Drivers\Llm\Exception\ModelDeferred) {
            // A higher-priority turn took over before this optional line finished.
            return null;
        } finally {
            $this->close($stream);
        }
    }

    /**
     * Turns the stored connector columns into typed driver settings and resolves the API key.
     *
     * The driver name is checked first, so an unknown driver is reported before
     * anything else is looked up.
     *
     * @throws DriverConfigurationException
     */
    private static function buildSettings(LlmConnector $connector): DriverSettings
    {
        $connectorName = $connector->getId() === null ? 'The LLM connector' : "LLM connector #{$connector->getId()}";
        $driver = strtolower(trim((string) $connector->getDriver()));
        if (!isset(self::DRIVERS[$driver])) {
            self::rejectConfiguration(
                "{$connectorName} uses the unknown driver \"{$connector->getDriver()}\"; supported drivers are "
                . implode(', ', array_keys(self::DRIVERS)) . '.'
            );
        }

        $url = trim((string) $connector->getUrl());
        $model = trim((string) $connector->getModel());
        if ($url === '' || $model === '') {
            self::rejectConfiguration("{$connectorName} needs both a URL and a model.");
        }

        return new DriverSettings(
            driver: $driver,
            url: $url,
            model: $model,
            apiKey: self::resolveApiKey($connector, $connectorName),
            connectorId: $connector->getId(),
            label: $connector->getLabel(),
            provider: $connector->getProvider(),
            service: $connector->getService(),
            maxTokens: $connector->getMaxTokens(),
            temperature: self::toFloat($connector->getTemperature()),
            topP: self::toFloat($connector->getTopP()),
            topK: $connector->getTopK(),
            minP: self::toFloat($connector->getMinP()),
            topA: self::toFloat($connector->getTopA()),
            presencePenalty: self::toFloat($connector->getPresencePenalty()),
            frequencyPenalty: self::toFloat($connector->getFrequencyPenalty()),
            repetitionPenalty: self::toFloat($connector->getRepetitionPenalty()),
            enforceJson: $connector->getEnforceJson() === 1,
            prefillJson: $connector->getPrefillJson() === 1,
            jsonSchema: $connector->getJsonSchema() === 1,
            reasoningModel: $connector->getReasoningModel() === 1,
            metadata: $connector->getMetadata() ?? [],
            turbo: $connector->getTurbo() === 1,
        );
    }

    /**
     * Looks up the API key for this connector.
     *
     * A set badge that is missing or empty is always an error. A badge linked
     * to a global key is resolved for this connector's driver and URL only; a
     * decision connector takes one only as an OpenRouter key for its
     * effective decisions URL on OpenRouter's official origin. A linked key
     * that cannot be used refuses the connector, with no fallback. With no
     * badge, the one matching global key is used when there is exactly one;
     * otherwise the key is empty and a driver that needs one rejects that.
     *
     * @throws DriverConfigurationException
     */
    private static function resolveApiKey(LlmConnector $connector, string $connectorName): string
    {
        $badgeId = $connector->getApiBadgeId();
        try {
            $apiKey = ApiBadge::connectorKey($badgeId, 'llm', [
                'driver' => $connector->getDriver(),
                'url' => $connector->getUrl(),
                'model' => $connector->getModel(),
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
     * Converts a decimal column, which the database returns as a string, to a number.
     */
    private static function toFloat(?string $value): ?float
    {
        return $value === null ? null : (float) $value;
    }

    /**
     * Logs a configuration problem and stops with a typed exception.
     *
     * @throws DriverConfigurationException
     */
    private static function rejectConfiguration(string $message): never
    {
        Logger::log(Logger::ERROR, 'LLMWrapper', $message);
        DiagnosticEvents::failure(DiagnosticEvents::LLM_CONFIG);

        throw new DriverConfigurationException($message);
    }
}
