<?php

/**
 * Tests the live-mode safety of vanilla quest decisions: the rule scope, the stage regression guard,
 * the live confidence floor, the hourly run cap and the confirmation the run answer carries.
 * Everything is pure: the settings, storage, exchange, rules and model are closures.
 */
declare(strict_types=1);

namespace Chim\Tests\QuestEngine;

use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\ChoiceResult;
use Chim\Managers\QuestEngine\VanillaQuestDecision;
use Chim\Managers\QuestEngine\VanillaQuestDecisionRequest;
use Chim\Managers\QuestEngine\VanillaQuestRules;
use PHPUnit\Framework\TestCase;

final class VanillaQuestLiveTest extends TestCase
{
    private const PLAYTHROUGH = '11111111-1111-4111-8111-111111111111';
    private const SESSION = '22222222-2222-4222-8222-222222222222';

    /**
     * The allowlist scope refuses a quest no allow rule names, and allows one named by quest, plugin or type.
     */
    public function testAllowlistScopeNeedsAnAllowRule(): void
    {
        $option = self::option('side');
        self::assertSame(VanillaQuestRules::NOT_ALLOWED, (new VanillaQuestRules([], VanillaQuestRules::SCOPE_ALLOWLIST))->refusal($option));
        self::assertNull((new VanillaQuestRules([], VanillaQuestRules::SCOPE_ALL))->refusal($option));
        foreach ([
            self::rule('allow_quest', 'skyrim.esm', 'ms13'),
            self::rule('allow_plugin', 'SKYRIM.ESM', null),
            self::rule('allow_quest_type', null, null, 'side'),
        ] as $rule) {
            self::assertNull((new VanillaQuestRules([$rule], VanillaQuestRules::SCOPE_ALLOWLIST))->refusal($option), $rule['rule_kind']);
        }
        // A type rule for another type allows nothing.
        $misc = [self::rule('allow_quest_type', null, null, 'misc')];
        self::assertSame(VanillaQuestRules::NOT_ALLOWED, (new VanillaQuestRules($misc, VanillaQuestRules::SCOPE_ALLOWLIST))->refusal($option));
    }

    /**
     * Block rules win over allow rules, and a line that sets its own quest back is refused.
     */
    public function testBlocksAndStageRegressionWinOverAllowRules(): void
    {
        $allowAll = [self::rule('allow_plugin', 'Skyrim.esm', null)];
        $blocked = [...$allowAll, self::rule('block_quest', 'Skyrim.esm', 'MS13')];
        self::assertSame(VanillaQuestRules::BLOCKED_QUEST, (new VanillaQuestRules($blocked, VanillaQuestRules::SCOPE_ALLOWLIST))->refusal(self::option('side')));

        $back = self::option('side', 20, [['quest' => self::quest(), 'stage' => 10, 'when' => 'end']]);
        self::assertSame(VanillaQuestRules::STAGE_REGRESS, (new VanillaQuestRules($allowAll, VanillaQuestRules::SCOPE_ALLOWLIST))->refusal($back));
        $forward = self::option('side', 10, [['quest' => self::quest(), 'stage' => 20, 'when' => 'end'], ['quest' => self::quest(), 'stage' => null, 'when' => 'begin']]);
        self::assertNull((new VanillaQuestRules($allowAll, VanillaQuestRules::SCOPE_ALLOWLIST))->refusal($forward));
    }

    /**
     * A live pick above the floor runs and says the player is asked first, unless the setting says none.
     */
    public function testLiveRunCarriesTheConfirmation(): void
    {
        $answer = $this->decide(['confirm' => 'ask'], 0.9)['body'];
        self::assertSame(VanillaQuestDecision::RUN, $answer['outcome']);
        self::assertSame('ask', $answer['run']['confirm']);
        self::assertSame(10, $answer['run']['expected_stage']);

        self::assertSame('none', $this->decide(['confirm' => 'none'], 0.9)['body']['run']['confirm']);
    }

    /**
     * A pick between the model floor and the live floor is stored as none, in shadow mode too.
     */
    public function testPickBelowTheLiveFloorDoesNotRun(): void
    {
        foreach ([false, true] as $shadow) {
            $answer = $this->decide(['shadow' => $shadow], 0.62)['body'];
            self::assertSame(VanillaQuestDecision::NONE, $answer['outcome']);
            self::assertSame(VanillaQuestDecision::LOW_CONFIDENCE, $answer['reason']);
            self::assertArrayNotHasKey('run', $answer);
        }
    }

