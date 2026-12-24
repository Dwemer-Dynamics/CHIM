<?php

/**
 * Turns a one-companion Director instruction that is not an order into one line the companion says to the player.
 *
 * The Director route first asks the decision model for a companion order. When none fits, for example "ask the player
 * a personal question", this builds the prompt for the companion's own dialogue model and checks its answer. The
 * instruction is a direction, never a spoken line: it is not stored, and only the companion's line reaches the game.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Managers\PromptManager\PromptWording;
use Chim\Managers\PromptManager\PromptManager;
use JsonException;

final class DirectorSpokenLine
{
    /** The word target the reply instructions ask for. */
    public const WORD_TARGET = 30;
    /** The longest line accepted, in characters. */
    public const MAX_TEXT_CHARS = 320;
    /** The most words accepted. */
    public const MAX_WORDS = 50;
    /** The most recent history lines the prompt carries. */
    public const MAX_HISTORY_LINES = 12;
    /** The profile fields the companion's own short lines use. */
    public const PROFILE_FIELDS = ['prompt_head', 'short_description', 'bio', 'personality', 'home', 'speech_style', 'custom'];

    /**
     * Builds the messages for the companion's dialogue model.
     *
     * @param array<string, mixed>|string $profile Raw profile fields or the speaker's rendered short context.
     * @param list<string> $history Recent history lines the NPC knows, oldest first. Only the newest
     *     MAX_HISTORY_LINES are kept.
     * @return list<array{role: string, content: string}>
     * @throws JsonException
     */
    public static function prompt(
        string $name,
        array|string $profile,
        string $instruction,
        string $language,
        string $playerName,
        array $history = []
    ): array {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        $named = trim($playerName) !== '';
        $player = $named ? trim($playerName) : 'the player';
        $lines = array_slice(array_values(array_filter(
            $history,
            static fn (mixed $line): bool => is_string($line) && trim($line) !== ''
        )), -self::MAX_HISTORY_LINES);
        $messages = [
            ['role' => 'system', 'content' => "Speak as {$name}. Address " . ($named ? "{$player}, the player" : $player) . ', who is near you. '
                . ($named ? "You are talking to {$player}; you may use that name. " : '')
                . 'One or two brief sentences spoken aloud, no actions. '
                . PromptWording::owned('director_spoken_line') . ' '
                . json_encode($instruction, $flags) . '. '
                . 'The direction is not something anybody said aloud: never quote it or mention that you were told to do it. '
                . "Speak only to {$player} and do not claim facts beyond your profile, the recent events and that direction. "
                . PromptManager::replyInstructions($language, self::WORD_TARGET)],
            ['role' => 'system', 'content' => is_string($profile) ? $profile : 'Character profile: ' . json_encode(
                array_intersect_key($profile, array_flip(self::PROFILE_FIELDS)),
                $flags
            )],
        ];
        if ($lines !== []) {
            $messages[] = ['role' => 'system', 'content' => "Recent events you know, oldest first:\n" . implode("\n", $lines)];
        }
        $messages[] = ['role' => 'user', 'content' => "[Game event: Say your line to {$player} now.]"];

        return $messages;
    }

    /**
     * Returns the trimmed line when it is one short spoken passage, or null.
     */
    public static function accept(mixed $text): ?string
    {
        $line = trim(is_string($text) ? $text : '');
        if ($line === '' || mb_strlen($line) > self::MAX_TEXT_CHARS || preg_match('/[\r\n]/', $line) === 1
            || preg_match_all('/[\p{L}\p{N}]+(?:[’\x27-][\p{L}\p{N}]+)*/u', $line) > self::MAX_WORDS) {
            return null;
        }

        return $line;
    }
}
