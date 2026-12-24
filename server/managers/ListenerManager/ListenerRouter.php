<?php

/**
 * Decides who each sentence of an NPC reply is spoken to.
 *
 * Rules, applied to the active listener group of one reply:
 *
 * 1. One listener: every line goes to that listener.
 * 2. Two or more: sentences rotate round-robin through the group (sentence 1
 *    to the first listener, sentence 2 to the next...).
 * 3. A sentence that names a listener of the group goes to that listener,
 *    whatever the rotation says.
 * 4. A sentence that uses an alias ("my love" => "Varek") counts as naming the
 *    actor the alias maps to, when that actor is in the group.
 *
 * ReplyChunker cuts the reply and asks this class about each sentence, so a
 * change of listener also starts a new line.
 */
declare(strict_types=1);

namespace Chim\Managers\ListenerManager;

use Chim\Managers\ReferenceResolver\RuntimeId;
use Closure;
use InvalidArgumentException;

final class ListenerRouter
{
    /**
     * First words that are not a name on their own ("The Jarl", "El herrero").
     */
    private const NOT_A_FIRST_NAME = ['the', 'a', 'an', 'el', 'la', 'los', 'las', 'un', 'una', 'lord', 'lady', 'jarl'];

    /**
     * @param array<string, string> $aliases Alias => actor name, compared without case.
     */
    public function __construct(private readonly array $aliases = [])
    {
    }

    /**
     * Returns the active listener group named by the LLM's listener field.
     *
     * The field may name several actors ("Lydia, Varek and Faendal", "Lydia y Varek").
     * Each name is matched against the actors the request knows about; names that
     * match no one, and the speaking NPC itself, are left out. The order of the
     * field is kept, as it sets the rotation order.
     *
     * @param array<int, Listener> $candidates The actors that can be spoken to.
     * @return array<int, Listener>
     */
    public function resolveGroup(string $listenerField, array $candidates, ?string $speakerRid): array
    {
        $group = [];
        $parts = preg_split('/\s*(?:,|;|&|\/|\+|\band\b|\by\b|\be\b)\s*/iu', trim($listenerField)) ?: [];
        foreach ($parts as $part) {
            $listener = $this->matchName($part, $candidates);
            if ($listener === null || ($speakerRid !== null && self::sameRid($listener->rid, $speakerRid))) {
                continue;
            }
            foreach ($group as $member) {
                if (self::sameRid($member->rid, $listener->rid)) {
                    continue 2;
                }
            }
            $group[] = $listener;
        }

        return $group;
    }

    /**
     * Returns a function that picks the listener of each sentence of one reply, in order.
     *
     * The function receives a sentence or piece, and true when it is the rest
     * of a sentence that was cut: that piece keeps the sentence's listener
     * unless it names someone else, and does not advance the rotation.
     *
     * @param array<int, Listener> $group The active listener group; must not be empty.
     * @return Closure(string, bool): Listener
     */
    public function listenerPicker(array $group): Closure
    {
        $group = array_values($group);
        if ($group === []) {
            throw new InvalidArgumentException('A reply needs at least one listener.');
        }
        $sentenceIndex = 0;
        $current = $group[0];

        return function (string $piece, bool $continuesSentence) use ($group, &$sentenceIndex, &$current): Listener {
            // Rule 1: one listener hears everything.
            if (count($group) === 1) {
                return $group[0];
            }
            // Rule 3 and 4: a named listener wins; otherwise rule 2 rotates.
            $named = $this->mentionedListener($piece, $group);
            $current = $named ?? ($continuesSentence ? $current : $group[$sentenceIndex % count($group)]);
            if (!$continuesSentence) {
                $sentenceIndex++;
            }

            return $current;
        };
    }

    /**
     * Returns the group member a sentence names first, directly or through an alias, or null.
     *
     * @param array<int, Listener> $group
     */
    public function mentionedListener(string $sentence, array $group): ?Listener
    {
        $best = null;
        $bestOffset = PHP_INT_MAX;
        $bestLength = 0;
        $consider = function (string $phrase, Listener $listener) use ($sentence, &$best, &$bestOffset, &$bestLength): void {
            $offset = self::mentionOffset($sentence, $phrase);
            $length = mb_strlen($phrase);
            if ($offset !== null && ($offset < $bestOffset || ($offset === $bestOffset && $length > $bestLength))) {
                [$best, $bestOffset, $bestLength] = [$listener, $offset, $length];
            }
        };

        foreach ($group as $listener) {
            foreach (self::namesOf($listener->name) as $name) {
                $consider($name, $listener);
            }
        }
        foreach ($this->aliases as $alias => $target) {
            $listener = $this->matchName($target, $group);
            if ($listener !== null && trim((string) $alias) !== '') {
                $consider(trim((string) $alias), $listener);
            }
        }

        return $best;
    }

    /**
     * Returns the candidate a name or alias refers to, or null.
     *
     * A name matches an actor's full name or first name, without case; an alias
     * is first replaced by the name it maps to.
     *
     * @param array<int, Listener> $candidates
     */
    private function matchName(string $name, array $candidates): ?Listener
    {
        $name = mb_strtolower(trim($name));
        if ($name === '') {
            return null;
        }
        foreach ($this->aliases as $alias => $target) {
            if (mb_strtolower(trim((string) $alias)) === $name) {
                $name = mb_strtolower(trim($target));
                break;
            }
        }
        foreach ($candidates as $candidate) {
            if (mb_strtolower(trim($candidate->name)) === $name) {
                return $candidate;
            }
        }
        foreach ($candidates as $candidate) {
            foreach (self::namesOf($candidate->name) as $candidateName) {
                if (mb_strtolower($candidateName) === $name) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Returns the names an actor can be called by: the full name, and the first name when it has several words.
     *
     * @return array<int, string>
     */
    private static function namesOf(string $fullName): array
    {
        $fullName = trim($fullName);
        if ($fullName === '') {
            return [];
        }
        $names = [$fullName];
        $words = preg_split('/\s+/u', $fullName) ?: [];
        if (count($words) > 1 && mb_strlen($words[0]) >= 3 && !in_array(mb_strtolower($words[0]), self::NOT_A_FIRST_NAME, true)) {
            $names[] = $words[0];
        }

        return $names;
    }

    /**
     * Returns where a phrase appears in a sentence as whole words, without case, or null.
     */
    private static function mentionOffset(string $sentence, string $phrase): ?int
    {
        $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($phrase, '/') . '(?![\p{L}\p{N}])/iu';
        if (preg_match($pattern, $sentence, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return $match[0][1];
    }

    private static function sameRid(string $first, string $second): bool
    {
        return (RuntimeId::tryParse($first)?->value ?? strtoupper($first)) === (RuntimeId::tryParse($second)?->value ?? strtoupper($second));
    }
}
