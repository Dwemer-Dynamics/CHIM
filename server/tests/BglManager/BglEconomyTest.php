<?php

/**
 * Tests the Background Life economy checks: server prices, the trade caps, the anomaly guard and the refusals, on PostgreSQL.
 */
declare(strict_types=1);

namespace Chim\Tests\BglManager;

use Chim\Core\Entities\System\BglLedger;
use Chim\Core\Entities\System\BglTask;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Managers\BglManager\BglEconomy;
use Chim\Managers\BglManager\BglManager;
use Chim\Managers\BglManager\BglPositionResolver;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameTimeoutException;
use Chim\Tests\Workers\Support\WorkerDatabase;
use PHPUnit\Framework\TestCase;

final class BglEconomyTest extends TestCase
{
    private const PLAYTHROUGH = WorkerDatabase::PLAYTHROUGH;
    // A character ID no other row uses, for the merchant whose goods the tests hand over.
    private const MERCHANT_ID = 9001;
    private const HOUR = BglPositionResolver::GAMETS_PER_HOUR;
    private const INVENTORY = ['gold' => 50, 'truncated' => false, 'items' => [
        ['name' => 'Iron Ingot', 'rid' => '0005ACE4', 'count' => 10, 'value' => 7, 'equipped' => false, 'type' => 'MISC'],
        ['name' => 'Flawless Diamond', 'rid' => '0006851F', 'count' => 3, 'value' => 1000, 'equipped' => false, 'type' => 'MISC'],
        ['name' => 'Ruby', 'rid' => '0006851E', 'count' => 10, 'value' => 300, 'equipped' => false, 'type' => 'MISC'],
        ['name' => 'Torn Note', 'rid' => '000A1B2C', 'count' => 1, 'value' => 1, 'equipped' => false, 'type' => 'BOOK'],
    ]];

    private ?WorkerDatabase $database = null;
    private int $lydia;

    /**
     * Creates a schema with Lydia, a smith whose economy is simulated.
     */
    protected function setUp(): void
    {
        $this->database = WorkerDatabase::create();
        if ($this->database === null) {
            self::markTestSkipped('PostgreSQL is not available.');
        }
        $this->lydia = $this->database->addNpc('Lydia');
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET metadata = jsonb_set(metadata, '{settings}', CAST(:settings AS jsonb)) WHERE character_id = :id",
            ['settings' => json_encode(['bgl.enabled' => true, 'bgl.economy' => 'simulate', 'bgl.job' => 'smith']), 'id' => $this->lydia]
        );
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    /**
     * A sale that does not match the inventory, or names no known action, is refused and changes no gold.
     */
    public function testRefusesWhatDoesNotMatchTheInventory(): void
    {
        $refusal = fn (array $action, ?array $inventory = self::INVENTORY): ?string
            => $this->settle(9, $action + ['item' => null, 'count' => 1, 'reason' => null], $inventory)['refusal'];

        self::assertSame('unknown_item', $refusal(['name' => 'sell', 'item' => 'Dragon Bone']));
        self::assertSame('bad_count', $refusal(['name' => 'sell', 'item' => 'Iron Ingot', 'count' => 11]));
        self::assertSame('bad_count', $refusal(['name' => 'sell', 'item' => 'Iron Ingot', 'count' => '2']));
        self::assertSame('worthless', $refusal(['name' => 'sell', 'item' => 'Torn Note']));
        self::assertSame('no_inventory', $refusal(['name' => 'sell', 'item' => 'Iron Ingot'], null));
        self::assertSame('unknown_action', $refusal(['name' => 'steal']));
        self::assertNull($refusal(['name' => 'work'], null));
        self::assertSame(1, $this->database->count('core_bgl_ledger', "status = 'simulated'"));
        self::assertSame(30, (int) $this->database->connection->fetchOne('SELECT SUM(gold_delta) FROM core_bgl_ledger'));
    }

