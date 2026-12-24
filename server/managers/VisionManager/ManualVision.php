<?php

/**
 * Describes one frame the player asked for from the chat window and stores the look of the place or the targeted NPC.
 *
 * The player chose to capture, so the background switch, interval, hourly and
 * per-session caps and refresh times do not apply. A locked subject or one
 * with authored text is still never changed, a short cooldown per subject
 * keeps repeated clicks from reaching the provider, and the text is stored
 * only while the load the frame belongs to still holds, exactly as for
 * background frames. The image is never stored or logged.
 */
declare(strict_types=1);

namespace Chim\Managers\VisionManager;

use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\VisionDescription;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class ManualVision
{
    // The value of the mode field that marks a frame the player asked for.
    public const MODE = 'manual';
    // Real seconds between two frames of one subject; a click sooner is refused without a provider call.
    public const COOLDOWN_SECONDS = 20;

    // The word the model answers with when the subject cannot be seen clearly; nothing is stored then.
    private const UNSEEN = 'UNSEEN';

    private readonly Closure $clock;

    /**
     * Uses the real clock unless a test passes its own.
     *
     * @param (callable(): DateTimeImmutable)|null $clock Returns the current real time.
     */
    public function __construct(?callable $clock = null)
    {
        $this->clock = Closure::fromCallable($clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }

    /**
     * Describes one frame and stores the look, or tells why nothing was stored.
     *
     * $subjectId, $subjectName and $visibleNames are the server's own values
     * for the ids of $frame. $describer sends the image and an instruction to
     * the chosen vision connector; null means no connector is chosen. It is
     * called at most once, outside any database transaction. The attempt is
     * stamped before the call, so background vision also waits its refresh
     * time after a manual capture.
     *
     * @param list<string> $visibleNames Names of the registered NPCs in view, the only people the model may name.
     * @param (callable(string, string): string)|null $describer
     * @return array{type: string, subject?: string, name?: string, reason?: string, retry_after_seconds?: int}
     */
    public function describe(BackgroundFrame $frame, int $subjectId, string $subjectName, array $visibleNames, ?callable $describer, string $jpeg): array
    {
        if ($describer === null) {
            return self::skipped('no_connector', 0);
        }
        $now = ($this->clock)();
        $refused = VisionDescription::mayDescribeOnRequest($frame->subjectKind, $subjectId, $frame->playthroughId, self::COOLDOWN_SECONDS, $now);
        if ($refused !== null) {
            return self::skipped($refused, $refused === VisionDescription::SKIP_FRESH ? self::COOLDOWN_SECONDS : 0);
        }
        // The load the frame belongs to, captured before the call; a frame of another load is refused here.
        $capture = Playthrough::captureWorkerControl(static fn (array $control): bool =>
            $control['playthrough_id'] === $frame->playthroughId && BackgroundVision::isCurrentSession($frame));
        if ($capture['input'] !== true) {
            return self::skipped('stale_load', 0);
        }
        if (!VisionDescription::recordAttempt($frame->subjectKind, $subjectId, $frame->playthroughId, $frame->sessionId, $now)) {
            return self::skipped(VisionDescription::SKIP_LOCKED, 0);
        }

        try {
            $text = trim($describer($jpeg, BackgroundVision::instruction($frame->subjectKind, $subjectName, $visibleNames)));
        } catch (InvalidArgumentException) {
            return self::skipped('no_connector', 0);
        } catch (RuntimeException | JsonException) {
            return self::skipped('provider_failed', 0);
        }
        if ($text === '' || strcasecmp(trim($text, " \t\r\n.!\"'"), self::UNSEEN) === 0) {
            return self::skipped('not_visible', 0);
        }
        try {
            // Stored only while the captured load still holds; an answer that outlived its load is dropped.
            $published = Playthrough::withCurrentWorkerCapture($capture, static fn (): bool =>
                VisionDescription::storeDescription($frame->subjectKind, $subjectId, $frame->playthroughId, $text, $frame->gamets, $now,
                    $frame->sessionId, $frame->frameTm));
        } catch (InvalidArgumentException) {
            return self::skipped('provider_failed', 0);
        }
        if ($published['outcome'] !== Playthrough::ACCEPTED) {
            return self::skipped('stale_load', 0);
        }
        if ($published['result'] !== true) {
            // A lock set during the call, or an equipment change confirmed after the frame, keeps the row as it was.
            return self::skipped(VisionDescription::SKIP_OUTDATED_ANSWER, 0);
        }

        return ['type' => BackgroundVision::STORED, 'subject' => $frame->subjectKind, 'name' => $subjectName];
    }

    /**
     * Builds the answer for a frame whose look was not stored.
     *
     * @return array{type: string, reason: string, retry_after_seconds: int}
     */
    private static function skipped(string $reason, int $retryAfterSeconds): array
    {
        return ['type' => BackgroundVision::SKIPPED, 'reason' => $reason, 'retry_after_seconds' => $retryAfterSeconds];
    }
}
