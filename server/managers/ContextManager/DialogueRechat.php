<?php

/** Validates playback receipts and selects the next responder of one open dialogue exchange. */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\DialogueRequest;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Drivers\Llm\ModelSlot;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Closure;
use RuntimeException;
use Chim\Managers\MessageHandler\Message\MessageRequest;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\ReferenceResolution;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use DateTimeImmutable;
use InvalidArgumentException;

final class DialogueRechat
{
    public const MAX_SEGMENTS = 8;
    /** A line of the latest reply is still to be sealed, delivered or reported. */
    public const REPLY_WAITING = 'waiting';
    /** Every sealed line of the latest reply was qualified and reported as played (started, see reply()). */
    public const REPLY_PLAYED = 'played';
    /** The latest reply can never qualify, so its exchange ends. */
    public const REPLY_FAILED = 'failed';
    private const MAX_AUDIENCE = 8;
    /** Most NPCs the player can choose for one group conversation. */
    private const MAX_ROSTER = 3;
    /** Follow-ups allowed when the plugin does not send rechat_max_turns. */
    private const DEFAULT_MAX_TURNS = 2;
    private const MAX_TURNS_SETTING = 1000;
    /** Distance bands, in game units from the player at the root line: nearer bands answer first. */
    private const HEARER_BANDS = [300.0, 699.0];
    /**
     * How long an open exchange keeps the floor after its newest turn was asked for. A follow-up is asked for when the
     * previous reply's last line starts, so live turns are far closer together; an exchange the game left behind
     * without closing it stops holding the floor after this.
     */
    public const FLOOR_HOLD_SECONDS = 90;

    /** The orders a stored exchange can have; random is never stored. */
    public const STORED_MODES = ['tight', 'conversational', 'group'];
    /** The rechat_mode values the game may send with a root line. */
    public const REQUESTED_MODES = [...self::STORED_MODES, 'random'];

    /**
     * Returns the mode stored with a new exchange: the game's own, or the dialogue.rechat.mode policy.
     *
     * game (or an unknown value) keeps the game's tight, conversational or group choice; random, from either the
     * policy or the game, picks tight, conversational or group once here, so every follow-up of the exchange keeps
     * the same order.
     */
    public static function effectiveMode(string $requested, string $configured): string
    {
        $mode = in_array($configured, self::REQUESTED_MODES, true) ? $configured : $requested;

        return $mode === 'random' ? self::STORED_MODES[random_int(0, count(self::STORED_MODES) - 1)] : $mode;
    }

    /** Validates the follow-up cap the plugin sent; 0 means no limit. */
    public static function maxTurns(mixed $input): int
    {
        if ($input === null) {
            return self::DEFAULT_MAX_TURNS;
        }
        if (!is_int($input) || $input < 0 || $input > self::MAX_TURNS_SETTING) {
            throw new InvalidArgumentException('Invalid Rechat turn limit.');
        }

        return $input;
    }

    /**
     * True once a follow-up with this ordinal is the last one the exchange allows.
     *
     * The game's rechat_max_turns is a hard maximum on its own; a profile budget stored with the root
     * (see DialogueRechatPolicy) can only end the exchange sooner. The root line has ordinal 0.
     */
    public static function isLastTurn(array $root, mixed $ordinal): bool
    {
        if (!is_int($ordinal)) {
            return false;
        }
        $max = $root['request_payload']['rechat_max_turns'] ?? self::maxTurns(null);
        if (is_int($max) && $max > 0 && $ordinal >= $max) {
            return true;
        }
        $budget = DialogueRechatPolicy::budget($root);

        return $budget !== null && $ordinal >= $budget;
    }

    /** Returns the root request's validated conversation_id, which every follow-up of the exchange inherits, or null. */
    public static function conversationId(array $root): ?string
    {
        $conversationId = $root['request_payload']['conversation_id'] ?? null;

        return DialogueContextRequest::isConversationId($conversationId) ? $conversationId : null;
    }

