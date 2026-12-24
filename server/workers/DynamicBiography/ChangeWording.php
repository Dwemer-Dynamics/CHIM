<?php

/**
 * Finds the sentences of a profile text that tell how the NPC changed instead of how it is.
 *
 * A profile text replaces the old one whole, so "her laugh comes slower now"
 * or "she no longer fears the quiet" means nothing to whoever reads it. The
 * templates ask the model not to write that, and models still do, above all
 * when the last text is full of it. The check is a short list of English
 * wordings, the language the templates ask in: a miss leaves a sentence as
 * the model wrote it, and a false hit costs one more model call.
 */
declare(strict_types=1);

namespace Chim\Workers\DynamicBiography;

final class ChangeWording
{
    private const PATTERN = '/\b(?:now|still|anymore|any longer|no longer|these days|lately|nowadays|recently|in recent \w+'
        . '|(?:than|as) (?:before|ever before|(?:she|he|they|it) (?:once|used))'
        . '|(?:she|he|they|it|who|that|which) (?:once|used to)'
        . '|(?:has|have|had) (?:\w+ )?(?:begun|become|learned|learnt|softened|deepened|settled|grown|mellowed|started|dulled|faded|shifted|changed)'
        . '|(?:is|are) (?:\w+ )?(?:learning|beginning|starting) to)\b/iu';

    /**
     * Holds static operations only.
     */
    private function __construct()
    {
    }

    /**
     * Returns the sentences of $text that tell a change; a sentence the author wrote in $original is never one.
     *
     * Quoted example phrases are the NPC's own words and are not read.
     *
     * @return list<string>
     */
    public static function sentences(string $text, string $original = ''): array
    {
        $found = [];
        foreach (preg_split('/(?<=[.!?])\s+|\R+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $sentence) {
            $sentence = trim($sentence);
            $read = (string) preg_replace('/"[^"]*"|“[^”]*”/u', '', $sentence);
            if ($sentence !== '' && preg_match(self::PATTERN, $read) === 1 && !str_contains($original, $sentence)) {
                $found[] = $sentence;
            }
        }

        return $found;
    }
}
