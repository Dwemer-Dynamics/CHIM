<?php

/**
 * Two-step action resolution: the dialogue reply names an intent in free text, and a second call resolves it.
 *
 * The game says it reads dialogue.action messages with "dialogue_actions": 1 on a typed or spoken player
 * line. Every such line then resolves this way (there is no per-NPC setting any more): the reply's lines
 * stream at once, and the resolved action leaves afterwards in its own dialogue.action message, bound to
 * the same line, NPC and character. A game without the flag, and a Cheat Mode console line, keep the
 * single-call path.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\WorldManager\NearbyItemObservation;

final class DialogueActions
{
    /** The request flag, held outside the request body before plugins run. */
    public const CAPABILITY = 'dialogue_actions';

    /** The queue message type and payload type of a resolved action. */
    public const MESSAGE_TYPE = 'dialogue.action';

    /** The longest intent the reply may write, in characters; a longer one is cut. */
    public const MAX_INTENT_LENGTH = 160;

    /** Intents that mean the NPC only talks, compared lower-case with spaces and punctuation removed. */
    private const TALK_INTENTS = ['', 'talk', 'talking', 'none', 'nothing', 'noaction', 'speak', 'reply', 'answer', 'continuetalking'];

    /** The instruction for the reply's free action field in two-step mode. */
    public const FREE_ACTION_INSTRUCTION = 'What you physically do now, in a few words naming who or what '
        . '(for example "Follow Varek", "Sell the apple for 5 gold", "Inspect the dead bandit"), or an empty string when you only talk. '
        . 'Use only actions from the available actions list.';

    /**
     * Binds the original direct player line, including its exact text, to the NPC in its audience
     * that answers it; null when the line cannot carry a dialogue.action.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        $text = $input['dialogue']['text'] ?? null;
        if (($input['type'] ?? null) !== 'dialogue.request' || !is_string($text) || trim($text) === '') {
            return null;
        }
        $origin = NearbyItemObservation::origin($input);
        return $origin === null ? null : $origin + ['text' => $text];
    }

    /**
     * Returns the intent the reply wrote, trimmed and bounded, or '' when it means the NPC only talks.
     */
    public static function intentOf(mixed $action): string
    {
        if (!is_string($action)) {
            return '';
        }
        $intent = trim(preg_replace('/\s+/u', ' ', $action) ?? '');
        $key = strtolower(preg_replace('/[^a-z]/i', '', $intent) ?? '');
        if (in_array($key, self::TALK_INTENTS, true)) {
            return '';
        }

        return mb_substr($intent, 0, self::MAX_INTENT_LENGTH, 'UTF-8');
    }

    /**
     * Returns the one-line summary the first call shows for an action: its "summary", or the first
     * sentence of its description.
     *
     * @param array<string, mixed> $action
     */
    public static function summaryOf(array $action): string
    {
        $summary = is_string($action['summary'] ?? null) ? trim($action['summary']) : '';
        if ($summary !== '') {
            return $summary;
        }
        $description = is_string($action['description'] ?? null) ? trim($action['description']) : '';
        if (preg_match('/\A.*?[.!?](?=\s|\z)/su', $description, $match) === 1) {
            return $match[0];
        }

        return $description;
    }

    /**
     * Returns the action list of the first call: the book controls as they are, since the first
     * call still writes them exactly, and every other action as its summary.
     *
     * @param array<int, mixed> $actions
     * @return list<array<string, mixed>>
     */
    public static function summarized(array $actions): array
    {
        $listed = [];
        foreach ($actions as $action) {
            if (!is_array($action) || !is_string($action['name'] ?? null)) {
                continue;
            }
            // The typed arguments stay: the first call writes them in action_args, the second call only picks the action.
            $listed[] = ActionRegistry::isDirect($action['name'])
                ? $action
                : ['name' => $action['name'], 'description' => self::summaryOf($action)]
                    + (is_array($action['action_args'] ?? null) && $action['action_args'] !== [] ? ['action_args' => $action['action_args']] : []);
        }

        return $listed;
    }

    /** The chat-list name of the schedule family; written by the model, it reads like an empty schedule intent. */
    public const SCHEDULE_FAMILY = 'schedule';

    /**
     * The families dialogue.actions.family_lines folds into one chat line each: family => [leaf ID => operation].
     * Only the chat list changes. The decision call still offers each leaf, and receipts, gates and cooldowns stay
     * keyed on the leaf IDs. Reading is written by exact name, so its line names each control.
     */
    private const FAMILIES = [
        self::SCHEDULE_FAMILY => ['create_schedule' => 'agree to visit, stay at or meet the player at a place', 'update_schedule' => 'change a plan',
            'cancel_schedule' => 'cancel a plan', 'resume_schedule' => 'resume a plan'],
        'task' => [NpcTaskAction::CREATE => 'promise to do something later', NpcTaskAction::RESOLVE => 'mark one of your task reminders done or dropped'],
        'reading' => ['read_book' => 'read_book (read a named book aloud)', 'resume_reading' => 'resume_reading (continue the paused reading)',
            'stop_reading' => 'stop_reading (stop it)'],
        'order' => [CompanionOrders::FOLLOW_ACTION => 'follow the player', CompanionOrders::WAIT_ACTION => 'wait here',
            CompanionOrders::SEAT_ACTION => 'sit down', CompanionOrders::SLEEP_ACTION => 'take a nap', 'end_order' => 'go back to your own business'],
        'move' => [ComeCloserAction::ACTION => 'come closer to the player', MoveToAction::ACTION => 'walk over to someone here',
            FollowActorAction::ACTION => 'follow someone else here'],
        'look' => [InspectAction::ACTION => 'look over a person or body', InspectSurroundingsAction::ACTION => 'look around',
            CheckInventoryAction::ACTION => 'check your own inventory'],
        'give' => [GiveGoldToAction::ACTION => 'give gold', GiveItemToAction::ACTION => 'give a carried item'],
        'exchange' => [OpenInventoryAction::ACTION => 'open your inventory to trade items', AcceptGiftAction::ACTION => 'open the gift menu to accept a gift'],
        'crime' => [AddBountyAction::ACTION => 'add a bounty for a crime', PayBountyAction::ACTION => 'let the player pay their bounty',
            ForgiveCrimeAction::ACTION => 'forgive crimes and clear the bounty', ArrestPlayerAction::ACTION => 'arrest the player'],
    ];

    /** What a family line adds after its operations. */
    private const FAMILY_ENDINGS = [
        'reading' => ', by exact name, only when the player explicitly asks',
        'give' => ' to the player or someone here',
        'crime' => ' in your jurisdiction',
    ];

    /**
     * Returns summarized() rows with each family of two or more offered members folded into one line, at the place of
     * its first member. A family with one offered member, and every action outside the families, keeps its own row.
     *
     * @param list<array<string, mixed>> $listed What summarized() returned.
     * @return list<array<string, mixed>>
     */
    public static function familyRows(array $listed): array
    {
        $familyOf = [];
        foreach (self::FAMILIES as $family => $members) {
            foreach (array_keys($members) as $leaf) {
                $familyOf[$leaf] = $family;
            }
        }
        $offered = [];
        foreach ($listed as $row) {
            if (isset($familyOf[$row['name']])) {
                $offered[$familyOf[$row['name']]][] = $row['name'];
            }
        }
        $rows = [];
        foreach ($listed as $row) {
            $family = $familyOf[$row['name']] ?? null;
            if ($family === null || count($offered[$family]) < 2) {
                $rows[] = $row;
                continue;
            }
            if ($offered[$family][0] !== $row['name']) {
                continue;
            }
            $operations = array_map(static fn (string $leaf): string => self::FAMILIES[$family][$leaf], $offered[$family]);
            $last = array_pop($operations);
            $rows[] = ['name' => $family, 'description' => ucfirst(implode(', ', $operations) . ' or ' . $last)
                . (self::FAMILY_ENDINGS[$family] ?? '') . '.'];
        }

        return $rows;
    }

    /**
     * Tells whether the two-step resolver asks for the action of one reply.
     *
     * It runs for the reply to the player's own line, also when that line opened a
     * conversation (the game sent rechat_mode, so other NPCs may answer after it): the
     * player still spoke to this NPC. A companion that joins in puts almost every player
     * line in that mode, so leaving those lines out (as before 2026-11-28) meant a two-step
     * NPC never carried out "follow me" or "sit down" while a companion was near, although
     * its reply said yes and the orders were offered. A Rechat continuation, an NPC's
     * follow-up turn, is not the player's words and never resolves an action here.
     *
     * @param list<array<string, mixed>> $resolvable What resolvable() kept of the offered actions.
     * @param bool $continuation The reply is a Rechat continuation turn (dialogue.rechat), not the answer to the player's line.
     */
    public static function resolverRuns(string $intent, array $resolvable, bool $hasListener, bool $continuation, bool $observation,
        bool $readsGuardActions, bool $journalGrounded): bool
    {
        return $intent !== '' && $resolvable !== [] && $hasListener && !$continuation
            && (!$observation || $readsGuardActions) && !$journalGrounded;
    }

    /**
     * Returns the actions the second call may choose: every offered one except the book controls.
     *
     * @param array<int, mixed> $actions
     * @return list<array<string, mixed>>
     */
    public static function resolvable(array $actions): array
    {
        return array_values(array_filter(
            $actions,
            static fn (mixed $action): bool => is_array($action) && is_string($action['name'] ?? null) && $action['name'] !== ''
                && !ActionRegistry::isDirect($action['name'])
        ));
    }

    /**
     * Builds the dialogue.action payload: the line, NPC and character it belongs to, and what the game applies.
     *
     * @param array<string, mixed> $input The dialogue request.
     * @param array<string, mixed> $origin The binding origin() returned for this request.
     * @param array<string, mixed> $fields The resolved fields, such as companion_order or inspect.
     * @return array<string, mixed>
     */
    public static function payload(array $input, string $requestId, array $origin, int $characterId, string $action, array $fields): array
    {
        return [
            'type' => self::MESSAGE_TYPE,
            'origin_request_id' => $requestId,
            'chain_id' => $origin['chain_id'],
            'session_id' => $input['session_id'],
            'gamets' => $input['gamets'],
            'gametm' => $input['gametm'],
            'result' => [
                'kind' => 'npc_action',
                'action' => $action,
                'owner_rid' => $origin['owner_rid'],
                'character_id' => $characterId,
            ] + $fields,
        ];
    }

    /**
     * Adds confirm to a receipted action message when the user set the action to Ask first.
     *
     * The game then asks Allow or Cancel before it runs the action; Cancel reports the receipt cancelled
     * (player_cancel) and nothing else happens. confirm.label is the action's display label.
     *
     * @param array<string, mixed> $payload A payload() result already marked for a receipt.
     * @return array<string, mixed>
     */
    public static function askFirst(array $payload): array
    {
        $action = $payload['result']['action'] ?? null;
        if (($payload[ActionReceipt::MESSAGE_FIELD] ?? null) !== 1 || !is_string($action)
            || !ActionMetadata::confirmable($action) || !ActionMetadata::asksFirst(ActionMetadata::OWNER, $action)) {
            return $payload;
        }
        $label = ActionMetadata::effective(ActionMetadata::OWNER, $action)['values']['label'] ?? $action;
        $payload['result']['confirm'] = ['label' => is_string($label) ? $label : $action];

        return $payload;
    }
}
