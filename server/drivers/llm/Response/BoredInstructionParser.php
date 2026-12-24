<?php

/**
 * Defines the strict JSON the Director model returns when it gives an idle NPC one instruction for a bored line.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Response;

use Chim\Drivers\Llm\ResponseParser;

final class BoredInstructionParser extends ResponseParser
{
    /** The only listener a bored line may have. */
    public const LISTENER = 'player';

    /**
     * Binds the answer to the one NPC the game chose, by its exact name.
     */
    public function __construct(private readonly string $speakerName)
    {
        parent::__construct();
    }

    /**
     * Returns the three fields; the speaker and listener may each take only their one allowed value.
     *
     * @return array<string, FieldDefinition>
     */
    public function getFieldDefinitions(): array
    {
        return [
            'character' => FieldDefinition::requiredString('The exact name of the one actor who speaks.', false, [$this->speakerName]),
            'listener' => FieldDefinition::requiredString('Who the actor speaks to: always the player.', false, [self::LISTENER]),
            'instruction' => FieldDefinition::requiredString('What the actor should say to the player, as one short instruction.'),
        ];
    }

    /**
     * Returns the schema name sent to providers.
     */
    public function getSchemaName(): string
    {
        return 'bored_instruction';
    }

    /**
     * Returns the provider schema in strict mode, since every field is required.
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
