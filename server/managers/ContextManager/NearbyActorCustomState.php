<?php

/**
 * Bounds one plugin-authored public fact about a nearby actor before it is written into that actor's prompt row.
 *
 * The fact is something the answering NPC can observe. It is not a biography, a secret, a runtime id, or an actor
 * record. Nothing here is stored. PromptManager escapes a fact once, when it writes the row.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

final class NearbyActorCustomState
{
    // Left out by context.prompt_excluded_sections. nearby_actors leaves the facts out as well.
    public const SECTION = 'nearby_actors.custom_state';
    // One fact, after whitespace is collapsed. A longer text is left out, not cut.
    public const MAX_CHARS = 160;
    // The same fact once escaped, as written into the row.
    public const MAX_ESCAPED = 320;
    // Escaped facts for the whole nearby_actors section. A fact that no longer fits is left out.
    public const MAX_TOTAL_CHARS = 640;

    /**
     * Returns the nearby actor rows a fact may name, or [] when they are not the admitted list.
     *
     * @return list<mixed>
     */
    public static function rows(mixed $actors): array
    {
        return is_array($actors) && array_is_list($actors) ? $actors : [];
    }

    /**
     * Tells whether the text is only whitespace, so a stored fact at that row can be removed.
     *
     * Unusable text, including text that is not valid UTF-8, is not blank.
     */
    public static function isBlank(string $text): bool
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            return false;
        }
        $line = preg_replace(['/\p{Cf}+/u', '/[\s\p{Z}\p{Cc}]+/u'], ['', ' '], $text);

        return is_string($line) && trim($line) === '';
    }

    /**
     * Returns the fact as one line, not escaped, or '' when it is blank or unusable.
     *
     * Format characters are removed. Whitespace, line breaks and other control characters collapse to one space.
     * Text that is not valid UTF-8, or longer than the bounds above, is left out.
     */
    public static function line(mixed $text): string
    {
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > self::MAX_CHARS) {
            return '';
        }
        $line = preg_replace(['/\p{Cf}+/u', '/[\s\p{Z}\p{Cc}]+/u'], ['', ' '], $text);
        $line = is_string($line) ? trim($line) : '';
        if ($line === '' || mb_strlen($line) > self::MAX_CHARS || self::escapedLength($line) > self::MAX_ESCAPED) {
            return '';
        }

        return $line;
    }

    /**
     * Returns the fact escaped once for a nearby_actors row, or '' when it is unusable.
     */
    public static function escaped(mixed $text): string
    {
        $line = self::line($text);

        return $line === '' ? '' : htmlspecialchars($line, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Tells whether these one-line facts stay inside the section bound, measured after escaping.
     *
     * @param array<int, string> $facts
     */
    public static function withinTotal(array $facts): bool
    {
        $total = 0;
        foreach ($facts as $fact) {
            if (!is_string($fact)) {
                return false;
            }
            $total += self::escapedLength($fact);
            if ($total > self::MAX_TOTAL_CHARS) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns how long the fact is once escaped the way the prompt writes it.
     */
    public static function escapedLength(string $line): int
    {
        return mb_strlen(htmlspecialchars($line, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8'));
    }
}