    /**
     * One sale may not pass bgl.trade.max_value, and the sales of one game day may not pass bgl.trade.max_per_day.
     */
    public function testTradeCaps(): void
    {
        $sell = fn (int $hour, string $item, int $count): array
            => $this->settle($hour, ['name' => 'sell', 'item' => $item, 'count' => $count, 'reason' => null], self::INVENTORY);

        // A diamond is worth 1000; sold at half, 2 bring 1000 (the cap) and 3 would bring 1500.
        self::assertSame('over_trade_cap', $sell(1, 'Flawless Diamond', 3)['refusal']);
        $diamonds = $sell(2, 'Flawless Diamond', 2);
        self::assertSame([null, 500, 1000, '0006851F'], [$diamonds['refusal'], $diamonds['unit_price'], $diamonds['gold_delta'], $diamonds['item_rid']]);
        self::assertSame(null, $sell(3, 'Ruby', 6)['refusal']);
        // 1000 + 900 sold today; 150 more would pass 2000.
        self::assertSame('over_daily_cap', $sell(4, 'Ruby', 1)['refusal']);
        // A game day later the earlier sales no longer count.
        self::assertNull($sell(27, 'Ruby', 1)['refusal']);
    }

    /**
     * Past bgl.anomaly.gold_delta in one game day a deal is refused as an anomaly, the NPC's trading is suspended
     * for a game day and the overview flags it.
     */
    public function testAnomalyGuardSuspendsTrading(): void
    {
        $this->database->connection->executeStatement(
            "INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('bgl.anomaly.gold_delta', '50', NOW())"
        );
        $work = fn (int $hour): ?string => $this->settle($hour, ['name' => 'work', 'item' => null, 'count' => null, 'reason' => null], null)['refusal'];

        self::assertNull($work(1));
        self::assertSame('anomaly', $work(2));
        self::assertSame('suspended', $work(10));
        $this->database->addLocation(10 * self::HOUR, 'Whiterun');
        self::assertTrue(BglManager::createDefault()->overview(self::PLAYTHROUGH)[0]['trading_suspended']);
        // A game day after the anomaly the NPC trades again, and the first shift has left the window.
        self::assertNull($work(27));
    }

    /**
     * The gold the NPC shows is the game's plus its simulated deals; without an inventory there is nothing to show.
     */
    public function testSimulatedGoldIsShown(): void
    {
        self::assertNull(BglEconomy::withSimulatedGold(null, 500));
        self::assertSame(540, BglEconomy::withSimulatedGold(['gold' => 40, 'items' => [], 'truncated' => false], 500)['gold']);
        self::assertSame(-3, BglEconomy::withSimulatedGold(['gold' => -3, 'items' => [], 'truncated' => false], 0)['gold']);
    }

    /**
     * Items sold in simulation are taken off the game's stacks, so the next run does not sell them again; the
     * equipped stack is kept, and a stack that runs out is dropped.
     */
    public function testSimulatedSalesLeaveTheInventory(): void
    {
        $inventory = ['gold' => 40, 'truncated' => false, 'items' => [
            ['name' => 'Amethyst', 'count' => 3, 'value' => 60, 'equipped' => false, 'rid' => 'FF000001'],
            ['name' => 'Ring', 'count' => 1, 'value' => 90, 'equipped' => true, 'rid' => 'FF000002'],
            ['name' => 'Sapphire', 'count' => 2, 'value' => 80, 'equipped' => false, 'rid' => 'FF000003'],
        ]];

        self::assertSame($inventory, BglEconomy::withoutSold($inventory, []));
        $left = BglEconomy::withoutSold($inventory, ['amethyst' => 2, 'sapphire' => 2]);
        self::assertSame([['Amethyst', 1], ['Ring', 1]], array_map(static fn (array $item): array => [$item['name'], $item['count']], $left['items']));
        self::assertSame(40, $left['gold'], 'the game gold is left as it is');
        self::assertSame([['Ring', 1]], array_map(static fn (array $item): array => [$item['name'], $item['count']],
            BglEconomy::withoutSold($inventory, ['amethyst' => 3, 'sapphire' => 2, 'ring' => 1])['items']), 'an equipped stack is never sold');
    }

