<?php

/**
 * Hire ferry: a listed ferryman the player speaks to directly may take them to one donor destination.
 *
 * Donor name HireFerry. The seed offers it to NPCs and followers, not the narrator, and
 * is_activated is true. The parameter list requires one target, an enum of the six display
 * names below. The editor fields are cost_gold, an integer whose default is 50 and whose minimum
 * is 1, and allowed_npc_names, one NPC name per line. The donor names no cost maximum. This
 * server will not use a fare above ConfirmedTrading::MAX_PRICE. The fare is cost_gold from the
 * action's metadata, which is what the donor dispatch sends. This file does not add a fallback
 * fare or a different fare for one destination. The seed's follow-up prompt is disabled. The
 * game owns the boat, the gold and the destination marker.
 *
 * The model writes hire_ferry and one destination. It does not write the fare. The roster,
 * metadata, destination argument, prompt and frozen quote use HireCarriageAction. This file
 * names the ferry. A name is admitted only by an exact case-insensitive match after outer
 * spaces are removed. A stored roster that is not one valid name per line leaves the action
 * unlisted. The metadata declaration must use the same default fare and roster. A declaration
 * that is missing or different leaves the action unlisted.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class HireFerryAction extends HireCarriageAction
{
    /** The action name the model writes. */
    public const ACTION = 'hire_ferry';

    public const CAPABILITY = self::ACTION;
    public const DESTINATIONS_FIELD = 'ferry_destinations';
    public const RESULT_FIELD = 'ferry_offer';

    /** Donor function name. Hire_Ferry is the seed label and is not a second action. */
    public const DONOR_NAME = 'HireFerry';

    /** Donor editor default, in gold. The metadata declaration must use this same default. */
    public const DEFAULT_COST_GOLD = 50;

    /**
     * Donor default, one name per line. The metadata declaration must use this same text.
     */
    public const DEFAULT_ROSTER = "Gort\nHarlaug\nJolf";

    /** The ride named in the prompt and in the fare sentence. */
    protected const PROMPT_RIDE = 'ferry';

    /**
     * Canonical destination display names. Letter case and outer spaces may vary. The spelling may not.
     *
     * @var list<string>
     */
    public const DESTINATIONS = [
        'Windhelm',
        'Dawnstar',
        'Solitude',
        'Icewater Jetty',
        'Castle Volkihar',
        "Giant's Tooth",
    ];
    /**
     * Keeps the client's exact destinations that are ready to be offered.
     *
     * Giant's Tooth remains in the donor list. Travel into that separate world waits
     * for evidence that the player can return from it.
     *
     * @return list<string>
     */
    public static function destinationsFromRequest(mixed $raw): array
    {
        return array_values(array_filter(
            parent::destinationsFromRequest($raw),
            static fn (string $destination): bool => $destination !== "Giant's Tooth"
        ));
    }

}
