<?php

/**
 * Forgive crime: one guard clears the player's violent and nonviolent bounty in that jurisdiction.
 *
 * Donor name ForgiveCrime at HerikaServer 015c076e, line 33 of data/core_action_seed.sql. The seed
 * leaves the target blank and limits the command to a guard. Native CHIM 3764eea9 Commands.cpp
 * 2347-2372 finds that guard's crime faction and calls AIAgentAIMind.ForgiveCrime (psc 3356), which
 * sets both crime gold pools to zero and no other crime. This server does not add a bounty, arrest,
 * or take a payment. The model supplies no target, item, amount or mode, and the prompt never shows
 * a faction id. The published faction is the original GuardBountyObservation: faction_rid is the
 * native runtime id folded to eight uppercase digits, and faction_plugin keeps the original wire
 * case. It is sent only when that observation is the same actor, chain and load, the bounty is a
 * known nonzero total, and the active manifest owns that faction.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\ReferenceResolver\PluginFormId;
use Chim\Managers\ReferenceResolver\RuntimeId;

final class ForgiveCrimeAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'forgive_crime';

    /** Donor function name. This server does not publish a second alias. */
    public const DONOR_NAME = 'ForgiveCrime';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'forgive_crime';

    /** The dialogue.action field. The object names the jurisdiction; it is not a model argument. */
    public const RESULT_FIELD = 'forgive_crime';

    /** Shown in the prompt's action list only while this line offered the action. No faction id. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Forgive the player\'s crimes and clear their bounty in your jurisdiction.',
            'description' => 'Forgive the player\'s crimes and clear both the violent and nonviolent bounty '
                . 'in your jurisdiction. Name nobody. Leave the target blank. '
                . 'Use when you forgive a bounty you already know.',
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
     * True when the fenced bounty still belongs to this direct line's actor, chain and load.
     *
     * A Rechat continuation, Director and any other request type, including a background comment, do not match.
     * The player's line that opens a Rechat (rechat_mode) matches.
     * The load is the line's session_id inside the admitted playthrough.
     *
     * @param array<string, mixed> $origin
     * @param array<string, mixed> $observation
     * @param array<string, mixed> $input
     */
    public static function sameTurn(array $origin, array $observation, array $input, string $playthroughId): bool
    {
        $owner = $origin['owner_rid'] ?? null;

        return is_string($owner) && $owner !== ''
            && ($observation['owner_rid'] ?? null) === $owner
            && ($input['type'] ?? null) === 'dialogue.request'
            && !isset($input['rechat_child_mode'])
            && ($origin['chain_id'] ?? null) === ($input['chain_id'] ?? null)
            && ($origin['session_id'] ?? null) === ($input['session_id'] ?? null)
            && ($origin['playthrough_id'] ?? null) === $playthroughId
            && ($input['playthrough_id'] ?? null) === $playthroughId;
    }

    /**
     * Returns the jurisdiction copied from the original observation, or null when it cannot be used.
     *
     * A known total of at least one gold is required. The runtime id is folded to its exact native
     * form. The plugin string is the observation's original wire text when it matches the manifest
     * plugin without regard to case. A missing, zero, unknown or unmatched faction publishes nothing.
     *
     * @param array<string, mixed> $observation
     * @return array{faction_rid: string, faction_plugin: string}|null
     */
    public static function faction(array $observation, ?PluginFormId $decoded): ?array
    {
        $total = $observation['total'] ?? null;
        $rid = RuntimeId::tryParse($observation['faction_rid'] ?? null);
        $plugin = $observation['faction_plugin'] ?? null;
        if (!is_int($total) || $total < 1 || $total > 2147483647
            || $rid === null || $rid->value === '00000000' || $rid->isRuntime()
            || !is_string($plugin) || $plugin === '' || strlen($plugin) > 255
            || $decoded === null || $decoded->rid->value !== $rid->value
            || strcasecmp($decoded->plugin, $plugin) !== 0) {
            return null;
        }

        return ['faction_rid' => $rid->value, 'faction_plugin' => $plugin];
    }

    /**
     * Builds the dialogue.action field from the faction the observation already proved.
     *
     * @param array{faction_rid: string, faction_plugin: string} $faction
     * @return array{forgive_crime: array{faction_rid: string, faction_plugin: string}}
     */
    public static function result(array $faction): array
    {
        return [self::RESULT_FIELD => [
            'faction_rid' => $faction['faction_rid'],
            'faction_plugin' => $faction['faction_plugin'],
        ]];
    }
}
