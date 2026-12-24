<?php

/**
 * Describes what one processing step of an open LLM request produced.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm;

final class StreamResult
{
    /**
     * Creates the result of a processing step.
     *
     * Fields are top-level reply values that became complete and passed validation
     * during this step. Fragments are newly received pieces of streamed text fields,
     * such as "message"; joined together they equal the final field value.
     *
     * @param array<string, mixed> $fields
     * @param array<string, string> $fragments
     * @param array<string, mixed> $envelope Provider details received so far.
     */
    public function __construct(
        public readonly StreamState $state,
        public readonly int $httpStatus,
        public readonly string $rawData,
        public readonly string $text,
        public readonly array $fields,
        public readonly array $fragments,
        public readonly array $envelope,
        public readonly ?LLMResponse $response,
    ) {
    }

    /**
     * Returns whether no more processing is needed for this request.
     */
    public function isComplete(): bool
    {
        return $this->state !== StreamState::Open;
    }

    /**
     * Returns whether the request was abandoned before the reply finished.
     */
    public function isCancelled(): bool
    {
        return $this->state === StreamState::Cancelled;
    }

    /**
     * Returns whether this step produced anything the caller may want to act on.
     */
    public function hasUpdates(): bool
    {
        return $this->text !== '' || $this->fields !== [] || $this->fragments !== [] || $this->isComplete();
    }

    /**
     * Returns the newly received text for a streamed field, or an empty string.
     */
    public function getFragment(string $name): string
    {
        return $this->fragments[$name] ?? '';
    }
}
