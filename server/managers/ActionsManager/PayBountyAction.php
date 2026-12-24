<?php

/**
 * Pay bounty: one guard takes the player's current debt in that jurisdiction.
 *
 * Donor name PayBounty at HerikaServer 2bdde717, data/core_action_seed.sql line 48. The seed
 * leaves the target blank, limits the command to a guard, and says stolen items are confiscated.
 * Native CHIM 3764eea9 Commands.cpp 2283-2311 reads that guard's crime faction and calls
 * AIAgentAIMind.PayBounty (AIAgentAIMind.psc 3268-3310). The Papyrus checks a positive bounty and
 * enough Gold001, waits for the guard's speech with a 12 second ceiling, then calls
 * PlayerPayCrimeGold(true, false): confiscation on, jail off. This server does not call the
 * engine, add a bounty, arrest the player, or open a sale. The model supplies no target, item,
 * amount or mode. The published faction and amount come from the original GuardBountyObservation.
 * The amount is that known positive total. The seed's follow-up line is a separate outcome.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\PromptManager\PromptWording;
use Chim\Managers\ReferenceResolver\PluginFormId;

final class PayBountyAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'pay_bounty';

    /** Donor function name. This server does not publish a second alias. */
    public const DONOR_NAME = 'PayBounty';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'pay_bounty';

    /** The dialogue.action object. It names the jurisdiction and the gold quote. */
    public const RESULT_FIELD = 'pay_bounty';

    /**
     * The one terminal confirmation after a first accepted bounty_paid receipt.
     * The engine may have been asked to take stolen items. This line does not say that it did.
     * The comment offers no further action and no Rechat.
     */
    public const FOLLOW_UP = 'Reply with one short confirmation that the bounty here is paid.';

    // The fixed rules after the editable FOLLOW_UP wording.
    private const FOLLOW_UP_RULES = 'Do not offer another action. Do not say that any item was taken.';

    /** Returns the editable confirmation wording followed by the fixed rules. */
    public static function followUp(): string
    {
        return PromptWording::owned('bounty_paid_reply') . ' ' . self::FOLLOW_UP_RULES;
    }

    /** Donor speech wait, in seconds. The native peer uses it. It is not a result field. */
    public const SPEECH_WAIT_SECONDS = 12;

    /** First PlayerPayCrimeGold argument. The engine is asked to confiscate stolen items. */
    public const CONFISCATE_STOLEN_ITEMS = true;

    /** Second PlayerPayCrimeGold argument. The player is not sent to jail. */
    public const SEND_TO_JAIL = false;

    /** Largest quote this boundary will publish. Crime gold is a signed 32-bit total. */
    public const INT32_MAX = 2147483647;

    /**
     * Shared action receipt codes used by the native payment path.
     *
     * binding_mismatch: the stored message is not this quote.
     * actors_unavailable: the guard or the player is missing on the game thread.
     * actor_not_eligible: the current jurisdiction, debt, or Gold001 balance cannot support the quote.
     * superseded: the chain or connection moved on before payment.
     * cancelled: the player interrupted speech after the offer.
     * helper_unavailable: the game could not queue the payment on its game thread.
     * not_observed: the call ran and the pools or the gold change do not match the quote.
     * unobservable: Gold001 or the debt pools could not be read.
     *
     * @var list<string>
     */
    public const SHARED_RECEIPT_REASONS = [...AddBountyAction::SHARED_RECEIPT_REASONS, 'cancelled'];

    /**
     * Reasons the shared names do not describe. The server stores any existing short receipt code.
     *
     * bounty_paid: both debt pools read zero and the player's gold fell by the bound quote.
     *
     * @var list<string>
     */
    public const RECEIPT_REASONS = ['bounty_paid'];

    /** Shown while this line offered the action. No faction id and no gold figure. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Let the player pay off their bounty in your jurisdiction.',
            'description' => 'The player pays the bounty you already know in your jurisdiction. '
                . 'Stolen items may be taken. The player is not jailed. '
                . 'Name nobody. Leave the target blank. '
                . 'Use when the player is paying a bounty you already know.',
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
     * Returns the quote copied from the original observation, or null when it cannot be paid.
     *
     * The jurisdiction is the same positive known bounty ForgiveCrimeAction accepts. The amount
     * is that total. An unknown, zero, or unmatched faction publishes nothing. The server does
     * not read the player's Gold001; the native peer checks that on the game thread.
     *
     * @param array<string, mixed> $observation
     * @return array{faction_rid: string, faction_plugin: string, amount: int}|null
     */
    public static function published(array $observation, ?PluginFormId $decoded): ?array
    {
        $faction = ForgiveCrimeAction::faction($observation, $decoded);
        $amount = $observation['total'] ?? null;
        if ($faction === null || !is_int($amount)) {
            return null;
        }
        $result = self::result($faction, $amount);

        return $result === null ? null : $result[self::RESULT_FIELD];
    }

    /**
     * Builds the dialogue.action object from a faction the observation already proved.
     *
     * The amount is the bound quote. It is at least one gold and at most a signed 32-bit total.
     *
     * @param array{faction_rid: string, faction_plugin: string} $faction
     * @return array{pay_bounty: array{faction_rid: string, faction_plugin: string, amount: int}}|null
     */
    public static function result(array $faction, int $amount): ?array
    {
        if ($amount < 1 || $amount > self::INT32_MAX) {
            return null;
        }

        return [self::RESULT_FIELD => [
            'faction_rid' => $faction['faction_rid'],
            'faction_plugin' => $faction['faction_plugin'],
            'amount' => $amount,
        ]];
    }
}
