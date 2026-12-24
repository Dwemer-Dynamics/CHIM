<?php

/**
 * Tests the ported sentiment arithmetic, labels and source items without a database or a model.
 */
declare(strict_types=1);

namespace Chim\Tests\Sentiments;

use Chim\Lib\PlayerName;
use Chim\Managers\SentimentManager\SentimentClassifier;
use Chim\Managers\SentimentManager\SentimentManager;
use Chim\Managers\SentimentManager\SentimentParameters;
use Chim\Managers\SentimentManager\SentimentReport;
use Chim\Managers\SentimentManager\SentimentRules;
use Chim\Managers\SentimentManager\SentimentSources;
use Chim\Managers\WorldManager\WorldManager;
use PHPUnit\Framework\TestCase;

final class SentimentRulesTest extends TestCase
{
    private const DAY = WorldManager::GAMETS_PER_DAY;

    /** Leaves the player name empty for the next test, as tests/bootstrap.php does. */
    protected function tearDown(): void
    {
        PlayerName::set('');
    }

    /** fade(): the feelings at the last evaluation and now, the time between and the share of Fade Time; 0 never fades. */
    public function testFadeSinceLastInteraction(): void
    {
        $state = ['anchor' => ['vector' => ['Trust' => 60, 'Fear' => 20] + SentimentClassifier::zeroVector(), 'gamets' => 10 * self::DAY], 'evidence' => []];
        $fade = SentimentReport::fade($state, 40 * self::DAY + intdiv(self::DAY, 2), new SentimentParameters());
        self::assertSame([60, 40, '30 days 12 hours', 34, 90.0], [$fade['last']['vector']['Trust'], $fade['now']['vector']['Trust'], $fade['elapsed'],
            $fade['faded_percent'], $fade['fade_days']]);
        self::assertSame(0, SentimentReport::fade($state, 5 * self::DAY, new SentimentParameters())['elapsed_gamets'], 'never before the last interaction');
        self::assertSame(100, SentimentReport::fade($state, 500 * self::DAY, new SentimentParameters())['faded_percent']);
        self::assertNull(SentimentReport::fade(['anchor' => null], self::DAY, new SentimentParameters()));
        self::assertSame(['0 hours', '1 day', '2 days 1 hour'], [SentimentReport::duration(0), SentimentReport::duration(self::DAY), SentimentReport::duration(2 * self::DAY + intdiv(self::DAY, 24))]);

        $kept = SentimentReport::fade($state, 400 * self::DAY, new SentimentParameters(fadeGamets: 0));
        self::assertSame([60, 0], [$kept['now']['vector']['Trust'], $kept['faded_percent']]);
        $entry = ['npc' => 'Lydia', 'id' => 7, 'vector' => $kept['now']['vector'], 'labels' => [], 'evaluations' => 3, 'timeline' => [], 'stopped' => null,
            'settings' => [], 'fade' => $kept];
        self::assertStringContainsString('Fade Time is off', SentimentReport::html([$entry], 'Varek', []));
    }

    /** The multiplier is 4 / sqrt(n + 1), never below 0.9, and a score of 2 changes nothing. */
    public function testScoresUseTheShrinkingMultiplier(): void
    {
        self::assertSame(4.0, SentimentRules::multiplier(0));
        self::assertSame(2.0, SentimentRules::multiplier(3));
        self::assertSame(0.9, SentimentRules::multiplier(400));
        $scores = array_fill_keys(SentimentClassifier::DIMENSIONS, 2.0);
        $scores['Trust'] = 4.0;
        $scores['Fear'] = 0.0;
        $applied = SentimentRules::applyScores(SentimentClassifier::zeroVector(), $scores, 4.0);
        self::assertSame(8, $applied['after']['Trust']);
        self::assertSame(0, $applied['after']['Fear'], 'a vector never goes below zero');
        self::assertSame(0, $applied['deltas']['Fear']);
        self::assertSame(4, SentimentRules::applyScores(SentimentClassifier::zeroVector(), $scores, 4.0, 0.5)['after']['Trust']);
    }