    /**
     * The inventory keeps named stacks only, and the prompt lists what can be sold, the most valuable first.
     */
    public function testInventoryAndPromptLines(): void
    {
        self::assertNull(BglEconomy::inventory(['items' => []]));
        $inventory = BglEconomy::inventory(['gold' => -3, 'items' => [
            ['name' => ' Ruby ', 'count' => 2, 'value' => 300],
            ['name' => '', 'count' => 1, 'value' => 5],
            ['name' => 'Bread', 'count' => 0, 'value' => 2],
            ['name' => 'Helmet', 'count' => 1, 'value' => 60, 'equipped' => true],
            ['name' => 'Apple', 'count' => 4, 'value' => 3],
        ]]);
        self::assertSame(0, $inventory['gold']);
        self::assertSame(['- Ruby x2', '- Apple x4'], BglEconomy::promptLines($inventory));
    }

    /**
     * A purchase must name a merchant whose goods were read, an item it holds, a count it has and a price the NPC can pay;
     * the price is the base value times bgl.trade.buy_factor, rounded up, and the goods list puts what the orders ask for first.
     */
    public function testPurchasesFromMerchantsNearby(): void
    {
        $merchants = [self::merchant()];
        $buy = fn (array $action, array $list = [self::MERCHANT_ID], ?array $inventory = self::INVENTORY): array => $this->settle(9,
            $action + ['name' => 'buy', 'item' => 'Iron Ingot', 'count' => 3, 'from' => 'Adrianne Avenicci', 'reason' => 'order'],
            $inventory, array_values(array_filter($merchants, static fn (array $one): bool => in_array($one['character_id'], $list, true))));

        self::assertSame('merchant_not_here', $buy([], [])['refusal']);
        self::assertSame('merchant_not_here', $buy(['from' => 'Belethor'])['refusal']);
        self::assertSame('unknown_item', $buy(['item' => 'Daedric Sword'])['refusal']);
        self::assertSame('bad_count', $buy(['count' => 21])['refusal']);
        self::assertSame('no_inventory', $buy([], inventory: null)['refusal']);
        self::assertSame('no_funds', $buy(['item' => 'Steel Ingot', 'count' => 5])['refusal'], '5 x 12 gold is more than 50');

        $row = $buy(['from' => null]);
        self::assertSame(['simulated', 'merchant', self::MERCHANT_ID, 11, -33, '0005ACE4', 10],
            [$row['status'], $row['counterpart'], $row['merchant_character_id'], $row['unit_price'], $row['gold_delta'], $row['item_rid'], $row['item_count_before']]);
        self::assertSame('Lydia bought 3 Iron Ingot from Adrianne Avenicci for 33 gold.', BglEconomy::describe($row, 'Lydia', 'Adrianne Avenicci'));
        self::assertSame(-33, BglManager::createDefault()->journal(self::PLAYTHROUGH, $this->lydia, 5)[0]['gold_delta']);

        $lines = (new BglEconomy())->goodsLines(self::merchant(), ['Buy iron ingots from Adrianne Avenicci.']);
        self::assertSame('- Iron Ingot x20, 11 gold each', $lines[0], 'what the order asks for comes first');
        self::assertSame('- Steel Ingot x8, 12 gold each', $lines[1]);
    }

