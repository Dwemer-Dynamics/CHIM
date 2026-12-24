<?php

/**
 * Provides application-facing operations for stored looks: what an NPC or a location looks like, for the prompt.
 *
 * A look belongs to one exact subject: an NPC (by character_id, in one
 * playthrough) or a location (by catalog id, shared by every playthrough).
 * An authored text with content is what prompts show; otherwise the text
 * described from a game frame. A described frame never changes the authored
 * text and never changes a locked row.
 *
 * A confirmed change of an NPC's worn equipment marks its described look out
 * of date in the load it was seen in: that load's prompts skip the described
 * text until a frame taken after the change is stored. Other loads keep the
 * text under the rules above, and authored text and locked rows are never
 * affected.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\VisionDescriptionDAO;
use Chim\Core\Entities\Base\AbstractVisionDescription;
use DateTimeImmutable;
use InvalidArgumentException;

class VisionDescription extends AbstractVisionDescription
{
    public const KIND_NPC = 'npc';
    public const KIND_LOCATION = 'location';
    public const KINDS = [self::KIND_NPC, self::KIND_LOCATION];

    // Why a subject is not described now; null from mayDescribe() means it may be.
    public const SKIP_LOCKED = 'locked';
    public const SKIP_FRESH = 'fresh';
    // The frame was taken before a confirmed equipment change of its load, or before the stored frame of that load.
    public const SKIP_OUTDATED_FRAME = 'outdated_frame';
    // As above, but found only after the provider answered, so the attempt counts against the limits.
    public const SKIP_OUTDATED_ANSWER = 'outdated_answer';

    // What happened to a reported equipment change.
    public const EQUIPMENT_RECORDED = 'recorded';
    public const EQUIPMENT_DUPLICATE = 'duplicate';
    public const EQUIPMENT_OUT_OF_ORDER = 'out_of_order';
    public const EQUIPMENT_NOT_NEEDED = 'not_needed';

    // The longest stored text, in characters; the described one is also bounded by the vision driver.
    public const MAX_TEXT_LENGTH = 1024;
    private const PLAYTHROUGH_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /**
     * Checks a subject and returns its key the way the table stores it.
     *
     * An NPC needs its playthrough; a location is stored without one, whatever is passed.
     *
     * @return array{kind: string, id: int, playthrough: string}
     * @throws InvalidArgumentException When the kind is unknown, the id is not positive or an NPC has no playthrough.
     */
    public static function key(mixed $kind, mixed $subjectId, mixed $playthroughId): array
    {
        if (!in_array($kind, self::KINDS, true) || !is_int($subjectId) || $subjectId < 1) {
            throw new InvalidArgumentException('A stored look needs a subject kind of npc or location and a positive id.');
        }
        if ($kind === self::KIND_LOCATION) {
            return ['kind' => $kind, 'id' => $subjectId, 'playthrough' => ''];
        }
        if (!is_string($playthroughId) || preg_match(self::PLAYTHROUGH_PATTERN, $playthroughId) !== 1) {
            throw new InvalidArgumentException('The stored look of an NPC needs its playthrough.');
        }

        return ['kind' => $kind, 'id' => $subjectId, 'playthrough' => $playthroughId];
    }

    /**
     * Returns the look a prompt shows for one subject at one game time, or null when there is none.
     *
     * Authored text wins while it is not blank. A described NPC look made at a
     * later game time than $gamets belongs to a future the player loaded away
     * from, so it is not shown. Nor is an unlocked NPC look that a confirmed
     * equipment change made out of date in the load the server follows now.
     */
    public static function forPrompt(string $kind, int $subjectId, ?string $playthroughId, int $gamets): ?string
    {
        $key = self::key($kind, $subjectId, $playthroughId);
        $row = VisionDescriptionDAO::find($key['kind'], $key['id'], $key['playthrough']);
        if ($row === null) {
            return null;
        }
        if (self::hasText($row['authored'])) {
            return trim($row['authored']);
        }
        if (!self::hasText($row['description']) || ($kind === self::KIND_NPC && $row['gamets'] !== null && $row['gamets'] > $gamets)) {
            return null;
        }
        if ($kind === self::KIND_NPC && !$row['locked'] && self::outdatedInCurrentLoad($row, $key['playthrough'])) {
            return null;
        }

        return trim($row['description']);
    }

    /**
     * Tells why a subject must not be described now, or null when a frame of it may be sent to a provider.
     *
     * A locked row and a row with authored text are never described. Otherwise
     * the subject waits $refreshSeconds of real time after its last frame was
     * sent, unless its look was made in a future the player loaded away from.
     */
    public static function mayDescribe(string $kind, int $subjectId, ?string $playthroughId, int $gamets, int $refreshSeconds, DateTimeImmutable $now): ?string
    {
        $key = self::key($kind, $subjectId, $playthroughId);
        $row = VisionDescriptionDAO::find($key['kind'], $key['id'], $key['playthrough']);
        if ($row === null) {
            return null;
        }
        if ($row['locked'] || self::hasText($row['authored'])) {
            return self::SKIP_LOCKED;
        }
        if ($row['attempted_at'] === null) {
            return null;
        }
        $waited = $now->getTimestamp() - (new DateTimeImmutable($row['attempted_at']))->getTimestamp();
        // Counting the hourly limit from this table needs an hour between two frames of one subject, whatever happens.
        if ($waited < 3600) {
            return self::SKIP_FRESH;
        }
        $fromAbandonedFuture = $kind === self::KIND_NPC && $row['gamets'] !== null && $row['gamets'] > $gamets;
        // A place whose frames never gave a look (unseen, provider failed) is tried again after the hour, not the long refresh.
        $placeWithoutLook = $kind === self::KIND_LOCATION && !self::hasText($row['description']);

        return $waited < $refreshSeconds && !$fromAbandonedFuture && !$placeWithoutLook ? self::SKIP_FRESH : null;
    }

    /**
     * Tells why a subject must not be described now at the player's request, or null when it may be.
     *
     * A locked row and a row with authored text are never described, as for
     * background frames. Otherwise only $cooldownSeconds of real time must have
     * passed since the subject's last frame was sent, so a player can refresh a
     * look on demand without being able to flood the provider.
     */
    public static function mayDescribeOnRequest(string $kind, int $subjectId, ?string $playthroughId, int $cooldownSeconds, DateTimeImmutable $now): ?string
    {
        $key = self::key($kind, $subjectId, $playthroughId);
        $row = VisionDescriptionDAO::find($key['kind'], $key['id'], $key['playthrough']);
        if ($row === null) {
            return null;
        }
        if ($row['locked'] || self::hasText($row['authored'])) {
            return self::SKIP_LOCKED;
        }
        if ($row['attempted_at'] === null) {
            return null;
        }
        $waited = $now->getTimestamp() - (new DateTimeImmutable($row['attempted_at']))->getTimestamp();

        return $waited < $cooldownSeconds ? self::SKIP_FRESH : null;
    }

    /**
     * Tells whether a prompt would show a look for a location: authored text, or text described from a frame.
     */
    public static function locationHasLook(int $locationId): bool
    {
        return self::forPrompt(self::KIND_LOCATION, $locationId, null, 0) !== null;
    }

    /**
     * Tells whether a frame of load $sessionId taken at $frameTm comes too early to describe the NPC.
     *
     * It does when a confirmed equipment change of the same load is as new as
     * the frame, or newer. A frame without a time cannot be ordered, so any
     * such change refuses it; without one it is described as before.
     */
    public static function frameIsOutdated(int $subjectId, string $playthroughId, string $sessionId, ?int $frameTm): bool
    {
        $key = self::key(self::KIND_NPC, $subjectId, $playthroughId);
        $row = VisionDescriptionDAO::find($key['kind'], $key['id'], $key['playthrough']);

        return $row !== null && $row['look_session_id'] === $sessionId && $row['equipment_tm'] !== null
            && ($frameTm === null || $frameTm <= $row['equipment_tm']);
    }

    /**
     * Records a confirmed change of an NPC's worn equipment at $equipmentTm in load $sessionId, and tells what happened.
     *
     * Only what marking the look needs is kept: the load and the newest time.
     * Within one load an equal time is a duplicate and an older one arrived
     * out of order; neither changes anything. A locked row or one with
     * authored text keeps what it shows and records nothing. Without a row,
     * one is created only when $mayCreate (a frame may still be on its way);
     * otherwise there is nothing to mark and nothing is written.
     */
    public static function recordEquipmentChange(int $subjectId, string $playthroughId, string $sessionId, int $equipmentTm, bool $mayCreate, DateTimeImmutable $now): string
    {
        $key = self::key(self::KIND_NPC, $subjectId, $playthroughId);
        $row = VisionDescriptionDAO::find($key['kind'], $key['id'], $key['playthrough']);
        if ($row === null && !$mayCreate) {
            return self::EQUIPMENT_NOT_NEEDED;
        }
        $known = $row === null ? null : self::knownEquipmentChange($row, $sessionId, $equipmentTm);
        if ($known !== null) {
            return $known;
        }
        if (VisionDescriptionDAO::saveEquipmentChange($key['kind'], $key['id'], $key['playthrough'], $sessionId, $equipmentTm, $now)) {
            return self::EQUIPMENT_RECORDED;
        }
        // The statement refused it, so a lock or a newer change came in between; the row says which.
        $row = VisionDescriptionDAO::find($key['kind'], $key['id'], $key['playthrough']);

        return ($row === null ? null : self::knownEquipmentChange($row, $sessionId, $equipmentTm)) ?? self::EQUIPMENT_OUT_OF_ORDER;
    }

    /**
     * Records that a frame of the subject is being sent to a provider; false when the row was locked meanwhile.
     */
    public static function recordAttempt(string $kind, int $subjectId, ?string $playthroughId, string $sessionId, DateTimeImmutable $now): bool
    {
        $key = self::key($kind, $subjectId, $playthroughId);

        return VisionDescriptionDAO::stampAttempt($key['kind'], $key['id'], $key['playthrough'], $sessionId, $now);
    }

    /**
     * Stores the text described from a frame; false when the row is locked or the frame is out of date, which keeps it as it is.
     *
     * $sessionId and $frameTm are the load and time of the frame; a frame
     * taken before a confirmed equipment change of its load is not stored.
     *
     * @throws InvalidArgumentException When the text is blank, too long or not valid UTF-8.
     */
    public static function storeDescription(
        string $kind,
        int $subjectId,
        ?string $playthroughId,
        string $description,
        int $gamets,
        DateTimeImmutable $now,
        ?string $sessionId = null,
        ?int $frameTm = null
    ): bool {
        $key = self::key($kind, $subjectId, $playthroughId);
        $description = trim($description);
        if ($description === '') {
            throw new InvalidArgumentException('A described look needs text.');
        }
        self::checkText($description);

        return VisionDescriptionDAO::saveDescription($key['kind'], $key['id'], $key['playthrough'], $description, $gamets, $now,
            // A location has no equipment, so its frames are never ordered and its row keeps no times.
            $key['kind'] === self::KIND_NPC ? $sessionId : null, $key['kind'] === self::KIND_NPC ? $frameTm : null);
    }

    /**
     * Writes or removes (null) the authored text of a subject; the described text stays as it is.
     *
     * @throws InvalidArgumentException When the text is too long or not valid UTF-8.
     */
    public static function putAuthored(string $kind, int $subjectId, ?string $playthroughId, ?string $authored, DateTimeImmutable $now): void
    {
        $key = self::key($kind, $subjectId, $playthroughId);
        if ($authored !== null) {
            self::checkText($authored);
        }
        VisionDescriptionDAO::saveAuthored($key['kind'], $key['id'], $key['playthrough'], $authored, $now);
    }

    /**
     * Lists a playthrough's stored looks (its NPCs and every location) for the Soulgaze Looks page.
     *
     * @return list<array{kind: string, subject_id: int, name: ?string, description: ?string, authored: ?string, locked: bool, gamets: ?int, described_at: ?string, updated_at: string}>
     */
    public static function listForPlaythrough(string $playthroughId, int $limit = 500): array
    {
        if (preg_match(self::PLAYTHROUGH_PATTERN, $playthroughId) !== 1) {
            throw new InvalidArgumentException('A playthrough id is required.');
        }

        return VisionDescriptionDAO::listForPlaythrough($playthroughId, max(1, min($limit, 500)));
    }

    /**
     * Writes the authored text and the lock of one subject together, only while it is unchanged since $expected.
     *
     * $expected is the updated_at the editor read, or null when the subject had no row. Both values are written in
     * one transaction that holds the row, so a frame stored meanwhile, or another editor, makes this answer false and
     * nothing is written. Blank authored text is stored as none, so the described text shows again.
     *
     * @throws InvalidArgumentException When the subject or the text is invalid.
     */
    public static function editLook(string $kind, int $subjectId, ?string $playthroughId, ?string $expected, ?string $authored, bool $locked, DateTimeImmutable $now): bool
    {
        $key = self::key($kind, $subjectId, $playthroughId);
        if ($authored !== null && trim($authored) === '') {
            $authored = null;
        }
        if ($authored !== null) {
            self::checkText($authored);
        }

        return (bool) VisionDescriptionDAO::transactional(static function () use ($key, $expected, $authored, $locked, $now): bool {
            if (VisionDescriptionDAO::lockedUpdatedAt($key['kind'], $key['id'], $key['playthrough']) !== $expected) {
                return false;
            }
            VisionDescriptionDAO::saveAuthored($key['kind'], $key['id'], $key['playthrough'], $authored, $now);
            VisionDescriptionDAO::saveLock($key['kind'], $key['id'], $key['playthrough'], $locked, $now);

            return true;
        });
    }

    /**
     * Forgets the described text of an unlocked subject so a later frame describes it again; the authored text stays.
     */
    public static function forgetDescription(string $kind, int $subjectId, ?string $playthroughId, DateTimeImmutable $now): bool
    {
        $key = self::key($kind, $subjectId, $playthroughId);

        return VisionDescriptionDAO::forgetDescription($key['kind'], $key['id'], $key['playthrough'], $now);
    }

    /**
     * Locks or unlocks a subject; while locked, no described frame changes its row.
     */
    public static function setLocked(string $kind, int $subjectId, ?string $playthroughId, bool $locked, DateTimeImmutable $now): void
    {
        $key = self::key($kind, $subjectId, $playthroughId);
        VisionDescriptionDAO::saveLock($key['kind'], $key['id'], $key['playthrough'], $locked, $now);
    }

    /**
     * Counts the frames sent to a provider in the last $seconds of real time.
     */
    public static function countAttemptsSince(DateTimeImmutable $now, int $seconds): int
    {
        return VisionDescriptionDAO::countAttemptsSince($now->modify("-{$seconds} seconds"));
    }

    /**
     * Counts the subjects described during one game session.
     */
    public static function countAttemptsOfSession(string $sessionId): int
    {
        return VisionDescriptionDAO::countAttemptsOfSession($sessionId);
    }

    /**
     * Returns how many seconds ago the newest frame was sent to a provider, or null when none ever was.
     */
    public static function secondsSinceNewestAttempt(DateTimeImmutable $now): ?int
    {
        $newest = VisionDescriptionDAO::newestAttempt();

        return $newest === null ? null : $now->getTimestamp() - (new DateTimeImmutable($newest))->getTimestamp();
    }

    /**
     * Tells whether a row's described look is out of date in the load the server follows for $playthroughId.
     *
     * Out of date means a confirmed equipment change of that load is recorded
     * and no frame taken after it is stored.
     *
     * @param array{look_session_id: ?string, equipment_tm: ?int, frame_tm: ?int} $row
     */
    private static function outdatedInCurrentLoad(array $row, string $playthroughId): bool
    {
        if ($row['look_session_id'] === null || $row['equipment_tm'] === null) {
            return false;
        }
        if ($row['frame_tm'] !== null && $row['frame_tm'] > $row['equipment_tm']) {
            return false;
        }

        return Playthrough::companionCommentSessionMatches($playthroughId, $row['look_session_id']);
    }

    /**
     * Returns why a reported equipment change needs no write, or null when it is new for the row.
     *
     * @param array{locked: bool, authored: ?string, look_session_id: ?string, equipment_tm: ?int} $row
     */
    private static function knownEquipmentChange(array $row, string $sessionId, int $equipmentTm): ?string
    {
        if ($row['locked'] || self::hasText($row['authored'])) {
            return self::SKIP_LOCKED;
        }
        if ($row['look_session_id'] !== $sessionId || $row['equipment_tm'] === null || $equipmentTm > $row['equipment_tm']) {
            return null;
        }

        return $equipmentTm === $row['equipment_tm'] ? self::EQUIPMENT_DUPLICATE : self::EQUIPMENT_OUT_OF_ORDER;
    }

    /**
     * Tells whether a stored text has anything to show.
     */
    private static function hasText(?string $text): bool
    {
        return $text !== null && preg_match('/\S/u', $text) === 1;
    }

    /**
     * Refuses a text that is not valid UTF-8 or longer than the stored limit.
     */
    private static function checkText(string $text): void
    {
        if (!mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > self::MAX_TEXT_LENGTH) {
            throw new InvalidArgumentException('A stored look must be valid UTF-8 of at most ' . self::MAX_TEXT_LENGTH . ' characters.');
        }
    }
}
