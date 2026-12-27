<?php

/**
 * Binds the game's action-receipt offer and stores one terminal report for a marked dialogue.action.
 *
 * The game sends action_receipts: 1 on an original direct player line. The server holds that
 * offer off the body. A Director-scene actor may send the same integer with sleep_orders. The server later marks only a dialogue.action whose ActionDefinitions entry declares a
 * receipt shape, with action_receipt: 1. POST /api/v1/dialogue/action-receipt records what the game did with that message.
 * A known-spell report repeats the published spell and target. The stored row stays the shared receipt.
 * A narrator.action (NarratorActions) is marked when it is published. Its receipt names the player as owner_rid
 * (00000014) and character_id null, since a narrator is no NPC; every other action needs a character. An applied
 * narrator_teleport_npc is then written to the narrator NPC ledger and told to the moved NPC (NarratorNpcActions).
 * The report does not replay the action or write memory; only an applied narrator NPC move writes one context event.
 * A direct toast is marked like any flag action. A Rechat toast is marked by ToastAction::finishRechatToast() and its
 * receipt must still match that continuation's parent.
 * The first recorded add_bounty applied/bounty_added or pay_bounty applied/bounty_paid
 * from an original direct line adds the integer follow_up: 1. Every other body omits it.
 * That integer does not enqueue speech. The peer may post one dialogue/observe. See BountyFollowUp.
 * An applied receipt of a built-in whose follow_up metadata is on starts one full core turn for that NPC, so it
 * can act again on the result (ActionFollowUp). That turn needs no client change: it is an ordinary plugin turn.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ComeCloserIssuedDAO;
use Chim\Core\Entities\Base\AbstractQueuedMessage;
use Chim\Core\Entities\System\ActionReceipt as StoredActionReceipt;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\CoreActionCompletedEvent;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\ReferenceResolver\RuntimeId;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class ActionReceipt
{
    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'action_receipts';

    /** Top-level dialogue.action field. Integer 1 tells the game to report the outcome. */
    public const MESSAGE_FIELD = 'action_receipt';

    /** The receipt route's type field. */
    public const RESPONSE_TYPE = 'dialogue.action_receipt';

    /**
     * Additive peer field on a 200 recorded body. Integer 1 only.
     * Absent on duplicate, late, mismatch, and every outcome that is not a first accepted bounty.
     */
    public const FOLLOW_UP_FIELD = 'follow_up';

    /** The only value that grants one bounty follow-up. The peer must ignore every other value. */
    public const FOLLOW_UP_GRANTED = 1;

    /** Largest accepted POST body, in bytes. */
    public const MAX_BODY_BYTES = 2048;

    /** Outcomes the game may report. Each one is terminal. */
    public const OUTCOMES = ['applied', 'refused', 'cancelled', 'expired', 'failed', 'unknown'];


    /** A short machine code, not a sentence. Absent when the game has nothing more to say. */
    private const REASON_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /**
     * Core actions this slice marks and accepts, read from ActionDefinitions. Trade offers and plugin
     * actions are not included. This list replaces the old core_action_receipt action CHECK.
     *
     * @return list<string>
     */
    public static function actions(): array
    {
        return ActionDefinitions::receiptActions();
    }

    /**
     * Binds the original direct player line the same way a dialogue.action does.
     *
     * Null when this line cannot carry a marked action. The same fields are read again after
     * plugins run, so a rewritten line loses the offer.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Tells whether a resolved action is one complete result its ActionDefinitions receipt shape marks.
     *
     * A trade offer, a mixed field set, or any other action stays unmarked.
     *
     * @param array{action: string, fields: array<string, mixed>} $resolved
     */
    public static function covers(array $resolved): bool
    {
        $action = $resolved['action'];
        $fields = $resolved['fields'];
        if (!in_array($action, self::actions(), true) || isset($fields[ConfirmedTrading::RESULT_FIELD])) {
            return false;
        }
        $definition = ActionDefinitions::forAction($action);
        $shape = $definition?->receipt;
        if ($shape === ActionDefinition::RECEIPT_FLAG) {
            return ActionReceiptShapes::flag($fields, (string) $definition->receiptField);
        }
        if ($shape === ActionDefinition::RECEIPT_COMPANION_ORDER) {
            return ActionReceiptShapes::companionOrder($action, $fields);
        }

        return is_array($shape) && is_callable($shape) && $shape($fields, $action) === true;
    }

    /**
     * Adds the integer mark the game reads. The payload is otherwise unchanged.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function mark(array $payload): array
    {
        $payload[self::MESSAGE_FIELD] = 1;

        return $payload;
    }

    /**
     * Stores the game's report, or refuses it, while the named playthrough is the active one.
     *
     * The active playthrough row is locked for the whole check, the same way dialogue admission is,
     * so a save or load waits. A second identical report is a duplicate and writes nothing. A different
     * report for the same message is a mismatch. The stored message is not changed.
     * follow_up is decided here, inside the playthrough lock, from the message already locked.
     * It adds no query. Only the first durable recorded row can carry it.
     *
     * @param array<string, mixed> $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function record(array $input, ?DateTimeImmutable $now = null): array
    {
        $receipt = self::parsed($input);
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $saved = Playthrough::withActivePlaythrough($receipt['playthrough_id'], static function () use ($receipt, $now): array {
            $message = StoredActionReceipt::lockMessage($receipt['action_message_id']);
            $decision = self::decision($message, $receipt, $now);
            if ($decision !== StoredActionReceipt::STORE) {
                return ['status' => $decision, 'follow_up' => false];
            }
            if (!Playthrough::companionCommentSessionMatches($receipt['playthrough_id'], $receipt['session_id'])) {
                return ['status' => StoredActionReceipt::LATE, 'follow_up' => false];
            }
            $stored = StoredActionReceipt::store(self::storedFields($receipt), $now);
            // A replay cannot create a second routine, even if the original was later disabled.
            if ($stored === StoredActionReceipt::RECORDED && isset(ScheduleAction::ACTIONS[$receipt['action']])) {
                ScheduleAction::confirm($receipt, $message->getPayload()['result'] ?? []);
            }
            // An Ask that ended without running the action gives back the hold its publication claimed.
            $hold = ActionEligibility::cooldownOwner($receipt['action']);
            $gamets = $message->getRequestPayload()['gamets'] ?? null;
            if ($stored === StoredActionReceipt::RECORDED && $hold !== null && is_int($gamets) && $receipt['character_id'] !== null
                && in_array($receipt['outcome'], ['cancelled', 'expired'], true)
                && isset($message->getPayload()['result']['confirm'])) {
                ComeCloserIssuedDAO::release($receipt['playthrough_id'], $receipt['character_id'], $gamets, $hold);
            }

            return [
                'status' => $stored,
                'follow_up' => $stored === StoredActionReceipt::RECORDED && self::grantsFollowUp($message, $receipt),
                // The request of the action's line, for the follow-up turn decided after this transaction (ActionFollowUp).
                'follow_up_request' => $stored === StoredActionReceipt::RECORDED && $receipt['outcome'] === 'applied'
                    ? $message?->getRequestPayload() : null,
                // A confirmed NPC task is written after this transaction, never inside it.
                'task' => in_array($stored, [StoredActionReceipt::RECORDED, StoredActionReceipt::DUPLICATE], true)
                    ? NpcTaskAction::pendingCommit($message?->getPayload(), $receipt)
                    : null,
                'result' => self::publishedResult($message, $receipt['action']),
                // A narrator NPC move is written to its ledger and told to the NPC after this transaction.
                'narrator_move' => $stored === StoredActionReceipt::RECORDED && $receipt['action'] === NarratorActions::TELEPORT_NPC
                    ? $message?->getPayload() : null,
            ];
        }, serializeDialogue: true);
        if (($saved['outcome'] ?? null) !== Playthrough::ACCEPTED) {
            return ['status' => 409, 'body' => ['error' => 'inactive_playthrough']];
        }
        $result = is_array($saved['result'] ?? null) ? $saved['result'] : ['status' => StoredActionReceipt::MISMATCH, 'follow_up' => false];
        $recorded = ($result['status'] ?? null) === StoredActionReceipt::RECORDED;
        if (is_array($result['task'] ?? null)) {
            NpcTaskAction::commit($result['task']);
        }
        if ($recorded && $receipt['outcome'] !== 'applied') {
            // The reply line no longer shows an action the game did not run (ContextManager::REPLY_ACTION).
            try {
                ContextEvent::dropReplyAction($receipt['origin_request_id'], $receipt['action_message_id']);
            } catch (\Throwable $exception) {
                \Chim\Lib\SoftFailure::log('ActionReceipt', 'Removing a reply action from history', $exception);
            }
        }
        if ($recorded && ActionFollowUp::grants($receipt, is_array($result['follow_up_request'] ?? null) ? $result['follow_up_request'] : null)) {
            // The NPC gets one more turn of its own, with its actions, once the floor is free (ActionFollowUp).
            ActionFollowUp::start($receipt, $result['follow_up_request']);
        }
        if ($recorded && is_array($result['narrator_move'] ?? null)) {
            NarratorNpcActions::afterReceipt($receipt, $result['narrator_move']);
        }
        if ($recorded) {
            // Plugins learn about the first stored receipt only, after it is committed.
            PluginHost::shared()->defer(Hooks::CORE_ACTION_COMPLETED, new CoreActionCompletedEvent(
                $receipt['action_message_id'], $receipt['playthrough_id'], $receipt['character_id'], $receipt['action'],
                $receipt['outcome'], $receipt['reason'], $result['result'] ?? [], $now->format(DATE_ATOM)
            ));
        }
        $body = match ($result['status'] ?? null) {
            StoredActionReceipt::RECORDED => ['type' => self::RESPONSE_TYPE, 'status' => 'recorded'],
            StoredActionReceipt::DUPLICATE => ['type' => self::RESPONSE_TYPE, 'status' => 'duplicate'],
            StoredActionReceipt::LATE => ['error' => 'action_receipt_late'],
            default => ['error' => 'action_receipt_mismatch'],
        };
        if ($recorded && ($result['follow_up'] ?? false) === true) {
            $body[self::FOLLOW_UP_FIELD] = self::FOLLOW_UP_GRANTED;
        }

        return [
            'status' => $recorded || ($result['status'] ?? null) === StoredActionReceipt::DUPLICATE ? 200 : 409,
            'body' => $body,
        ];
    }

    /**
     * Checks the posted object and returns the fields stored with a receipt.
     *
     * @param array<string, mixed> $input
     * @return array{action_message_id: int, origin_request_id: string, chain_id: string, session_id: string, playthrough_id: string, owner_rid: string, character_id: ?int, action: string, outcome: string, reason: ?string}
     */
    private static function parsed(array $input): array
    {
        $cast = ($input['action'] ?? null) === CastKnownSpellAction::ACTION;
        $allowed = [
            'action_message_id', 'origin_request_id', 'chain_id', 'session_id', 'playthrough_id',
            'owner_rid', 'character_id', 'action', 'outcome', 'reason',
        ];
        if ($cast) {
            // The published cast is checked against the locked message. These fields are not stored columns.
            $allowed = array_merge($allowed, ['anchor_kind', 'spell_rid', 'target_kind', 'target_rid']);
        }
        $required = array_values(array_filter(
            $allowed,
            static fn (string $field): bool => !in_array($field, ['reason', 'anchor_kind', 'spell_rid', 'target_kind', 'target_rid'], true)
        ));
        if (array_diff(array_keys($input), $allowed) !== [] || array_diff($required, array_keys($input)) !== []) {
            throw new InvalidArgumentException('The action receipt has unexpected or missing fields.');
        }
        $messageId = $input['action_message_id'];
        $characterId = $input['character_id'];
        $narrator = in_array($input['action'] ?? null, NarratorActions::ACTIONS, true);
        // A narrator action has no NPC: its receipt names no character and the player as owner, and nothing else does.
        if ($narrator !== ($characterId === null) || ($narrator && ($input['owner_rid'] ?? null) !== NarratorActions::PLAYER_RID)) {
            throw new InvalidArgumentException('The action receipt character does not match its action.');
        }
        $owner = RuntimeId::tryParse($input['owner_rid'] ?? null);
        $reason = null;
        if (array_key_exists('reason', $input)) {
            $reason = $input['reason'];
            if (!is_string($reason) || preg_match(self::REASON_PATTERN, $reason) !== 1) {
                throw new InvalidArgumentException('The action receipt reason must be a short code.');
            }
        }
        if (!is_int($messageId) || $messageId < 1
            || (!$narrator && (!is_int($characterId) || $characterId < 1 || $characterId > 2147483647))
            || $owner === null || !ActionDefinitions::acceptsReceipt($input['action'] ?? null)
            || !in_array($input['outcome'] ?? null, self::OUTCOMES, true)) {
            throw new InvalidArgumentException('The action receipt fields are not usable.');
        }
        if ($input['action'] === ToastAction::ACTION && $input['outcome'] === 'applied') {
            throw new InvalidArgumentException('A Toast dispatch cannot confirm animation completion.');
        }
        $selection = null;
        if ($cast) {
            $selection = CastKnownSpellAction::reportSelection($input);
            if ($selection === null || !is_string($input['outcome'])
                || !CastKnownSpellAction::acceptsReport($selection, $input['outcome'], $reason)) {
                throw new InvalidArgumentException('A known-spell receipt must name the published cast and a closed outcome.');
            }
        }

        $parsed = [
            'action_message_id' => $messageId,
            'origin_request_id' => self::uuid($input['origin_request_id'] ?? null, 'origin_request_id'),
            'chain_id' => self::uuid($input['chain_id'] ?? null, 'chain_id'),
            'session_id' => self::uuid($input['session_id'] ?? null, 'session_id'),
            'playthrough_id' => self::uuid($input['playthrough_id'] ?? null, 'playthrough_id'),
            'owner_rid' => $owner->value,
            'character_id' => $characterId,
            'action' => $input['action'],
            'outcome' => $input['outcome'],
            'reason' => $reason,
        ];
        if ($selection !== null) {
            $parsed['cast_selection'] = $selection;
        }

        return $parsed;
    }

    /**
     * Returns the columns this receipt stores. The known-spell selection stays on the queued message.
     *
     * @param array<string, mixed> $receipt
     * @return array{action_message_id: int, origin_request_id: string, chain_id: string, session_id: string, playthrough_id: string, owner_rid: string, character_id: ?int, action: string, outcome: string, reason: ?string}
     */
    private static function storedFields(array $receipt): array
    {
        unset($receipt['cast_selection']);

        return $receipt;
    }

    /**
     * Returns the action's own result field of the published message, keyed by its name, or [] when it has none.
     *
     * @return array<string, mixed>
     */
    private static function publishedResult(?AbstractQueuedMessage $message, string $action): array
    {
        $field = ActionDefinitions::forAction($action)?->receiptField;
        $result = $message?->getPayload()['result'] ?? null;

        return $field !== null && is_array($result) && array_key_exists($field, $result) ? [$field => $result[$field]] : [];
    }

    /**
     * Compares the report with the queued message. STORE means it may be written.
     *
     * Delivered is the state after the game fetched the message. Completed is still accepted while
     * the message has not expired, because a fetch reads that payload and only then marks it delivered.
     */
    private static function decision(?AbstractQueuedMessage $message, array $receipt, DateTimeImmutable $now): string
    {
        if ($message === null) {
            return StoredActionReceipt::MISMATCH;
        }
        $status = $message->getStatus();
        // A message the game cannot have fetched, or a completed one the fetch would expire, is late.
        if (in_array($status, [MessageStatus::Pending, MessageStatus::Cancelled, MessageStatus::Expired], true)
            || ($status === MessageStatus::Completed && $message->isExpiredAt($now))) {
            return StoredActionReceipt::LATE;
        }
        $payload = $message->getPayload();
        $request = $message->getRequestPayload();
        $result = is_array($payload) && is_array($payload['result'] ?? null) ? $payload['result'] : null;
        if (in_array($receipt['action'], NarratorActions::ACTIONS, true)) {
            return self::narratorDecision($message, $payload, $request, $result, $receipt);
        }
        if (!is_array($payload) || !is_array($result) || !is_array($request)
            || $message->getMessageType() !== DialogueActions::MESSAGE_TYPE
            || ($payload[self::MESSAGE_FIELD] ?? null) !== 1
            || ($payload['origin_request_id'] ?? null) !== $receipt['origin_request_id']
            || $message->getRequestId() !== $receipt['origin_request_id']
            || ($payload['chain_id'] ?? null) !== $receipt['chain_id']
            || ($payload['session_id'] ?? null) !== $receipt['session_id']
            || ($request['playthrough_id'] ?? null) !== $receipt['playthrough_id']
            || ($result['kind'] ?? null) !== 'npc_action'
            || ($result['action'] ?? null) !== $receipt['action']
            || ($result['owner_rid'] ?? null) !== $receipt['owner_rid']
            || ($result['character_id'] ?? null) !== $receipt['character_id']
            || !ActionDefinitions::acceptsReceipt($receipt['action'])
            || !in_array($status, [MessageStatus::Delivered, MessageStatus::Completed], true)) {
            return StoredActionReceipt::MISMATCH;
        }
        // A direct toast carries no Rechat parent. A Rechat toast must name the parent its continuation was admitted for.
        $rechatToast = ($request['type'] ?? null) === 'dialogue.rechat';
        if ($receipt['action'] === ToastAction::ACTION
            && (($result[ToastAction::RESULT_FIELD] ?? null) !== true
                || (!$rechatToast && array_key_exists('rechat_parent_request_id', $result))
                || ($rechatToast && (ToastAction::rechatOffer($request) !== true
                    || !is_string($request['parent_request_id'] ?? null) || $request['parent_request_id'] === ''
                    || ($result['rechat_parent_request_id'] ?? null) !== $request['parent_request_id'])))) {
            return StoredActionReceipt::MISMATCH;
        }
        if ($receipt['action'] === CastKnownSpellAction::ACTION) {
            $storedCast = CastKnownSpellAction::published($result[CastKnownSpellAction::RESULT_FIELD] ?? null);
            $reportedCast = $receipt['cast_selection'] ?? null;
            if ($storedCast === null || !is_array($reportedCast) || !CastKnownSpellAction::sameSelection($storedCast, $reportedCast)) {
                return StoredActionReceipt::MISMATCH;
            }
        }

        return StoredActionReceipt::STORE;
    }

    /**
     * Compares a narrator action report with its delivered narrator.action message. STORE means it may be written.
     *
     * The message must be the published, marked narrator action of that generate operation (chain_id) and session,
     * still well formed, naming the same action and the player as owner.
     *
     * @param array<string, mixed>|null $payload
     * @param array<string, mixed>|null $request
     * @param array<string, mixed>|null $result
     * @param array<string, mixed> $receipt
     */
    private static function narratorDecision(AbstractQueuedMessage $message, mixed $payload, mixed $request, mixed $result, array $receipt): string
    {
        if (!is_array($payload) || !is_array($result) || !is_array($request)
            || $message->getMessageType() !== NarratorActions::MESSAGE_TYPE
            || ($payload['type'] ?? null) !== NarratorActions::MESSAGE_TYPE
            || ($payload[self::MESSAGE_FIELD] ?? null) !== 1
            || ($payload['origin_request_id'] ?? null) !== $receipt['origin_request_id']
            || $message->getRequestId() !== $receipt['origin_request_id']
            || ($payload['chain_id'] ?? null) !== $receipt['chain_id']
            || ($request['operation_id'] ?? null) !== $receipt['chain_id']
            || ($payload['session_id'] ?? null) !== $receipt['session_id']
            || ($request['session_id'] ?? null) !== $receipt['session_id']
            || ($request['playthrough_id'] ?? null) !== $receipt['playthrough_id']
            || ($result['action'] ?? null) !== $receipt['action']
            || $receipt['owner_rid'] !== NarratorActions::PLAYER_RID
            || $receipt['character_id'] !== null
            || !NarratorActions::published($result)) {
            return StoredActionReceipt::MISMATCH;
        }

        return StoredActionReceipt::STORE;
    }

    /**
     * True only for the first durable bounty receipt that came from an original direct guard line.
     *
     * The stored request must still be a direct player line (standard or voice). An action_result
     * request is a follow-up itself, so its receipt grants nothing and the depth stays at one.
     *
     * @param array{action: string, outcome: string, reason: ?string, owner_rid: string} $receipt
     */
    private static function grantsFollowUp(?AbstractQueuedMessage $message, array $receipt): bool
    {
        $granted = ($receipt['action'] === AddBountyAction::ACTION && $receipt['outcome'] === 'applied' && $receipt['reason'] === 'bounty_added')
            || ($receipt['action'] === PayBountyAction::ACTION && $receipt['outcome'] === 'applied' && $receipt['reason'] === 'bounty_paid');
        if (!$granted || $message === null) {
            return false;
        }
        $request = $message->getRequestPayload();
        $mode = is_array($request) ? ($request['dialogue']['input_mode'] ?? null) : null;
        if (!is_array($request) || !in_array($mode, ['standard', 'voice'], true) || $mode === InspectAction::INPUT_MODE) {
            return false;
        }
        $origin = DialogueActions::origin($request);

        return is_array($origin) && ($origin['owner_rid'] ?? null) === $receipt['owner_rid'];
    }

    /**
     * Returns one canonical request UUID.
     */
    private static function uuid(mixed $value, string $field): string
    {
        $uuid = is_string($value) ? strtolower(trim($value)) : '';
        if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
            throw new InvalidArgumentException("The {$field} field must be a UUID.");
        }

        return $uuid;
    }
}
