<?php

/**
 * Give gold: the answering NPC hands a positive amount of its own gold to the player or one nearby NPC.
 *
 * Donor name GiveGoldTo. HerikaServer 2bdde717 data/core_action_seed.sql line 34 requires target and
 * item, and the item is the amount as a number string. The local data_functions.php postfilter, read
 * at 6181-6225 rather than the pinned 6262-6294, keeps a positive JSON amount and caps it to
 * getGoldFromMetadata(). Native CHIM checkout 161c267 Plugin/Commands.cpp 3385-3529, not the pinned
 * 3635-3755, searches a non-player within 2048 units, treats the player by name, and uses gold form
 * 0xF. AIAgentAIMind.psc GiveItemToTarget, read at 3132 rather than 3385-3419, transfers inside 512
 * units and otherwise starts MoveToTarget. MoveInventoryItem, read at 2799 rather than 3049-3087,
 * asks for confirmation when the form is gold. Those pinned spans were not inflated here.
 *
 * This server does not move gold, open a menu, or start a package. The game offers it with integer
 * give_gold_to: 1 beside dialogue_actions: 1 on the original direct line. The model may name only
 * one recipient from the frozen exposure and one positive amount. The published dialogue.action
 * carries result.give_gold_to as exactly recipient_rid and the clamped amount. The native peer
 * rechecks the captured giver, recipient, load, chain, distance and Gold001 on the game thread.
 * A player recipient uses the game's Yes/No message box, with its focus and busy checks and its own
 * epoch token. An NPC within 512 units may transfer once without that prompt. A farther NPC reuses
 * the existing owner-arbitrated MoveTo package, waits on a bound, rechecks reach and ownership, and
 * clears the package. It does not replace another active movement order. Gold001 is read from
 * inventory, not GetGoldAmount. One transfer must show the giver down and the receiver up by the
 * captured amount. A partial or unreadable result stays unknown and is not retried or compensated.
 * Feedback is sent only after that proof. Accept Gift and a Prisma menu are not this action.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\ReferenceResolver\RuntimeId;

final class GiveGoldToAction
{
    /** The action name, the request flag, and the dialogue.action field. */
    public const ACTION = 'give_gold_to';

    /** Donor function name. This server does not publish a second alias. */
    public const DONOR_NAME = 'GiveGoldTo';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'give_gold_to';

    /** Native giver-relative recipient snapshot, kept outside stored dialogue. */
    public const RECIPIENTS = 'give_gold_recipients';

    /** The dialogue.action object. It names the frozen recipient and the clamped amount. */
    public const RESULT_FIELD = 'give_gold_to';

    /** Single-step reply field for the recipient. Two-step mode fills it from target. */
    public const TARGET_FIELD = 'action_target';

    /** The amount field. Single-step sends a digit string; two-step sends an integer. */
    public const AMOUNT_FIELD = 'amount';

    /** Donor findActorInCell radius, in game units. A missing distance is not inside it. */
    public const CANDIDATE_RANGE = 2048.0;

    /** Distance at which an NPC recipient may transfer once without a confirmation prompt. */
    public const CLOSE_RANGE = 512.0;

    /** Largest gold figure Skyrim stores as a signed 32-bit integer. */
    public const MAX_AMOUNT = 2147483647;

    /** Gold001. The native peer counts this form in inventory. */
    public const GOLD_FORM = '0000000F';

    /** Explicit player token. It selects only the frozen player recipient. */
    public const PLAYER_TOKEN = 'player';

    /** The amount clause on a single-step line that offers the action. */
    public const AMOUNT_ONLY = 'When action is give_gold_to, one positive whole number of gold, as digits only, '
        . 'not above the gold you are carrying. Otherwise omit it.';

    /**
     * Reason codes the native peer may store for this action.
     * gold_transferred belongs with applied, and only after both inventories prove the amount.
     *
     * @var list<string>
     */
    public const RECEIPT_REASONS = [
        'gold_transferred',
        'binding_mismatch',
        'item_absent',
        'actors_unavailable',
        'actor_not_eligible',
        'helper_unavailable',
        'superseded',
        'cancelled',
        'expired',
        'out_of_reach',
        'not_observed',
        'unobservable',
    ];

    /** Shown while this line offered at least one recipient and a known positive gold stock. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Give some of your gold to the player or one nearby person.',
            'description' => 'Gives some of the gold you are already carrying to the player or one nearby person. '
                . 'Name that person in the target, using the exact offered name, or player for the player. '
                . 'Put a positive whole number in amount. Do not name an item, a FormID, or yourself. '
                . 'The game gives no more than the gold it already counted.',
            'arguments' => [
                'target' => 'The exact name of one offered recipient, or player for the player. Never a FormID.',
                'amount' => 'A positive whole number of gold, as digits, not above the gold you are carrying.',
            ],
            'fields' => [
                'target' => self::TARGET_FIELD,
                'amount' => self::AMOUNT_FIELD,
            ],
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
     * The recipient list and the gold stock are frozen separately.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Returns the player and the nearby NPCs this line may pay.
     *
     * The player is the speaker. An NPC must be a living person within the donor 2048-unit range,
     * with a distance the game sent. The giver, a creature, a body, a repeated runtime id, and an
     * actor with no distance are left out. Names are the game's names.
     *
     * @param array<string, mixed> $input
     * @return list<array{rid: string, name: string, dead: false}>
     */
    public static function candidates(array $input, string $ownerRid): array
    {
        $rows = $input[self::RECIPIENTS] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 33) {
            return [];
        }
        $seen = [];
        foreach ($rows as $actor) {
            if (!is_array($actor) || count($actor) !== 4 || !is_bool($actor['player'] ?? null)) {
                continue;
            }
            $row = self::npcRow($actor, $ownerRid);
            if ($row !== null) {
                self::keep($seen, $row);
            }
        }
        $offered = [];
        foreach ($seen as $entry) {
            if ($entry['ambiguous'] === false) {
                $offered[] = $entry['row'];
            }
        }

        return $offered;
    }

    /**
     * Returns the giving NPC's known gold, or null when it is zero or unknown.
     *
     * The figure is the fenced listener inventory gold. A model amount is never stock.
     *
     * @param array<string, mixed>|null $inventory
     */
    public static function stock(?array $inventory): ?int
    {
        $gold = is_array($inventory) ? ($inventory['gold'] ?? null) : null;
        if (!is_int($gold) || $gold < 1 || $gold > self::MAX_AMOUNT) {
            return null;
        }

        return $gold;
    }

    /**
     * Reads one positive int32 amount, or null when the value is not that amount.
     *
     * A float, a sign, a leading zero, and a value above 2147483647 are overflow or not an amount.
     */
    public static function amountIn(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 && $value <= self::MAX_AMOUNT ? $value : null;
        }
        if (!is_string($value) || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) {
            return null;
        }
        if (strlen($value) > 10 || (strlen($value) === 10 && strcmp($value, (string) self::MAX_AMOUNT) > 0)) {
            return null;
        }

        return (int) $value;
    }

    /**
     * Caps a valid request to the known stock.
     *
     * Zero stock and an invalid request publish nothing. The captured amount is this result.
     */
    public static function clamp(int $requested, int $stock): ?int
    {
        if ($requested < 1 || $requested > self::MAX_AMOUNT || $stock < 1 || $stock > self::MAX_AMOUNT) {
            return null;
        }

        return min($requested, $stock);
    }

    /**
     * Returns the one frozen recipient the text names, or null.
     *
     * The existing inspect matcher is used for an exposed runtime id or one unambiguous name.
     * The word player selects only the frozen player. A FormID that was not exposed does not match.
     * The result has to be one of the same rows.
     *
     * @param list<array{rid: string, name: string, dead: false}> $recipients
     * @return array{rid: string, name: string, dead: false}|null
     */
    public static function match(string $target, array $recipients): ?array
    {
        $token = trim($target);
        if ($token === '') {
            return null;
        }
        if (strcasecmp($token, self::PLAYER_TOKEN) === 0) {
            $players = array_values(array_filter(
                $recipients,
                static fn (array $candidate): bool => $candidate['rid'] === RuntimeId::PLAYER
            ));

            return count($players) === 1 ? $players[0] : null;
        }
        $found = InspectAction::match($token, $recipients);
        if ($found === null || !in_array($found, $recipients, true) || $found['rid'] === self::GOLD_FORM) {
            return null;
        }

        return $found;
    }

    /**
     * Tells whether the reply used a field this action does not take, or missed its target or amount.
     *
     * Target and one amount are required. The donor item argument is an alias for an explicit amount.
     * Zero is an amount and is rejected. The same check is used for the raw single-step body and
     * the two-step answer.
     *
     * @param array<string, mixed> $reply
     */
    public static function hasRejectedArgument(array $reply): bool
    {
        if (self::filled($reply, 'mode')) {
            return true;
        }
        $hasReplyTarget = self::filled($reply, self::TARGET_FIELD);
        $hasResolverTarget = self::filled($reply, 'target');
        if ($hasReplyTarget === $hasResolverTarget) {
            return true;
        }
        return self::replyAmount($reply) === null;
    }

    /** Converts the donor item alias or the typed amount into one explicit gold count. */
    private static function replyAmount(array $reply): ?int
    {
        $hasItem = self::filled($reply, 'item');
        $hasActionItem = self::filled($reply, 'action_item');
        $typed = $reply[self::AMOUNT_FIELD] ?? null;
        if (!$hasItem && !$hasActionItem) {
            return self::amountIn($typed);
        }
        // The resolver's unused amount defaults to zero even when only item was chosen.
        if (($hasItem && $hasActionItem) || ($typed !== null && $typed !== '' && $typed !== 0)) {
            return null;
        }
        $donor = $reply[$hasItem ? 'item' : 'action_item'];

        return is_string($donor) ? self::amountIn($donor) : null;
    }

    /**
     * Resolves one reply against the frozen recipients and the fenced stock.
     *
     * The amount is the request clamped to that stock. The recipient is checked again against the
     * same rows. Nothing is published for a miss, a self-transfer, or an amount the stock cannot support.
     *
     * @param array<string, mixed> $reply
     * @param list<array{rid: string, name: string, dead: false}> $recipients
     * @return array{recipient_rid: string, amount: int}|null
     */
    public static function selection(array $reply, array $recipients, ?int $stock): ?array
    {
        if (self::hasRejectedArgument($reply) || !is_int($stock)) {
            return null;
        }
        $target = self::filled($reply, self::TARGET_FIELD) ? $reply[self::TARGET_FIELD] : ($reply['target'] ?? null);
        if (!is_string($target)) {
            return null;
        }
        $found = self::match($target, $recipients);
        $requested = self::replyAmount($reply);
        if ($found === null || $requested === null) {
            return null;
        }
        $amount = self::clamp($requested, $stock);
        if ($amount === null) {
            return null;
        }

        return ['recipient_rid' => $found['rid'], 'amount' => $amount];
    }

    /**
     * Builds the dialogue.action object from a selection the frozen line accepted.
     *
     * @param array{recipient_rid: string, amount: int} $selection
     * @return array{give_gold_to: array{recipient_rid: string, amount: int}}
     */
    public static function result(array $selection): array
    {
        return [self::RESULT_FIELD => [
            'recipient_rid' => $selection['recipient_rid'],
            'amount' => $selection['amount'],
        ]];
    }

    /**
     * Clears a single-step choice that is not one frozen recipient and one clamped amount.
     *
     * The spoken words stay. A reply that did not choose this action is left as it is.
     *
     * @param array<string, mixed> $reply
     * @param array<string, mixed> $model
     * @param list<array{rid: string, name: string, dead: false}> $recipients
     * @return array<string, mixed>
     */
    public static function suppressReply(array $reply, array $model, bool $offered, array $recipients, ?int $stock): array
    {
        if (!$offered || ($reply['action'] ?? null) !== self::ACTION) {
            return $reply;
        }
        $chosen = self::selection($model, $recipients, $stock);
        $kept = self::selection($reply, $recipients, $stock);
        if (($model['action'] ?? null) !== self::ACTION || $chosen === null || $chosen !== $kept) {
            $reply['action'] = '';
        }

        return $reply;
    }

    /**
     * Writes the offered names and the fenced gold into the row the second call sees.
     *
     * @param array<string, array<string, mixed>> $rows
     * @param list<array{rid: string, name: string, dead: false}> $recipients
     * @return array<string, array<string, mixed>>
     */
    public static function withOfferedRecipients(array $rows, array $recipients, ?int $stock): array
    {
        if ($recipients === [] || !is_int($stock) || !isset($rows[self::ACTION])) {
            return $rows;
        }
        $row = $rows[self::ACTION];
        $names = self::nameList($recipients);
        $description = rtrim((string) ($row['description'] ?? ''));
        $row['description'] = $description . ' You are carrying ' . $stock . ' gold. Accepted recipients: ' . $names . '.';
        $arguments = is_array($row['arguments'] ?? null) ? $row['arguments'] : [];
        $arguments['target'] = 'One of these exact names, or player for the player: ' . $names . '. Never a FormID.';
        $arguments['amount'] = 'A positive whole number of gold from 1 to ' . $stock . '.';
        $row['arguments'] = $arguments;
        $rows[self::ACTION] = $row;

        return $rows;
    }

    /**
     * Renders the private selection for the single-step provider call.
     *
     * Names and the fenced gold are included. Runtime ids are not.
     *
     * @param list<array{rid: string, name: string, dead: false}> $recipients
     */
    public static function providerChoices(array $recipients, int $stock): string
    {
        $choices = [
            'gold' => $stock,
            'recipients' => array_map(
                static fn (array $recipient): array => ['name' => $recipient['name']],
                $recipients
            ),
        ];

        return '<give_gold_to_choices>'
            . json_encode($choices, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE)
            . '</give_gold_to_choices>';
    }

    /**
     * Returns one nearby NPC row, or null when the actor cannot be paid.
     *
     * @return array{rid: string, name: string, dead: false}|null
     */
    private static function npcRow(mixed $actor, string $ownerRid): ?array
    {
        if (!is_array($actor)) {
            return null;
        }
        $rid = RuntimeId::tryParse(is_string($actor['rid'] ?? null) ? $actor['rid'] : null);
        $name = self::cleanName($actor['name'] ?? null);
        $distance = $actor['distance'] ?? null;
        if ($rid === null || $rid->value === self::GOLD_FORM || $rid->value === $ownerRid || $rid->isPlayer() !== $actor['player'] || $name === null
            || ($actor['is_creature'] ?? false) === true || ($actor['dead'] ?? false) === true
            || (!is_int($distance) && !is_float($distance)) || !is_finite((float) $distance)
            || (float) $distance < 0 || (float) $distance > self::CANDIDATE_RANGE) {
            return null;
        }

        return ['rid' => $rid->value, 'name' => $name, 'dead' => false];
    }

    /**
     * Records one recipient. A second runtime id with a different row is ambiguous and is dropped.
     *
     * @param array<string, array{row: array{rid: string, name: string, dead: false}, ambiguous: bool}> $seen
     * @param array{rid: string, name: string, dead: false} $row
     */
    private static function keep(array &$seen, array $row): void
    {
        $current = $seen[$row['rid']] ?? null;
        if ($current === null) {
            $seen[$row['rid']] = ['row' => $row, 'ambiguous' => false];
            return;
        }
        $seen[$row['rid']]['ambiguous'] = true;
    }

    /**
     * Returns a trimmed actor name, or null when it is empty or not usable text.
     */
    private static function cleanName(mixed $name): ?string
    {
        if (!is_string($name)) {
            return null;
        }
        $clean = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($clean === '' || strlen($clean) > 160 || preg_match('/[\x{0}-\x{1F}\x{7F}-\x{9F}]/u', $clean) !== 0) {
            return null;
        }

        return $clean;
    }

    /**
     * Tells whether a reply field carries a value this action would have to read.
     *
     * An empty string is unused. Zero is a value.
     *
     * @param array<string, mixed> $reply
     */
    private static function filled(array $reply, string $field): bool
    {
        if (!array_key_exists($field, $reply)) {
            return false;
        }
        $value = $reply[$field];
        if (is_string($value)) {
            return trim($value) !== '';
        }

        return $value !== null;
    }

    /**
     * Renders the offered names as one JSON list the model can copy.
     *
     * @param list<array{rid: string, name: string, dead: false}> $recipients
     */
    private static function nameList(array $recipients): string
    {
        $names = array_map(static fn (array $recipient): string => $recipient['name'], $recipients);

        return json_encode($names, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE);
    }
}
