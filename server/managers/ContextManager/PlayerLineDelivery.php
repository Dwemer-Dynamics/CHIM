<?php

/**
 * Reads the optional delivery fields of the player's line in a dialogue.request: how loudly the player spoke it
 * (dialogue.speech_mode), the player's mood (dialogue.player_mood), a mood the player typed themselves
 * (dialogue.player_mood_custom) and whether the line is a Cheat Mode direction for the NPC (dialogue.compliance).
 *
 * The player chooses them in the game's chat window. The speech mode and the mood must each be one of a fixed list
 * here; any other value, an explicit null included, makes the request invalid. "normal" speech and a "neutral" mood
 * add nothing to an absent field, so they count as absent and the prompt stays exactly as it is without them. The
 * moods are the emotions memories already use (Memory::EMOTIONS) plus "neutral". A custom mood is free text, so it
 * is only accepted as one short line (see customMood()); it replaces the listed mood, so a request may not carry
 * both. How far a line is heard is decided by the game; the server only tells the answering NPC how the line was
 * spoken.
 *
 * dialogue.compliance "obey" is the chat's Cheat Mode: the text is the player's direction for the NPC, who says or
 * does it as their own idea. Nobody speaks it in the story, so it is never voiced, shown or recorded as a player line,
 * and its speech mode and mood are not used. It grants no new action; only a direct player line (input_mode standard
 * or voice) may carry it.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\Memory;
use InvalidArgumentException;

final class PlayerLineDelivery
{
    // The fields inside the request's dialogue object.
    public const SPEECH_MODE_FIELD = 'speech_mode';
    public const MOOD_FIELD = 'player_mood';
    public const CUSTOM_MOOD_FIELD = 'player_mood_custom';
    public const COMPLIANCE_FIELD = 'compliance';
    // How the player spoke the line. "normal" is the ordinary speaking voice; "close" is a low voice that the
    // group around the player hears, between a whisper and normal speech.
    public const SPEECH_MODES = ['whisper', 'close', 'normal', 'shout'];
    // The most characters a custom mood may have, as in the original chatbox.
    public const CUSTOM_MOOD_MAX_LENGTH = 80;
    // The player's mood. "neutral" is no particular mood.
    public const MOODS = ['neutral', ...Memory::EMOTIONS];
    // "obey": the NPC acts the line out as a direction, using only the actions offered on this turn.
    public const COMPLIANCE_VALUES = ['obey'];
    // The input modes of a direct player line, the only lines that may carry a compliance value.
    private const COMPLIANCE_INPUT_MODES = ['standard', 'voice'];

    /**
     * Whether the request is a Cheat Mode line: a dialogue.request whose direct player line (input_mode standard or
     * voice) carries dialogue.compliance "obey".
     *
     * @param array<string, mixed> $input The dialogue request.
     */
    public static function isCheatLine(array $input): bool
    {
        $dialogue = $input['dialogue'] ?? null;
        if (($input['type'] ?? null) !== 'dialogue.request' || !is_array($dialogue)
            || ($dialogue[self::COMPLIANCE_FIELD] ?? null) !== 'obey') {
            return false;
        }

        return in_array($dialogue['input_mode'] ?? null, self::COMPLIANCE_INPUT_MODES, true);
    }

    /**
     * Returns the line's speech mode and mood as the prompt uses them: null for a field that is absent, normal or neutral.
     *
     * Listed values are compared exactly, so "Whisper" or " shout" is refused rather than guessed at. The custom mood,
     * when given, is returned as custom_mood and the listed mood is then null. compliance is "obey" or null.
     *
     * @param array<string, mixed> $dialogue The request's dialogue object.
     * @return array{speech_mode: string|null, mood: string|null, custom_mood: string|null, compliance: string|null}
     * @throws InvalidArgumentException When a field is present but not one of its allowed values.
     */
    public static function fromDialogue(array $dialogue): array
    {
        $speechMode = self::allowedValue($dialogue, self::SPEECH_MODE_FIELD, self::SPEECH_MODES);
        $mood = self::allowedValue($dialogue, self::MOOD_FIELD, self::MOODS);
        $customMood = self::customMood($dialogue);
        if ($customMood !== null && array_key_exists(self::MOOD_FIELD, $dialogue)) {
            throw new InvalidArgumentException('The dialogue.' . self::MOOD_FIELD . ' and dialogue.' . self::CUSTOM_MOOD_FIELD
                . ' fields cannot both be given.');
        }
        $compliance = self::allowedValue($dialogue, self::COMPLIANCE_FIELD, self::COMPLIANCE_VALUES);
        if ($compliance !== null && !in_array($dialogue['input_mode'] ?? null, self::COMPLIANCE_INPUT_MODES, true)) {
            throw new InvalidArgumentException('The dialogue.' . self::COMPLIANCE_FIELD
                . ' field is only accepted on a direct player line (input_mode standard or voice).');
        }

        return [
            'speech_mode' => $speechMode === 'normal' ? null : $speechMode,
            'mood' => $mood === 'neutral' ? null : $mood,
            'custom_mood' => $customMood,
            'compliance' => $compliance,
        ];
    }

    /**
     * Returns the custom mood the player typed, or null when the field is absent.
     *
     * It must be a string of 1 to CUSTOM_MOOD_MAX_LENGTH characters once its outer spaces are trimmed, valid UTF-8,
     * on one line and without control characters, so it can only ever be one short phrase in the prompt. The prompt
     * escapes it and names it as the player's description, never as an instruction (PromptManager::lineDelivery()).
     *
     * @param array<string, mixed> $dialogue
     * @throws InvalidArgumentException When the field is present with any other value.
     */
    private static function customMood(array $dialogue): ?string
    {
        if (!array_key_exists(self::CUSTOM_MOOD_FIELD, $dialogue)) {
            return null;
        }
        $value = $dialogue[self::CUSTOM_MOOD_FIELD];
        $error = 'The dialogue.' . self::CUSTOM_MOOD_FIELD . ' field must be one line of 1 to '
            . self::CUSTOM_MOOD_MAX_LENGTH . ' characters.';
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $value) === 1) {
            throw new InvalidArgumentException($error);
        }
        $value = trim($value);
        $length = mb_strlen($value, 'UTF-8');
        if ($length === 0 || $length > self::CUSTOM_MOOD_MAX_LENGTH) {
            throw new InvalidArgumentException($error);
        }

        return $value;
    }

    /**
     * Returns the field's value when it is one of $allowed, null when the field is absent.
     *
     * The error names only the field and the allowed values, never what the client sent.
     *
     * @param array<string, mixed> $dialogue
     * @param list<string> $allowed
     * @throws InvalidArgumentException When the field is present with any other value.
     */
    private static function allowedValue(array $dialogue, string $field, array $allowed): ?string
    {
        if (!array_key_exists($field, $dialogue)) {
            return null;
        }
        $value = $dialogue[$field];
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new InvalidArgumentException("The dialogue.{$field} field must be one of: " . implode(', ', $allowed) . '.');
        }

        return $value;
    }
}
