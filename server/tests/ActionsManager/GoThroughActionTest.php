<?php

/**
 * Tests the entrances a line may offer to go_through, its closed-choice row, the label resolution and the
 * dialogue.action fields, and how ActionDefinitions declares the family.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionChoices;
use Chim\Managers\ActionsManager\ActionDefinitions;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\GoThroughAction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GoThroughActionTest extends TestCase
{
    private const OWNER = '0001A694';

    public function testKeepsExactRowsNearestFirst(): void
    {
        $items = GoThroughAction::candidates(['go_through_targets' => [
            ['rid' => 'FF000ABC', 'name' => 'Breezehome (Wooden Door)', 'distance' => 210.5],
            ['rid' => '0001A6F2', 'name' => 'Iron Sword', 'distance' => 80],
        ]], self::OWNER);

        $this->assertSame([
            ['rid' => '0001A6F2', 'name' => 'Iron Sword', 'distance' => 80.0],
            ['rid' => 'FF000ABC', 'name' => 'Breezehome (Wooden Door)', 'distance' => 210.5],
        ], $items);
    }

    public function testKeepsOnlyTheNearestOfTheSameName(): void
    {
        $items = GoThroughAction::candidates(['go_through_targets' => [
            ['rid' => 'FF000001', 'name' => 'Iron Sword', 'distance' => 300.0],
            ['rid' => 'FF000002', 'name' => 'iron sword', 'distance' => 120.0],
            ['rid' => 'FF000003', 'name' => 'Apple', 'distance' => 50.0],
        ]], self::OWNER);

        $this->assertSame(['Apple', 'iron sword'], GoThroughAction::labels($items));
        $this->assertSame(['entrance_rid' => 'FF000002'], GoThroughAction::selection(['action_target' => 'iron sword'], $items));
    }

    public function testDropsAReferenceListedTwice(): void
    {
        $items = GoThroughAction::candidates(['go_through_targets' => [
            ['rid' => 'FF000001', 'name' => 'Iron Sword', 'distance' => 300.0],
            ['rid' => 'FF000001', 'name' => 'Steel Sword', 'distance' => 100.0],
            ['rid' => 'FF000003', 'name' => 'Apple', 'distance' => 50.0],
        ]], self::OWNER);

        $this->assertSame([['rid' => 'FF000003', 'name' => 'Apple', 'distance' => 50.0]], $items);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function refusedRows(): array
    {
        return [
            'not an object' => ['Iron Sword'],
            'extra key' => [['rid' => 'FF000ABC', 'name' => 'Iron Sword', 'distance' => 10.0, 'count' => 1]],
            'missing distance' => [['rid' => 'FF000ABC', 'name' => 'Iron Sword']],
            'lower case rid' => [['rid' => 'ff000abc', 'name' => 'Iron Sword', 'distance' => 10.0]],
            'prefixed rid' => [['rid' => '0xFF000ABC', 'name' => 'Iron Sword', 'distance' => 10.0]],
            'zero rid' => [['rid' => '00000000', 'name' => 'Iron Sword', 'distance' => 10.0]],
            'player' => [['rid' => '00000014', 'name' => 'Iron Sword', 'distance' => 10.0]],
            'the npc' => [['rid' => self::OWNER, 'name' => 'Iron Sword', 'distance' => 10.0]],
            'blank name' => [['rid' => 'FF000ABC', 'name' => '   ', 'distance' => 10.0]],
            'untrimmed name' => [['rid' => 'FF000ABC', 'name' => ' Iron Sword', 'distance' => 10.0]],
            'control character' => [['rid' => 'FF000ABC', 'name' => "Iron\x07Sword", 'distance' => 10.0]],
            'long name' => [['rid' => 'FF000ABC', 'name' => str_repeat('a', GoThroughAction::MAX_NAME_BYTES + 1), 'distance' => 10.0]],
            'string distance' => [['rid' => 'FF000ABC', 'name' => 'Iron Sword', 'distance' => '10']],
            'negative distance' => [['rid' => 'FF000ABC', 'name' => 'Iron Sword', 'distance' => -1.0]],
            'far' => [['rid' => 'FF000ABC', 'name' => 'Iron Sword', 'distance' => GoThroughAction::CANDIDATE_RANGE + 1.0]],
            'infinite' => [['rid' => 'FF000ABC', 'name' => 'Iron Sword', 'distance' => INF]],
        ];
    }

    #[DataProvider('refusedRows')]
    public function testRefusesMalformedRows(mixed $row): void
    {
        $this->assertSame([], GoThroughAction::candidates(['go_through_targets' => [$row]], self::OWNER));
    }

    public function testATooLongOrMissingListOffersNothing(): void
    {
        $rows = [];
        for ($index = 0; $index <= GoThroughAction::MAX_TARGETS; ++$index) {
            $rows[] = ['rid' => sprintf('FF%06X', $index + 1), 'name' => "Item {$index}", 'distance' => 10.0];
        }

        $this->assertSame([], GoThroughAction::candidates(['go_through_targets' => $rows], self::OWNER));
        $this->assertSame([], GoThroughAction::candidates([], self::OWNER));
        $this->assertSame([], GoThroughAction::candidates(['go_through_targets' => ['a' => []]], self::OWNER));
    }

    public function testTheRowNamesEachObjectAndItsDistanceAsAClosedChoice(): void
    {
        $items = GoThroughAction::candidates(['go_through_targets' => [
            ['rid' => 'FF000ABC', 'name' => 'Breezehome (Wooden Door)', 'distance' => 143.6],
            ['rid' => '0001A6F2', 'name' => 'Iron Sword', 'distance' => 80],
        ]], self::OWNER);
        $row = GoThroughAction::rowFor(GoThroughAction::actions()[0], $items);

        $this->assertSame('go_through', $row['name']);
        $this->assertSame(['Iron Sword', 'Breezehome (Wooden Door)'], ActionChoices::of($row));
        $this->assertStringContainsString(
            'Ways in and out near you: Iron Sword (1 m away), Breezehome (Wooden Door) (2 m away).',
            $row['description']
        );
        $this->assertStringContainsString('Accepted entrances: ["Iron Sword","Breezehome (Wooden Door)"].', $row['description']);
        $this->assertSame('Exactly one of: ["Iron Sword","Breezehome (Wooden Door)"].', $row['arguments']['target']);
        $this->assertSame(['target' => 'action_target'], $row['fields']);
    }

    public function testNoObjectsLeavesTheRowWithoutChoices(): void
    {
        $row = GoThroughAction::actions()[0];

        $this->assertSame($row, GoThroughAction::rowFor($row, []));
        $this->assertNull(ActionChoices::of($row));
    }

    public function testOnlyAnOfferedLabelSelectsAReference(): void
    {
        $items = [['rid' => 'FF000ABC', 'name' => 'Breezehome (Wooden Door)', 'distance' => 143.6]];

        $this->assertSame(['entrance_rid' => 'FF000ABC'], GoThroughAction::selection(['action_target' => 'Breezehome (Wooden Door)'], $items));
        $this->assertSame(['entrance_rid' => 'FF000ABC'], GoThroughAction::selection(['action_target' => ' breezehome (wooden door) '], $items));
        $this->assertNull(GoThroughAction::selection(['action_target' => 'FF000ABC'], $items));
        $this->assertNull(GoThroughAction::selection(['action_target' => 'Iron Sword'], $items));
        $this->assertNull(GoThroughAction::selection(['action_target' => ''], $items));
        $this->assertNull(GoThroughAction::selection([], $items));
    }

    public function testAnAgreedOrderNamesOneEntrance(): void
    {
        $doors = [
            ['rid' => '000000A1', 'name' => 'Basement (Door)', 'distance' => 900.0],
            ['rid' => '000000A2', 'name' => 'Outside, Elysium Estate (Door)', 'distance' => 1400.0],
        ];

        $this->assertSame(['go_through_1' => 'Basement (Door)', 'go_through_2' => 'Outside, Elysium Estate (Door)'], GoThroughAction::agreedOrders($doors));
        $reply = GoThroughAction::agreedReply('go_through_2', $doors);
        $this->assertSame('go_through', $reply['action']);
        $this->assertSame(['entrance_rid' => '000000A2'], GoThroughAction::selection($reply, $doors));
        $this->assertSame(['action' => 'take_seat'], GoThroughAction::agreedReply('take_seat', $doors));
        $this->assertStringContainsString('Outside, Elysium Estate (Door)', GoThroughAction::rowFor(GoThroughAction::actions()[0], $doors)['summary']);
    }

    public function testResultAndReceiptShape(): void
    {
        $fields = GoThroughAction::result(['entrance_rid' => 'FF000ABC']);

        $this->assertSame(['go_through' => ['entrance_rid' => 'FF000ABC']], $fields);
        $this->assertTrue(GoThroughAction::coversReceipt($fields, 'go_through'));
        $this->assertFalse(GoThroughAction::coversReceipt($fields, 'move_to'));
        $this->assertFalse(GoThroughAction::isResult(['go_through' => ['entrance_rid' => 'ff000abc']]));
        $this->assertFalse(GoThroughAction::isResult(['go_through' => ['entrance_rid' => 'FF000ABC', 'count' => 1]]));
        $this->assertFalse(GoThroughAction::isResult($fields + ['companion_order' => 'wait']));
        $this->assertTrue(ActionReceipt::covers(['action' => 'go_through', 'fields' => $fields]));
    }

    public function testDefinitionIsAnOptInClosedChoiceWithItsOwnCapability(): void
    {
        $definition = ActionDefinitions::forAction('go_through');

        $this->assertNotNull($definition);
        $this->assertSame(GoThroughAction::class, $definition->owner);
        $this->assertSame('go_through', $definition->requestFlag);
        $this->assertSame(['go_through_targets'], $definition->candidates);
        $this->assertTrue($definition->optIn);
        $this->assertSame(ActionChoices::KEY, $definition->resolution);
        $this->assertSame(['npc'], $definition->scopes);
        $this->assertTrue(ActionDefinitions::capabilities()['go_through'] ?? false);
        $this->assertTrue(ActionDefinitions::acceptsReceipt('go_through'));
        ActionDefinitions::assertValid();
    }
}
