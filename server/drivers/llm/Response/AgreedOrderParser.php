<?php

/**
 * Defines the strict JSON a chat model returns when it decides whether an NPC agreed to a companion order in words only.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Response;

use Chim\Drivers\Llm\ResponseParser;

final class AgreedOrderParser extends ResponseParser
{
    /** The order the model writes when the player gave none or the NPC did not accept it. */
    public const NONE = 'none';

    /**
     * Accepts only the given order names, plus NONE.
     *
     * @param list<string> $orders
     */
    public function __construct(private readonly array $orders)
    {
        parent::__construct();
    }

    /**
     * Returns the fields in the order the model must write them: the quoted request comes before the choice.
     *
     * @return array<string, FieldDefinition>
     */
    public function getFieldDefinitions(): array
    {
        return [
            'request' => FieldDefinition::requiredString('The player\'s exact words that ask for the order, or an empty string.', true),
            'accepted' => new FieldDefinition('boolean', true, 'True only when the NPC agrees to that request.'),
            'order' => FieldDefinition::requiredString('The order the request names, or "none".', false, [...$this->orders, self::NONE]),
        ];
    }

    /**
     * Returns the schema name sent to providers.
     */
    public function getSchemaName(): string
    {
        return 'agreed_order';
    }

    /**
     * Returns the provider schema in strict mode.
     *
     * @return array<string, mixed>
     */
    public function getJsonSchema(): array
    {
        $schema = parent::getJsonSchema();
        $schema['strict'] = true;

        return $schema;
    }
}
