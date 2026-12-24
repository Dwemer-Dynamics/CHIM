<?php

/**
 * Records a time skip the game identified, once per delivery and only for the load that is playing.
 *
 * The game sends a completed sleep or wait to the context/event endpoint
 * as a time.skip with the load's session_id and its own UUID as request_id.
 * This body is kept from every request filter and checked
 * here before any plugin could change it, as QuestObjectiveIngress does
 * for quest objectives: inside one short transaction that holds the active
 * playthrough row the session must still be the current load, and a
 * request_id already stored either returns that event again (the same
 * delivery retried) or is refused (the same ID reused for something else).
 * An uninterrupted skip with positive hours can queue one diary job. The
 * wait-diary worker runs it later. Skips from older clients have no session
 * and take the ordinary path. Plugin filters cannot create a diary job.
 * An optional diary_nearby list is remembered with that delivery only when
 * this caller may queue diaries. It is not added to the audience or the party,
 * and no author or provider is chosen here.
 * An optional smart_wait {"text"} (the chat's Smart Wait, SmartWaitScene) is
 * kept as context metadata of such a finished wait, for any caller, never in
 * the payload; the private narrator may tell of it later. A malformed or
 * misplaced one is dropped and the skip is still recorded.
 */
declare(strict_types=1);

namespace Chim\Managers\Diary;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\RequestedDiary;
use Chim\Lib\Logger;
use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\Normalizer\TimeSkipEventNormalizer;
use Chim\Managers\ContextManager\SmartWaitScene;
use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;
use JsonException;

final class WaitIngress
{
    // Refusals, as the endpoint reports them under "reason"; the same words QuestObjectiveIngress uses.
    public const INACTIVE_PLAYTHROUGH = 'inactive_playthrough';
    public const STALE_SESSION = 'stale_session';
    public const REQUEST_ID_CONFLICT = 'request_id_conflict';

    // The context metadata key that keeps the load the wait ended in; WaitDiaries reads it back.
    public const SESSION_METADATA = 'session_id';
    // The canonical diary_nearby list, stored only for a caller allowed to queue diaries.
    public const DIARY_NEARBY_METADATA = 'diary_nearby';
    private const DELIVERY_METADATA = 'wait_delivery_digest';
    // How many nearby runtime IDs one skip may name.
    private const MAX_DIARY_NEARBY = 24;

    // Every field the game may send with an identified time skip; any other one is refused.
    private const FIELDS = ['type', 'playthrough_id', 'session_id', 'event_type', 'gamets', 'gametm', 'request_id', 'payload', 'party', 'characters_present', 'diary_nearby', 'smart_wait'];
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /**
     * Uses the manager the wait is recorded with.
     */
    public function __construct(private readonly ContextManager $manager)
    {
    }

    /**
     * Tells whether a decoded time skip carries the game's load identity, whatever else is wrong with it.
     */
    public static function isRequest(mixed $event): bool
    {
        return is_array($event) && ($event['event_type'] ?? null) === ContextEventType::TimeSkip->value
            && is_array($event['payload'] ?? null) && in_array($event['payload']['cause'] ?? null, ['wait', 'sleep'], true)
            && array_key_exists('session_id', $event);
    }

