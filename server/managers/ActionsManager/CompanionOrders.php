<?php

/**
 * Follow, Wait, Sit and Release companion orders for the NPC the player speaks to directly.
 *
 * The game offers them only for a typed or spoken player line to an NPC that may take an order now
 * ("companion_orders": 1). Sit is offered only when the game also says it can carry it out
 * ("seat_orders": 1); the game then chooses the seat itself, the free one nearest to the player.
 * Sleep is offered only when that same line also sends "sleep_orders": 1, "dialogue_actions": 1
 * and "action_receipts": 1. The model names go_to_sleep and no bed; the game chooses the bed.
 * Either resolution mode publishes one receipt-marked dialogue.action and does not also put the
 * verb on the spoken line. The model chooses one action name; the server turns it into an
 * allowlisted verb bound to that line, NPC and character, and the game checks everything again
 * before it acts. The model never names the actor or a place.
 *
 * When a turn may list orders, readPolicy() is one keyed read of wait_here. No stored row keeps
 * this action as written below. A failed read, or an enabled flag the declaration rejects, leaves
 * only wait_here unlisted. Summary and description replace the offered row only where they differ.
 * The display label is catalog text. A selected wait reads the policy again before it is sent.
 * Follow, Release and Sit are not part of that read.
 *
 * Go To Sleep has its own keyed read of go_to_sleep, with the same enabled, label, summary and
 * description rules. No stored row keeps it enabled. A failed read, or an enabled flag the
 * declaration rejects, leaves only go_to_sleep unlisted. Summary and description replace the
 * offered row, including both model passes. A selected sleep reads that row again before the
 * receipt is published. The action name stays go_to_sleep. A single-actor Director instruction
 * lists it only when that same request sends integer sleep_orders and action_receipts. The
 * publication lock reads the policy again, rechecks the admitted listener, and marks one
 * dialogue.action. Follow, Wait, Release and Sit stay on their existing Director path.
 * A multi-actor scene lists it for one actor only when that actor's offers also send
 * companion_orders with those same two integers, and the sleep policy still allows it.
 * That global policy row is read once for the admitted scene, including when the read
 * is null. Another actor's offers are unchanged. The line route reads the policy again.
 *
 * An admitted Rechat continuation lists go_to_sleep only when that dialogue.rechat sends
 * integer sleep_orders and action_receipts, and the responder's profile allows Rechat
 * actions (dialogue.rechat.allow_actions, off when unset). That switch is read from the
 * database, including again before the receipt, so a saved revocation is seen after the
 * profile was already loaded. The continuation's parent, ordinal, responder and load
 * checks are unchanged. The follow-up budget stays frozen on the root, the first
 * answering NPC. The donor catalog types that switch as Profile scope and its seed
 * stores it on. This setting stays profile-only and does not add an NPC scope.
 * The prompt and the resolver see go_to_sleep, and toast when that continuation also
 * sent integer toast and action_receipts. One continuation publishes at most one of
 * them. A sleep receipt carries result.rechat_parent_request_id of the admitted parent.
 * Older continuations that omit either sleep flag stay speech-only for sleep.
 * Follow, Wait, Sit and Release stay off this path.
 *
 * Donor FollowPlayer, seed row at HerikaServer 015c076e data/core_action_seed.sql, sets
 * cooldown_seconds 60. Donor WaitHere on line 71 of that same seed sets cooldown_seconds 300.
 * herikaActionCatalogGetBuiltinCooldownSeconds() pins 60 and 300, and
 * herikaActionCatalogGetLastActionsIssuedMap() keeps the last issue of each action for the
 * speaking actor. This server applies those holds separately, for this playthrough and
 * character, from the gamets of the line that publishes that order. A follow does not block
 * a wait, and a wait does not block a follow. Release, Sit and Sleep are not held. A receipt does
 * not start either hold. The rows are actions follow_player and wait_here on the same issued
 * table as come_closer and toast. Saves and loads drop issues after the restored point.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Core\DbManager\Dao\ComeCloserIssuedDAO;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\WorldManager\NearbyItemObservation;
use Throwable;

final class CompanionOrders
{
    /** The request flag, held outside the request body before plugins run. */
    public const CAPABILITY = 'companion_orders';

    /** The dialogue.result field the game applies. */
    public const RESULT_FIELD = 'companion_order';

    /** Sent with CAPABILITY by a game that carries out the "sit" verb. */
    public const SEAT_CAPABILITY = 'seat_orders';

    /** The action name of the Sit order. */
    public const SEAT_ACTION = 'take_seat';
    public const SEAT_OUTCOME_CAPABILITY = 'seat_outcomes';

    /** Sent with CAPABILITY by a game that carries out the "sleep" verb for this actor, line and load. */
    public const SLEEP_CAPABILITY = 'sleep_orders';

    /** The action name of Go To Sleep. Donor function GoToSleep. */
    public const SLEEP_ACTION = 'go_to_sleep';

    /** Single-step Rechat reply: the only action name this continuation accepts. */
    public const RECHAT_SLEEP_NAME = 'go_to_sleep when you go to sleep now. Otherwise an empty string. Do not name a bed or any other action.';

    /** Two-step Rechat reply: a free intent that the second call may resolve only to go_to_sleep. */
    public const RECHAT_SLEEP_INTENT = 'A few words if you go to sleep now, or an empty string when you only talk. Do not name another activity.';

    /** Donor function name. The published verb stays "sleep". */
    public const SLEEP_DONOR_NAME = 'GoToSleep';

    /** Reply fields a model can write next to an action. Sit and Sleep use none of them. */
    private const ARGUMENT_FIELDS = [
        'action_target', 'target', 'action_item', 'item', 'mode', 'amount',
        'arguments', 'metadata', 'action_params', 'seat', 'bed', 'destination', 'fee', 'cost_gold',
    ];

    /**
     * Drops the arguments a model wrote next to Sit or Sleep. The game chooses the seat or bed, so they
     * never reach it, and a filled one (some models write "target": "player") must not cost the NPC the
     * action it chose. Any other reply is returned unchanged.
     *
     * @param array<string, mixed> $reply
     * @return array<string, mixed>
     */
    public static function withoutArguments(array $reply): array
    {
        return in_array($reply['action'] ?? null, [self::SEAT_ACTION, self::SLEEP_ACTION], true)
            ? array_diff_key($reply, array_flip(self::ARGUMENT_FIELDS)) : $reply;
    }

    /**
     * True when a Sit reply supplies a target, place, fee or other model argument.
     *
     * An empty target and a zero amount are unused schema fields.
     */
    public static function seatReplyHasArguments(array $reply): bool
    {
        foreach (['action_target', 'target', 'action_item', 'item', 'mode'] as $key) {
            $value = $reply[$key] ?? null;
            if ($value !== null && (!is_string($value) || trim($value) !== '')) {
                return true;
            }
        }

        foreach (['arguments', 'metadata', 'action_params', 'seat', 'destination', 'fee', 'cost_gold'] as $key) {
            if (array_key_exists($key, $reply)) {
                return true;
            }
        }

        return !in_array($reply['amount'] ?? null, [null, '', 0, 0.0, '0'], true);
    }

    /** The game also chooses the bed, so reject a model-supplied bed field for Sleep. */
    public static function sleepReplyHasArguments(array $reply): bool
    {
        return array_key_exists('bed', $reply) || self::seatReplyHasArguments($reply);
    }

    /** The action name the model writes for Wait. The game applies the verb "wait". */
    public const ACTION = 'wait_here';

    /** The action name of Follow. Donor function FollowPlayer. */
    public const FOLLOW_ACTION = 'follow_player';

    /** Donor function name. The published verb stays "follow". */
    public const FOLLOW_DONOR_NAME = 'FollowPlayer';

    /**
     * In-game seconds on the HerikaServer 015c076e seed and builtin cooldown map.
     */
    public const FOLLOW_COOLDOWN_SECONDS = 60;

    /** The action name of Wait. Donor function WaitHere. Same id as ACTION. */
    public const WAIT_ACTION = self::ACTION;

    /** Donor function name. The published verb stays "wait". */
    public const WAIT_DONOR_NAME = 'WaitHere';

    /**
     * In-game seconds on HerikaServer 015c076e data/core_action_seed.sql line 71 and the builtin map.
     */
    public const WAIT_COOLDOWN_SECONDS = 300;

    /**
     * Each held order's own duration and donor name. Release, Sit and Sleep are absent.
     *
     * @var array<string, array{seconds: int, donor: string}>
     */
    private const HOLDS = [
        self::FOLLOW_ACTION => ['seconds' => self::FOLLOW_COOLDOWN_SECONDS, 'donor' => self::FOLLOW_DONOR_NAME],
        self::WAIT_ACTION => ['seconds' => self::WAIT_COOLDOWN_SECONDS, 'donor' => self::WAIT_DONOR_NAME],
    ];

    /** Action name the model writes => verb the game applies. */
    private const VERBS = [
        self::FOLLOW_ACTION => 'follow',
        self::WAIT_ACTION => 'wait',
        'end_order' => 'release',
        self::SEAT_ACTION => 'sit',
        self::SLEEP_ACTION => 'sleep',
    ];

    /** Shown in the prompt's action list only while the game offered orders for this line. */
    private const ACTIONS = [
        ['name' => self::FOLLOW_ACTION, 'summary' => 'Go with the player now.',
            'description' => 'Only when the player explicitly asks you to follow or come with them now.'],
        ['name' => self::WAIT_ACTION, 'summary' => 'Stay where you are now.',
            'description' => 'Only when the player explicitly asks you to wait or stay where you are now.'],
        ['name' => 'end_order', 'summary' => 'Stop following, waiting or sitting and go about your business.',
            'description' => 'Only when the player explicitly asks you to stop following, waiting or sitting and go about your business.'],
    ];

    /** Listed after ACTIONS only when the game can carry out a Sit order. */
    private const SEAT_ACTIONS = [
        ['name' => self::SEAT_ACTION, 'summary' => 'Sit down on a free seat near the player.',
            'description' => 'Only when the player explicitly asks you to sit down or take a seat now. You choose no seat; the nearest free one is used.'],
    ];

    /** Listed after the seat row only when this line negotiated Go To Sleep. */
    private const SLEEP_ACTIONS = [
        ['name' => self::SLEEP_ACTION, 'summary' => 'Take a nap in a nearby bed.',
            'description' => 'Only when the player explicitly asks you to sleep or take a nap now. You choose no bed; the game picks one.'],
    ];

    /**
     * Binds the original direct player line, including its exact text, to the NPC in its audience
     * that answers it.
     *
     * The same fields are read again after plugins run; an order is offered only while they
     * are unchanged, so a plugin cannot turn another line into an order. Null when the line
     * cannot carry an order. The text stays server-side; result() never echoes it.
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
     * Returns the order actions for the prompt. take_seat and go_to_sleep are included only when this
     * line offered that order. Sleep does not replace Sit, Wait, Follow or Release.
     *
     * @return array<int, array<string, string>>
     */
    public static function actions(bool $seats = false, bool $sleep = false): array
    {
        $rows = self::ACTIONS;
        if ($seats) {
            $rows = [...$rows, ...self::SEAT_ACTIONS];
        }
        if ($sleep) {
            $rows = [...$rows, ...self::SLEEP_ACTIONS];
        }

        return $rows;
    }

    /**
     * Returns the verb for an action name the model wrote, or null for any other value. take_seat
     * maps to "sit" only when $seats says the game offered Sit for this line. go_to_sleep maps to
     * "sleep" only when $sleep says this line negotiated Go To Sleep.
     */
    public static function verbFor(mixed $action, bool $seats = false, bool $sleep = false): ?string
    {
        if (!is_string($action) || ($action === self::SEAT_ACTION && !$seats) || ($action === self::SLEEP_ACTION && !$sleep)) {
            return null;
        }
        return self::VERBS[$action] ?? null;
    }

    /**
     * Builds the dialogue.result field: the verb and the exact line, NPC and character it belongs to.
     *
     * @param array<string, mixed> $origin The binding origin() returned for this request.
     * @return array<string, mixed>
     */
    public static function result(string $verb, array $origin, int $characterId): array
    {
        return [
            'verb' => $verb,
            'chain_id' => $origin['chain_id'],
            'owner_rid' => $origin['owner_rid'],
            'character_id' => $characterId,
        ];
    }

    /**
     * Reads the effective wait_here policy once, by owner and action, without scanning other rows.
     *
     * No stored row is the built-in Wait. A database error, or a stored override that is not an
     * object or whose enabled flag the declaration rejects, returns null. The caller then does not
     * offer or send wait_here. Invalid label, summary or description text falls back to that field's default.
     *
     * @return array{enabled: bool, summary: string, description: string}|null
     */
    public static function readPolicy(): ?array
    {
        return self::readActionPolicy(self::ACTION);
    }

    /**
     * Reads the effective go_to_sleep policy once, by owner and action, without scanning other rows.
     *
     * No stored row keeps Go To Sleep enabled, with the summary and description written below.
     * A database error, or a stored override that is not an object or whose enabled flag the
     * declaration rejects, returns null. The caller then does not offer or send go_to_sleep.
     * Invalid label, summary or description text falls back to that field's default. An undeclared
     * stored field does not change the action name.
     *
     * @return array{enabled: bool, summary: string, description: string}|null
     */
    public static function readSleepPolicy(): ?array
    {
        return self::readActionPolicy(self::SLEEP_ACTION);
    }

    /**
     * Reads one declared order policy by its wire name.
     *
     * @return array{enabled: bool, summary: string, description: string}|null
     */
    private static function readActionPolicy(string $action): ?array
    {
        $definition = ActionMetadata::definition(ActionMetadata::OWNER, $action);
        if ($definition === null) {
            return null;
        }
        try {
            $row = ActionMetadataDAO::readOverride(ActionMetadata::OWNER, $action);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'CompanionOrders', 'Action metadata could not be read (' . $exception::class . ')');

            return null;
        }
        $policy = self::policyFor($row === null ? [] : $row['overrides'], $row !== null, $action);
        if ($row !== null && $policy === null) {
            Logger::log(Logger::ERROR, 'CompanionOrders', $action . ' overrides cannot be applied');
        }

        return $policy;
    }

    /**
     * Maps one stored override onto the effective policy for Wait, or for Go To Sleep when $action names it.
     *
     * $present is false when no row is stored. That confirmed empty store stays enabled. $action defaults
     * to wait_here, so an existing Wait caller is unchanged.
     *
     * @return array{enabled: bool, summary: string, description: string}|null
     */
    public static function policyFor(mixed $stored, bool $present, string $action = self::ACTION): ?array
    {
        $definition = ActionMetadata::definition(ActionMetadata::OWNER, $action);
        if ($definition === null) {
            return null;
        }
        if (!$present) {
            $stored = [];
        } elseif (!is_array($stored) || ($stored !== [] && array_is_list($stored))) {
            return null;
        }
        foreach (ActionMetadata::problems($definition, $stored) as $problem) {
            if (in_array($problem['field'] ?? '', ['', 'enabled'], true)) {
                return null;
            }
        }
        $projected = ActionMetadata::project($definition, 0, $stored);
        $enabled = $projected['fields']['enabled']['effective'] ?? null;
        $summary = $projected['fields']['summary']['effective'] ?? null;
        $description = $projected['fields']['description']['effective'] ?? null;
        if (!is_bool($enabled) || !is_string($summary) || $summary === '' || !is_string($description) || $description === '') {
            return null;
        }

        return [
            'enabled' => $enabled,
            'summary' => $summary,
            'description' => $description,
        ];
    }

    /**
     * Reads the policy again before a selected wait is sent.
     *
     * The editor can change the row while the model runs. A failed reread or a disabled Wait
     * returns false, and the wait verb is not sent. Any other verb does not call this.
     */
    public static function allowsDispatch(): bool
    {
        $policy = self::readPolicy();

        return $policy !== null && $policy['enabled'] === true;
    }

    /**
     * Reads the Go To Sleep policy again before a selected sleep receipt is sent.
     *
     * The editor can change the row while the reply is voiced. A failed reread or a disabled
     * Sleep returns false, and the receipt is not sent. Any other action does not call this.
     */
    public static function allowsSleepDispatch(): bool
    {
        $policy = self::readSleepPolicy();

        return $policy !== null && $policy['enabled'] === true;
    }

    /**
     * Tells whether this Director request negotiated Go To Sleep.
     *
     * Both sleep_orders and action_receipts must be the integer 1 on this same request.
     * A present flag with any other value refuses the request. Omitting either flag is a
     * valid older instruction and does not list sleep.
     *
     * @param array<string, mixed> $wire
     */
    public static function directorSleepOffer(array $wire): ?bool
    {
        return self::negotiatedSleepOffer($wire);
    }

    /**
     * Tells whether this one scene actor negotiated Go To Sleep.
     *
     * The two integers are the same pair a Director instruction requires. They count only
     * together with companion_orders on this actor. A present flag with any other value
     * refuses the scene. Omitting both flags leaves this actor's other offers unchanged.
     *
     * @param array<string, mixed> $offers
     */
    public static function sceneSleepOffer(array $offers): ?bool
    {
        $sleep = self::negotiatedSleepOffer($offers);
        if ($sleep !== true) {
            return $sleep;
        }
        if (($offers[self::CAPABILITY] ?? null) !== 1) {
            return null;
        }

        return true;
    }

    /**
     * Returns this actor's Go To Sleep policy from the one read kept for the scene.
     *
     * $offer is sceneSleepOffer() for this actor. Only true reads. The first true
     * offer calls $read once, and a null result is kept, so a later actor does not
     * read that global row again. A false or null offer returns null and does not
     * read. The line route still reads the policy again before a receipt is sent.
     *
     * @param array{enabled: bool, summary: string, description: string}|null $cached
     * @param callable(): (?array{enabled: bool, summary: string, description: string}) $read
     * @return array{enabled: bool, summary: string, description: string}|null
     */
    public static function sceneSleepPolicy(?bool $offer, bool &$known, ?array &$cached, callable $read): ?array
    {
        if ($offer !== true) {
            return null;
        }
        if (!$known) {
            $readPolicy = $read();
            $cached = is_array($readPolicy) ? $readPolicy : null;
            $known = true;
        }

        return $cached;
    }

    /**
     * Tells whether this admitted Rechat continuation negotiated Go To Sleep.
     *
     * The integers are the same pair Director requires. A present flag with any other value
     * refuses the continuation. Omitting either flag is an older continuation and stays speech-only.
     * The profile permission is separate and cannot invent this ticket.
     *
     * @param array<string, mixed> $wire
     */
    public static function rechatSleepOffer(array $wire): ?bool
    {
        return self::negotiatedSleepOffer($wire);
    }

    /**
     * Returns true when both sleep flags on this request are the integer 1.
     *
     * Null refuses the request. False keeps the older speech or order list.
     *
     * @param array<string, mixed> $wire
     */
    private static function negotiatedSleepOffer(array $wire): ?bool
    {
        foreach ([self::SLEEP_CAPABILITY, ActionReceipt::CAPABILITY] as $flag) {
            if (array_key_exists($flag, $wire) && $wire[$flag] !== 1) {
                return null;
            }
        }

        return ($wire[self::SLEEP_CAPABILITY] ?? null) === 1 && ($wire[ActionReceipt::CAPABILITY] ?? null) === 1;
    }

    /**
     * Returns only the Go To Sleep row for a Rechat continuation, or nothing when the policy withholds it.
     *
     * Follow, Wait, Release and Sit are not copied onto this list.
     *
     * @param array{enabled: bool, summary: string, description: string}|null $policy
     * @return list<array<string, mixed>>
     */
    public static function rechatSleepRows(?array $policy): array
    {
        return self::sleepRowsForOffer(self::SLEEP_ACTIONS, $policy);
    }

    /**
     * Reads whether this responder's profile allows a Rechat action.
     *
     * The default is false, so a profile that never sets dialogue.rechat.allow_actions stays
     * speech-only. The read is the live profile chain: an NPC value or a global row cannot
     * grant it, and a value saved after this request loaded the profile still counts. A failed
     * read also stays speech-only. The frozen follow-up budget is not read.
     */
    public static function rechatActionsPermitted(int $characterId): bool
    {
        if ($characterId < 1) {
            return false;
        }
        try {
            return (new ConfigManager())->rechatActionsEnabled($characterId);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'CompanionOrders', 'Rechat action permission could not be read (' . $exception::class . ')');

            return false;
        }
    }

    /**
     * Publishes one receipt-marked Director sleep payload, or turns that choice into no action.
     *
     * Any other Director payload is returned unchanged, so Follow, Wait, Release and Sit keep
     * the envelope the route already built. $publish is true only after the publication lock
     * has rechecked the request, playthrough and listener and the sleep policy still allows
     * dispatch. A false gate removes the order and does not mark a receipt.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function finishDirectorSleep(array $payload, bool $publish): array
    {
        $result = $payload['result'] ?? null;
        if (!is_array($result) || ($result['action'] ?? null) !== self::SLEEP_ACTION) {
            return $payload;
        }
        $order = $result[self::RESULT_FIELD] ?? null;
        $covered = is_array($order) && ActionReceipt::covers([
            'action' => self::SLEEP_ACTION,
            'fields' => [self::RESULT_FIELD => $order],
        ]);
        if (!$publish || !$covered) {
            unset($payload['result'][self::RESULT_FIELD], $payload[ActionReceipt::MESSAGE_FIELD]);
            $payload['result']['kind'] = 'director_no_action';
            $payload['result']['action'] = '';

            return $payload;
        }

        return ActionReceipt::mark($payload);
    }

    /**
     * Publishes one receipt-marked Rechat sleep payload, or nothing when it must not be sent.
     *
     * Any other action is left unchanged so this helper cannot mark it. A false gate, a parent
     * id that is missing, or an order the receipt will not cover returns null. The caller then
     * cancels only the reserved action message. Speech stays on the continuation.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    public static function finishRechatSleep(array $payload, string $parentRequestId, bool $publish): ?array
    {
        $result = $payload['result'] ?? null;
        if (!is_array($result) || ($result['action'] ?? null) !== self::SLEEP_ACTION) {
            return $payload;
        }
        $order = $result[self::RESULT_FIELD] ?? null;
        $covered = is_array($order) && ActionReceipt::covers([
            'action' => self::SLEEP_ACTION,
            'fields' => [self::RESULT_FIELD => $order],
        ]);
        if (!$publish || !$covered || $parentRequestId === '') {
            return null;
        }
        $payload['result']['rechat_parent_request_id'] = $parentRequestId;

        return ActionReceipt::mark($payload);
    }

    /**
     * Copies the offered Wait row with the effective summary and description, or leaves it out.
     *
     * Text that still equals the built-in action is left as it is, so an empty store does not
     * change the row. The action name stays wait_here. A null policy, or enabled false, removes
     * only that row. Follow, Release, Sit and Sleep are copied unchanged.
     *
     * @param list<array<string, mixed>> $rows
     * @param array{enabled: bool, summary: string, description: string}|null $policy
     * @return list<array<string, mixed>>
     */
    public static function rowsForOffer(array $rows, ?array $policy): array
    {
        $offered = [];
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['name'] ?? null) !== self::ACTION) {
                $offered[] = $row;
                continue;
            }
            if ($policy === null || $policy['enabled'] !== true) {
                continue;
            }
            $offered[] = self::withPolicy($row, $policy);
        }

        return $offered;
    }

    /**
     * Copies the offered Go To Sleep row with the effective summary and description, or leaves it out.
     *
     * Text that still equals the built-in action is left as it is, so an empty store does not
     * change the row. The action name stays go_to_sleep. A null policy, or enabled false, removes
     * only that row. Follow, Wait, Release and Sit are copied unchanged.
     *
     * @param list<array<string, mixed>> $rows
     * @param array{enabled: bool, summary: string, description: string}|null $policy
     * @return list<array<string, mixed>>
     */
    public static function sleepRowsForOffer(array $rows, ?array $policy): array
    {
        $offered = [];
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['name'] ?? null) !== self::SLEEP_ACTION) {
                $offered[] = $row;
                continue;
            }
            if ($policy === null || $policy['enabled'] !== true) {
                continue;
            }
            $offered[] = self::withPolicy($row, $policy);
        }

        return $offered;
    }

    /**
     * Copies one offered Wait or Sleep row with the effective summary and description.
     *
     * The action name is the wire name and is left alone. The catalog label is not copied here.
     *
     * @param array<string, mixed> $action
     * @param array{enabled: bool, summary: string, description: string} $policy
     * @return array<string, mixed>
     */
    public static function withPolicy(array $action, array $policy): array
    {
        $name = is_string($action['name'] ?? null) ? $action['name'] : '';
        $builtin = null;
        foreach ([...self::ACTIONS, ...self::SEAT_ACTIONS, ...self::SLEEP_ACTIONS] as $row) {
            if (($row['name'] ?? null) === $name) {
                $builtin = $row;
                break;
            }
        }
        if ($builtin === null) {
            return $action;
        }
        if ($policy['summary'] !== $builtin['summary']) {
            $action['summary'] = $policy['summary'];
        }
        if ($policy['description'] !== $builtin['description']) {
            $action['description'] = $policy['description'];
        }

        return $action;
    }

    /**
     * In-game seconds for a held order, or null for Release, Sit, Sleep and any other name.
     */
    public static function cooldownSeconds(string $action): ?int
    {
        $default = self::HOLDS[$action]['seconds'] ?? null;

        return $default === null ? null : ActionEligibility::cooldownSeconds($action, $default);
    }

    /**
     * Donor function for a held order, or null when that order has no hold.
     */
    public static function donorName(string $action): ?string
    {
        return self::HOLDS[$action]['donor'] ?? null;
    }

    /**
     * The issued-table action for a published follow or wait verb, or null for any other verb.
     */
    public static function heldActionForVerb(mixed $verb): ?string
    {
        if (!is_string($verb)) {
            return null;
        }
        $action = array_search($verb, self::VERBS, true);
        if (!is_string($action) || !isset(self::HOLDS[$action])) {
            return null;
        }

        return $action;
    }

    /**
     * Whether this actor is still inside the hold that started when this order was published.
     *
     * $issuedGamets is that publication's line gamets. A later one is ignored: a save or load
     * drops it, and until then it is not a past issue. The comparison is the donor's:
     * both converted seconds must be positive, and their difference must be under $seconds.
     * Another action's row does not count. Receipts do not either.
     */
    public static function holding(int $nowGamets, int $issuedGamets, int $seconds): bool
    {
        if ($nowGamets <= 0 || $issuedGamets > $nowGamets || $seconds < 1) {
            return false;
        }
        $now = ComeCloserAction::inGameSeconds($nowGamets);
        $then = ComeCloserAction::inGameSeconds($issuedGamets);
        if ($now <= 0 || $then <= 0) {
            return false;
        }

        return ($now - $then) < $seconds;
    }

    /**
     * Held orders still inside their own duration. One read covers Follow and Wait.
     *
     * Release, Sit and Sleep are never returned. An empty list means both held orders may be listed.
     * The publication checks the chosen order again under the dialogue lock.
     *
     * @return list<string>
     */
    public static function withheld(string $playthroughId, int $characterId, int $gamets): array
    {
        $issued = ComeCloserIssuedDAO::latestGametsForActions(
            $playthroughId,
            $characterId,
            $gamets,
            array_keys(self::HOLDS)
        );
        $withheld = [];
        foreach (self::HOLDS as $action => $hold) {
            $then = $issued[$action] ?? null;
            if ($then !== null && self::holding($gamets, $then, ActionEligibility::cooldownSeconds($action, $hold['seconds']))) {
                $withheld[] = $action;
            }
        }

        return $withheld;
    }

    /**
     * Records this published held order when the actor is clear, and reports whether it was recorded.
     *
     * Call it inside the playthrough dialogue lock, before the message is completed, so a
     * second publisher of the same playthrough sees the row. If completion then fails, the
     * caller's transaction drops the row with the message. A missing order, a cancelled
     * line, a direction-only line, Release, Sit, Sleep and a receipt must not call this.
     * Each action is claimed on its own, so Follow and Wait do not block each other.
     */
    public static function claimIssued(string $action, string $playthroughId, int $characterId, int $gamets): bool
    {
        $seconds = self::cooldownSeconds($action);
        if ($seconds === null) {
            return false;
        }
        $issued = ComeCloserIssuedDAO::latestGamets($playthroughId, $characterId, $gamets, $action);
        if ($issued !== null && self::holding($gamets, $issued, $seconds)) {
            return false;
        }
        ComeCloserIssuedDAO::record($playthroughId, $characterId, $gamets, $action);

        return true;
    }
}
