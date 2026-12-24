<?php

/**
 * Reads the JSON object the Interact planner model must return: a list of steps and one failure line.
 *
 * Each step's fields are checked by InteractPlanner against the effect
 * registry after this parser accepts the two top-level fields. Nothing in the
 * reply reaches the game before that check.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Response;

use Chim\Drivers\Llm\ResponseParser;

final class InteractPlanParser extends ResponseParser
{
    /**
     * Keeps the schema built for this request's eligible effects.
     *
     * @param array<string, mixed> $schema
     */
    public function __construct(private readonly array $schema)
    {
    }

    /**
     * Returns the two fields. An empty step list is a valid answer: the request cannot be done.
     *
     * @return array<string, FieldDefinition>
     */
    public function getFieldDefinitions(): array
    {
        return [
            'steps' => new FieldDefinition('array', true, 'The effects to apply, in order.', true),
            'failure_narration' => new FieldDefinition('string', true, 'One line said when nothing works.', true),
        ];
    }

    /**
     * Returns the schema name sent to providers that accept a JSON schema.
     */
    public function getSchemaName(): string
    {
        return 'interact_plan';
    }

    /**
     * Keeps unexpected fields so the planner check can drop them instead of the parser.
     */
    protected function keepUnknownFields(): bool
    {
        return true;
    }

    /**
     * Returns the request-specific schema. The generic field list stays the parse check.
     *
     * @return array<string, mixed>
     */
    public function getJsonSchema(): array
    {
        return $this->schema;
    }
}