    /**
     * A sale that names a merchant here goes to that merchant: it must be open and have the gold.
     * A deal with a merchant waits for its shop hours, and in real mode the game moves the item into its container.
     */
    public function testSalesToMerchantsAndShopHours(): void
    {
        $open = ['hours' => ['start' => 8, 'end' => 20], 'buys_stolen' => false, 'buys_non_stolen' => true];
        $sell = fn (int $hour, array $terms = [], array $action = []): array => $this->settle($hour,
            $action + ['name' => 'sell', 'item' => 'Ruby', 'count' => 1, 'from' => 'Adrianne Avenicci', 'reason' => null],
            self::INVENTORY, [$terms + $open + self::merchant()]);

        $row = $sell(9);
        self::assertSame(['simulated', 'merchant', self::MERCHANT_ID, 150], [$row['status'], $row['counterpart'], $row['merchant_character_id'], $row['gold_delta']]);
        self::assertSame('Lydia sold 1 Ruby to Adrianne Avenicci for 150 gold.', BglEconomy::describe($row, 'Lydia', 'Adrianne Avenicci'));
        self::assertSame('merchant_closed', $sell(22)['refusal']);
        self::assertSame('merchant_closed', $sell(22, [], ['name' => 'buy', 'item' => 'Iron Ingot'])['refusal'], 'a purchase waits for the shop too');
        self::assertSame('merchant_no_funds', $sell(10, ['goods' => ['gold' => 100] + self::merchant()['goods']])['refusal']);
        self::assertNull($sell(11, ['buys_non_stolen' => false])['refusal'], 'the vendor flag reads false for ordinary merchants, so it is not checked');
        self::assertSame('merchant_not_here', $sell(12, [], ['from' => 'Belethor'])['refusal']);
        $market = $sell(13, [], ['from' => null]);
        self::assertSame(['simulated', 'market', null], [$market['status'], $market['counterpart'], $market['merchant_character_id'] ?? null],
            'without a merchant the sale goes to the market as before');

        self::assertTrue(BglEconomy::isOpen(null, 3));
        self::assertTrue(BglEconomy::isOpen(['start' => 0, 'end' => 24], 3), '0 to 24 is always open');
        self::assertFalse(BglEconomy::isOpen(['start' => 0, 'end' => 0], 3), '0 to 0 never opens');
        self::assertTrue(BglEconomy::isOpen(['start' => 20, 'end' => 4], 2), 'hours past midnight');
        self::assertFalse(BglEconomy::isOpen(['start' => 20, 'end' => 4], 12));
        self::assertFalse(BglEconomy::isOpen(['start' => 8, 'end' => 20], 20), 'the end hour is closed');
        self::assertSame(['hours' => ['start' => 8, 'end' => 20], 'buys_stolen' => true, 'buys_non_stolen' => false],
            BglEconomy::vendorTerms(['hours' => ['start' => 8, 'end' => 20], 'buys_stolen' => true, 'buys_non_stolen' => false]));
        self::assertSame(['hours' => null, 'buys_stolen' => false, 'buys_non_stolen' => true], BglEconomy::vendorTerms(['hours' => ['start' => 30]]));

        $calls = [];
        $economy = new BglEconomy(callGame: static function (string $method, array $params) use (&$calls): array {
            $calls[] = $params;
            return ['gold' => 200, 'merchant_gold' => 750];
        });
        $real = $economy->settle(self::PLAYTHROUGH, $this->lydia, 33 * self::HOUR, null,
            ['name' => 'sell', 'item' => 'Ruby', 'count' => 1, 'from' => 'Adrianne Avenicci', 'reason' => null], self::INVENTORY,
            [$open + self::merchant()], true);
        self::assertSame('proposed', $real['status']);
        $lydia = ['plugin' => 'skyrim.esm', 'refid' => '000A2C94'];
        self::assertSame('proposed', $economy->execute($real, $lydia)['status'], 'a sale to a merchant waits for the merchant actor');
        self::assertSame('executed', $economy->execute($real, $lydia, self::merchant()['actor'])['status']);
        self::assertSame(['transfer_id' => "ledger-{$real['id']}", 'actor' => $lydia, 'merchant' => self::merchant()['actor'],
            'give' => ['item' => ['rid' => '0006851E'], 'count' => 1], 'take' => null, 'gold' => 150], $calls[0]);
    }

