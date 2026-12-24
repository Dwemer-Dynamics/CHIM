<?php

/**
 * Applies the game's playback report of an NPC reply (dialogue.spoken) to its context event.
 *
 * The reply is found by the queue message that delivered it. "spoken" and
 * "interrupted" mark it spoken with SpeechConfirmation::Confirmed and the
 * reason "played" or "interrupted"; an interrupted line stays in the context
 * because the player heard part of it. "skipped" cancels it. A line that is
 * no longer pending (already spoken, assumed by a rechat, or cancelled) is
 * left as it is and the report is answered as not applied, not as an error.
 * The report's gamets (game time) and gametm (PC clock tie-breaker) are kept as playback_gamets and playback_gametm.
 *
 * An older client may still send an optional "timing" object. It is ignored:
 * it is not validated and it is not stored. The spoken, interrupted or skipped
 * receipt is applied exactly as one that omits it.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Playthrough;
use Closure;
use InvalidArgumentException;

final class DialogueSpokenHandler
{
    public const TYPE = 'dialogue.spoken';
    public const RECORDED = 'dialogue.spoken.recorded';

    // Reasons stored with the closed line.
    public const PLAYED = 'played';
    public const INTERRUPTED = 'interrupted';
    public const SKIPPED = 'skipped';

    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
    private const MAX_ID_LENGTH = 128;

    /**
     * Uses the given manager, and a function returning the active playthrough ID; tests pass fakes here.
     *
     * @param Closure(): ?string $activePlaythroughId
     */
    public function __construct(private readonly ContextManager $contextManager, private readonly Closure $activePlaythroughId)
    {
    }

    /**
     * Creates a handler with the default ContextManager and the stored active playthrough.
     */
    public static function createDefault(): self
    {
        return new self(ContextManager::createDefault(), Playthrough::findActiveId(...));
    }

    /**
     * Validates one decoded report, applies it, and returns the answer to send.
     *
     * A report for another playthrough is refused with 409. An unknown
     * message, a line of another playthrough, or a request_id that is not the
     * line's own is answered 404: the report does not describe a line the
     * server knows, and retrying it cannot help.
     *
     * @throws InvalidArgumentException When the report is malformed.
     */
    public function handle(
        mixed $input,
        ?array $rechatHearers = null,
        ?string $playbackSession = null,
        bool $playing = false,
        bool $background = false
    ): DialogueSpokenResult
    {
        $report = self::validate($input);

        if (($this->activePlaythroughId)() !== $report['playthrough_id']) {
            return new DialogueSpokenResult(409, [
                'error' => 'The playthrough is not the active one; send save/loaded or save/created first.',
                'reason' => 'inactive_playthrough',
            ]);
        }

        $event = $this->contextManager->findDialogueEventByMessageId($report['message_id']);
        if ($event === null
            || $event->getPlaythroughId() !== $report['playthrough_id']
            || ($report['request_id'] !== null && $event->getRequestId() !== $report['request_id'])
        ) {
            return new DialogueSpokenResult(404, ['error' => "No dialogue line was recorded for message {$report['message_id']}."]);
        }

        $eventId = (int) $event->getId();
        $metadata = ['playback_gamets' => $report['gamets'], 'playback_gametm' => $report['gametm']];
        if ($report['status'] === PlaybackStatus::Spoken && $playbackSession !== null) {
            $metadata['playback_session_id'] = $playbackSession;
            if ($playing) {
                $metadata['multichat_playing'] = true;
            }
        }
        if ($rechatHearers !== null) {
            $metadata['rechat_hearers'] = $rechatHearers;
        }
        if ($background && $report['status'] !== PlaybackStatus::Skipped) {
            // Use the same atomic presence filter as multipart speech, before listeners see the spoken event.
            $metadata['speech_confirmation'] = SpeechConfirmation::Confirmed->value;
            $metadata['reason'] = $report['status'] === PlaybackStatus::Spoken ? self::PLAYED : self::INTERRUPTED;
            $applied = ContextEvent::settlePendingNarration(
                $eventId, DialogueStatus::Spoken->value, $event->getPayload()['text'], true, $metadata, array_values($rechatHearers ?? [])
            );
            if ($applied) {
                $this->contextManager->announceSpoken($eventId);
            }
        } else {
            $applied = match ($report['status']) {
                PlaybackStatus::Spoken => $this->contextManager->markDialogueSpoken($eventId, SpeechConfirmation::Confirmed, self::PLAYED, $metadata),
                PlaybackStatus::Interrupted => $this->contextManager->markDialogueSpoken($eventId, SpeechConfirmation::Confirmed, self::INTERRUPTED, $metadata),
                PlaybackStatus::Skipped => $this->contextManager->cancelDialogue($eventId, ['reason' => self::SKIPPED, ...$metadata]),
            };
        }

        return new DialogueSpokenResult(200, [
            'type' => self::RECORDED,
            'event_id' => $eventId,
            'dialogue_status' => $applied ? self::closedStatus($report['status'])->value : self::currentStatus($eventId),
            'applied' => $applied,
        ]);
    }

    /**
     * Applies a multipart narration receipt in one pending update.
     *
     * A full proof is spoken and played. A partial proof never counts as played: proved eligible text stays
     * under reason "partial", and an empty remainder is cancelled. A line that is already settled is left
     * unchanged and reported as not applied. The direction is not given rechat hearers by the caller.
     *
     * @param array{playthrough_id: string, message_id: int, request_id: string|null, chain_id: string|null, status: PlaybackStatus, gamets: int, gametm: int} $report
     * @param list<int>|null $hearerIds Stable IDs for a v2 Rechat receipt. Null leaves presence unchanged.
     */
    public function settleInlineNarration(
        array $report,
        bool $full,
        string $history,
        ?array $rechatHearers,
        ?array $hearerIds = null,
        ?string $playbackSession = null,
    ): DialogueSpokenResult {
        $event = $this->contextManager->findDialogueEventByMessageId($report['message_id']);
        if ($event === null
            || $event->getPlaythroughId() !== $report['playthrough_id']
            || ($report['request_id'] !== null && $event->getRequestId() !== $report['request_id'])
        ) {
            return new DialogueSpokenResult(404, ['error' => "No dialogue line was recorded for message {$report['message_id']}."]);
        }
        $eventId = (int) $event->getId();
        if ($event->getDialogueStatus() !== DialogueStatus::Pending->value) {
            return new DialogueSpokenResult(200, [
                'type' => self::RECORDED,
                'event_id' => $eventId,
                'dialogue_status' => self::currentStatus($eventId),
                'applied' => false,
            ]);
        }
        $visible = $history !== '';
        $status = $visible || $full ? DialogueStatus::Spoken->value : DialogueStatus::Cancelled->value;
        $reason = $full ? self::PLAYED : ($visible ? 'partial' : self::SKIPPED);
        $metadata = [
            'speech_confirmation' => SpeechConfirmation::Confirmed->value,
            'reason' => $reason,
            'playback_gamets' => $report['gamets'],
            'playback_gametm' => $report['gametm'],
        ];
        if ($full && $playbackSession !== null) {
            $metadata['playback_session_id'] = $playbackSession;
        }
        if ($rechatHearers !== null) {
            $metadata['rechat_hearers'] = $rechatHearers;
        }
        $applied = ContextEvent::settlePendingNarration(
            $eventId, $status, $history, $visible, $metadata, $hearerIds
        );
        if ($applied && $status === DialogueStatus::Spoken->value) {
            $this->contextManager->announceSpoken($eventId);
        }

        return new DialogueSpokenResult(200, [
            'type' => self::RECORDED,
            'event_id' => $eventId,
            'dialogue_status' => $applied ? $status : self::currentStatus($eventId),
            'applied' => $applied,
        ]);
    }

    /**
     * Checks the report fields and returns them typed.
     *
     * @return array{playthrough_id: string, message_id: int, request_id: string|null, chain_id: string|null,
     *     status: PlaybackStatus, gamets: int, gametm: int}
     * @throws InvalidArgumentException
     */
    public static function validate(mixed $input): array
    {
        if (!is_array($input) || array_is_list($input)) {
            throw new InvalidArgumentException('The request body must be a JSON object.');
        }
        if (($input['type'] ?? null) !== self::TYPE) {
            throw new InvalidArgumentException('The request type must be dialogue.spoken.');
        }

        $playthroughId = is_string($input['playthrough_id'] ?? null) ? strtolower(trim($input['playthrough_id'])) : '';
        if (preg_match(self::UUID_PATTERN, $playthroughId) !== 1) {
            throw new InvalidArgumentException('The playthrough_id field must be a UUID.');
        }
        $messageId = $input['message_id'] ?? null;
        if (!is_int($messageId) || $messageId < 1) {
            throw new InvalidArgumentException('The message_id field must be a positive integer.');
        }
        $status = is_string($input['status'] ?? null) ? PlaybackStatus::tryFrom($input['status']) : null;
        if ($status === null) {
            throw new InvalidArgumentException('The status field must be spoken, interrupted, or skipped.');
        }

        return [
            'playthrough_id' => $playthroughId,
            'message_id' => $messageId,
            'request_id' => self::optionalId($input['request_id'] ?? null, 'request_id'),
            'chain_id' => self::optionalId($input['chain_id'] ?? null, 'chain_id'),
            'status' => $status,
            'gamets' => self::gameTime($input['gamets'] ?? null, 'gamets'),
            'gametm' => self::gameTime($input['gametm'] ?? null, 'gametm'),
        ];
    }

    /**
     * Returns the status a pending line takes for a playback status.
     */
    private static function closedStatus(PlaybackStatus $status): DialogueStatus
    {
        return $status === PlaybackStatus::Skipped ? DialogueStatus::Cancelled : DialogueStatus::Spoken;
    }

    /**
     * Reads the stored status of a line that was not changed by this report.
     */
    private static function currentStatus(int $eventId): ?string
    {
        return ContextEvent::find($eventId)?->getDialogueStatus();
    }

    /**
     * Returns an optional identifier of at most MAX_ID_LENGTH characters.
     */
    private static function optionalId(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || trim($value) === '' || strlen(trim($value)) > self::MAX_ID_LENGTH) {
            throw new InvalidArgumentException("The {$field} field must be a non-empty string of at most 128 characters.");
        }

        return trim($value);
    }

    /**
     * Returns a non-negative integer game time.
     */
    private static function gameTime(mixed $value, string $field): int
    {
        if (!is_int($value) || $value < 0) {
            throw new InvalidArgumentException("The {$field} field must be a non-negative integer.");
        }

        return $value;
    }
}
