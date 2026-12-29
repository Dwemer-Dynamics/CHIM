<?php

/**
 * Tests decision action resolution: none, a stale turn, an explicit amount, and the optional chat fallback.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractConfigSetting;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Managers\ActionsManager\AcceptGiftAction;
use Chim\Managers\ActionsManager\ActionChoices;
use Chim\Managers\ActionsManager\ActionGroups;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\ActionsManager;
use Chim\Managers\ActionsManager\AddBountyAction;
use Chim\Managers\ActionsManager\ArrestPlayerAction;
use Chim\Managers\ActionsManager\CheckInventoryAction;
use Chim\Managers\ActionsManager\ComeCloserAction;
use Chim\Managers\ActionsManager\ConsumeAction;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\ConfirmedTrading;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\EquipGearAction;
use Chim\Managers\ActionsManager\RemoveGearAction;
use Chim\Managers\ActionsManager\FollowActorAction;
use Chim\Managers\ActionsManager\ForgiveCrimeAction;
use Chim\Managers\ActionsManager\GiveGoldToAction;
use Chim\Managers\ActionsManager\GiveItemToAction;
use Chim\Managers\ActionsManager\InspectAction;
use Chim\Managers\ActionsManager\InspectSurroundingsAction;
use Chim\Managers\ActionsManager\MoveToAction;
use Chim\Managers\ActionsManager\OpenInventoryAction;
use Chim\Managers\ActionsManager\PayBountyAction;
use Chim\Managers\ActionsManager\ReturnBackHomeAction;
use Chim\Managers\ActionsManager\SheatheWeaponAction;
use Chim\Managers\ActionsManager\TakeGoldFromPlayerAction;
use Chim\Managers\ActionsManager\ToastAction;
use Chim\Managers\CharacterManager\InventoryObservation;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\DecisionManager\TypedChoice;
use Closure;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DecisionActionResolverTest extends TestCase
{
    private const NPC = '0001A694';

    protected function setUp(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration),
            $configuration
        );
        (new SchemaTool($entityManager))->createSchema([$entityManager->getClassMetadata(AbstractConfigSetting::class)]);
        Database::bootWith($entityManager);
    }

    /**
     * None, a failed call and a missing connector publish no action.
     */
    public function testNoneFailedAndMissingPublishNoAction(): void
    {
        $asked = false;
        $none = $this->resolver($this->weights(static fn (string $key, string $text): bool => $key === 'none'), $asked);
        $this->assertSame(
            ['action' => ''],
            $none->resolve($this->actions(), 'Follow me', $this->input('Follow me.'), ['message' => 'I will follow.'], self::NPC)
        );
        $this->assertTrue($asked);

        $failed = new ActionResolver(new TypedChoice(
            enabled: true,
            confidenceFloor: 0.5,
            decide: static function (): array {
                throw new RuntimeException('down');
            }
        ));
        $this->assertSame(
            ['action' => ''],
            $failed->resolve($this->actions(), 'Follow me', $this->input('Follow me.'), [], self::NPC)
        );

        $this->assertNull((new ConfigManager())->get(ConfigManager::LLM_DECISIONS));
        $this->assertSame(
            ['action' => ''],
            ActionResolver::forDecisions()->resolve($this->actions(), 'Follow me', $this->input('Follow me.'), [], self::NPC)
        );
        $this->assertSame(
            ['action' => ''],
            ActionResolver::forDecisionModel()->resolve($this->actions(), 'Follow me', $this->input('Follow me.'), [], self::NPC)
        );
    }

    /**
     * A reply that agrees in words only gives the offered order it agrees to; an unsure answer or an order not offered gives none.
     */
    public function testAgreedOrderNeedsAnOfferedOrderAndAClearAnswer(): void
    {
        $asked = false;
        $live = static fn (): bool => false;
        $choosing = fn (string $word, float $weight): ActionResolver => $this->resolver(static function (array $criteria) use ($word, $weight): array {
            return array_map(static fn (string $text): float => str_contains($text, $word) ? $weight : (1.0 - $weight) / (count($criteria) - 1), $criteria);
        }, $asked);
        $seated = DialogueActions::resolvable(CompanionOrders::actions(true));

        $this->assertSame('take_seat', $choosing('Sit down on', 1.0)->agreedOrder($seated, 'Take a seat.', "I'll sit.", $live));
        // Waiting by mistake leaves a follower behind, so it needs a surer answer than sitting.
        $this->assertSame('take_seat', $choosing('Sit down on', 0.8)->agreedOrder($seated, 'Take a seat.', "I'll sit.", $live));
        $this->assertSame('', $choosing('Stay where', 0.8)->agreedOrder($seated, 'Relax.', 'I shall try.', $live));
        $this->assertSame('', $choosing('Sit down on', 1.0)->agreedOrder($seated, 'Take a seat.', "I'll sit.", static fn (): bool => true));

        $asked = false;
        $this->assertSame('', $choosing('Sit down on', 1.0)->agreedOrder(DialogueActions::resolvable(ConfirmedTrading::actions()), 'Take a seat.', "I'll sit.", $live));
        $this->assertFalse($asked, 'Nothing is asked when the line offers no order.');
    }

    /**
     * "Here's to the Dragon!" gives toast, and "I'll have the mead" one carried consumable, each above its floor;
     * a consumable is asked only while consume is offered.
     */
    public function testAgreedOrderAlsoCoversToastAndOneCarriedConsumable(): void
    {
        $asked = false;
        $live = static fn (): bool => false;
        $choosing = fn (string $word, float $weight): ActionResolver => $this->resolver(static function (array $criteria) use ($word, $weight): array {
            return array_map(static fn (string $text): float => str_contains($text, $word) ? $weight : (1.0 - $weight) / (count($criteria) - 1), $criteria);
        }, $asked);
        $offered = DialogueActions::resolvable([...CompanionOrders::actions(true), ...ToastAction::actions(), ...ConsumeAction::actions()]);
        $forms = [
            ['base_rid' => '0003133C', 'base_plugin' => 'Skyrim.esm', 'consume_kind' => 'drink', 'name' => 'Wine'],
            ['base_rid' => '0002C35A', 'base_plugin' => 'Skyrim.esm', 'consume_kind' => 'drink', 'name' => 'Nord Mead'],
        ];
        $carried = ConsumeAction::agreedOrders($forms);
        $this->assertSame(['consume_1' => 'Wine', 'consume_2' => 'Nord Mead'], $carried);

        $line = "Let's toast for the Naked Dragon!";
        $this->assertSame('toast', $choosing('Raise a glass', 0.75)->agreedOrder($offered, $line, 'Aye, to the Naked Dragon!', $live, [], $carried));
        $this->assertSame('', $choosing('Raise a glass', 0.6)->agreedOrder($offered, $line, 'Aye, to the Naked Dragon!', $live, [], $carried));
        $this->assertSame('consume_2', $choosing('Nord Mead', 0.8)->agreedOrder($offered, 'Drink the mead.', 'Aye, gladly.', $live, [], $carried));
        // The two drinks' weights add up: 0.6 for the mead and a share for the wine stay under the floor.
        $this->assertSame('', $choosing('Nord Mead', 0.6)->agreedOrder($offered, 'Drink the mead.', 'Aye, gladly.', $live, [], $carried, ConsumeAction::agreedDrinks($forms)));
        $this->assertSame(['action' => 'consume', 'action_item' => '0x0002C35A'], ConsumeAction::agreedReply('consume_2', $forms));
        $this->assertNull(ConsumeAction::agreedReply('take_seat', $forms));
        $this->assertSame('Nord Mead', ConsumeAction::itemName('0x0002C35A', $forms));

        // Without consume on the line, no carried item is asked about.
        $companion = DialogueActions::resolvable(CompanionOrders::actions(true));
        $this->assertSame('', $choosing('Nord Mead', 1.0)->agreedOrder($companion, 'Drink the mead.', 'Aye.', $live, [], $carried));
        // Two forms that share a name cannot be told apart, so neither is asked about.
        $this->assertSame([], ConsumeAction::agreedOrders([$forms[0], ['base_rid' => '00012345'] + $forms[0]]));
    }

    /**
     * "Let's drink" splits the weight between the carried drinks: their sum agrees, and the likeliest is drunk. Seated,
     * the game offers no toast, and an agreed toast drinks the drink the line names, else the first one carried.
     */
    public function testAgreedDrinksAddUpAndASeatedToastDrinks(): void
    {
        $live = static fn (): bool => false;
        $asked = false;
        $split = $this->resolver(static fn (array $criteria): array => array_map(static fn (string $text): float => match (true) {
            str_contains($text, 'own Wine') => 0.45,
            str_contains($text, 'own Nord Mead') => 0.35,
            default => 0.2 / (count($criteria) - 2),
        }, $criteria), $asked);
        $offered = DialogueActions::resolvable([...CompanionOrders::actions(true), ...ConsumeAction::actions()]);
        $forms = [
            ['base_rid' => '0003133C', 'base_plugin' => 'Skyrim.esm', 'consume_kind' => 'drink', 'name' => 'Wine'],
            ['base_rid' => '0002C35A', 'base_plugin' => 'Skyrim.esm', 'consume_kind' => 'drink', 'name' => 'Nord Mead'],
            ['base_rid' => '00064B2E', 'base_plugin' => 'Skyrim.esm', 'consume_kind' => 'food', 'name' => 'Apple'],
        ];
        $this->assertSame(['consume_1', 'consume_2'], ConsumeAction::agreedDrinks($forms));
        $this->assertSame('consume_1', $split->agreedOrder($offered, "Let's drink!", 'Aye, a drink it is.', $live, [], ConsumeAction::agreedOrders($forms), ConsumeAction::agreedDrinks($forms)));
        // Food is not added: the wine and an apple together reach the floor, the wine alone does not.
        $withFood = $this->resolver(static fn (array $criteria): array => array_map(static fn (string $text): float => match (true) {
            str_contains($text, 'own Wine') => 0.45,
            str_contains($text, 'own Apple') => 0.35,
            default => 0.2 / (count($criteria) - 2),
        }, $criteria), $asked);
        $this->assertSame('', $withFood->agreedOrder($offered, "Let's drink!", 'Aye.', $live, [], ConsumeAction::agreedOrders($forms), ConsumeAction::agreedDrinks($forms)));

        $seated = ConsumeAction::agreedOrders($forms, true);
        $this->assertSame('a toast', $seated[ConsumeAction::TOAST_ORDER]);
        $toasting = $this->resolver(static fn (array $criteria): array => array_map(
            static fn (string $text): float => str_contains($text, 'raises a glass') ? 0.8 : 0.2 / (count($criteria) - 1),
            $criteria
        ), $asked);
        $this->assertSame(ConsumeAction::TOAST_ORDER, $toasting->agreedOrder($offered, 'To the Naked Dragon!', 'Skal!', $live, [], $seated));
        $this->assertSame(['action' => 'consume', 'action_item' => '0x0002C35A'],
            ConsumeAction::agreedReply(ConsumeAction::TOAST_ORDER, $forms, 'A toast with the mead!'));
        $this->assertSame(['action' => 'consume', 'action_item' => '0x0003133C'], ConsumeAction::agreedReply(ConsumeAction::TOAST_ORDER, $forms));
        // The full question: the weight split between two drinks is still consume, and the likeliest is drunk.
        $inventory = InventoryObservation::canonical([
            'owner_rid' => self::NPC,
            'items' => array_map(static fn (array $form): array => ['name' => $form['name'], 'count' => 1, 'equipped' => false] + $form, $forms),
            'gold' => 0,
            'truncated' => false,
        ], 'listener_inventory');
        $splitItems = $this->resolver(static fn (array $criteria): array => array_map(static fn (string $text): float => match (true) {
            str_contains($text, 'action_item Wine') => 0.4,
            str_contains($text, 'action_item Nord Mead') => 0.3,
            default => 0.3 / (count($criteria) - 2),
        }, $criteria), $asked);
        $resolved = $splitItems->resolve($offered, 'consume', $this->input("Let's drink!"), ['message' => 'Aye.'], self::NPC, consumeInventory: $inventory);
        $this->assertSame(['consume', '0x0003133C'], [$resolved['action'] ?? null, $resolved['action_item'] ?? null]);
        // Food is never a toast.
        $this->assertNull(ConsumeAction::toastDrink([$forms[2]], 'Apple'));
        $this->assertArrayNotHasKey(ConsumeAction::TOAST_ORDER, ConsumeAction::agreedOrders([$forms[2]], true));
    }

    /**
     * A Cheat Mode direction that is exactly an offered action's name or grouped mode is that action, with no question.
     * Seated, "toast" drinks a carried drink. Any other direction asks the order question, which says it is an order.
     */
    public function testCheatModeDirectionNamingAnOfferedActionNeedsNoQuestion(): void
    {
        $instructions = '';
        $calls = 0;
        $resolver = new ActionResolver(new TypedChoice(
            enabled: true,
            confidenceFloor: 0.5,
            decide: static function (string $state, string $instruction, array $criteria) use (&$instructions, &$calls): array {
                $calls++;
                $instructions = $instruction;
                $weights = [];
                foreach ($criteria as $key => $text) {
                    $weights[$key] = str_contains($text, 'gift menu') ? 1.0 : 0.0;
                }

                return $weights;
            }
        ));
        $offered = DialogueActions::resolvable([
            ...CompanionOrders::actions(true), ...ToastAction::actions(), ...OpenInventoryAction::actions(), ...AcceptGiftAction::actions(),
        ]);
        foreach (['Trade' => 'open_inventory', 'toast!' => 'toast', 'accept_gift' => 'accept_gift', 'receive gift' => 'accept_gift'] as $direction => $action) {
            $resolved = $resolver->resolve($offered, $direction, $this->input($direction), ['message' => 'Hm.'], self::NPC, order: true);
            $this->assertSame($action, $resolved['action'] ?? null, $direction);
        }
        $this->assertSame(0, $calls);

        $resolved = $resolver->resolve($offered, 'let me hand you something', $this->input('let me hand you something'), ['message' => 'Go on then.'], self::NPC, order: true);
        $this->assertSame('accept_gift', $resolved['action'] ?? null);
        $this->assertSame(1, $calls);
        $this->assertStringContainsString('Cheat Mode direction', $instructions);

        $inventory = InventoryObservation::canonical([
            'owner_rid' => self::NPC,
            'items' => [
                ['name' => 'Apple', 'count' => 1, 'equipped' => false, 'base_rid' => '00064B2E', 'base_plugin' => 'skyrim.esm', 'consume_kind' => 'food'],
                ['name' => 'Wine', 'count' => 1, 'equipped' => false, 'base_rid' => '0003133C', 'base_plugin' => 'skyrim.esm', 'consume_kind' => 'drink'],
                ['name' => 'Alto Wine', 'count' => 2, 'equipped' => false, 'base_rid' => '0003133B', 'base_plugin' => 'skyrim.esm', 'consume_kind' => 'drink'],
            ],
            'gold' => 0,
            'truncated' => false,
        ], 'listener_inventory');
        $drinking = DialogueActions::resolvable([...CompanionOrders::actions(true), ...ConsumeAction::actions()]);
        $calls = 0;
        $toast = $resolver->resolve($drinking, 'toast', $this->input('toast'), ['message' => 'Skal!'], self::NPC,
            consumeInventory: $inventory, order: true, toastAsDrink: true);
        $this->assertSame('consume', $toast['action'] ?? null);
        $this->assertSame('0x0003133C', $toast['action_item'] ?? null);
        $named = $resolver->resolve($drinking, 'toast', $this->input('toast'), ['message' => 'To you, with this Alto Wine!'], self::NPC,
            consumeInventory: $inventory, order: true, toastAsDrink: true);
        $this->assertSame('0x0003133B', $named['action_item'] ?? null);
        $this->assertSame(0, $calls);
        // Not seated: no toast becomes a drink.
        $this->assertSame('', $resolver->resolve($drinking, 'toast', $this->input('toast'), ['message' => 'Skal!'], self::NPC,
            consumeInventory: $inventory, order: true)['action'] ?? '');
    }

    /**
     * With only the chat connector, its own prompt asks for the order, and a request the player did not say gives none.
     */
    public function testAgreedOrderOnTheChatConnectorNeedsThePlayersOwnWords(): void
    {
        $live = static fn (): bool => false;
        $seated = DialogueActions::resolvable(CompanionOrders::actions(true));
        $sent = null;
        $answering = static function (string $request, bool $accepted, string $order) use (&$sent): ActionResolver {
            return new ActionResolver(chatComplete: static function (LLMRequest $call) use ($request, $accepted, $order, &$sent): array {
                $sent = $call;

                return ['request' => $request, 'accepted' => $accepted, 'order' => $order];
            });
        };

        $this->assertSame('take_seat', $answering('Take a seat', true, 'take_seat')->agreedOrder($seated, 'Please, take a seat.', "I'll sit.", $live));
        $this->assertSame('decision.dialogue.agreed_order', $sent?->meta['purpose'] ?? null);
        $this->assertStringContainsString('take_seat: ', $sent->messages[0]['content']);
        $this->assertStringContainsString('Please, take a seat.', $sent->messages[1]['content']);

        $this->assertSame('', $answering("I'll sit", true, 'take_seat')->agreedOrder($seated, 'How are you?', "I'll sit.", $live));
        $this->assertSame('', $answering('', true, 'take_seat')->agreedOrder($seated, 'How are you?', "I'll sit.", $live));
        $this->assertSame('', $answering('take a seat', false, 'take_seat')->agreedOrder($seated, 'Take a seat.', 'No.', $live));
        // An entrance is asked about only while go_through is offered.
        $doors = ['go_through_1' => 'Outside, Elysium Estate (Door)'];
        $line = 'Get out there and tell Lydia.';
        $this->assertSame('', $answering('get out there', true, 'go_through_1')->agreedOrder($seated, $line, 'Aye.', $live, $doors));
        $offered = [...$seated, ['name' => 'go_through', 'description' => 'Go through.']];
        $this->assertSame('go_through_1', $answering('get out there', true, 'go_through_1')->agreedOrder($offered, $line, 'Aye.', $live, $doors));
        $this->assertStringContainsString('Outside, Elysium Estate (Door)', $sent->messages[0]['content']);
        $this->assertSame('', $answering('take a seat', true, 'none')->agreedOrder($seated, 'Take a seat.', 'Very well.', $live));
    }

    /**
     * A superseded turn does not ask, and does not keep an answer.
     */
    public function testStaleTurnPublishesNoAction(): void
    {
        $asked = false;
        $resolver = $this->resolver($this->weights(static fn (string $key, string $text): bool => str_contains($text, 'follow')), $asked);

        $this->assertSame(
            ['action' => ''],
            $resolver->resolve(
                $this->actions(),
                'Follow me',
                $this->input('Follow me.'),
                [],
                self::NPC,
                cancelWhen: static fn (): bool => true
            )
        );
        $this->assertFalse($asked);
    }

    /**
     * The price is the player's own number. The reply and the intent cannot supply a different one.
     */
    public function testThePlayersAmountWinsAndTheNpcReplyOnlyFillsAGap(): void
    {
        $seen = [];
        $asked = false;
        $resolver = $this->resolver(function (array $criteria) use (&$seen, &$asked): array {
            $asked = true;
            $seen = $criteria;
            $weights = [];
            $chosen = 'none';
            foreach ($criteria as $key => $text) {
                if ($chosen === 'none' && str_contains($text, 'trade_gold 5')) {
                    $chosen = $key;
                }
            }
            foreach ($criteria as $key => $text) {
                $weights[$key] = $key === $chosen ? 1.0 : 0.0;
            }

            return $weights;
        }, $asked);

        $fields = $resolver->resolve(
            DialogueActions::resolvable(ConfirmedTrading::actions()),
            'Sell it for 99 gold',
            $this->input('Sell the Red Apple for 5 gold.'),
            ['message' => 'That will be 12 gold.'],
            self::NPC
        );

        $this->assertSame(['action' => 'offer_sale', 'trade_item' => 'Red Apple', 'trade_gold' => '5'], $fields);
        $joined = implode("\n", $seen);
        $this->assertStringNotContainsString('99', $joined);
        $this->assertStringNotContainsString('12', $joined);

        $silent = false;
        $withoutAmount = $this->resolver($this->weights(static fn (string $key, string $text): bool => false), $silent);
        $this->assertSame(
            ['action' => ''],
            $withoutAmount->resolve(
                DialogueActions::resolvable(ConfirmedTrading::actions()),
                'Sell it for 99 gold',
                $this->input('Sell the Red Apple.'),
                ['message' => 'That will be 12 gold.'],
                self::NPC
            )
        );
        // The player named no price, so the NPC's own 12 gold is offered. The model still declined it.
        $this->assertTrue($silent);

        $ambiguous = false;
        $twoNumbers = $this->resolver($this->weights(static fn (string $key, string $text): bool => false), $ambiguous);
        $this->assertSame(
            ['action' => ''],
            $twoNumbers->resolve(
                DialogueActions::resolvable(ConfirmedTrading::actions()),
                'Sell it',
                $this->input('Sell the Red Apple for 5 or 9 gold.'),
                [],
                self::NPC
            )
        );
        $this->assertFalse($ambiguous);
    }

    /**
     * "take your 500" names no currency: the gold action the NPC named still gets 500 (log #15420),
     * and with no number at all it takes the figure the NPC itself stated earlier.
     */
    public function testTakeGoldReadsABareNumberOrTheNpcsEarlierFigure(): void
    {
        $name = TakeGoldFromPlayerAction::ACTION;
        $resolve = function (string $intent, string $line, string $message, array $recent, bool &$asked): array {
            $resolver = $this->resolver($this->weights(static fn (string $key, string $text): bool => str_contains($text, 'gold_amount')), $asked);

            return $resolver->resolve(
                DialogueActions::resolvable(TakeGoldFromPlayerAction::actions()),
                $intent,
                $this->input($line),
                ['message' => $message],
                self::NPC,
                recentDialogue: $recent
            );
        };
        $deal = ['Camilla Valerius: Five hundred septims, and the job is yours.', 'Varek: Deal. I will talk to Pavo.'];
        $taken = ['action' => $name, TakeGoldFromPlayerAction::AMOUNT_FIELD => '500'];

        $asked = false;
        $this->assertSame($taken, $resolve($name, 'ok, Pavo gave the reward, take your 500', 'Good.', [], $asked));
        $this->assertSame($taken, $resolve($name, 'ok, take it', 'Good. Glad we understand each other.', $deal, $asked));
        // The player's own number wins over the NPC's earlier figure.
        $this->assertSame(
            ['action' => $name, TakeGoldFromPlayerAction::AMOUNT_FIELD => '300'],
            $resolve($name, 'here, 300 and not a coin more', 'Fine.', $deal, $asked)
        );

        // Not an amount: a unit after the number, two numbers, another speaker's figure, or an action the NPC did not name.
        foreach ([
            [$name, 'wait 5 minutes, then take it', []],
            [$name, 'take 200, or 300', []],
            [$name, 'ok, take it', ['Lodunn: Five hundred septims.']],
            ['follow_player', 'take your 500', $deal],
        ] as [$intent, $line, $recent]) {
            $asked = false;
            $this->assertSame(['action' => ''], $resolve($intent, $line, 'Good.', $recent, $asked), $line);
            $this->assertFalse($asked, $line);
        }
    }

    /**
     * The Cheat Mode order "take gold from player" names no amount: it takes the newest figure said
     * between the player and the NPC in the last five lines (log #15569), the player's lines included.
     */
    public function testCheatModeTakeGoldUsesTheNewestFigureBetweenPlayerAndNpc(): void
    {
        $name = TakeGoldFromPlayerAction::ACTION;
        $resolve = function (array $history, bool $order = true): array {
            $asked = false;
            $resolver = $this->resolver($this->weights(static fn (string $key, string $text): bool => str_contains($text, 'gold_amount')), $asked);

            return $resolver->resolve(
                DialogueActions::resolvable(TakeGoldFromPlayerAction::actions()),
                TakeGoldFromPlayerAction::ACTION,
                $this->input('take gold from player'),
                ['message' => 'Alright, let\'s settle the coin.'],
                self::NPC,
                order: $order,
                amountHistory: $history
            );
        };
        $line = static fn (string $speaker, string $listener, string $text): array => ['speaker' => $speaker, 'listener' => $listener, 'text' => $text];
        $log15569 = [
            $line('Varek', 'Camilla Valerius', 'well, your half is another 500 gold'),
            $line('Camilla Valerius', 'Varek', 'Five hundred? That\'s a good day\'s work.'),
            $line('Varek', 'Camilla Valerius', 'take it'),
            $line('Camilla Valerius', 'Varek', 'Right. Paid in full, no debts hangin\' between us.'),
        ];
        $this->assertSame(['action' => $name, TakeGoldFromPlayerAction::AMOUNT_FIELD => '500'], $resolve($log15569));
        // The newest figure wins, the NPC's own included.
        $this->assertSame(
            ['action' => $name, TakeGoldFromPlayerAction::AMOUNT_FIELD => '80'],
            $resolve([...$log15569, $line('Camilla Valerius', 'Varek', 'Make it 80 gold for the trouble.')])
        );

        // Not an amount: no order, a figure said to someone else or by someone else, an ambiguous newer
        // figure, or a figure older than the last five lines.
        foreach ([
            'no order' => [$log15569, false],
            'to someone else' => [[$line('Varek', 'Lodunn', 'your half is 500 gold')], true],
            'someone else' => [[$line('Lodunn', 'Varek', 'I want 500 gold.')], true],
            'ambiguous' => [[...$log15569, $line('Varek', 'Camilla Valerius', 'maybe 100 or 200 gold')], true],
            'too old' => [[...$log15569, ...array_fill(0, 5, $line('Varek', 'Camilla Valerius', 'go on'))], true],
        ] as $case => [$history, $order]) {
            $this->assertSame(['action' => ''], $resolve($history, $order), $case);
        }
    }

    public function testUnrelatedOrMalformedNumbersCannotBecomePrices(): void
    {
        foreach (['Sell for -50 gold.', 'Sell for 0.5 gold.', 'Sell for 1,000 gold.', 'I am 30, sell me the apple.', 'Sell it in 5 minutes.'] as $line) {
            $asked = false;
            $resolver = $this->resolver($this->weights(static fn (): bool => true), $asked);
            $this->assertSame(['action' => ''], $resolver->resolve(
                ConfirmedTrading::actions(), 'Sell the apple', $this->input($line), [], self::NPC
            ));
            $this->assertFalse($asked);
        }
    }

    public function testReadingControlRequiresAnAcceptedDecisionChoice(): void
    {
        $asked = false;
        $resolver = $this->resolver($this->weights(static fn (string $key, string $text): bool => str_contains($text, 'stop reading')), $asked);
        $this->assertTrue($resolver->confirmsReadingControl('stop_reading', 'Please stop reading.', static fn (): bool => false));
        $this->assertTrue($asked);
        $asked = false;
        $this->assertFalse($resolver->confirmsReadingControl('stop_reading', 'Please stop reading.', static fn (): bool => true));
        $this->assertFalse($asked);

        $none = $this->resolver($this->weights(static fn (): bool => false), $asked);
        $this->assertFalse($none->confirmsReadingControl('stop_reading', 'What do you think of the book?', static fn (): bool => false));
        $this->assertTrue($asked);
    }

    /**
     * The choice goes through the decision decide closure. A chat completion is not called.
     */
    public function testChoiceDoesNotUseChat(): void
    {
        $keys = [];
        $resolver = new ActionResolver(new TypedChoice(
            enabled: true,
            confidenceFloor: 0.5,
            decide: static function (
                string $state,
                string $instructions,
                array $criteria
            ) use (&$keys): array {
                $keys = array_keys($criteria);
                $weights = [];
                foreach ($criteria as $key => $text) {
                    $weights[$key] = $key === 'none' ? 1.0 : 0.0;
                }

                return $weights;
            }
        ));

        $this->assertSame(
            ['action' => ''],
            $resolver->resolve(
                DialogueActions::resolvable(CompanionOrders::actions()),
                'Follow me',
                $this->input('Follow me.'),
                [],
                self::NPC
            )
        );
        $this->assertContains('none', $keys);
        $this->assertContains('o1', $keys);
        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^(?:o[1-9][0-9]*|none)$/', $key);
            $this->assertArrayNotHasKey($key, ['follow_player' => true, 'wait_here' => true]);
        }
    }

    /**
     * The chat fallback answers when the decision lane fails or has no connector, and is not asked when decision answers.
     */
    public function testChatFallbackAnswersWhenTheDecisionModelCannot(): void
    {
        $chatAsked = 0;
        $chat = new TypedChoice(
            complete: static function (\Chim\Drivers\Llm\LLMRequest $request) use (&$chatAsked): array {
                $chatAsked++;
                preg_match_all('/^- (o\d+|none): (.*)$/m', (string) $request->messages[0]['content'], $rows, PREG_SET_ORDER);
                $weights = [];
                foreach ($rows as [, $key, $text]) {
                    $weights[$key] = str_contains($text, 'Go with the player now') ? 100 : 0;
                }

                return $weights;
            },
            enabled: true,
            confidenceFloor: 0.5,
        );
        $failingDecision = new TypedChoice(enabled: true, confidenceFloor: 0.5, decide: static function (): array {
            throw new RuntimeException('down');
        });
        $actions = DialogueActions::resolvable([...CompanionOrders::actions(), ...InspectAction::actions()]);

        foreach ([new ActionResolver($failingDecision, $chat), new ActionResolver(null, $chat)] as $resolver) {
            $this->assertSame(
                ['action' => 'follow_player'],
                $resolver->resolve($actions, 'Follow Varek', $this->input('Follow me.'), ['message' => 'Lead on.'], self::NPC)
            );
        }
        $this->assertSame(2, $chatAsked);

        $decisionAsked = false;
        $decisionLane = $this->resolver($this->weights(static fn (string $key, string $text): bool => $key === 'none'), $decisionAsked);
        $answering = new ActionResolver((fn () => $this->choices)->call($decisionLane), $chat);
        $this->assertSame(
            ['action' => ''],
            $answering->resolve($actions, 'Follow Varek', $this->input('Follow me.'), ['message' => 'Lead on.'], self::NPC)
        );
        $this->assertTrue($decisionAsked);
        $this->assertSame(2, $chatAsked);
    }

    /**
     * equip_gear must equip the item the first call named. A worn dress is not offered, so the second call may
     * pick other clothes from the list; that answer publishes nothing. The named item itself still resolves.
     */
    public function testEquipGearKeepsTheItemTheFirstCallNamed(): void
    {
        $inventory = [
            'owner_rid' => self::NPC,
            'items' => [
                ['name' => 'DressArmor Clothes (Blue)', 'count' => 1, 'equipped' => true, 'base_rid' => '0A000801', 'base_plugin' => 'dressarmor.esp'],
                ['name' => 'Tavern Clothes', 'count' => 1, 'equipped' => false, 'base_rid' => '000D191F', 'base_plugin' => 'skyrim.esm'],
                ['name' => 'Gold Ring', 'count' => 1, 'equipped' => false, 'base_rid' => '0001CB34', 'base_plugin' => 'skyrim.esm'],
            ],
            'gold' => 0,
            'truncated' => false,
        ];
        $input = ['listener_inventory' => $inventory] + $this->input('A dress, for you. Put it on.');
        $actions = DialogueActions::resolvable(EquipGearAction::actions());
        $answer = static fn (string $item): Closure => static fn (): array => ['action' => 'equip_gear', 'target' => '', 'item' => $item, 'amount' => 0];
        $resolve = static fn (string $chosen, string $named): array => (new ActionResolver(null, null, $answer($chosen)))->resolve(
            $actions, 'equip_gear', $input, ['message' => 'I will put it on.', 'action_item' => $named], self::NPC,
            identifiedInventory: $inventory
        );

        // The dress is worn, so only Tavern Clothes and the ring are offered; swapping in Tavern Clothes is refused.
        $this->assertSame(['action' => ''], $resolve('0x000D191F', 'DressArmor Clothes (Blue)'));
        $this->assertSame(['action' => ''], $resolve('0x0001CB34', 'tavern clothes'));
        $this->assertSame(['action' => 'equip_gear', 'action_item' => '0x000D191F'], $resolve('0x000D191F', 'tavern clothes'));
        // A name the inventory does not hold does not limit the choice.
        $this->assertSame(['action' => 'equip_gear', 'action_item' => '0x000D191F'], $resolve('0x000D191F', 'something plain'));
    }

    /**
     * "Put on your clothes": the first call named the wig the NPC already wears (log 5709). The clothes do not
     * take the wig off, so the whole outfit goes on. A worn dress is still never swapped for other clothes.
     */
    public function testEquipGearDressesTheNpcBesideAWornItemNamedByMistake(): void
    {
        $row = static fn (string $name, string $rid, int $slots, bool $worn = false): array => [
            'name' => $name, 'count' => $worn ? 1 : 2, 'equipped' => $worn, 'base_rid' => $rid, 'base_plugin' => 'outfit.esp', 'wear_slots' => $slots,
        ];
        $resolve = function (string $chosen, string $named, array $items): array {
            $inventory = ['owner_rid' => self::NPC, 'items' => $items, 'gold' => 0, 'truncated' => false];
            $answer = static fn (): array => ['action' => 'equip_gear', 'target' => '', 'item' => $chosen, 'amount' => 0];

            return (new ActionResolver(null, null, $answer))->resolve(
                DialogueActions::resolvable(EquipGearAction::actions()), 'equip_gear',
                ['listener_inventory' => $inventory] + $this->input('Put on your clothes.'),
                ['message' => 'Aye. Ready when you are.', 'action_item' => $named], self::NPC, identifiedInventory: $inventory
            );
        };
        $outfit = [$row("Ahlanna's Top", 'FE044D68', 4), $row("Ahlanna's Boots", 'FE044D67', 128), $row("Ahlanna's Skirt", 'FE044D6B', 256)];
        $dressed = ['action' => 'equip_gear', 'action_item' => '0xFE044D68,0xFE044D67,0xFE044D6B'];
        $all = '0xFE044D68, 0xFE044D67, 0xFE044D6B';

        $this->assertSame($dressed, $resolve($all, 'KSSMP Crescent', [$row('KSSMP Crescent', '0A000801', 2, true), ...$outfit]));
        $this->assertSame($dressed, $resolve($all, "Ahlanna's Top, Ahlanna's Boots", $outfit));
        $this->assertSame(['action' => ''], $resolve($all, 'Blue Dress', [$row('Blue Dress', '0A000801', 4, true), ...$outfit]));
        $this->assertSame(['action' => ''], $resolve('0xFE044D67', "Ahlanna's Top", $outfit));
    }

    /**
     * "Put on clothes" (log 14222): the first call named the robes and the boots. One option per piece split the
     * choice (0.48 and 0.11 against none at 0.41) and nothing was put on. The named pieces are one option now.
     */
    public function testNamedOutfitIsOneOptionSoTheChoiceIsNotSplit(): void
    {
        $row = static fn (string $name, string $rid, int $slots, bool $worn = false): array => [
            'name' => $name, 'count' => 1, 'equipped' => $worn, 'base_rid' => $rid, 'base_plugin' => 'skyrim.esm', 'wear_slots' => $slots,
        ];
        $inventory = ['owner_rid' => self::NPC, 'items' => [
            $row('Black Mage Robes', '000C5D12', 4),
            $row('Black Mage Boots', '000C5D11', 128),
            $row('Steel Dagger', '00013986', 0, true),
            $row('Hooded Black Mage Robes', '000C5D10', 5),
        ], 'gold' => 0, 'truncated' => false];
        $seen = [];
        $asked = false;
        // The model's weight for getting dressed is shared by every option that names a named piece.
        $resolver = $this->resolver(static function (array $criteria) use (&$seen): array {
            $seen = $criteria;
            $dressing = array_filter($criteria, static fn (string $text): bool => preg_match('/(?<!Hooded )Black Mage (Robes|Boots)/', $text) === 1);
            $weights = [];
            foreach ($criteria as $key => $text) {
                $weights[$key] = isset($dressing[$key]) ? 0.59 / count($dressing) : ($key === 'none' ? 0.41 : 0.0);
            }

            return $weights;
        }, $asked);
        $resolve = fn (string $named): array => $resolver->resolve(
            DialogueActions::resolvable(EquipGearAction::actions()), 'equip_gear',
            ['listener_inventory' => $inventory] + $this->input('Put on clothes, equip all gear.'),
            ['message' => "Let me get dressed properly now.", 'action_item' => $named], self::NPC,
            identifiedInventory: EquipGearAction::freezeInventory($inventory)
        );

        $this->assertSame(
            ['action' => 'equip_gear', 'action_item' => '0x000C5D12,0x000C5D11'],
            $resolve('Black Mage Robes, Black Mage Boots, Steel Dagger')
        );
        $equipLines = array_values(array_filter($seen, static fn (string $text): bool => str_contains($text, 'action_item')));
        $this->assertCount(2, $equipLines);
        $this->assertStringContainsString('action_item Black Mage Robes, Black Mage Boots', implode("\n", $equipLines));
        $this->assertStringContainsString('action_item Hooded Black Mage Robes', implode("\n", $equipLines));
        // One named piece keeps one option per piece, and no outfit.
        $resolve('Black Mage Robes');
        $equipLines = array_values(array_filter($seen, static fn (string $text): bool => str_contains($text, 'action_item')));
        $this->assertCount(3, $equipLines);
        $this->assertStringNotContainsString('Black Mage Robes, Black Mage Boots', implode("\n", $equipLines));
    }

    /**
     * A chat connector gets the chat prompt (action definitions and data) and answers with one action object.
     */
    public function testChatConnectorGetsTheChatPromptNotTheDecisionQuestion(): void
    {
        $requests = [];
        $chat = static function (\Chim\Drivers\Llm\LLMRequest $request) use (&$requests): array {
            $requests[] = $request;

            return ['action' => 'follow_player', 'target' => '', 'item' => '', 'amount' => 0];
        };
        $failingDecision = new TypedChoice(enabled: true, confidenceFloor: 0.5, decide: static function (): array {
            throw new RuntimeException('down');
        });
        $actions = DialogueActions::resolvable([...CompanionOrders::actions(), ...InspectAction::actions()]);

        foreach ([new ActionResolver(null, null, $chat), new ActionResolver($failingDecision, null, $chat)] as $resolver) {
            $this->assertSame(
                ['action' => 'follow_player'],
                $resolver->resolve($actions, 'Follow Varek', $this->input('Follow me.'), ['message' => 'Lead on.'], self::NPC)
            );
        }
        $this->assertCount(2, $requests);
        $system = (string) $requests[0]->messages[0]['content'];
        $this->assertStringContainsString('You map what a Skyrim NPC just decided to do onto exactly one game action.', $system);
        $this->assertStringContainsString('- follow_player:', $system);
        $this->assertStringNotContainsString('whole number', $system);
        $data = json_decode((string) $requests[0]->messages[1]['content'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Follow me.', $data['player_line']);
        $this->assertSame('Lead on.', $data['npc_reply']);
        $this->assertSame('Follow Varek', $data['intent']);

        // An action the line did not offer, or "none", publishes nothing.
        $none = new ActionResolver(null, null, static fn (): array => ['action' => 'none', 'target' => '', 'item' => '', 'amount' => 0]);
        $this->assertSame(
            ['action' => ''],
            $none->resolve($actions, 'Follow Varek', $this->input('Follow me.'), ['message' => 'Lead on.'], self::NPC)
        );
    }

    /**
     * Follow is chosen by key, and a plugin target is not invented from the intent.
     */
    public function testFollowUsesTheOpaqueChoiceAndDoesNotInventAnPluginTarget(): void
    {
        $asked = false;
        $resolver = $this->resolver(
            $this->weights(static fn (string $key, string $text): bool => str_contains($text, 'Go with the player now')),
            $asked
        );
        $this->assertSame(
            ['action' => 'follow_player'],
            $resolver->resolve(
                DialogueActions::resolvable([...CompanionOrders::actions(), ...InspectAction::actions()]),
                'Follow Varek',
                $this->input('Follow me.'),
                ['message' => 'Lead on.'],
                self::NPC
            )
        );

        $plugin = $this->resolver(
            $this->weights(static fn (string $key, string $text): bool => str_contains($text, 'Share a rumor')),
            $asked
        );
        $this->assertSame(
            ['action' => 'ShareRumor'],
            $plugin->resolve(
                [['name' => 'ShareRumor', 'description' => 'Share a rumor.']],
                'Tell Lydia about dragons',
                $this->input('Tell me a rumor.'),
                [],
                self::NPC
            )
        );
    }

    /**
     * Eligible donor modes are choice text. The chosen key is the checked leaf.
     */
    public function testGroupedModesResolveToCheckedLeaves(): void
    {
        $groups = ActionRegistry::donorActionGroups();
        $this->assertCount(9, $groups);
        $this->assertSame(ActionGroups::definitions(), $groups);
        $this->assertSame([
            ['selector' => 'Start_Combat', 'mode' => 'lethal', 'donor' => 'Attack'],
            ['selector' => 'Start_Combat', 'mode' => 'brawl', 'donor' => 'Brawl'],
        ], ActionGroups::unresolved());
        $bySelector = [];
        foreach ($groups as $group) {
            $bySelector[$group['selector']] = $group['modes'];
        }
        $this->assertSame(OpenInventoryAction::ACTION, $bySelector['Exchange']['trade']);
        $this->assertSame(AcceptGiftAction::ACTION, $bySelector['Exchange']['receive_gift']);
        $this->assertNotContains(ConfirmedTrading::ACTION, $bySelector['Exchange']);

        $calls = 0;
        $seen = [];
        $pick = function (string $needle) use (&$calls, &$seen): ActionResolver {
            $calls = 0;
            $seen = [];
            $asked = false;

            return $this->resolver(function (array $criteria) use ($needle, &$calls, &$seen): array {
                $calls++;
                $seen = $criteria;
                $weights = [];
                $chosen = 'none';
                foreach ($criteria as $key => $text) {
                    $this->assertMatchesRegularExpression('/^(?:o[1-9][0-9]*|none)$/', $key);
                    if ($chosen === 'none' && $needle !== '' && str_contains($text, $needle)) {
                        $chosen = $key;
                    }
                }
                foreach ($criteria as $key => $text) {
                    $weights[$key] = $key === $chosen ? 1.0 : 0.0;
                }

                return $weights;
            }, $asked);
        };

        $inventory = $pick('Search in your inventory')->resolve(
            [CheckInventoryAction::actions()[0]],
            'What are you carrying',
            $this->input('What are you carrying?'),
            [],
            self::NPC
        );
        $this->assertSame(['action' => 'check_inventory'], $inventory);
        $this->assertSame(1, $calls);
        $this->assertStringNotContainsString('mode inventory', implode("\n", $seen));
        $this->assertCount(2, $seen);

        $observe = [
            ...InspectAction::actions(),
            ...InspectSurroundingsAction::actions(),
            ...CheckInventoryAction::actions(),
        ];
        $wolf = $pick('dead Wolf')->resolve($observe, 'Look at the wolf', $this->input('Look at the wolf.'), [], self::NPC);
        $this->assertSame('inspect', $wolf['action']);
        $this->assertSame('FF000123', $wolf['action_target']);
        $this->assertSame('Wolf', $wolf['inspect']['name']);
        $this->assertArrayNotHasKey('mode', $wolf);
        $this->assertSame(1, $calls);
        $joined = implode("\n", $seen);
        $this->assertStringContainsString('Observe; mode actor', $joined);
        $this->assertStringContainsString('Observe; mode surroundings', $joined);
        $this->assertStringContainsString('Observe; mode inventory; no item filter', $joined);
        $this->assertSame(1, substr_count($joined, 'mode inventory'));

        $restRows = CompanionOrders::actions(true, true);
        $sleep = $pick('mode sleep')->resolve($restRows, 'Take a nap', $this->input('Take a nap.'), [], self::NPC);
        $this->assertSame(['action' => 'go_to_sleep'], $sleep);
        $seat = $pick('mode sit')->resolve($restRows, 'Sit down', $this->input('Sit down.'), [], self::NPC);
        $this->assertSame(['action' => 'take_seat'], $seat);
        $this->assertStringContainsString('Rest; mode sit', implode("\n", $seen));
        $this->assertStringContainsString('Go with the player now.', implode("\n", $seen));
        $this->assertStringNotContainsString('Follow; mode', implode("\n", $seen));
        $this->assertContains('take_seat', ActionReceipt::actions());
        $this->assertContains('go_to_sleep', ActionReceipt::actions());

        $follow = $pick('mode follow_actor')->resolve(
            [...CompanionOrders::actions(), ...ComeCloserAction::actions(), ...FollowActorAction::actions()],
            'Follow Sigrid',
            $this->input('Follow me.'),
            [],
            self::NPC,
            followActors: [['rid' => '00013BAB', 'name' => 'Sigrid']]
        );
        $this->assertSame(['action' => 'follow_actor', 'action_target' => '00013BAB'], $follow);
        $player = $pick('mode follow_player')->resolve(
            [...CompanionOrders::actions(), ...ComeCloserAction::actions(), ...FollowActorAction::actions()],
            'Follow me',
            $this->input('Follow me.'),
            [],
            self::NPC,
            followActors: [['rid' => '00013BAB', 'name' => 'Sigrid']]
        );
        $this->assertSame(['action' => 'follow_player'], $player);
        $closer = $pick('mode approach_player')->resolve(
            [...CompanionOrders::actions(), ...ComeCloserAction::actions(), ...FollowActorAction::actions()],
            'Come here',
            $this->input('Come here.'),
            [],
            self::NPC,
            followActors: [['rid' => '00013BAB', 'name' => 'Sigrid']]
        );
        $this->assertSame(['action' => 'come_closer'], $closer);
        $followText = implode("\n", $seen);
        $this->assertStringContainsString('Follow; mode follow_actor', $followText);
        $this->assertStringContainsString('Sigrid', $followText);
        $this->assertStringContainsString('Follow; mode follow_player', $followText);
        $this->assertStringContainsString('Follow; mode approach_player', $followText);

        $recipient = ['rid' => '0001A695', 'name' => 'Lodunn', 'dead' => false];
        $stack = ['base_rid' => '00012ABC', 'name' => 'Iron Dagger', 'count' => 4];
        $give = [
            ...GiveGoldToAction::actions(),
            ...GiveItemToAction::actions(),
            ...ConfirmedTrading::actions(),
        ];
        $gold = $pick('mode gold')->resolve(
            $give,
            'Give Lodunn 5 gold',
            $this->input('Give Lodunn 5 gold and the dagger.'),
            [],
            self::NPC,
            giveGoldRecipients: [$recipient],
            giveGoldStock: 20,
            giveItemRecipients: [$recipient],
            giveItemStacks: [$stack]
        );
        $this->assertSame(['action' => 'give_gold_to', 'action_target' => '0001A695', 'amount' => 5], $gold);
        $item = $pick('mode item')->resolve(
            $give,
            'Give Lodunn the dagger',
            $this->input('Give Lodunn 5 gold and the dagger.'),
            [],
            self::NPC,
            giveGoldRecipients: [$recipient],
            giveGoldStock: 20,
            giveItemRecipients: [$recipient],
            giveItemStacks: [$stack]
        );
        $this->assertSame([
            'action' => 'give_item_to',
            'action_target' => '0001A695',
            'action_item' => '0x00012ABC',
            'amount' => 1,
        ], $item);
        $this->assertStringContainsString('amount 5', implode("\n", $seen));
        $this->assertStringContainsString('Iron Dagger', implode("\n", $seen));
        $this->assertStringContainsString('amount 1', implode("\n", $seen));
        $this->assertStringNotContainsString('Exchange; mode', implode("\n", $seen));

        $menus = [
            ...OpenInventoryAction::actions(),
            ...AcceptGiftAction::actions(),
            ...ConfirmedTrading::actions(),
            ...ActionsManager::definitions(),
            ['name' => 'ShareRumor', 'description' => 'Share a rumor.'],
        ];
        $trade = $pick('mode trade')->resolve(
            $menus,
            'Open trade',
            $this->input('Sell the Red Apple for 5 gold.'),
            [],
            self::NPC
        );
        $this->assertSame(['action' => 'open_inventory'], $trade);
        $gift = $pick('mode receive_gift')->resolve(
            $menus,
            'Take a gift',
            $this->input('Sell the Red Apple for 5 gold.'),
            [],
            self::NPC
        );
        $this->assertSame(['action' => 'accept_gift'], $gift);
        $sale = $pick('trade_gold 5')->resolve(
            $menus,
            'Sell the apple',
            $this->input('Sell the Red Apple for 5 gold.'),
            [],
            self::NPC
        );
        $this->assertSame(['action' => 'offer_sale', 'trade_item' => 'Red Apple', 'trade_gold' => '5'], $sale);
        foreach ($seen as $text) {
            if (str_contains($text, 'trade_gold')) {
                $this->assertStringNotContainsString('Exchange;', $text);
            }
        }
        $book = $pick('Only when the player asks you to read')->resolve(
            $menus,
            'Read it',
            $this->input('Read the book.'),
            [],
            self::NPC
        );
        $this->assertSame(['action' => 'read_book'], $book);
        $rumor = $pick('Share a rumor')->resolve(
            $menus,
            'Tell a rumor',
            $this->input('Tell me a rumor.'),
            [],
            self::NPC
        );
        $this->assertSame(['action' => 'ShareRumor'], $rumor);
        $menuText = implode("\n", $seen);
        $this->assertStringContainsString('Exchange; mode trade', $menuText);
        $this->assertStringContainsString('Exchange; mode receive_gift', $menuText);
        $this->assertStringContainsString('Share a rumor.', $menuText);
        $this->assertStringContainsString('specific book', $menuText);
        foreach ($seen as $text) {
            if (str_contains($text, 'Share a rumor') || str_contains($text, 'specific book')) {
                $this->assertStringNotContainsString('Exchange;', $text);
            }
        }

        $crime = [
            ...AddBountyAction::actions(),
            ...ArrestPlayerAction::actions(),
            ...ForgiveCrimeAction::actions(),
            ...PayBountyAction::actions(),
        ];
        $theft = $pick('action_target theft')->resolve($crime, 'Fine the theft', $this->input('Add a theft bounty.'), [], self::NPC);
        $this->assertSame(['action' => 'add_bounty', 'action_target' => 'theft', 'action_item' => ''], $theft);
        $this->assertArrayNotHasKey('mode', $theft);
        $crimeText = implode("\n", $seen);
        foreach (['assault', 'murder', 'theft', 'pickpocketing', 'trespassing', 'jailbreak'] as $type) {
            $this->assertStringContainsString('Handle_Crime; mode add_bounty', $crimeText);
            $this->assertStringContainsString('action_target ' . $type, $crimeText);
        }
        $this->assertStringContainsString('Handle_Crime; mode arrest', $crimeText);
        $this->assertStringContainsString('Handle_Crime; mode forgive', $crimeText);
        $this->assertStringContainsString('Handle_Crime; mode collect_bounty_payment', $crimeText);
        $paid = $pick('mode collect_bounty_payment')->resolve($crime, 'Take the payment', $this->input('Take the payment.'), [], self::NPC);
        $this->assertSame(['action' => 'pay_bounty'], $paid);

        $home = $pick('Return to your home')->resolve(
            [...ReturnBackHomeAction::actions(), ...CompanionOrders::actions()],
            'Go home',
            $this->input('Go home.'),
            [],
            self::NPC
        );
        $this->assertSame(['action' => 'return_back_home'], $home);
        $this->assertStringNotContainsString('Travel; mode', implode("\n", $seen));
        $this->assertStringNotContainsString('Start_Combat', implode("\n", $seen));
        $this->assertStringNotContainsString('Set_Pace', implode("\n", $seen));
    }

    /**
     * A busy follower turn (over 32 options) is pruned to one decision call. Named people and items survive,
     * a vague line keeps the nearest few and the player, and the same turn gives the same list.
     */
    public function testLargeExpansionsArePrunedToOneDecisionCall(): void
    {
        $people = [];
        foreach (['Hulda' => 150, 'Belethor' => 420, 'Adrianne Avenicci' => 600, 'Nazeem' => 800, 'Ysolda' => 950] as $name => $distance) {
            $people[] = ['rid' => sprintf('0001A6%02X', 0x95 + count($people)), 'name' => $name, 'distance' => $distance];
        }
        $stacks = [];
        foreach (['Iron Dagger', 'Cabbage', 'Potion of Minor Healing', 'Sweetroll', 'Torch'] as $index => $name) {
            $stacks[] = ['base_rid' => sprintf('00012E%02X', $index), 'name' => $name, 'count' => 1];
        }
        $gear = [];
        foreach (['Iron Helmet', 'Iron Armor', 'Iron Boots', 'Leather Bracers', 'Hide Shield', 'Steel Sword', 'Hunting Bow', 'Fur Hood'] as $index => $name) {
            $gear[] = ['name' => $name, 'count' => 1, 'equipped' => false, 'base_rid' => sprintf('00013A%02X', $index), 'base_plugin' => 'skyrim.esm'];
        }
        $inventory = ['owner_rid' => self::NPC, 'items' => $gear, 'gold' => 0, 'truncated' => false];
        $rows = DialogueActions::resolvable([
            ...CompanionOrders::actions(true, true), ...ComeCloserAction::actions(), ...FollowActorAction::actions(),
            ...InspectAction::actions(), ...InspectSurroundingsAction::actions(), ...CheckInventoryAction::actions(),
            ActionChoices::withChoices(MoveToAction::actions()[0], array_column($people, 'name'), 'people'),
            ...GiveItemToAction::actions(), ...EquipGearAction::actions(), ...AcceptGiftAction::actions(),
            ...OpenInventoryAction::actions(), ...ToastAction::actions(), ...SheatheWeaponAction::actions(),
        ]);
        $recipients = [['rid' => '00000014', 'name' => 'Varek', 'dead' => false]];
        foreach ([0, 1, 4] as $index) {
            $recipients[] = ['rid' => $people[$index]['rid'], 'name' => $people[$index]['name'], 'dead' => false];
        }
        $calls = [];
        $run = function (string $line, string $reply, string $needle, bool $prune = true) use (&$calls, $people, $rows, $recipients, $stacks, $inventory): array {
            $calls = [];
            $choice = new TypedChoice(enabled: true, confidenceFloor: 0.5, decide: static function (
                string $state, string $instructions, array $criteria, float $limitSeconds, int $maxBytes, ?Closure $cancelWhen
            ) use (&$calls, $needle): array {
                unset($state, $limitSeconds, $maxBytes, $cancelWhen);
                $calls[] = $criteria;
                // The family question picks give item to; the option question picks the needle.
                $wanted = str_contains($instructions, 'kind of action') ? 'give item to' : $needle;
                $chosen = 'none';
                foreach ($criteria as $key => $text) {
                    if ($chosen === 'none' && str_contains($text, $wanted)) {
                        $chosen = $key;
                    }
                }
                $weights = [];
                foreach ($criteria as $key => $text) {
                    $weights[$key] = $key === $chosen ? 1.0 : 0.0;
                }

                return $weights;
            });
            $input = $this->input($line);
            $input['actors']['present'] = [['rid' => self::NPC, 'name' => 'Camilla Valerius'], ...$people];

            return (new ActionResolver($choice, pruneOptions: $prune))->resolve(
                $rows, $line, $input, ['message' => $reply], self::NPC, identifiedInventory: $inventory,
                giveItemRecipients: $recipients, giveItemStacks: $stacks,
                followActors: array_map(static fn (array $person): array => ['rid' => $person['rid'], 'name' => $person['name']], $people)
            );
        };

        // Pruning off is today's path: over 32 options, so a family question comes first.
        $named = 'action_target Ysolda; action_item Torch';
        $before = $run('Give Ysolda the torches.', 'Here, Ysolda.', $named, false);
        $this->assertCount(2, $calls);
        $this->assertSame(GiveItemToAction::ACTION, $before['action']);

        // The farthest recipient and the last stack are named ("torches" names Torch), so they survive in one call.
        $given = $run('Give Ysolda the torches.', 'Here, Ysolda.', $named);
        $this->assertCount(1, $calls);
        $this->assertLessThanOrEqual(32, count($calls[0]) - 1);
        $this->assertSame([$people[4]['rid'], '0x00012E04'], [$given['action_target'], $given['action_item']]);
        $text = implode("\n", $calls[0]);
        $this->assertStringNotContainsString('action_target Hulda; action_item Cabbage', $text);
        $this->assertStringContainsString('action_target the player (Varek); action_item Torch', $text);

        // A possessive still names the person, and the exact name is kept though Nazeem is far away.
        $followNazeem = 'already here.; action_target Nazeem';
        $this->assertSame(['action' => FollowActorAction::ACTION, 'action_target' => $people[3]['rid']], $run("Follow Nazeem's lead.", 'As you wish.', $followNazeem));
        $this->assertCount(1, $calls);
        $this->assertStringNotContainsString('already here.; action_target Hulda', implode("\n", $calls[0]));

        // A vague line keeps the nearest people, the player and the first items: still one call.
        $vague = $run('Give me something.', 'Take this.', 'action_target the player (Varek); action_item Iron Dagger');
        $this->assertCount(1, $calls);
        $this->assertSame(['00000014', '0x00012E00'], [$vague['action_target'], $vague['action_item']]);
        $first = $calls[0];
        $vagueText = implode("\n", $first);
        $this->assertStringContainsString('already here.; action_target Hulda', $vagueText);
        $this->assertStringNotContainsString('action_target Ysolda', $vagueText);
        $this->assertStringNotContainsString('Torch', $vagueText);

        // Same turn, same options in the same order.
        $run('Give me something.', 'Take this.', 'action_target the player (Varek); action_item Iron Dagger');
        $this->assertSame($first, $calls[0]);
    }

    /**
     * @param Closure(array<string, string>): array<string, float> $decide
     */
    private function resolver(Closure $decide, bool &$asked): ActionResolver
    {
        return new ActionResolver(new TypedChoice(
            enabled: true,
            confidenceFloor: 0.5,
            decide: static function (
                string $state,
                string $instructions,
                array $criteria,
                float $limitSeconds,
                int $maxBytes,
                ?Closure $cancelWhen
            ) use ($decide, &$asked): array {
                $asked = true;
                unset($state, $instructions, $limitSeconds, $maxBytes, $cancelWhen);

                return $decide($criteria);
            }
        ));
    }

    /**
     * Puts the whole probability on the first criterion the probe accepts, or on none.
     *
     * @param Closure(string, string): bool $probe
     * @return Closure(array<string, string>): array<string, float>
     */
    private function weights(Closure $probe): Closure
    {
        return static function (array $criteria) use ($probe): array {
            $chosen = 'none';
            foreach ($criteria as $key => $text) {
                if ($chosen === 'none' && $probe($key, $text) === true) {
                    $chosen = $key;
                }
            }
            $weights = [];
            foreach ($criteria as $key => $text) {
                $weights[$key] = $key === $chosen ? 1.0 : 0.0;
            }

            return $weights;
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function actions(): array
    {
        return DialogueActions::resolvable([...CompanionOrders::actions(), ...ConfirmedTrading::actions(), ...InspectAction::actions()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function input(string $text): array
    {
        return [
            'type' => 'dialogue.request',
            'dialogue' => ['speaker_rid' => '00000014', 'speaker_name' => 'Varek', 'text' => $text],
            'routing' => ['listener_rid' => self::NPC, 'listener_name' => 'Camilla Valerius'],
            'actors' => [
                'present' => [['rid' => self::NPC, 'name' => 'Camilla Valerius'], ['rid' => '0001A695', 'name' => 'Lodunn']],
                'nearby' => [['rid' => 'FF000123', 'name' => 'Wolf', 'dead' => true, 'distance' => 300]],
            ],
            'listener_inventory' => [
                'owner_rid' => self::NPC,
                'items' => [['name' => 'Red Apple', 'count' => 2, 'equipped' => false]],
                'truncated' => false,
            ],
        ];
    }

    /** A simultaneous equip offer cannot supply a substitute for a named worn piece. */
    public function testRemovalResolvesOneOrSeveralWornPieces(): void
    {
        $row = ['count' => 1, 'base_plugin' => 'outfit.esp', 'equipped' => true];
        $inventory = ['owner_rid' => self::NPC, 'items' => [
            ['name' => 'Helmet', 'base_rid' => 'FE044D68', 'wear_slots' => 1] + $row,
            ['name' => 'Boots', 'base_rid' => 'FE044D67', 'wear_slots' => 128] + $row,
            ['name' => 'Cap', 'base_rid' => 'FE044D66', 'wear_slots' => 1, 'equipped' => false] + $row,
        ]];
        $resolve = fn (string $item): array => (new ActionResolver(null, null, static fn (): array =>
            ['action' => 'remove_gear', 'target' => '', 'item' => $item, 'amount' => 0]))->resolve(
                DialogueActions::resolvable([...EquipGearAction::actions(), ...RemoveGearAction::actions()]),
                'remove_gear', $this->input('Take off your helmet.'), ['action_item' => 'Helmet'], self::NPC,
                identifiedInventory: EquipGearAction::freezeInventory($inventory),
                removeGearInventory: RemoveGearAction::freezeInventory($inventory, true)
            );

        $this->assertSame(['action' => 'remove_gear', 'action_item' => '0xFE044D68'], $resolve('0xFE044D68'));
        $this->assertSame(['action' => ''], $resolve('0xFE044D66'));
        $this->assertSame(['action' => ''], $resolve('0xFE044D67'));
        $this->assertSame('0xFE044D68,0xFE044D67', $resolve('0xFE044D68,0xFE044D67')['action_item']);
    }
}
