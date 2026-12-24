<?php

/**
 * Tracks one opened LLM request between open(), process(), and close() calls.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm;

use Chim\Drivers\Llm\Http\HttpConnectionInterface;
use Chim\Drivers\Llm\Response\SseDecoder;

final class StreamHandle
{
    private StreamState $state = StreamState::Open;
    private bool $connectionClosed = false;
    private bool $providerFinished = false;
    /** @var array<string, mixed> */
    private array $requestBody = [];
    private string $content = '';
    private string $body = '';
    /** @var array<string, mixed> */
    private array $envelope = [];
    private ?LLMResponse $response = null;
    private readonly SseDecoder $sseDecoder;
    private readonly float $startedAt;
    private float $lastActivityAt;
    private ?float $firstTextAt = null;
    private ?float $waitLimit = null;

    /**
     * Creates the handle for a request whose connection has just been opened.
     *
     * The parser is this request's own copy, so its decoding state is never
     * shared with other requests.
     */
    public function __construct(
        private readonly LLMRequest $request,
        private readonly HttpConnectionInterface $connection,
        private readonly ?ResponseParser $parser,
    ) {
        $this->sseDecoder = new SseDecoder();
        $this->startedAt = microtime(true);
        $this->lastActivityAt = $this->startedAt;
    }

    /**
     * Keeps the body sent to the provider (the API key is in a header, never in the body).
     *
     * @param array<string, mixed> $body
     */
    public function setRequestBody(array $body): void
    {
        $this->requestBody = $body;
    }

    /**
     * Returns the body that was sent to the provider.
     *
     * @return array<string, mixed>
     */
    public function getRequestBody(): array
    {
        return $this->requestBody;
    }

    /**
     * Returns whether the request has finished, failed, or been cancelled.
     */
    public function isComplete(): bool
    {
        return $this->state !== StreamState::Open;
    }

    /**
     * Returns the current stage of the request.
     */
    public function getState(): StreamState
    {
        return $this->state;
    }

    /**
     * Returns the validated reply once the request has completed successfully.
     */
    public function getResponse(): ?LLMResponse
    {
        return $this->response;
    }

    /**
     * Returns the request this handle was opened for.
     */
    public function getRequest(): LLMRequest
    {
        return $this->request;
    }

    /**
     * Returns the network connection that delivers the reply.
     */
    public function getConnection(): HttpConnectionInterface
    {
        return $this->connection;
    }

    /**
     * Returns this request's response parser, or null for plain text requests.
     */
    public function getParser(): ?ResponseParser
    {
        return $this->parser;
    }

    /**
     * Returns the decoder that splits the streamed reply into server-sent events.
     */
    public function getSseDecoder(): SseDecoder
    {
        return $this->sseDecoder;
    }

    /**
     * Stores the completed reply and marks the request as successful.
     */
    public function complete(LLMResponse $response): void
    {
        $this->response = $response;
        $this->state = StreamState::Completed;
        $this->closeConnection();
    }

    /**
     * Marks the request as failed and releases its connection.
     */
    public function fail(): void
    {
        $this->state = StreamState::Failed;
        $this->closeConnection();
    }

    /**
     * Abandons a request that is still running and releases its connection.
     *
     * A request that already completed or failed keeps its state.
     */
    public function cancel(): void
    {
        if ($this->state === StreamState::Open) {
            $this->state = StreamState::Cancelled;
        }
        $this->closeConnection();
    }

    /**
     * Closes the network connection once, no matter how often it is requested.
     */
    public function closeConnection(): void
    {
        if (!$this->connectionClosed) {
            $this->connectionClosed = true;
            $this->connection->close();
        }
    }

    /**
     * Records that the provider has signalled the end of its reply.
     */
    public function markProviderFinished(): void
    {
        $this->providerFinished = true;
    }

    /**
     * Returns whether the provider has signalled the end of its reply.
     */
    public function isProviderFinished(): bool
    {
        return $this->providerFinished;
    }

    /**
     * Adds generated text to the full reply text.
     */
    public function appendContent(string $text): void
    {
        $this->content .= $text;
    }

    /**
     * Returns all generated text received so far.
     */
    public function getContent(): string
    {
        return $this->content;
    }

    /**
     * Keeps the raw reply bytes for non-streamed replies and error diagnostics.
     */
    public function appendBody(string $data): void
    {
        $this->body .= $data;
        $this->lastActivityAt = microtime(true);
    }

    /**
     * Returns all raw reply bytes received so far.
     */
    public function getBody(): string
    {
        return $this->body;
    }

    /**
     * Merges provider details, such as the model name or token usage, into the envelope.
     *
     * @param array<string, mixed> $details
     */
    public function mergeEnvelope(array $details): void
    {
        $this->envelope = array_replace($this->envelope, $details);
    }

    /**
     * Returns the provider details received so far.
     *
     * @return array<string, mixed>
     */
    public function getEnvelope(): array
    {
        return $this->envelope;
    }

    /**
     * Returns how many seconds have passed since the request was opened.
     */
    public function getSecondsSinceStart(): float
    {
        return microtime(true) - $this->startedAt;
    }

    /**
     * Notes the moment the provider's first generated text arrived; later calls change nothing.
     *
     * The driver calls this for text read from the provider only, so text the request
     * itself supplied, such as a prefilled start of the answer, is never counted.
     */
    public function recordReplyText(): void
    {
        $this->firstTextAt ??= microtime(true);
    }

    /**
     * Returns the seconds from opening the request to its first generated text, or null when none has arrived.
     */
    public function getSecondsToFirstText(): ?float
    {
        return $this->firstTextAt === null ? null : $this->firstTextAt - $this->startedAt;
    }

    /**
     * Returns how many seconds have passed since reply data last arrived.
     */
    public function getSecondsSinceActivity(): float
    {
        return microtime(true) - $this->lastActivityAt;
    }

    /**
     * Caps how long the next reads wait for reply data; null restores the request's own wait.
     *
     * A caller with work due soon (such as a line whose voice is about to be ready)
     * shortens the wait so it gets control back sooner, without polling in a busy loop.
     */
    public function limitWait(?float $seconds): void
    {
        $this->waitLimit = $seconds === null ? null : max(0.0, $seconds);
    }

    /**
     * Returns how long the next read may wait for reply data: the request's wait, or less while limitWait() caps it.
     */
    public function getWaitSeconds(): float
    {
        $wait = $this->request->processWaitSeconds;

        return $this->waitLimit === null ? $wait : min($wait, $this->waitLimit);
    }
}
