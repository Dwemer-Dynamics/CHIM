<?php

/**
 * Filtered by dialogue.reply.checked: the NPC model's validated reply, before core acts on it.
 *
 * $reply holds every answer field (character, listener, emotion, message, action, ...) and is read-only: lines may
 * already be streaming to the game. A filter may change only the extra fields plugins asked for in
 * dialogue.response.schema ($fieldNames), for example to clamp a mood score. What it sets reaches the rest of the
 * turn and dialogue.reply.completed.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use InvalidArgumentException;

final class ReplyCheckedPayload
{
    /**
     * @param int|null $npcCharacterId The NPC that answered, when it is registered.
     * @param array<string, mixed> $reply The validated answer fields.
     * @param list<string> $fieldNames The extra answer fields plugins asked for; only these may change.
     */
    public function __construct(
        public readonly string $requestId,
        public readonly ?int $npcCharacterId,
        public readonly array $reply,
        public readonly array $fieldNames,
    ) {
    }

    /**
     * Returns one answer field, or null when the model left it out.
     */
    public function field(string $name): mixed
    {
        return $this->reply[$name] ?? null;
    }

    /**
     * Returns a copy with one plugin answer field set; null removes it.
     *
     * @param string|int|float|bool|null $value
     * @throws InvalidArgumentException When the field is not one plugins asked for.
     */
    public function withField(string $name, string|int|float|bool|null $value): self
    {
        if (!in_array($name, $this->fieldNames, true)) {
            throw new InvalidArgumentException("'{$name}' is not an extra answer field from dialogue.response.schema; core fields are read-only.");
        }
        $reply = $this->reply;
        if ($value === null) {
            unset($reply[$name]);
        } else {
            $reply[$name] = $value;
        }

        return new self($this->requestId, $this->npcCharacterId, $reply, $this->fieldNames);
    }
}
