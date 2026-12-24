<?php

/**
 * Describes one request to an LLM: the conversation, output format, and limits.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm;

use Closure;
use InvalidArgumentException;

final class LLMRequest
{
    private const ALLOWED_ROLES = ['system', 'user', 'assistant'];

    /**
     * Creates a request and checks that every message has a known role and text content.
     *
     * The JSON schema is the provider "json_schema" object: a name, a strict flag,
     * and the schema itself. The cancel check is called while the response is
     * processed; returning true abandons the request and releases its connection.
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @param array<string, mixed>|null $jsonSchema
     * @param array<string, mixed> $options Extra provider parameters, such as "seed".
     * @param array<string, mixed> $meta Labels for the request log, such as "purpose", "request_id" or
     *                                   "replay_of". They are never sent to the provider.
     */
    public function __construct(
        public readonly array $messages,
        public readonly bool $stream = true,
        public readonly bool $jsonMode = false,
        public readonly ?array $jsonSchema = null,
        public readonly ?ResponseParser $responseParser = null,
        public readonly float $connectTimeout = 5.0,
        public readonly float $readTimeout = 30.0,
        public readonly float $totalTimeout = 60.0,
        public readonly int $maxResponseBytes = 1048576,
        public readonly float $processWaitSeconds = 0.05,
        public readonly ?Closure $cancelWhen = null,
        public readonly array $options = [],
        public readonly array $meta = [],
    ) {
        if ($messages === []) {
            throw new InvalidArgumentException('An LLM request needs at least one message.');
        }

        foreach ($messages as $index => $message) {
            if (
                !is_array($message)
                || !in_array($message['role'] ?? null, self::ALLOWED_ROLES, true)
                || !is_string($message['content'] ?? null)
            ) {
                throw new InvalidArgumentException(
                    "Message {$index} must have a role (system, user, or assistant) and text content."
                );
            }
        }

        if ($connectTimeout <= 0 || $readTimeout <= 0 || $totalTimeout <= 0 || $maxResponseBytes <= 0) {
            throw new InvalidArgumentException('Timeouts and the response size limit must be positive.');
        }
    }

    /**
     * Creates a streamed dialogue request whose JSON reply is checked by the given parser.
     *
     * @param array<int, array{role: string, content: string}> $messages
     */
    public static function forDialogue(array $messages, ResponseParser $responseParser): self
    {
        return new self(
            messages: $messages,
            stream: true,
            jsonMode: true,
            jsonSchema: $responseParser->getJsonSchema(),
            responseParser: $responseParser,
            // Lines are voiced while the reply is read, so this limit also covers that time.
            totalTimeout: 180.0,
        );
    }

    /**
     * Creates a simple, non-streamed request that returns plain text.
     *
     * @param array<int, array{role: string, content: string}> $messages
     */
    public static function forText(array $messages): self
    {
        return new self(messages: $messages, stream: false);
    }

    /**
     * Returns a copy of this request with streaming switched on or off.
     */
    public function withStreaming(bool $stream): self
    {
        return new self(
            messages: $this->messages,
            stream: $stream,
            jsonMode: $this->jsonMode,
            jsonSchema: $this->jsonSchema,
            responseParser: $this->responseParser,
            connectTimeout: $this->connectTimeout,
            readTimeout: $this->readTimeout,
            totalTimeout: $this->totalTimeout,
            maxResponseBytes: $this->maxResponseBytes,
            processWaitSeconds: $this->processWaitSeconds,
            cancelWhen: $this->cancelWhen,
            options: $this->options,
            meta: $this->meta,
        );
    }

    /**
     * Returns a copy of this request whose time limits are no longer than the given number of seconds.
     *
     * A request that shares one time budget with a later attempt uses this to fit
     * into what is left of it. Limits that are already shorter stay as they are.
     */
    public function withTimeLimit(float $seconds): self
    {
        return new self(
            messages: $this->messages,
            stream: $this->stream,
            jsonMode: $this->jsonMode,
            jsonSchema: $this->jsonSchema,
            responseParser: $this->responseParser,
            connectTimeout: min($this->connectTimeout, $seconds),
            readTimeout: min($this->readTimeout, $seconds),
            totalTimeout: min($this->totalTimeout, $seconds),
            maxResponseBytes: $this->maxResponseBytes,
            processWaitSeconds: $this->processWaitSeconds,
            cancelWhen: $this->cancelWhen,
            options: $this->options,
            meta: $this->meta,
        );
    }

    /**
     * Returns a copy of this request with the given log labels added to the existing ones.
     *
     * @param array<string, mixed> $meta
     */
    public function withMeta(array $meta): self
    {
        return new self(
            messages: $this->messages,
            stream: $this->stream,
            jsonMode: $this->jsonMode,
            jsonSchema: $this->jsonSchema,
            responseParser: $this->responseParser,
            connectTimeout: $this->connectTimeout,
            readTimeout: $this->readTimeout,
            totalTimeout: $this->totalTimeout,
            maxResponseBytes: $this->maxResponseBytes,
            processWaitSeconds: $this->processWaitSeconds,
            cancelWhen: $this->cancelWhen,
            options: $this->options,
            meta: array_replace($this->meta, $meta),
        );
    }
}