    /**
     * Tells whether a raw request body decodes, within the endpoint's bounds, to such a time skip.
     *
     * The router keeps such a body from the request filters, since it carries
     * the load's session, and refuses a plugin's replacement body that is one.
     */
    public static function isRequestBody(string|false $body): bool
    {
        if (!is_string($body) || strlen($body) > ContextEventInput::MAX_REQUEST_BYTES) {
            return false;
        }
        try {
            return self::isRequest(json_decode($body, true, ContextEventInput::MAX_REQUEST_DEPTH, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            return false;
        }
    }

    /**
     * Checks one wait from the game, stores it and queues its diary job when it finished uninterrupted; returns the stored event or the refusal.
     *
     * Everything that needs no database is checked first. The playthrough row
     * is locked, so two deliveries of one wait are checked one after the
     * other and the second finds the first; a save or load waits for both.
     *
     * @param array<string, mixed> $event The decoded request body, exactly as the game sent it.
     * @return ContextEvent|string The new or earlier event, or INACTIVE_PLAYTHROUGH, STALE_SESSION or REQUEST_ID_CONFLICT.
     * @throws InvalidArgumentException When the event is not such a wait, has a field it may not have, or a field is invalid.
     */
    public function record(array $event, bool $mayQueueDiaries): ContextEvent|string
    {
        if (!self::isRequest($event)) {
            throw new InvalidArgumentException('Only a time.skip with session_id is recorded here.');
        }
        $extra = array_diff(array_map('strval', array_keys($event)), self::FIELDS);
        if ($extra !== []) {
            throw new InvalidArgumentException('A time.skip with session_id has only the fields ' . implode(', ', self::FIELDS) . '.');
        }
        if (($event['type'] ?? null) !== ContextEventInput::GAME_REQUEST_TYPE) {
            throw new InvalidArgumentException('The request type must be ' . ContextEventInput::GAME_REQUEST_TYPE . '.');
        }
        $session = $event['session_id'];
        if (!is_string($session) || preg_match(self::UUID_PATTERN, $session) !== 1) {
            throw new InvalidArgumentException('A time.skip needs session_id as the lowercase UUID of the load.');
        }
        if (!is_string($event['request_id'] ?? null) || preg_match(self::UUID_PATTERN, $event['request_id']) !== 1) {
            throw new InvalidArgumentException('A time.skip with session_id needs request_id as the lowercase UUID of the skip.');
        }
        // Checked before the skip is read, so a bad list is refused even when the rest of the skip is not.
        $nearby = self::diaryNearby($event);
        $input = ContextEventInput::fromGameRequest($event);
        (new TimeSkipEventNormalizer())->normalize($input);
        if ($nearby !== null && !self::finished($input->payload)) {
            throw new InvalidArgumentException('diary_nearby is accepted only on a time.skip that finished uninterrupted after some time.');
        }
        // A bad or misplaced scene is dropped, never refused: refusing would lose the skip itself and its diary_nearby.
        $scene = array_key_exists(SmartWaitScene::FIELD, $event) ? SmartWaitScene::fromRequest($event[SmartWaitScene::FIELD]) : null;
        if ($scene !== null && (($input->payload['cause'] ?? null) !== 'wait' || !self::finished($input->payload))) {
            $scene = null;
        }
        if ($scene === null && array_key_exists(SmartWaitScene::FIELD, $event)) {
            Logger::log(Logger::INFO, 'WaitIngress', 'smart_wait dropped: not one line of up to ' . SmartWaitScene::MAX_TEXT_BYTES
                . ' bytes on a finished wait');
        }

        $payload = $input->payload;
        ksort($payload);
        if (isset($payload['hours'])) {
            $payload['hours'] = (float) $payload['hours'];
        }
        // The first six values are the delivery hashed before diary_nearby existed.
        // The list is a seventh value only when the game sent the field, so an older skip still hashes to the same bytes.
        $delivery = [$session, $input->gamets, $input->gametm, $input->characters, $input->party, $payload];
        if ($nearby !== null) {
            $delivery[] = $nearby;
        }
        // Keyed, so a skip with a scene never hashes like one without; a skip without it keeps its earlier bytes.
        if ($scene !== null) {
            $delivery[SmartWaitScene::FIELD] = $scene;
        }
        $deliveryDigest = hash('sha256', json_encode($delivery, JSON_THROW_ON_ERROR));
        $metadata = [self::SESSION_METADATA => $session, self::DELIVERY_METADATA => $deliveryDigest];
        if ($mayQueueDiaries && $nearby !== null) {
            $metadata[self::DIARY_NEARBY_METADATA] = $nearby;
        }
        // Unlike the list, the scene is kept for every caller: keeping it costs nothing, and the narrator call that tells
        // of it is its own request with its own access rules, so a remote-hosted server can deliver what it advertises.
        if ($scene !== null) {
            $metadata[SmartWaitScene::METADATA] = $scene;
        }

        $outcome = Playthrough::withActivePlaythrough($input->playthroughId, function () use ($input, $session, $deliveryDigest, $metadata, $mayQueueDiaries): ContextEvent|string {
            if (!Playthrough::companionCommentSessionMatches($input->playthroughId, $session)) {
                return self::STALE_SESSION;
            }
            $earlier = ContextEvent::findFirstByRequestId($input->playthroughId, (string) $input->requestId);
            if ($earlier !== null) {
                return $earlier->getEventType() === $input->typeName
                    && ($earlier->getContextMetadata()[self::DELIVERY_METADATA] ?? null) === $deliveryDigest
                    ? $earlier : self::REQUEST_ID_CONFLICT;
            }
            $stored = $this->manager->record($input, $metadata);
            if ($mayQueueDiaries && self::finished($input->payload)) {
                RequestedDiary::queueWaitJob((int) $stored->getId(), $input->playthroughId);
            }

            return $stored;
        }, serializeDialogue: true);

        return $outcome['outcome'] === Playthrough::ACCEPTED ? $outcome['result'] : self::INACTIVE_PLAYTHROUGH;
    }

    /**
     * Tells whether a wait ended by itself after some time: the game said it was not interrupted and gave positive hours.
     *
     * @param array<string, mixed> $payload
     */
    private static function finished(array $payload): bool
    {
        $hours = $payload['hours'] ?? null;

        return ($payload['interrupted'] ?? null) === false && (is_int($hours) || is_float($hours)) && $hours > 0;
    }

    /**
     * Returns the canonical diary_nearby list, or null when the game left the field out.
     *
     * Each entry is an object of exactly one rid. The rid is a runtime ID, stored
     * in canonical form, and the same ID may not appear twice. An empty list is
     * kept, because the game sent the field; it is not the same as leaving it out.
     * Nothing here is resolved to an author.
     *
     * @param array<string, mixed> $event
     * @return list<array{rid: string}>|null
     * @throws InvalidArgumentException When the field is present but not that list.
     */
    private static function diaryNearby(array $event): ?array
    {
        if (!array_key_exists('diary_nearby', $event)) {
            return null;
        }
        $entries = $event['diary_nearby'];
        if (!is_array($entries) || !array_is_list($entries) || count($entries) > self::MAX_DIARY_NEARBY) {
            throw new InvalidArgumentException('diary_nearby must be a list of at most ' . self::MAX_DIARY_NEARBY . ' {rid} objects.');
        }

        $canonical = [];
        $seen = [];
        foreach ($entries as $index => $entry) {
            $rid = is_array($entry) && !array_is_list($entry) && array_keys($entry) === ['rid']
                ? RuntimeId::tryParse($entry['rid']) : null;
            if ($rid === null) {
                throw new InvalidArgumentException("diary_nearby[{$index}] must be an object with only a valid runtime ID in rid.");
            }
            if (isset($seen[$rid->value])) {
                throw new InvalidArgumentException('diary_nearby lists the same runtime ID more than once.');
            }
            $seen[$rid->value] = true;
            $canonical[] = ['rid' => $rid->value];
        }

        return $canonical;
    }
}
