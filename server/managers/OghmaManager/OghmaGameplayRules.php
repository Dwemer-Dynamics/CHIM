<?php

/**
 * Holds the fixed rules of Gameplay Dynamic Oghma: hold tags and neighbours, game days, names, fact templates,
 * rumor spread and the name matching of lore heard and books.
 *
 * Nothing here reads or writes the database; GameplayOghmaWorker applies the
 * rules to the game record. Only holds, existing faction tags and NPC name
 * tags are ever written as tags, never a "!" denial and never common on a
 * level. Facts are fixed sentences filled from the event; no model is used.
 * {{player}} stands for the player and is filled in when the fact is read.
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

use Chim\Core\Entities\System\OghmaSubject;
use Chim\Managers\WorldManager\WorldManager;

final class OghmaGameplayRules
{
    public const PLAYER = '{{player}}';

    // The hold tags of the NPC articles, by the hold's name as the location catalog spells it.
    public const HOLD_TAGS = [
        'haafingar' => 'haafingar',
        'hjaalmarch' => 'hjaalmarch',
        'the pale' => 'pale',
        'winterhold' => 'winterhold',
        'eastmarch' => 'eastmarch',
        'the rift' => 'rift',
        'falkreath' => 'falkreath',
        'the reach' => 'reach',
        'whiterun' => 'whiterun',
        'solstheim' => 'solstheim',
    ];

    // Holds that share a border; Solstheim is an island, reached only when all of Skyrim knows.
    public const NEIGHBOURS = [
        'haafingar' => ['hjaalmarch', 'reach'],
        'hjaalmarch' => ['haafingar', 'reach', 'whiterun', 'pale'],
        'pale' => ['hjaalmarch', 'whiterun', 'eastmarch', 'winterhold'],
        'winterhold' => ['pale', 'eastmarch'],
        'eastmarch' => ['winterhold', 'pale', 'whiterun', 'rift'],
        'rift' => ['eastmarch', 'whiterun', 'falkreath'],
        'falkreath' => ['reach', 'whiterun', 'rift'],
        'reach' => ['haafingar', 'hjaalmarch', 'whiterun', 'falkreath'],
        'whiterun' => ['hjaalmarch', 'pale', 'eastmarch', 'rift', 'falkreath', 'reach'],
        'solstheim' => [],
    ];

    // The great factions whose officers carry the faction tag on the basic level of their article.
    public const FACTION_TAGS = [
        'thieves_guild', 'imperial_legion', 'college_of_winterhold', 'volkihar', 'dawnguard', 'skaal', 'stormcloaks',
        'companions', 'dark_brotherhood', 'thalmor', 'forsworn', 'blades',
    ];

    public const CRIMES = ['murder', 'assault', 'theft', 'pickpocket'];

    // The rumor steps, in order: where a fact goes next as game days pass.
    public const STEP_WITNESS = 'witness';
    public const STEP_HOLD = 'hold';
    public const STEP_FACTION = 'faction';
    public const STEP_NEIGHBOUR = 'neighbour';
    public const STEP_COMMON = 'common';

    // The last word of a name that is a kind of person or creature, not a person's own name ("Whiterun Guard", "Wolf").
    private const GENERIC_WORDS = [
        'guard', 'bandit', 'chief', 'outlaw', 'highwayman', 'marauder', 'plunderer', 'thug', 'thief', 'brigand', 'soldier',
        'legionnaire', 'stormcloak', 'forsworn', 'hunter', 'mage', 'warlock', 'necromancer', 'conjurer', 'vampire', 'thrall',
        'draugr', 'skeleton', 'ghost', 'wolf', 'bear', 'cat', 'sabrecat', 'troll', 'spider', 'frostbite', 'mudcrab', 'skeever',
        'horker', 'elk', 'deer', 'goat', 'cow', 'chicken', 'fox', 'hare', 'dog', 'horse', 'mammoth', 'giant', 'dragon',
        'falmer', 'chaurus', 'hagraven', 'spriggan', 'atronach', 'dremora', 'wisp', 'wispmother', 'slaughterfish', 'netch',
        'riekling', 'ash', 'spawn', 'seeker', 'lurker', 'werewolf', 'werebear', 'centurion', 'sphere', 'spider', 'assassin',
        'mercenary', 'adventurer', 'courier', 'beggar', 'citizen', 'farmer', 'miner', 'hold', 'patrol', 'sentry', 'archer',
        'warrior', 'hound', 'death', 'gargoyle', 'mudcrab', 'slaughterfish', 'imp', 'creature',
    ];

    // Words of a generic name that keep their capital: places, peoples and factions.
    private const PROPER_WORDS = [
        'whiterun', 'solitude', 'riften', 'windhelm', 'markarth', 'falkreath', 'morthal', 'dawnstar', 'winterhold', 'riverwood',
        'imperial', 'stormcloak', 'thalmor', 'forsworn', 'nord', 'khajiit', 'argonian', 'orc', 'redguard', 'breton', 'dunmer',
        'altmer', 'bosmer', 'dwemer', 'falmer', 'dremora', 'silver-blood', 'volkihar', 'dawnguard', 'skaal', 'haafingar',
        'hjaalmarch', 'eastmarch', 'reach', 'rift', 'pale', 'solstheim', 'raven', 'rock',
    ];

    /**
     * Returns the hold tag of a hold name ("The Rift" is "rift", "Whiterun Hold" is "whiterun"), or null for a name
     * that is not one of the holds.
     */
    public static function holdTag(?string $holdName): ?string
    {
        if ($holdName === null) {
            return null;
        }
        // The game names two holds with a final "Hold" (Whiterun Hold, Falkreath Hold); the tags have none.
        $name = (string) preg_replace('/\s+hold$/u', '', mb_strtolower(trim($holdName), 'UTF-8'));

        return self::HOLD_TAGS[$name] ?? self::HOLD_TAGS['the ' . $name] ?? null;
    }

    /**
     * Returns the game day a game time falls in.
     */
    public static function gameDay(int $gamets): int
    {
        return intdiv(max(0, $gamets), WorldManager::GAMETS_PER_DAY);
    }

    /**
     * Returns the tag that stands for an NPC: the tag form of its first article's topic, or null without an article.
     *
     * @param list<string> $topics
     */
    public static function nameTag(array $topics): ?string
    {
        return $topics === [] ? null : OghmaSubject::personTag($topics[0]);
    }

    /**
     * Returns how a fact names someone: the article's name, a person's own name, or "a bandit" for a kind of person.
     *
     * @param list<string> $topics
     */
    public static function personName(string $storedName, array $topics): string
    {
        if ($topics !== []) {
            return OghmaUpdateRules::subjectName($topics[0]);
        }
        $name = trim(preg_replace('/\s+/u', ' ', $storedName) ?? '');
        if ($name === '') {
            return 'someone';
        }
        $words = explode(' ', $name);
        $last = mb_strtolower((string) end($words), 'UTF-8');
        if (!in_array($last, self::GENERIC_WORDS, true)) {
            return $name;
        }
        $words = array_map(static function (string $word): string {
            $lower = mb_strtolower($word, 'UTF-8');

            return in_array($lower, self::PROPER_WORDS, true) ? $word : $lower;
        }, $words);
        $phrase = implode(' ', $words);

        return (preg_match('/^[aeiou]/i', $phrase) === 1 ? 'an ' : 'a ') . $phrase;
    }

    /**
     * Returns the death facts of one death: on the victim's article, the killer's and the place's.
     *
     * A null killer is a death without one ("died"); a null place leaves the place out of the sentence.
     *
     * @return array{victim: string, killer: ?string, place: string}
     */
    public static function deathTexts(string $victim, ?string $killer, ?string $place): array
    {
        $at = $place === null ? '' : ' at ' . $place;
        if ($killer === null) {
            $text = self::sentence("{$victim} died{$at}.");

            return ['victim' => $text, 'killer' => null, 'place' => $text];
        }

        return [
            'victim' => self::sentence("{$victim} was killed by {$killer}{$at}."),
            'killer' => self::sentence("{$killer} killed {$victim}{$at}."),
            'place' => self::sentence($place === null ? "{$victim} was killed by {$killer}." : "{$victim} was killed at {$place} by {$killer}."),
        ];
    }

    /**
     * Returns the plain fact of a death the game reported without an event.
     */
    public static function plainDeathText(string $victim): string
    {
        return "{$victim} has died.";
    }

    /**
     * Returns the fact of a witnessed crime other than murder on the victim's article, or null for another kind.
     */
    public static function crimeText(string $kind, string $victim, ?string $place): ?string
    {
        $at = $place === null ? '' : ' at ' . $place;

        return match ($kind) {
            'assault' => self::PLAYER . " was seen attacking {$victim}{$at}.",
            'theft' => self::PLAYER . " was seen stealing from {$victim}{$at}.",
            'pickpocket' => self::PLAYER . ' was caught picking ' . self::possessive($victim) . " pocket{$at}.",
            default => null,
        };
    }

    /**
     * Tells whether a death is big news: the person's article is known to everyone (a Jarl) or names a great faction
     * on its basic level (its leader or officers).
     *
     * @param list<string> $basicTags The basic level tags of the person's article.
     */
    public static function isBigNews(array $basicTags): bool
    {
        return in_array('common', $basicTags, true) || array_intersect($basicTags, self::FACTION_TAGS) !== [];
    }

    /**
     * Returns the audience tags of each rumor step of a fact, before game days are applied.
     *
     * The hold step is the hold where it happened and the holds of the person it is about; the faction step their
     * factions. Big news also reaches the neighbouring holds, then everyone (common). A step with no new tags is left
     * out.
     *
     * @param list<string> $subjectReaderTags The reader tags (holds and factions) of the person the fact is about.
     * @return array<string, list<string>>
     */
    public static function spreadPlan(?string $placeHoldTag, array $subjectReaderTags, bool $bigNews): array
    {
        $holds = array_values(array_intersect($subjectReaderTags, self::HOLD_TAGS));
        if ($placeHoldTag !== null) {
            array_unshift($holds, $placeHoldTag);
        }
        $holds = array_values(array_unique($holds));
        $factions = array_values(array_unique(array_intersect($subjectReaderTags, self::FACTION_TAGS)));
        $plan = [];
        if ($holds !== []) {
            $plan[self::STEP_HOLD] = $holds;
        }
        if ($factions !== []) {
            $plan[self::STEP_FACTION] = $factions;
        }
        if ($bigNews) {
            $neighbours = [];
            foreach ($holds as $hold) {
                array_push($neighbours, ...(self::NEIGHBOURS[$hold] ?? []));
            }
            $neighbours = array_values(array_diff(array_unique($neighbours), $holds));
            if ($neighbours !== []) {
                $plan[self::STEP_NEIGHBOUR] = $neighbours;
            }
            $plan[self::STEP_COMMON] = ['common'];
        }

        return $plan;
    }

    /**
     * Returns the game days after the fact when each rumor step arrives, from the settings; null means never.
     *
     * @param array{hold_days: int, faction_days: int, neighbour_days: int, common_days: int} $days
     */
    public static function stepDays(string $step, array $days): ?int
    {
        return match ($step) {
            self::STEP_HOLD => $days['hold_days'],
            self::STEP_FACTION => $days['faction_days'],
            self::STEP_NEIGHBOUR => $days['neighbour_days'],
            self::STEP_COMMON => $days['common_days'] > 0 ? $days['common_days'] : null,
            default => null,
        };
    }

    /**
     * Returns the names by which a spoken line can name an NPC with an article, lower case, each mapped to its topic.
     *
     * A name is the article's own name or one of its aliases, at least four letters, that no other article uses: a
     * name shared with a place or another person names nobody.
     *
     * @param list<array{topic: string, aliases: string, retrieval_phrases: string}> $index Every article.
     * @param array<string, true> $personTopics The topics of NPC articles.
     * @return array<string, string>
     */
    public static function personNames(array $index, array $personTopics): array
    {
        return self::uniqueNames($index, $personTopics, static fn (string $topic): bool => isset($personTopics[$topic]), 4);
    }

    /**
     * Returns the names by which a line can name a place or a lore article (any article that is not about an NPC), lower
     * case, each mapped to its topic: its own name or a unique alias of at least five letters.
     *
     * @param list<array{topic: string, aliases: string, retrieval_phrases: string}> $index Every article.
     * @param array<string, true> $personTopics The topics of NPC articles, left out.
     * @return array<string, string>
     */
    public static function loreNames(array $index, array $personTopics): array
    {
        return self::uniqueNames($index, $personTopics, static fn (string $topic): bool => !isset($personTopics[$topic]), 5);
    }

    /**
     * Returns "<A> beat <B> in a fight." and the like for one Background Life fight, with who was badly hurt or killed.
     *
     * @param array<string, string> $harm Names of fighters by what happened to them: 'killed' or 'hurt'.
     */
    public static function fightText(string $initiator, string $target, ?string $result, ?string $winningSide, array $harm): string
    {
        $text = match (true) {
            $result === 'victory' && $winningSide === 'aggressor' => "{$initiator} beat {$target} in a fight.",
            $result === 'victory' && $winningSide === 'defender' => "{$target} fought off {$initiator}.",
            $result === 'draw' => "{$initiator} and {$target} fought; neither came out on top.",
            default => "{$initiator} and {$target} came to blows before it was broken up.",
        };
        foreach ($harm as $name => $what) {
            $text .= $what === 'killed' ? " {$name} was killed." : " {$name} was badly hurt.";
        }

        return self::sentence($text);
    }

    /**
     * Returns the fact of a delivered Background Life letter.
     */
    public static function letterText(string $author, string $recipient): string
    {
        return self::sentence("{$author} wrote to {$recipient}.");
    }

    /**
     * Returns the fact of a follower joining or leaving the player's party.
     */
    public static function followerText(string $name, bool $joined): string
    {
        return self::sentence($joined ? "{$name} travels with " . self::PLAYER . '.' : "{$name} no longer travels with " . self::PLAYER . '.');
    }

    /**
     * Returns the rumor of a group of deaths at one place: the player's killings, or deaths by any hand.
     */
    public static function groupDeathsText(int $count, bool $byPlayer, string $place): string
    {
        return $byPlayer ? self::PLAYER . " killed {$count} people at {$place}." : "{$count} people were killed at {$place}.";
    }

    /**
     * Returns the rumor of a witnessed happening at a place, by its trigger; $details holds the victim, the shout, the
     * race and the raised one where the trigger has them.
     *
     * @param array{victim?: ?string, shout?: ?string, race?: ?string, raised?: ?string} $details
     */
    public static function happeningText(string $trigger, string $actor, string $place, array $details): string
    {
        $race = mb_strtolower(trim((string) ($details['race'] ?? '')), 'UTF-8');

        return self::sentence(match ($trigger) {
            'dragon_kill' => "{$actor} slew a dragon at {$place}.",
            'stronger_kill' => "{$actor} killed " . ($details['victim'] ?? 'someone') . ", a far stronger foe, at {$place}.",
            'dragon_soul' => "{$actor} absorbed a dragon's soul at {$place}.",
            'shout' => "{$actor} used the Thu'um" . (($details['shout'] ?? null) ? " ({$details['shout']})" : '') . " in {$place}.",
            'transform' => "{$actor} turned into " . (preg_match('/^[aeiou]/', $race) === 1 ? 'an' : 'a') . " {$race} at {$place}.",
            'reanimate' => "{$actor} raised " . ($details['raised'] ?? 'the dead') . " from the dead at {$place}.",
        });
    }

    /**
     * Returns the rumor of a hold's new Jarl, or of a hold left without one.
     */
    public static function jarlText(string $hold, ?string $jarl): string
    {
        return $jarl === null ? "{$hold} has no Jarl now." : "{$jarl} is now the Jarl of {$hold}.";
    }

    /**
     * Returns the rumor of a hold changing sides in the civil war.
     */
    public static function holdSideText(string $hold, string $side): string
    {
        return "{$hold} now belongs to " . ($side === 'sons' ? 'the Stormcloaks' : 'the Empire') . '.';
    }

    /**
     * Returns the fact of the player's first visit to a place.
     */
    public static function foundText(string $place): string
    {
        return self::PLAYER . " found {$place}.";
    }

    /**
     * Returns the names of the articles $keep accepts that no other article uses, lower case, each mapped to its topic.
     *
     * @param list<array{topic: string, aliases: string, retrieval_phrases: string}> $index
     * @param array<string, true> $personTopics
     * @param callable(string): bool $keep
     * @return array<string, string>
     */
    private static function uniqueNames(array $index, array $personTopics, callable $keep, int $minLength): array
    {
        $owners = [];
        foreach ($index as $entry) {
            $names = [str_replace('_', ' ', $entry['topic'])];
            foreach (explode(',', $entry['aliases']) as $alias) {
                $names[] = $alias;
            }
            if (isset($personTopics[$entry['topic']])) {
                $names[] = OghmaUpdateRules::subjectName($entry['topic']);
            }
            foreach ($names as $name) {
                $name = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? ''), 'UTF-8');
                if ($name !== '') {
                    $owners[$name][$entry['topic']] = true;
                }
            }
        }
        $map = [];
        foreach ($owners as $name => $topics) {
            $topic = array_key_first($topics);
            if (count($topics) === 1 && $keep((string) $topic) && mb_strlen($name, 'UTF-8') >= $minLength) {
                $map[$name] = $topic;
            }
        }

        return $map;
    }

    /**
     * Returns the topics of the NPCs a line names, as whole words, longest names first, at most $max.
     *
     * @param array<string, string> $names As returned by personNames().
     * @return list<string>
     */
    public static function namedPeople(string $text, array $names, int $max): array
    {
        if ($max <= 0 || $names === [] || trim($text) === '') {
            return [];
        }
        // A possessive names the person too: "Hulda's inn" names Hulda.
        $lower = preg_replace("/'s\\b/u", '', mb_strtolower($text, 'UTF-8')) ?? '';
        $words = ' ' . trim(preg_replace('/[^\p{L}\p{N}\'-]+/u', ' ', $lower) ?? '') . ' ';
        $found = [];
        foreach (self::candidateNames($words, $names) as $name) {
            if (str_contains($words, ' ' . $name . ' ')) {
                $found[$names[$name]] = true;
                // A longer name already matched hides the shorter names inside it.
                $words = str_replace(' ' . $name . ' ', ' ', $words);
                if (count($found) >= $max) {
                    break;
                }
            }
        }

        return array_keys($found);
    }

    /**
     * Tells whether a tag is one Gameplay Dynamic Oghma may write: lower case letters, digits and underscores.
     */
    public static function validTag(string $tag): bool
    {
        return preg_match('/^[a-z0-9_]{1,128}$/', $tag) === 1 && $tag !== 'common';
    }

    /**
     * Returns the names worth trying on a line, longest first: those whose first word is in the line.
     *
     * @param array<string, string> $names
     * @return list<string>
     */
    private static function candidateNames(string $words, array $names): array
    {
        $candidates = [];
        foreach (array_keys($names) as $name) {
            $first = explode(' ', (string) $name)[0];
            if (str_contains($words, ' ' . $first . ' ')) {
                $candidates[] = (string) $name;
            }
        }
        usort($candidates, static fn (string $a, string $b): int => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8') ?: strcmp($a, $b));

        return $candidates;
    }

    /**
     * Returns a sentence with its first letter capitalized ("a wolf killed ..." becomes "A wolf killed ...").
     */
    private static function sentence(string $text): string
    {
        return str_starts_with($text, '{{') ? $text : mb_strtoupper(mb_substr($text, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($text, 1, null, 'UTF-8');
    }

    /**
     * Returns the possessive of a name: "Hulda's", "Brynjolf's", "Ulfric Stormcloak's".
     */
    private static function possessive(string $name): string
    {
        return str_ends_with($name, 's') ? $name . "'" : $name . "'s";
    }
}
