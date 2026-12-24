<?php

/**
 * Keeps an NPC's private thought field out of what is logged or stored about a dialogue reply.
 *
 * A dialogue reply may carry the reserved internal_thought field (see
 * PrivateThoughts::FIELD), also when the prompt never asked for it. The
 * dialogue endpoint's own request, its backup attempt and any replay of it all
 * carry the "dialogue" purpose, so their audit entries pass through here before
 * they reach the request log or the file logs.
 *
 * Nothing the provider wrote is searched for the field. The audit is built
 * only from what is known to be safe: the reply's validated built-in dialogue
 * fields (DialogueResponseParser without extras), re-encoded, so the private
 * field, plugin fields and any field the parser does not define are never
 * kept, whatever their values hold. A reply that did not complete and validate
 * keeps no text at all. Provider envelopes keep only known finish reasons and
 * the standard usage counters, and failures only the fixed messages the LLM
 * drivers write themselves; nothing else the provider wrote, such as its
 * model, ID or error codes, is kept.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Logging;

use Chim\Drivers\Llm\Exception\DriverException;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMResponse;
use Chim\Drivers\Llm\Response\DialogueResponseParser;
use JsonException;
use Throwable;

final class PrivateReplyAudit
{
    // The request purpose of the dialogue endpoint's reply; fallback attempts and replays keep it.
    public const PURPOSE = 'dialogue';

    // Finish reasons kept as reported; any other reported reason is stored as UNKNOWN_FINISH_REASON.
    private const FINISH_REASONS = ['stop', 'length', 'content_filter', 'tool_calls', 'function_call', 'error'];
    private const UNKNOWN_FINISH_REASON = 'unknown';

    // The standard usage counters, by container; '' is the top level. Each value must be a finite number.
    private const USAGE_COUNTERS = [
        '' => ['prompt_tokens', 'completion_tokens', 'total_tokens', 'cost'],
        'prompt_tokens_details' => ['cached_tokens', 'cache_write_tokens', 'audio_tokens'],
        'completion_tokens_details' => ['reasoning_tokens', 'audio_tokens', 'accepted_prediction_tokens', 'rejected_prediction_tokens'],
        'cost_details' => ['upstream_inference_cost', 'upstream_inference_prompt_cost', 'upstream_inference_completions_cost'],
    ];
    // Top-level usage flags, kept only as true or false.
    private const USAGE_FLAGS = ['is_byok'];

    /**
     * Tells whether a request's reply is a dialogue reply whose audit entries must leave out the private field.
     */
    public static function applies(LLMRequest $request): bool
    {
        return ($request->meta['purpose'] ?? null) === self::PURPOSE;
    }

    /**
     * Returns the reply text that may be stored or logged: the safe fields re-encoded as JSON, or null.
     *
     * Null when the reply did not complete and validate, such as a failed,
     * cut-off, malformed or cancelled reply.
     */
    public static function content(?LLMResponse $response): ?string
    {
        $data = self::data($response);
        if ($data === null) {
            return null;
        }
        try {
            return json_encode((object) $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * Returns the validated built-in dialogue fields of a completed reply, or null when there is none.
     *
     * @return array<string, string>|null
     */
    public static function data(?LLMResponse $response): ?array
    {
        if ($response?->data === null) {
            return null;
        }
        $fields = self::dialogueFields();
        $kept = [];
        // In the order the model wrote them, as the reply's own text has them.
        foreach ($response->data as $name => $value) {
            if (isset($fields[$name]) && is_string($value)) {
                $kept[$name] = $value;
            }
        }

        return $kept;
    }

    /**
     * Returns the provider details that are safe to keep: finish reasons and usage counters.
     *
     * Everything else, such as the model, ID, message, reasoning or the raw
     * provider body, is left out. A provider-specific native_finish_reason is
     * kept only when it is one of the known reasons.
     *
     * @param array<string, mixed> $envelope
     * @return array<string, mixed>
     */
    public static function envelope(array $envelope): array
    {
        $kept = array_filter([
            'finish_reason' => self::finishReason($envelope['finish_reason'] ?? null),
            'native_finish_reason' => in_array($envelope['native_finish_reason'] ?? null, self::FINISH_REASONS, true) ? $envelope['native_finish_reason'] : null,
            'usage' => self::usage(is_array($envelope['usage'] ?? null) ? $envelope['usage'] : null),
        ], static fn (mixed $value): bool => $value !== null);
        // A non-streamed body reports its finish reason in its first choice (LLMResponse::getFinishReason()).
        $choiceReason = self::finishReason(is_array($envelope['choices'][0] ?? null) ? ($envelope['choices'][0]['finish_reason'] ?? null) : null);
        if ($choiceReason !== null) {
            $kept['choices'] = [['index' => 0, 'finish_reason' => $choiceReason]];
        }

        return $kept;
    }

    /**
     * Returns the standard usage counters and flags a provider reported, or null when none are left.
     *
     * @param array<int|string, mixed>|null $usage
     * @return array<string, mixed>|null
     */
    public static function usage(?array $usage): ?array
    {
        if ($usage === null) {
            return null;
        }
        $kept = [];
        foreach (self::USAGE_COUNTERS as $container => $counters) {
            $values = $container === '' ? $usage : ($usage[$container] ?? null);
            if (!is_array($values)) {
                continue;
            }
            $numbers = [];
            foreach ($counters as $counter) {
                $value = $values[$counter] ?? null;
                if (is_int($value) || (is_float($value) && is_finite($value))) {
                    $numbers[$counter] = $value;
                }
            }
            if ($container === '') {
                $kept += $numbers;
            } elseif ($numbers !== []) {
                $kept[$container] = $numbers;
            }
        }
        foreach (self::USAGE_FLAGS as $flag) {
            if (is_bool($usage[$flag] ?? null)) {
                $kept[$flag] = $usage[$flag];
            }
        }

        return $kept === [] ? null : $kept;
    }

    /**
     * Returns a known finish reason as reported, UNKNOWN_FINISH_REASON for any other text, or null when there is none.
     */
    public static function finishReason(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        return in_array($value, self::FINISH_REASONS, true) ? $value : self::UNKNOWN_FINISH_REASON;
    }

    /**
     * Returns a failure's message that may be stored or logged.
     *
     * For a dialogue reply the LLM drivers write only fixed messages, without
     * provider or transport text (OpenAiJsonDriver), so those are kept. Any
     * other failure is named only by its class and where it was thrown, since
     * its message may quote the reply.
     */
    public static function errorMessage(?Throwable $error): ?string
    {
        if ($error === null || $error instanceof DriverException) {
            return $error?->getMessage();
        }

        return $error::class . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . ' (detail withheld)';
    }

    /**
     * Returns the names of the built-in dialogue fields as keys: those of a dialogue parser without plugin fields.
     *
     * @return array<string, true>
     */
    private static function dialogueFields(): array
    {
        static $names = null;

        return $names ??= array_fill_keys(array_keys((new DialogueResponseParser())->getFieldDefinitions()), true);
    }
}
