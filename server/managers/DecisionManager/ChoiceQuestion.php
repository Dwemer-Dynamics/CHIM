<?php

/**
 * One typed question for TypedChoice: pick one of a closed list of options.
 *
 * It names what the choice is for, tells the model what to decide, gives the data to decide on and
 * the options, and says which option is used when the model gives no usable answer. A question that
 * cannot be asked (no options, an unknown fallback, a limit out of range, a context that cannot be
 * sent as JSON) is a mistake in the calling code and is refused here, before any model call.
 */
declare(strict_types=1);

namespace Chim\Managers\DecisionManager;

use Chim\Drivers\Llm\Response\TypedChoiceParser;
use Closure;
use InvalidArgumentException;
use JsonException;

final class ChoiceQuestion
{
    /** The ID of "none of these options", in the result and as a fallback, when the question allows it. */
    public const NONE = TypedChoiceParser::NONE;

    public const MAX_OPTIONS = TypedChoiceParser::MAX_OPTIONS;

    /** The most options a question may list when it opts in with $maxOptions; ordinary questions keep MAX_OPTIONS. */
    public const EXTENDED_MAX_OPTIONS = TypedChoiceParser::EXTENDED_MAX_OPTIONS;

    /** The limits a question may set for itself. Null uses the service's built-in limit. */
    public const MIN_TIMEOUT_MS = 200;
    public const MAX_TIMEOUT_MS = 10000;

    private const MAX_INSTRUCTION_LENGTH = 2000;
    private const MAX_DESCRIPTION_LENGTH = 300;

    /** @var list<array{id: string, description: string}> The options in the order the caller gave them. */
    public readonly array $options;

    /** The context as the JSON text the model receives; an empty context is an empty object. */
    public readonly string $contextJson;

