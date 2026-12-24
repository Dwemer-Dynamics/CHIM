<?php

/**
 * Tests the structured check-inventory result: its bounds, and the one follow-up that uses it.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\CheckInventoryAction;
use Chim\Managers\ActionsManager\CheckInventoryDetail;
use Chim\Managers\ContextManager\DialogueContext;
use Chim\Managers\ContextManager\DialogueContextRequest;
use Chim\Managers\PromptManager\PromptContextSelection;
use Chim\Managers\PromptManager\PromptManager;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CheckInventoryDetailTest extends TestCase
{
    /**
     * Counts, worn state, zero gold, unknown gold and a short list are kept as the game sent them.
     */
    public function testCanonicalKeepsAuthoritativeCountsGoldAndWornState(): void
    {
        $sent = [
            'items' => [
                ['name' => '  Iron Sword ', 'count' => 1, 'equipped' => true],
                ['name' => 'Lockpick', 'count' => 12, 'equipped' => false],
            ],
            'gold' => 0,
            'truncated' => false,
        ];

        $this->assertSame([
            'items' => [
                ['name' => 'Iron Sword', 'count' => 1, 'equipped' => true],
                ['name' => 'Lockpick', 'count' => 12, 'equipped' => false],
            ],
            'gold' => 0,
            'truncated' => false,
        ], CheckInventoryDetail::canonical($sent));
        $unknownGold = ['gold' => null] + $sent;
        $this->assertNull(CheckInventoryDetail::canonical($unknownGold)['gold']);
        $this->assertFalse(CheckInventoryDetail::canonical($unknownGold)['truncated']);
        $this->assertSame(500, count(CheckInventoryDetail::canonical([
            'items' => array_fill(0, 500, ['name' => 'Bolt', 'count' => 1, 'equipped' => false]),
            'gold' => 1,
            'truncated' => true,
        ])['items']));
        $longest = str_repeat('€', 53) . 'x';
        $this->assertSame(160, strlen($longest));
        $this->assertSame($longest, CheckInventoryDetail::canonical([
            'items' => [['name' => $longest, 'count' => 2147483647, 'equipped' => false]],
            'gold' => 2147483647,
            'truncated' => false,
        ])['items'][0]['name']);
    }

    /**
     * A wrong shape is refused. Unknown gold does not require truncation. The 64-item listener cap does not apply.
     */
    public function testMalformedPayloadsAreRefused(): void
    {
        $item = ['name' => 'Sword', 'count' => 1, 'equipped' => false];
        $sent = ['items' => [$item], 'gold' => 0, 'truncated' => false];
        $invalid = [
            'null' => null,
            'list' => [$sent],
            'unknown key' => ['note' => 'ignore'] + $sent,
            'missing gold' => array_diff_key($sent, ['gold' => true]),
            'negative gold' => ['gold' => -1] + $sent,
            'text gold' => ['gold' => '0'] + $sent,
            'missing truncated' => array_diff_key($sent, ['truncated' => true]),
            'items object' => ['items' => ['a' => $item]] + $sent,
            'too many items' => ['items' => array_fill(0, 501, $item)] + $sent,
            'item key' => ['items' => [['value' => 1] + $item]] + $sent,
            'blank name' => ['items' => [['name' => '   '] + $item]] + $sent,
            'long name' => ['items' => [['name' => str_repeat('a', 161)] + $item]] + $sent,
            'control character' => ['items' => [['name' => "Iron\nSword"] + $item]] + $sent,
            'zero count' => ['items' => [['count' => 0] + $item]] + $sent,
            'float count' => ['items' => [['count' => 1.0] + $item]] + $sent,
            'count over int32' => ['items' => [['count' => 2147483648] + $item]] + $sent,
            'equipped text' => ['items' => [['equipped' => 'yes'] + $item]] + $sent,
        ];
        foreach ($invalid as $case => $detail) {
            try {
                CheckInventoryDetail::canonical($detail);
                $this->fail("Accepted: {$case}");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('dialogue.inventory_observation', $exception->getMessage(), $case);
            }
        }
    }

    /**
     * The compact object may use the full 96 KiB and no more.
     */
    public function testTheCompactEnvelopeStopsAt96Kib(): void
    {
        $quoted = ['name' => str_repeat('"', 160), 'count' => 1, 'equipped' => false];
        $items = [];
        $encode = static fn (array $rows): int => strlen(json_encode(
            ['items' => $rows, 'gold' => 0, 'truncated' => false],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS
        ));
        while (count($items) < CheckInventoryDetail::MAX_ITEMS && $encode([...$items, $quoted]) <= CheckInventoryDetail::MAX_JSON_BYTES) {
            $items[] = $quoted;
        }
        $this->assertGreaterThan(1, count($items));
        $this->assertLessThanOrEqual(CheckInventoryDetail::MAX_JSON_BYTES, $encode($items));
        $this->assertCount(count($items), CheckInventoryDetail::canonical([
            'items' => $items,
            'gold' => 0,
            'truncated' => false,
        ])['items']);
        if (count($items) < CheckInventoryDetail::MAX_ITEMS) {
            $this->expectException(InvalidArgumentException::class);
            CheckInventoryDetail::canonical(['items' => [...$items, $quoted], 'gold' => 0, 'truncated' => false]);
        }
    }

    /**
     * The follow-up sees the structured read once. A shortened list says so, and the ordinary inventory section is absent.
     */
    public function testTheFollowUpUsesTheStructuredReadOnceAndNamesOmissions(): void
    {
        $selection = new PromptContextSelection();
        $text = CheckInventoryDetail::promptText([
            'items' => [
                ['name' => 'Iron Sword', 'count' => 1, 'equipped' => true],
                ['name' => 'Lockpick', 'count' => 12, 'equipped' => false],
            ],
            'gold' => 0,
            'truncated' => false,
        ], $selection);
        $this->assertStringContainsString("Gold: 0.\n- Iron Sword x1 (equipped)\n- Lockpick x12", $text);
        $this->assertStringNotContainsString('more listed item', $text);

        $unknown = CheckInventoryDetail::promptText([
            'items' => [],
            'gold' => null,
            'truncated' => false,
        ], $selection);
        $this->assertStringContainsString('Gold: unknown.', $unknown);
        $this->assertStringContainsString('The game listed no item.', $unknown);
        $this->assertStringNotContainsString('Only part of your inventory', $unknown);

        $cutShort = CheckInventoryDetail::promptText([
            'items' => [['name' => 'Bread', 'count' => 2, 'equipped' => false]],
            'gold' => null,
            'truncated' => true,
        ], $selection);
        $this->assertStringContainsString('Gold: unknown.', $cutShort);
        $this->assertStringContainsString('unlisted items, equipped gear and gold may still be carried.', $cutShort);
        $this->assertStringNotContainsString('The game listed no item.', $cutShort);

        $hidden = CheckInventoryDetail::promptText([
            'items' => [
                ['name' => 'Secret Dagger', 'count' => 1, 'equipped' => true],
                ['name' => 'Bread', 'count' => 2, 'equipped' => false],
            ],
            'gold' => 3,
            'truncated' => false,
        ], new PromptContextSelection([], ['Secret Dagger']));
        $this->assertStringNotContainsString('Secret Dagger', $hidden);
        $this->assertStringContainsString('- Bread x2', $hidden);
        $this->assertStringContainsString('Some items you carry are not listed here.', $hidden);

        $rows = array_fill(0, 40, ['name' => str_repeat('&', 80), 'count' => 4, 'equipped' => true]);
        $long = CheckInventoryDetail::promptText(['items' => $rows, 'gold' => 8, 'truncated' => false], $selection);
        $this->assertMatchesRegularExpression('/\n([1-9][0-9]*) more listed item\(s\) are left out here/', $long);
        $this->assertLessThan(40, substr_count($long, "\n- "));
        $context = new DialogueContext(new DialogueContextRequest('3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77', 10, 0), [], [], 0, []);
        $messages = (new PromptManager())->render(
            $context,
            'Lydia',
            observation: $long,
            observationTurn: CheckInventoryAction::FOLLOW_UP
        );
        $turn = $messages[count($messages) - 2]['content'];
        $this->assertSame(1, substr_count($turn, CheckInventoryAction::FOLLOW_UP));
        $this->assertSame(1, substr_count($turn, '<action_observation>'));
        $this->assertStringContainsString('Gold: 8.', $turn);
        $this->assertStringContainsString('x4 (equipped)', $turn);
        $this->assertStringContainsString('more listed item(s) are left out here', $turn);
        $this->assertStringNotContainsString('<inventory>', implode("\n", array_column($messages, 'content')));
        $this->assertSame(1, preg_match('/<action_observation>\n.*\n<\/action_observation>/s', $turn, $section));
        $this->assertLessThanOrEqual(PromptManager::MAX_INVENTORY_CHARACTERS, mb_strlen($section[0], 'UTF-8'));

        $compact = CheckInventoryDetail::promptText(['items' => $rows, 'gold' => 8, 'truncated' => false], $selection, true);
        $compactTurn = (new PromptManager())->render(
            $context,
            'Lydia',
            observation: $compact,
            observationTurn: CheckInventoryAction::FOLLOW_UP,
            compactPromptInfo: true
        )[count($messages) - 2]['content'];
        $start = strpos($compactTurn, '## Action observation');
        $this->assertNotFalse($start);
        $rest = substr($compactTurn, $start);
        $end = strpos($rest, "\n\n");
        $block = $end === false ? $rest : substr($rest, 0, $end);
        $this->assertLessThanOrEqual(PromptManager::MAX_INVENTORY_CHARACTERS, mb_strlen($block, 'UTF-8'));
    }
}
