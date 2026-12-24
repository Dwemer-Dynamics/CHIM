<?php

/**
 * Ties a quest evaluation to a confirmed dialogue line the server itself recorded, never to a role a model gave.
 *
 * A player line counts only when the game's original dialogue.request, typed
 * or spoken to one NPC with no Rechat mode and no observation, survives the
 * plugin filters unchanged (origin(), compared before and after them) and
 * its stored context event, under exactly the recorded ID, is that same
 * confirmed player input spoken to the same registered NPC.
 *
 * An NPC line counts only on the first applied "played" report of an
 * ordinary NPC reply spoken directly to the player: the report's identity is
 * bound before any plugin sees it (receipt(), compared before and after
 * the filters), and its queued message, the original direct player request
 * it answers, its context event, session, playthrough and chain all match.
 * Companion comments, book passages, Soulgaze, Rechat and lines said to
 * anyone but the player never count. Neither lane proves who spoke in the
 * game; they prove what the server accepted and recorded.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestEngine;

use Chim\Managers\ContextManager\DialogueRechat;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Managers\CharacterManager\FactionObservation;
use Chim\Managers\ContextManager\DialogueEventRecorder;
use Chim\Managers\ListenerManager\InlineNarrationReceipt;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;

final class QuestDialogueOrigin
{
    // Longest line, in bytes, that is weighed against quest steps.
    public const MAX_TEXT_BYTES = 2000;

    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /**
     * Binds the original direct player line: its type, listener, load, chain, input mode and exact text.
     *
     * Only a dialogue.request typed or spoken to one NPC counts: a Rechat root
     * (rechat_mode) or a line carrying an observation has no binding. The same
     * request compared before and after the plugin filters must give the
     * same binding, or the line is not quest evidence.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        $dialogue = $input['dialogue'] ?? null;
        if (($input['type'] ?? null) !== 'dialogue.request' || array_key_exists('rechat_mode', $input)
            || !is_array($dialogue) || array_key_exists('observation', $dialogue)
        ) {
            return null;
        }
        try {
            $origin = FactionObservation::origin($input);
        } catch (InvalidArgumentException) {
            // A malformed reference is not quest evidence; the router and dialogue validation still judge the request.
            return null;
        }
        $text = $dialogue['text'] ?? null;
        if ($origin === null || !is_string($text) || trim($text) === '' || strlen($text) > self::MAX_TEXT_BYTES) {
            return null;
        }

        return $origin + ['text' => $text];
    }

    /**
     * Returns the evidence of a player line once its stored event is the bound, confirmed original input.
     *
     * $eventId is the ID the line was recorded under, and $event must be that
     * row. $listenerRid and $characterId are the NPC the dialogue admitted; it
     * must be the bound listener and a registered character.
     *
     * @param array<string, mixed>|null $origin What origin() returned for the request.
     */
    public static function playerEvidence(
        ?array $origin,
        int $eventId,
        ?ContextEvent $event,
        string $requestId,
        string $listenerRid,
        ?int $characterId
    ): ?QuestEvidence {
        if ($origin === null || $event === null || $eventId < 1 || $event->getId() !== $eventId
            || $characterId === null || $characterId < 1 || $listenerRid !== $origin['owner_rid']
            || !self::isUuid($origin['playthrough_id']) || !self::isUuid($origin['session_id'])
        ) {
            return null;
        }
        $payload = $event->getPayload();
        $meta = $event->getContextMetadata();
        $matches = $event->getPlaythroughId() === $origin['playthrough_id'] && $event->getEventType() === 'dialogue'
            && $event->getDialogueStatus() === 'spoken' && $event->getRequestId() === $requestId
            && $event->getChainId() === $origin['chain_id']
            && ($meta['speech_confirmation'] ?? null) === 'confirmed'
            && ($meta['reason'] ?? null) === DialogueEventRecorder::PLAYER_INPUT
            && !array_key_exists('player_presentation', $meta) && !array_key_exists('source', $payload)
            && ($payload['text'] ?? null) === $origin['text'] && ($payload['input_mode'] ?? null) === $origin['input_mode']
            && self::partyMatches($event, 'speaker', null) && self::partyMatches($event, 'listener', $characterId);

        return $matches
            ? new QuestEvidence($origin['playthrough_id'], $origin['session_id'], $requestId, $eventId, $characterId, $origin['text'], true)
            : null;
    }

    /**
     * Binds the identity of a dialogue.spoken report of a played line, or returns null when it cannot be NPC evidence.
     *
     * Taken from the game's original body before the plugin filters and
     * again from the body the endpoint received; both must be the same.
     *
     * @param array<string, mixed> $input
     * @return array{message_id: int, playthrough_id: string, session_id: string, request_id: string, chain_id: ?string}|null
     */
    public static function receipt(array $input): ?array
    {
        $chain = $input['chain_id'] ?? null;
        if (($input['type'] ?? null) !== 'dialogue.spoken' || ($input['status'] ?? null) !== 'spoken'
            || array_key_exists('player_presentation', $input)
            || !is_int($input['message_id'] ?? null) || $input['message_id'] < 1
            || !self::isUuid($input['playthrough_id'] ?? null) || !self::isUuid($input['session_id'] ?? null)
            || !is_string($input['request_id'] ?? null) || $input['request_id'] === '' || ($chain !== null && !is_string($chain))
        ) {
            return null;
        }

        return [
            'message_id' => $input['message_id'],
            'playthrough_id' => $input['playthrough_id'],
            'session_id' => $input['session_id'],
            'request_id' => $input['request_id'],
            'chain_id' => $chain,
        ];
    }

    /**
     * Returns the evidence of an NPC line on the first applied "played" report of its ordinary direct reply to the player.
     *
     * Call it with the original report identity (receipt(), the same before
     * and after the filters), the settlement DialogueSpokenHandler just
     * applied, the queued message and the event it closed, read under the
     * same dialogue lock.
     *
     * @param array<string, mixed>|null $receipt
     * @param array<string, mixed> $settlement The applied handler result body.
     * @param array<string, mixed>|null $narrationProof The validated proof from this receipt. Settled events no longer store it.
     */
    public static function npcEvidence(
        ?array $receipt,
        ?QueuedMessage $message,
        array $settlement,
        ?ContextEvent $event,
        ?array $narrationProof = null
    ): ?QuestEvidence
    {
        if ($receipt === null || $receipt !== self::receipt(['type' => 'dialogue.spoken', 'status' => 'spoken'] + $receipt)
            || ($settlement['applied'] ?? null) !== true || ($settlement['dialogue_status'] ?? null) !== 'spoken'
            || !is_int($settlement['event_id'] ?? null) || $settlement['event_id'] < 1
            || $message === null || $event === null || $event->getId() !== $settlement['event_id']
        ) {
            return null;
        }
        ['message_id' => $messageId, 'playthrough_id' => $playthrough, 'session_id' => $session,
            'request_id' => $request, 'chain_id' => $chain] = $receipt;
        $payload = $message->getPayload() ?? [];
        $result = is_array($payload['result'] ?? null) ? $payload['result'] : [];
        $speech = is_array($result['speech'] ?? null) ? $result['speech'] : [];
        $requestPayload = $message->getRequestPayload() ?? [];
        // The reply answers an original direct player line: a dialogue.request to one NPC, no Rechat root, no observation.
        $asked = self::origin($requestPayload);
        $speaker = $result['speaker_character_id'] ?? null;
        $text = $speech['text'] ?? null;
        $delivered = $message->getStatus() === MessageStatus::Delivered && $message->getId() === $messageId
            && $message->getRequestScope() === DialogueRechat::scope($requestPayload) && $message->getRequestId() === $request
            && $asked !== null && $asked['playthrough_id'] === $playthrough && $asked['session_id'] === $session
            && $asked['chain_id'] === $chain
            && ($payload['type'] ?? null) === 'dialogue.result' && ($result['kind'] ?? null) === 'npc_reply'
            && !array_key_exists('rechat', $result)
            && ($payload['origin_request_id'] ?? null) === $request && ($payload['session_id'] ?? null) === $session
            && ($payload['chain_id'] ?? null) === $chain
            // Said by the NPC the player spoke to, and to the player, not to a companion or anyone else nearby.
            && is_string($result['speaker_rid'] ?? null) && RuntimeId::tryParse($result['speaker_rid'])?->value === $asked['owner_rid']
            && ($speech['listener_rid'] ?? null) === RuntimeId::PLAYER
            && is_int($speaker) && $speaker > 0
            && is_string($text) && trim($text) !== '' && strlen($text) <= self::MAX_TEXT_BYTES;
        if (!$delivered) {
            return null;
        }
        $meta = $event->getContextMetadata();
        $eventPayload = $event->getPayload();
        $proof = $narrationProof ?? ($meta['inline_narration_proof'] ?? null);
        // A multipart line qualifies from the NPC's own words, never from a direction or from client text.
        $evidenceText = is_array($proof) ? InlineNarrationReceipt::npcSpeechText($proof) : $text;
        $storedText = is_array($proof) ? InlineNarrationReceipt::historyText($proof) : $text;
        if (!is_array($proof) && ($meta['projected_speech'] ?? null) === $text && is_string($eventPayload['text'] ?? null)
            && ($meta['projected_history_hash'] ?? null) === hash('sha256', $eventPayload['text'])) {
            $storedText = $eventPayload['text'];
        }
        $played = is_string($evidenceText) && $evidenceText !== '' && strlen($evidenceText) <= self::MAX_TEXT_BYTES
            && $event->getPlaythroughId() === $playthrough && $event->getEventType() === 'dialogue'
            && $event->getDialogueStatus() === 'spoken' && $event->getRequestId() === $request && $event->getChainId() === $chain
            && ($meta['message_id'] ?? null) === $messageId && ($meta['speech_confirmation'] ?? null) === 'confirmed'
            && ($meta['reason'] ?? null) === 'played' && ($eventPayload['text'] ?? null) === $storedText
            && !array_key_exists('source', $eventPayload)
            && self::partyMatches($event, 'speaker', $speaker) && self::partyMatches($event, 'listener', null);

        return $played ? new QuestEvidence($playthrough, $session, $request, $settlement['event_id'], $speaker, $evidenceText, false) : null;
    }

    /**
     * Tells whether exactly one party holds the role and it is the player (null) or exactly that NPC.
     */
    private static function partyMatches(ContextEvent $event, string $role, ?int $characterId): bool
    {
        $parties = array_values(array_filter(
            $event->getCharactersPresent(),
            static fn (mixed $party): bool => is_array($party) && ($party['role'] ?? null) === $role
        ));
        if (count($parties) !== 1) {
            return false;
        }

        return $characterId === null
            ? ($parties[0]['player'] ?? null) === true && !isset($parties[0]['character_id'])
            : ($parties[0]['character_id'] ?? null) === $characterId && !isset($parties[0]['player']);
    }

    /**
     * Tells whether the value is a canonical lowercase UUID, as the game and the quest tables use.
     */
    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID, $value) === 1;
    }
}
