<?php

/**
 * Tests ActionResolver::resolve() in agreed mode: the reply named no action, so every offered action is asked about,
 * with each kind's agreed-order floor, on a player line and on a follow-up turn. No database and no provider.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Drivers\Llm\LLMRequest;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\CombatAction;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\ConsumeAction;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\CharacterManager\InventoryObservation;
use Chim\Managers\DecisionManager\TypedChoice;
use Closure;
use PHPUnit\Framework\TestCase;

final class AgreedActionResolverTest extends TestCase
{
    private const NPC = '0001A6A3';

    /** On a follow-up turn "Good meat." eats the meat it was just given: consume is asked with the NPC's own line. */
    public function testFollowUpLineEatsTheItemItJustGot(): void
    {
        $asked = [];
        $resolved = $this->resolver(static fn (string $text): float => str_contains($text, 'Leg of Goat') ? 0.85 : 0.0, $asked)
            ->resolve($this->offered(), 'Good meat. My strength is back.', $this->input('...'), ['message' => 'Good meat. My strength is back.'],
                self::NPC, consumeInventory: $this->inventory(), agreed: 'You have just done this: Take held item: Leg of Goat Roast.');
        $this->assertSame(ConsumeAction::ACTION, $resolved['action'] ?? null);
        $this->assertSame('0x0006C9FE', $resolved['action_item'] ?? null);
        $this->assertStringContainsString('just_done', $asked[0]);
        $this->assertStringContainsString('npc_line', $asked[0]);
        $this->assertStringNotContainsString('player_line', $asked[0]);
        $this->assertStringContainsString('immediate past', $asked[1]);
    }

    /** On a player line every offered action is an option, not only the companion orders, toast and consumables. */
    public function testPlayerLineAsksAboutEveryOfferedAction(): void
    {
        $asked = [];
        $criteria = [];
        $resolver = new ActionResolver(new TypedChoice(
            enabled: true,
            confidenceFloor: 0.5,
            decide: static function (string $state, string $instructions, array $options) use (&$asked, &$criteria): array {
                $asked = [$state, $instructions];
                $criteria = $options;

                return array_map(static fn (string $text): float => str_contains($text, 'Leg of Goat') ? 0.8 : 0.0, $options);
            }
        ));
        $resolved = $resolver->resolve($this->offered(), 'Mmm, thank you.', $this->input('Eat this, you need your strength.'),
            ['message' => 'Mmm, thank you.'], self::NPC, consumeInventory: $this->inventory(), agreed: '');
        $this->assertSame(ConsumeAction::ACTION, $resolved['action'] ?? null);
        $this->assertStringContainsString('player_line', $asked[0]);
        $this->assertStringNotContainsString('spoken_intent', $asked[0]);
        $this->assertStringContainsString('named no action', $asked[1]);
        $this->assertGreaterThanOrEqual(3, count($criteria));
    }

    /** Each kind keeps its agreed-order floor: follow needs 0.9, a carried item 0.75. */
    public function testAgreedFloorsStay(): void
    {
        $asked = [];
        $follow = $this->resolver(static fn (string $text): float => str_contains(strtolower($text), 'follow') ? 0.4 : 0.0, $asked)
            ->resolve($this->offered(), "Let's go.", $this->input('Come on.'), ['message' => "Let's go."], self::NPC,
                consumeInventory: $this->inventory(), agreed: '');
        $this->assertSame('', $follow['action'] ?? '');
        $eat = $this->resolver(static fn (string $text): float => str_contains($text, 'Leg of Goat') ? 0.7 : 0.0, $asked)
            ->resolve($this->offered(), 'Good meat.', $this->input('...'), ['message' => 'Good meat.'], self::NPC,
                consumeInventory: $this->inventory(), agreed: 'Took it.');
        $this->assertSame('', $eat['action'] ?? '');
    }

    /**
     * Without a decision model, or with llm.action_fallback_always, the chat connector gets the same offered actions with
     * the agreed prompt, and must copy the words that say the action from the NPC's line on a follow-up turn.
     */
    public function testChatConnectorGetsTheSameActionsOnAFollowUp(): void
    {
        $sent = null;
        $resolver = new ActionResolver(chatComplete: static function (LLMRequest $request) use (&$sent): array {
            $sent = $request;

            return ['request' => 'Good meat', 'action' => ConsumeAction::ACTION, 'item' => '0x0006C9FE', 'target' => '', 'amount' => 0];
        });
        $resolved = $resolver->resolve($this->offered(), 'Good meat.', $this->input('...'), ['message' => 'Good meat.'],
            self::NPC, consumeInventory: $this->inventory(), agreed: 'You have just done this: Take held item: Leg of Goat Roast.');
        $this->assertSame(ConsumeAction::ACTION, $resolved['action'] ?? null);
        $this->assertSame('0x0006C9FE', $resolved['action_item'] ?? null);
        $this->assertInstanceOf(LLMRequest::class, $sent);
        $this->assertStringContainsString('immediate past', $sent->messages[0]['content']);
        $this->assertStringContainsString('- follow_player', $sent->messages[0]['content']);
        $data = json_decode($sent->messages[1]['content'], true);
        $this->assertSame('Good meat.', $data['npc_line'] ?? null);
        $this->assertArrayNotHasKey('player_line', $data);
        $this->assertArrayNotHasKey('intent', $data);
        $this->assertSame('decision.dialogue.agreed_order', $sent->meta['purpose'] ?? null);
    }

    /** Log 16619: a right chat answer with "amount": 1, or the item by its exact name, still drinks the one item. */
    public function testChatConsumeIgnoresAmountAndTakesTheExactName(): void
    {
        foreach (['0x0002C35A', 'nord mead'] as $item) {
            $resolver = new ActionResolver(chatComplete: static fn (): array => ['request' => 'wet my throat',
                'action' => ConsumeAction::ACTION, 'item' => $item, 'target' => '', 'amount' => 1]);
            $resolved = $resolver->resolve($this->offered(), 'Might as well wet my throat.', $this->input('...'),
                ['message' => 'Might as well wet my throat.'], self::NPC, consumeInventory: $this->inventory(),
                agreed: 'You have just done this: Take held item: Nord Mead.');
            $this->assertSame(['action' => ConsumeAction::ACTION, 'action_item' => '0x0002C35A'], $resolved, $item);
        }
    }

    /** Log 16677: an attack answer with an arrow as item and "amount": 1 still attacks the named offered target. */
    public function testAttackIgnoresItemAndAmount(): void
    {
        $row = ['name' => CombatAction::ATTACK, CombatAction::OFFER_KEY => [['rid' => '000A2C94', 'name' => 'Lydia']]];
        $this->assertSame(
            ['action' => CombatAction::ATTACK, CombatAction::TARGET_FIELD => '000A2C94'],
            ActionResolver::fieldsFor(['action' => CombatAction::ATTACK, 'target' => 'Lydia', 'item' => '0x00034182', 'amount' => 1],
                [CombatAction::ATTACK => $row], [], [])
        );
    }

    /** A chat answer whose request words are not in the line is none: the model picked it from nothing it read. */
    public function testChatAnswerWithoutCopiedWordsIsNone(): void
    {
        foreach (['', 'eat the mead now'] as $copied) {
            $resolver = new ActionResolver(chatComplete: static fn (): array => ['request' => $copied,
                'action' => ConsumeAction::ACTION, 'item' => '0x0002C35A', 'target' => '', 'amount' => 0]);
            $resolved = $resolver->resolve($this->offered(), 'Mmm, thank you.', $this->input('Here, a gift.'),
                ['message' => 'Mmm, thank you.'], self::NPC, consumeInventory: $this->inventory(), agreed: '');
            $this->assertSame('', $resolved['action'] ?? '', $copied);
        }
        $resolver = new ActionResolver(chatComplete: static fn (): array => ['request' => 'Drink this mead',
            'action' => ConsumeAction::ACTION, 'item' => '0x0002C35A', 'target' => '', 'amount' => 0]);
        $resolved = $resolver->resolve($this->offered(), 'Gladly.', $this->input('Drink this mead, friend.'),
            ['message' => 'Gladly.'], self::NPC, consumeInventory: $this->inventory(), agreed: '');
        $this->assertSame(ConsumeAction::ACTION, $resolved['action'] ?? null);
        // Log 16492: phi-4 joined words of both lines into "pick up a piece". Every word is in them, so it is kept.
        $resolver = new ActionResolver(chatComplete: static fn (): array => ['request' => 'Drink a piece',
            'action' => ConsumeAction::ACTION, 'item' => '0x0002C35A', 'target' => '', 'amount' => 0]);
        $resolved = $resolver->resolve($this->offered(), "Fine. I'll take a piece.", $this->input('Drink some mead, you too.'),
            ['message' => "Fine. I'll take a piece."], self::NPC, consumeInventory: $this->inventory(), agreed: '');
        $this->assertSame(ConsumeAction::ACTION, $resolved['action'] ?? null);
        // Log 16497: phi-4 wrapped the quote in an explanation. It still quotes two words in a row, so it is kept.
        $resolver = new ActionResolver(chatComplete: static fn (): array => ['request' => "Borgakh will 'take a piece' of it, which is an agreement.",
            'action' => ConsumeAction::ACTION, 'item' => '0x0002C35A', 'target' => '', 'amount' => 0]);
        $resolved = $resolver->resolve($this->offered(), "Fine. I'll take a piece.", $this->input('Drink some mead, you too.'),
            ['message' => "Fine. I'll take a piece."], self::NPC, consumeInventory: $this->inventory(), agreed: '');
        $this->assertSame(ConsumeAction::ACTION, $resolved['action'] ?? null);
    }

    /**
     * A resolver whose decision puts $weigh's weight on each option and the rest on none.
     *
     * @param Closure(string): float $weigh
     * @param list<string> $asked Set to [state, instructions] of the last question.
     */
    private function resolver(Closure $weigh, array &$asked): ActionResolver
    {
        return new ActionResolver(new TypedChoice(
            enabled: true,
            confidenceFloor: 0.5,
            decide: static function (string $state, string $instructions, array $criteria) use ($weigh, &$asked): array {
                $asked = [$state, $instructions];
                $weights = array_map($weigh, $criteria);
                $rest = max(0.0, 1.0 - array_sum($weights));
                foreach ($weights as $key => $weight) {
                    if ($key === 'none') {
                        $weights[$key] = $rest;
                    }
                }

                return $weights;
            }
        ));
    }

    /** @return list<array<string, mixed>> */
    private function offered(): array
    {
        return DialogueActions::resolvable([...CompanionOrders::actions(true), ...ConsumeAction::actions()]);
    }

    /** @return array<string, mixed> */
    private function inventory(): array
    {
        return InventoryObservation::canonical([
            'owner_rid' => self::NPC,
            'items' => [
                ['name' => 'Leg of Goat Roast', 'count' => 1, 'equipped' => false, 'base_rid' => '0006C9FE', 'base_plugin' => 'Skyrim.esm', 'consume_kind' => 'food'],
                ['name' => 'Nord Mead', 'count' => 1, 'equipped' => false, 'base_rid' => '0002C35A', 'base_plugin' => 'Skyrim.esm', 'consume_kind' => 'drink'],
            ],
            'gold' => 0,
            'truncated' => false,
        ], 'listener_inventory');
    }

    /** @return array<string, mixed> */
    private function input(string $text): array
    {
        return [
            'type' => 'dialogue.request',
            'dialogue' => ['speaker_rid' => '00000014', 'speaker_name' => 'Varek', 'text' => $text],
            'routing' => ['listener_rid' => self::NPC, 'listener_name' => 'Borgakh'],
            'actors' => ['present' => [['rid' => self::NPC, 'name' => 'Borgakh']]],
        ];
    }
}
