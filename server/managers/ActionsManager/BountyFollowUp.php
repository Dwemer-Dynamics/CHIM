<?php

/**
 * One guard comment after the first accepted Add Bounty or Pay Bounty receipt.
 *
 * Peer contract, additive. Older peers ignore unknown fields. This server adds no handshake capability.
 *
 * POST /api/v1/dialogue/action-receipt stays the existing body. Only a 200
 * {"type":"dialogue.action_receipt","status":"recorded","follow_up":1}
 * grants a follow-up. follow_up is the integer 1. It is omitted for duplicate, late, mismatch,
 * and for every outcome other than applied/bounty_added on add_bounty or applied/bounty_paid on
 * pay_bounty. It is also omitted unless that dialogue.action was produced by an original direct
 * player line (dialogue.input_mode standard or voice). A receipt whose stored request is
 * action_result grants nothing, so a follow-up cannot chain.
 *
 * The peer then POSTs the existing dialogue/observe route, in order after the receipt:
 * type dialogue.request, dialogue.input_mode action_result, dialogue.observation exactly
 * bounty_added or bounty_paid, action_message_id the same message, and the same chain_id,
 * session_id, playthrough_id, and routing.listener_rid as that receipt. The speaker is the player.
 * routing.target_mode is direct and routing.source is chim_nearest_npc. No rechat fields.
 * The observation is a reason token. This server replaces it with text from the stored typed result.
 * The text never says an item was taken. PayBountyAction::CONFISCATE_STOLEN_ITEMS is not evidence.
 *
 * That comment is one use. A second POST is action_result_replayed. A receipt older than
 * InspectAction::OBSERVATION_LIFETIME, measured from core_action_receipt.created_at, is refused.
 * A different chain, session, playthrough, owner, character, outcome, or reason is refused.
 * The stored dialogue.action request must still be that guard's original direct line. A comment
 * whose stored request is itself a follow-up, or whose line belongs to another owner, is refused.
 * dialogue/cancel and a load that changes the session use the existing observe admission.
 *
 * Pay is terminal: the reply has no actions and no rechat key. TTS is the existing action-result path.
 * Add may list only forgive_crime, add_bounty, pay_bounty, and arrest_player, and only when this
 * observe also carries a fresh guard_bounty plus integer 1 capability flags that pass the existing
 * faction and same-turn checks. The dialogue-action origin captured for that same owner must be
 * present. A null origin lists nothing and publishes no guard action or receipt. Those published
 * actions are ordinary marked dialogue.action messages. Their receipts do not get follow_up.
 * dialogue_actions: 1 and action_receipts: 1 on that add comment are what mark them. Pay ignores
 * those flags.
 *
 * The direct-line prefilter does not run for dialogue/observe. fenceAddComment reads those six
 * flags and guard_bounty from the original add body only after the receipt matches, and the router
 * removes them before a filter can change them. Pay and every other observe are left as sent.
 *
 * Inspect, surroundings, inventory, Soul Gaze, and every other receipt producer are unchanged.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\Entities\System\ActionReceipt as StoredActionReceipt;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Managers\CharacterManager\GuardBountyObservation;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\ReferenceField;
use Chim\Managers\ReferenceResolver\RuntimeId;
use DateTimeImmutable;
use InvalidArgumentException;

final class BountyFollowUp
{
    /** Guard choices an add comment may offer. Each still uses its existing eligibility gate. */
    public const GUARD_ACTIONS = [
        ForgiveCrimeAction::ACTION,
        AddBountyAction::ACTION,
        PayBountyAction::ACTION,
        ArrestPlayerAction::ACTION,
    ];

    /** Native reason token the peer sends as dialogue.observation. */
    public const REASON = [
        AddBountyAction::ACTION => 'bounty_added',
        PayBountyAction::ACTION => 'bounty_paid',
    ];

    /**
     * The comment contract for one follow-up action.
     *
     * Pay has neither an actions key nor a rechat key. Add names the only actions that may be listed.
     *
     * @return array{follow_up: string, actions?: list<string>}
     */
    public static function replyShape(string $action): array
    {
        if ($action === PayBountyAction::ACTION) {
            return ['follow_up' => PayBountyAction::followUp()];
        }
        if ($action === AddBountyAction::ACTION) {
            return ['follow_up' => AddBountyAction::followUp(), 'actions' => self::GUARD_ACTIONS];
        }

        return ['follow_up' => ''];
    }

    /**
     * True when a fresh add comment may offer guard actions for this owner.
     *
     * Pay's reply has no actions key, so that comment stays terminal. The origin is the
     * dialogue-action binding already captured for this request. A missing origin, or one
     * for another owner, offers nothing and therefore publishes no receipt.
     *
     * @param array<string, mixed>|null $origin
     */
    public static function offersFreshGuardActions(?array $origin, string $action, ?string $listenerRid): bool
    {
        return isset(self::replyShape($action)['actions'])
            && is_array($origin)
            && is_string($listenerRid)
            && $listenerRid !== ''
            && ($origin['owner_rid'] ?? null) === $listenerRid;
    }

    /**
     * True when this observe is the add comment that may carry a fresh guard offer.
     *
     * The observation token must still be present. A cleared body is not a new offer.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function capabilityOrigin(array $input): ?array
    {
        $line = self::line($input, false);
        if ($line === null) {
            return null;
        }

        return [
            'owner_rid' => $line['owner_rid'],
            'session_id' => $input['session_id'],
            'chain_id' => $input['chain_id'],
            'gamets' => $input['gamets'],
            'gametm' => $input['gametm'],
            'playthrough_id' => $input['playthrough_id'],
            'input_mode' => InspectAction::INPUT_MODE,
        ];
    }

    /**
     * The guard-bounty binding for an add comment, or null for every other turn.
     *
     * After the route removes dialogue.observation, the same routing still matches the binding
     * captured while the bounty_added token was present. A pay token never binds.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function guardBinding(array $input): ?array
    {
        $line = self::line($input, !array_key_exists('observation', is_array($input['dialogue'] ?? null) ? $input['dialogue'] : []));
        if ($line === null) {
            return null;
        }
        $binding = ['owner_rid' => $line['owner_rid'], 'input_mode' => InspectAction::INPUT_MODE];
        foreach (['playthrough_id', 'session_id', 'chain_id', 'gamets', 'gametm'] as $key) {
            $binding[$key] = $input[$key];
        }
        $binding['routing'] = $input['routing'];

        return $binding;
    }

    /**
     * True when the fenced bounty still belongs to the binding captured for this request.
     *
     * @param array<string, mixed>|null $binding
     * @param array<string, mixed> $input
     */
    public static function keepsGuardObservation(?array $binding, array $input): bool
    {
        if ($binding === null) {
            return false;
        }

        return GuardBountyObservation::binding($input) === $binding || self::guardBinding($input) === $binding;
    }

    /**
     * Fences the fresh guard offer on one receipt-bound add comment.
     *
     * Null for pay, for a comment that is not that receipt, and when the original body has none of
     * the six flags or guard_bounty. The returned body has those fields removed. Each integer 1
     * uses the same direct origin the request prefilter uses, or this comment's own line when that
     * direct origin is absent. No other capability is read.
     *
     * @param array<string, mixed> $input
     * @return array{
     *     body: array<string, mixed>,
     *     dialogue_actions: array<string, mixed>|null,
     *     action_receipts: array<string, mixed>|null,
     *     forgive_crime: array<string, mixed>|null,
     *     add_bounty: array<string, mixed>|null,
     *     pay_bounty: array<string, mixed>|null,
     *     arrest_player: array<string, mixed>|null,
     *     guard_binding: array<string, mixed>|null,
     *     guard_bounty: array<string, mixed>|null
     * }|null
     */
    public static function fenceAddComment(array $input, DateTimeImmutable $now): ?array
    {
        $followUp = self::capabilityOrigin($input);
        $token = is_array($input['dialogue'] ?? null) ? ($input['dialogue']['observation'] ?? null) : null;
        $bound = $followUp === null ? null : self::boundAction($input, $now, is_string($token) ? $token : null);
        if ($followUp === null || !is_array($bound) || ($bound['bounty_follow_up'] ?? null) !== AddBountyAction::ACTION) {
            return null;
        }

        $body = $input;
        $touched = false;
        $dialogueActions = self::offeredFlag($body, DialogueActions::CAPABILITY, DialogueActions::origin($body), $followUp, $touched);
        $actionReceipts = self::offeredFlag($body, ActionReceipt::CAPABILITY, ActionReceipt::origin($body), $followUp, $touched);
        $forgiveCrime = self::offeredFlag($body, ForgiveCrimeAction::CAPABILITY, ForgiveCrimeAction::origin($body), $followUp, $touched);
        $addBounty = self::offeredFlag($body, AddBountyAction::CAPABILITY, AddBountyAction::origin($body), $followUp, $touched);
        $payBounty = self::offeredFlag($body, PayBountyAction::CAPABILITY, PayBountyAction::origin($body), $followUp, $touched);
        $arrestPlayer = self::offeredFlag($body, ArrestPlayerAction::CAPABILITY, ArrestPlayerAction::origin($body), $followUp, $touched);
        $guardBinding = null;
        $guard = null;
        if (array_key_exists(GuardBountyObservation::FIELD, $body)) {
            $touched = true;
            $raw = $body[GuardBountyObservation::FIELD];
            if (!is_array($raw) || array_is_list($raw)) {
                throw new InvalidArgumentException('Invalid guard bounty observation shape.');
            }
            $guardBinding = GuardBountyObservation::binding($body) ?? self::guardBinding($body);
            $guard = GuardBountyObservation::validate($raw, $guardBinding);
            unset($body[GuardBountyObservation::FIELD]);
        }
        if (!$touched) {
            return null;
        }

        return [
            'body' => $body,
            'dialogue_actions' => $dialogueActions,
            'action_receipts' => $actionReceipts,
            'forgive_crime' => $forgiveCrime,
            'add_bounty' => $addBounty,
            'pay_bounty' => $payBounty,
            'arrest_player' => $arrestPlayer,
            'guard_binding' => $guardBinding,
            'guard_bounty' => $guard,
        ];
    }

    /**
     * Loads the add or pay dialogue.action this comment claims to answer.
     *
     * Null when the message is not that action, so inspect and the other producers continue.
     * False when it is that action and any receipt, identity, lifetime, token, or one-use check fails.
     * The stored request must still be that listener's original direct line. A chained follow-up,
     * or a receipt that line did not authorize, is refused here as well as at the grant.
     *
     * @param array<string, mixed> $input
     * @return array{bounty_follow_up: string, character_id: int, chain_id: string, bounty_text: string}|false|null
     */
    public static function boundAction(array $input, DateTimeImmutable $now, ?string $observation = null): array|false|null
    {
        $messageId = $input[InspectAction::MESSAGE_FIELD] ?? null;
        if (!is_int($messageId) || $messageId < 1 || ($input['dialogue']['input_mode'] ?? null) !== InspectAction::INPUT_MODE) {
            return null;
        }
        $message = QueuedMessage::findById($messageId);
        $payload = $message?->getPayload();
        $result = is_array($payload) && is_array($payload['result'] ?? null) ? $payload['result'] : null;
        $action = is_array($result) ? ($result['action'] ?? null) : null;
        if (!is_string($action) || !isset(self::REASON[$action])) {
            return null;
        }
        if ($message === null || !is_array($payload) || !is_array($result)) {
            return false;
        }
        $request = $message->getRequestPayload();
        $storedOrigin = is_array($request) ? DialogueActions::origin($request) : null;
        $routing = is_array($input['routing'] ?? null) ? $input['routing'] : [];
        $listener = RuntimeId::tryParse($routing['listener_rid'] ?? null);
        $chainId = is_string($payload['chain_id'] ?? null) ? $payload['chain_id'] : '';
        $receipt = StoredActionReceipt::find($messageId);
        $text = self::statement($action, $result);
        $created = is_array($receipt) ? $receipt['created_at'] : null;
        $age = $created instanceof DateTimeImmutable ? $now->getTimestamp() - $created->getTimestamp() : null;
        if ($message->getMessageType() !== DialogueActions::MESSAGE_TYPE
            || !in_array($message->getStatus(), [MessageStatus::Delivered, MessageStatus::Completed], true)
            || !is_array($request)
            || $listener === null
            || !is_array($storedOrigin)
            || ($storedOrigin['owner_rid'] ?? null) !== $listener->value
            || ($result['owner_rid'] ?? null) !== $listener->value
            || !is_int($result['character_id'] ?? null) || $result['character_id'] < 1
            || ($payload['chain_id'] ?? null) !== ($input['chain_id'] ?? null)
            || ($payload['session_id'] ?? null) !== ($input['session_id'] ?? null)
            || ($request['playthrough_id'] ?? null) !== ($input['playthrough_id'] ?? null)
            || !is_string($input['chain_id'] ?? null) || $input['chain_id'] === ''
            || $receipt === null
            || strtolower($receipt['chain_id']) !== strtolower((string) $input['chain_id'])
            || strtolower($receipt['session_id']) !== strtolower((string) ($input['session_id'] ?? ''))
            || strtolower($receipt['playthrough_id']) !== strtolower((string) ($input['playthrough_id'] ?? ''))
            || $receipt['owner_rid'] !== $listener->value
            || $receipt['character_id'] !== $result['character_id']
            || $receipt['action'] !== $action
            || $receipt['outcome'] !== 'applied'
            || $receipt['reason'] !== self::REASON[$action]
            || $observation !== self::REASON[$action]
            || $age === null || $age < 0 || $age > InspectAction::OBSERVATION_LIFETIME
            || $text === null
            || BoundObservation::alreadyReported($messageId, $chainId)) {
            return false;
        }

        return [
            'bounty_follow_up' => $action,
            'character_id' => $result['character_id'],
            'chain_id' => $chainId,
            'bounty_text' => $text,
        ];
    }

    /**
     * The server-owned sentence for the stored typed result, or null when that result cannot be stated.
     *
     * @param array<string, mixed> $result
     */
    public static function statement(string $action, array $result): ?string
    {
        if ($action === AddBountyAction::ACTION) {
            $bounty = $result[AddBountyAction::RESULT_FIELD] ?? null;
            if (!is_array($bounty) || self::hasOtherBounty($result, AddBountyAction::RESULT_FIELD)) {
                return null;
            }
            $crime = $bounty['crime_type'] ?? null;
            $amount = $bounty['amount'] ?? null;
            $violent = $bounty['violent'] ?? null;
            $faction = self::faction($bounty);
            $known = is_string($crime) && isset(AddBountyAction::POLICIES[$crime]) ? AddBountyAction::POLICIES[$crime] : null;
            $custom = $crime === AddBountyAction::CUSTOM && $violent === false
                && is_int($amount) && $amount >= 1 && $amount <= AddBountyAction::INT32_MAX;
            if ($faction === null || (!$custom && $known !== [$amount, $violent])) {
                return null;
            }
            $manner = $violent === true ? 'violent' : 'nonviolent';

            return 'You added ' . $amount . ' gold for ' . $crime . '. It was ' . $manner
                . '. The faction is ' . $faction['plugin'] . ' ' . $faction['rid'] . '.';
        }
        if ($action === PayBountyAction::ACTION) {
            $payment = $result[PayBountyAction::RESULT_FIELD] ?? null;
            if (!is_array($payment) || self::hasOtherBounty($result, PayBountyAction::RESULT_FIELD)) {
                return null;
            }
            $amount = $payment['amount'] ?? null;
            $faction = self::faction($payment);
            if ($faction === null || !is_int($amount) || $amount < 1 || $amount > PayBountyAction::INT32_MAX) {
                return null;
            }

            return 'The player paid ' . $amount . ' gold. The bounty here is now zero. The faction is '
                . $faction['plugin'] . ' ' . $faction['rid'] . '.';
        }

        return null;
    }

    /**
     * Binds one integer flag the way the request prefilter does, and removes it from the body.
     *
     * Absent flags are left untouched. A present value other than integer 1 removes the flag and
     * binds nothing.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $direct
     * @param array<string, mixed> $followUp
     * @return array<string, mixed>|null
     */
    private static function offeredFlag(array &$input, string $flag, ?array $direct, array $followUp, bool &$touched): ?array
    {
        if (!array_key_exists($flag, $input)) {
            return null;
        }
        $touched = true;
        $bound = $input[$flag] === 1 ? ($direct ?? $followUp) : null;
        unset($input[$flag]);

        return $bound;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{owner_rid: string}|null
     */
    private static function line(array $input, bool $allowClearedObservation): ?array
    {
        if (($input['type'] ?? null) !== 'dialogue.request'
            || isset($input['rechat_mode']) || isset($input['rechat_child_mode']) || isset($input['rechat_root'])) {
            return null;
        }
        $dialogue = $input['dialogue'] ?? null;
        $routing = $input['routing'] ?? null;
        if (!is_array($dialogue) || !is_array($routing) || ($routing['target_mode'] ?? null) !== 'direct'
            || ($routing['source'] ?? null) !== 'chim_nearest_npc'
            || ($dialogue['input_mode'] ?? null) !== InspectAction::INPUT_MODE
            || array_key_exists('text', $dialogue)) {
            return null;
        }
        if (array_key_exists('observation', $dialogue)) {
            if ($dialogue['observation'] !== self::REASON[AddBountyAction::ACTION]) {
                return null;
            }
        } elseif (!$allowClearedObservation) {
            return null;
        }
        foreach (['chain_id', 'session_id', 'playthrough_id'] as $key) {
            if (!is_string($input[$key] ?? null) || $input[$key] === '' || strlen($input[$key]) > 128) {
                return null;
            }
        }
        if (!is_int($input['gamets'] ?? null) || !is_int($input['gametm'] ?? null)) {
            return null;
        }
        $speaker = RuntimeId::tryParse(ReferenceField::readRid(
            $dialogue, 'speaker', 'speaker_rid', ActorReferenceResolver::REFERENCE_TYPE
        ))?->value;
        $owner = RuntimeId::tryParse(ReferenceField::readRid(
            $routing, 'listener', 'listener_rid', ActorReferenceResolver::REFERENCE_TYPE
        ))?->value;
        if ($speaker !== RuntimeId::PLAYER || $owner === null || $owner === RuntimeId::PLAYER || $owner === '00000000') {
            return null;
        }

        return ['owner_rid' => $owner];
    }

    /**
     * @param array<string, mixed> $detail
     * @return array{rid: string, plugin: string}|null
     */
    private static function faction(array $detail): ?array
    {
        $rid = $detail['faction_rid'] ?? null;
        $plugin = $detail['faction_plugin'] ?? null;
        if (!is_string($rid) || preg_match('/\A[0-9A-F]{8}\z/', $rid) !== 1 || $rid === '00000000' || str_starts_with($rid, 'FF')
            || !is_string($plugin) || $plugin === '' || strlen($plugin) > 255 || preg_match('/\A[\x20-\x7E]+\z/', $plugin) !== 1) {
            return null;
        }

        return ['rid' => $rid, 'plugin' => $plugin];
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function hasOtherBounty(array $result, string $field): bool
    {
        foreach ([AddBountyAction::RESULT_FIELD, PayBountyAction::RESULT_FIELD, ForgiveCrimeAction::RESULT_FIELD, ArrestPlayerAction::RESULT_FIELD] as $other) {
            if ($other !== $field && isset($result[$other])) {
                return true;
            }
        }

        return false;
    }
}
