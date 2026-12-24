<?php

/**
 * Tests the loose objects a line may offer to pick_up_item, its closed-choice row, the label resolution and the
 * dialogue.action fields, and how ActionDefinitions declares the family.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionChoices;
use Chim\Managers\ActionsManager\ActionDefinitions;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\PickUpItemAction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PickUpItemActionTest extends TestCase
{
    private const OWNER = '0001A694';

    public function testKeepsExactRowsNearestFirst(): void
    {
        $items = PickUpItemAction::candidates(['pick_up_item_targets' => [
            ['rid' => 'FF000ABC', 'name' => 'Dreamstride', 'distance' => 210.5],
            ['rid' => '0001A6F2', 'name' => 'Iron Sword', 'distance' => 80],
        ]], self::OWNER);

        $this->assertSame([
            ['rid' => '0001A6F2', 'name' => 'Iron Sword', 'distance' => 80.0],
            ['rid' => 'FF000ABC', 'name' => 'Dreamstride', 'distance' => 210.5],
        ], $items);
    }

    public function testKeepsOnlyTheNearestOfTheSameName(): void
    {
        $items = PickUpItemAction::candidates(['pick_up_item_targets' => [
            ['rid' => 'FF000001', 'name' => 'Iron Sword', 'distance' => 300.0],
            ['rid' => 'FF000002', 'name' => 'iron sword', 'distance' => 120.0],
            ['rid' => 'FF000003', 'name' => 'Apple', 'distance' => 50.0],
        ]], self::OWNER);

        $this->assertSame(['Apple', 'iron sword'], PickUpItemAction::labels($items));
        $this->assertSame(['item_rid' => 'FF000002'], PickUpItemAction::selection(['action_target' => 'iron sword'], $items));
    }

    public function testDropsAReferenceListedTwice(): void
    {
        $items = PickUpItemAction::candidates(['pick_up_item_targets' => [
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
            'long name' => [['rid' => 'FF000ABC', 'name' => str_repeat('a', PickUpItemAction::MAX_NAME_BYTES + 1), 'distance' => 10.0]],
            'string distance' => [['rid' => 'FF000ABC', 'name' => 'Iron Sword', 'distance' => '10']],
            'negative distance' => [['rid' => 'FF000ABC', 'name' => 'Iron Sword', 'distance' => -1.0]],
            'far' => [['rid' => 'FF000ABC', 'name' => 'Iron Sword', 'distance' => PickUpItemAction::CANDIDATE_RANGE + 1.0]],
            'infinite' => [['rid' => 'FF000ABC', 'name' => 'Iron Sword', 'distance' => INF]],
        ];
    }

    #[DataProvider('refusedRows')]
    public function testRefusesMalformedRows(mixed $row): void
    {
        $this->assertSame([], PickUpItemAction::candidates(['pick_up_item_targets' => [$row]], self::OWNER));
    }

    public function testATooLongOrMissingListOffersNothing(): void
    {
        $rows = [];
        for ($index = 0; $index <= PickUpItemAction::MAX_TARGETS; ++$index) {
            $rows[] = ['rid' => sprintf('FF%06X', $index + 1), 'name' => "Item {$index}", 'distance' => 10.0];
        }

        $this->assertSame([], PickUpItemAction::candidates(['pick_up_item_targets' => $rows], self::OWNER));
        $this->assertSame([], PickUpItemAction::candidates([], self::OWNER));
        $this->assertSame([], PickUpItemAction::candidates(['pick_up_item_targets' => ['a' => []]], self::OWNER));
    }

    public function testTheRowNamesEachObjectAndItsDistanceAsAClosedChoice(): void
    {
        $items = PickUpItemAction::candidates(['pick_up_item_targets' => [
            ['rid' => 'FF000ABC', 'name' => 'Dreamstride', 'distance' => 143.6],
            ['rid' => '0001A6F2', 'name' => 'Iron Sword', 'distance' => 80],
        ]], self::OWNER);
        $row = PickUpItemAction::rowFor(PickUpItemAction::actions()[0], $items);

        $this->assertSame('pick_up_item', $row['name']);
        $this->assertSame(['Iron Sword', 'Dreamstride'], ActionChoices::of($row));
        $this->assertStringContainsString(
            'Loose objects near you: Iron Sword (1 m away), Dreamstride (2 m away).',
            $row['description']
        );
        $this->assertStringContainsString('Accepted objects: ["Iron Sword","Dreamstride"].', $row['description']);
        $this->assertSame('Exactly one of: ["Iron Sword","Dreamstride"].', $row['arguments']['target']);
        $this->assertSame(['target' => 'action_target'], $row['fields']);
    }

    /**
     * Log 9611: the decision model named an offered object but also copied a carried item's FormID into item.
     * The label is the only argument, so the stray item and amount are ignored; an unoffered target still drops it.
     */
    public function testAStrayItemBesideAnOfferedLabelKeepsTheAction(): void
    {
        $items = PickUpItemAction::candidates(['pick_up_item_targets' => [
            ['rid' => 'FF001234', 'name' => 'Nord Mead', 'distance' => 150.0],
        ]], self::OWNER);
        $offered = ['pick_up_item' => PickUpItemAction::rowFor(PickUpItemAction::actions()[0], $items)];

        $this->assertSame(
            ['action' => 'pick_up_item', 'action_target' => 'Nord Mead'],
            ActionResolver::fieldsFor(['action' => 'pick_up_item', 'target' => 'Nord Mead', 'item' => '0x00034C5D', 'amount' => 0], $offered, [], [])
        );
        $this->assertSame(
            ['action' => 'pick_up_item', 'action_target' => 'Nord Mead'],
            ActionResolver::fieldsFor(['action' => 'pick_up_item', 'target' => 'Nord Mead', 'item' => '', 'amount' => 2], $offered, [], [])
        );
        $this->assertSame(
            ['action' => ''],
            ActionResolver::fieldsFor(['action' => 'pick_up_item', 'target' => 'Black-Briar Mead', 'item' => '0x00034C5D', 'amount' => 0], $offered, [], [])
        );
    }

    public function testNoObjectsLeavesTheRowWithoutChoices(): void
    {
        $row = PickUpItemAction::actions()[0];

        $this->assertSame($row, PickUpItemAction::rowFor($row, []));
        $this->assertNull(ActionChoices::of($row));
    }

    public function testOnlyAnOfferedLabelSelectsAReference(): void
    {
        $items = [['rid' => 'FF000ABC', 'name' => 'Dreamstride', 'distance' => 143.6]];

        $this->assertSame(['item_rid' => 'FF000ABC'], PickUpItemAction::selection(['action_target' => 'Dreamstride'], $items));
        $this->assertSame(['item_rid' => 'FF000ABC'], PickUpItemAction::selection(['action_target' => ' dreamstride '], $items));
        $this->assertNull(PickUpItemAction::selection(['action_target' => 'FF000ABC'], $items));
        $this->assertNull(PickUpItemAction::selection(['action_target' => 'Iron Sword'], $items));
        $this->assertNull(PickUpItemAction::selection(['action_target' => ''], $items));
        $this->assertNull(PickUpItemAction::selection([], $items));
    }

    public function testResultAndReceiptShape(): void
    {
        $fields = PickUpItemAction::result(['item_rid' => 'FF000ABC']);

        $this->assertSame(['pick_up_item' => ['item_rid' => 'FF000ABC']], $fields);
        $this->assertTrue(PickUpItemAction::coversReceipt($fields, 'pick_up_item'));
        $this->assertFalse(PickUpItemAction::coversReceipt($fields, 'move_to'));
        $this->assertFalse(PickUpItemAction::isResult(['pick_up_item' => ['item_rid' => 'ff000abc']]));
        $this->assertFalse(PickUpItemAction::isResult(['pick_up_item' => ['item_rid' => 'FF000ABC', 'count' => 1]]));
        $this->assertFalse(PickUpItemAction::isResult($fields + ['companion_order' => 'wait']));
        $this->assertTrue(ActionReceipt::covers(['action' => 'pick_up_item', 'fields' => $fields]));
    }

    public function testDefinitionIsAnOptInClosedChoiceWithItsOwnCapability(): void
    {
        $definition = ActionDefinitions::forAction('pick_up_item');

        $this->assertNotNull($definition);
        $this->assertSame(PickUpItemAction::class, $definition->owner);
        $this->assertSame('pick_up_item', $definition->requestFlag);
        $this->assertSame(['pick_up_item_targets'], $definition->candidates);
        $this->assertTrue($definition->optIn);
        $this->assertSame(ActionChoices::KEY, $definition->resolution);
        $this->assertSame(['npc'], $definition->scopes);
        $this->assertTrue(ActionDefinitions::capabilities()['pick_up_item'] ?? false);
        $this->assertTrue(ActionDefinitions::acceptsReceipt('pick_up_item'));
        ActionDefinitions::assertValid();
    }
}
