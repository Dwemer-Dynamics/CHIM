<?php

/**
 * Filtered by plugin.action.completed: the game's result of one of this plugin's actions that ran in game.
 *
 * It runs only for the plugin that owns the action, inside the game's
 * result request. followUp() makes the acting NPC say one line about the
 * result, written from the instruction, as a plugin turn. chim ignores
 * it unless the status is succeeded or failed, so a cancelled action stays silent.
 *
 * An action may report more than one result, for example a
 * success at once and a failure later, or a real result after "expired".
 * Each result runs the hook again; firstResult is false for every later one.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use InvalidArgumentException;

final class ActionCompletedPayload
{
    public const STATUSES = ['succeeded', 'failed', 'skipped', 'unknown', 'expired'];
    public const MAX_INSTRUCTION = 4000;
    public const MAX_WORDS = 60;

    /**
     * @param string $requestId The id runAction() returned, or the one chim gave an action chosen in dialogue.
     * @param string $action The wire name, for example GrantBlessing.
     * @param int|null $actorCharacterId The NPC that acted, when it is registered.
     * @param string $status One of STATUSES.
     * @param string $detail What the script answered, at most 200 bytes.
     * @param string|null $followUpInstruction Set by followUp().
     * @param bool $firstResult False for a later result of the same request.
     */
    public function __construct(
        public readonly string $pluginId,
        public readonly string $requestId,
        public readonly string $action,
        public readonly ?int $actorCharacterId,
        public readonly string $status,
        public readonly string $detail = '',
        public readonly ?string $followUpInstruction = null,
        public readonly int $followUpMaxWords = 40,
        public readonly bool $firstResult = true,
    ) {
    }

    /**
     * Returns a copy that makes the acting NPC say one line about the result.
     *
     * @throws InvalidArgumentException When the instruction or the word limit is not allowed, or no NPC acted.
     */
    public function followUp(string $instruction, int $maxWords = 40): self
    {
        $instruction = trim($instruction);
        if ($this->actorCharacterId === null) {
            throw new InvalidArgumentException('A follow-up needs an acting NPC.');
        }
        if ($instruction === '' || !mb_check_encoding($instruction, 'UTF-8') || mb_strlen($instruction) > self::MAX_INSTRUCTION) {
            throw new InvalidArgumentException('The instruction is required, valid UTF-8 and at most ' . self::MAX_INSTRUCTION . ' characters.');
        }
        if ($maxWords < 1 || $maxWords > self::MAX_WORDS) {
            throw new InvalidArgumentException('maxWords must be from 1 to ' . self::MAX_WORDS . '.');
        }

        return new self(
            $this->pluginId, $this->requestId, $this->action, $this->actorCharacterId, $this->status, $this->detail,
            $instruction, $maxWords, $this->firstResult
        );
    }
}
