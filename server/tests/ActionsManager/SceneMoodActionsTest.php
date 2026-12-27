<?php

/**
 * Tests the scene_moods policy field: which actions take it, how it is stored, and that a pinned action passes the
 * Rechat rule only while the turn's stored mood is one of its moods. No database is read.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionEligibility;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\SceneMoodActions;
use Chim\Managers\ActionsManager\ToastAction;
use Chim\Managers\DecisionManager\SceneClassifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SceneMoodActionsTest extends TestCase
{
    protected function tearDown(): void
    {
        SceneMoodActions::forget();
    }

    /** Only the built-ins a Rechat can run take the field, and plugin content actions always do; it is empty by default. */
    public function testOnlyRechatCapableActionsTakeTheField(): void
    {
        foreach (SceneMoodActions::BUILTINS as $id) {
            $this->assertContains(SceneMoodActions::FIELD, ActionEligibility::fields($id) ?? [], $id);
        }
        $this->assertNotContains(SceneMoodActions::FIELD, ActionEligibility::fields(CompanionOrders::FOLLOW_ACTION) ?? []);
        $this->assertContains(SceneMoodActions::FIELD, ActionEligibility::CONTENT_FIELDS);
        $this->assertSame([], ActionEligibility::normalize(ToastAction::ACTION, [SceneMoodActions::FIELD => []]));
        $projected = ActionEligibility::project(ToastAction::ACTION, 0, []);
        $this->assertSame(SceneClassifier::genres(), $projected['scene_mood_choices']);
        $this->assertFalse($projected['restricted']);
    }

    /** Moods are stored once each, in the classifier's order; an unknown mood or a non-list is refused. */
    public function testMoodsAreStoredInGenreOrder(): void
    {
        $this->assertSame(
            [SceneMoodActions::FIELD => ['romance', 'chill']],
            ActionEligibility::normalize(ToastAction::ACTION, [SceneMoodActions::FIELD => ['chill', 'romance', 'chill']])
        );
        foreach ([['party'], 'chill', ['none'], ['mood' => 'chill']] as $bad) {
            try {
                ActionEligibility::normalize(ToastAction::ACTION, [SceneMoodActions::FIELD => $bad]);
                $this->fail('Accepted ' . json_encode($bad));
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString(SceneMoodActions::FIELD, $exception->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        ActionEligibility::normalize(CompanionOrders::FOLLOW_ACTION, [SceneMoodActions::FIELD => ['chill']]);
    }

    /** "Hide in Rechat" does not hide a pinned action while the stored mood matches; another or no mood keeps the rule. */
    public function testPinnedActionPassesTheRechatRuleOnlyForItsMood(): void
    {
        $policy = ['rechat' => 'hide', SceneMoodActions::FIELD => ['chill']];
        $turn = static fn (?string $mood): array => ActionEligibility::turnContext(null, [], null, [], null, true, null, null, null, null, $mood);
        $this->assertTrue(ActionEligibility::evaluate(ToastAction::ACTION, $policy, null, $turn('chill'))['eligible']);
        $this->assertSame(ActionEligibility::RULE_RECHAT, ActionEligibility::evaluate(ToastAction::ACTION, $policy, null, $turn('horror'))['reason']);
        $this->assertSame(ActionEligibility::RULE_RECHAT, ActionEligibility::evaluate(ToastAction::ACTION, $policy, null, $turn(null))['reason']);
        // Other rules still apply to a pinned action.
        $followers = ['available_to' => ['follower']] + $policy;
        $this->assertSame(ActionEligibility::RULE_AUDIENCE, ActionEligibility::evaluate(ToastAction::ACTION, $followers, null, $turn('chill'))['reason']);
        $this->assertTrue(SceneMoodActions::pins($policy, 'chill'));
        $this->assertFalse(SceneMoodActions::pins($policy, null));
        $this->assertFalse(SceneMoodActions::stillPinned(ToastAction::ACTION));
    }
}
