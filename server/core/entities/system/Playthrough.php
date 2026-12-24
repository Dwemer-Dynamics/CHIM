<?php

/**
 * Provides application-facing operations for the active playthrough and its single timeline of NPC states,
 * and for the player background each playthrough keeps.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Core\Entities\Base\AbstractPlaythrough;

class Playthrough extends AbstractPlaythrough
{
    // The outcome of a save, a load, an admission checked against the active playthrough, or a worker publication.
    public const ACCEPTED = PlaythroughDAO::ACCEPTED;
    public const REJECTED = PlaythroughDAO::REJECTED;

    /** Checks the automatic comment's load inside the active playthrough transaction. */
    public static function companionCommentSessionMatches(string $playthrough, string $session): bool
    {
        return PlaythroughDAO::companionCommentSessionMatches($playthrough, $session);
    }

    /**
     * Returns the active playthrough and its current load session, or null when there is no such load.
     *
     * @return array{playthrough_id: string, session_id: string}|null
     */
    public static function findActiveSession(): ?array
    {
        return PlaythroughDAO::findActiveSession();
    }

    /**
     * Returns the voice type the game reported for this playthrough's character, or '' when it never did.
     */
    public static function findCharacterVoiceType(string $playthroughId): string
    {
        return PlaythroughDAO::findCharacterVoiceType($playthroughId);
    }

    /**
     * Returns the ID of the playthrough the server follows, or null before the first save or load.
     */
    public static function findActiveId(): ?string
    {
        return PlaythroughDAO::findActiveId();
    }

    /**
     * Returns the character name the game reported for a playthrough, or ''.
     */
    public static function findCharacterName(string $playthroughId): string
    {
        return PlaythroughDAO::findCharacterName($playthroughId);
    }

    /**
     * Records a save: copies changed NPC states and keeps the newest $keptSaves save points.
     *
     * A save that cuts at least $archiveGap of recorded game time archives the cut as a timeline branch.
     * The same transaction stamps last_played_at and stores the reported $player values.
     * $newGame (a new game's first signal) makes the playthrough active without a save point.
     *
     * @param array<string, string|int>|null $player Validated SaveSignal player values; a missing key keeps the stored value.
     * @return array<string, mixed>
     */
    public static function recordSave(
        string $playthroughId,
        int $gamets,
        int $keptSaves,
        ?string $session = null,
        int $archiveGap = 0,
        int $keptBranches = PlaythroughDAO::DEFAULT_KEPT_BRANCHES,
        ?array $player = null,
        bool $newGame = false,
    ): array {
        return PlaythroughDAO::recordSave($playthroughId, $gamets, $keptSaves, $session, $archiveGap, $keptBranches, $player, $newGame);
    }

    /**
     * Records a load: restores NPCs to that save point and discards everything after it, context events included.
     *
     * $cancelPending cancels pending dialogue inside the same transaction.
     *
     * When what is discarded spans at least $archiveGap game time units it is archived as a pending timeline branch.
     * The same transaction stamps last_played_at and stores the reported $player values.
     *
     * @param (callable(): int)|null $cancelPending
     * @param array<string, string|int>|null $player Validated SaveSignal player values; a missing key keeps the stored value.
     * @return array<string, mixed>
     */
    public static function restoreLoad(
        string $playthroughId,
        int $gamets,
        ?callable $cancelPending = null,
        ?string $session = null,
        int $archiveGap = 0,
        int $keptBranches = PlaythroughDAO::DEFAULT_KEPT_BRANCHES,
        ?array $player = null,
    ): array {
        return PlaythroughDAO::restoreLoad($playthroughId, $gamets, $cancelPending, $session, $archiveGap, $keptBranches, $player);
    }

    /**
     * Sets or clears the player's own name for a save, active or not; writes only save_name.
     *
     * @return array{playthrough_id: string, save_name: ?string}
     */
    public static function renameSave(mixed $playthroughId, mixed $saveName): array
    {
        return PlaythroughDAO::renameSave($playthroughId, $saveName);
    }

    /**
     * Lists the newest timeline branches (rollbacks kept for the player to decide), newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function listTimelineBranches(int $limit = 50): array
    {
        return PlaythroughDAO::listTimelineBranches($limit);
    }

    /**
     * Keeps or deletes one timeline branch; the live timeline never changes.
     *
     * @return array<string, mixed>
     */
    public static function decideTimelineBranch(mixed $branchId, mixed $decision, ?string $playthroughId = null): array
    {
        return PlaythroughDAO::decideTimelineBranch($branchId, $decision, $playthroughId);
    }

    /** Returns a server-side copy of one playthrough: NPC runtime, save history, story tables and player text. */
    public static function copyNpcRuntime(string $playthroughId): ?string
    {
        return PlaythroughDAO::copyNpcRuntime($playthroughId);
    }

    /** Restores a server-created copy into its original inactive playthrough. */
    public static function restoreNpcRuntime(string $playthroughId, string $copy): bool
    {
        return PlaythroughDAO::restoreNpcRuntime($playthroughId, $copy);
    }

    /**
     * Runs a bounded database change only while $playthroughId is the active playthrough; refused with inactive_playthrough otherwise.
     *
     * The active playthrough is only compared, never used in place of the given one.
     *
     * @return array<string, mixed>
     */
    public static function withActivePlaythrough(string $playthroughId, callable $mutation, bool $serializeDialogue = false): array
    {
        return PlaythroughDAO::withActivePlaythrough($playthroughId, $mutation, $serializeDialogue);
    }

    /**
     * Reads the control revision and active playthrough a background worker captures before calling a provider.
     *
     * $reader reads the worker's bounded inputs in the same short shared-control
     * transaction; its result comes back under "input".
     *
     * @param (callable(array<string, mixed>): mixed)|null $reader
     * @return array<string, mixed>
     */
    public static function captureWorkerControl(?callable $reader = null): array
    {
        return PlaythroughDAO::captureWorkerControl($reader);
    }

    /**
     * Reads the timeline and the active playthrough's existing load session together.
     *
     * @return array{control_revision: int, playthrough_id: ?string, session_id: ?string}
     */
    public static function captureTimelineSession(): array
    {
        return PlaythroughDAO::captureTimelineSession();
    }

    /**
     * Runs a worker's bounded database publication only while its captured control revision and playthrough still hold.
     *
     * Any save, load of the same save, or switch away and back since the
     * capture makes the result stale; it is then skipped, not retried.
     *
     * @return array<string, mixed>
     */
    public static function withCurrentWorkerCapture(array $captured, callable $publication): array
    {
        return PlaythroughDAO::withCurrentWorkerCapture($captured, $publication);
    }

    /**
     * Returns the player background of exactly this playthrough, or null when it is unknown; never the active one instead.
     *
     * With $withSpeechStyle the same read also returns speech_style, with
     * $withAudience bio_known_by_all (false means private), and with
     * $withAppearance appearance (as written); otherwise the result keeps its
     * four keys.
     *
     * @return array{playthrough_id: string, background: string, revision: int, updated_at: ?string, speech_style?: string, bio_known_by_all?: bool, appearance?: string}|null
     */
    public static function readBackground(
        mixed $playthroughId,
        bool $withSpeechStyle = false,
        bool $withAudience = false,
        bool $withAppearance = false,
    ): ?array {
        return PlaythroughDAO::readBackground($playthroughId, $withSpeechStyle, $withAudience, $withAppearance);
    }

    /**
     * Replaces the player background of this playthrough if $expectedRevision is still its revision.
     *
     * Values are checked as given, without conversion: invalid ones throw
     * InvalidArgumentException. Refusals are not_found, stale_revision (also
     * for the same text) and revision_exhausted; the same text is accepted
     * with changed false and nothing written.
     *
     * @return array<string, mixed>
     */
    public static function updateBackground(mixed $playthroughId, mixed $background, mixed $expectedRevision): array
    {
        return PlaythroughDAO::updateBackground($playthroughId, $background, $expectedRevision);
    }

    /**
     * Replaces the player background and speech style together if $expectedRevision is still the background revision.
     *
     * Same checks and refusals as updateBackground(); a null style is
     * refused. Both texts already stored is accepted with changed false and
     * nothing written; a change to either one moves the shared revision on.
     * The returned background view includes speech_style.
     *
     * @return array<string, mixed>
     */
    public static function updateBackgroundAndSpeechStyle(
        mixed $playthroughId,
        mixed $background,
        mixed $speechStyle,
        mixed $expectedRevision,
    ): array {
        return PlaythroughDAO::updateBackgroundAndSpeechStyle($playthroughId, $background, $speechStyle, $expectedRevision);
    }

    /**
     * Replaces the player background with any of speech_style, bio_known_by_all and appearance if $expectedRevision is still its revision.
     *
     * Same checks and refusals as updateBackground(); bio_known_by_all must be
     * exactly true or false, and appearance is text checked as the speech
     * style, at most PlaythroughDAO::APPEARANCE_MAX_LENGTH characters. A value left out of $optional keeps what is
     * stored and is absent from the result. Everything given already stored
     * is accepted with changed false and nothing written; any change, the
     * audience alone included, moves the shared revision on.
     *
     * @param array<string, mixed> $optional
     * @return array<string, mixed>
     */
    public static function updateBackgroundWith(mixed $playthroughId, mixed $background, mixed $expectedRevision, array $optional): array
    {
        return PlaythroughDAO::updateBackgroundWith($playthroughId, $background, $expectedRevision, $optional);
    }
}