    /**
     * A deal with a merchant CHIM knows is written to the context as bgl.trade once it happened (simulated, or carried
     * out by the game), with the NPC and the merchant as its only characters, so nobody else has it in their history.
     */
    public function testTradesWithMerchantsReachTheContextOfBothOnly(): void
    {
        $belethor = $this->database->addNpc('Belethor');
        $nazeem = $this->database->addNpc('Nazeem');
        $merchant = ['character_id' => $belethor, 'name' => 'Belethor'] + self::merchant();
        $calls = 0;
        $economy = new BglEconomy(callGame: static function () use (&$calls): array {
            $calls++;
            return ['gold' => 200, 'merchant_gold' => 750];
        });
        $sale = ['name' => 'sell', 'item' => 'Ruby', 'count' => 1, 'from' => 'Belethor', 'reason' => null];

        $simulated = $economy->settle(self::PLAYTHROUGH, $this->lydia, 9 * self::HOUR, null, $sale, self::INVENTORY, [$merchant]);
        self::assertSame('simulated', $simulated['status']);
        BglEconomy::recordTrade($simulated, 9 * self::HOUR, 5, null);
        $market = $economy->settle(self::PLAYTHROUGH, $this->lydia, 10 * self::HOUR, null, ['from' => null] + $sale, self::INVENTORY, [$merchant]);
        BglEconomy::recordTrade($market, 10 * self::HOUR, 0, null);
        $real = $economy->settle(self::PLAYTHROUGH, $this->lydia, 11 * self::HOUR, null,
            ['name' => 'buy', 'item' => 'Iron Ingot', 'count' => 2] + $sale, self::INVENTORY, [$merchant], true);
        BglEconomy::recordTrade($real, 11 * self::HOUR, 0, null);
        self::assertSame(1, $this->trades(), 'only the simulated merchant deal so far: no market sale, nothing proposed');
        self::assertSame('executed', $economy->execute($real, ['plugin' => 'skyrim.esm', 'refid' => '000A2C94'], $merchant['actor'])['status']);
        self::assertSame(1, $calls);
        self::assertSame(2, $this->trades());

        $seen = static fn (int $characterId): array => array_map(
            static fn (ContextEvent $event): string => $event->getPayload()['text'],
            ContextEvent::findHappened(self::PLAYTHROUGH, 99 * self::HOUR, 0, null, 10, ['bgl.trade'], $characterId)
        );
        $expected = ['Lydia bought 2 Iron Ingot from Belethor for 22 gold.', 'Lydia sold 1 Ruby to Belethor for 150 gold.'];
        self::assertSame($expected, $seen($this->lydia));
        self::assertSame($expected, $seen($belethor));
        self::assertSame([], $seen($nazeem), 'nobody else has the deal');
        $event = $this->database->connection->fetchAssociative(
            "SELECT characters_present, party, payload FROM core_context_event WHERE event_type = 'bgl.trade' ORDER BY id LIMIT 1"
        );
        self::assertEquals([['character_id' => $this->lydia, 'role' => 'seller'], ['character_id' => $belethor, 'role' => 'buyer']],
            json_decode($event['characters_present'], true));
        self::assertSame([], json_decode($event['party'], true));
        self::assertEquals(['action' => 'sell', 'item' => 'Ruby', 'count' => 1, 'gold' => 150, 'ledger_id' => (int) $simulated['id']],
            array_diff_key(json_decode($event['payload'], true), ['text' => true]));
    }

    /**
     * Counts the bgl.trade events stored.
     */
    private function trades(): int
    {
        return (int) $this->database->connection->fetchOne("SELECT COUNT(*) FROM core_context_event WHERE event_type = 'bgl.trade'");
    }