    /**
     * Live runs stop at the hourly cap; a cap of 0 runs nothing, and shadow mode never counts.
     */
    public function testHourlyRunCap(): void
    {
        $capped = $this->decide(['max_runs_per_hour' => 6], 0.9, 6)['body'];
        self::assertSame(VanillaQuestDecision::BLOCKED, $capped['outcome']);
        self::assertSame(VanillaQuestDecision::RUN_CAP, $capped['reason']);
        self::assertSame(VanillaQuestDecision::RUN, $this->decide(['max_runs_per_hour' => 6], 0.9, 5)['body']['outcome']);
        self::assertSame(VanillaQuestDecision::RUN_CAP, $this->decide(['max_runs_per_hour' => 0], 0.9, 0)['body']['reason']);
        self::assertSame(VanillaQuestDecision::SHADOW, $this->decide(['shadow' => true, 'max_runs_per_hour' => 0], 0.9, 99)['body']['outcome']);
    }

    /**
     * The default allowlist scope blocks a quest type no rule allows, before anything runs.
     */
    public function testDefaultScopeBlocksUnallowedQuest(): void
    {
        $answer = $this->decide(['scope' => 'allowlist'], 0.9, 0, [])['body'];
        self::assertSame(VanillaQuestDecision::NO_CANDIDATE, $answer['outcome']);
        self::assertSame('all_blocked', $answer['reason']);
    }

    /**
     * Runs one decision with fake settings, storage and model, and returns the answer.
     *
     * @param array<string, mixed> $settings Overrides of live, allowlist-scope, ask, cap 6.
     * @param list<array<string, mixed>>|null $rules Null allows every quest type side.
     * @return array{status: int, body: array<string, mixed>}
     */
    private function decide(array $settings, float $probability, int $recentRuns = 0, ?array $rules = null): array
    {
        $settings += ['enabled' => true, 'shadow' => false, 'connector_id' => 12, 'scope' => 'allowlist', 'confirm' => 'ask', 'max_runs_per_hour' => 6];
        $rules ??= [self::rule('allow_quest_type', null, null, 'side')];
        $decision = new VanillaQuestDecision(
            static fn (): array => $settings,
            static fn (): array => ['outcome' => 'accepted', 'existing' => null],
            static fn (): array => ['request_id' => 'req-1', 'player' => 'I will get your claw back.', 'npc' => 'Thank you!', 'speaker_rid' => '0001A2B3'],
            static fn (): array => $rules,
            static fn (ChoiceQuestion $question): ChoiceResult => new ChoiceResult(
                [['id' => 'o1', 'probability' => $probability], ['id' => ChoiceQuestion::NONE, 'probability' => 1 - $probability]],
                'o1',
                ChoiceResult::SOURCE_MODEL,
                null,
                5
            ),
            static fn (string $playthrough, string $session, int $message, array $stored): array => [
                'outcome' => 'accepted',
                'inserted' => true,
                'decision' => ['decision_id' => 7, 'session_id' => $session] + $stored,
            ],
            static fn (): int => $recentRuns,
        );

        return $decision->decide(VanillaQuestDecisionRequest::fromJson(json_encode([
            'type' => VanillaQuestDecisionRequest::TYPE,
            'version' => VanillaQuestDecisionRequest::VERSION,
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'message_id' => 42,
            'speaker' => ['plugin' => 'Skyrim.esm', 'form_id' => '01A2B3', 'rid' => '0001A2B3', 'name' => 'Lucan Valerius'],
            'options' => [[
                'info' => ['plugin' => 'Skyrim.esm', 'form_id' => '03AB12'],
                'topic' => ['plugin' => 'Skyrim.esm', 'form_id' => '03AB10'],
                'quest' => self::quest() + ['name' => 'The Golden Claw', 'type' => 'side', 'stage' => 10],
                'prompt' => 'I could help you get the claw back.',
                'speech_check' => 'none',
                'fragment' => 'resolved',
                'sets_stages' => [['quest' => self::quest(), 'stage' => 20, 'when' => 'end']],
            ]],
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * An option as VanillaQuestDecisionRequest checks it.
     *
     * @param list<array<string, mixed>> $sets
     * @return array<string, mixed>
     */
    private static function option(string $type, int $stage = 10, array $sets = []): array
    {
        return [
            'quest' => self::quest() + ['name' => 'The Golden Claw', 'type' => $type, 'stage' => $stage],
            'sets_stages' => $sets,
        ];
    }

    /**
     * MS13's quest key.
     *
     * @return array{plugin: string, form_id: string, editor_id: string}
     */
    private static function quest(): array
    {
        return ['plugin' => 'Skyrim.esm', 'form_id' => '039645', 'editor_id' => 'MS13'];
    }

    /**
     * One rule row as the DAO returns it.
     *
     * @return array<string, ?string>
     */
    private static function rule(string $kind, ?string $plugin, ?string $editorId, ?string $type = null): array
    {
        return ['rule_kind' => $kind, 'quest_plugin' => $plugin, 'quest_editor_id' => $editorId, 'quest_type' => $type,
            'target_plugin' => null, 'target_editor_id' => null];
    }
}
