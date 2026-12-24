<?php

/**
 * Tests the Oghma retrieval rules on plain values: knowledge tags, topic order and bounds.
 */
declare(strict_types=1);

namespace Chim\Tests\OghmaManager;

use Chim\Managers\OghmaManager\OghmaRules;
use PHPUnit\Framework\TestCase;

final class OghmaRulesTest extends TestCase
{
    // A supplied article with a public basic level and a scholar-only advanced level.
    private const DWEMER = [
        'basic_text' => 'The Dwemer were an ancient race of elves.',
        'basic_tags' => 'common',
        'advanced_text' => 'The Dwemer studied tonal architecture.',
        'advanced_tags' => 'scholar',
    ];

    /**
     * Supplied and authored text are joined by knowledge tags. Inactive retrieval columns do not change that.
     */
    public function testRowsAreChosenByKnowledgeTags(): void
    {
        $article = [
            'factory' => self::DWEMER,
            'custom' => ['kind' => 'addition', 'basic_text' => 'They left no heirs.', 'basic_tags' => null, 'advanced_text' => null, 'advanced_tags' => 'smith',
                'known_by_races' => 'NordRace', 'known_by_factions' => 'companions', 'always_include' => true, 'version_key' => 'dwemer', 'version_priority' => 30],
        ];
        $basic = ['topic' => 'dwemer', 'source' => 'factory+custom', 'access' => 'basic', 'content' => self::DWEMER['basic_text'] . "\n\nThey left no heirs."];
        $advanced = ['topic' => 'dwemer', 'source' => 'factory', 'access' => 'advanced', 'content' => self::DWEMER['advanced_text']];

        self::assertSame($basic, OghmaRules::selectArticle('dwemer', $article, []));
        self::assertSame($advanced, OghmaRules::selectArticle('dwemer', $article, ['smith']));
        self::assertNull(OghmaRules::selectArticle('nothing', ['factory' => null, 'custom' => null], []));

        // Without always-included topics the order is the line's topics, then the location's.
        $index = [
            ['topic' => 'dragonsreach', 'aliases' => '', 'retrieval_phrases' => ''],
            ['topic' => 'dwemer', 'aliases' => 'dwarves', 'retrieval_phrases' => ''],
            ['topic' => 'whiterun', 'aliases' => '', 'retrieval_phrases' => ''],
        ];
        self::assertSame(['whiterun', 'dwemer', 'dragonsreach'], OghmaRules::rankTopics($index, 'Dragonsreach', 'Is Whiterun older than the dwarves?'));
        self::assertSame(['dragonsreach'], OghmaRules::rankTopics($index, 'Dragonsreach', null));
        self::assertSame([], OghmaRules::rankTopics($index, null, null));
    }

    /**
     * Stored race and faction columns do not grant or deny a level. The level's own tags still do.
     */
    public function testRetiredConditionColumnsDoNotChangeTagAccess(): void
    {
        $open = ['factory' => null, 'custom' => self::entry('Sovngarde awaits the worthy.', ['known_by_races' => 'NordRace, OrcRace'])];
        self::assertSame(
            ['topic' => 'sovngarde_song', 'source' => 'custom', 'access' => 'basic', 'content' => 'Sovngarde awaits the worthy.'],
            OghmaRules::selectArticle('sovngarde_song', $open, [])
        );

        $denied = ['factory' => null, 'custom' => self::entry('The Circle shares the beast blood.', ['known_by_factions' => 'companions', 'basic_tags' => '!outcast'])];
        self::assertNotNull(OghmaRules::selectArticle('circle_secret', $denied, []));
        self::assertNull(OghmaRules::selectArticle('circle_secret', $denied, ['outcast']));
        self::assertNull(OghmaRules::selectArticle('circle_secret', $denied, ['knowall', 'outcast']));

        $custom = self::entry('Nord Companions sing of Ysgramor.', ['kind' => 'addition', 'known_by_races' => 'NordRace', 'known_by_factions' => 'companions']);
        $joined = OghmaRules::selectArticle('dwemer', ['factory' => self::DWEMER, 'custom' => $custom], []);
        self::assertSame('factory+custom', $joined['source']);
        self::assertStringEndsWith('Nord Companions sing of Ysgramor.', $joined['content']);
    }

