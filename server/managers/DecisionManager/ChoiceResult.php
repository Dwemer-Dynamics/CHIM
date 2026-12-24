<?php

/**
 * The answer of TypedChoice: every option with a probability, the chosen one, and where the choice came from.
 *
 * A result is never a hidden failure: "source" tells a choice the model made from the caller's
 * fallback, and "reason" says why the fallback was used.
 */
declare(strict_types=1);

namespace Chim\Managers\DecisionManager;

final class ChoiceResult
{
    /** The model's answer was usable and its top option reached the confidence floor. */
    public const SOURCE_MODEL = 'model';
    /** The caller's fallback option was used; "reason" says why. */
    public const SOURCE_FALLBACK = 'fallback';

    /** Why the fallback was used. */
    public const REASON_DISABLED = 'disabled';
    public const REASON_NO_CONNECTOR = 'no_connector';
    public const REASON_CALL_FAILED = 'call_failed';
    public const REASON_TIMEOUT = 'timeout';
    public const REASON_CANCELLED = 'cancelled';
    public const REASON_BUSY = 'model_busy';
    public const REASON_INVALID_ANSWER = 'invalid_answer';
    public const REASON_LOW_CONFIDENCE = 'low_confidence';
    /** The question had one option and "none" was not allowed, so no model was asked. */
    public const REASON_SINGLE_OPTION = 'single_option';

    /**
     * Creates the result of one choice.
     *
     * @param list<array{id: string, probability: float}> $options Every option, the most likely first; the probabilities sum to 1.
     * @param string $chosen The chosen option ID, or ChoiceQuestion::NONE.
     * @param string $source SOURCE_MODEL or SOURCE_FALLBACK.
     * @param string|null $reason One of the REASON_ values for a fallback; null for a model choice.
     * @param int $durationMs How long the choice took, in milliseconds.
     */
    public function __construct(
        public readonly array $options,
        public readonly string $chosen,
        public readonly string $source,
        public readonly ?string $reason,
        public readonly int $durationMs,
    ) {
    }

    /**
     * True when the model made the choice, false when the caller's fallback was used.
     */
    public function isFromModel(): bool
    {
        return $this->source === self::SOURCE_MODEL;
    }

    /**
     * Returns the probability of one option, or 0.0 for an ID the question did not have.
     */
    public function probabilityOf(string $id): float
    {
        foreach ($this->options as $option) {
            if ($option['id'] === $id) {
                return $option['probability'];
            }
        }

        return 0.0;
    }
}
