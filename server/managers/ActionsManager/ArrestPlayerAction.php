<?php

/**
 * Arrest player: one guard offers arrest in that guard's jurisdiction.
 *
 * Donor name ArrestPlayer at HerikaServer 2bdde717, data/core_action_seed.sql line 19. The seed
 * leaves the target blank and limits the command to a guard. Native CHIM 3764eea9 Commands.cpp
 * 2312-2345 reads that guard's crime faction. Papyrus.cpp 2585-2633 asks for a confirmation and
 * does nothing when the view is missing. AIAgentAIMind.psc 3311-3355 waits for the guard's speech
 * with a 12 second ceiling, then either sends the player to jail or marks the player an enemy and
 * starts combat with that guard. This server does not call the engine. The model supplies no
 * target, item, amount, faction or answer. The published faction is the original
 * GuardBountyObservation. A known total of zero is eligible. An unknown total is not.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\ReferenceResolver\PluginFormId;
use Chim\Managers\ReferenceResolver\RuntimeId;

final class ArrestPlayerAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'arrest_player';

    /** Donor function name. This server does not publish a second alias. */
    public const DONOR_NAME = 'ArrestPlayer';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'arrest_player';

    /** The dialogue.action object. It names the jurisdiction and nothing else. */
    public const RESULT_FIELD = 'arrest_player';

    /** Donor speech wait, in seconds. The native peer uses it. It is not a result field. */
    public const SPEECH_WAIT_SECONDS = 12;

    /**
     * First SendPlayerToJail argument.
     *
     * The engine is asked to remove stolen items. A receipt must not treat that request as proof.
     */
    public const REMOVE_STOLEN_ITEMS = true;

    /** Second SendPlayerToJail argument. The engine is asked to use the faction jail. */
    public const SEND_TO_JAIL = true;

    /** Largest known bounty total this boundary will still treat as a live jurisdiction. */
    public const INT32_MAX = 2147483647;

    /**
     * Shared action receipt codes used by the native arrest path.
     *
     * binding_mismatch: the stored message or the one-shot UI token is not this offer.
     * actors_unavailable: the guard or the player is missing on the game thread.
     * actor_not_eligible: the guard, load, connection or exact faction failed the check immediately before a change.
     * superseded: the chain or connection moved on before an answer.
     * cancelled: speech was explicitly interrupted, or the callback was cancelled or stale. Nothing is changed.
     * helper_unavailable: the confirmation view is missing or openArrest returned false. Nothing is changed.
     * not_observed: a call ran and the jail or combat read does not match it.
     * unobservable: jail entry or faction hostility could not be read.
     *
     * @var list<string>
     */
    public const SHARED_RECEIPT_REASONS = [...AddBountyAction::SHARED_RECEIPT_REASONS, 'cancelled'];

    /**
     * Reasons the shared names do not describe. The server stores any existing short receipt code.
     *
     * player_jailed: applied only after jail entry was witnessed. A queued SendPlayerToJail is not this reason.
     * jail_queued: the jail call was only queued. The outcome is unknown, and it is not repeated or compensated.
     * arrest_resisted: applied only when the faction is hostile to the player and this guard is in combat with the player.
     * combat_dispatched: hostility or combat was only dispatched. The outcome is unknown, and it is not repeated.
     * dismissed: the player dismissed the confirmation. Nothing is changed.
     *
     * @var list<string>
     */
    public const RECEIPT_REASONS = ['player_jailed', 'jail_queued', 'arrest_resisted', 'combat_dispatched', 'dismissed'];

    /** Shown while this line offered the action. No faction id and no gold figure. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Place the player under arrest in your jurisdiction.',
            'description' => 'Place the player under arrest in your jurisdiction. '
                . 'After you speak, the player is asked to submit or resist. '
                . 'You do not choose that answer. Name nobody. Leave the target blank. '
                . 'Use when you are arresting the player.',
        ],
    ];

    /**
     * Returns the action for the prompt.
     *
     * @return array<int, array<string, mixed>>
     */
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
     * Returns the jurisdiction copied from the original observation, or null when it cannot be used.
     *
     * A known total of zero is eligible. An unknown total is not. The runtime id is folded to its
     * exact native form. The plugin string is the observation's original text when it matches the
     * manifest plugin without regard to case. The amount is not published.
     *
     * @param array<string, mixed> $observation
     * @return array{faction_rid: string, faction_plugin: string}|null
     */
    public static function faction(array $observation, ?PluginFormId $decoded): ?array
    {
        $total = $observation['total'] ?? null;
        $rid = RuntimeId::tryParse($observation['faction_rid'] ?? null);
        $plugin = $observation['faction_plugin'] ?? null;
        if (!is_int($total) || $total < 0 || $total > self::INT32_MAX
            || $rid === null || $rid->value === '00000000' || $rid->isRuntime()
            || !is_string($plugin) || $plugin === '' || strlen($plugin) > 255
            || $decoded === null || $decoded->rid->value !== $rid->value
            || strcasecmp($decoded->plugin, $plugin) !== 0) {
            return null;
        }

        return ['faction_rid' => $rid->value, 'faction_plugin' => $plugin];
    }

    /**
     * Builds the dialogue.action object from a faction the observation already proved.
     *
     * The object has the faction runtime id and the original plugin text. It has no amount and no answer.
     *
     * @param array{faction_rid: string, faction_plugin: string} $faction
     * @return array{arrest_player: array{faction_rid: string, faction_plugin: string}}
     */
    public static function result(array $faction): array
    {
        return [self::RESULT_FIELD => [
            'faction_rid' => $faction['faction_rid'],
            'faction_plugin' => $faction['faction_plugin'],
        ]];
    }
}
