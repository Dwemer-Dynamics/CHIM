<?php

/**
 * Tests the held item a line may expose, the fact the NPC reads and the dialogue.action fields of take_held_item.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\TakeHeldItemAction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TakeHeldItemActionTest extends TestCase
{
    public function testReadsAnExactHeldItem(): void
    {
        $held = TakeHeldItemAction::heldItem(['held_item' => ['rid' => 'FF000ABC', 'name' => '  Iron   Sword ']]);

        $this->assertSame(['rid' => 'FF000ABC', 'name' => 'Iron Sword'], $held);
        $this->assertSame(['take_held_item' => ['item_rid' => 'FF000ABC']], TakeHeldItemAction::result($held));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function refusedRows(): array
    {
        return [
            'missing' => [null],
            'list' => [['FF000ABC', 'Iron Sword']],
            'extra key' => [['rid' => 'FF000ABC', 'name' => 'Iron Sword', 'count' => 1]],
            'lower case rid' => [['rid' => 'ff000abc', 'name' => 'Iron Sword']],
            'prefixed rid' => [['rid' => '0xFF000ABC', 'name' => 'Iron Sword']],
            'zero rid' => [['rid' => '00000000', 'name' => 'Iron Sword']],
            'player' => [['rid' => '00000014', 'name' => 'Player']],
            'empty name' => [['rid' => 'FF000ABC', 'name' => '   ']],
            'control character' => [['rid' => 'FF000ABC', 'name' => "Iron\x07Sword"]],
            'long name' => [['rid' => 'FF000ABC', 'name' => str_repeat('a', TakeHeldItemAction::MAX_NAME_BYTES + 1)]],
            'number name' => [['rid' => 'FF000ABC', 'name' => 5]],
        ];
    }

    #[DataProvider('refusedRows')]
    public function testRefusesAnythingButAnExactRow(mixed $row): void
    {
        $this->assertNull(TakeHeldItemAction::heldItem(['held_item' => $row]));
    }

    public function testRowTakesNoArgument(): void
    {
        $rows = TakeHeldItemAction::actions();

        $this->assertCount(1, $rows);
        $this->assertSame('take_held_item', $rows[0]['name']);
        $this->assertSame([], $rows[0]['arguments']);
    }

    public function testHintNamesTheItemAndTheAction(): void
    {
        $held = ['rid' => 'FF000ABC', 'name' => 'Iron Sword'];

        $this->assertStringContainsString('Iron Sword', TakeHeldItemAction::hint($held));
        $this->assertStringContainsString('take_held_item', TakeHeldItemAction::hint($held));
    }
}
