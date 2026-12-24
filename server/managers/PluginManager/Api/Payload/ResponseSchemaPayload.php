<?php

/**
 * Filtered by dialogue.response.schema: extra fields the NPC model is asked to include in its JSON answer.
 *
 * Each extra field is an optional text with a short instruction for the
 * model. Its value arrives in the reply data of dialogue.reply.completed.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use InvalidArgumentException;

final class ResponseSchemaPayload
{
    // Fields of the core answer format, which plugins cannot redefine.
    public const CORE_FIELDS = [
        'character', 'listener', 'emotion', 'emotion_intensity', 'message', 'gesture',
        'action', 'mode', 'action_target', 'action_item', 'action_args', 'lang',
    ];

    private const NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';
    private const MAX_DESCRIPTION_LENGTH = 300;

    /**
     * @param array<string, string> $fields Extra field name => instruction for the model.
     */
    public function __construct(public readonly array $fields = [])
    {
    }

    /**
     * Returns a copy with one more optional field.
     *
     * @throws InvalidArgumentException When the name is taken or invalid, or the instruction is empty or too long.
     */
    public function withField(string $name, string $instruction): self
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1 || in_array($name, self::CORE_FIELDS, true)) {
            throw new InvalidArgumentException("'{$name}' cannot be an extra answer field.");
        }
        $instruction = trim($instruction);
        if ($instruction === '' || strlen($instruction) > self::MAX_DESCRIPTION_LENGTH) {
            throw new InvalidArgumentException('An extra field needs an instruction of at most ' . self::MAX_DESCRIPTION_LENGTH . ' characters.');
        }
        $fields = $this->fields;
        $fields[$name] = $instruction;

        return new self($fields);
    }
}
