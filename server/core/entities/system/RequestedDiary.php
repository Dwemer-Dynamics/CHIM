<?php

/**
 * Provides application-facing operations for diary entries the player asked an NPC to write,
 * and for the standing consent and stored entries of an automatic diary.
 *
 * Wait consent is one row per playthrough, author and DiaryConsentScope. Callers that omit
 * the scope still use party_wait. nearby_wait and nearby_sleep are separate grants. The
 * current wait writer (WaitDiaries, started by WaitDiaryWorker from jobs WaitIngress queued)
 * is unchanged and keeps the party_wait default. A later nearby or sleep writer must pass
 * its scope here, and after_sleep only when the skip was a sleep. One author still has one
 * core_npc_diary row of source after_wait or after_sleep per wait_id.
 *
 * Reading the subject and its sources belongs in a
 * Playthrough::captureWorkerControl() reader; claim() and publish() belong
 * in a Playthrough::withCurrentWorkerCapture() publication.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\RequestedDiaryDAO;
use Chim\Core\Entities\Base\AbstractNpcDiary;
use Chim\Managers\Diary\DiaryConsentScope;

class RequestedDiary extends AbstractNpcDiary
{
    /** Read a written entry by stable ID, independent of the current book page. */
    public static function audioText(string $playthroughId, string $sessionId, int $characterId, int $entryId): string {
        return RequestedDiaryDAO::audioText($playthroughId, $sessionId, $characterId, $entryId);
    }

    /** Return the pages that may appear in physical books in this load. */
    public static function physicalBooks(string $playthroughId, string $sessionId): array
    {
        return RequestedDiaryDAO::physicalBooks($playthroughId, $sessionId);
    }

    public const MAX_SOURCES = RequestedDiaryDAO::MAX_SOURCES;
    public const MAX_SOURCE_CHARS = RequestedDiaryDAO::MAX_SOURCE_CHARS;
    public const MAX_TOTAL_SOURCE_CHARS = RequestedDiaryDAO::MAX_TOTAL_SOURCE_CHARS;
    public const MAX_ENTRY_CHARS = RequestedDiaryDAO::MAX_ENTRY_CHARS;
    public const MAX_READ_ENTRIES = RequestedDiaryDAO::MAX_READ_ENTRIES;
    public const MAX_BOOK_OFFSET = RequestedDiaryDAO::MAX_BOOK_OFFSET;
    public const MAX_DIARISTS = RequestedDiaryDAO::MAX_DIARISTS;
    public const PROVENANCE_AFTER_WAIT = RequestedDiaryDAO::PROVENANCE_AFTER_WAIT;
    public const PROVENANCE_AFTER_SLEEP = RequestedDiaryDAO::PROVENANCE_AFTER_SLEEP;
    public const PROVENANCE_REQUESTED = RequestedDiaryDAO::PROVENANCE_REQUESTED;

    /**
     * Returns the NPC and the diary connector of its assigned profile with its destination, while the given load is current.
     *
     * @return array{character_id: int, name: string, connector_id: int, destination: array<string, mixed>}
     */
    public static function readSubject(string $playthroughId, string $sessionId, int $characterId): array
    {
        return RequestedDiaryDAO::readSubject($playthroughId, $sessionId, $characterId);
    }

    /**
     * Returns the NPC's newest confirmed public lines, oldest first. When
     * $includeNpcInConversation is true, includes lines where the NPC is a
     * speaker, listener or witness.
     *
     * @return list<array{event_id: int, gamets: int, gametm: int, text: string, speaker_id?: int|string,
     *         listener_id?: int|string, npc_role?: string, speaker_name?: ?string, listener_name?: ?string}>
     */
    public static function readSources(
        string $playthroughId,
        int $characterId,
        ?array $through = null,
        int $maxSources = self::MAX_SOURCES,
        bool $includeNpcInConversation = false,
    ): array {
        return RequestedDiaryDAO::readSources($playthroughId, $characterId, $through, $maxSources, $includeNpcInConversation);
    }

    /**
     * Returns the digest that pins these exact source lines and keys their entry.
     *
     * @param list<array{event_id: int, gamets: int, gametm: int, text: string, speaker_id?: int|string,
     *         listener_id?: int|string, npc_role?: string, speaker_name?: ?string, listener_name?: ?string}> $sources
     */
    public static function sourceDigest(int $characterId, array $sources): string
    {
        return RequestedDiaryDAO::sourceDigest($characterId, $sources);
    }

    /**
     * Returns the fingerprint the player consents to: these lines, profile context, the NPC's name and connector destination.
     *
     * @param array{character_id: int, name: string, destination: array<string, mixed>} $subject
     * @param list<string> $context The previous page and recollections sent with the lines.
     */
    public static function consentFingerprint(string $sourceDigest, array $subject, string $profileContext, array $context = []): string
    {
        return RequestedDiaryDAO::consentFingerprint($sourceDigest, $subject, $profileContext, $context);
    }

    /**
     * Returns the entry already written for these source lines, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function findWritten(string $playthroughId, int $characterId, string $digest): ?array
    {
        return RequestedDiaryDAO::findWritten($playthroughId, $characterId, $digest);
    }

    /**
     * Claims the single provider call for these lines, or returns the entry written for them.
     *
     * @param array{character_id: int, connector_id: int} $subject
     * @param list<array{event_id: int, gamets: int, gametm: int, text: string, speaker_id?: int|string,
     *         listener_id?: int|string, npc_role?: string, speaker_name?: ?string, listener_name?: ?string}> $sources
     * @return array{claimed: bool, entry: ?array<string, mixed>}
     */
    public static function claim(string $playthroughId, array $subject, array $sources, string $digest, string $operationId): array
    {
        return RequestedDiaryDAO::claim($playthroughId, $subject, $sources, $digest, $operationId);
    }

    /**
     * Stores the text of a claimed call, or returns null when the claim is gone (cancelled).
     *
     * @return array<string, mixed>|null
     */
    public static function publish(string $operationId, string $text): ?array
    {
        return RequestedDiaryDAO::publish($operationId, $text);
    }

    /**
     * Removes an operation's running claim; tells whether there was one.
     */
    public static function release(string $operationId): bool
    {
        return RequestedDiaryDAO::release($operationId);
    }

    /**
     * Tells whether an operation wrote an entry.
     */
    public static function operationWrote(string $operationId): bool
    {
        return RequestedDiaryDAO::operationWrote($operationId);
    }

    /**
     * Returns the NPC's written entries in the loaded game, newest first.
     *
     * $includeAutomatic false keeps only requested entries in their existing
     * shape. True also merges this NPC's written after_wait and after_sleep
     * entries inside that same read, each marked with its provenance.
     *
     * @return list<array<string, mixed>>
     */
    public static function readEntries(
        string $playthroughId,
        string $sessionId,
        int $characterId,
        int $limit,
        bool $includeAutomatic = false,
    ): array {
        return RequestedDiaryDAO::readEntries($playthroughId, $sessionId, $characterId, $limit, $includeAutomatic);
    }

    /**
     * Reads one page of an NPC's diary book: requested, automatic (when asked for) and Background Life entries, newest first.
     *
     * @return array{entries: list<array<string, mixed>>, more: bool}
     */
    public static function readBook(string $playthroughId, string $sessionId, int $characterId, int $limit, int $offset, bool $includeAutomatic): array
    {
        return RequestedDiaryDAO::readBook($playthroughId, $sessionId, $characterId, $limit, $offset, $includeAutomatic);
    }

    /**
     * Lists the NPCs with diary entries in the loaded playthrough, most recent writer first.
     *
     * @return array{diarists: list<array{character_id: int, name: string, entries: int, latest_gamets: int}>, more: bool}
     */
    public static function readDiarists(string $playthroughId, string $sessionId, bool $includeAutomatic, int $limit): array
    {
        return RequestedDiaryDAO::readDiarists($playthroughId, $sessionId, $includeAutomatic, $limit);
    }

    /**
     * Returns the stored event a wait diary would start from, with the current load of its playthrough when active, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function readWaitEvent(int $eventId): ?array
    {
        return RequestedDiaryDAO::readWaitEvent($eventId);
    }

    /**
     * Claims an author's one diary call for one skip, or says why not.
     *
     * The claim may name provenance after_sleep. Without it the row is after_wait.
     * The same author and wait_id cannot be claimed again under the other provenance.
     *
     * @param array<string, mixed> $claim
     * @param list<array{event_id: int, gamets: int, gametm: int, text: string}> $sources
     * @return array{claimed: bool, id: ?int, reason: ?string}
     */
    public static function claimWaitDiary(array $claim, array $sources): array
    {
        return RequestedDiaryDAO::claimWaitDiary($claim, $sources);
    }

    /**
     * Stores the text of a running wait-diary claim; false when it is gone or ended.
     */
    public static function publishWaitDiary(int $id, string $text): bool
    {
        return RequestedDiaryDAO::publishWaitDiary($id, $text);
    }

    /**
     * Marks a running wait-diary claim failed.
     */
    public static function failWaitDiary(int $id): void
    {
        RequestedDiaryDAO::failWaitDiary($id);
    }

    /**
     * Queues the wait-diary job of a stored wait once.
     */
    public static function queueWaitJob(int $waitEventId, string $playthroughId): void
    {
        RequestedDiaryDAO::queueWaitJob($waitEventId, $playthroughId);
    }

    /**
     * Returns the open wait-diary jobs of the active playthrough, oldest first, leaving out the skipped ones.
     *
     * @param list<int> $skip
     * @return list<int>
     */
    public static function findOpenWaitJobs(int $limit, array $skip = []): array
    {
        return RequestedDiaryDAO::findOpenWaitJobs($limit, $skip);
    }

    /**
     * Counts the open wait-diary jobs of the active playthrough.
     */
    public static function countOpenWaitJobs(): int
    {
        return RequestedDiaryDAO::countOpenWaitJobs();
    }

    /**
     * Closes an open wait-diary job with its outcome; false when it was gone or already closed.
     *
     * @param array<string, mixed> $outcome
     */
    public static function finishWaitJob(int $waitEventId, array $outcome): bool
    {
        return RequestedDiaryDAO::finishWaitJob($waitEventId, $outcome);
    }

    /**
     * Returns the NPC's newest written diary page of any kind at or before a game moment, or null.
     *
     * @param array{0: int, 1: int} $through
     * @return array{gamets: int, gametm: int, last_event_id: ?int, text: string}|null
     */
    public static function readLastPage(string $playthroughId, int $characterId, array $through): ?array
    {
        return RequestedDiaryDAO::readLastPage($playthroughId, $characterId, $through);
    }

    /**
     * Returns an author's written diaries of one provenance in the loaded game, newest first.
     *
     * Omitting provenance keeps the existing after_wait list and leaves sleep entries out of it.
     *
     * @return list<array<string, mixed>>
     */
    public static function readWaitEntries(
        string $playthroughId,
        string $sessionId,
        int $characterId,
        int $limit,
        string $provenance = self::PROVENANCE_AFTER_WAIT,
    ): array {
        return RequestedDiaryDAO::readWaitEntries($playthroughId, $sessionId, $characterId, $limit, $provenance);
    }

    /**
     * Returns the value when it is a canonical lowercase UUID; refuses anything else.
     */
    public static function checkUuid(mixed $value): string
    {
        return RequestedDiaryDAO::checkUuid($value);
    }
}
