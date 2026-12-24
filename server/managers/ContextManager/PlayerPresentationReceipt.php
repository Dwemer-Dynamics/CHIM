<?php

/** Accepts a marked player presentation receipt without changing the original utterance. */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use InvalidArgumentException;

final class PlayerPresentationReceipt
{
    /** Correlates the client observation to the exact server-issued output and active timeline. */
    public static function record(array $input, array $receipt): DialogueSpokenResult
    {
        $presentation = $input['player_presentation'];
        $outcome = $presentation['outcome'] ?? null;
        $subtitle = $presentation['subtitle_dispatched'] ?? null;
        if (!in_array($outcome, ['audio_completed', 'subtitle_only', 'interrupted', 'skipped', 'unknown'], true)
            || !is_bool($subtitle) || ($outcome === 'subtitle_only' && !$subtitle)
            || ($outcome === 'skipped' && $subtitle) || $receipt['status'] !== PlaybackStatus::Skipped) {
            throw new InvalidArgumentException('Invalid player presentation outcome.');
        }
        $queued = QueuedMessage::findById($receipt['message_id']);
        $payload = $queued?->getPayload();
        $result = $payload['result'] ?? [];
        $marker = $result['player_presentation'] ?? [];
        $playthrough = $receipt['playthrough_id'];
        $session = $input['session_id'] ?? null;
        if ($queued?->getStatus() !== MessageStatus::Delivered || $queued->getRequestScope() !== DialogueRechat::scope($queued->getRequestPayload() ?? [])
            || $queued->getMessageType() !== 'dialogue' || $queued->getRequestId() !== $receipt['request_id']
            || ($queued->getRequestPayload()['playthrough_id'] ?? null) !== $playthrough
            || ($payload['origin_request_id'] ?? null) !== $receipt['request_id']
            || $receipt['chain_id'] === null || ($payload['chain_id'] ?? null) !== $receipt['chain_id']
            || !is_string($session) || $session === '' || ($payload['session_id'] ?? null) !== $session
            || ($result['kind'] ?? null) !== 'player_line' || ($result['speaker_rid'] ?? null) !== '00000014'
            || !is_int($marker['event_id'] ?? null) || !is_int($marker['control_revision'] ?? null)
            || ($outcome === 'audio_completed' && !is_array($result['audio'] ?? null))) {
            return new DialogueSpokenResult(409, ['error' => 'player_presentation_mismatch']);
        }

        $capture = ['playthrough_id' => $playthrough, 'control_revision' => $marker['control_revision']];
        $saved = Playthrough::withCurrentWorkerCapture($capture, static fn () =>
            Playthrough::withActivePlaythrough($playthrough, static fn () =>
                $queued->isExpiredAt(new \DateTimeImmutable()) ? null : ContextEvent::recordPlayerPresentation(
                    $marker['event_id'], $playthrough, $receipt['request_id'], $receipt['chain_id'], [
                        'message_id' => $receipt['message_id'],
                        'session_id' => $session,
                        'text' => $result['speech']['text'],
                        'outcome' => $outcome,
                        'subtitle_dispatched' => $subtitle,
                        'gamets' => $receipt['gamets'],
                        'gametm' => $receipt['gametm'],
                    ]
                ), serializeDialogue: true));
        if (!isset($saved['result']['result'])) {
            return new DialogueSpokenResult(409, ['error' => 'stale_player_presentation']);
        }

        return new DialogueSpokenResult(200, ['type' => DialogueSpokenHandler::RECORDED, 'applied' => $saved['result']['result']]);
    }
}