    /**
     * Always-included topics come after the topics the line names and before the location, inside the article limits.
     */
    public function testAlwaysIncludedTopicsFollowNamedTopicsWithinTheCaps(): void
    {
        $index = [
            ['topic' => 'circle_secret', 'aliases' => '', 'retrieval_phrases' => ''],
            ['topic' => 'dragonsreach', 'aliases' => '', 'retrieval_phrases' => ''],
            ['topic' => 'dwemer', 'aliases' => 'dwarves', 'retrieval_phrases' => ''],
            ['topic' => 'guild_oath', 'aliases' => '', 'retrieval_phrases' => ''],
        ];
        $always = ['guild_oath', 'circle_secret'];

        $topics = OghmaRules::rankTopics($index, 'Dragonsreach', 'Tell me of the dwarves.', $always);
        self::assertSame(['dwemer', 'guild_oath', 'circle_secret', 'dragonsreach'], $topics);
        // A topic that is both named and always included keeps the place the line gave it; no line or place still offers them.
        self::assertSame(['circle_secret', 'guild_oath', 'dragonsreach'], OghmaRules::rankTopics($index, 'Dragonsreach', 'What is the circle secret?', $always));
        self::assertSame($always, OghmaRules::rankTopics($index, null, null, $always));

        $combined = [
            'dwemer' => ['factory' => self::DWEMER, 'custom' => null],
            'guild_oath' => ['factory' => null, 'custom' => self::entry(str_repeat('Oath. ', 500))],
            'circle_secret' => ['factory' => null, 'custom' => self::entry('The Circle shares the beast blood.', ['basic_tags' => 'circle'])],
            'dragonsreach' => ['factory' => ['basic_text' => 'Dragonsreach is the palace of the Jarl.', 'basic_tags' => 'common', 'advanced_text' => '', 'advanced_tags' => ''], 'custom' => null],
        ];

        // The level tags still decide: without the tag the always-included entry is not known, so the place gets its room.
        $known = OghmaRules::selectKnown($topics, $combined, []);
        self::assertSame(['dwemer', 'guild_oath', 'dragonsreach'], array_column($known, 'topic'));
        $known = OghmaRules::selectKnown($topics, $combined, ['circle']);
        self::assertSame(['dwemer', 'guild_oath', 'circle_secret', 'dragonsreach'], array_column($known, 'topic'));

        // Three articles at most, each cut to the article limit, and fewer when the setting says so.
        $bounded = OghmaRules::boundArticles($known);
        self::assertSame(['dwemer', 'guild_oath', 'circle_secret'], array_column($bounded, 'topic'));
        self::assertLessThanOrEqual(OghmaRules::MAX_ARTICLE_CHARS, mb_strlen($bounded[1]['content'], 'UTF-8'));
        self::assertLessThanOrEqual(OghmaRules::MAX_TOTAL_CHARS, array_sum(array_map(static fn (array $article): int => mb_strlen($article['content'], 'UTF-8'), $bounded)));
        self::assertSame(['dwemer'], array_column(OghmaRules::boundArticles($known, 1), 'topic'));
    }

