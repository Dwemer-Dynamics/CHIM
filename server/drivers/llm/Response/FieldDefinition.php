<?php

/**
 * Describes one field of an expected JSON reply: its type, whether it is required, and its meaning.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Response;

use InvalidArgumentException;

final class FieldDefinition
{
    // JSON schema type names and the PHP types json_decode() produces for them.
    private const PHP_TYPES = [
        'string' => ['string'],
        'integer' => ['int'],
        'number' => ['int', 'float'],
        'boolean' => ['bool'],
        'array' => ['array'],
        'object' => ['array'],
    ];

    /**
     * Creates a field definition using a JSON schema type name.
     *
     * An unknown type is rejected here: it would otherwise be sent to the provider,
     * which fails the request with an unclear error.
     */
    public function __construct(
        public readonly string $type,
        public readonly bool $required,
        public readonly string $description,
        public readonly bool $allowEmpty = true,
        /** @var array<int, string>|null */
        public readonly ?array $allowedValues = null,
    ) {
        if (!isset(self::PHP_TYPES[$type])) {
            throw new InvalidArgumentException(
                "Unknown field type \"{$type}\"; use one of: " . implode(', ', array_keys(self::PHP_TYPES)) . '.'
            );
        }

        if ($allowedValues !== null && $type !== 'string') {
            throw new InvalidArgumentException('Allowed values are currently supported only for string fields.');
        }

        if ($allowedValues !== null && array_filter($allowedValues, static fn (mixed $value): bool => !is_string($value)) !== []) {
            throw new InvalidArgumentException('Allowed values must contain only strings.');
        }
    }

    /**
     * Creates a text field the reply must contain.
     *
     * @param array<int, string>|null $allowedValues
     */
    public static function requiredString(
        string $description,
        bool $allowEmpty = false,
        ?array $allowedValues = null
    ): self
    {
        return new self('string', true, $description, $allowEmpty, $allowedValues);
    }

    /**
     * Creates a text field the reply may leave out. An empty string means "none".
     */
    /**
     * Creates an optional text field with an optional allow-list.
     *
     * @param array<int, string>|null $allowedValues
     */
    public static function optionalString(string $description, ?array $allowedValues = null): self
    {
        return new self('string', false, $description, true, $allowedValues);
    }

    /**
     * Checks a received value and returns a readable problem, or null when the value is valid.
     */
    public function findProblem(string $name, mixed $value): ?string
    {
        $phpType = get_debug_type($value);
        if (!in_array($phpType, self::PHP_TYPES[$this->type] ?? [], true)) {
            return "Field \"{$name}\" must be a {$this->type}, but the reply contains a {$phpType}.";
        }

        // JSON arrays decode to lists and objects to keyed arrays; tell them apart.
        if ($this->type === 'array' && !array_is_list($value)) {
            return "Field \"{$name}\" must be an array, but the reply contains an object.";
        }

        if (!$this->allowEmpty && ($value === '' || $value === [])) {
            return "Field \"{$name}\" must not be empty.";
        }

        if ($this->allowedValues !== null && $value !== '' && !in_array($value, $this->allowedValues, true)) {
            return "Field \"{$name}\" must be one of: " . implode(', ', $this->allowedValues) . '.';
        }

        return null;
    }

    /**
     * Returns the JSON schema description of this field.
     *
     * @return array<string, string>
     */
    public function toJsonSchema(): array
    {
        $schema = ['type' => $this->type, 'description' => $this->description];
        if ($this->allowedValues !== null) {
            $schema['enum'] = $this->allowEmpty
                ? array_values(array_unique([...$this->allowedValues, '']))
                : $this->allowedValues;
        }

        return $schema;
    }
}
