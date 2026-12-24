<?php

/**
 * Provides application-facing operations for the Player diary: its switches, its private entries and its receipts.
 *
 * Reading the sources, the destination and a time skip belongs in a
 * Playthrough::captureWorkerControl() reader; claim(), recordReceipt() and
 * publish() belong in a Playthrough::withCurrentWorkerCapture() publication.
 * saveSettings() and readEntries() run their own transaction.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\PlayerDiaryDAO;
use Chim\Core\Entities\Base\AbstractPlayerDiary;

class PlayerDiary extends AbstractPlayerDiary
{
    public const MANUAL = PlayerDiaryDAO::MANUAL;
    public const SLEEP = PlayerDiaryDAO::SLEEP;
    public const WAIT = PlayerDiaryDAO::WAIT;
    public const MAX_SOURCES = PlayerDiaryDAO::MAX_SOURCES;
    public const MAX_SOURCE_CHARS = PlayerDiaryDAO::MAX_SOURCE_CHARS;
    public const MAX_TOTAL_SOURCE_CHARS = PlayerDiaryDAO::MAX_TOTAL_SOURCE_CHARS;
    public const MAX_BACKGROUND_CHARS = PlayerDiaryDAO::MAX_BACKGROUND_CHARS;
    public const MAX_SPEECH_STYLE_CHARS = PlayerDiaryDAO::MAX_SPEECH_STYLE_CHARS;
    public const MAX_ENTRY_CHARS = PlayerDiaryDAO::MAX_ENTRY_CHARS;
    public const MAX_READ_ENTRIES = PlayerDiaryDAO::MAX_READ_ENTRIES;
    public const MAX_NAME_CHARS = PlayerDiaryDAO::MAX_NAME_CHARS;

    /**
     * Returns the switches, the standing consent and the revision of a playthrough; every switch off when nothing is stored.
     *
     * @return array<string, mixed>
     */
    public static function readSettings(string $playthroughId, bool $shared = false): array
    {
        return PlayerDiaryDAO::readSettings($playthroughId, $shared);
    }

    /**
     * Replaces the switches and the standing consent of the loaded playthrough at the expected revision, revoking its calls already out when they change.
     *
     * @return array{outcome: string, changed: bool, revision: int}
     */
    public static function saveSettings(
        string $playthroughId,
        string $sessionId,
        int $expectedRevision,
        bool $enabled,
        bool $afterSleep,
        bool $afterWait,
        ?string $standingConsent,
        bool $keepConsent = false,
    ): array {
        return PlayerDiaryDAO::saveSettings($playthroughId, $sessionId, $expectedRevision, $enabled, $afterSleep, $afterWait, $standingConsent, $keepConsent);
    }

    /**
     * Refuses with no_loaded_game unless the playthrough is active and still on the given load.
     */
    public static function checkLoaded(string $playthroughId, string $sessionId): void
    {
        PlayerDiaryDAO::checkLoaded($playthroughId, $sessionId);
    }

    /**
     * Returns the Diary Connector of the given profile (else the Global diary model) and its destination, or refuses with no_diary_connector.
     *
     * @return array{profile_id: int|null, connector_id: int, destination: array<string, mixed>}
     */
    public static function readDestination(?int $profileId): array
    {
        return PlayerDiaryDAO::readDestination($profileId);
    }

    /**
     * Returns the completed sleep or wait recorded as this event with this request ID, or refuses.
     *
     * @return array{event_id: int, cause: string, hours: float, gamets: int, gametm: int, recorded_at: string}
     */
    public static function readTimeSkip(string $playthroughId, int $eventId, string $sessionId, string $requestId): array
    {
        return PlayerDiaryDAO::readTimeSkip($playthroughId, $eventId, $sessionId, $requestId);
    }

    /**
     * Returns the player's newest public conversation lines, oldest first, optionally up to a game time.
     *
     * @param array{event_id: int, gamets: int, gametm: int}|null $until
     * @return list<array{event_id: int, gamets: int, gametm: int, kind: string, npc: string, text: string}>
     */
    public static function readSources(string $playthroughId, ?array $until = null): array
    {
        return PlayerDiaryDAO::readSources($playthroughId, $until);
    }

    /**
     * Returns the player background and speech style of the playthrough, cut to their limits.
     *
     * @return array{background: string, speech_style: string}
     */
    public static function readPlayerProfile(string $playthroughId): array
    {
        return PlayerDiaryDAO::readPlayerProfile($playthroughId);
    }

    /**
     * Returns the digest that pins everything an entry would be written from.
     *
     * @param list<array<string, mixed>> $sources
     * @param array{background: string, speech_style: string} $profile
     * @param array<string, mixed>|null $trigger
     */
    public static function sourceDigest(array $sources, array $profile, string $playerName, ?array $trigger): string
    {
        return PlayerDiaryDAO::sourceDigest($sources, $profile, $playerName, $trigger);
    }

    /**
     * Returns how a trigger ended, or null when it was never handled.
     *
     * @return array{outcome: string, reason: ?string, entry_id: ?int}|null
     */
    public static function findReceipt(string $playthroughId, string $scopeKey): ?array
    {
        return PlayerDiaryDAO::findReceipt($playthroughId, $scopeKey);
    }

    /**
     * Returns the written entry with this scope (or this ID) in the playthrough, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function findWritten(string $playthroughId, ?string $scopeKey, ?int $entryId = null): ?array
    {
        return PlayerDiaryDAO::findWritten($playthroughId, $scopeKey, $entryId);
    }

    /**
     * Tells whether an automatic entry of the playthrough was stored less than $seconds ago.
     */
    public static function automaticWrittenWithin(string $playthroughId, int $seconds): bool
    {
        return PlayerDiaryDAO::automaticWrittenWithin($playthroughId, $seconds);
    }

    /**
     * Records how a trigger ended without a call; tells whether it was the first receipt for it.
     *
     * @param array{scope_key: string, trigger_kind: string, trigger_event_id: ?int, request_id: ?string} $receipt
     */
    public static function recordReceipt(string $playthroughId, array $receipt, string $outcome, ?string $reason, ?int $entryId = null): bool
    {
        return PlayerDiaryDAO::recordReceipt($playthroughId, $receipt, $outcome, $reason, $entryId);
    }

    /**
     * Claims the one provider call of a trigger, or returns its earlier receipt or the entry already written.
     *
     * @param array<string, mixed> $receipt
     * @param array<string, mixed> $entry
     * @return array{claimed: bool, receipt: ?array<string, mixed>, entry: ?array<string, mixed>}
     */
    public static function claim(string $playthroughId, array $receipt, array $entry): array
    {
        return PlayerDiaryDAO::claim($playthroughId, $receipt, $entry);
    }

    /**
     * Tells whether a claimed call may still store its reply.
     */
    public static function stillAuthorized(string $operationId, int $settingsRevision): bool
    {
        return PlayerDiaryDAO::stillAuthorized($operationId, $settingsRevision);
    }

    /**
     * Stores a claimed call's text and its receipt, or returns null when the claim was revoked.
     *
     * @return array<string, mixed>|null
     */
    public static function publish(string $playthroughId, string $receiptScope, string $operationId, int $settingsRevision, string $text): ?array
    {
        return PlayerDiaryDAO::publish($playthroughId, $receiptScope, $operationId, $settingsRevision, $text);
    }

    /**
     * Ends a claimed call that stored nothing, with a final receipt outcome.
     */
    public static function release(string $playthroughId, string $receiptScope, string $operationId, string $outcome, string $reason): void
    {
        PlayerDiaryDAO::release($playthroughId, $receiptScope, $operationId, $outcome, $reason);
    }

    /**
     * Returns the Player's written entries in the loaded game, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function readEntries(string $playthroughId, string $sessionId, int $limit): array
    {
        return PlayerDiaryDAO::readEntries($playthroughId, $sessionId, $limit);
    }

    /**
     * Returns the value when it is a canonical lowercase UUID; refuses anything else.
     */
    public static function checkUuid(mixed $value): string
    {
        return PlayerDiaryDAO::checkUuid($value);
    }
}
