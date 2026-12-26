<?php

/**
 * Tests the follow-up turn switch: which built-ins declare it, which receipts grant it and the turn's direction.
 *
 * No database: the stored metadata rows are set on ActionMetadata's per-process read, and the turn start is only
 * checked to fail safely without a game.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionFollowUp;
use Chim\Managers\ActionsManager\ActionMetadata;
use Chim\Managers\ActionsManager\AddBountyAction;
use Chim\Managers\ActionsManager\ConsumeAction;
use Chim\Managers\ActionsManager\InspectSurroundingsAction;
use Chim\Managers\ActionsManager\NarratorActions;
use Chim\Managers\ActionsManager\TakeHeldItemAction;
use Chim\Managers\PluginManager\GameBridge;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class ActionFollowUpTest extends TestCase
{
    private const OWNER = '00ABCDEF';

    /** Clears the stored rows after each test, so other tests read the defaults again. */
    protected function tearDown(): void
    {
        $this->storeRows(null);
    }

    /** Receipt built-ins declare the fields; own follow-ups, narrator and non-receipt actions do not. */
    public function testOnlyReceiptBuiltinsWithoutAFollowUpOfTheirOwnDeclareTheFields(): void
    {
        $this->assertTrue(ActionFollowUp::supports(TakeHeldItemAction::ACTION));
        $this->assertTrue(ActionFollowUp::supports(ConsumeAction::ACTION));
        $this->assertFalse(ActionFollowUp::supports(InspectSurroundingsAction::ACTION));
        $this->assertFalse(ActionFollowUp::supports(AddBountyAction::ACTION));
        $this->assertFalse(ActionFollowUp::supports(NarratorActions::SPAWN_ITEM));
        $this->assertFalse(ActionFollowUp::supports('offer_sale'));

        $fields = ActionMetadata::definition(ActionMetadata::OWNER, TakeHeldItemAction::ACTION)['fields'];
        $this->assertSame(['type' => 'boolean', 'default' => false], $fields[ActionFollowUp::FIELD]);
        $this->assertSame('', $fields[ActionFollowUp::INSTRUCTION_FIELD]['default']);
        $this->assertArrayNotHasKey(
            ActionFollowUp::FIELD,
            ActionMetadata::definition(ActionMetadata::OWNER, InspectSurroundingsAction::ACTION)['fields']
        );
    }

    /** The switch is off by default, so no receipt grants a turn until the user turns it on. */
    public function testOffByDefault(): void
    {
        $this->storeRows([]);
        $this->assertFalse(ActionFollowUp::grants($this->receipt(), $this->directLine()));
    }

    /** With the switch on, an applied receipt of the NPC's answer to the player's own line grants the turn. */
    public function testAppliedReceiptOfADirectLineGrantsTheTurn(): void
    {
        $this->switchOn(TakeHeldItemAction::ACTION);
        $this->assertTrue(ActionFollowUp::grants($this->receipt(), $this->directLine()));
        $this->assertFalse(ActionFollowUp::grants(['outcome' => 'refused'] + $this->receipt(), $this->directLine()));
        $this->assertFalse(ActionFollowUp::grants(['character_id' => null] + $this->receipt(), $this->directLine()));
        $this->assertFalse(ActionFollowUp::grants(['owner_rid' => '00000BAD'] + $this->receipt(), $this->directLine()));
        $this->assertFalse(ActionFollowUp::grants($this->receipt(), null));
        // Another action keeps its own switch, which is still off.
        $this->assertFalse(ActionFollowUp::grants(['action' => ConsumeAction::ACTION] + $this->receipt(), $this->directLine()));
    }

    /** An action the NPC chose on a follow-up turn, or on an action result, never starts another one. */
    public function testFollowUpTurnsDoNotChain(): void
    {
        $this->switchOn(TakeHeldItemAction::ACTION);
        $turn = $this->directLine();
        $turn['plugin_turn'] = ['turn_id' => '6f1c2d3e-0000-4000-8000-000000000001', 'plugin_id' => GameBridge::CORE_PLUGIN_ID];
        $this->assertFalse(ActionFollowUp::grants($this->receipt(), $turn));
        $result = $this->directLine();
        $result['dialogue']['input_mode'] = 'action_result';
        $this->assertFalse(ActionFollowUp::grants($this->receipt(), $result));
        // A full turn of a real plugin is still a player-shaped line, so its actions may grant one.
        $turn['plugin_turn']['plugin_id'] = 'my-plugin';
        $this->assertTrue(ActionFollowUp::grants($this->receipt(), $turn));
    }

    /** A disabled action grants nothing, even with its follow-up switch on. */
    public function testDisabledActionGrantsNothing(): void
    {
        $this->storeRows([ActionMetadata::OWNER . "\0" . TakeHeldItemAction::ACTION => [
            'revision' => 1, 'overrides' => [ActionFollowUp::FIELD => true, 'enabled' => false],
        ]]);
        $this->assertFalse(ActionFollowUp::grants($this->receipt(), $this->directLine()));
    }

    /** The standard direction names the action and its result; an edited one fills its tokens. */
    public function testInstructionUsesTheStandardWordingOrTheEditedOne(): void
    {
        $this->storeRows([]);
        $standard = ActionFollowUp::instruction(TakeHeldItemAction::ACTION, 'item_transferred', 'Lydia', 'Dovahkiin');
        $this->assertStringContainsString('(item transferred)', $standard);
        $this->assertStringContainsString('without waiting for Dovahkiin', $standard);

        $this->storeRows([ActionMetadata::OWNER . "\0" . TakeHeldItemAction::ACTION => [
            'revision' => 1, 'overrides' => [ActionFollowUp::INSTRUCTION_FIELD => '{{npc}} got it from {{player}}: {{result}}. Eat it if it is food.'],
        ]]);
        $this->assertSame(
            'Lydia got it from the player: item transferred. Eat it if it is food.',
            ActionFollowUp::instruction(TakeHeldItemAction::ACTION, 'item_transferred', 'Lydia', '')
        );
    }

    /** Without a game the turn cannot start; the receipt is not affected. */
    public function testStartWithoutAGameReturnsNull(): void
    {
        $this->storeRows([]);
        $failing = static function (): string {
            throw new \RuntimeException('No game.');
        };
        $this->assertNull(ActionFollowUp::start($this->receipt(), $this->directLine(), $failing));
    }

    /** The turn is a full core turn without Rechat, for the NPC that acted. */
    public function testStartAsksForAFullCoreTurn(): void
    {
        $this->storeRows([]);
        $call = [];
        $recording = static function (string $pluginId, int $speaker, string $instruction, ?string $asPlayer, int $maxWords,
            string $source, bool $full, bool $rechat) use (&$call): string {
            $call = [$pluginId, $speaker, $asPlayer, $source, $full, $rechat];

            return 'turn-1';
        };
        $this->assertSame('turn-1', ActionFollowUp::start($this->receipt(), $this->directLine(), $recording));
        $this->assertSame([GameBridge::CORE_PLUGIN_ID, 42, null, ActionFollowUp::SOURCE, true, false], $call);
    }

    /**
     * @return array{action: string, outcome: string, reason: ?string, owner_rid: string, character_id: ?int, action_message_id: int}
     */
    private function receipt(): array
    {
        return [
            'action' => TakeHeldItemAction::ACTION, 'outcome' => 'applied', 'reason' => 'item_transferred',
            'owner_rid' => self::OWNER, 'character_id' => 42, 'action_message_id' => 7,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function directLine(): array
    {
        return [
            'type' => 'dialogue.request',
            'playthrough_id' => 'p1',
            'session_id' => 's1',
            'chain_id' => 'c1',
            'gamets' => 10,
            'gametm' => 20,
            'dialogue' => ['speaker_rid' => '00000014', 'speaker_name' => 'Dovahkiin', 'text' => 'Take this apple.', 'input_mode' => 'standard'],
            'routing' => ['target_mode' => 'direct', 'listener_rid' => self::OWNER, 'listener_name' => 'Lydia', 'source' => 'chim_nearest_npc'],
            'location' => ['cell_rid' => '00012345'],
            'actors' => ['present' => [['rid' => self::OWNER]]],
        ];
    }

    private function switchOn(string $id): void
    {
        $this->storeRows([ActionMetadata::OWNER . "\0" . $id => ['revision' => 1, 'overrides' => [ActionFollowUp::FIELD => true]]]);
    }

    /**
     * Sets ActionMetadata's per-process read of the stored rows; null makes the next read query again.
     *
     * @param array<string, array<string, mixed>>|null $rows
     */
    private function storeRows(?array $rows): void
    {
        (new ReflectionProperty(ActionMetadata::class, 'rows'))->setValue(null, $rows);
    }
}
