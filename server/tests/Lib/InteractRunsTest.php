<?php

/**
 * Locks Interact narration, the supported-effect list, receipt evidence and free-text plan checks without a database.
 */
declare(strict_types=1);

namespace Chim\Tests\Lib;

use Chim\Managers\InteractManager\InteractCompositions;
use Chim\Managers\InteractManager\InteractEffects;
use Chim\Managers\InteractManager\InteractPlugins;
use Chim\Managers\InteractManager\InteractPlanner;
use Chim\Managers\InteractManager\InteractRuns;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class InteractRunsTest extends TestCase
{
    /**
     * Mend on a full actor is refused, then the dependent step is skipped.
     * Neither outcome is a failed effect, so the wound line stays unused.
     */
    public function testARefusalDoesNotNarrateTheFailureLine(): void
    {
        $narration = InteractRuns::narrate('The body does not answer.', [
            $this->step('refused', 'The wound closes and color returns to the face.', 'The wound does not close.'),
            $this->step('skipped', 'Breath steadies and the limbs feel lighter.', 'The body stays spent.'),
        ]);

        $this->assertSame(['text' => '', 'parts' => []], $narration);
    }

    /**
     * A step that actually failed still contributes its own failure line.
     */
    public function testAFailedStepKeepsItsFailureLineBesideARefusal(): void
    {
        $narration = InteractRuns::narrate('The body does not answer.', [
            $this->step('failed', 'The wound closes and color returns to the face.', 'The wound does not close.'),
            $this->step('refused', 'Breath steadies and the limbs feel lighter.', 'The body stays spent.'),
        ]);

        $this->assertSame(
            ['text' => 'The wound does not close.', 'parts' => ['The wound does not close.']],
            $narration
        );
    }

    /**
     * When every step failed, the composition line replaces the step lines.
     */
    public function testEveryFailedStepUsesTheCompositionLine(): void
    {
        $narration = InteractRuns::narrate('The body does not answer.', [
            $this->step('failed', 'The wound closes and color returns to the face.', 'The wound does not close.'),
            $this->step('failed', 'Breath steadies and the limbs feel lighter.', 'The body stays spent.'),
        ]);

        $this->assertSame(
            ['text' => 'The body does not answer.', 'parts' => ['The body does not answer.']],
            $narration
        );
    }

    /**
     * An applied step keeps its success line when a later step is only refused.
     */
    public function testAnAppliedStepKeepsItsLineBesideARefusal(): void
    {
        $narration = InteractRuns::narrate('The body does not answer.', [
            $this->step('applied', 'The wound closes and color returns to the face.', 'The wound does not close.'),
            $this->step('refused', 'Breath steadies and the limbs feel lighter.', 'The body stays spent.'),
        ]);

        $this->assertSame([
            'text' => 'The wound closes and color returns to the face.',
            'parts' => ['The wound closes and color returns to the face.'],
        ], $narration);
    }

    /**
     * A newer client may advertise an effect this server does not register.
     * Every donor name is registered now, so frost is kept.
     * A registered effect keeps the version the client sent.
     */
    public function testAnUnknownAdvertisedEffectIsIgnored(): void
    {
        $effects = InteractRuns::supportedEffects([
            ['name' => 'heal', 'v' => 1],
            ['name' => 'future_effect', 'v' => 1],
            ['name' => 'future_effect', 'v' => 1],
            ['name' => 'frost', 'v' => 1],
            ['name' => 'restore_magicka', 'v' => 2],
        ]);

        $this->assertSame(['heal' => 1, 'frost' => 1, 'restore_magicka' => 2], $effects);
    }

    /**
     * A free-text plan with no step narrates its failure line once.
     */
    public function testAnEmptyPlanNarratesItsFailureLine(): void
    {
        $this->assertSame(
            ['text' => 'Nothing came of it.', 'parts' => ['Nothing came of it.']],
            InteractRuns::narrate('Nothing came of it.', [])
        );
    }

    /**
     * A restore keeps its first-wave evidence shape; a harmful actor value effect must lower the value.
     */
    public function testActorValueEvidenceKeepsTheRestoreShapeAndChecksDirection(): void
    {
        $this->assertSame(
            ['av' => 'health', 'before' => 40, 'after' => 60],
            InteractEffects::acceptedEvidence(['effect' => 'heal', 'value' => 25], ['kind' => 'actor_value', 'av' => 'health', 'before' => 40, 'after' => 60.0])
        );
        $this->assertNotNull(InteractEffects::acceptedEvidence(
            ['effect' => 'injure', 'value' => 10],
            ['kind' => 'actor_value', 'av' => 'health', 'before' => 50, 'after' => 41]
        ));
        $this->assertNull(InteractEffects::acceptedEvidence(
            ['effect' => 'injure', 'value' => 10],
            ['kind' => 'actor_value', 'av' => 'health', 'before' => 41, 'after' => 50]
        ));
    }

    /**
     * Evidence of another kind, another family or the wrong direction is not accepted.
     */
    public function testEvidenceMustMatchTheEffect(): void
    {
        $this->assertNotNull(InteractEffects::acceptedEvidence(
            ['effect' => 'poison', 'value' => 5, 'duration' => 20],
            ['kind' => 'active_effect', 'effect' => 'poison', 'present' => true, 'duration' => 19.5]
        ));
        $this->assertNull(InteractEffects::acceptedEvidence(
            ['effect' => 'poison', 'value' => 5, 'duration' => 20],
            ['kind' => 'active_effect', 'effect' => 'burning', 'present' => true, 'duration' => 19.5]
        ));
        $this->assertNull(InteractEffects::acceptedEvidence(
            ['effect' => 'unlock', 'value' => 0],
            ['kind' => 'state', 'field' => 'locked', 'before' => false, 'after' => true]
        ));
        $this->assertNull(InteractEffects::acceptedEvidence(
            ['effect' => 'give', 'value' => 2],
            ['kind' => 'inventory', 'base_rid' => '0001F4AB', 'owner' => 'player', 'before' => 3, 'after' => 1],
            ['base_rid' => '00012345']
        ));
        // destroy on an object without destruction data reports the reference disabled.
        $this->assertNotNull(InteractEffects::acceptedEvidence(
            ['effect' => 'destroy', 'value' => 50],
            ['kind' => 'state', 'field' => 'disabled', 'before' => false, 'after' => true]
        ));
        $this->assertSame(
            ['kind' => 'none'],
            InteractEffects::acceptedEvidence(['effect' => 'observe', 'value' => 0], ['kind' => 'none'])
        );
    }

    /**
     * Only the first-wave restores may appear in a stored composition.
     */
    public function testOnlyTheRestoresAreComposable(): void
    {
        $this->assertTrue(InteractEffects::composable('heal'));
        $this->assertFalse(InteractEffects::composable('frost'));
        $this->assertSame('registered', InteractEffects::status('frost'));
        $this->assertSame('unknown', InteractEffects::status('future_effect'));
    }

    /**
     * Invalid planner steps are dropped one by one, pickup folds into consume_world,
     * a step whose dependency was dropped goes too, and only one inventory effect stays.
     */
    public function testThePlannerKeepsOnlyValidSteps(): void
    {
        $request = [
            'target_kind' => 'object',
            'item' => null,
            'magic' => null,
            'effects_supported' => ['pickup' => 1, 'consume_world' => 1, 'open' => 1, 'store' => 1, 'drop' => 1, 'heal' => 1, 'lock' => 1],
        ];
        $step = static fn (string $effect, int|float $value, array $requires = []): array => [
            'effect' => $effect, 'value' => $value, 'duration' => 0, 'direction' => '', 'axis' => '',
            'requires' => $requires, 'alive' => false, 'narration' => "The player used {$effect}.", 'failure_narration' => '',
        ];
        $plan = InteractPlanner::validatedPlan([
            'steps' => [
                $step('open', 0),
                $step('pickup', 0, [0]),
                $step('heal', 10),
                $step('consume_world', 0, [1]),
                $step('store', 1, [0]),
                $step('drop', 1),
                $step('lock', 300),
                $step('lock', 5, [6]),
            ],
            'failure_narration' => '',
        ], $request, 5);

        // Without an item, store and drop are not offered.
        $this->assertSame(['open', 'consume_world'], array_column($plan['steps'], 'effect'));
        $this->assertSame([[], [0]], array_column($plan['steps'], 'requires'));
        $this->assertSame([0, 1], array_column($plan['steps'], 'index'));
        $this->assertSame(InteractPlanner::DEFAULT_FAILURE, $plan['failure_narration']);

        // With an item in hand, consume_world is not offered and only the first inventory effect stays.
        $request['item'] = ['base_rid' => '0001F4AB'];
        $plan = InteractPlanner::validatedPlan([
            'steps' => [$step('open', 0), $step('consume_world', 0), $step('store', 1, [0]), $step('drop', 1)],
            'failure_narration' => '',
        ], $request, 5);
        $this->assertSame(['open', 'store'], array_column($plan['steps'], 'effect'));
        $this->assertSame([[], [0]], array_column($plan['steps'], 'requires'));
    }

    /**
     * Plugin descriptors are checked one by one; a plugin step keeps to its declared bounds and counts toward the step limit.
     */
    public function testPluginActionStepsStayWithinTheirDeclaration(): void
    {
        $descriptor = static fn (string $id, array $targets = ['living'], string $item = 'forbidden'): array => [
            'id' => $id, 'description' => 'Ask the spirit to bless the target.', 'targets' => $targets, 'item' => $item,
            'min' => 0, 'max' => 3, 'whole' => true, 'rev' => 4,
        ];
        $accepted = InteractPlugins::accept([
            $descriptor('spirits:bless'),
            $descriptor('chim:bless'),
            $descriptor('twice:seen'),
            $descriptor('twice:seen'),
            $descriptor('objects:only', ['object']),
            ['id' => 'bad:shape'] + $descriptor('bad:shape') + ['extra' => 1],
        ]);
        $this->assertSame(['spirits:bless', 'objects:only'], array_keys($accepted));
        // The old CHIM shape is read too: version 1, living_actor and dead_actor, no revision.
        $legacy = InteractPlugins::accept([[
            'version' => 1, 'id' => 'old:wave', 'description' => 'Wave.', 'targets' => ['living_actor', 'dead_actor'],
            'item' => 'optional', 'min' => 0, 'max' => 1, 'whole' => true,
        ]]);
        $this->assertSame(['living', 'dead'], $legacy['old:wave']['targets']);
        $this->assertNull($legacy['old:wave']['rev']);

        $request = [
            'target_kind' => 'living',
            'item' => null,
            'magic' => null,
            'effects_supported' => ['heal' => 1, 'frost' => 1],
            'plugins' => $accepted,
        ];
        $step = static fn (string $effect, int|float $value, array $extra = []): array => $extra + [
            'effect' => $effect, 'value' => $value, 'duration' => 0, 'direction' => '', 'axis' => '',
            'requires' => [], 'alive' => true, 'narration' => "The player used {$effect}.", 'failure_narration' => '',
        ];
        $plan = InteractPlanner::validatedPlan(['steps' => [
            $step('spirits:bless', 2),
            $step('spirits:bless', 9),
            $step('spirits:bless', 1, ['duration' => 5]),
            $step('objects:only', 0),
            $step('heal', 10, ['requires' => [0]]),
            $step('frost', 3, ['duration' => 10]),
        ], 'failure_narration' => 'Nothing.'], $request, 2);

        $this->assertSame(['spirits:bless', 'heal'], array_column($plan['steps'], 'effect'));
        $this->assertSame(['rev' => 4, 'min' => 0, 'max' => 3, 'whole' => true], $plan['steps'][0]['plugin']);
        $this->assertSame([0], $plan['steps'][1]['requires']);
    }

    /**
     * A recipe step is replaced by the recipe's own steps; dependencies follow, and a recipe past the limit is dropped whole.
     */
    public function testARecipeStepExpandsIntoItsBuiltInSteps(): void
    {
        $mend = InteractCompositions::definition('chim:mend');
        $this->assertNotNull($mend);
        $request = [
            'target_kind' => 'living',
            'item' => null,
            'magic' => null,
            'effects_supported' => ['heal' => 1, 'restore_stamina' => 1, 'frost' => 1],
        ];
        $step = static fn (string $effect, int|float $value, array $requires = [], int $duration = 0): array => [
            'effect' => $effect, 'value' => $value, 'duration' => $duration, 'direction' => '', 'axis' => '',
            'requires' => $requires, 'alive' => true, 'narration' => "The player used {$effect}.", 'failure_narration' => '',
        ];
        $reply = ['steps' => [
            $step('frost', 3, [], 10),
            $step('recipe:chim:mend', 0, [0]),
            $step('heal', 5, [1]),
        ], 'failure_narration' => ''];
        $recipes = ['recipe:chim:mend' => $mend];

        $plan = InteractPlanner::validatedPlan($reply, $request, 5, $recipes);
        $this->assertSame(['frost', 'heal', 'restore_stamina', 'heal'], array_column($plan['steps'], 'effect'));
        $this->assertSame([[], [0], [0, 1], [1, 2]], array_column($plan['steps'], 'requires'));
        $this->assertSame('The wound closes and color returns to the face.', $plan['steps'][1]['narration']);
        $this->assertSame([['id' => 'chim:mend', 'rev' => 1, 'start' => 1, 'count' => 2]], $plan['recipes']);

        $short = InteractPlanner::validatedPlan($reply, $request, 2, $recipes);
        $this->assertSame(['frost'], array_column($short['steps'], 'effect'));
        $this->assertSame([], $short['recipes']);
    }

    /**
     * dispel is bounded by the spells the snapshot lists, and consume_world is not offered with an item in hand.
     */
    public function testTheSnapshotNarrowsDispelAndAnItemHidesConsumeWorld(): void
    {
        $request = static fn (array $dispellable, ?array $item): array => [
            'target_kind' => 'living',
            'item' => $item,
            'magic' => null,
            'snapshot' => ['target' => ['dispellable' => $dispellable]],
            'effects_supported' => ['dispel' => 1, 'consume_world' => 1],
        ];
        $eligible = InteractPlanner::eligibleEffects($request([['index' => 0, 'name' => 'Oakflesh'], ['index' => 1, 'name' => 'Courage']], null));
        $this->assertSame(1, $eligible['dispel']['max']);
        $this->assertArrayNotHasKey('dispel', InteractPlanner::eligibleEffects($request([], null)));

        $object = $request([], ['base_rid' => '0001F4AB']);
        $object['target_kind'] = 'object';
        $this->assertArrayNotHasKey('consume_world', InteractPlanner::eligibleEffects($object));
    }

    /**
     * A plugin step keeps the plugin labelling: never applied, and each plugin reason carries its own outcome.
     * A described action whose steps confirmed nothing still gets a line that claims no effect.
     */
    public function testPluginReceiptLabelsAndTheNothingLine(): void
    {
        $this->assertTrue(InteractPlugins::receiptFits('unknown', 'plugin_succeeded'));
        $this->assertTrue(InteractPlugins::receiptFits('failed', 'plugin_failed'));
        $this->assertTrue(InteractPlugins::receiptFits('unknown', 'interrupted'));
        $this->assertFalse(InteractPlugins::receiptFits('applied', 'plugin_succeeded'));
        $this->assertFalse(InteractPlugins::receiptFits('failed', 'plugin_succeeded'));
        $this->assertFalse(InteractPlugins::receiptFits('unknown', 'plugin_made_up'));
        $this->assertTrue(InteractPlugins::receiptFits('unknown', 'handler_timeout'));
        $this->assertTrue(InteractPlugins::sourceFits('plugin_reported', 'plugin_failed'));
        $this->assertFalse(InteractPlugins::sourceFits('native', 'plugin_succeeded'));
        $this->assertTrue(InteractPlugins::reportedSuccess(['plugin' => ['rev' => 1]], 'unknown', 'plugin_succeeded'));
        $this->assertFalse(InteractPlugins::reportedSuccess(['effect' => 'heal'], 'unknown', 'plugin_succeeded'));

        $this->assertSame(
            ['text' => InteractRuns::NOTHING_CONFIRMED, 'parts' => [InteractRuns::NOTHING_CONFIRMED]],
            InteractRuns::narrate('Nothing came of it.', [$this->step('unknown', 'The door opened.', 'It stuck.')], InteractRuns::NOTHING_CONFIRMED)
        );
    }

    /**
     * A version that is not a positive integer is refused before admission.
     */
    public function testABadSupportedEffectVersionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A supported effect version is not usable.');

        InteractRuns::supportedEffects([['name' => 'heal', 'v' => 0]]);
    }

    /**
     * A name longer than the receipt effect bound is refused rather than ignored.
     */
    public function testALongSupportedEffectNameIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A supported effect is not registered.');

        InteractRuns::supportedEffects([['name' => str_repeat('a', 65), 'v' => 1]]);
    }

    /**
     * Repeating a registered effect is still a bad advertisement.
     */
    public function testARepeatedRegisteredEffectIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A supported effect is not registered.');

        InteractRuns::supportedEffects([
            ['name' => 'heal', 'v' => 1],
            ['name' => 'heal', 'v' => 1],
        ]);
    }

    /**
     * @return array{outcome: string, narration: string, failure_narration: string}
     */
    private function step(string $outcome, string $narration, string $failureNarration): array
    {
        return [
            'outcome' => $outcome,
            'narration' => $narration,
            'failure_narration' => $failureNarration,
        ];
    }
}
