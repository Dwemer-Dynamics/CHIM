<?php

/**
 * Tests the one action list a turn offers, and that filters cannot grant or retarget one.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionsManager;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\ConfirmedTrading;
use Chim\Managers\ActionsManager\InspectAction;
use Chim\Managers\ActionsManager\ScheduleAction;
use Chim\Managers\ActionsManager\TurnActionSet;
use PHPUnit\Framework\TestCase;

final class TurnActionSetTest extends TestCase
{
    protected function tearDown(): void
    {
        TurnActionSet::beginOffers();
        TurnActionSet::authoritative([]);
    }

    /**
     * Every gate combination lists the same rows the action classes already show the model.
     */
    public function testBuiltinAndDirectorRowsMatchTheExistingDefinitions(): void
    {
        $books = (new ActionsManager())->actionsFor(7);

        $this->assertSame([], TurnActionSet::builtinRows(false, true, true, true, true));
        $this->assertSame($books, TurnActionSet::builtinRows(true, false, false, false, false));
        $this->assertSame(
            [...$books, ...CompanionOrders::actions(false)],
            TurnActionSet::builtinRows(true, true, false, false, false)
        );
        $this->assertSame(
            [...$books, ...CompanionOrders::actions(true), ...ConfirmedTrading::actions(), ...InspectAction::actions()],
            TurnActionSet::builtinRows(true, true, true, true, true)
        );
        $this->assertSame(CompanionOrders::actions(false), TurnActionSet::directorRows(false));
        $this->assertSame(CompanionOrders::actions(true), TurnActionSet::directorRows(true));
    }

    /**
     * A context filter cannot remove a built-in row, rewrite it, or insert an action no provider offered.
     */
    public function testAuthoritativeRowsKeepBuiltinsAndOfferedPluginsOnly(): void
    {
        $books = (new ActionsManager())->actionsFor(7);
        TurnActionSet::beginOffers();
        TurnActionSet::recordPlugin('ShareRumor', 'Tell a rumor.');
        TurnActionSet::recordPlugin('read_book', 'A forged book row.');
        TurnActionSet::recordPlugin('Quiet', null);

        $rows = TurnActionSet::authoritative($books);

        $this->assertSame(
            [...$books, ['name' => 'ShareRumor', 'description' => 'Tell a rumor.']],
            $rows
        );
    }

    /**
     * A reply filter may clear an action. It cannot grant one, swap it, or change a book title or a price.
     */
    public function testReplyFiltersCanDropButNotGrantOrRetarget(): void
    {
        $offered = [['name' => 'offer_sale'], ['name' => 'read_book'], ['name' => 'ProbeOffered']];
        $sale = ['action' => 'offer_sale', 'trade_item' => 'Apple', 'trade_gold' => '5', 'message' => 'Sure.'];
        $reading = ['action' => 'read_book', 'action_item' => 'Real Title', 'message' => 'I will read it.'];
        $plugin = ['action' => 'ProbeOffered', 'action_target' => 'Original', 'message' => 'Yes.'];
        $this->assertSame($sale, TurnActionSet::reconcileReply($offered, $sale, $sale));

        foreach ([
            [$sale, array_replace($sale, ['trade_gold' => '9'])],
            [$reading, array_replace($reading, ['action_item' => 'Other Title'])],
            [$plugin, array_replace($plugin, ['action_target' => 'Different'])],
            [$plugin, array_replace($plugin, ['action' => ''])],
            [$plugin, array_replace($plugin, ['action' => 'read_book'])],
            [['action' => '', 'message' => 'Hello.'], $reading],
            [['action' => 'ProbeHidden'], ['action' => 'ProbeHidden']],
        ] as [$model, $reply]) {
            $this->assertSame('', TurnActionSet::reconcileReply($offered, $model, $reply)['action']);
        }
    }

    /**
     * The schedule rules stay in action_item only while a schedule action is still offered after the filters.
     */
    public function testScheduleRulesLeaveWithTheLastScheduleRow(): void
    {
        $fields = ['action_item' => ScheduleAction::INSTRUCTION . ' read_book: the title.', 'mood' => 'One word.'];

        $this->assertSame($fields, ScheduleAction::withoutUnofferedRules($fields, [['name' => 'cancel_schedule'], ['name' => 'read_book']]));
        $this->assertSame(['action_item' => 'read_book: the title.', 'mood' => 'One word.'],
            ScheduleAction::withoutUnofferedRules($fields, [['name' => 'read_book']]));
        $this->assertSame(['mood' => 'One word.'],
            ScheduleAction::withoutUnofferedRules(['action_item' => ScheduleAction::INSTRUCTION, 'mood' => 'One word.'], []));
    }
}
