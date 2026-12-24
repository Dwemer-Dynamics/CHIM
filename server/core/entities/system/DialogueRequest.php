<?php

/**
 * Provides application-facing operations for stored dialogue requests.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\DialogueRequestDAO;
use Chim\Core\Entities\Base\AbstractDialogueRequest;
use DateTimeImmutable;

class DialogueRequest extends AbstractDialogueRequest
{
    use CopiesMappedEntity;

    /**
     * Stores a validated dialogue request and returns its application entity.
     *
     * The rids are stored exactly as received; the character IDs are the
     * resolved stable IDs, or null when a rid could not be resolved.
     *
     * @param array<string, mixed> $requestPayload
     */
    public static function create(
        string $requestId,
        DateTimeImmutable $requestCreatedAt,
        string $requestType,
        int $gamets,
        int $gametm,
        string $chainId,
        string $speakerRid,
        ?string $listenerRid,
        ?int $speakerCharacterId,
        ?int $listenerCharacterId,
        ?string $inputMode,
        array $requestPayload,
        DateTimeImmutable $createdAt,
    ): self {
        return self::copyOf(DialogueRequestDAO::add(new AbstractDialogueRequest(
            $requestId,
            $requestCreatedAt,
            $requestType,
            $gamets,
            $gametm,
            $chainId,
            $speakerRid,
            $listenerRid,
            $speakerCharacterId,
            $listenerCharacterId,
            $inputMode,
            $requestPayload,
            $createdAt,
        )));
    }

    /**
     * Finds a dialogue request by its MessageHandler request ID.
     */
    public static function findByRequestId(string $requestId): ?self
    {
        $request = DialogueRequestDAO::findByRequestId($requestId);

        return $request === null ? null : self::copyOf($request);
    }

    /** Returns the owned request ID for an encounter, even when its chance check missed. */
    public static function companionCommentRequestId(string $chain, string $playthrough, string $session): ?string
    {
        return DialogueRequestDAO::findCompanionComment($chain, $playthrough, $session)?->getRequestId();
    }

    /**
     * Returns the request IDs of every request of a conversation chain, oldest first.
     *
     * @return array<int, string>
     */
    public static function findRequestIdsByChain(string $chainId): array
    {
        return DialogueRequestDAO::findRequestIdsByChain($chainId);
    }

    /**
     * Marks a request as completed.
     */
    public static function markCompleted(string $requestId, DateTimeImmutable $moment): void
    {
        DialogueRequestDAO::markCompleted($requestId, $moment);
    }

    /**
     * Marks every pending request cancelled, such as when a load discards the future they belong to.
     */
    public static function cancelPending(DateTimeImmutable $moment, bool $legacyOnly = false): int
    {
        return DialogueRequestDAO::cancelPending($moment, $legacyOnly);
    }

    /**
     * Marks a request as cancelled.
     */
    public static function markCancelled(string $requestId, DateTimeImmutable $moment): void
    {
        DialogueRequestDAO::markCancelled($requestId, $moment);
    }

    /** Reads the root currently eligible for continuation. */
    public static function openRechat(?string $chain = null, ?string $conversation = null): ?array
    {
        return DialogueRequestDAO::openRechat($chain, $conversation);
    }

    /** A load retires all roots. A normal poll retires only abandoned Multichat roots. */
    public static function pruneRechat(?DateTimeImmutable $cutoff = null): void
    {
        DialogueRequestDAO::pruneRechat($cutoff);
    }

    /** Delay background generation until the player's replies have finished. */
    public static function playerTurnBusy(string $playthrough, string $session): bool
    {
        return DialogueRequestDAO::playerTurnBusy($playthrough, $session);
    }

    /** Returns the active dynamic exchanges on this playthrough. */
    public static function openRechatChains(string $playthrough): array
    {
        return DialogueRequestDAO::openRechatChains($playthrough);
    }

    /** Resolves a scoped interruption without including delivered history. */
    public static function cancellableRequests(string $playthrough, string $session, string $conversation): array
    {
        return DialogueRequestDAO::cancellableRequests($playthrough, $session, $conversation);
    }

    /** Returns when the newest request of a dialogue chain was created, or null. */
    public static function latestInChain(string $chainId): ?DateTimeImmutable
    {
        return DialogueRequestDAO::latestInChain($chainId);
    }

    /** Changes exchange eligibility under the playthrough lock. */
    public static function setRechatOpen(string $requestId, bool $open): void
    {
        DialogueRequestDAO::setRechatOpen($requestId, $open);
    }

    /** Records how many lines a Rechat reply has, and whom it invites, with its final line. */
    public static function sealRechatReply(
        string $requestId,
        int $count,
        ?string $target,
        bool $endsConversation = false,
        ?array $groupRefusals = null,
        ?array $groupAccepted = null
    ): void {
        DialogueRequestDAO::sealRechatReply($requestId, $count, $target, $endsConversation, $groupRefusals, $groupAccepted);
    }

    /** Reserves the one next-speaker choice of a completed Rechat reply; false when it already has one. */
    public static function reserveRechatChoice(string $requestId): bool
    {
        return DialogueRequestDAO::reserveRechatChoice($requestId);
    }

    /** Stores the outcome of a reserved next-speaker choice; false when the reservation is gone. */
    public static function settleRechatChoice(string $requestId, array $choice): bool
    {
        return DialogueRequestDAO::settleRechatChoice($requestId, $choice);
    }

    /** Reads the stored next-speaker choice of a Rechat reply, or null. */
    public static function rechatChoice(string $requestId): ?array
    {
        return DialogueRequestDAO::rechatChoice($requestId);
    }

    /** Rank eligible listeners only by confirmed speech in this playthrough. */
    public static function lastSpokenBy(array $ids, string $playthrough): array {
        return DialogueRequestDAO::lastSpokenBy($ids, $playthrough);
    }

    /** Read recent witnessed dialogue in this conversation, excluding the line being decided. */
    public static function turnHistory(string $playthrough, string $conversation, string $request): array {
        return DialogueRequestDAO::turnHistory($playthrough, $conversation, $request);
    }

    /** Returns the newest request id each of these NPCs answered in the playthrough, keyed by character ID. */
    public static function lastAnsweredBy(array $characterIds, string $playthroughId): array
    {
        return DialogueRequestDAO::lastAnsweredBy($characterIds, $playthroughId);
    }

    /** When the newest NPC quest comment of the playthrough was spoken, or null. */
    public static function lastQuestCommentCompletedAt(string $playthroughId): ?DateTimeImmutable
    {
        return DialogueRequestDAO::lastQuestCommentCompletedAt($playthroughId);
    }

    /**
     * The playthrough's admitted, not cancelled unprompted lines since $since, newest first.
     *
     * @return list<array{input_mode: string, event: ?string, speaker_character_id: ?int, at: DateTimeImmutable}>
     */
    public static function unpromptedSince(string $playthroughId, DateTimeImmutable $since): array
    {
        return DialogueRequestDAO::unpromptedSince($playthroughId, $since);
    }

    /**
     * The texts of the newest unprompted lines the NPC spoke up to game time $gamets, newest first.
     *
     * @return list<string>
     */
    public static function spokenUnpromptedLines(string $playthroughId, int $characterId, int $gamets, int $limit): array
    {
        return DialogueRequestDAO::spokenUnpromptedLines($playthroughId, $characterId, $gamets, $limit);
    }

    /** Includes consumed claims even when generation failed. */
    public static function rechatChildren(string $chainId, string $rootId): array
    {
        return DialogueRequestDAO::rechatChildren($chainId, $rootId);
    }

    /** Reads delivered queue rows and their exact context receipt. */
    public static function rechatSegments(string $requestId, string $playthroughId, int $limit): array
    {
        return DialogueRequestDAO::rechatSegments($requestId, $playthroughId, $limit);
    }
}