    /** Silence fades in game days, not in gamets read as seconds: half after 45 days, nothing after 90. */
    public function testSilenceDecaysOverNinetyGameDays(): void
    {
        $vector = ['Love' => 100, 'Fear' => 80] + SentimentClassifier::zeroVector();
        self::assertSame(50, SentimentRules::decay($vector, 45 * self::DAY)['Love']);
        self::assertSame(40, SentimentRules::decay($vector, 45 * self::DAY)['Fear']);
        self::assertSame(0, SentimentRules::decay($vector, 90 * self::DAY)['Love']);
        self::assertSame(99, SentimentRules::decay($vector, self::DAY)['Love']);
    }

    /** A hostile combat start moves four feelings up and Trust down; warm lines then recover a fifth each time. */
    public function testCombatAndRecovery(): void
    {
        $start = ['Trust' => 50] + SentimentClassifier::zeroVector();
        $combat = SentimentRules::applyCombat($start, [], 0, false);
        self::assertSame(32, $combat['after']['Hate'], 'round(2 * 4 * 4) on a first meeting');
        self::assertSame(18, $combat['after']['Trust']);
        self::assertSame(['Distrust' => 32, 'Resentment' => 32, 'Hate' => 32, 'Contempt' => 32, 'Trust' => -32], $combat['offsets']);
        $friendly = SentimentRules::applyCombat($start, [], 0, true);
        self::assertSame(32, $friendly['after']['Rivalry']);
        self::assertSame([], $friendly['offsets'], 'sparring leaves nothing to recover');

        $warm = array_fill_keys(SentimentClassifier::DIMENSIONS, 2.0);
        $warm['Trust'] = 3.0;
        $recovered = SentimentRules::recoverCombat($combat['after'], $combat['after'], $combat['offsets'], $warm);
        self::assertSame(25, $recovered['after']['Hate'], 'ceil(32 * 0.2) back');
        self::assertSame(25, $recovered['after']['Trust']);
        $cold = SentimentRules::recoverCombat($combat['after'], $combat['after'], $combat['offsets'], array_fill_keys(SentimentClassifier::DIMENSIONS, 2.0));
        self::assertSame(32, $cold['after']['Hate'], 'a neutral line recovers nothing');
    }

    /** Labels: friend tiers keep the strongest; Foe needs current hostility; Hirer fades over one in-game year. */
    public function testLabels(): void
    {
        $classifier = new SentimentClassifier();
        self::assertSame([], $classifier->classify(SentimentClassifier::zeroVector()));
        $close = ['Affection' => 80, 'Trust' => 80, 'Loyalty' => 80, 'Gratitude' => 40, 'Love' => 30, 'Respect' => 40] + SentimentClassifier::zeroVector();
        $types = array_column($classifier->classify($close), 'type');
        self::assertContains('Best Friend', $types);
        self::assertNotContains('Friend', $types);

        $foe = [['type' => 'Foe', 'source' => 'Behaviour', 'evidence' => 'Attacked.']];
        self::assertSame([], $classifier->classify(SentimentClassifier::zeroVector(), $foe));
        self::assertSame(['Foe'], array_column($classifier->classify(['Hate' => 30] + SentimentClassifier::zeroVector(), $foe), 'type'));

        $hirer = [['type' => 'Hirer', 'source' => 'Context', 'evidence' => 'Hired me.', 'strength' => 100, 'game_time' => ['gamets' => 0, 'gametm' => 0]]];
        $at = static fn (int $days): array => $classifier->classify(SentimentClassifier::zeroVector(), $hirer, ['gamets' => $days * self::DAY]);
        self::assertSame('Active Hirer', $at(30)[0]['displayName']);
        self::assertSame('Fading Hirer', $at(100)[0]['displayName']);
        self::assertSame([], $at(200), 'below strength 50 the label is gone');

        $one = [['type' => 'Enthralled', 'source' => 'Behaviour', 'evidence' => 'One.', 'origin' => 'dialogue']];
        $submissive = ['Submission' => 30] + SentimentClassifier::zeroVector();
        self::assertSame([], $classifier->classify($submissive, $one), 'Enthralled needs two records');
        self::assertSame(['Enthralled'], array_column($classifier->classify($submissive, [...$one, ...$one]), 'type'));
        self::assertSame(['Foe'], array_column($classifier->classify(['Hate' => 30] + SentimentClassifier::zeroVector(), [...$foe, ...$foe]), 'type'),
            'a repeated record is kept once instead of failing');
    }

