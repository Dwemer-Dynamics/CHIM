<?php

/** Binds one short transcript to exact IDs offered by the game for that take. */
declare(strict_types=1);

namespace Chim\Managers\DecisionManager;

use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Closure;
use InvalidArgumentException;

final class SpeechTarget
{
    public const AMBIGUOUS = 'ambiguous';
    public const MAX_BODY_BYTES = 4096;
    public const MAX_TIMEOUT_MS = TypedChoice::TIMEOUT_MS;
    /** The core_npc.metadata key that lists how speech recognition mishears the NPC's name ("Also Heard As"). */
    public const HEARD_AS_KEY = 'heard_as';

    /** Rejects requests outside the pilot's closed, bounded wire format. */
    public static function parse(string $body): array
    {
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('Voice targeting request is too large.');
        }
        $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        $hasAimed = is_array($input) && array_key_exists('aimed_id', $input);
        if (!is_array($input) || count($input) !== ($hasAimed ? 5 : 4) || DecisionModelDriver::hasDuplicateKey($body)) {
            throw new InvalidArgumentException('Invalid voice targeting request.');
        }
        foreach (['playthrough_id', 'session_id'] as $key) {
            if (!is_string($input[$key] ?? null) ||
                preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $input[$key]) !== 1) {
                throw new InvalidArgumentException('Invalid voice targeting session.');
            }
        }
        $text = $input['text'] ?? null;
        $candidates = $input['candidates'] ?? null;
        if (!is_string($text) || trim($text) === '' || strlen($text) > 600 ||
            preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text) !== 0 ||
            !is_array($candidates) || !array_is_list($candidates) || count($candidates) < 2 || count($candidates) > 8) {
            throw new InvalidArgumentException('Invalid voice targeting input.');
        }
        $seen = [];
        foreach ($candidates as $candidate) {
            $id = $candidate['id'] ?? null;
            $name = $candidate['name'] ?? null;
            $distance = $candidate['distance'] ?? null;
            if (!is_array($candidate) || count($candidate) !== 3 ||
                !is_string($id) || preg_match('/\A[0-9A-F]{8}\z/', $id) !== 1 ||
                $id === '00000000' || $id === '00000014' || isset($seen[$id]) ||
                !is_string($name) || trim($name) === '' || strlen($name) > 96 || preg_match('/\p{Cc}/u', $name) !== 0 ||
                (!is_int($distance) && !is_float($distance)) || !is_finite((float) $distance) || $distance < 0) {
                throw new InvalidArgumentException('Invalid voice targeting candidate.');
            }
            $seen[$id] = true;
        }

        if ($hasAimed) {
            $aimedId = $input['aimed_id'];
            if (!is_string($aimedId) || !isset($seen[$aimedId])) {
                throw new InvalidArgumentException('Invalid voice targeting aimed candidate.');
            }
        }

        return $input;
    }

    // Short openers allowed before the name: "Hey Lydia, ...". Multi-word openers come before their prefix.
    private const NAME_OPENERS = ['hey there', 'hey', 'hi', 'hello', 'oi', 'yo', 'okay', 'ok', 'excuse me', 'listen', 'look'];
    // A first name shorter than this is not matched on its own ("Bo" would match too many words).
    private const MIN_FIRST_NAME_LETTERS = 3;

    /**
     * Resolves an opening spoken address, using an aimed candidate only to break a tie between matching names.
     */
    public static function namedTarget(array $input): ?string
    {
        $named = self::candidatesNamedAtStart($input);
        if (count($named) === 1) {
            return $named[0];
        }
        if (count($named) > 1) {
            $aimedId = is_string($input['aimed_id'] ?? null) ? $input['aimed_id'] : null;

            return $aimedId !== null && in_array($aimedId, $named, true) ? $aimedId : self::AMBIGUOUS;
        }

        return null;
    }

    /**
     * Returns candidate IDs so the caller can distinguish an ambiguous name from no name.
     *
     * Only a name used to address someone counts: "Lydia, wait here", "Lydia!", "Hey Lydia, wait here"
     * and "Hey Lydia wait here" name Lydia; "Lydia is coming with us" does not. The candidate's full name or
     * its first word (at least MIN_FIRST_NAME_LETTERS letters) must open the transcript, directly followed
     * by punctuation or the end, or come right after an opener. Exact names always take precedence.
     */
    public static function candidatesNamedAtStart(array $input): array {
        $openers = implode('|', array_map(static fn (string $opener): string => preg_quote($opener, '/'), self::NAME_OPENERS));
        $matches = [];
        $fullNames = [];
        foreach ($input['candidates'] as $candidate) {
            // The name as written ("J'zargo", "Jarl Balgruuf the Greater"), so apostrophes and hyphens still match.
            $words = preg_split('/\s+/u', trim($candidate['name']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $forms = [implode(' ', $words)];
            if (count($words) > 1 && mb_strlen(self::normalizeWords($words[0]), 'UTF-8') >= self::MIN_FIRST_NAME_LETTERS) {
                $forms[] = $words[0];
            }
            foreach (array_unique(array_filter($forms)) as $form) {
                $pattern = implode('\s+', array_map(static fn (string $word): string => preg_quote($word, '/'), explode(' ', $form)));
                $vocative = '/\A\s*(?:' . $pattern . '\s*(?:[,!?.:;]|\z)|(?:' . $openers . ')[\s,!?.]+' . $pattern . '(?=[\s,!?.:;]|\z))/iu';
                if (preg_match($vocative, $input['text']) === 1) {
                    if (str_contains($form, ' ')) {
                        $fullNames[] = $candidate['id'];
                    }
                    $matches[] = $candidate['id'];
                    break;
                }
            }
        }

        if ($fullNames !== []) {
            return $fullNames;
        }

        // Join a split address only before a pause. STT can repeat the boundary sound ("Gor Rags").
        $split = '/\A\s*(?:(?i:' . $openers . ')[\s,!?.]+)?([a-zA-Z]{2,16})\s+([a-zA-Z]{2,16})\s*(?:[,!?.:;]|\z)/u';
        // A greeting can replace the pause after a name in an unpunctuated transcript.
        $greeting = '/\A\s*(?i:' . $openers . ')[\s,!?.]+([a-zA-Z]{5,32})(?=[\s,!?.:;]|\z)/u';
        $address = '/\A\s*([a-zA-Z]{5,32})\s*(?:[,!?.:;]|\z)/u';
        // A greeting can make the first fragment look like a complete name. Check both words up to the pause first.
        if (preg_match($split, $input['text'], $heard) && !in_array(strtolower($heard[1]), self::NAME_OPENERS, true)) {
            $joined = self::phoneticMatches($input['candidates'], self::joinName($heard[1], $heard[2]));
            if ($joined !== []) {
                return $joined;
            }
        }
        if ($matches !== []) {
            return $matches;
        }
        if (preg_match($greeting, $input['text'], $heard) || preg_match($address, $input['text'], $heard)) {
            return self::phoneticMatches($input['candidates'], strtolower($heard[1]));
        }

        return [];
    }

    /** Rejoin two pieces of a spoken name, including a repeated boundary sound. */
    private static function joinName(string $first, string $second): string {
        $left = strtolower($first);
        $right = strtolower($second);
        // A silent e can separate the repeated sound, as in "Gore Rags".
        if (str_ends_with($left, $right[0] . 'e')) {
            $left = substr($left, 0, -1);
        }
        return $left . (str_ends_with($left, $right[0]) ? substr($right, 1) : $right);
    }

    /**
     * Find possible names within a voice order without changing its words or selecting an action.
     * Exact names take priority. A sound shared by two actors or an explicit alternative needs clarification.
     *
     * @param array<string, string> $names Offered actor names by runtime ID.
     * @return array{hints: list<array{heard: string, name: string}>, ambiguous: bool}
     */
    public static function actionNames(string $text, array $names): array {
        $candidates = [];
        $exact = [];
        foreach ($names as $id => $name) {
            $candidates[] = ['id' => $id, 'name' => $name];
            $exact[mb_strtolower(trim($name))][] = $id;
        }

        // An explicit correction supersedes the earlier target, including a previously ambiguous one.
        $parts = preg_split('/\b(?:i meant|i mean|no,? make that)\s+/iu', $text);
        $text = $parts ? end($parts) : $text;
        preg_match_all("/[\\p{L}'-]+/u", $text, $matches, PREG_OFFSET_CAPTURE);
        $words = $matches[0];
        $hints = [];
        $previousEnd = null;
        foreach ($words as $i => [$word, $offset]) {
            if ($previousEnd !== null && $offset < $previousEnd) {
                continue;
            }
            $heard = $word;
            $ids = $exact[mb_strtolower($word)] ?? [];
            $next = $words[$i + 1] ?? null;
            if ($next !== null && trim(substr($text, $offset + strlen($word), $next[1] - $offset - strlen($word))) === '') {
                $pair = $word . ' ' . $next[0];
                $pairIds = $exact[mb_strtolower($pair)] ?? [];
                if ($pairIds === [] && $ids === [] && !isset($exact[mb_strtolower($next[0])])
                    && preg_match('/^[a-z]{2,16} [a-z]{2,16}$/iD', $pair)) {
                    $pairIds = self::phoneticMatches($candidates, self::joinName($word, $next[0]));
                }
                if ($pairIds !== []) {
                    $ids = $pairIds;
                    $heard = $pair;
                }
            }
            if ($ids === [] && preg_match('/^[a-z]{5,32}$/iD', $word)) {
                $ids = self::phoneticMatches($candidates, strtolower($word));
            }
            if ($ids === []) {
                continue;
            }
            if (count($ids) > 1 || ($previousEnd !== null && preg_match('/^\s*,?\s*or\s+$/iu', substr($text, $previousEnd, $offset - $previousEnd)))) {
                return ['hints' => [], 'ambiguous' => true];
            }
            $previousEnd = $heard === $word ? $offset + strlen($word) : $next[1] + strlen($next[0]);
            if (!isset($exact[mb_strtolower($heard)]) && count($hints) < 4) {
                $hints[] = ['heard' => $heard, 'name' => $names[$ids[0]]];
            }
        }

        return ['hints' => $hints, 'ambiguous' => false];
    }

    /**
     * Fixes names that speech recognition misheard in a transcript, using only the known names of this take.
     *
     * A "heard as" alias (alias => name) is replaced by its name as a whole word. Then each name actionNames() finds by
     * sound alone is replaced by the first word of its name, which is what its strict sound rules compare: nothing
     * changes when two names sound alike, when the line offers alternatives or when the word already is a known name.
     *
     * @param array<string, string> $names Known names by any key (the listener, the party, nearby NPCs, the player).
     * @param array<string, string> $heardAs Exact misheard forms of those names, mapped to the name.
     * @return array{text: string, corrections: int}
     */
    public static function correctNames(string $text, array $names, array $heardAs = []): array {
        $corrections = 0;
        $known = array_map(static fn (string $name): string => mb_strtolower(trim($name)), $names);
        // Longest first, so "Mary Ann" is replaced before "Mary".
        uksort($heardAs, static fn (string $left, string $right): int => mb_strlen($right) <=> mb_strlen($left));
        foreach ($heardAs as $alias => $name) {
            if (in_array(mb_strtolower(trim($alias)), $known, true)) {
                continue;
            }
            $text = (string) preg_replace('/(?<![\p{L}\p{N}\'-])' . preg_quote(trim($alias), '/') . '(?![\p{L}\p{N}\'-])/iu', addcslashes($name, '\\$'), $text, -1, $count);
            $corrections += $count;
        }
        foreach (self::actionNames($text, $names)['hints'] as $hint) {
            if (preg_match("/\\A\\s*([a-zA-Z'-]{4,32})(?=\\s|\\z)/u", $hint['name'], $first) !== 1
                || strcasecmp($first[1], $hint['heard']) === 0) {
                continue;
            }
            $heard = str_replace(' ', '\s+', preg_quote($hint['heard'], '/'));
            $text = (string) preg_replace('/(?<![\p{L}\p{N}\'-])' . $heard . '(?![\p{L}\p{N}\'-])/u', $first[1], $text, -1, $count);
            $corrections += $count;
        }

        return ['text' => $text, 'corrections' => $corrections];
    }

    /** Keep competing candidates for clarification, whether the name was spoken in one piece or two. */
    private static function phoneticMatches(array $candidates, string $spoken): array {
        $matches = [];
        // Sound alone is too broad. Require close spelling too, and keep every plausible rival.
        if (in_array($spoken, self::NAME_OPENERS, true)) {
            return [];
        }
        // A final voiced s can be transcribed as "gs". Compare both readings so a close rival still blocks a guess.
        $voiced = str_ends_with($spoken, 'gs') ? substr($spoken, 0, -2) . 'z' : null;
        $sound = metaphone($spoken);
        $similar = [];
        foreach ($candidates as $candidate) {
            if (preg_match("/\\A\\s*([a-zA-Z'-]{4,32})(?=\\s|\\z)/u", $candidate['name'], $first) !== 1) {
                continue;
            }
            $name = strtolower(str_replace(["'", '-'], '', $first[1]));
            $length = min(strlen($name), strlen($spoken));
            if ($length < 4) {
                continue;
            }
            $distance = levenshtein($name, $spoken);
            $sameSound = $sound !== '' && metaphone($name) === $sound;
            $voicedDistance = $voiced === null ? null : levenshtein($name, $voiced);
            if ($distance <= 2 || ($sameSound && $distance === 3) || ($voicedDistance !== null && $voicedDistance <= 2)) {
                $similar[] = $candidate['id'];
            }
            // Require the same consonants and at most one changed vowel for the alternate reading.
            $softEnding = $voiced !== null && str_ends_with($name, 'z') && $voicedDistance <= 1
                && strlen($voiced) === strlen($name) && metaphone($name) === metaphone($voiced)
                && preg_replace('/[aeiou]/', '', $name) === preg_replace('/[aeiou]/', '', $voiced);
            // A short name can block a guess but cannot win one.
            if ($length >= 5 && $name[0] === $spoken[0]
                && ($softEnding || ($sameSound && $distance <= ($length >= 6 ? 2 : 1)))) {
                $matches[] = $candidate['id'];
            }
        }

        return $matches === [] ? [] : $similar;
    }

    /** Lowercases, turns punctuation into spaces and collapses spaces. */
    private static function normalizeWords(string $text): string
    {
        $text = (string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', mb_strtolower($text, 'UTF-8'));

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** Sends only numbered candidates to the provider and maps an accepted answer back to the offered ID. */
    public static function choose(array $input, Closure $ask, int $timeoutMs, ?Closure $cancelWhen = null): ?string
    {
        $context = [];
        $options = [];
        $offered = [];
        foreach ($input['candidates'] as $index => $candidate) {
            $key = 'c' . ($index + 1);
            $offered[$key] = $candidate['id'];
            $context[$key] = ['name' => $candidate['name'], 'distance' => $candidate['distance']];
            $options[] = ['id' => $key, 'description' => 'The player is clearly addressing candidate ' . $key . '.'];
        }
        $options[] = ['id' => self::AMBIGUOUS, 'description' => 'The player addresses someone but several offered names plausibly match.'];
        $offered[self::AMBIGUOUS] = self::AMBIGUOUS;
        $answer = $ask(new ChoiceQuestion(
            purpose: 'speech.target',
            instruction: 'Choose who the player addresses by sound and meaning. Speech recognition may split or misspell names. '
                . 'A mention, quote or proximity alone is not an address. Select the competing-names option for a tie and none for ordinary undirected speech.',
            context: ['transcript' => $input['text'], 'candidates' => $context],
            options: $options,
            fallback: ChoiceQuestion::NONE,
            allowNone: true,
            timeoutMs: min($timeoutMs, self::MAX_TIMEOUT_MS),
            cancelWhen: $cancelWhen,
            noneDescription: 'No candidate is being addressed by name or other clear cue.',
        ));

        // When an aimed target exists or the model leans toward undirected speech, let the game fall back cleanly.
        if ($answer->reason === ChoiceResult::REASON_LOW_CONFIDENCE) {
            if (is_string($input['aimed_id'] ?? null)) {
                return null;
            }
            $top = $answer->options[0] ?? null;
            $second = $answer->options[1] ?? null;
            if (($top['id'] ?? null) === ChoiceQuestion::NONE
                && ($second === null || ($top['probability'] ?? 0.0) > ($second['probability'] ?? 0.0))) {
                return null;
            }

            return self::AMBIGUOUS;
        }

        return $answer->isFromModel() ? ($offered[$answer->chosen] ?? null) : null;
    }
}
