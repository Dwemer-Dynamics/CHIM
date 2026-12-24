<?php

/**
 * One named argument of an action the model fills in.
 *
 * target and item bind to the dialogue fields action_target and action_item, as strings or enums. Any other name is
 * a typed argument (integer, number, boolean, string or enum) the model writes in the reply field action_args; the
 * server checks its type, range, options and length before the action runs. A declaration the server cannot check is
 * kept so the action can say it is not offered.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use InvalidArgumentException;
use JsonException;

final class ActionArgument
{
    /** The longest value the server will pass to a handler, in bytes. */
    public const MAX_BYTES = 200;

    /** The longest instruction shown to the model, in bytes. */
    public const MAX_INSTRUCTION_BYTES = 300;

    /** Names the dialogue route binds to its own fields. */
    public const BINDABLE_NAMES = ['target', 'item'];

    /** The reply field the model writes the typed arguments in, as name=value pairs separated by ";". */
    public const REPLY_FIELD = 'action_args';

    /** Every type a typed argument may have. target and item take only string and enum. */
    public const TYPES = ['integer', 'number', 'boolean', 'string', 'enum'];

    /** At most this many typed arguments per action, besides target and item. */
    public const MAX_TYPED = 8;

    /** A typed argument's name. settings is the name argsJson gives the action's settings. */
    private const NAME_PATTERN = '/\A[a-z][a-z0-9_]{0,31}\z/';
    private const RESERVED_NAMES = ['settings'];

    /** The longest action_args text the server reads, in bytes. */
    private const MAX_REPLY_BYTES = 2000;

    /** The range of a Papyrus Int. */
    private const INT_LIMIT = 2147483647;

    /** The keys a typed argument's declaration array may have (fromArray, content.actions "params"). */
    private const ARRAY_KEYS = ['type', 'description', 'required', 'default', 'min', 'max', 'max_length', 'options'];

    /** @var list<string> */
    private array $options;

    /**
     * @param list<string> $options Closed values when $type is enum.
     * @param int|float|null $min Lowest value of an integer or number. Null for none.
     * @param int|float|null $max Highest value of an integer or number. Null for none.
     * @param int|null $maxLength Most characters of a typed string, 1 to MAX_BYTES. Null is MAX_BYTES.
     * @param bool|int|float|string|null $default Value of an optional typed argument the model leaves out. Null for none.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly bool $required,
        public readonly string $instruction,
        array $options = [],
        public readonly int|float|null $min = null,
        public readonly int|float|null $max = null,
        public readonly ?int $maxLength = null,
        public readonly bool|int|float|string|null $default = null,
    ) {
        $this->options = array_values($options);
    }

    /**
     * Returns a string argument. $maxLength and $default apply only to a typed name (not target or item).
     */
    public static function string(string $name, bool $required, string $instruction, ?int $maxLength = null, ?string $default = null): self
    {
        return new self($name, 'string', $required, $instruction, [], null, null, $maxLength, $default);
    }

    /**
     * Returns a string argument whose value must be one of $options.
     *
     * @param list<string> $options
     */
    public static function enum(string $name, bool $required, string $instruction, array $options, ?string $default = null): self
    {
        return new self($name, 'enum', $required, $instruction, $options, null, null, null, $default);
    }

    /**
     * Returns a whole-number argument, delivered as an integer.
     */
    public static function integer(string $name, bool $required, string $instruction, ?int $min = null, ?int $max = null, ?int $default = null): self
    {
        return new self($name, 'integer', $required, $instruction, [], $min, $max, null, $default);
    }

    /**
     * Returns a number argument, delivered as an integer or a float.
     */
    public static function number(
        string $name,
        bool $required,
        string $instruction,
        int|float|null $min = null,
        int|float|null $max = null,
        int|float|null $default = null,
    ): self {
        return new self($name, 'number', $required, $instruction, [], $min, $max, null, $default);
    }

    /**
     * Returns a true-or-false argument.
     */
    public static function boolean(string $name, bool $required, string $instruction, ?bool $default = null): self
    {
        return new self($name, 'boolean', $required, $instruction, [], null, null, null, $default);
    }

    /**
     * Builds a typed argument from its JSON declaration: {type, description, required?, default?, min?, max?,
     * max_length?, options?}, as in a content.actions "params" entry. rejection() then checks the values.
     *
     * @param array<string, mixed> $declaration
     * @throws InvalidArgumentException When a key is unknown or of the wrong JSON type.
     */
    public static function fromArray(string $name, array $declaration): self
    {
        $unknown = array_diff(array_keys($declaration), self::ARRAY_KEYS);
        if ($unknown !== []) {
            throw new InvalidArgumentException("Argument '{$name}' has unknown key " . implode(', ', $unknown) . '. The keys are: '
                . implode(', ', self::ARRAY_KEYS) . '.');
        }
        $number = static fn (mixed $value): bool => $value === null || is_int($value) || is_float($value);
        $options = $declaration['options'] ?? [];
        $default = $declaration['default'] ?? null;
        if (!is_string($declaration['type'] ?? null) || !is_string($declaration['description'] ?? null)
            || !is_bool($declaration['required'] ?? false) || !$number($declaration['min'] ?? null) || !$number($declaration['max'] ?? null)
            || !(($declaration['max_length'] ?? null) === null || is_int($declaration['max_length']))
            || !is_array($options) || !array_is_list($options) || !(is_scalar($default) || $default === null)) {
            throw new InvalidArgumentException("Argument '{$name}' needs type and description texts, required true or false, "
                . 'numbers for min and max, a whole number for max_length and a list of options.');
        }

        return new self(
            $name,
            $declaration['type'],
            $declaration['required'] ?? false,
            $declaration['description'],
            array_map(static fn (mixed $option): string => is_string($option) ? $option : '', $options),
            $declaration['min'] ?? null,
            $declaration['max'] ?? null,
            $declaration['max_length'] ?? null,
            $default,
        );
    }

    /**
     * Returns the declaration as fromArray() reads it, without the keys left unset.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'type' => $this->type,
            'description' => $this->instruction,
            'required' => $this->required,
            'default' => $this->default,
            'min' => $this->min,
            'max' => $this->max,
            'max_length' => $this->maxLength,
            'options' => $this->options === [] ? null : $this->options,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Returns the enum options, copied so a caller cannot change the declaration.
     *
     * @return list<string>
     */
    public function options(): array
    {
        return $this->options;
    }

    /**
     * True for target and item, which bind to the dialogue's own fields instead of action_args.
     */
    public function isBound(): bool
    {
        return in_array($this->name, self::BINDABLE_NAMES, true);
    }

    /**
     * Returns why this argument cannot be checked, or null when the server can bind it.
     */
    public function rejection(): ?string
    {
        if ($this->isBound()) {
            if ($this->type !== 'string' && $this->type !== 'enum') {
                return "Argument '{$this->name}' has type '{$this->type}'. target and item are a string or an enum.";
            }
        } elseif (preg_match(self::NAME_PATTERN, $this->name) !== 1 || in_array($this->name, self::RESERVED_NAMES, true)) {
            return "Argument '{$this->name}' is not offered. A name is 1 to 32 lowercase letters, digits or underscores, "
                . 'starting with a letter, and not settings.';
        } elseif (!in_array($this->type, self::TYPES, true)) {
            return "Argument '{$this->name}' has type '{$this->type}', which is not a type this server checks ("
                . implode(', ', self::TYPES) . ').';
        }
        $instruction = trim($this->instruction);
        if ($instruction === '' || strlen($instruction) > self::MAX_INSTRUCTION_BYTES) {
            return "Argument '{$this->name}' needs an instruction of at most " . self::MAX_INSTRUCTION_BYTES . ' bytes.';
        }
        if ($this->type === 'enum') {
            if ($this->options === [] || count($this->options) > 16 || count(array_unique($this->options)) !== count($this->options)) {
                return "Argument '{$this->name}' needs between 1 and 16 different enum options.";
            }
            foreach ($this->options as $option) {
                if (trim($option) === '' || trim($option) !== $option || strlen($option) > self::MAX_BYTES || str_contains($option, ';')) {
                    return "Argument '{$this->name}' has an enum option that is not a short one-line string without \";\".";
                }
            }
        } elseif ($this->options !== []) {
            return "Argument '{$this->name}': only an enum has options.";
        }
        if ($this->isBound()) {
            return $this->min !== null || $this->max !== null || $this->maxLength !== null || $this->default !== null
                ? "Argument '{$this->name}' takes no min, max, max_length or default." : null;
        }

        return $this->typedRejection();
    }

    /**
     * Checks the bounds and default of a typed argument; null when they fit its type.
     */
    private function typedRejection(): ?string
    {
        $ranged = $this->type === 'integer' || $this->type === 'number';
        if (!$ranged && ($this->min !== null || $this->max !== null)) {
            return "Argument '{$this->name}': only an integer or a number has min and max.";
        }
        if ($this->type === 'integer' && (is_float($this->min) || is_float($this->max))) {
            return "Argument '{$this->name}': an integer's min and max are whole numbers.";
        }
        foreach ([$this->min, $this->max] as $bound) {
            if ($bound !== null && (!is_finite((float) $bound) || abs((float) $bound) > self::INT_LIMIT)) {
                return "Argument '{$this->name}': min and max must lie within " . self::INT_LIMIT . '.';
            }
        }
        if ($this->min !== null && $this->max !== null && $this->min > $this->max) {
            return "Argument '{$this->name}': min is above max.";
        }
        if ($this->maxLength !== null && ($this->type !== 'string' || $this->maxLength < 1 || $this->maxLength > self::MAX_BYTES)) {
            return "Argument '{$this->name}': only a string has max_length, from 1 to " . self::MAX_BYTES . '.';
        }
        if ($this->default === null) {
            return null;
        }
        if ($this->required) {
            return "Argument '{$this->name}' is required, so it has no default.";
        }
        $problem = null;
        $value = $this->check($this->default, $problem);

        return $value === $this->default || ($this->type === 'number' && $value == $this->default)
            ? null : "Argument '{$this->name}' has a default that does not fit it: {$problem}";
    }

    /**
     * Returns the instruction the second call shows beside this argument's name.
     */
    public function resolverText(): string
    {
        $text = trim($this->instruction);
        if ($this->type !== 'enum') {
            return $text;
        }

        return $text . ' One of: ' . implode(', ', $this->options) . '.';
    }

    /**
     * Returns the line the model reads for a typed argument, such as "speed (whole number from 1 to 3, required): How fast."
     */
    public function promptText(): string
    {
        $kind = match ($this->type) {
            'integer' => $this->rangeText('whole number'),
            'number' => $this->rangeText('number'),
            'boolean' => 'true or false',
            'enum' => 'one of ' . implode(', ', $this->options),
            default => 'text of at most ' . ($this->maxLength ?? self::MAX_BYTES) . ' characters',
        };
        $default = is_bool($this->default) ? ($this->default ? 'true' : 'false') : (string) $this->default;
        $kind .= $this->required ? ', required' : ($this->default === null ? '' : ', default ' . $default);

        return $this->name . ' (' . $kind . '): ' . (preg_replace('/\s+/u', ' ', trim($this->instruction)) ?? '');
    }

    /**
     * Returns $raw as this typed argument's value, or null with $problem set when it does not fit.
     *
     * A whole number may come as text; true or false also as yes, no, 1 or 0; an enum option in any case.
     */
    public function check(mixed $raw, ?string &$problem = null): bool|int|float|string|null
    {
        $problem = null;
        // A loose model may write a number where text is asked for; true and false are never text.
        $text = is_string($raw) ? trim($raw) : (is_int($raw) || is_float($raw) ? (string) $raw : null);
        $value = null;
        switch ($this->type) {
            case 'integer':
                if (is_int($raw) || (is_float($raw) && is_finite($raw) && floor($raw) === $raw)) {
                    $value = (int) $raw;
                } elseif ($text !== null && preg_match('/\A[+-]?\d{1,10}\z/', $text) === 1) {
                    $value = (int) $text;
                }
                if ($value === null || abs($value) > self::INT_LIMIT || !$this->inRange($value)) {
                    $problem = "{$this->name} must be a {$this->rangeText('whole number')}.";

                    return null;
                }

                return $value;
            case 'number':
                if (is_int($raw) || is_float($raw)) {
                    $value = $raw;
                } elseif ($text !== null && is_numeric($text)) {
                    $value = $text + 0;
                }
                if ($value === null || !is_finite((float) $value) || abs((float) $value) > self::INT_LIMIT || !$this->inRange($value)) {
                    $problem = "{$this->name} must be a {$this->rangeText('number')}.";

                    return null;
                }

                return $value;
            case 'boolean':
                $value = match (true) {
                    is_bool($raw) => $raw,
                    $raw === 1, in_array(strtolower((string) $text), ['true', 'yes', '1'], true) => true,
                    $raw === 0, in_array(strtolower((string) $text), ['false', 'no', '0'], true) => false,
                    default => null,
                };
                if ($value === null) {
                    $problem = "{$this->name} must be true or false.";
                }

                return $value;
            case 'enum':
                foreach ($text === null ? [] : $this->options as $option) {
                    if ($option === $text || strcasecmp($option, $text) === 0) {
                        return $option;
                    }
                }
                $problem = "{$this->name} must be one of " . implode(', ', $this->options) . '.';

                return null;
            default:
                $length = $this->maxLength ?? self::MAX_BYTES;
                if ($text === null || $text === '' || mb_strlen($text, 'UTF-8') > $length || strlen($text) > self::MAX_BYTES
                    || preg_match('/\p{C}/u', $text) === 1) {
                    $problem = "{$this->name} must be one line of text of at most {$length} characters.";

                    return null;
                }

                return $text;
        }
    }

    /**
     * Reads the typed arguments the model wrote and checks them against $declared; null with $problem set refuses.
     *
     * $raw is the reply's action_args: "name=value; name=value", or a JSON object. A name nobody declared is ignored.
     * A missing optional argument takes its default, or is left out; a missing required one refuses the action.
     *
     * @param list<self> $declared The action's typed arguments (not target or item), already accepted by rejection().
     * @return array<string, bool|int|float|string>|null
     */
    public static function bindTyped(array $declared, mixed $raw, ?string &$problem = null): ?array
    {
        $problem = null;
        if ($declared === []) {
            return [];
        }
        $written = self::readReply($raw);
        if ($written === null) {
            $problem = self::REPLY_FIELD . ' is not name=value pairs separated by ";".';

            return null;
        }
        $values = [];
        foreach ($declared as $argument) {
            $value = $written[$argument->name] ?? null;
            if ($value === null || (is_string($value) && trim($value) === '')) {
                if ($argument->required) {
                    $problem = "{$argument->name} is required.";

                    return null;
                }
                if ($argument->default !== null) {
                    $values[$argument->name] = $argument->default;
                }
                continue;
            }
            $checked = $argument->check($value, $problem);
            if ($checked === null) {
                return null;
            }
            $values[$argument->name] = $checked;
        }

        return $values;
    }

    /**
     * Splits the reply's action_args into name => value, or returns null when it cannot be read.
     *
     * @return array<string, mixed>|null
     */
    private static function readReply(mixed $raw): ?array
    {
        // Words models write for "no arguments" read as none, so the declared defaults apply.
        if ($raw === null || (is_string($raw) && in_array(strtolower(trim($raw)), ['', 'none', 'n/a', 'na', '-', '[]', '{}', 'null'], true))) {
            return [];
        }
        if (is_string($raw) && str_starts_with(trim($raw), '{')) {
            try {
                $raw = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return null;
            }
        }
        if (is_array($raw)) {
            return array_is_list($raw) && $raw !== [] ? null : array_change_key_case($raw, CASE_LOWER);
        }
        if (!is_string($raw) || strlen($raw) > self::MAX_REPLY_BYTES) {
            return null;
        }
        $values = [];
        $last = null;
        foreach (explode(';', $raw) as $pair) {
            if (trim($pair) === '') {
                continue;
            }
            $parts = explode('=', $pair, 2);
            if (count($parts) !== 2 || trim($parts[0]) === '' || preg_match('/^[\p{L}_][\p{L}\p{N}_]*$/u', trim($parts[0])) !== 1) {
                // A part that is no name=value pair is the rest of the previous text value, which held a ";".
                if ($last === null) {
                    return null;
                }
                $values[$last] .= ';' . rtrim($pair);
                continue;
            }
            $last = strtolower(trim($parts[0]));
            $values[$last] = trim(trim($parts[1]), "\"'");
        }

        return $values;
    }

    /**
     * True when $value lies within min and max.
     */
    private function inRange(int|float $value): bool
    {
        return ($this->min === null || $value >= $this->min) && ($this->max === null || $value <= $this->max);
    }

    /**
     * Names a value of this argument's range, such as "whole number from 1 to 3".
     */
    private function rangeText(string $kind): string
    {
        return $kind . match (true) {
            $this->min !== null && $this->max !== null => " from {$this->min} to {$this->max}",
            $this->min !== null => " of at least {$this->min}",
            $this->max !== null => " of at most {$this->max}",
            default => '',
        };
    }
}