    /** The prompt block names the labels and the strongest feelings, and says nothing for an empty state. */
    public function testPromptBlock(): void
    {
        self::assertNull(SentimentManager::formatPrompt(SentimentClassifier::zeroVector(), [], 'Lydia', 'Varek'));
        $block = SentimentManager::formatPrompt(['Trust' => 62, 'Loyalty' => 55, 'Fear' => 10] + SentimentClassifier::zeroVector(),
            [['type' => 'Ally', 'displayName' => 'Close Ally']], 'Lydia', 'Varek');
        self::assertStringContainsString('Close Ally (Ally)', (string) $block);
        self::assertStringContainsString('trust 62/100, loyalty 55/100', (string) $block);
        self::assertStringNotContainsString('fear', (string) $block);
    }

    /** The prompt floor and count come from the settings; 0 feelings names only the labels. */
    public function testPromptSettings(): void
    {
        $vector = ['Trust' => 62, 'Loyalty' => 55, 'Fear' => 10] + SentimentClassifier::zeroVector();
        self::assertStringContainsString('fear 10/100', (string) SentimentManager::formatPrompt($vector, [], 'Lydia', 'Varek', 5, 5));
        $one = (string) SentimentManager::formatPrompt($vector, [], 'Lydia', 'Varek', 15, 1);
        self::assertStringContainsString('trust 62/100.', $one);
        self::assertStringNotContainsString('loyalty', $one);
        self::assertNull(SentimentManager::formatPrompt($vector, [], 'Lydia', 'Varek', 15, 0), 'no labels and no feelings: nothing to say');
        self::assertStringNotContainsString('/100', (string) SentimentManager::formatPrompt($vector, [['type' => 'Ally', 'displayName' => 'Ally']], 'Lydia', 'Varek', 15, 0));
        self::assertStringNotContainsString('love', (string) SentimentManager::formatPrompt($vector, [], 'Lydia', 'Varek', 0, 17), 'a zero feeling is never named');
    }

    /** The parameters replace the constants: reaction strength and floor, fade time (0 never fades), combat and Hirer fade. */
    public function testParameters(): void
    {
        $defaults = new SentimentParameters();
        self::assertSame([4.0, 0.9, SentimentRules::SILENCE_DECAY_GAMETS], [$defaults->reactionStrength, $defaults->minimumReaction, $defaults->fadeGamets]);
        self::assertEqualsWithDelta(2.0, SentimentRules::multiplier(3, 4.0, 0.9), 1e-9);
        self::assertEqualsWithDelta(8.0, SentimentRules::multiplier(0, 8.0, 0.9), 1e-9);
        self::assertEqualsWithDelta(1.5, SentimentRules::multiplier(99, 4.0, 1.5), 1e-9, 'the floor holds');
        $vector = ['Trust' => 60] + SentimentClassifier::zeroVector();
        self::assertSame(60, SentimentRules::decay($vector, 1000 * WorldManager::GAMETS_PER_DAY, 0)['Trust'], '0 never fades');
        self::assertSame(30, SentimentRules::decay($vector, 10 * WorldManager::GAMETS_PER_DAY, 20 * WorldManager::GAMETS_PER_DAY)['Trust']);
        $combat = SentimentRules::applyCombat(SentimentClassifier::zeroVector(), [], 0, false, new SentimentParameters(combatStrength: 2.0));
        self::assertSame(16, $combat['after']['Hate'], 'round(2 * 4 * 2)');
        $hirer = new SentimentParameters(hirerFadeGamets: WorldManager::GAMETS_PER_DAY);
        self::assertSame(WorldManager::GAMETS_PER_DAY, (new \ReflectionProperty($hirer->classifier(), 'labelMetadata'))->getValue($hirer->classifier())['Hirer']['decay']['duration'] ?? null);
        self::assertSame(['reaction_strength' => 4.0, 'min_reaction' => 0.9, 'fade_days' => 90.0, 'prompt_min_feeling' => 15, 'prompt_feelings' => 5], $defaults->summary());
        $this->expectException(\InvalidArgumentException::class);
        new SentimentParameters(reactionStrength: 0.0);
    }

