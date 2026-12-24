<?php

/**
 * One built-in action as the prompt, the resolver and the catalog all read it.
 *
 * The prompt row is the array the action's own class already shows the model. The
 * declaration adds only who owns it and how a resolved choice is checked.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class ActionDeclaration
{
    /** Not named on a Director scene roster. */
    public const SCENE_NONE = '';

    public const SCENE_ARGUMENT_FREE = 'argument_free';

    public const SCENE_TYPED_TARGET = 'typed_target';

    public const SCENE_CONFIRMATION = 'confirmation';

    /**
     * One built-in row, plus the scene admission its owner allows.
     *
     * An empty scene admission is not a roster flag. argument_free, typed_target
     * and confirmation are the only scene modes, and each keeps that owner's flag.
     *
     * @param array<string, mixed> $promptRow The name, description and arguments the prompt already uses.
     * @param list<string> $scopes Where the action may be offered: "npc" on a dialogue turn, "director" for Director.
     * @param string $resolution How the second call's answer is checked.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $family,
        public readonly string $familyLabel,
        public readonly string $owner,
        public readonly string $file,
        public readonly array $promptRow,
        public readonly bool $direct,
        public readonly bool $serverOwned,
        public readonly string $resolution,
        public readonly bool $requiresSeat,
        public readonly array $scopes,
        public readonly bool $requiresSleep = false,
        public readonly string $sceneAdmission = self::SCENE_NONE,
        public readonly string $sceneCapability = '',
        public readonly int $sceneAdmissionOrder = 0,
    ) {
    }

    /**
     * Returns the reply fields whose values the server already checked for this action.
     *
     * @return list<string>
     */
    public function replyFields(): array
    {
        $fields = [];
        foreach (is_array($this->promptRow['fields'] ?? null) ? $this->promptRow['fields'] : [] as $field) {
            if (is_string($field) && $field !== '') {
                $fields[] = $field;
            }
        }
        if ($this->resolution === 'actor') {
            $fields[] = 'action_target';
        }
        if ($this->direct) {
            $fields[] = 'action_item';
        }

        return array_values(array_unique($fields));
    }

    /**
     * True when a supplied target, item or amount drops the action. The schema still offers those fields.
     */
    public function forbidsModelArguments(): bool
    {
        return $this->resolution === PerformSongAction::ACTION || $this->resolution === 'surroundings' || $this->resolution === 'inventory'
            || $this->resolution === 'conversation' || $this->resolution === 'weapon'
            || $this->resolution === 'approach' || $this->resolution === 'toast'
            || $this->resolution === 'bounty' || $this->resolution === 'inventory_open'
            || $this->resolution === 'gift_menu'             || $this->resolution === 'training_menu'
            || $this->resolution === 'arrest'
            || $this->resolution === 'soulgaze'
            || $this->resolution === CombatAction::RESOLUTION_PLAYER;
    }

    /**
     * True when a single-step reply filled a target, item, mode or amount this action does not take.
     *
     * An empty string and a zero amount leave the field unused. The spoken reply schema still has
     * those fields. A look around and an inventory read publish none of them.
     *
     * @param array<string, mixed> $reply
     */
    public function suppliedReplyArguments(array $reply): bool
    {
        if (!$this->forbidsModelArguments()) {
            return false;
        }
        foreach (['mode', 'action_target', 'action_item', 'target', 'item'] as $field) {
            if (!array_key_exists($field, $reply)) {
                continue;
            }
            $value = $reply[$field];
            if (is_string($value)) {
                if (!self::isBlankArgument($value)) {
                    return true;
                }
                continue;
            }
            if ($value !== null) {
                return true;
            }
        }
        if (!array_key_exists('amount', $reply)) {
            return false;
        }
        $amount = $reply['amount'];

        return $amount !== null && $amount !== '' && $amount !== 0 && $amount !== 0.0 && $amount !== '0';
    }

    /**
     * Tells whether a string argument is empty. Some models write "none", "null" or "n/a" in a
     * field the action does not use, often copying the "none" action name, so those count as empty.
     */
    public static function isBlankArgument(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['', 'none', 'null', 'n/a'], true);
    }

    /**
     * Clears this action on a single-step reply that supplied an argument it does not take.
     *
     * The spoken words stay. A reply that did not choose this action is left as it is, so a sale
     * or an order is not touched here.
     *
     * @param array<string, mixed> $reply
     * @param array<string, mixed> $model
     * @return array<string, mixed>
     */
    public function withoutUnsupportedSingleStepArguments(array $reply, array $model): array
    {
        if (!$this->forbidsModelArguments() || ($reply['action'] ?? null) !== $this->name || ($model['action'] ?? null) !== $this->name) {
            return $reply;
        }
        if ($this->suppliedReplyArguments($model) || $this->suppliedReplyArguments($reply)) {
            $reply['action'] = '';
        }

        return $reply;
    }
}
