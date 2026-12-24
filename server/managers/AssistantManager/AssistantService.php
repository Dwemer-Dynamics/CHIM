<?php

/**
 * Shapes the distro assistant's answers and holds its message limits.
 *
 * The DwemerDistro Launcher's assistant (DwemerDistro Core, through AssistantRelay) is the only brain. This class
 * turns Core's answer into what the user sees and a short spoken form for the game, and sets how long a user's
 * line may be (AssistantRunner::cleanText).
 */
declare(strict_types=1);

namespace Chim\Managers\AssistantManager;

final class AssistantService
{
    public const MAX_MESSAGE_CHARS = 2000;
    public const MAX_ANSWER_CHARS = 6000;
    public const MAX_SPOKEN_BYTES = 1024;

    /**
     * Builds the final answer with a short spoken form for the game. Text is shown as written, secrets included.
     *
     * @return array{state: string, text: string, spoken: string}
     */
    public static function answer(string $text, ?string $spoken): array
    {
        $text = trim($text);
        if (mb_strlen($text, 'UTF-8') > self::MAX_ANSWER_CHARS) {
            $text = mb_substr($text, 0, self::MAX_ANSWER_CHARS, 'UTF-8') . '…';
        }
        $spoken = trim($spoken ?? '');
        if ($spoken === '') {
            $spoken = self::firstSentences($text);
        }

        return ['state' => 'completed', 'text' => $text, 'spoken' => self::clipBytes($spoken, self::MAX_SPOKEN_BYTES)];
    }

    /**
     * Returns the first two sentences of a text, without markdown marks, for speech.
     */
    private static function firstSentences(string $text): string
    {
        $plain = trim(preg_replace(['/[*_`#>]+/', '/\s+/'], ['', ' '], $text) ?? $text);
        if (preg_match('/^(.+?[.!?])(\s+.+?[.!?])?(\s|$)/u', $plain, $match) === 1) {
            return trim($match[1] . ($match[2] ?? ''));
        }

        return $plain;
    }

    /**
     * Cuts a UTF-8 text to at most $bytes bytes on a character boundary.
     */
    private static function clipBytes(string $text, int $bytes): string
    {
        if (strlen($text) <= $bytes) {
            return $text;
        }

        return rtrim(mb_strcut($text, 0, $bytes - 3, 'UTF-8')) . '...';
    }
}