    /**
     * A miner's shift brings back its bgl.job_item, found in the game by name, instead of gold; the game creates the
     * items in a "produce" transfer. Without a known item the shift is paid in gold, as a service is.
     */
    public function testMinersBringBackTheirItem(): void
    {
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET metadata = jsonb_set(metadata, '{settings}', CAST(:settings AS jsonb)) WHERE character_id = :id",
            ['settings' => json_encode(['bgl.enabled' => true, 'bgl.economy' => 'real', 'bgl.job' => 'miner', 'bgl.job_item' => 'iron ore']),
                'id' => $this->lydia]
        );
        $calls = [];
        $economy = new BglEconomy(random: static fn (int $min, int $max): int => $max, callGame: static function (string $method, array $params) use (&$calls): array {
            $calls[] = [$method, $params];
            return $method === BglEconomy::ITEM_FIND_METHOD
                ? ['items' => [['rid' => '00071CF3', 'plugin' => 'skyrim.esm', 'baseid' => '00071CF3', 'name' => 'Iron Ore', 'value' => 7, 'type' => 'MISC']]]
                : ['gold' => 50, 'item_count' => 5];
        });
        $product = $economy->findItem('iron ore');
        self::assertSame(['rid' => '00071CF3', 'name' => 'Iron Ore', 'value' => 7], $product);
        self::assertSame([BglEconomy::ITEM_FIND_METHOD, ['name' => 'iron ore', 'limit' => 1]], $calls[0]);

        $work = ['name' => 'work', 'item' => null, 'count' => 1, 'from' => null, 'reason' => null];
        $row = $economy->settle(self::PLAYTHROUGH, $this->lydia, 9 * self::HOUR, null, $work, self::INVENTORY, [], true, $product);
        self::assertSame(['proposed', 'Iron Ore', 5, 0], [$row['status'], $row['item_name'], $row['count'], $row['gold_delta']]);
        self::assertSame('Lydia worked a shift and brought back 5 Iron Ore (waiting for the game).', BglEconomy::describe($row, 'Lydia'));
        $lydia = ['plugin' => 'skyrim.esm', 'refid' => '000A2C94'];
        self::assertSame('executed', $economy->execute($row, $lydia)['status']);
        self::assertSame(['give' => null, 'take' => null, 'gold' => 0, 'produce' => ['item' => ['rid' => '00071CF3'], 'count' => 5]],
            array_intersect_key($calls[1][1], ['give' => 0, 'take' => 0, 'gold' => 0, 'produce' => 0]));

