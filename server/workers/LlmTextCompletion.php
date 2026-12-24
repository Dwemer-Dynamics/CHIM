<?php

/**
 * Answers worker prompts with a configured LLM connector, recording every request in the LLM request log.
 */
declare(strict_types=1);

namespace Chim\Workers;

use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;

final class LlmTextCompletion implements TextCompletion
{
    // Summaries are long answers from possibly slow models, unlike dialogue lines.
    private const READ_TIMEOUT_SECONDS = 120.0;
    private const TOTAL_TIMEOUT_SECONDS = 300.0;

    private ?LLMWrapper $wrapper = null;

    /**
     * Uses the connector with this ID; it is only loaded when the first prompt is sent.
     *
     * @param array<string, mixed> $options Extra provider parameters for every request, such as a larger "max_tokens" for a long answer.
     * @param float $readTimeout Seconds to wait for the answer to start; a caller that is waited on passes less.
     * @param float $totalTimeout Seconds the whole request may take.
     */
    public function __construct(
        private readonly int $connectorId,
        private readonly array $options = [],
        private readonly float $readTimeout = self::READ_TIMEOUT_SECONDS,
        private readonly float $totalTimeout = self::TOTAL_TIMEOUT_SECONDS
    ) {
    }

    /**
     * Sends one non-streamed request and returns the answer text.
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @param array<string, mixed> $meta
     */
    public function complete(array $messages, bool $json, array $meta): string
    {
        $this->wrapper ??= LLMWrapper::fromConnectorId($this->connectorId);
        $request = new LLMRequest(
            messages: $messages,
            stream: false,
            jsonMode: $json,
            readTimeout: $this->readTimeout,
            totalTimeout: $this->totalTimeout,
            options: $this->options,
            meta: $meta,
        );

        return $this->wrapper->fastRequest($request)->content;
    }
}