    /**
     * The line's topics and the location's topics are kept apart, and joining them with the always-included ones gives
     * exactly the order rankTopics() gives, each topic once at its first place.
     */
    public function testTopicGroupsJoinToTheRankedOrder(): void
    {
        $index = [
            ['topic' => 'dragonsreach', 'aliases' => 'Jarl Palace', 'retrieval_phrases' => ''],
            ['topic' => 'dwemer', 'aliases' => 'dwarves', 'retrieval_phrases' => ''],
            ['topic' => 'dwemer_ruins', 'aliases' => 'dwarven ruins', 'retrieval_phrases' => ''],
            ['topic' => 'guild_oath', 'aliases' => '', 'retrieval_phrases' => ''],
            ['topic' => '123', 'aliases' => 'Dragonsreach', 'retrieval_phrases' => ''],
        ];
        $cases = [
            ['Dragonsreach', 'Tell me of the dwarves and the dwarven ruins.', ['guild_oath']],
            ['Dragonsreach', 'Is the Dragonsreach palace safe? The dwarves?', ['dwemer', 'guild_oath']],
            [null, null, ['guild_oath', 'guild_oath']],
            ['Dragonsreach', null, []],
            [null, 'nothing named', []],
        ];
        foreach ($cases as [$place, $line, $always]) {
            $groups = OghmaRules::topicGroups($index, $place, $line);
            self::assertSame(
                OghmaRules::rankTopics($index, $place, $line, $always),
                OghmaRules::orderTopics($groups['line'], $always, $groups['location']),
                json_encode([$place, $line, $always], JSON_THROW_ON_ERROR)
            );
        }

        // A topic named in the line is also kept as a location topic, so cutting the line's topics does not lose the place.
        self::assertSame(
            ['line' => ['dwemer_ruins', '123', 'dragonsreach', 'dwemer'], 'location' => ['123', 'dragonsreach']],
            OghmaRules::topicGroups($index, 'Dragonsreach', 'The dwarven ruins below Dragonsreach, and the dwarves.')
        );
        self::assertSame(['a', 'b', 'c'], OghmaRules::orderTopics(['a'], ['b', 'a'], [], ['c', 'b']));
        self::assertCount(OghmaRules::MAX_CANDIDATES, OghmaRules::orderTopics(array_map('strval', range(1, 250))));
    }

    /**
     * Each named topic is decided on its own. A shared version key does not collapse or rank them.
     */
    public function testVersionColumnsDoNotCollapseTopics(): void
    {
        $combined = [
            'jarl_rumour' => ['factory' => null, 'custom' => self::entry('The Jarl is said to be unwell.', ['version_key' => 'jarl_health', 'version_priority' => 10])],
            'jarl_court_view' => ['factory' => null, 'custom' => self::entry('The court knows the Jarl was poisoned.', ['version_key' => 'jarl_health', 'version_priority' => 20, 'basic_tags' => 'court'])],
            'jarl_truth' => ['factory' => null, 'custom' => self::entry('A guild assassin poisoned the Jarl.', ['version_key' => 'jarl_health', 'version_priority' => 30, 'known_by_factions' => 'dark_brotherhood'])],
            'jarl_truth_copy' => ['factory' => null, 'custom' => self::entry('Same priority, later topic.', ['version_key' => 'jarl_health', 'version_priority' => 30, 'known_by_factions' => 'dark_brotherhood'])],
            'dwemer' => ['factory' => self::DWEMER, 'custom' => null],
        ];
        $topics = ['jarl_court_view', 'jarl_rumour', 'jarl_truth', 'jarl_truth_copy', 'dwemer'];

        self::assertSame(
            ['jarl_rumour', 'jarl_truth', 'jarl_truth_copy', 'dwemer'],
            array_column(OghmaRules::selectKnown($topics, $combined, []), 'topic')
        );
        self::assertSame(
            ['jarl_court_view', 'jarl_rumour', 'jarl_truth', 'jarl_truth_copy', 'dwemer'],
            array_column(OghmaRules::selectKnown($topics, $combined, ['court']), 'topic')
        );
        self::assertSame(
            ['jarl_rumour'],
            array_column(OghmaRules::selectKnown(['jarl_rumour'], $combined, []), 'topic')
        );
    }

    /**
     * Builds a custom-only authored row with basic text, as retrieval reads it, with the given columns changed.
     *
     * @param array<string, mixed> $columns
     * @return array<string, mixed>
     */
    private static function entry(string $basicText, array $columns = []): array
    {
        return $columns + [
            'kind' => 'custom_only',
            'basic_text' => $basicText,
            'basic_tags' => null,
            'advanced_text' => null,
            'advanced_tags' => null,
            'known_by_races' => null,
            'known_by_factions' => null,
            'version_key' => null,
            'version_priority' => 0,
        ];
    }
}
