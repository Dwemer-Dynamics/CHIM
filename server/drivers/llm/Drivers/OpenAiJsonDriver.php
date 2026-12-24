<?php

/**
 * Sends chat completion requests to OpenAI-compatible services and reads their streamed replies.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Drivers;

use Chim\Drivers\Llm\DriverSettings;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\Exception\DriverException;
use Chim\Drivers\Llm\Exception\DriverRequestException;
use Chim\Drivers\Llm\Exception\DriverTimeoutException;
use Chim\Drivers\Llm\Exception\ResponseParseException;
use Chim\Drivers\Llm\Http\HttpRequest;
use Chim\Drivers\Llm\Http\HttpTransportInterface;
use Chim\Drivers\Llm\Http\ProviderRaceConnection;
use Chim\Drivers\Llm\ProviderRace;
use Chim\Drivers\Llm\LLMDriverInterface;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMResponse;
use Chim\Drivers\Llm\Logging\PrivateReplyAudit;
use Chim\Drivers\Llm\Response\BoredInstructionParser;
use Chim\Drivers\Llm\Response\DialogueResponseParser;
use Chim\Drivers\Llm\Response\ParserUpdate;
use Chim\Drivers\Llm\StreamHandle;
use Chim\Drivers\Llm\StreamResult;
use Chim\Drivers\Llm\StreamState;
use Chim\Lib\Logger;
use JsonException;

class OpenAiJsonDriver implements LLMDriverInterface
{
    private const DONE_SENTINEL = '[DONE]';
    private const MAX_ERROR_DETAIL_LENGTH = 600;
    // Request body keys that connector or request options must never replace.
    private const PROTECTED_BODY_KEYS = ['model', 'messages', 'stream'];
    // PromptManager already includes a tailored answer format for these turns, including Rechat.
    private const FORMATTED_TURNS = ['dialogue', 'plugin_turn', 'npc_bored', 'dialogue.director.scene.line'];

    /**
     * Creates the driver and rejects settings it cannot work with.
     *
     * @throws DriverConfigurationException When the URL or model is missing or invalid.
     */
    public function __construct(
        protected readonly DriverSettings $settings,
        private readonly HttpTransportInterface $transport,
    ) {
        $this->validateSettings();
    }

    /**
     * Returns the driver name stored in the connector.
     */
    public function getName(): string
    {
        return 'openaijson';
    }

    /**
     * Sends the request and returns a handle without waiting for the reply.
     *
     * With JSON prefill enabled, the conversation ends with an assistant "{" so the
     * model continues the object; that brace is fed to the parser here.
     */
    public function open(LLMRequest $request): StreamHandle
    {
        $parser = $request->responseParser === null ? null : clone $request->responseParser;
        $messages = $request->messages;
        // Neither JSON object mode nor a prefilled brace tells the model which fields to write.
        if (!$this->settings->jsonSchema && $request->jsonMode
            && ($parser instanceof DialogueResponseParser || $parser instanceof BoredInstructionParser)
            && !in_array($request->meta['purpose'] ?? null, self::FORMATTED_TURNS, true)) {
            $example = [];
            foreach ($parser->getFieldDefinitions() as $name => $field) {
                $example[$name] = count($field->allowedValues ?? []) === 1 ? $field->allowedValues[0] : $field->description;
            }
            $messages[] = [
                'role' => 'user',
                'content' => "## Response format\n\nUse ONLY this JSON object to give your answer. "
                    . "Do not send any characters outside of this JSON structure:\n\n```json\n"
                    . $this->encodeRequestBody($example) . "\n```",
            ];
        }
        $prefill = $this->settings->prefillJson && $request->jsonMode ? '{' : '';
        if ($prefill !== '') {
            $messages[] = ['role' => 'assistant', 'content' => $prefill];
        }

        $headers = $this->buildHeaders($request);
        $body = $this->buildRequestBody($request, $messages);
        $httpRequest = new HttpRequest(
            url: $this->settings->url,
            headers: $headers,
            body: $this->encodeRequestBody($body),
            connectTimeout: $request->connectTimeout,
            totalTimeout: $request->totalTimeout,
            maxResponseBytes: $request->maxResponseBytes,
        );

        // A transient reference can reach the provider without becoming a local prompt log.
        $diagnostic = ['connector' => $this->settings->describe()];
        if (($request->meta['omit_payload_logs'] ?? false) !== true) {
            $diagnostic += [
                'url' => $this->settings->url,
                'headers' => array_diff_key($headers, ['Authorization' => true, 'x-api-key' => true]),
                'body' => $body,
            ];
        }
        Logger::log(Logger::DEBUG, 'LLMDriver', $diagnostic);

        // Turbo sends a streamed reply to several providers of the same model and keeps the first that answers.
        $raceProviders = $request->stream && empty($request->meta['single_model']) ? ProviderRace::providersFor($this->settings, $request->options) : [];
        try {
            $connection = $raceProviders === []
                ? $this->transport->open($httpRequest)
                : $this->openRace($httpRequest, $body, $raceProviders);
        } catch (DriverRequestException $exception) {
            // The transport's detail is outside text, so a dialogue request keeps neither it nor the exception.
            if (PrivateReplyAudit::applies($request)) {
                throw new DriverRequestException("Could not reach {$this->settings->describe()}.");
            }
            throw new DriverRequestException(
                "Could not reach {$this->settings->describe()}: " . $this->redact($exception->getMessage()),
                null,
                $exception
            );
        }

        $stream = new StreamHandle($request, $connection, $parser);
        $stream->setRequestBody($body);
        if ($prefill !== '') {
            $stream->appendContent($prefill);
            $parser?->feed($prefill);
        }

        return $stream;
    }

    /**
     * Reads whatever reply data has arrived and reports what became available.
     *
     * Each step checks cancellation, reads from the network, turns provider events
     * into reply text, and passes that text to the response parser. When the
     * provider finishes, the reply is validated as a whole; otherwise the time
     * limits are checked.
     */
    public function process(StreamHandle $stream): StreamResult
    {
        if ($stream->isComplete()) {
            return $this->buildResult($stream, '', '', new ParserUpdate());
        }

        if ($stream->getRequest()->cancelWhen !== null && ($stream->getRequest()->cancelWhen)() === true) {
            $stream->cancel();
            $this->logReply($stream, null);

            return $this->buildResult($stream, '', '', new ParserUpdate());
        }

        try {
            $connection = $stream->getConnection();
            $rawData = $connection->read($stream->getWaitSeconds());
            if ($rawData !== '') {
                $stream->appendBody($rawData);
            }
            if ($connection instanceof ProviderRaceConnection) {
                $stream->mergeEnvelope(['turbo' => $connection->getReport()]);
            }

            $text = $this->readReplyText($stream, $rawData);
            if ($text !== '') {
                $stream->recordReplyText();
            }
            $stream->appendContent($text);
            try {
                $update = $stream->getParser()?->feed($text) ?? new ParserUpdate();
            } catch (ResponseParseException $exception) {
                throw $this->withholdReplyText($stream, $exception);
            }

            // Time limits are checked after reading, so data that arrived while the
            // caller was busy elsewhere is still used.
            if ($stream->isProviderFinished()) {
                $stream->complete($this->buildResponse($stream));
                $this->logReply($stream, null);
            } else {
                $this->checkTimeouts($stream);
            }

            return $this->buildResult($stream, $rawData, $text, $update);
        } catch (DriverException $exception) {
            $stream->fail();
            $this->logReply($stream, $exception);
            throw $exception;
        }
    }

    /**
     * Releases the connection. A request that is still running is marked as cancelled.
     */
    public function close(StreamHandle $stream): void
    {
        $connection = $stream->getConnection();
        if ($connection instanceof ProviderRaceConnection) {
            $stream->mergeEnvelope(['turbo' => $connection->getReport()]);
        }
        if ($stream->getState() === StreamState::Open) {
            $stream->cancel();
            $this->logReply($stream, null);
        }
        $stream->cancel();
    }

    /**
     * Logs how a request ended and what the model replied, including replies that failed validation.
     *
     * The model text is logged as a bounded excerpt. When there is none, as with
     * HTTP or provider errors, an excerpt of the raw response body is logged
     * instead; the full reply stays in the LLM request log. A dialogue
     * reply (PrivateReplyAudit::applies()) is logged only as its validated
     * built-in fields, and never with its raw text or body.
     */
    /** Characters of the error and of each payload excerpt written to the application log. */
    private const LOG_ERROR_CHARS = 600;
    private const LOG_EXCERPT_CHARS = 1200;

    /** The start of a text, marked when it was cut. */
    private static function excerpt(string $text, int $chars): string
    {
        return mb_strlen($text, 'UTF-8') > $chars ? mb_substr($text, 0, $chars, 'UTF-8') . ' …' : $text;
    }

    private function logReply(StreamHandle $stream, ?DriverException $exception): void
    {
        $entry = [
            'connector' => $this->settings->describe(),
            'state' => $stream->getState()->value,
            'http_status' => $stream->getConnection()->getStatusCode(),
        ];
        if (($stream->getRequest()->meta['omit_payload_logs'] ?? false) !== true) {
            $content = $stream->getContent();
            if (PrivateReplyAudit::applies($stream->getRequest())) {
                $entry['error'] = PrivateReplyAudit::errorMessage($exception);
                $entry['content'] = PrivateReplyAudit::content($stream->getResponse());
                $entry['envelope'] = PrivateReplyAudit::envelope($stream->getEnvelope());
            } else {
                $entry['error'] = $exception === null ? null : self::excerpt($this->redact($exception->getMessage()), self::LOG_ERROR_CHARS);
                $entry['content'] = self::excerpt($content, self::LOG_EXCERPT_CHARS);
                $entry['envelope'] = self::excerpt(
                    (string) json_encode($stream->getEnvelope(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                    self::LOG_EXCERPT_CHARS
                );
                if ($content === '') {
                    $entry['raw_body'] = self::excerpt($this->redact($stream->getBody()), self::LOG_EXCERPT_CHARS);
                }
            }
        }

        Logger::log($exception === null ? Logger::DEBUG : Logger::ERROR, 'LLMDriver', $entry);
    }

    /**
     * Sends a non-streamed request and waits for the complete reply.
     *
     * It uses the same request building, authentication, time limits, and error
     * handling as streamed requests. A response parser is used only when the
     * request includes one.
     */
    public function fastRequest(LLMRequest $request): LLMResponse
    {
        $stream = $this->open($request->withStreaming(false));

        try {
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
     * Opens one leg per provider, each pinned to its provider, and races them on one connection.
     *
     * A leg that cannot even be started is left out; only when none starts does the
     * last start failure stop the request.
     *
     * @param array<string, mixed> $body
     * @param list<string> $providers
     * @throws DriverRequestException When no leg can be started.
     */
    private function openRace(HttpRequest $template, array $body, array $providers): ProviderRaceConnection
    {
        $connections = [];
        $lastFailure = null;
        foreach ($providers as $provider) {
            try {
                $connections[$provider] = $this->transport->open(new HttpRequest(
                    url: $template->url,
                    headers: $template->getHeaders(),
                    body: $this->encodeRequestBody(ProviderRace::pinTo($this->settings, $body, $provider)),
                    connectTimeout: $template->connectTimeout,
                    totalTimeout: $template->totalTimeout,
                    maxResponseBytes: $template->maxResponseBytes,
                    sendBeforeReturning: false,
                ));
            } catch (DriverRequestException $exception) {
                $lastFailure = $exception;
            }
        }
        if ($connections === []) {
            throw $lastFailure ?? new DriverRequestException('No provider could be reached.');
        }

        return new ProviderRaceConnection($connections);
    }

    /**
     * Builds the chat completion request body.
     *
     * Adapters for specific services extend this with their own parameters.
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @return array<string, mixed>
     */
    protected function buildRequestBody(LLMRequest $request, array $messages): array
    {
        $body = [
            'model' => $this->settings->model,
            'messages' => $messages,
            'stream' => $request->stream,
            'max_tokens' => $this->settings->maxTokens,
            'temperature' => $this->settings->temperature,
            'top_p' => $this->settings->topP,
            'presence_penalty' => $this->settings->presencePenalty,
            'frequency_penalty' => $this->settings->frequencyPenalty,
            'response_format' => $this->buildResponseFormat($request),
            // A streamed reply reports its token usage, prompt-cache reads included, only when asked.
            'stream_options' => $request->stream ? ['include_usage' => true] : null,
        ];

        $body = array_replace($body, array_diff_key($request->options, array_flip(self::PROTECTED_BODY_KEYS)));

        // An unset setting, or an option set to null (such as max_tokens for a request with no token limit), is left out.
        return array_filter($body, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Builds the HTTP headers, including the API key when the connector has one.
     *
     * @return array<string, string>
     */
    protected function buildHeaders(LLMRequest $request): array
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => $request->stream ? 'text/event-stream' : 'application/json',
        ];

        if ($this->settings->getApiKey() !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->settings->getApiKey();
        }

        return $headers;
    }

    /**
     * Checks the settings every OpenAI-compatible service needs.
     *
     * @throws DriverConfigurationException
     */
    protected function validateSettings(): void
    {
        $scheme = parse_url($this->settings->url, PHP_URL_SCHEME);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new DriverConfigurationException(
                "{$this->settings->describe()} needs an http or https URL; \"{$this->settings->url}\" is not valid."
            );
        }

        if (trim($this->settings->model) === '') {
            throw new DriverConfigurationException("{$this->settings->describe()} has no model configured.");
        }
    }

    /**
     * Replaces the API key in any text that may be logged or shown to users.
     */
    protected function redact(string $text): string
    {
        return $this->settings->getApiKey() === '' ? $text : str_replace($this->settings->getApiKey(), '[redacted]', $text);
    }

    /**
     * Chooses how JSON output is requested, based on the request and the connector settings.
     *
     * A schema is sent when the connector allows schemas and the request has one;
     * otherwise plain JSON mode is used when the connector enforces JSON.
     *
     * @return array<string, mixed>|null
     */
    private function buildResponseFormat(LLMRequest $request): ?array
    {
        if (!$request->jsonMode) {
            return null;
        }

        if ($this->settings->jsonSchema && $request->jsonSchema !== null) {
            return ['type' => 'json_schema', 'json_schema' => $request->jsonSchema];
        }

        return $this->settings->enforceJson ? ['type' => 'json_object'] : null;
    }

    /**
     * Encodes the request body, reporting content that cannot be represented as JSON.
     *
     * @param array<string, mixed> $body
     */
    private function encodeRequestBody(array $body): string
    {
        try {
            return json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new DriverRequestException('The request could not be encoded as JSON: ' . $exception->getMessage());
        }
    }

    /**
     * Fails the request when it has run too long in total or no data arrived for too long.
     *
     * These checks also apply when the caller waits a long time between process() calls.
     */
    private function checkTimeouts(StreamHandle $stream): void
    {
        $request = $stream->getRequest();

        if ($stream->getSecondsSinceStart() > $request->totalTimeout) {
            throw new DriverTimeoutException(
                "{$this->settings->describe()} did not finish within {$request->totalTimeout} seconds."
            );
        }

        if ($stream->getSecondsSinceActivity() > $request->readTimeout) {
            throw new DriverTimeoutException(
                "{$this->settings->describe()} sent no data for {$request->readTimeout} seconds."
            );
        }
    }

    /**
     * Turns newly received bytes into reply text and detects the end of the reply.
     *
     * Streamed replies arrive as server-sent events. Non-streamed replies and HTTP
     * errors are only handled once the whole body has arrived. A dialogue reply's
     * failures use fixed text with the HTTP status, without the network layer's
     * or the provider's own text (PrivateReplyAudit).
     */
    private function readReplyText(StreamHandle $stream, string $rawData): string
    {
        $connection = $stream->getConnection();
        $status = $connection->getStatusCode();
        $private = PrivateReplyAudit::applies($stream->getRequest());
        $isStreamedReply = $stream->getRequest()->stream && $status < 400;

        $text = '';
        if ($isStreamedReply) {
            $text = $this->readStreamEvents($stream, $stream->getSseDecoder()->feed($rawData));
        }

        if (!$connection->isFinished() || $stream->isProviderFinished()) {
            return $text;
        }

        if ($connection->getError() !== null) {
            // A time limit reached by the network layer is a timeout, not a general request failure.
            $message = "The request to {$this->settings->describe()} failed"
                . ($private ? '.' : ': ' . $this->redact($connection->getError()));
            $httpStatus = $status === 0 ? null : $status;
            if ($connection->hasTimedOut()) {
                throw new DriverTimeoutException($message, $httpStatus);
            }
            throw new DriverRequestException($message, $httpStatus);
        }

        if ($status >= 400 || $status === 0) {
            throw new DriverRequestException(
                "{$this->settings->describe()} returned HTTP {$status}"
                . ($private ? '.' : ': ' . $this->describeProviderError($stream->getBody())),
                $status
            );
        }

        if ($isStreamedReply) {
            return $text . $this->readStreamEndWithoutSentinel($stream);
        }

        return $this->readCompleteBody($stream);
    }

    /**
     * Collects the reply text from server-sent events and records provider details.
     *
     * @param array<int, string> $events
     */
    private function readStreamEvents(StreamHandle $stream, array $events): string
    {
        $text = '';

        foreach ($events as $eventData) {
            if (trim($eventData) === self::DONE_SENTINEL) {
                $stream->markProviderFinished();
                continue;
            }

            $event = $this->decodeProviderJson($stream, $eventData, 'a streamed event');
            if (isset($event['error'])) {
                throw new DriverRequestException(
                    "{$this->settings->describe()} reported an error during the reply"
                    . (PrivateReplyAudit::applies($stream->getRequest()) ? '.' : ': ' . $this->describeProviderError($eventData))
                );
            }

            $choice = $event['choices'][0] ?? [];
            // A refused dialogue must not release pending speech, even if the preceding JSON was complete.
            if (($stream->getRequest()->meta['purpose'] ?? null) === 'dialogue'
                && (!empty($choice['delta']['refusal']) || ($choice['finish_reason'] ?? null) === 'content_filter')) {
                throw new DriverRequestException('The provider declined the dialogue reply.');
            }
            $content = $choice['delta']['content'] ?? null;
            if (is_string($content)) {
                $text .= $content;
            }

            $stream->mergeEnvelope(array_filter([
                'id' => $event['id'] ?? null,
                'model' => $event['model'] ?? null,
                'finish_reason' => $choice['finish_reason'] ?? null,
                'usage' => $event['usage'] ?? null,
            ], static fn (mixed $value): bool => $value !== null));
        }

        return $text;
    }

    /**
     * Accepts a stream that ended without "[DONE]", but only if the provider reported a finish reason.
     */
    private function readStreamEndWithoutSentinel(StreamHandle $stream): string
    {
        $text = $this->readStreamEvents($stream, $stream->getSseDecoder()->finish());
        if (!$stream->isProviderFinished() && !isset($stream->getEnvelope()['finish_reason'])) {
            throw new DriverRequestException(
                "The reply from {$this->settings->describe()} ended before the provider finished it."
            );
        }

        $stream->markProviderFinished();

        return $text;
    }

    /**
     * Reads the reply text from a complete, non-streamed provider body.
     */
    private function readCompleteBody(StreamHandle $stream): string
    {
        $body = $this->decodeProviderJson($stream, $stream->getBody(), 'the reply');
        if (isset($body['error'])) {
            throw new DriverRequestException(
                "{$this->settings->describe()} reported an error"
                . (PrivateReplyAudit::applies($stream->getRequest()) ? '.' : ': ' . $this->describeProviderError($stream->getBody()))
            );
        }

        $content = $body['choices'][0]['message']['content'] ?? null;
        if (!is_string($content)) {
            throw new DriverRequestException("The reply from {$this->settings->describe()} contains no message text.");
        }

        $stream->mergeEnvelope($body);
        $stream->markProviderFinished();

        return $content;
    }

    /**
     * Builds the final response after validating the complete reply.
     */
    private function buildResponse(StreamHandle $stream): LLMResponse
    {
        try {
            $data = $stream->getParser()?->finish();
        } catch (ResponseParseException $exception) {
            $exception = $this->withholdReplyText($stream, $exception);
            if (($stream->getEnvelope()['finish_reason'] ?? null) === 'length') {
                throw new ResponseParseException(
                    $exception->getMessage() . ' The model stopped at the max_tokens limit of '
                    . "{$this->settings->describe()}.",
                    $exception->getErrors()
                );
            }
            throw $exception;
        }

        $envelope = $stream->getEnvelope();
        // A complete non-streamed body also carries the reply text; keep the envelope free of it.
        unset($envelope['choices'][0]['message']['content']);

        return new LLMResponse($stream->getContent(), $data, $envelope);
    }

    /**
     * Creates the result object for one processing step.
     */
    private function buildResult(StreamHandle $stream, string $rawData, string $text, ParserUpdate $update): StreamResult
    {
        return new StreamResult(
            state: $stream->getState(),
            httpStatus: $stream->getConnection()->getStatusCode(),
            rawData: $rawData,
            text: $text,
            fields: $update->fields,
            fragments: $update->fragments,
            envelope: $stream->getEnvelope(),
            response: $stream->getResponse(),
        );
    }

    /**
     * Decodes provider JSON, reporting invalid data as a protocol failure.
     *
     * The invalid data is quoted in the error, except for a dialogue reply,
     * where it may be a piece of the NPC's private thought.
     *
     * @return array<string, mixed>
     */
    private function decodeProviderJson(StreamHandle $stream, string $json, string $description): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $decoded = null;
        }

        if (!is_array($decoded)) {
            throw new DriverRequestException(
                "{$this->settings->describe()} sent invalid JSON in {$description}"
                . (PrivateReplyAudit::applies($stream->getRequest()) ? '.' : ': ' . $this->shorten($this->redact($json)))
            );
        }

        return $decoded;
    }

    /**
     * Extracts a readable message from a provider error body, without secrets and at a limited length.
     */
    private function describeProviderError(string $body): string
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $decoded = null;
        }

        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;
        $message = $this->findErrorText($error) ?? $body;

        // Routers such as OpenRouter report a generic message and keep the upstream
        // provider's own explanation in metadata.raw, either as JSON or plain text.
        $rawDetail = is_array($error) ? ($error['metadata']['raw'] ?? null) : null;
        if (is_string($rawDetail) && trim($rawDetail) !== '') {
            try {
                $decodedDetail = json_decode($rawDetail, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $decodedDetail = null;
            }
            $detail = is_array($decodedDetail)
                ? ($this->findErrorText($decodedDetail['error'] ?? $decodedDetail) ?? $rawDetail)
                : $rawDetail;

            $providerName = $error['metadata']['provider_name'] ?? null;
            $message .= is_string($providerName) ? " ({$providerName}: {$detail})" : " ({$detail})";
        }

        return $this->shorten($this->redact(trim($message) === '' ? '(empty reply)' : $message));
    }

    /**
     * Returns the readable text of a provider error, which is either a string or an object with a message.
     */
    private function findErrorText(mixed $error): ?string
    {
        return match (true) {
            is_string($error) && trim($error) !== '' => trim($error),
            is_array($error) && is_string($error['message'] ?? null) => trim($error['message']),
            default => null,
        };
    }

    /**
     * Limits provider text included in error messages.
     */
    private function shorten(string $text): string
    {
        return mb_strimwidth($text, 0, self::MAX_ERROR_DETAIL_LENGTH, '...');
    }

    /**
     * Returns a parse failure of a dialogue reply without any text taken from the reply.
     *
     * Field checks name only the fields the parser defines and are kept, as are
     * the fixed messages for an empty or cut-off reply. A malformed-JSON message
     * can quote the reply's own keys or text, so only where it went wrong is
     * kept. Other requests keep the failure as it is.
     */
    private function withholdReplyText(StreamHandle $stream, ResponseParseException $exception): ResponseParseException
    {
        $message = $exception->getMessage();
        if (!PrivateReplyAudit::applies($stream->getRequest()) || $exception->getErrors() !== []
            || preg_match('/^The reply (did not contain a JSON object|ended before the JSON object was complete \(after \d+ bytes\))\.$/', $message) === 1
        ) {
            return $exception;
        }
        $where = preg_match('/^Malformed JSON in the reply near byte \d+/', $message, $match) === 1 ? $match[0] : 'Malformed JSON in the reply';

        return new ResponseParseException("{$where}; the reply text is withheld.");
    }
}
