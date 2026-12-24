<?php

/**
 * Finds place names written with typos: each candidate gets a score from 0 to 1, and only close ones count.
 *
 * Names are compared without case, accents or punctuation. The score is 1 minus the typos (a letter missing,
 * added, changed or swapped with its neighbour) divided by the longer length. A name of fewer than MIN_FUZZY
 * letters must be written exactly, since one typo would turn an ordinary word into a place.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

final class PlaceNameMatcher
{
    // The lowest score that still counts as the name: about one typo in six letters, two in eleven.
    public const MIN_SCORE = 0.82;
    // A name must beat the next one by this much, or the text could mean either and nothing is chosen.
    public const MIN_LEAD = 0.05;
    // Shortest name, spaces and a leading "the" left out, that may be written with a typo: "the gift" is not The Rift.
    public const MIN_FUZZY = 6;

    /**
     * Returns how close two names are: 1 for the same name, 0 when they are too far apart to be a typo.
     */
    public static function score(string $written, string $name): float
    {
        $written = self::normalize($written);
        $name = self::normalize($name);
        if ($written === '' || $name === '') {
            return 0.0;
        }

        return max(self::closeness($written, $name), self::closeness(self::withoutArticle($written), self::withoutArticle($name)));
    }

    /**
     * Returns the key of the name that was meant and its score, or null when none is close or two are equally so.
     *
     * Equal names count as one: the first of them wins.
     *
     * @param array<int|string, string> $names
     * @return array{key: int|string, score: float}|null
     */
    public static function best(string $written, array $names): ?array
    {
        $best = null;
        $next = 0.0;
        foreach ($names as $key => $name) {
            $score = self::score($written, $name);
            if ($score < self::MIN_SCORE || ($best !== null && self::normalize($name) === self::normalize($names[$best['key']]))) {
                continue;
            }
            if ($best === null || $score > $best['score']) {
                $next = $best['score'] ?? 0.0;
                $best = ['key' => $key, 'score' => $score];
            } else {
                $next = max($next, $score);
            }
        }

        return $best === null || $best['score'] - $next < self::MIN_LEAD ? null : $best;
    }

    /**
     * Returns the names a text mentions, with typos or not, and the score of each, best first.
     *
     * Where several names fit the same words, only the closest ones stay, so a misspelled name does not also
     * bring up its neighbours.
     *
     * @param list<string> $names
     * @return array<string, float>
     */
    public static function mentioned(string $text, array $names): array
    {
        $words = self::normalize($text) === '' ? [] : explode(' ', self::normalize($text));
        $hits = [];
        foreach (array_unique($names) as $name) {
            foreach (array_unique([self::normalize($name), self::withoutArticle(self::normalize($name))]) as $wanted) {
                $size = substr_count($wanted, ' ') + 1;
                // One word more or less, for a name written together or split in two.
                foreach (array_unique([$size, max(1, $size - 1), $size + 1]) as $count) {
                    for ($at = 0; $wanted !== '' && $at + $count <= count($words); ++$at) {
                        $score = self::closeness(implode(' ', array_slice($words, $at, $count)), $wanted);
                        if ($score >= self::MIN_SCORE) {
                            $hits[] = ['name' => (string) $name, 'score' => $score, 'from' => $at, 'to' => $at + $count];
                        }
                    }
                }
            }
        }
        usort($hits, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $found = [];
        $kept = [];
        foreach ($hits as $hit) {
            foreach ($kept as $other) {
                if ($hit['from'] < $other['to'] && $other['from'] < $hit['to'] && $hit['score'] < $other['score']) {
                    continue 2;
                }
            }
            $kept[] = $hit;
            $found[$hit['name']] ??= $hit['score'];
        }

        return $found;
    }

    /**
     * Returns the score of two normalized names, or 0 when it would be under MIN_SCORE.
     */
    private static function closeness(string $written, string $name): float
    {
        if ($written === $name) {
            return 1.0;
        }
        $length = max(mb_strlen($written), mb_strlen($name));
        $allowed = (int) floor($length * (1 - self::MIN_SCORE) + 1e-9);
        // Typos rarely touch the first letter, while ordinary words often differ from a place only there.
        if ($allowed < 1 || mb_strlen((string) preg_replace('/^the | /u', '', $name)) < self::MIN_FUZZY || mb_substr($written, 0, 1) !== mb_substr($name, 0, 1)
            || abs(mb_strlen($written) - mb_strlen($name)) > $allowed
            // A cheap bound first: a swap counts two there, and a changed letter up to four bytes.
            || levenshtein($written, $name) > $allowed * 4) {
            return 0.0;
        }
        $typos = self::typos(mb_str_split($written), mb_str_split($name));

        return $typos > $allowed ? 0.0 : 1 - $typos / $length;
    }

    /**
     * Counts the letters missing, added, changed or swapped with their neighbour between two names.
     *
     * @param list<string> $a
     * @param list<string> $b
     */
    private static function typos(array $a, array $b): int
    {
        $before = [];
        $last = range(0, count($b));
        foreach ($a as $i => $letter) {
            $row = [$i + 1];
            foreach ($b as $j => $other) {
                $row[$j + 1] = min($last[$j + 1] + 1, $row[$j] + 1, $last[$j] + ($letter === $other ? 0 : 1));
                if ($i > 0 && $j > 0 && $letter === $b[$j - 1] && $a[$i - 1] === $other) {
                    $row[$j + 1] = min($row[$j + 1], $before[$j - 1] + 1);
                }
            }
            $before = $last;
            $last = $row;
        }

        return $last[count($b)];
    }

    /**
     * Lowercases a text, drops accents and apostrophes and turns other punctuation into single spaces.
     */
    private static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        if (class_exists(\Normalizer::class)) {
            $text = (string) preg_replace('/\p{Mn}+/u', '', \Normalizer::normalize($text, \Normalizer::FORM_D) ?: $text);
        }
        $text = (string) preg_replace("/['’`]/u", '', $text);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text));
    }

    /**
     * Drops a leading "the" when two words or more remain: "the drunken huntsman", but not "the pit".
     */
    private static function withoutArticle(string $name): string
    {
        return preg_match('/^the (\S+ .+)$/u', $name, $match) === 1 ? $match[1] : $name;
    }
}
