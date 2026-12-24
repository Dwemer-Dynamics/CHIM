<?php

/**
 * Holds the Oghma knowledge rules: who may know which level of an article, how authored additions
 * and a playthrough's dynamic appends join a supplied article, which topics fit a line and place,
 * and how many articles reach a prompt.
 *
 * Every rule here works on plain values and never touches the database.
 * Topics, tags and texts are read and checked by OghmaValues, the same way
 * authored additions and the offline importer read and check them.
 *
 * Access is decided per level, advanced first:
 *
 * 1. A !tag in the level's tags that the NPC has denies the level, even to a
 *    "knowall" NPC.
 * 2. A level whose tags hold no positive tag is open to everyone.
 * 3. "common" opens the basic level to everyone. It also opens standalone
 *    advanced text when no other positive tag is present.
 * 4. A positive tag the NPC has opens the level.
 * 5. "knowall" opens the advanced level only.
 *
 * The advanced text is used when it is allowed and not empty; otherwise the
 * basic level is decided on its own. "common" and "esoteric" describe
 * articles and are never taken from an NPC's tags. Where the article is and
 * what the player said only choose which topics are looked at; they never
 * grant a level. Stored race, faction, always-include and version columns
 * are not read here.
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

use Chim\Core\Entities\System\OghmaValues;

final class OghmaRules
{
    // Where the returned text comes from: the supplied article, the article with authored text appended, or a custom-only topic.
    public const SOURCE_FACTORY = 'factory';
    public const SOURCE_FACTORY_CUSTOM = 'factory+custom';
    public const SOURCE_CUSTOM = 'custom';
    // Added to the source when the playthrough's dynamic appends (core_oghma_update) took part, e.g. "factory+custom+dynamic".
    public const SOURCE_DYNAMIC_SUFFIX = '+dynamic';
    // Room kept at the end of an article for its dynamic appends, newest kept first.
    public const DYNAMIC_TAIL_CHARS = 800;

    // Tags with a meaning of their own, besides OghmaValues::TAG_COMMON.
    public const TAG_ESOTERIC = 'esoteric';
    public const TAG_KNOWALL = 'knowall';

    // Limits on retrieval, so a prompt never grows without bound. They are starting values to measure against the real catalog.
    public const MAX_INPUT_CHARS = 4000;
    public const MAX_CANDIDATES = 200;
    public const DEFAULT_ARTICLES = 3;
    public const MAX_ARTICLES = 5;
    public const MAX_ARTICLE_CHARS = 2000;
    public const MAX_TOTAL_CHARS = 5000;

    // Shorter names are too likely to match by accident.
    private const MIN_PHRASE_LENGTH = 3;

    /** The most topics a lore question may offer the decision connector. */
    public const SHORTLIST_LIMIT = 12;

    /**
     * Words of the lore-question wording itself. They never put a topic on the shortlist.
     *
     * @var array<string, true>
     */
    private const SHORTLIST_SKIP = [
        'tell' => true, 'teach' => true, 'explain' => true, 'describe' => true, 'discuss' => true,
        'about' => true, 'what' => true, 'know' => true, 'heard' => true, 'you' => true, 'the' => true,
        'and' => true, 'for' => true, 'of' => true, 'lore' => true, 'history' => true, 'story' => true,
        'details' => true, 'information' => true, 'background' => true, 'please' => true, 'those' => true,
        'them' => true, 'this' => true, 'that' => true, 'from' => true, 'with' => true, 'your' => true,
        'have' => true, 'did' => true, 'does' => true, 'anything' => true, 'me' => true, 'us' => true,
        'do' => true, 'not' => true, 'never' => true, 'mind' => true, 'forget' => true,
    ];

    // Below this many characters of room left, another article is not worth starting.
    private const MIN_USEFUL_CHARS = 200;

    /**
     * Returns the tags an NPC knows by: no tags when it has none, never "knowall" by default.
     *
     * Denials, "common" and "esoteric" describe articles, so an NPC cannot hold them.
     *
     * @return list<string>
     */
    public static function npcTags(?string $knowledgeTags): array
    {
        return array_values(array_filter(
            OghmaValues::parseTags($knowledgeTags),
            static fn (string $tag): bool => $tag[0] !== '!' && $tag !== OghmaValues::TAG_COMMON && $tag !== self::TAG_ESOTERIC
        ));
    }

    /**
     * Tells whether an NPC with these tags may know one level of an article with these level tags.
     *
     * @param list<string> $levelTags
     * @param list<string> $npcTags As returned by npcTags().
     * @param bool $standalone Whether there is no supplied article for the topic.
     */
    public static function levelAllows(array $levelTags, array $npcTags, string $level, bool $standalone = false): bool
    {
        $npc = array_flip($npcTags);
        $positive = [];
        foreach ($levelTags as $tag) {
            if ($tag[0] === '!') {
                if (isset($npc[substr($tag, 1)])) {
                    return false;
                }
                continue;
            }
            $positive[] = $tag;
        }

        if ($positive === []) {
            return true;
        }
        if (in_array(OghmaValues::TAG_COMMON, $positive, true)
            && ($level === OghmaValues::LEVEL_BASIC || ($standalone && count($positive) === 1))) {
            return true;
        }
        foreach ($positive as $tag) {
            if (isset($npc[$tag])) {
                return true;
            }
        }

        return $level === OghmaValues::LEVEL_ADVANCED && isset($npc[self::TAG_KNOWALL]);
    }

    /**
     * Chooses what an NPC knows of one topic, or returns null when it knows nothing of it.
     *
     * The supplied text of a level gets the authored text of the same level
     * appended after a blank line, then the playthrough's dynamic appends of
     * that level, oldest first. At the advanced level each dynamic append
     * gives its basic text and then its advanced text, since an advanced
     * reader knows what a basic reader knows; an article with no advanced
     * text of its own but advanced appends starts from its basic text there.
     * Authored and dynamic tags join the supplied
     * tags of that level only. Empty values change nothing. Dynamic text keeps
     * a tail of at most DYNAMIC_TAIL_CHARS, newest first, and the earlier text
     * is shortened to leave room for it, so a long article never hides the
     * latest change in the world. Dynamic appends alone never make a topic.
     *
     * A gameplay fact (an append with an "audience") is read only by an NPC
     * whose tags its audience names, or by everyone once the audience names
     * common. It never opens the rest of the article: an NPC that may read no
     * level of the article gets only the gameplay facts it may read.
     *
     * @param array{factory: ?array<string, string>, custom: ?array<string, mixed>, dynamic?: list<array<string, mixed>>} $article
     * @param list<string> $npcTags As returned by npcTags().
     * @param bool $knowsAll Reads every level and every append whatever the tags, for a narrator left without tags.
     * @return array{topic: string, source: string, access: string, content: string, tail?: string}|null With "tail" (the
     *     dynamic text that ends content) when dynamic appends took part; boundArticles() removes it.
     */
    public static function selectArticle(string $topic, array $article, array $npcTags, bool $knowsAll = false): ?array
    {
        $factory = $article['factory'] ?? null;
        $custom = $article['custom'] ?? null;
        $dynamic = $knowsAll ? ($article['dynamic'] ?? []) : self::readableAppends($article['dynamic'] ?? [], $npcTags);
        if ($factory === null && $custom === null) {
            return null;
        }

        foreach ([OghmaValues::LEVEL_ADVANCED, OghmaValues::LEVEL_BASIC] as $level) {
            $factoryText = trim((string) ($factory[$level . '_text'] ?? ''));
            $customText = trim((string) ($custom[$level . '_text'] ?? ''));
            $base = implode("\n\n", array_filter([$factoryText, $customText], static fn (string $text): bool => $text !== ''));
            $dynamicText = self::dynamicTail($dynamic, $level);
            if ($level === OghmaValues::LEVEL_ADVANCED) {
                // The advanced level has nothing of its own: leave the article to the basic level, as before.
                if ($base === '' && $dynamicText === '') {
                    continue;
                }
                // An advanced reader knows what a basic reader knows: each append's basic text comes before its
                // advanced text, and an article without advanced text of its own starts from its basic text.
                if ($base === '') {
                    $base = self::levelBase($factory, $custom, OghmaValues::LEVEL_BASIC);
                }
                $dynamicText = self::dynamicTail($dynamic, $level, true);
            }
            $content = self::joinWithTail($base, $dynamicText);
            if ($content === '') {
                continue;
            }

            $dynamicTags = [];
            foreach ($dynamic as $append) {
                array_push($dynamicTags, ...OghmaValues::parseTags($append[$level . '_tags'] ?? null));
            }
            $levelTags = array_values(array_unique([
                ...OghmaValues::parseTags($factory[$level . '_tags'] ?? null),
                ...OghmaValues::parseTags($custom[$level . '_tags'] ?? null),
                ...$dynamicTags,
            ]));
            if (!$knowsAll && !self::levelAllows($levelTags, $npcTags, $level, $factory === null)) {
                continue;
            }

            $source = self::SOURCE_FACTORY;
            if ($factory === null) {
                $source = self::SOURCE_CUSTOM;
            } elseif ($customText !== '') {
                $source = self::SOURCE_FACTORY_CUSTOM;
            }
            if ($dynamicText !== '' || $dynamicTags !== []) {
                $source .= self::SOURCE_DYNAMIC_SUFFIX;
            }

            $selected = ['topic' => $topic, 'source' => $source, 'access' => $level, 'content' => $content];
            if ($dynamicText !== '') {
                // Kept for boundArticles(), which may cut the article again and must keep the newest appends.
                $selected['tail'] = $dynamicText;
            }

            return $selected;
        }

        // No level is readable: a gameplay fact this NPC witnessed or heard of is still given, alone.
        $facts = array_values(array_filter($dynamic, static fn (array $append): bool => ($append['audience'] ?? null) !== null));
        $factText = self::dynamicTail($facts, OghmaValues::LEVEL_BASIC);
        if ($factText === '') {
            return null;
        }

        return [
            'topic' => $topic,
            'source' => ($factory === null ? self::SOURCE_CUSTOM : self::SOURCE_FACTORY) . self::SOURCE_DYNAMIC_SUFFIX,
            'access' => OghmaValues::LEVEL_BASIC,
            'content' => $factText,
            'tail' => $factText,
        ];
    }

    /**
     * Returns the article without its gameplay facts, for an NPC that does not learn from play.
     *
     * @param array<string, array<string, mixed>> $combined As returned by OghmaArticle::combinedFor().
     * @return array<string, array<string, mixed>>
     */
    public static function withoutGameplayFacts(array $combined): array
    {
        foreach ($combined as $topic => $article) {
            if (isset($article['dynamic'])) {
                $combined[$topic]['dynamic'] = array_values(array_filter(
                    $article['dynamic'],
                    static fn (array $append): bool => ($append['audience'] ?? null) === null
                ));
            }
        }

        return $combined;
    }

    /**
     * Returns the dynamic appends an NPC may read: every append without an audience, and each gameplay fact whose
     * audience names one of the NPC's tags or common.
     *
     * @param list<array<string, mixed>> $dynamic
     * @param list<string> $npcTags
     * @return list<array<string, mixed>>
     */
    private static function readableAppends(array $dynamic, array $npcTags): array
    {
        return array_values(array_filter($dynamic, static function (array $append) use ($npcTags): bool {
            $audience = $append['audience'] ?? null;

            return !is_array($audience) || in_array(OghmaValues::TAG_COMMON, $audience, true) || array_intersect($audience, $npcTags) !== [];
        }));
    }

    /**
     * Returns a level's factory and custom text joined, or '' when it has none.
     *
     * @param ?array<string, mixed> $factory
     * @param ?array<string, mixed> $custom
     */
    private static function levelBase(?array $factory, ?array $custom, string $level): string
    {
        $texts = [trim((string) ($factory[$level . '_text'] ?? '')), trim((string) ($custom[$level . '_text'] ?? ''))];

        return implode("\n\n", array_filter($texts, static fn (string $text): bool => $text !== ''));
    }

    /**
     * Returns one level's dynamic texts joined oldest first, dropping the oldest until they fit DYNAMIC_TAIL_CHARS.
     * With $withBasic (the advanced level), each append gives its basic text and then its advanced text.
     *
     * @param list<array<string, mixed>> $dynamic
     */
    private static function dynamicTail(array $dynamic, string $level, bool $withBasic = false): string
    {
        $texts = [];
        foreach ($dynamic as $append) {
            $own = trim((string) ($append[$level . '_text'] ?? ''));
            if ($withBasic) {
                $basic = trim((string) ($append[OghmaValues::LEVEL_BASIC . '_text'] ?? ''));
                if ($basic !== '' && $basic !== $own) {
                    $texts[] = $basic;
                }
            }
            if ($own !== '') {
                $texts[] = $own;
            }
        }
        while ($texts !== [] && mb_strlen(implode("\n\n", $texts), 'UTF-8') > self::DYNAMIC_TAIL_CHARS) {
            if (count($texts) === 1) {
                return self::cut($texts[0], self::DYNAMIC_TAIL_CHARS);
            }
            array_shift($texts);
        }

        return implode("\n\n", $texts);
    }

    /**
     * Joins a level's earlier text and its dynamic tail within MAX_ARTICLE_CHARS, shortening only the earlier text.
     */
    private static function joinWithTail(string $base, string $tail): string
    {
        return self::joinWithin($base, $tail, self::MAX_ARTICLE_CHARS);
    }

    /**
     * Joins earlier text and a dynamic tail that already fits $limit, shortening only the earlier text; earlier
     * text left with less than MIN_USEFUL_CHARS of room is dropped.
     */
    private static function joinWithin(string $base, string $tail, int $limit): string
    {
        if ($tail === '') {
            return $base;
        }
        if ($base === '') {
            return $tail;
        }
        $room = $limit - mb_strlen($tail, 'UTF-8') - 2;
        if ($room < self::MIN_USEFUL_CHARS) {
            return $tail;
        }
        if (mb_strlen($base, 'UTF-8') > $room) {
            $base = self::cut($base, $room);
        }

        return $base . "\n\n" . $tail;
    }

    /**
     * Shortens a dynamic tail to $limit characters by dropping its oldest appends; a single append too long is cut.
     */
    private static function fitTail(string $tail, int $limit): string
    {
        $texts = explode("\n\n", $tail);
        while (count($texts) > 1 && mb_strlen(implode("\n\n", $texts), 'UTF-8') > $limit) {
            array_shift($texts);
        }

        return self::cut(implode("\n\n", $texts), $limit);
    }

    /**
     * Chooses what an NPC knows of each candidate topic, in the order given, each topic once.
     *
     * @param list<string> $topics Candidates, best first.
     * @param array<string, array{factory: ?array<string, string>, custom: ?array<string, mixed>}> $combined
     * @param list<string> $npcTags As returned by npcTags().
     * @param bool $knowsAll Reads every level and every append whatever the tags; see selectArticle().
     * @return list<array{topic: string, source: string, access: string, content: string}>
     */
    public static function selectKnown(array $topics, array $combined, array $npcTags, bool $knowsAll = false): array
    {
        $known = [];
        foreach ($topics as $topic) {
            if (!isset($combined[$topic])) {
                continue;
            }
            $article = self::selectArticle($topic, $combined[$topic], $npcTags, $knowsAll);
            if ($article !== null) {
                $known[] = $article;
            }
        }

        return $known;
    }

    /**
     * Orders the topics worth looking at for this line and place, best first, at most MAX_CANDIDATES.
     *
     * A topic named in the player's line comes first: longer names before
     * shorter ones, then the earliest in the line. Topics given in
     * $alwaysTopics come next, in that order. A topic whose name is the
     * current location comes last. Ties go by topic, so the order never
     * changes between two identical requests. Names are matched as whole
     * words, ignoring case and punctuation.
     *
     * @param list<array{topic: string, aliases: string, retrieval_phrases: string}> $index
     * @param list<string> $alwaysTopics Extra topics to place after the line and before the location. Retrieval passes none.
     * @return list<string>
     */
    public static function rankTopics(array $index, ?string $locationName, ?string $playerText, array $alwaysTopics = []): array
    {
        $groups = self::topicGroups($index, $locationName, $playerText);

        return self::orderTopics($groups['line'], $alwaysTopics, $groups['location']);
    }

    /**
     * Returns the topics named in the line, best first, and the topics named exactly like the location, by topic.
     *
     * The line's topics are ordered as rankTopics() orders them: longer names
     * before shorter ones, then the earliest in the line, then by topic. A
     * topic may be in both lists; orderTopics() keeps its first place.
     *
     * @param list<array{topic: string, aliases: string, retrieval_phrases: string}> $index
     * @return array{line: list<string>, location: list<string>}
     */
    public static function topicGroups(array $index, ?string $locationName, ?string $playerText): array
    {
        $line = ' ' . self::searchText(mb_substr($playerText ?? '', 0, self::MAX_INPUT_CHARS, 'UTF-8')) . ' ';
        $location = self::searchText(mb_substr($locationName ?? '', 0, self::MAX_INPUT_CHARS, 'UTF-8'));
        if (trim($line) === '' && $location === '') {
            return ['line' => [], 'location' => []];
        }

        // The best place of each topic named in the line, and every topic one of whose names is the location.
        $places = [];
        $located = [];
        foreach ($index as $entry) {
            $best = $places[$entry['topic']] ?? null;
            foreach (self::namesOf($entry) as $name) {
                $position = strpos($line, ' ' . $name . ' ');
                if ($position !== false) {
                    $candidate = [-strlen($name), $position];
                    $best = $best === null || $candidate < $best ? $candidate : $best;
                }
                if ($name === $location) {
                    $located[$entry['topic']] = true;
                }
            }
            if ($best !== null) {
                $places[$entry['topic']] = $best;
            }
        }

        $matches = [];
        foreach ($places as $topic => $place) {
            $matches[] = [...$place, (string) $topic];
        }
        sort($matches);
        $located = array_map('strval', array_keys($located));
        sort($located);

        return ['line' => array_column($matches, 2), 'location' => $located];
    }

    /**
     * Joins groups of candidate topics in the order given, each topic once at its first place, at most MAX_CANDIDATES.
     *
     * @param list<string> ...$groups Best group first, each best first.
     * @return list<string>
     */
    public static function orderTopics(array ...$groups): array
    {
        $topics = [];
        foreach ($groups as $group) {
            foreach ($group as $topic) {
                $topics[$topic] ??= count($topics);
            }
        }

        return array_slice(array_map('strval', array_keys($topics)), 0, self::MAX_CANDIDATES);
    }

    /**
     * Returns a stable shortlist of topics that share a content word with the line, best first.
     *
     * Built-in whole-name matching still runs first. This list is only the topics a decision
     * connector may choose among when no whole name matched: more shared words, then the earliest
     * word in the line, then the topic. At most SHORTLIST_LIMIT. The same line and index always
     * give the same list.
     *
     * @param list<array{topic: string, aliases: string, retrieval_phrases: string}> $index
     * @return list<array{id: string, description: string}>
     */
    public static function decisionShortlist(array $index, string $line, int $limit = self::SHORTLIST_LIMIT): array
    {
        $words = self::contentWords($line);
        if ($words === []) {
            return [];
        }
        $limit = max(1, min(self::SHORTLIST_LIMIT, $limit));
        $ranked = [];
        foreach ($index as $entry) {
            $matched = [];
            $matchedNames = [];
            foreach (self::namesOf($entry) as $name) {
                foreach (explode(' ', $name) as $word) {
                    if (isset($words[$word])) {
                        $matched[$word] = $words[$word];
                        $matchedNames[$name] = true;
                    }
                }
            }
            if ($matched === []) {
                continue;
            }
            $topic = (string) $entry['topic'];
            $description = 'Lore topic: ' . str_replace('_', ' ', $topic)
                . '. Other names and phrases: ' . implode(', ', array_slice(array_keys($matchedNames), 0, 3));
            $ranked[] = [-count($matched), min($matched), $topic, self::cut($description, 300)];
        }
        sort($ranked);
        $options = [];
        foreach (array_slice($ranked, 0, $limit) as [, , $topic, $description]) {
            $options[] = ['id' => $topic, 'description' => $description];
        }

        return $options;
    }

    /** Recognizes the explicit lore-query wording used to activate the legacy fallback. */
    public static function asksForLore(string $line): bool
    {
        $text = self::searchText(mb_substr($line, 0, self::MAX_INPUT_CHARS, 'UTF-8'));

        if (preg_match('/\b(?:do not|don\'t|dont|never mind|forget)\b.{0,30}\b(?:tell|teach|explain|describe|discuss)\b/u', $text) === 1) {
            return false;
        }

        return preg_match(
            '/\b(?:(?:tell|teach|explain|describe|discuss)\s+(?:me\s+|us\s+)?(?:about|of)|'
            . 'what\s+(?:do\s+you\s+know|have\s+you\s+heard)\s+about|'
            . '(?:do|did)\s+you\s+know\s+(?:anything\s+)?about|'
            . '(?:history|lore|background|story|details|information)\s+(?:about|on|of))\s+\S/u',
            $text
        ) === 1;
    }

    /**
     * Returns every topic that has exactly this name, matched as rankTopics() matches names but whole, never in part.
     *
     * @param list<array{topic: string, aliases: string, retrieval_phrases: string}> $index
     * @return list<string> Sorted by topic.
     */
    public static function topicsNamed(array $index, string $name): array
    {
        $name = self::searchText(mb_substr($name, 0, self::MAX_INPUT_CHARS, 'UTF-8'));
        if (strlen($name) < self::MIN_PHRASE_LENGTH) {
            return [];
        }
        $topics = [];
        foreach ($index as $entry) {
            if (in_array($name, self::namesOf($entry), true)) {
                $topics[$entry['topic']] = true;
            }
        }
        $topics = array_map('strval', array_keys($topics));
        sort($topics);

        return $topics;
    }

    /**
     * Cuts the chosen articles down to the prompt limits, dropping repeated text.
     *
     * At most $limit articles (DEFAULT_ARTICLES when omitted, clamped to 1
     * through MAX_ARTICLES). Each keeps at most MAX_ARTICLE_CHARS characters
     * and all of them together MAX_TOTAL_CHARS; a cut text ends at a word,
     * with "…". An article with dynamic appends ("tail") is cut like
     * joinWithTail(): its earlier text gives way first and the newest
     * appends stay, so the total limit never hides the latest change. The
     * "tail" key is removed from every article returned.
     *
     * @param list<array{topic: string, source: string, access: string, content: string, tail?: string}> $articles In order of preference.
     * @return list<array{topic: string, source: string, access: string, content: string}>
     */
    public static function boundArticles(array $articles, int $limit = self::DEFAULT_ARTICLES, ?array &$decisions = null): array
    {
        $limit = max(1, min(self::MAX_ARTICLES, $limit));
        $bounded = [];
        $seen = [];
        $room = self::MAX_TOTAL_CHARS;
        foreach ($articles as $article) {
            if (count($bounded) >= $limit || $room < self::MIN_USEFUL_CHARS) {
                if ($decisions === null) {
                    break;
                }
                $decisions[$article['topic']] = count($bounded) >= $limit ? 'article_limit' : 'character_budget';
                continue;
            }
            if (isset($seen[$article['content']])) {
                if ($decisions !== null) {
                    $decisions[$article['topic']] = 'duplicate_text';
                }
                continue;
            }
            if ($decisions !== null) {
                $decisions[$article['topic']] = 'included';
            }
            $seen[$article['content']] = true;
            $articleRoom = min(self::MAX_ARTICLE_CHARS, $room);
            $tail = $article['tail'] ?? '';
            unset($article['tail']);
            $length = mb_strlen($article['content'], 'UTF-8');
            if ($tail !== '' && $length > $articleRoom && str_ends_with($article['content'], $tail)) {
                // Cut like joinWithTail(): the earlier text gives way first, and the newest appends stay.
                $base = rtrim(mb_substr($article['content'], 0, $length - mb_strlen($tail, 'UTF-8'), 'UTF-8'));
                $article['content'] = self::joinWithin($base, self::fitTail($tail, $articleRoom), $articleRoom);
            } else {
                $article['content'] = self::cut($article['content'], $articleRoom);
            }
            $room -= mb_strlen($article['content'], 'UTF-8');
            $bounded[] = $article;
        }

        return $bounded;
    }

    /**
     * Returns the line's content words and the place of each word's first occurrence.
     *
     * @return array<string, int>
     */
    private static function contentWords(string $line): array
    {
        $words = [];
        $position = 0;
        foreach (explode(' ', self::searchText(mb_substr($line, 0, self::MAX_INPUT_CHARS, 'UTF-8'))) as $word) {
            if ($word !== '' && strlen($word) >= self::MIN_PHRASE_LENGTH && !isset(self::SHORTLIST_SKIP[$word])) {
                $words[$word] ??= $position;
            }
            $position++;
        }

        return $words;
    }

    /**
     * Brings text to the form names are matched in: lower case words separated by single spaces.
     *
     * Apostrophes inside a word are kept, so "Aerin's" stays one word;
     * other punctuation and underscores separate words.
     */
    private static function searchText(string $text): string
    {
        $text = str_replace("\u{2019}", "'", mb_strtolower($text, 'UTF-8'));
        $text = preg_replace("/(?<![\\p{L}\\p{N}])'|'(?![\\p{L}\\p{N}])/u", ' ', $text) ?? '';
        $text = preg_replace("/[^\\p{L}\\p{N}']+/u", ' ', $text) ?? '';

        return trim($text);
    }

    /**
     * Returns the names a topic can be found by: the topic itself, its aliases and its retrieval phrases.
     *
     * @param array{topic: string, aliases: string, retrieval_phrases: string} $entry
     * @return list<string>
     */
    private static function namesOf(array $entry): array
    {
        $names = [];
        foreach ([$entry['topic'], ...explode(',', $entry['aliases']), ...explode(',', $entry['retrieval_phrases'])] as $name) {
            $name = self::searchText($name);
            if (strlen($name) >= self::MIN_PHRASE_LENGTH) {
                $names[$name] = true;
            }
        }

        return array_keys($names);
    }

    /**
     * Shortens a text to at most the given number of characters, ending at a word with "…".
     */
    private static function cut(string $text, int $limit): string
    {
        if (mb_strlen($text, 'UTF-8') <= $limit) {
            return $text;
        }
        $cut = mb_substr($text, 0, $limit - 1, 'UTF-8');
        $space = mb_strrpos($cut, ' ', 0, 'UTF-8');
        if ($space !== false && $space > $limit / 2) {
            $cut = mb_substr($cut, 0, $space, 'UTF-8');
        }

        return rtrim($cut) . '…';
    }
}
