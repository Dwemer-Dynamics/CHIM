<?php

/**
 * Checks one terminal multipart playback report against the parts this server published.
 *
 * The game reports only audio_completed, subtitle_completed or none, in the published order.
 * Text in the report is ignored. audio_completed is possible only for a part this server
 * actually gave audio. subtitle_completed completes a part even when audio was advertised,
 * because a failed download or output device falls back to the subtitle. none is the only
 * incomplete mark. History may keep only proved parts that were already eligible.
 */
declare(strict_types=1);

namespace Chim\Managers\ListenerManager;

final class InlineNarrationReceipt
{
    public const AUDIO = 'audio_completed';
    public const SUBTITLE = 'subtitle_completed';
    public const NONE = 'none';

    /**
     * Returns the history text of every part, including parts the game has not proved.
     *
     * @param array<string, mixed> $proof
     */
    public static function historyText(array $proof): string
    {
        $parts = $proof['parts'] ?? null;
        if (!is_array($parts)) {
            return '';
        }
        $texts = [];
        foreach ($parts as $part) {
            if (is_array($part) && is_string($part['history'] ?? null) && $part['history'] !== '') {
                $texts[] = $part['history'];
            }
        }

        return implode(' ', $texts);
    }

    /**
     * Returns only the NPC's own proved-eligible words. A direction is never quest or action evidence.
     *
     * @param array<string, mixed> $proof
     */
    public static function npcSpeechText(array $proof): string
    {
        $parts = $proof['parts'] ?? null;
        if (!is_array($parts)) {
            return '';
        }
        $texts = [];
        foreach ($parts as $part) {
            if (is_array($part) && ($part['npc'] ?? false) === true && is_string($part['history'] ?? null) && $part['history'] !== '') {
                $texts[] = is_string($part['npc_speech'] ?? null) ? $part['npc_speech'] : $part['history'];
            }
        }

        return implode(' ', $texts);
    }

    /**
     * Checks the report against the published proof and this playback's identity.
     *
     * @param array<string, mixed> $proof The object stored on the delivered dialogue.result.
     * @param array<string, mixed> $receipt playthrough_id, request_id, chain_id, session_id and status.
     * @return array{ok: true, full: bool, history: string, npc_speech: bool}|array{ok: false}
     */
    public static function decide(array $proof, mixed $reported, array $receipt): array
    {
        $parts = $proof['parts'] ?? null;
        if (!is_array($parts) || $parts === [] || array_is_list($parts) === false
            || ($proof['playthrough_id'] ?? null) !== ($receipt['playthrough_id'] ?? null)
            || ($proof['request_id'] ?? null) !== ($receipt['request_id'] ?? null)
            || ($proof['chain_id'] ?? null) !== ($receipt['chain_id'] ?? null)
            || !is_string($receipt['session_id'] ?? null) || $receipt['session_id'] === ''
            || ($proof['session_id'] ?? null) !== $receipt['session_id']
            || !is_array($reported) || array_is_list($reported) === false || count($reported) !== count($parts)) {
            return ['ok' => false];
        }

        $full = true;
        $history = [];
        $npcSpeech = false;
        foreach ($parts as $index => $part) {
            $status = $reported[$index] ?? null;
            if (!is_array($part) || ($part['index'] ?? null) !== $index
                || !in_array($part['role'] ?? null, ['narration', 'npc'], true)
                || !is_bool($part['audio'] ?? null) || !is_string($part['history'] ?? null)
                || !in_array($status, [self::AUDIO, self::SUBTITLE, self::NONE], true)
                || ($status === self::AUDIO && $part['audio'] !== true)) {
                return ['ok' => false];
            }
            // Any mark other than none completes the part. Audio is accepted only when this server advertised it.
            if ($status === self::NONE) {
                $full = false;
            } elseif (($part['npc'] ?? false) === true) {
                $npcSpeech = true;
            }
            if ($status !== self::NONE && $part['history'] !== '') {
                $history[] = $part['history'];
            }
        }
        $status = $receipt['status'] ?? null;
        if (($full && $status !== 'spoken') || (!$full && $status !== 'skipped')) {
            return ['ok' => false];
        }

        return [
            'ok' => true,
            'full' => $full,
            'history' => implode(' ', $history),
            'npc_speech' => $npcSpeech,
        ];
    }
}
