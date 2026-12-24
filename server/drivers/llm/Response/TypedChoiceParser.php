<?php

/**
 * Defines the strict JSON a model returns when it weighs a closed list of options.
 *
 * The reply is one flat object with one whole number from 0 to 100 per option, under the short keys
 * "o1", "o2", ... in the order the options were listed, plus "none" when none of them may be right.
 * A higher number means the model finds that option more likely.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Response;

use Chim\Drivers\Llm\Exception\ResponseParseException;
use Chim\Drivers\Llm\ResponseParser;
use InvalidArgumentException;
use JsonException;

final class TypedChoiceParser extends ResponseParser
{
    /** The key of "none of these options". */
    public const NONE = 'none';

    /** The most options one choice may list. */
    public const MAX_OPTIONS = 12;

    /** The most options a choice may list when its caller opts in to more than MAX_OPTIONS. */
    public const EXTENDED_MAX_OPTIONS = 32;

    public const MIN_WEIGHT = 0;
    public const MAX_WEIGHT = 100;

    /** The reply text received so far, kept to find keys that belong to no option. */
    private string $replyText = '';

    /**
     * Expects one weight per option, and one for "none" when $allowNone is set.
     *
     * $maxOptions stays MAX_OPTIONS unless the caller opts in to more, up to EXTENDED_MAX_OPTIONS.
     */
    public function __construct(private readonly int $optionCount, private readonly bool $allowNone = false, int $maxOptions = self::MAX_OPTIONS)
    {
        if ($maxOptions < self::MAX_OPTIONS || $maxOptions > self::EXTENDED_MAX_OPTIONS) {
            throw new InvalidArgumentException('A typed choice may allow ' . self::MAX_OPTIONS . ' to ' . self::EXTENDED_MAX_OPTIONS . ' options.');
        }
        if ($optionCount < 1 || $optionCount > $maxOptions) {
            throw new InvalidArgumentException('A typed choice needs 1 to ' . $maxOptions . ' options.');
        }
        parent::__construct();
    }

    /**
     * Gives a copy its own empty reply text, as the parent gives it its own decoding state.
     */
    public function __clone()
    {
        parent::__clone();
        $this->replyText = '';
    }

    /**
     * Returns the keys of the reply in order: "o1" for the first option, and "none" last when it is allowed.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = [];
        for ($number = 1; $number <= $this->optionCount; $number++) {
            $keys[] = 'o' . $number;
        }
        if ($this->allowNone) {
            $keys[] = self::NONE;
        }

        return $keys;
    }

    /**
     * Returns one required whole-number field per key.
     *
     * @return array<string, FieldDefinition>
     */
    public function getFieldDefinitions(): array
    {
        $range = self::MIN_WEIGHT . ' to ' . self::MAX_WEIGHT;
        $fields = [];
        foreach ($this->keys() as $key) {
            $fields[$key] = new FieldDefinition(
                'integer',
                true,
                $key === self::NONE
                    ? "How likely it is that none of the options is right, as a whole number from {$range}."
                    : "How likely option {$key} is the right one, as a whole number from {$range}."
            );
        }

        return $fields;
    }

    /**
     * Returns the schema name sent to providers.
     */
    public function getSchemaName(): string
    {
        return 'typed_choice';
    }

    /**
     * Returns the provider schema in strict mode: every weight is required and no other field is allowed.
     *
     * @return array<string, mixed>
     */
    public function getJsonSchema(): array
    {
        $schema = parent::getJsonSchema();
        $schema['strict'] = true;

        return $schema;
    }

    /**
     * Reads the next piece of the reply and keeps its text for the key check in finish().
     */
    public function feed(string $text): ParserUpdate
    {
        $this->replyText .= $text;

        return parent::feed($text);
    }

    /**
     * Confirms the reply is complete, then refuses unknown keys, weights out of range and all-zero weights.
     *
     * @return array<string, int> The weight of every key.
     * @throws ResponseParseException When the reply is not a usable set of weights.
     */
    public function finish(): array
    {
        $fields = parent::finish();
        // Keys first: the parent drops the ones it does not define, so only the full reply still shows them.
        $problem = $this->findUnknownKey($this->replyObject()) ?? $this->findProblem($fields);
        if ($problem !== null) {
            throw new ResponseParseException("The reply is invalid: {$problem}", [$problem]);
        }

        return $fields;
    }

    /**
     * Checks a decoded answer and returns a readable problem, or null when it is a usable set of weights.
     *
     * Every key must be there with a whole number in range, no other key may be, and one weight at
     * least must be above zero: all zeros say nothing about which option is more likely.
     *
     * @param array<int|string, mixed> $answer
     */
    public function findProblem(array $answer): ?string
    {
        $unknown = $this->findUnknownKey($answer);
        if ($unknown !== null) {
            return $unknown;
        }
        $total = 0;
        foreach ($this->keys() as $key) {
            $weight = $answer[$key] ?? null;
            if (!is_int($weight) || $weight < self::MIN_WEIGHT || $weight > self::MAX_WEIGHT) {
                return "Field \"{$key}\" must be a whole number from " . self::MIN_WEIGHT . ' to ' . self::MAX_WEIGHT . '.';
            }
            $total += $weight;
        }

        return $total === 0 ? 'Every weight is 0.' : null;
    }

    /**
     * Returns a readable problem naming the first key that belongs to no option, or null when there is none.
     *
     * @param array<int|string, mixed> $answer
     */
    private function findUnknownKey(array $answer): ?string
    {
        $unknown = array_diff(array_map(strval(...), array_keys($answer)), $this->keys());

        return $unknown === [] ? null : 'Unknown field "' . reset($unknown) . '".';
    }

    /**
     * Decodes the whole reply once more, with every key the model wrote, also those the parent ignored.
     *
     * The parent already checked that the text is one JSON object, at most wrapped in a code block.
     *
     * @return array<int|string, mixed>
     */
    private function replyObject(): array
    {
        $start = strpos($this->replyText, '{');
        $end = strrpos($this->replyText, '}');
        if ($start === false || $end === false) {
            return [];
        }
        try {
            $decoded = json_decode(substr($this->replyText, $start, $end - $start + 1), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
