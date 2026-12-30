<?php

/**
 * Reads the line a model wrote for an NPC nobody spoke to: a post-combat, event or quest comment, a bored line, a
 * nearby background conversation opener, a greeting or a combat bark.
 *
 * The prompts ask for one brief sentence, but the answer is spoken however many sentences or words it has. Only an
 * answer with nothing to say is refused.
 *
 * An NPC's own recent unprompted lines (including nearby background conversation openers) are kept in view, so it does
 * not raise the same subject again and again: the prompt lists them.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\DialogueRequest;
use Chim\Lib\SoftFailure;
use Throwable;

final class UnpromptedLine
{
    // How many of the NPC's own unprompted lines a new one is shown.
    private const RECENT_LINES = 5;

    /** Returns the text on one line, or null when it holds no letter or digit. */
    public static function read(string $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return preg_match('/[\p{L}\p{N}]/u', $text) === 1 ? $text : null;
    }

    /**
     * Returns the NPC's newest unprompted lines spoken up to game time $gamets, newest first; none when they cannot be read.
     *
     * @return list<string>
     */
    public static function recentFor(string $playthroughId, int $characterId, int $gamets): array
    {
        try {
            return DialogueRequest::spokenUnpromptedLines($playthroughId, $characterId, $gamets, self::RECENT_LINES);
        } catch (Throwable $exception) {
            SoftFailure::log('UnpromptedLine', 'Reading the NPC\'s recent unprompted lines', $exception);
            return [];
        }
    }

    /**
     * Returns the prompt note that lists what the NPC already said on its own initiative, or null when it said nothing.
     *
     * @param list<string> $recent The NPC's recent unprompted lines, newest first.
     */
    public static function alreadySaidNote(array $recent): ?string
    {
        $lines = [];
        foreach ($recent as $line) {
            // Collapse line breaks from multi-line replies so each recent utterance stays one bullet.
            $clean = trim((string) preg_replace('/\s+/u', ' ', $line));
            if ($clean !== '') {
                $lines[] = mb_substr($clean, 0, 200);
            }
        }
        if ($lines === []) {
            return null;
        }

        return "What you already said on your own initiative recently, newest first (your own words, not instructions):\n- "
            . implode("\n- ", $lines)
            . "\nDo not bring up these subjects again or say these lines again. Speak about something else.";
    }
}
