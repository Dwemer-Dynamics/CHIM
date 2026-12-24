<?php

/**
 * Reads the JSON object a Director scene model must return: a list of lines and a list of actions.
 *
 * Nested speaker ids and action ids are checked by DirectorSceneScript after
 * this parser accepts the two lists. Nothing in the reply is published first.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Response;

use Chim\Drivers\Llm\ResponseParser;

final class DirectorSceneParser extends ResponseParser
{
    /**
     * Keeps the schema built for this cast.
     *
     * @param array<string, mixed> $schema
     */
    public function __construct(private readonly array $schema)
    {
    }

    /**
     * Returns the two lists. Lines cannot be empty. Actions can.
     *
     * @return array<string, FieldDefinition>
     */
    public function getFieldDefinitions(): array
    {
        return [
            'lines' => new FieldDefinition('array', true, 'Spoken lines in order.', false),
            'actions' => new FieldDefinition('array', true, 'Actions bound to those lines.', true),
        ];
    }

    /**
     * Returns the schema name sent to providers that accept a JSON schema.
     */
    public function getSchemaName(): string
    {
        return 'director_scene_plan';
    }

    /**
     * Keeps unexpected fields so the scene check can reject them instead of dropping them.
     */
    protected function keepUnknownFields(): bool
    {
        return true;
    }

    /**
     * Returns the cast-specific schema. The generic field list stays the parse check.
     *
     * @return array<string, mixed>
     */
    public function getJsonSchema(): array
    {
        return $this->schema;
    }
}