    /**
     * Returns the audience stored on this request or its Rechat root, including after the exchange has closed.
     *
     * @return array<string, int>|null
     */
    public static function persistedAudience(string $requestId): ?array
    {
        $request = DialogueRequest::findByRequestId($requestId);
        $payload = $request?->getRequestPayload();
        $rootId = is_array($payload) ? ($payload['rechat_root'] ?? null) : null;
        if (!isset($payload['rechat_roster']) && is_string($rootId) && $rootId !== '' && $rootId !== $requestId) {
            $payload = DialogueRequest::findByRequestId($rootId)?->getRequestPayload();
        }
        $audience = is_array($payload) ? ($payload['rechat_audience'] ?? null) : null;

        return is_array($audience) ? $audience : null;
    }

    /** Canonicalizes a short list of exact RID and registered character ID pairs. */
    public static function audience(mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > self::MAX_AUDIENCE) {
            throw new InvalidArgumentException('Invalid Rechat audience.');
        }
        $actors = [];
        foreach ($input as $actor) {
            $rid = RuntimeId::tryParse(is_array($actor) ? ($actor['rid'] ?? null) : null);
            $id = is_array($actor) ? ($actor['character_id'] ?? null) : null;
            if ($rid === null || $rid->isPlayer() || !is_int($id) || $id <= 0 || isset($actors[$rid->value]) || in_array($id, $actors, true)) {
                throw new InvalidArgumentException('Invalid Rechat actor identity.');
            }
            $actors[$rid->value] = $id;
        }
        ksort($actors, SORT_STRING);

