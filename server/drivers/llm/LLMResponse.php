<?php

/**
 * Holds a completed LLM reply: its text, the validated JSON fields, and provider details.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm;

final class LLMResponse
{
    /**
     * Creates a completed response.
     *
     * The data is null when the request had no response parser. Otherwise it holds
     * only the fields the parser defines and the model actually returned, so a
     * missing optional field is absent rather than an empty value.
     *
     * The envelope holds provider details without the generated text: for streamed
     * replies the id, model, finish reason, and usage; for non-streamed replies the
     * complete decoded provider body.
     *
     * @param array<string, mixed>|null $data
     * @param array<string, mixed> $envelope
     */
    public function __construct(
        public readonly string $content,
        public readonly ?array $data,
        public readonly array $envelope,
    ) {
    }

    /**
     * Returns whether the validated reply contains the given field.
     */
    public function hasField(string $name): bool
    {
        return $this->data !== null && array_key_exists($name, $this->data);
    }

    /**
     * Returns a validated field value, or null when the reply does not contain it.
     */
    public function getField(string $name): mixed
    {
        return $this->data[$name] ?? null;
    }

    /**
     * Returns why the provider stopped generating, such as "stop" or "length".
     */
    public function getFinishReason(): ?string
    {
        $finishReason = $this->envelope['finish_reason']
            ?? $this->envelope['choices'][0]['finish_reason']
            ?? null;

        return is_string($finishReason) ? $finishReason : null;
    }

    /**
     * Returns the token usage reported by the provider, if any.
     *
     * @return array<string, mixed>
     */
    public function getUsage(): array
    {
        $usage = $this->envelope['usage'] ?? [];

        return is_array($usage) ? $usage : [];
    }
}
