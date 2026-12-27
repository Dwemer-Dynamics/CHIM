<?php

/**
 * Provides application-facing operations for the game events recorded for dialogue context.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\ContextEventDAO;
use Chim\Core\Entities\Base\AbstractContextEvent;
use Chim\Lib\PlayerName;
use DateTimeImmutable;

class ContextEvent extends AbstractContextEvent
{
    // Tokens counted for the speaker and listener names the prompt writes beside an event's text.
    private const NAMES_TOKEN_ALLOWANCE = 10;

    use CopiesMappedEntity;

    // The name Skyrim gives to some activators, such as an iron ore vein being mined.
    private const GAME_PLACEHOLDER_NAME = 'This should not be visible';
    private const PLACEHOLDER_REPLACEMENT = 'resource';
    // The fields that say who did or said something; a book title or a place may really contain "Player".
    private const PLAYER_NAME_FIELDS = ['text', 'description', 'speaker_name', 'listener_name'];

    /**
     * Stores an already validated and resolved event and returns it with its ID.
     *
     * @param array<int, array{character_id?: int, player?: true, role: string, rid?: string}> $charactersPresent
     * @param array<int, array{character_id?: int, player?: true, rid?: string}> $party
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $contextMetadata
     * @param int|null $expiresGamets The game time from which a short-lived event is no longer offered to prompts.
     */
    public static function record(
        string $playthroughId,
        string $eventType,
        int $gamets,
        int $gametm,
        ?string $dialogueStatus,
        array $charactersPresent,
        ?int $locationId,
        array $party,
        array $payload,
        array $contextMetadata,
        ?string $requestId,
        ?string $chainId,
        DateTimeImmutable $recordedAt,
        ?int $expiresGamets = null,
    ): self {
        return self::copyOf(ContextEventDAO::add(new AbstractContextEvent(
            $playthroughId,
            $eventType,
            $gamets,
            $gametm,
            $dialogueStatus,
            $charactersPresent,
            $locationId,
            $party,
            self::cleanPayload($payload),
            $contextMetadata,
            $requestId,
            $chainId,
            $recordedAt,
            $expiresGamets,
        )));
    }

    /**
     * Returns the payload to store: the player called by name and without Skyrim's placeholder name.
     *
     * Every subsystem stores its events through record(), so this is the one place that does it.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function cleanPayload(array $payload): array
    {
        foreach ($payload as $field => $value) {
            if (!is_string($value)) {
                continue;
            }
            $value = str_replace(self::GAME_PLACEHOLDER_NAME, self::PLACEHOLDER_REPLACEMENT, $value);
            $payload[$field] = in_array($field, self::PLAYER_NAME_FIELDS, true) ? PlayerName::substitute($value) : $value;
        }

        return $payload;
    }

    /**
     * Finds an event by its ID.
     */
    public static function find(int $id): ?self
    {
        $event = ContextEventDAO::find($id);

        return $event === null ? null : self::copyOf($event);
    }

    /**
     * Finds the oldest event of a playthrough that carries a request ID, of any type.
     */
    public static function findFirstByRequestId(string $playthroughId, string $requestId): ?self
    {
        $event = ContextEventDAO::findFirstByRequestId($playthroughId, $requestId);

        return $event === null ? null : self::copyOf($event);
    }

    /**
     * Finds the newest dialogue line whose metadata links it to a queue message.
     */
    public static function findDialogueByMessageId(int $messageId): ?self
    {
        $event = ContextEventDAO::findDialogueByMessageId($messageId);

        return $event === null ? null : self::copyOf($event);
    }

    /** Keeps the action a reply sent on that reply's line. See ContextEventDAO::noteReplyAction(). */
    public static function noteReplyAction(int $lineMessageId, string $requestId, int $actionMessageId, string $action, string $item): bool
    {
        return ContextEventDAO::noteReplyAction($lineMessageId, $requestId, $actionMessageId, $action, $item);
    }

    /** The item noted with an action message on its reply line, or ''. See ContextEventDAO::replyActionItem(). */
    public static function replyActionItem(string $requestId, int $actionMessageId): string
    {
        return ContextEventDAO::replyActionItem($requestId, $actionMessageId);
    }

    /** Removes the action noted for an action message the game did not apply. See ContextEventDAO::dropReplyAction(). */
    public static function dropReplyAction(string $requestId, int $actionMessageId): int
    {
        return ContextEventDAO::dropReplyAction($requestId, $actionMessageId);
    }

    /**
     * The newest scene genre of the playthrough kept at or after $sinceGamets, with the place and game time of its reply.
     *
     * @return array{genre: string, location_id: int|null, gamets: int}|null
     */
    public static function latestSceneGenre(string $playthroughId, int $sinceGamets): ?array
    {
        return ContextEventDAO::latestSceneGenre($playthroughId, $sinceGamets);
    }

    /** Keeps the genre read after a reply on that reply's event; returns whether the event was found. */
    public static function noteSceneGenre(int $id, string $playthroughId, string $requestId, string $genre): bool
    {
        return ContextEventDAO::noteSceneGenre($id, $playthroughId, $requestId, $genre);
    }

    /**
     * Moves a pending dialogue line to a final status and adds the metadata; returns whether it changed.
     *
     * @param array<string, mixed> $metadata
     */
    public static function closePendingDialogue(int $id, string $status, array $metadata = []): bool
    {
        return ContextEventDAO::closePendingDialogue($id, $status, $metadata);
    }

    /**
     * Settles a pending narration line in one write. See ContextEventDAO::settlePendingNarration().
     *
     * @param array<string, mixed> $metadata
     * @param list<int>|null $hearerIds Null leaves who was present unchanged. A list narrows to the speaker, the player, and these IDs.
     */
    public static function settlePendingNarration(
        int $id,
        string $status,
        string $text,
        bool $visible,
        array $metadata,
        ?array $hearerIds = null
    ): bool {
        return ContextEventDAO::settlePendingNarration($id, $status, $text, $visible, $metadata, $hearerIds);
    }

    /** End a scoped Rechat line's scheduling hold without settling speech a second time. */
    public static function finishMultichatPlayback(array $receipt, string $session): bool
    {
        return ContextEventDAO::finishMultichatPlayback($receipt, $session);
    }

    /** Attaches presentation evidence to the original recorded input. */
    public static function recordPlayerPresentation(
        int $id, string $playthrough, string $request, string $chain, array $presentation
    ): bool {
        return ContextEventDAO::recordPlayerPresentation($id, $playthrough, $request, $chain, $presentation);
    }

    /**
     * Cancels the pending dialogue lines of a conversation chain and returns how many changed.
     */
    public static function cancelPendingForChain(string $chainId): int
    {
        return ContextEventDAO::cancelPendingForChain($chainId);
    }

    /**
     * Returns the newest events that happened up to a game moment, newest first.
     *
     * @param array<int, string>|null $eventTypes Only these event types; null means every type.
     * @param int|null $presentCharacterId Only events where this character is among characters_present.
     * @param array<int, string> $partyEventTypes Types where being in the party also counts as present.
     * @param array<int, string> $everyoneEventTypes Types every character counts as present for, such as time skips.
     * @return array<int, self>
     */
    public static function findHappened(
        string $playthroughId,
        int $gamets,
        int $gametm,
        ?int $oldestGamets,
        int $limit,
        ?array $eventTypes = null,
        ?int $presentCharacterId = null,
        array $partyEventTypes = [],
        array $everyoneEventTypes = [],
        bool $withoutExpiring = false
    ): array {
        return array_map(
            static fn (AbstractContextEvent $event): self => self::copyOf($event),
            ContextEventDAO::findHappened($playthroughId, $gamets, $gametm, $oldestGamets, $limit, $eventTypes, $presentCharacterId, $partyEventTypes, $everyoneEventTypes, $withoutExpiring)
        );
    }

    /**
     * Counts the earlier exchanges (chains) an NPC was speaker or listener of, before a moment and outside a chain, up to $cap.
     *
     * @param array<int, string> $eventTypes The dialogue types that count.
     */
    public static function countConversationsWith(
        string $playthroughId,
        int $characterId,
        int $gamets,
        int $gametm,
        ?string $excludedChainId,
        array $eventTypes,
        int $cap
    ): int {
        return ContextEventDAO::countConversationsWith($playthroughId, $characterId, $gamets, $gametm, $excludedChainId, $eventTypes, $cap);
    }

    /**
     * Returns the events that happened after the event at (gamets, gametm, id), oldest first.
     *
     * Pass zeros to read from the start of the playthrough. Pending and
     * cancelled dialogue lines are left out, and so are short-lived events:
     * long-term memories are written from this read.
     *
     * @return array<int, self>
     */
    public static function findHappenedAfter(string $playthroughId, int $gamets, int $gametm, int $id, int $limit): array
    {
        return array_map(
            static fn (AbstractContextEvent $event): self => self::copyOf($event),
            ContextEventDAO::findHappenedAfter($playthroughId, $gamets, $gametm, $id, $limit)
        );
    }

    /**
     * Returns where the player was at a game time: the resolved location of the newest location event by then, or null.
     */
    public static function findLocationIdAt(string $playthroughId, int $gamets, int $gametm): ?int
    {
        return ContextEventDAO::findLocationIdAt($playthroughId, $gamets, $gametm);
    }

    /**
     * Returns the distinct places of the player's location events with a game time in [$from, $to).
     *
     * @return list<int>
     */
    public static function locationIdsBetween(string $playthroughId, int $from, int $to): array
    {
        return ContextEventDAO::locationIdsBetween($playthroughId, $from, $to);
    }

    /**
     * Tells whether an NPC spoke or was spoken to in dialogue with a game time in [$from, $to).
     */
    public static function spokeWithBetween(string $playthroughId, int $characterId, int $from, int $to): bool
    {
        return ContextEventDAO::spokeWithBetween($playthroughId, $characterId, $from, $to);
    }

    /**
     * Returns the game time of the playthrough's newest event, or null when it has none.
     */
    public static function findLatestGamets(string $playthroughId): ?int
    {
        return ContextEventDAO::findLatestGamets($playthroughId);
    }

    /**
     * Deletes expired events no load can still need, and returns how many were deleted; for now always 0.
     *
     * A load may return to a save older than every save point the server
     * keeps, where an expired event is live again, so no expired event is
     * known to be safe to delete and all of them are kept. $limit is kept
     * for callers.
     */
    public static function purgeExpired(int $limit = 5000): int
    {
        return ContextEventDAO::purgeExpired($limit);
    }

    /**
     * Returns the pending lines of a conversation chain up to a game moment, oldest first.
     *
     * @return array<int, self>
     */
    public static function findPendingDialogue(string $playthroughId, string $chainId, int $gamets, int $gametm, int $limit): array
    {
        return array_map(
            static fn (AbstractContextEvent $event): self => self::copyOf($event),
            ContextEventDAO::findPendingDialogue($playthroughId, $chainId, $gamets, $gametm, $limit)
        );
    }

    /**
     * Returns events after $afterId that still have unresolved references, oldest first.
     *
     * @return array<int, self>
     */
    public static function findWithUnresolvedReferences(int $afterId, int $limit): array
    {
        return array_map(
            static fn (AbstractContextEvent $event): self => self::copyOf($event),
            ContextEventDAO::findWithUnresolvedReferences($afterId, $limit)
        );
    }

    /**
     * Returns events after $afterId whose unresolved references include $rid, oldest first.
     *
     * @return array<int, self>
     */
    public static function findWithUnresolvedReference(string $rid, int $afterId, int $limit): array
    {
        return array_map(
            static fn (AbstractContextEvent $event): self => self::copyOf($event),
            ContextEventDAO::findWithUnresolvedReference($rid, $afterId, $limit)
        );
    }

    /**
     * Locks an event and hands its stored characters, party, and metadata to $update; null when the event is gone.
     *
     * @template T
     * @param callable(array<int, array<string, mixed>>, array<int, array<string, mixed>>, array<string, mixed>): T $update
     * @return T|null
     */
    public static function updateLocked(int $id, callable $update): mixed
    {
        return ContextEventDAO::updateLocked($id, $update);
    }

    /**
     * Stores the characters, party, and metadata of an event after references were resolved again.
     *
     * A location ID, when given, is stored too; null keeps the stored one.
     *
     * @param array<int, array<string, mixed>> $charactersPresent
     * @param array<int, array<string, mixed>> $party
     * @param array<string, mixed> $metadata
     */
    public static function updateReferences(int $id, array $charactersPresent, array $party, array $metadata, ?int $locationId = null): void
    {
        ContextEventDAO::updateReferences($id, $charactersPresent, $party, $metadata, $locationId);
    }

    /**
     * Returns the character IDs taking part in the event, present characters and party together.
     *
     * @return array<int, int>
     */
    public function characterIds(): array
    {
        return array_values(array_unique(array_merge(
            array_column($this->charactersPresent, 'character_id'),
            array_column($this->party, 'character_id')
        )));
    }

    /**
     * Returns a rough token count of the event, used to keep the context within its budget.
     *
     * About four characters make one token; it only needs to be in the right range. The prompt writes an
     * event's text, never the rest of its payload (references, item and nearby lists), so only the text is
     * counted when it has one; an event without text is counted from its JSON. The prompt shows at most
     * the speaker and listener names of an event, never its whole list of present characters, so names
     * are counted as a fixed allowance.
     */
    public function estimatedTokens(): int
    {
        $text = $this->payload['text'] ?? null;
        $shown = is_string($text) && trim($text) !== '' ? $text : json_encode([$this->eventType, $this->payload], JSON_THROW_ON_ERROR);

        return (int) ceil(strlen($shown) / 4) + self::NAMES_TOKEN_ALLOWANCE;
    }
}
