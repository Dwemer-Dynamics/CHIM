<?php

/**
 * Records a quest objective or the quest journal the game sent, once per delivery and only for the load that is playing.
 *
 * The followers with the player come in "party". The server alone turns them
 * into the event's witnesses, together with the player, so a sender cannot
 * give quest text to anyone it did not report as a follower: characters_present
 * must be empty. An identity-only objective names nobody.
 * The game sends it to the ordinary context/event endpoint with the load's
 * session_id and a UUID request_id. Inside one short transaction that holds
 * the active playthrough row (Playthrough::withActivePlaythrough), the
 * session must still be the one the last save/loaded or save/created wrote,
 * and a request_id already stored either returns that event again (the same
 * delivery retried) or is refused (the same ID reused for something else).
 * The event is then one row on the ordinary timeline, so a load discards it
 * like any other event. No plugin filter sees it on the way in, and no
 * plugin hook is handed it once stored; a plugin that reads the
 * database or the admin pages itself is not kept from it.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ContextManager\Normalizer\QuestJournalEventNormalizer;
use Chim\Managers\ContextManager\Normalizer\QuestObjectiveEventNormalizer;
use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;
use JsonException;

final class QuestObjectiveIngress
{
    // Refusals, as the endpoint reports them under "reason".
    public const INACTIVE_PLAYTHROUGH = 'inactive_playthrough';
    public const STALE_SESSION = 'stale_session';
    public const REQUEST_ID_CONFLICT = 'request_id_conflict';

    // The context metadata key that keeps the load the objective was shown in.
    public const SESSION_METADATA = 'session_id';

    // Every field the game may send with a quest event; any other one is refused.
    private const FIELDS = ['type', 'playthrough_id', 'session_id', 'event_type', 'gamets', 'gametm', 'request_id', 'payload',
        'characters_present', 'party'];
    // More followers than any game party has.
    private const MAX_PARTY = 32;
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /**
     * Uses the manager the event is recorded with.
     */
    public function __construct(private readonly ContextManager $manager)
    {
    }

    /**
     * Tells whether a decoded event is a quest objective or journal, whatever else is wrong with it.
     */
    public static function isRequest(mixed $event): bool
    {
        $type = is_array($event) ? ($event['event_type'] ?? null) : null;

        return is_string($type) && in_array(ContextEventType::tryFrom($type), ContextEventType::QUEST_EVENTS, true);
    }

    /**
     * Tells whether a raw request body decodes, within the endpoint's bounds, to a quest objective.
     *
     * The router refuses a plugin's replacement body that does; any other
     * replacement is checked by the endpoint like the game's body.
     */
    public static function isRequestBody(string|false $body): bool
    {
        return self::decodedBody($body) === true;
    }

    /**
     * Tells whether the router must keep a raw context/event body from the request filters.
     *
     * That is a quest objective, and also every body the endpoint refuses
     * unread: unreadable, over ContextEventInput::MAX_REQUEST_BYTES, not JSON
     * or nested deeper than ContextEventInput::MAX_REQUEST_DEPTH. Such a body
     * might be an objective in an escaped spelling or cut short, so it is
     * kept private and the endpoint answers its ordinary 400.
     */
    public static function isPrivateRequestBody(string|false $body): bool
    {
        return self::decodedBody($body) !== false;
    }

    /**
     * Returns whether a body is a quest objective, or null when it cannot be decoded within the endpoint's bounds.
     */
    private static function decodedBody(string|false $body): ?bool
    {
        if (!is_string($body) || strlen($body) > ContextEventInput::MAX_REQUEST_BYTES) {
            return null;
        }
        try {
            return self::isRequest(json_decode($body, true, ContextEventInput::MAX_REQUEST_DEPTH, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * Checks one quest event from the game and returns the stored event, or the reason it was refused.
     *
     * Everything that needs no database is checked first, so a malformed
     * event never waits for the playthrough lock. The row is locked FOR NO KEY
     * UPDATE, so two deliveries of one request are checked one after the
     * other and the second finds the first; a save or load waits for both.
     *
     * @param array<string, mixed> $event The decoded request body, exactly as the game sent it.
     * @return ContextEvent|string The new or earlier event, or INACTIVE_PLAYTHROUGH, STALE_SESSION or REQUEST_ID_CONFLICT.
     * @throws InvalidArgumentException When the event is not a quest event, has a field it may not have, or a field is invalid.
     */
    public function record(array $event): ContextEvent|string
    {
        if (!self::isRequest($event)) {
            throw new InvalidArgumentException('Only quest events are recorded here.');
        }
        $type = (string) $event['event_type'];
        $extra = array_diff(array_map('strval', array_keys($event)), self::FIELDS);
        if ($extra !== []) {
            throw new InvalidArgumentException("A {$type} event has only the fields " . implode(', ', self::FIELDS) . '.');
        }
        if (($event['characters_present'] ?? []) !== []) {
            throw new InvalidArgumentException("A {$type} event has no characters_present; the server lists its witnesses from party.");
        }
        if (($event['type'] ?? null) !== ContextEventInput::GAME_REQUEST_TYPE) {
            throw new InvalidArgumentException('The request type must be ' . ContextEventInput::GAME_REQUEST_TYPE . '.');
        }
        $session = $event['session_id'] ?? null;
        if (!is_string($session) || preg_match(self::UUID_PATTERN, $session) !== 1) {
            throw new InvalidArgumentException("A {$type} event needs session_id as the lowercase UUID of the load.");
        }
        $input = ContextEventInput::fromArray($event);
        if (count($input->party) > self::MAX_PARTY) {
            throw new InvalidArgumentException("A {$type} event has at most " . self::MAX_PARTY . ' party members.');
        }
        $input = self::withWitnesses($input);
        $normalizer = $input->eventType === ContextEventType::QuestJournal ? new QuestJournalEventNormalizer() : new QuestObjectiveEventNormalizer();
        $normalizer->normalize($input);

        $outcome = Playthrough::withActivePlaythrough($input->playthroughId, function () use ($input, $session): ContextEvent|string {
            // The witness is replaced by every load, a reload of the same save included.
            if (!Playthrough::companionCommentSessionMatches($input->playthroughId, $session)) {
                return self::STALE_SESSION;
            }
            $earlier = ContextEvent::findFirstByRequestId($input->playthroughId, (string) $input->requestId);
            if ($earlier !== null) {
                return self::isSameDelivery($earlier, $input, $session) ? $earlier : self::REQUEST_ID_CONFLICT;
            }

            return $this->manager->record($input, [self::SESSION_METADATA => $session]);
        }, serializeDialogue: true);

        return $outcome['outcome'] === Playthrough::ACCEPTED ? $outcome['result'] : self::INACTIVE_PLAYTHROUGH;
    }

    /**
     * Lists the followers of "party", and the player beside them, as the people who learned of the event.
     *
     * Without a follower nobody is listed, not even the player.
     */
    private static function withWitnesses(ContextEventInput $input): ContextEventInput
    {
        if ($input->party === []) {
            return $input;
        }
        $role = ['role' => QuestObjectiveEventNormalizer::WITNESS_ROLE];
        $witnesses = array_map(static fn (array $member): array => $member + $role, $input->party);
        $witnesses[] = ['rid' => RuntimeId::PLAYER, 'character_id' => null] + $role;

        return $input->withCharacters($witnesses);
    }

    /**
     * Tells whether a stored event is this very event from this load, so a retried delivery gets it back.
     *
     * The stored payload comes back from JSONB with its keys reordered, so
     * both sides are sorted before they are compared exactly.
     */
    private static function isSameDelivery(ContextEvent $earlier, ContextEventInput $input, string $session): bool
    {
        $stored = $earlier->getPayload();
        $sent = $input->payload;
        // The line the server wrote for a worded objective was not sent.
        unset($stored['text']);
        ksort($stored);
        ksort($sent);

        return $earlier->getEventType() === $input->typeName
            && $earlier->getGamets() === $input->gamets
            && $earlier->getGametm() === $input->gametm
            && $stored === $sent
            && ($earlier->getContextMetadata()[self::SESSION_METADATA] ?? null) === $session;
    }
}
