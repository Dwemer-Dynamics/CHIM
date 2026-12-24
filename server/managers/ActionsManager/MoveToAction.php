<?php

/**
 * Move to: the answering NPC walks over to one other actor near it, then stops there.
 *
 * It fills the gap between come_closer (walk to the player) and follow_actor (keep following someone).
 * The game sends integer move_to: 1 beside dialogue_actions: 1 on the original direct line, with
 * move_to_targets: the loaded actors within 1024 units of the NPC, each exactly {rid, name, player,
 * distance}, the same shape follow_actor_targets uses. The player is never a target here: walking to
 * the player is come_closer. The list is frozen for that line and offered as a closed choice
 * (ActionChoices). The published dialogue.action carries result.move_to as exactly {target_rid}, and
 * is marked for an action receipt. The game walks the NPC with the shared ActorApproach slot that
 * inspect and give already use and reports arrived, or why it did not (see receiptReasons()).
 * Rechat, a stale line, a cancel and an ambient turn publish nothing.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\ReferenceResolver\RuntimeId;

final class MoveToAction
{
    /** The action name, the request flag and the dialogue.action field. */
    public const ACTION = 'move_to';

    /** Donor command name. */
    public const DONOR_NAME = 'MoveTo';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'move_to';

    /** The frozen nearby actors, held outside stored dialogue. */
    public const TARGETS = 'move_to_targets';

    /** The dialogue.action object. It names one frozen actor. */
    public const RESULT_FIELD = 'move_to';

    /** The resolver reply field for the chosen actor's label. */
    public const TARGET_FIELD = 'action_target';

    /** Nearby radius, in game units, measured from the NPC. The same as follow_actor. */
    public const CANDIDATE_RANGE = FollowActorAction::CANDIDATE_RANGE;

    /** Receipt reasons the game reports for this action. applied is arrived only. */
    public const RECEIPT_REASONS = [
        'arrived', 'out_of_reach', 'interrupted', 'actors_unavailable', 'target_unavailable', 'movement_held',
        'actor_not_eligible', 'binding_mismatch', 'superseded', 'replaced', 'helper_unavailable', 'not_game_thread',
    ];

    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Walk over to one other person who is here, then stop beside them.',
            'description' => 'Walk over to one other person in this place, within 1024 units, and stop beside them. '
                . 'Use it only when you are going to that person now. Name the person with the exact offered name. '
                . 'To come to the player use come_closer; to keep following someone use follow_actor.',
            'arguments' => [
                'target' => 'The exact name of one offered person. Never yourself or the player.',
            ],
            'fields' => [
                'target' => self::TARGET_FIELD,
            ],
        ],
    ];

    /** @return list<array<string, mixed>> */
    public static function actions(): array
    {
        return self::ACTIONS;
    }

    /**
     * Binds the original direct player line the same way a dialogue.action does.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Returns the other actors this line may walk to: follow_actor's checks on the same row shape, without the player.
     *
     * @param array<string, mixed> $input
     * @return list<array{rid: string, name: string}>
     */
    public static function candidates(array $input, string $ownerRid): array
    {
        $actors = FollowActorAction::candidates([FollowActorAction::TARGETS => $input[self::TARGETS] ?? null], $ownerRid);

        return array_values(array_filter(
            $actors,
            static fn (array $actor): bool => $actor['rid'] !== RuntimeId::PLAYER
        ));
    }

    /**
     * The row with the frozen names as its closed choice. Names shared by two actors are left out.
     *
     * @param array<string, mixed> $row
     * @param list<array{rid: string, name: string}> $actors
     * @return array<string, mixed>
     */
    public static function rowFor(array $row, array $actors): array
    {
        return ActionChoices::withChoices($row, self::labels($actors), 'people');
    }

    /**
     * The labels the choice offers: each uniquely named actor.
     *
     * @param list<array{rid: string, name: string}> $actors
     * @return list<string>
     */
    public static function labels(array $actors): array
    {
        return ActionChoices::unique(array_column($actors, 'name'));
    }

    /**
     * Resolves a reply against the frozen actors. Only one exact offered label selects; nothing else does.
     *
     * @param array<string, mixed> $reply
     * @param list<array{rid: string, name: string}> $actors
     * @return array{target_rid: string}|null
     */
    public static function selection(array $reply, array $actors): ?array
    {
        $label = ActionChoices::pick($reply[self::TARGET_FIELD] ?? null, self::labels($actors));
        if ($label === null) {
            return null;
        }
        foreach ($actors as $actor) {
            if ($actor['name'] === $label) {
                return ['target_rid' => $actor['rid']];
            }
        }

        return null;
    }

    /**
     * @param array{target_rid: string} $selection
     * @return array{move_to: array{target_rid: string}}
     */
    public static function result(array $selection): array
    {
        return [self::RESULT_FIELD => ['target_rid' => $selection['target_rid']]];
    }

    /**
     * The ActionDefinitions receipt shape: this action, with exactly one result field.
     *
     * @param array<string, mixed> $fields
     */
    public static function coversReceipt(array $fields, string $action): bool
    {
        return $action === self::ACTION && self::isResult($fields);
    }

    /**
     * True when the fields are exactly one move_to result naming one runtime ID, with nothing else beside it.
     *
     * @param array<string, mixed> $fields
     */
    public static function isResult(array $fields): bool
    {
        $move = $fields[self::RESULT_FIELD] ?? null;

        return count($fields) === 1 && is_array($move) && array_keys($move) === ['target_rid']
            && is_string($move['target_rid']) && RuntimeId::tryParse($move['target_rid']) !== null;
    }
}