        $paid = $economy->settle(self::PLAYTHROUGH, $this->lydia, 10 * self::HOUR, null, $work, self::INVENTORY, [], false);
        self::assertSame([null, 24], [$paid['item_name'], $paid['gold_delta']], 'without a known item the shift is paid');
        self::assertNull($economy->findItem(''), 'an empty name is not looked up');
    }

    /**
     * A sale of several items is read from "items" and splits into one deal per item; each deal is checked against what
     * the ones before it left, so the merchant's gold runs out and an item named twice is sold once.
     */
    public function testSaleOfSeveralItems(): void
    {
        $action = BglEconomy::parseAction(['name' => 'sell', 'from' => 'Adrianne Avenicci', 'reason' => 'the gems', 'items' => [
            ['item' => 'Ruby', 'count' => 3], ['item' => 'Flawless Diamond', 'count' => 1], ['item' => 'ruby', 'count' => 2], 'Iron Ingot']]);
        self::assertSame(['Ruby', 3], [$action['item'], $action['count']], 'the first item stands for the action');
        self::assertNull(BglEconomy::parseAction(['name' => 'work', 'items' => [['item' => 'Ruby']]])['items'] ?? null);
        $lines = BglEconomy::lines($action);
        self::assertSame([['Ruby', 3], ['Flawless Diamond', 1], ['Iron Ingot', 1]],
            array_map(static fn (array $line): array => [$line['item'], $line['count']], $lines));
        self::assertSame('Adrianne Avenicci', $lines[1]['from']);
        self::assertArrayNotHasKey('items', $lines[0]);

        $inventory = self::INVENTORY;
        $merchants = [['hours' => null, 'buys_stolen' => false, 'buys_non_stolen' => true] + self::merchant()];
        $rows = [];
        foreach ($lines as $index => $line) {
            $rows[] = $row = $this->settle(9 + $index, $line, $inventory, $merchants);
            [$inventory, $merchants] = BglEconomy::afterDeal($row, $inventory, $merchants);
        }
        self::assertSame([['simulated', null, 450], ['refused', 'merchant_no_funds', 0], ['simulated', null, 3]],
            array_map(static fn (array $row): array => [$row['status'], $row['refusal'], $row['gold_delta']], $rows));
        self::assertSame([447, 503, 7], [$merchants[0]['goods']['gold'], $inventory['gold'], $inventory['items'][2]['count']],
            'the gold moved and the sold rubies are gone');
        self::assertSame(9, $inventory['items'][0]['count']);
    }

    /**
     * In real mode an accepted deal is proposed and the game moves it: done, refused, uncertain or postponed; a pending
     * deal is sent again with the same transfer id and expires after PENDING_MAX_HOURS game hours.
     */
    public function testRealDealsGoThroughTheGame(): void
    {
        $calls = [];
        $answers = [];
        $game = static function (string $method, array $params, int $timeout) use (&$calls, &$answers): array {
            $calls[] = [$method, $params];
            $answer = array_shift($answers);
            if ($answer instanceof \Throwable) {
                throw $answer;
            }
            return $answer ?? ['gold' => 17];
        };
        $economy = new BglEconomy(random: static fn (int $min, int $max): int => 30, callGame: $game);
        $settle = fn (array $action, int $hour = 9): array => $economy->settle(self::PLAYTHROUGH, $this->lydia, $hour * self::HOUR, null,
            $action + ['item' => null, 'count' => 1, 'from' => null, 'reason' => null], self::INVENTORY, [self::merchant()], true);
        $lydia = ['plugin' => 'skyrim.esm', 'refid' => '000A2C94'];
        $merchant = self::merchant()['actor'];

        $buy = $settle(['name' => 'buy', 'item' => 'Iron Ingot', 'count' => 2]);
        self::assertSame('proposed', $buy['status']);
        self::assertSame(-22, BglLedger::unappliedGold(self::PLAYTHROUGH, $this->lydia), 'a pending deal is not in the game yet');
        BglEconomy::noteOrder((int) $buy['id'], 7);
        $buy['transfer'] = ['order' => 7];
        $done = $economy->execute($buy, $lydia, $merchant);
        self::assertSame([BglEconomy::TRANSFER_METHOD, [
            'transfer_id' => "ledger-{$buy['id']}", 'actor' => $lydia, 'merchant' => $merchant, 'give' => null,
            'take' => ['item' => ['rid' => '0005ACE4'], 'count' => 2], 'gold' => -22,
        ]], $calls[0]);
        self::assertSame('executed', $done['status']);
        self::assertSame(['order' => 7, 'result' => ['gold' => 17]], $this->ledger((int) $buy['id'])['transfer']);
        self::assertSame(0, BglLedger::unappliedGold(self::PLAYTHROUGH, $this->lydia));
        self::assertSame([], BglTask::findPendingManualRuns(self::PLAYTHROUGH), 'no extra run follows a carried-out deal');
        $this->database->connection->executeStatement("UPDATE core_bgl_task SET state = 'done' WHERE kind = 'manual_run'");

        $work = $settle(['name' => 'work']);
        $answers = [new GameCallFailedException('busy', 'menu open')];
        self::assertSame('proposed', $economy->execute($work, $lydia)['status'], 'busy only postpones');
        self::assertSame(['transfer_id' => "ledger-{$work['id']}", 'actor' => $lydia, 'merchant' => null, 'give' => null, 'take' => null, 'gold' => 30], $calls[1][1]);
        $answers = [new GameTimeoutException('paused')];
        self::assertSame('proposed', $economy->execute($work, $lydia)['status'], 'no answer: asked again later');
        $answers = [new GameCallFailedException('uncertain', 'could not check')];
        self::assertSame('uncertain', $economy->execute($work, $lydia)['status']);
        self::assertSame([], BglTask::findPendingManualRuns(self::PLAYTHROUGH), 'nor any other deal');
        self::assertSame('uncertain', $economy->execute($this->ledger((int) $work['id']), $lydia)['status'], 'never sent again');

        $sell = $settle(['name' => 'sell', 'item' => 'Ruby', 'count' => 1]);
        $answers = [new GameCallFailedException('no_item', 'gone')];
        $failed = $economy->execute($sell, $lydia);
        self::assertSame(['failed', 'no_item'], [$failed['status'], $failed['refusal']]);
        self::assertSame("Lydia wanted to sell 1 Ruby, but the deal fell through.", BglEconomy::describe($this->ledger((int) $sell['id']), 'Lydia'));

        // A pending deal is retried by bgl-track and given up after PENDING_MAX_HOURS game hours.
        $pending = $settle(['name' => 'sell', 'item' => 'Iron Ingot', 'count' => 1], 10);
        $answers = [new GameNotConnectedException('away')];
        self::assertSame(['sent' => 0, 'expired' => 0], $economy->retryPending(self::PLAYTHROUGH, 11 * self::HOUR));
        self::assertSame(['sent' => 0, 'expired' => 1], $economy->retryPending(self::PLAYTHROUGH, 17 * self::HOUR));
        self::assertSame(['failed', 'expired'], [$this->ledger((int) $pending['id'])['status'], $this->ledger((int) $pending['id'])['refusal']]);
    }

    /**
     * Adrianne Avenicci as a merchant whose goods were read, with her actor registered.
     *
     * @return array{character_id: int, name: string, actor: array{plugin: string, refid: string}, goods: array<string, mixed>}
     */
    private static function merchant(): array
    {
        return ['character_id' => self::MERCHANT_ID, 'name' => 'Adrianne Avenicci', 'actor' => ['plugin' => 'skyrim.esm', 'refid' => '0001A67C'],
            'goods' => ['gold' => 900, 'truncated' => false, 'items' => [
                ['name' => 'Steel Ingot', 'rid' => '0005ACE5', 'count' => 8, 'value' => 8, 'equipped' => false, 'type' => 'MISC'],
                ['name' => 'Iron Ingot', 'rid' => '0005ACE4', 'count' => 20, 'value' => 7, 'equipped' => false, 'type' => 'MISC'],
                ['name' => 'Leather Strips', 'rid' => '000800E4', 'count' => 30, 'value' => 3, 'equipped' => false, 'type' => 'MISC'],
            ]]];
    }

    /**
     * Reads one ledger row as the DAO returns it.
     *
     * @return array<string, mixed>
     */
    private function ledger(int $id): array
    {
        $rows = array_values(array_filter(BglLedger::findRecent(self::PLAYTHROUGH, $this->lydia, 50), static fn (array $row): bool => $row['id'] === $id));

        return $rows[0];
    }

    /**
     * Settles one action of Lydia at a game hour, with work always earning 30 gold.
     *
     * @param array<string, mixed> $action
     * @param array<string, mixed>|null $inventory
     * @return array<string, mixed>
     */
    private function settle(int $hour, array $action, ?array $inventory, array $merchants = []): array
    {
        return (new BglEconomy(random: static fn (int $min, int $max): int => 30))
            ->settle(self::PLAYTHROUGH, $this->lydia, $hour * self::HOUR, null, $action, $inventory, $merchants);
    }
}