    /** Chains are grouped, judged only once settled, and only trades or gold with the player become evidence. */
    public function testSourceItems(): void
    {
        $npc = 7;
        $now = 1_000_000;
        $line = static fn (int $id, int $gamets, string $chain, array $speaker, array $listener, string $text, int $age = 600): array => [
            'id' => $id, 'event_type' => 'dialogue', 'gamets' => $gamets, 'gametm' => 0, 'recorded_at' => gmdate('Y-m-d H:i:s', $now - $age) . '+00',
            'chain_id' => $chain, 'characters_present' => [$speaker + ['role' => 'speaker'], $listener + ['role' => 'listener']], 'payload' => ['text' => $text],
        ];
        $player = ['player' => true];
        $me = ['character_id' => $npc];
        $sources = new SentimentSources($npc, 'Lydia', 'Varek', 'Varek Stone');
        $events = [
            $line(1, 10, 'a', $player, $me, 'Hello.'),
            $line(2, 11, 'a', $me, $player, 'Greetings, my Thane.'),
            $line(3, 12, 'a', $me, $player, 'I am sworn to carry your burdens.'),
            ['id' => 4, 'event_type' => 'npc.action', 'gamets' => 13, 'gametm' => 0, 'recorded_at' => '2026-01-01 00:00:00+00', 'chain_id' => null,
                'characters_present' => [['role' => 'actor', 'player' => true], ['role' => 'target', 'character_id' => $npc]],
                'payload' => ['action' => 'items_transferred', 'direction' => 'give', 'items' => [['name' => 'Gold', 'form_id' => '0000000F', 'count' => 50]]]],
            ['id' => 5, 'event_type' => 'npc.action', 'gamets' => 14, 'gametm' => 0, 'recorded_at' => '2026-01-01 00:00:00+00', 'chain_id' => null,
                'characters_present' => [['role' => 'actor', 'player' => true], ['role' => 'target', 'character_id' => $npc]],
                'payload' => ['action' => 'items_transferred', 'direction' => 'give', 'items' => [['name' => 'Bread', 'form_id' => '00065C97', 'count' => 1]]]],
            $line(6, 20, 'b', $me, $player, 'Still talking.', 30),
        ];
        $diaries = [
            ['id' => 1, 'source' => 'requested', 'gamets' => 15, 'gametm' => 0, 'text' => 'Varek trusted me today.'],
            ['id' => 2, 'source' => 'requested', 'gamets' => 25, 'gametm' => 0, 'text' => 'Varek again.'],
        ];
        $items = $sources->items($events, $diaries, $now);
        self::assertSame(['chain', 'transfer', 'skip', 'reflection'], array_column($items, 'kind'), 'the unsettled chain b and what follows it wait');
        $input = SentimentSources::chainInput($items[0]);
        self::assertSame("Greetings, my Thane.\nI am sworn to carry your burdens.", $input['text']);
        self::assertSame(['Hello.'], array_column($input['history'], 'text'));
        self::assertStringContainsString('50 Gold from Varek to Lydia', $items[1]['evidence']);
        self::assertSame(['type' => 'diary', 'id' => 1, 'gamets' => 15, 'gametm' => 0], $items[3]['cursor']);
        self::assertSame('skip', (new SentimentSources($npc, 'Lydia', 'Player', ''))->items([], $diaries, $now)[0]['kind'],
            'without a known player name a diary that names someone is not read as being about the player');
    }

    /** The player is named as CHIM names it: "the player" counts as a mention and is written as the save's name. */
    public function testGenericPlayerWords(): void
    {
        $diary = [['id' => 1, 'source' => 'requested', 'gamets' => 15, 'gametm' => 0, 'text' => 'The player gave me a sword. A lute player sang.']];
        $named = (new SentimentSources(7, 'Lydia', 'Varek', 'Varek'))->items([], $diary, 0)[0];
        self::assertSame(['reflection', 'Varek gave me a sword. A lute player sang.'], [$named['kind'], $named['text']]);
        $unknown = (new SentimentSources(7, 'Lydia', 'Player', ''))->items([], $diary, 0)[0];
        self::assertSame(['reflection', 'The player gave me a sword. A lute player sang.'], [$unknown['kind'], $unknown['text']]);
        PlayerName::set('');
        self::assertSame('Aela Stone', PlayerName::forSave(' Aela Stone '), 'without a configured name, the save\'s character name');
        PlayerName::set('Varek');
        self::assertSame('Varek', PlayerName::forSave('Aela Stone'), 'the configured name wins');
    }
}