        return $actors;
    }

    /**
     * Canonicalizes the group conversation the player chose: two to three pairs, or up to six with Multichat,
     * including the NPC answering the player line. Only these NPCs may follow up; who hears stays the audience.
     *
     * @param array<string, int> $audience The root line's canonical audience.
     * @param string $listenerRid The NPC answering the player line.
     * @return array<string, int>
     */
    public static function roster(mixed $input, array $audience, string $listenerRid, bool $multichat = false): array
    {
        $roster = self::audience($input);
        if (count($roster) < 2 || count($roster) > ($multichat ? 6 : self::MAX_ROSTER) || !isset($roster[$listenerRid])
            || array_intersect_assoc($roster, $audience) !== $roster) {
            throw new InvalidArgumentException('Invalid Rechat roster.');
        }

        return $roster;
    }

    /** Resolves the current actor and requires the same active NPC registration. */
    public static function resolve(string $rid, int $id): ?ReferenceResolution
    {
        $actor = RuntimeReferenceResolver::createDefault()->resolve(ActorReferenceResolver::REFERENCE_TYPE, $rid);

        return $actor->isResolved() && $actor->stableId === $id && (Npc::findActivation($id)['active'] ?? false)
            ? $actor : null;
    }

    /** Select the queue from validated client identity, never from an arbitrary scope on the wire. */
    public static function scope(array $input, bool $cast = false): string {
        if (!isset($input['multichat'], $input['conversation_id'])) {
            return 'player';
        }

        return ($cast ? 'cast:' : 'player:') . $input['conversation_id'];
    }

    /**
     * Reserve one model call across dynamic and scripted conversations, outside the short dialogue transaction.
     * The caller releases in finally. Disconnecting also releases the session lock after a worker exits.
     */
    public static function acquireGeneration(array $input, Closure $cancelled, bool $playerPriority = false, bool $wait = true): ?Closure {
        if (!isset($input['multichat'], $input['conversation_id'])) {
            return null;
        }
        $worker = 'multichat:' . $input['playthrough_id'];
        $limit = ($input['generations'] ?? 2) === 1 ? 1 : 2;
        // Let the player reach the model queue even during an ambient turn. Keep one turn per lane.
        if ($limit === 1 && ModelSlot::enabled()) {
            $first = $limit = $playerPriority ? 1 : 2;
        } else {
            $first = $playerPriority ? 1 : $limit;
        }
        // Idle pairs may wait through several player turns. The scene cancellation check owns their expiry.
        $deadline = hrtime(true) + (60_000_000_000);
        do {
            if ($cancelled()) {
                throw new GenerationCancelled('Conversation ended while waiting to speak.');
            }
            for ($slot = $first; $slot <= $limit; ++$slot) {
                if (!WorkerUnit::tryLock($worker, $slot)) {
                    continue;
                }
                $release = static function () use ($worker, $slot): void {
                    WorkerUnit::unlock($worker, $slot);
                };
                // Check after admission, with the prompt ready. Never hold a slot while the player is speaking.
                try {
                    if (!isset($input['background_socket'], $input['session_id'])
                        || !DialogueRequest::playerTurnBusy($input['playthrough_id'], $input['session_id'])) {
                        return $release;
                    }
                } catch (\Throwable $error) {
                    $release();
                    throw $error;
                }
                $release();
            }
            // A receipt must not block the ordered game transport behind a busy model slot.
            if (!$wait) {
                return null;
            }
            usleep(isset($input['background_socket']) ? 150000 : 50000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException('Timed out waiting for a conversation generation slot.');
    }

    /** Check the original load and socket outside the dialogue lock, before spending or publishing. */
    public static function backgroundCurrent(array $input): bool {
        if (!isset($input['background_socket'])) {
            return true;
        }
        if (self::root($input) === null) {
            return false;
        }
        try {
            $game = GameRpcClient::fromConfig(require __DIR__ . '/../../config/config.inc.php');
            $reply = $game->exchange('game.socket.current', [], 150, $input['background_socket']);

            return ($reply['result']['current'] ?? false) === true;
        } catch (GameRpcException) {
            return false;
        }
    }

    /** A broken connection can lose the game's cancel. Check the previous sockets outside the dialogue lock. */
    public static function retireDisconnected(): void {
        $active = Playthrough::findActiveSession();
        if ($active === null) {
            return;
        }
        $playthrough = $active['playthrough_id'];
        foreach (DialogueRequest::openRechatChains($playthrough) as $chain) {
            $root = DialogueRequest::openRechat($chain);
            $socket = $root['request_payload']['background_socket'] ?? null;
            if (!is_string($socket)) {
                continue;
            }
            try {
                $game = GameRpcClient::fromConfig(require __DIR__ . '/../../config/config.inc.php');
                $check = $game->exchange('game.socket.current', [], 150, $socket);
            } catch (GameRpcException) {
                // A transient broker error is not evidence that a different socket is current.
                continue;
            }
            if (($check['result']['current'] ?? null) !== false) {
                continue;
            }
            Playthrough::withActivePlaythrough($playthrough, static function () use ($root, $chain): void {
                if ((DialogueRequest::openRechat($chain)['request_id'] ?? null) === $root['request_id']) {
                    self::retireBackground($root);
                }
            }, serializeDialogue: true);
        }
    }

    /** Only under the dialogue lock. A discarded cast cannot confirm even a previously fetched segment. */
    public static function retireBackground(array $root): void {
        if (!isset($root['request_payload']['background_socket'])) {
            return;
        }
        DialogueRequest::setRechatOpen($root['request_id'], false);
        MessageHandler::createDefault()->cancelInScopes(
            [self::scope($root['request_payload'], true)], DialogueRequest::findRequestIdsByChain($root['chain_id'])
        );
        ContextManager::createDefault()->cancelPendingDialogueForChain($root['chain_id']);
    }

    /** Matches the exact chain and refuses stale client sessions. */
    public static function root(array $input): ?array
    {
        $root = DialogueRequest::openRechat($input['chain_id'] ?? null);

        if (isset($root['conversation_id'])) {
            $latest = DialogueRequest::latestInChain($root['chain_id']);
            if ($latest === null || time() - $latest->getTimestamp() >= self::FLOOR_HOLD_SECONDS) {
                return null;
            }
        }

        return $root !== null
            && $root['chain_id'] === ($input['chain_id'] ?? null)
            && $root['request_payload']['playthrough_id'] === $input['playthrough_id']
            && $root['request_payload']['session_id'] === ($input['session_id'] ?? null)
            ? $root : null;
    }

    /** Retire the previous turn of this conversation. Load cleanup is handled separately. */
    public static function replace(?string $conversation): void
    {
        $root = DialogueRequest::openRechat(conversation: $conversation);
        if ($root !== null) {
            DialogueRequest::setRechatOpen($root['request_id'], false);
        }
    }

    /** Closes a matched chain or the unnamed legacy slot. */
    public static function close(?array $input = null): void
    {
        $root = $input === null ? DialogueRequest::openRechat() : self::root($input);
        if ($root !== null) {
            DialogueRequest::setRechatOpen($root['request_id'], false);
        }
    }

    /** Only the player's own exchange takes the floor from unrelated comments and greetings. */
    public static function holdsFloor(string $playthroughId, DateTimeImmutable $now): bool
    {
        DialogueRequest::pruneRechat($now->modify('-' . self::FLOOR_HOLD_SECONDS . ' seconds'));
        foreach (DialogueRequest::openRechatChains($playthroughId) as $chain) {
            if (isset(DialogueRequest::openRechat($chain)['request_payload']['background_socket'])) {
                continue;
            }
            $latest = DialogueRequest::latestInChain($chain);
            if ($latest !== null && $now->getTimestamp() - $latest->getTimestamp() < self::FLOOR_HOLD_SECONDS) {
                return true;
            }
        }

        return false;
    }

    /** Verifies that the report names this exchange's exact delivered NPC segment. */
    public static function receiptSegment(array $input, array $root): ?array
    {
        $requestId = $input['request_id'] ?? null;
        if (!is_string($requestId) || preg_match(MessageRequest::REQUEST_ID_PATTERN, $requestId) !== 1) {
            return null;
        }
        $request = DialogueRequest::findByRequestId($requestId);
        if ($request === null || ($requestId !== $root['request_id']
            && ($request->getRequestPayload()['rechat_root'] ?? null) !== $root['request_id'])) {
            return null;
        }
        foreach (DialogueRequest::rechatSegments($requestId, $input['playthrough_id'], self::MAX_SEGMENTS + 1) as $row) {
            if ((int) $row['id'] === $input['message_id']) {
                return self::checkedPayload($row, $input, $request);
            }
        }

        return null;
    }

    /**
     * Reads the latest reply of the exchange, named by parent_request_id, and tells whether every line of it was played.
     *
     * Its "state" is REPLY_WAITING while a line of it is still to be sealed, delivered
     * or reported; REPLY_PLAYED once every sealed line was qualified and reported
     * played; REPLY_FAILED when it can never qualify, so the exchange should close.
     * A "played" report is the game's spoken receipt, sent when the line starts
     * (or when it is shown without audio), not when its audio ends. Pass the
     * result to next() so the reply is not read twice.
     *
     * @return array{state: string, parent?: DialogueRequest, children?: array, lines?: list<string>, addresses?: array<int, string>, target?: ?string, hearers?: array<string, int>}
     */
    public static function reply(array $input, array $root): array
    {
        return self::parentReply($input, $root);
    }

    /**
     * Returns the delivered parent batch and deterministic next actor, if every segment qualifies.
     *
     * @param array|null $reply What reply() returned for the same input and root under the same lock, or null to read it here.
     */
    public static function next(array $input, array $root, ?array $reply = null): ?array
    {
        // Only the first NPC that qualifies is resolved, as before eligible() existed.
        $turn = self::eligible($input, $root, $reply, 1);
        if ($turn === null || $turn['actors'] === []) {
            return null;
        }

        return ['actor' => $turn['actors'][0]] + $turn;
    }

    /**
     * Returns the NPCs that may take the next turn, in the order next() tries them, with the parent batch.
     *
     * The first actor is the one next() picks. The list is empty when nobody qualifies, and the result is null
     * when the reply cannot be answered at all: not every line played, the conversation ended, the last turn,
     * a follow-up ending spoken to the player, or an answered NPC that is gone or excluded. Resolving stops
     * after $limit actors; with $only, only that RID is considered, so the list holds it or nothing.
     *
     * @param array|null $reply What reply() returned for the same input and root under the same lock, or null to read it here.
     * @return array{actors: list<ReferenceResolution>, speaker_rid: ?string, speaker_id: ?int, lines: list<string>, ordinal: int}|null
     */
    public static function eligible(array $input, array $root, ?array $reply = null, int $limit = self::MAX_AUDIENCE, ?string $only = null): ?array
    {
        // Follow-ups carry the NPC's speech. Keep the player's original limit even for a refreshed group.
        $speech = $root['request_payload']['dialogue'][PlayerLineDelivery::SPEECH_MODE_FIELD] ?? null;
        if ($speech === 'whisper') {
            return null;
        }
        $reply ??= self::parentReply($input, $root);
        if ($reply['state'] !== self::REPLY_PLAYED || ($reply['ends_conversation'] ?? false) || self::isLastTurn($root, count($reply['children']))) {
            return null;
        }
        $parent = $reply['parent'];
        $address = $reply['addresses'][array_key_last($reply['addresses'])];
        // A follow-up that ends spoken to the player leaves the next word to the player.
        if ($reply['children'] !== [] && $address === RuntimeId::PLAYER) {
            return null;
        }
        $roster = $parent->getRequestPayload()['rechat_roster'] ?? null;
        $hearers = is_array($roster) ? array_intersect_assoc($reply['hearers'], $roster) : self::answerers($reply['hearers'], $root);
        $mode = $root['request_payload']['rechat_mode'];
        $distances = $mode === 'tight' && $speech !== 'close' ? [] : self::distances($root);
        if ($speech === 'close') {
            // The game targets close speech at 20% of 1024 units and checks live movement itself.
            $near = array_filter($distances, static fn (float $distance): bool => $distance >= 0 && $distance <= 204.8);
            if (!isset($near[$parent->getListenerRid()])) {
                return null;
            }
            $hearers = array_intersect_key($hearers, $near);
        }
        $order = $mode === 'tight' ? [] : self::turnOrder($hearers,
            DialogueRequest::lastAnsweredBy(array_values($hearers), $input['playthrough_id']), $distances);
        $candidates = self::candidates($mode, $reply['target'], $address, $parent->getSpeakerRid(), $order);
        if (isset($root['request_payload']['turn_policy'])) {
            // The deterministic fallback uses actual delivered speech, never queued or cancelled requests.
            $spoken = DialogueRequest::lastSpokenBy(array_values($hearers), $input['playthrough_id']);
            $fallback = [$address, ...self::turnOrder($hearers, $spoken, [])];
            $candidates = $root['request_payload']['turn_policy'] === 'system' ? [...$candidates, ...$fallback] : $fallback;
        }
        $actors = [];
        foreach ($candidates as $rid) {
            if (count($actors) >= $limit) {
                break;
            }
            if (is_string($rid) && isset($hearers[$rid]) && !isset($actors[$rid]) && ($only === null || $rid === $only)) {
                $actor = self::resolve($rid, $hearers[$rid]);
                if ($actor !== null) {
                    $actors[$rid] = $actor;
                }
            }
        }

        return ['actors' => array_values($actors), 'speaker_rid' => $parent->getListenerRid(), 'speaker_id' => $parent->getListenerCharacterId(),
            'lines' => $reply['lines'], 'ordinal' => count($reply['children']) + 1];
    }

    /**
     * Returns the RIDs tried, in order, for the next turn of an exchange stored with this mode.
     *
     * Tight: only the NPC the reply was spoken to. Conversational (and any other stored value): the invited NPC,
     * the one addressed, the NPC this line answered, then the other hearers, nearest band first and, within a band,
     * the one silent the longest, so the same NPC does not answer every exchange. Group (dialogue.rechat.mode):
     * those other hearers first, in the same order, then the invited and addressed NPCs.
     *
     * @param list<string> $order The hearers in turnOrder() order; unused for tight.
     * @return list<string|null>
     */
    public static function candidates(string $mode, ?string $target, ?string $address, ?string $answered, array $order): array
    {
        return match ($mode) {
            'tight' => [$address],
            'group' => [...array_values(array_diff($order, array_filter([$target, $address], 'is_string'))), $target, $address],
            default => [$target, $address, $answered, ...$order],
        };
    }

    /**
     * Returns the hearers who may answer the next turn: all of them, or in a group conversation only the NPCs
     * the player chose, so an invited, addressed or fallback NPC outside the group is skipped. Who heard the
     * line, and the context events that record it, stay unchanged.
     *
     * @param array<string, int> $hearers RID => character ID of the NPCs that heard every line of the reply.
     * @return array<string, int>
     */
    public static function answerers(array $hearers, array $root): array
    {
        $roster = $root['request_payload']['rechat_roster'] ?? null;

        return is_array($roster) ? array_intersect_assoc($hearers, $roster) : $hearers;
    }

    /**
     * Orders the hearers for the next turn: by distance band, then by who answered least recently.
     *
     * Hearers within 300 units of the player come first, then those within 699, then the rest, including any whose
     * distance is unknown. Within a band, a hearer who never answered in the playthrough comes before any who did.
     * Ties keep the audience's RID order, so the receipt and the follow-up request, which both run next(), pick the
     * same NPC.
     *
     * @param array<string, int> $hearers RID => character ID, in RID order.
     * @param array<int, int> $lastAnswered Character ID => id of the newest request that NPC answered.
     * @param array<string, float> $distances RID => distance from the player when the root line was spoken.
     * @return list<string>
     */
    public static function turnOrder(array $hearers, array $lastAnswered, array $distances): array
    {
        $rids = array_map('strval', array_keys($hearers));
        $position = array_flip($rids);
        $band = static function (string $rid) use ($distances): int {
            foreach (self::HEARER_BANDS as $index => $limit) {
                if (isset($distances[$rid]) && $distances[$rid] <= $limit) {
                    return $index;
                }
            }

            return count(self::HEARER_BANDS);
        };
        usort($rids, static fn (string $a, string $b): int => [$band($a), $lastAnswered[$hearers[$a]] ?? 0, $position[$a]]
            <=> [$band($b), $lastAnswered[$hearers[$b]] ?? 0, $position[$b]]);

        return $rids;
    }

    /**
     * Reads each present actor's distance from the player as the root request stored it.
     *
     * @return array<string, float> RID => distance; actors without a numeric distance are left out.
     */
    private static function distances(array $root): array
    {
        $distances = [];
        foreach ($root['request_payload']['actors']['present'] ?? [] as $actor) {
            $rid = is_array($actor) ? ($actor['rid'] ?? null) : null;
            $distance = is_array($actor) ? ($actor['distance'] ?? null) : null;
            if (is_string($rid) && (is_int($distance) || is_float($distance))) {
                $distances[$rid] = (float) $distance;
            }
        }

        return $distances;
    }

    /**
     * Checks the delivered lines of one reply against its seal and returns what they say, or why they cannot be used yet.
     *
     * Each row is ['result' => the checked dialogue.result or null, 'status' => the context event's dialogue_status,
     * 'meta' => its context_metadata]. Only a completed reply is checked here. The seal is the count and target
     * stored with the final line, and the final line must carry both. Without a seal, a reply from before sealing is
     * accepted only when every row carries the same integer count and target; a row with a null count was sent while
     * the reply was still being written, and as the seal is written with the completion, that reply never qualifies.
     * The row count is never taken as the line count.
     *
     * @param list<array{result: ?array, status: ?string, meta: mixed}> $rows
     * @param array<string, int> $hearers The audience minus the reply's speaker.
     * @return array{state: string, lines?: list<string>, addresses?: array<int, string>, target?: ?string, hearers?: array<string, int>}
     */
    public static function checkReply(array $rows, mixed $seal, array $hearers): array
    {
        foreach ($rows as $row) {
            if (!is_array($row['result'] ?? null)) {
                // A delivered line that is not this reply's own qualified result can never be answered.
                return ['state' => self::REPLY_FAILED];
            }
        }
        $count = is_array($seal) ? ($seal['count'] ?? null) : null;
        $target = is_array($seal) ? ($seal['target'] ?? null) : null;
        if ($seal === null) {
            $counts = array_map(static fn (array $row): mixed => $row['result']['segment']['count'] ?? null, $rows);
            if ($rows === []) {
                return ['state' => self::REPLY_WAITING];
            }
            if (in_array(null, $counts, true)) {
                return ['state' => self::REPLY_FAILED];
            }
            $count = $counts[0];
            $target = $rows[0]['result']['rechat']['target'] ?? null;
        }
        if (!is_int($count) || $count < 1 || $count > self::MAX_SEGMENTS || ($target !== null && !is_string($target))
            || count($rows) > $count) {
            return ['state' => self::REPLY_FAILED];
        }
        $waiting = count($rows) < $count;
        $lines = [];
        $addresses = [];
        $npcSpeech = false;
        foreach ($rows as $row) {
            $result = $row['result'];
            $index = $result['segment']['index'] ?? null;
            $rowCount = $result['segment']['count'] ?? null;
            $rowTarget = $result['rechat']['target'] ?? null;
            // Lines sent early carry no count and no target; the final line, and every line of a whole batch, carries the seal's.
            if ($result === null || !is_int($index) || $index < 0 || $index >= $count || isset($lines[$index])
                || ($rowCount !== null && $rowCount !== $count) || ($rowCount === null && $index === $count - 1)
                || ($rowTarget !== $target && ($rowTarget !== null || $seal === null || $index === $count - 1))
                || !is_string($result['speech']['text'] ?? null) || !is_string($result['rechat']['address'] ?? null)) {
                return ['state' => self::REPLY_FAILED];
            }
            $lines[$index] = $result['speech']['text'];
            $addresses[$index] = $result['rechat']['address'];
            if (trim($result['speech']['text']) !== '') {
                $npcSpeech = true;
            }
            if ($row['status'] === 'pending') {
                // Delivered, and its playback report has not arrived yet.
                $waiting = true;
                continue;
            }
            $meta = $row['meta'];
            if ($row['status'] !== 'spoken' || !is_array($meta) || ($meta['reason'] ?? null) !== 'played'
                || !is_array($meta['rechat_hearers'] ?? null)) {
                return ['state' => self::REPLY_FAILED];
            }
            $hearers = array_intersect_assoc($hearers, $meta['rechat_hearers']);
        }
        if ($waiting) {
            return ['state' => self::REPLY_WAITING];
        }
        ksort($lines);
        ksort($addresses);

        return ['state' => self::REPLY_PLAYED, 'lines' => array_values($lines), 'addresses' => $addresses,
            'target' => $target, 'hearers' => $hearers, 'npc_speech' => $npcSpeech];
    }

    /**
     * Reads the exchange's latest reply (the root or the last child) and checks its delivered lines.
     *
     * @return array{state: string, parent?: DialogueRequest, children?: array, lines?: list<string>, addresses?: array<int, string>, target?: ?string, hearers?: array<string, int>}
     */
    private static function parentReply(array $input, array $root): array
    {
        $children = DialogueRequest::rechatChildren($root['chain_id'], $root['request_id']);
        $previous = $children === [] ? null : $children[array_key_last($children)];
        $parentId = $previous['request_id'] ?? $root['request_id'];
        if ($parentId !== $input['parent_request_id']) {
            return ['state' => self::REPLY_FAILED];
        }
        $parent = DialogueRequest::findByRequestId($parentId);
        if ($parent === null || $parent->getStatus() === 'cancelled') {
            return ['state' => self::REPLY_FAILED];
        }
        $seal = $parent->getRequestPayload()['rechat_seal'] ?? null;
        // The seal and the completion are written in the same lock as the final line.
        if ($parent->getStatus() !== 'completed') {
            return ['state' => self::REPLY_WAITING];
        }
        $speakerId = $parent->getListenerCharacterId();
        $speakerRid = $parent->getListenerRid();
        if ($speakerId === null || $speakerRid === null || self::resolve($speakerRid, $speakerId) === null) {
            return ['state' => self::REPLY_FAILED];
        }
        $hearers = $parent->getRequestPayload()['rechat_roster'] ?? $root['request_payload']['rechat_audience'];
        unset($hearers[$speakerRid]);
        $rows = [];
        foreach (DialogueRequest::rechatSegments($parentId, $input['playthrough_id'], self::MAX_SEGMENTS + 1) as $row) {
            $rows[] = [
                'result' => self::checkedPayload($row, $input, $parent),
                'status' => $row['dialogue_status'],
                'meta' => json_decode($row['context_metadata'] ?? 'null', true, 16, JSON_THROW_ON_ERROR),
            ];
        }

        return [
            'parent' => $parent,
            'children' => $children,
            'ends_conversation' => ($seal['ends_conversation'] ?? null) === true,
        ] + self::checkReply($rows, $seal, $hearers);
    }

    /** Checks result identity and opt-in independently of the receipt metadata. */
    private static function checkedPayload(array $row, array $input, DialogueRequest $request): ?array
    {
        $payload = json_decode($row['payload'], true, 32, JSON_THROW_ON_ERROR);
        $result = $payload['result'] ?? [];
        if (($payload['session_id'] ?? null) !== $input['session_id']
            || ($payload['chain_id'] ?? null) !== $input['chain_id']
            || ($payload['origin_request_id'] ?? null) !== $request->getRequestId()
            || ($result['speaker_rid'] ?? null) !== $request->getListenerRid()
            || ($result['speaker_character_id'] ?? null) !== $request->getListenerCharacterId()
            || ($result['rechat']['ordinal'] ?? null) !== ($request->getRequestPayload()['rechat_ordinal'] ?? 0)) {
            return null;
        }

        return $result;
    }
}