    /**
     * Creates the question and checks every part of it.
     *
     * @param string $purpose What the choice is for, in lowercase dotted words such as "speaker"; logged as "decision.<purpose>".
     * @param string $instruction What the model must decide, in one or two sentences.
     * @param array<string, mixed> $context The data to decide on; sent as JSON and treated as untrusted text. It must encode as JSON (no NAN, INF or nesting deeper than 512 levels).
     * @param list<array{id: string, description: string}> $options One to $maxOptions options: a unique ID and a one-line description.
     * @param string $fallback The option ID used when the model gives no usable answer; NONE when $allowNone is set and nothing should happen.
     * @param bool $allowNone Whether "none of these" is a possible answer.
     * @param int|null $timeoutMs Whole-call time limit for this question; null uses the service's built-in limit.
     * @param float|null $confidenceFloor Lowest top probability accepted for this question; null uses decisions.confidence_floor.
     * @param (Closure(): bool)|null $cancelWhen True abandons the call.
     * @param array<string, mixed> $meta Labels for the request log, such as "request_id".
     * @param int $maxOptions The most options this question may list: MAX_OPTIONS unless the caller opts in to more, up to EXTENDED_MAX_OPTIONS.
     * @param string|null $noneDescription What "none" means for this question, one line; null uses the generic text. Only with $allowNone.
     * @throws InvalidArgumentException When the question cannot be asked.
     */
    public function __construct(
        public readonly string $purpose,
        public readonly string $instruction,
        public readonly array $context,
        array $options,
        public readonly string $fallback,
        public readonly bool $allowNone = false,
        public readonly ?int $timeoutMs = null,
        public readonly ?float $confidenceFloor = null,
        public readonly ?Closure $cancelWhen = null,
        public readonly array $meta = [],
        public readonly int $maxOptions = self::MAX_OPTIONS,
        public readonly ?string $noneDescription = null,
    ) {
        if (preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)*$/', $purpose) !== 1) {
            throw new InvalidArgumentException('A choice needs a purpose in lowercase dotted words, such as "speaker".');
        }
        if (trim($instruction) === '' || mb_strlen($instruction) > self::MAX_INSTRUCTION_LENGTH) {
            throw new InvalidArgumentException('A choice needs an instruction of at most ' . self::MAX_INSTRUCTION_LENGTH . ' characters.');
        }
        if ($maxOptions < self::MAX_OPTIONS || $maxOptions > self::EXTENDED_MAX_OPTIONS) {
            throw new InvalidArgumentException('A choice may allow ' . self::MAX_OPTIONS . ' to ' . self::EXTENDED_MAX_OPTIONS . ' options.');
        }
        $this->contextJson = self::encodedContext($context);
        $this->options = self::checkedOptions($options, $maxOptions);
        if (!in_array($fallback, $this->ids(), true)) {
            throw new InvalidArgumentException("The fallback \"{$fallback}\" is not one of the options of the choice.");
        }
        if ($timeoutMs !== null && ($timeoutMs < self::MIN_TIMEOUT_MS || $timeoutMs > self::MAX_TIMEOUT_MS)) {
            throw new InvalidArgumentException('A choice time limit must be from ' . self::MIN_TIMEOUT_MS . ' to ' . self::MAX_TIMEOUT_MS . ' ms.');
        }
        if ($confidenceFloor !== null && ($confidenceFloor < 0.0 || $confidenceFloor > 1.0)) {
            throw new InvalidArgumentException('A choice confidence floor must be from 0 to 1.');
        }
        if ($noneDescription !== null && (!$allowNone || trim($noneDescription) === ''
            || mb_strlen($noneDescription) > self::MAX_DESCRIPTION_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $noneDescription) === 1)) {
            throw new InvalidArgumentException('A "none" description needs allowNone and one line of at most ' . self::MAX_DESCRIPTION_LENGTH . ' characters.');
        }
    }

    /**
     * Returns every ID an answer may have, in order: the options, then NONE when it is allowed.
     *
     * @return list<string>
     */
    public function ids(): array
    {
        $ids = array_column($this->options, 'id');
        if ($this->allowNone) {
            $ids[] = self::NONE;
        }

        return $ids;
    }

    /**
     * Turns the context into the JSON text sent to the model, so a context that cannot be sent fails here.
     *
     * Invalid UTF-8 is replaced rather than refused: game text may hold it and the model can still read the rest.
     *
     * @param array<string, mixed> $context
     */
    private static function encodedContext(array $context): string
    {
        try {
            return json_encode(
                $context === [] ? new \stdClass() : $context,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            );
        } catch (JsonException $error) {
            throw new InvalidArgumentException('The context of a choice cannot be sent as JSON: ' . $error->getMessage(), 0, $error);
        }
    }

    /**
     * Checks the option list and returns it with trimmed texts.
     *
     * @param array<mixed> $options
     * @return list<array{id: string, description: string}>
     */
    private static function checkedOptions(array $options, int $maxOptions): array
    {
        if ($options === [] || count($options) > $maxOptions) {
            throw new InvalidArgumentException('A choice needs 1 to ' . $maxOptions . ' options.');
        }
        $checked = [];
        foreach ($options as $option) {
            $id = is_array($option) && is_string($option['id'] ?? null) ? trim($option['id']) : '';
            $description = is_array($option) && is_string($option['description'] ?? null) ? trim($option['description']) : '';
            if ($id === '' || $description === '') {
                throw new InvalidArgumentException('Every option of a choice needs an "id" and a "description".');
            }
            // IDs are written into the log line, so a line break or other control character could forge one; invalid UTF-8 is refused too.
            if (preg_match('/\p{Cc}/u', $id) !== 0) {
                throw new InvalidArgumentException('An option ID of a choice must be valid text without control characters.');
            }
            // The reserved ID would make "none of these" and a real option look the same in the result.
            if ($id === self::NONE || isset($checked[$id])) {
                throw new InvalidArgumentException("The option ID \"{$id}\" is reserved or used twice.");
            }
            if (mb_strlen($description) > self::MAX_DESCRIPTION_LENGTH || str_contains($description, "\n")) {
                throw new InvalidArgumentException("The description of option \"{$id}\" must be one line of at most " . self::MAX_DESCRIPTION_LENGTH . ' characters.');
            }
            $checked[$id] = ['id' => $id, 'description' => $description];
        }

        return array_values($checked);
    }
}
