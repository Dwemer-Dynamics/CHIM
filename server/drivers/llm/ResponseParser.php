<?php

/**
 * Defines and validates the JSON object a model must reply with, while the reply is still arriving.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm;

use Chim\Drivers\Llm\Exception\ResponseParseException;
use Chim\Drivers\Llm\Response\FieldDefinition;
use Chim\Drivers\Llm\Response\IncrementalJsonDecoder;
use Chim\Drivers\Llm\Response\ParserUpdate;

abstract class ResponseParser
{
    private IncrementalJsonDecoder $decoder;
    /** @var array<string, mixed> */
    private array $receivedFields = [];

    /**
     * Creates a parser ready to read a new reply.
     */
    public function __construct()
    {
        $this->decoder = new IncrementalJsonDecoder();
    }

    /**
     * Gives a copy its own empty decoding state, so every request reads its reply from scratch.
     */
    public function __clone()
    {
        $this->decoder = new IncrementalJsonDecoder();
        $this->receivedFields = [];
    }

    /**
     * Returns the expected reply fields, keyed by field name.
     *
     * @return array<string, FieldDefinition>
     */
    abstract public function getFieldDefinitions(): array;

    /**
     * Returns the schema name sent to providers that accept JSON schemas.
     */
    abstract public function getSchemaName(): string;

    /**
     * Returns the text fields whose content is reported piece by piece as it arrives.
     *
     * @return array<int, string>
     */
    public function getStreamedFields(): array
    {
        return [];
    }

    /**
     * Returns the provider "json_schema" object that describes the expected reply.
     *
     * @return array<string, mixed>
     */
    public function getJsonSchema(): array
    {
        $properties = [];
        $required = [];
        foreach ($this->getFieldDefinitions() as $name => $definition) {
            $properties[$name] = $definition->toJsonSchema();
            if ($definition->required) {
                $required[] = $name;
            }
        }

        return [
            'name' => $this->getSchemaName(),
            // Strict mode would force every field to be present, hiding which ones are optional.
            'strict' => false,
            'schema' => [
                'type' => 'object',
                'properties' => $properties,
                'required' => $required,
                'additionalProperties' => false,
            ],
        ];
    }

    /** Allows an optional field to recover without discarding the whole reply. */
    protected function normalizeField(string $name, mixed $value): mixed
    {
        return $value;
    }

    /** Check the original entry count when a field must contain exactly one item. */
    protected function hasMultipleEntries(string $field): bool
    {
        return $this->decoder->hasMultipleEntries($field);
    }

    /** Lets a parser validate extra fields once it knows which action was selected. */
    protected function keepUnknownFields(): bool
    {
        return false;
    }

    /**
     * Reads the next piece of model output and returns what became available.
     *
     * Each completed field is checked against its definition straight away.
     * Undeclared fields are never reported in updates. A parser can retain them for final validation.
     *
     * @throws ResponseParseException When the JSON is malformed or a field has an invalid value.
     */
    public function feed(string $text): ParserUpdate
    {
        $this->decoder->feed($text);
        $definitions = $this->getFieldDefinitions();

        $fields = [];
        foreach ($this->decoder->takeCompletedFields() as $name => $value) {
            if (!isset($definitions[$name])) {
                if ($this->keepUnknownFields()) {
                    $this->receivedFields[$name] = $value;
                }
                continue;
            }

            $value = $this->normalizeField($name, $value);
            $problem = $definitions[$name]->findProblem($name, $value);
            if ($problem !== null) {
                throw new ResponseParseException("The reply is invalid: {$problem}", [$problem]);
            }
            $this->receivedFields[$name] = $value;
            $fields[$name] = $value;
        }

        $fragments = array_intersect_key(
            $this->decoder->takeStringFragments(),
            array_flip($this->getStreamedFields())
        );

        return new ParserUpdate($fields, $fragments);
    }

    /**
     * Confirms that the reply is complete and contains every required field.
     *
     * @return array<string, mixed> The validated fields the model returned.
     * @throws ResponseParseException When the reply is truncated or required fields are missing.
     */
    public function finish(): array
    {
        $this->decoder->finish();

        $problems = [];
        foreach ($this->getFieldDefinitions() as $name => $definition) {
            if ($definition->required && !array_key_exists($name, $this->receivedFields)) {
                $problems[] = "Required field \"{$name}\" is missing.";
            }
        }

        if ($problems !== []) {
            throw new ResponseParseException('The reply is invalid: ' . implode(' ', $problems), $problems);
        }

        return $this->receivedFields;
    }
}
