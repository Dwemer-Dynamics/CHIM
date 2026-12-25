<?php

/**
 * Checks the work, sales and purchases Background Life NPCs propose, writes each one to the ledger and, in real mode, has the game carry it out.
 *
 * The model never sets a number it cannot know: it names an action, and for
 * a sale an item from the inventory the game read and a count, for a purchase
 * an item a merchant nearby really holds and a count. The server decides the
 * rest. Work earns gold drawn from the NPC's job (BglJobs); a sale goes to a
 * merchant here that the model names ("from"), paid from that merchant's gold,
 * or else to the market of the NPC's place, at the item's base value times
 * bgl.trade.sell_factor; a purchase costs the item's base value times
 * bgl.trade.buy_factor, rounded up. A deal with a merchant needs the shop open
 * at the game hour of the run (the vendor hours bgl.merchant.get answers). Every proposal is written to
 * core_bgl_ledger; with bgl.economy = simulate an accepted one is simulated,
 * with real it is proposed and execute() asks the game to move the gold and
 * items (bgl.transfer) once the run is stored. Refusals of the server:
 *
 * - no_inventory: the game could not be read, so a sale or purchase cannot be checked (work needs no inventory);
 * - no_job: the NPC has no job to work at;
 * - unknown_item, equipped, bad_count, worthless: the sale or purchase does not match the goods;
 * - merchant_not_here: the deal names no merchant whose goods were read near the NPC;
 * - merchant_closed: the merchant's shop is closed at this game hour;
 * - merchant_no_funds: the merchant has less gold than the sale pays;
 * - no_funds: the NPC has less gold than the purchase costs;
 * - over_trade_cap: one deal is worth more than bgl.trade.max_value;
 * - over_daily_cap: the NPC's trade of the last game day would pass bgl.trade.max_per_day;
 * - anomaly: the NPC's gold would change by more than bgl.anomaly.gold_delta in one game day;
 *   the UI then shows its trading as suspended;
 * - suspended: an anomaly was refused in the last game day, so every deal waits until that day has passed;
 * - unknown_action: the model named an action that does not exist.
 *
 * A real deal the game refuses becomes failed with the game's code; one whose
 * outcome the game could not prove becomes uncertain and is never sent again.
 * One the game could not be asked for stays proposed, and retryPending() asks
 * again on each bgl-track pass until PENDING_MAX_HOURS game hours have passed.
 * The game remembers each transfer id, so a repeated call never moves twice.
 *
 * A purchase or sale with a merchant that is simulated or carried out is also
 * written to the context as bgl.trade (recordTrade()), with the NPC and the
 * merchant as its only characters, so only those two have it in their history.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Core\Entities\System\BglLedger;
use Chim\Core\Entities\System\BglPosition;
use Chim\Core\Entities\System\BglRun;
use Chim\Core\Entities\System\BglMerchant;
use Chim\Core\Entities\System\BglTask;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcActor;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\PluginManager\CoreEvents;
use Closure;
use DateTimeImmutable;
use DateTimeZone;

final class BglEconomy
{
    // The most inventory lines a prompt shows: the most valuable stacks that can be sold.
    public const PROMPT_ITEMS = 30;
    // The most goods of one merchant a prompt shows.
    public const PROMPT_GOODS = 25;
    public const MAX_REASON = 300;
    public const DAY_GAMETS = 24 * BglPositionResolver::GAMETS_PER_HOUR;
    public const ACTIONS = ['work', 'sell', 'buy'];

    /** At most this many items are sold or bought in one run, each as its own deal. */
    public const MAX_ITEMS = 6;
    public const TRANSFER_METHOD = 'bgl.transfer';
    public const MERCHANT_METHOD = 'bgl.merchant.get';
    // Finds the game's items by their exact name, for what a miner or farmer brings back (bgl.job_item).
    public const ITEM_FIND_METHOD = 'bgl.item.find';
    // Most units one purchase may take; the game refuses more.
    public const MAX_BUY_COUNT = 100;
    // A real deal the game could not be asked for is given up after this many game hours.
    public const PENDING_MAX_HOURS = 6;
    // Game refusals that only mean "not now": the deal stays proposed and is sent again.
    // busy also covers the game's rolling transfer budget; session_mismatch a load that changed during the call.
    public const RETRY_CODES = ['busy', 'not_in_game', 'session_mismatch'];
    private const GAME_TIMEOUT_MS = 5000;
    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';

    /** @var Closure(int, int): int */
    private readonly Closure $random;

    /**
     * Uses the given settings, random draw and game call, or else the application's.
     *
     * @param (Closure(int, int): int)|null $random Draws a whole number between its two bounds, both included.
     * @param (Closure(string, array<string, mixed>, int): array<string, mixed>)|null $callGame
     */
    public function __construct(
        private readonly ConfigManager $config = new ConfigManager(),
        ?Closure $random = null,
        private readonly ?Closure $callGame = null,
    ) {
        $this->random = $random ?? static fn (int $min, int $max): int => random_int($min, $max);
    }

    /**
     * Returns an inventory the game answered in the shape the economy uses, or null when it is not usable.
     *
     * Items keep name, rid, plugin (the file that owns the object, lower-cased; empty when unknown), count, value,
     * equipped and type; nameless items and empty stacks are left out.
     *
     * @return array{gold: int, items: list<array{name: string, rid: string, plugin: string, count: int, value: int, equipped: bool, type: string}>,
     *     truncated: bool}|null
     */
    public static function inventory(mixed $answer): ?array
    {
        if (!is_array($answer) || !is_array($answer['items'] ?? null) || !is_int($answer['gold'] ?? null)) {
            return null;
        }
        $items = [];
        foreach ($answer['items'] as $item) {
            $name = is_array($item) && is_string($item['name'] ?? null) ? trim($item['name']) : '';
            $count = is_array($item) && is_int($item['count'] ?? null) ? $item['count'] : 0;
            if ($name === '' || $count <= 0) {
                continue;
            }
            $items[] = [
                'name' => $name,
                'rid' => is_string($item['rid'] ?? null) ? $item['rid'] : '',
                'plugin' => is_string($item['plugin'] ?? null) ? strtolower(trim($item['plugin'])) : '',
                'count' => $count,
                'value' => is_int($item['value'] ?? null) ? max(0, $item['value']) : 0,
                'equipped' => ($item['equipped'] ?? false) === true,
                'type' => is_string($item['type'] ?? null) ? $item['type'] : '',
            ];
        }

        return ['gold' => max(0, $answer['gold']), 'items' => $items, 'truncated' => ($answer['truncated'] ?? false) === true];
    }

    /**
     * Returns the inventory lines a prompt shows: stacks that can be sold, the most valuable first.
     *
     * @param array{items: list<array<string, mixed>>} $inventory
     * @return list<string>
     */
    public static function promptLines(array $inventory): array
    {
        $items = array_values(array_filter($inventory['items'], static fn (array $item): bool => !$item['equipped'] && $item['value'] > 0));
        usort($items, static fn (array $a, array $b): int => [$b['value'], $a['name']] <=> [$a['value'], $b['name']]);

        return array_map(
            static fn (array $item): string => "- {$item['name']} x{$item['count']}",
            array_slice($items, 0, self::PROMPT_ITEMS)
        );
    }

    /**
     * Returns the goods lines of one merchant for a prompt, with the price the NPC would pay for one.
     *
     * Goods whose name shares a word with the given texts (the NPC's open orders) come first, so an order to buy
     * iron ingots shows them even at a large merchant; the rest follow, the most valuable first.
     *
     * A good without a known count (an older catalog row) is shown without one.
     *
     * @param array{goods: array{items: list<array<string, mixed>>}} $merchant
     * @param list<string> $texts
     * @return list<string>
     */
    public function goodsLines(array $merchant, array $texts, int $limit = self::PROMPT_GOODS): array
    {
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower(implode(' ', $texts)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_filter($words, static fn (string $word): bool => mb_strlen($word) >= 4);
        $items = array_values(array_filter($merchant['goods']['items'], static fn (array $item): bool => ($item['value'] ?? 0) > 0));
        // The more order words a name holds, the earlier it comes: "iron ingots" puts Iron Ingot before Steel Ingot.
        $wanted = static function (array $item) use ($words): int {
            $name = mb_strtolower($item['name']);
            $matches = 0;
            foreach ($words as $word) {
                // A plural in the order ("ingots") still matches the singular name ("Iron Ingot").
                $matches += str_contains($name, rtrim($word, 's')) ? 1 : 0;
            }
            return -$matches;
        };
        usort($items, static fn (array $a, array $b): int => [$wanted($a), $b['value'], $a['name']] <=> [$wanted($b), $a['value'], $b['name']]);

        return array_map(
            fn (array $item): string => "- {$item['name']}" . (($item['count'] ?? null) === null ? '' : " x{$item['count']}")
                . ", {$this->buyPrice($item['value'])} gold each",
            array_slice($items, 0, $limit)
        );
    }

    /**
     * Reads the action of an answer: null when there is none, else its name, item, count, merchant and reason as given.
     *
     * @return array{name: string, item: ?string, count: mixed, from: ?string, reason: ?string}|null
     */
    public static function parseAction(mixed $action): ?array
    {
        if (!is_array($action) || !is_string($action['name'] ?? null) || trim($action['name']) === '') {
            return null;
        }
        $name = mb_strtolower(trim($action['name']));
        if ($name === 'none') {
            return null;
        }
        $item = is_string($action['item'] ?? null) && trim($action['item']) !== '' ? trim($action['item']) : null;
        $from = is_string($action['from'] ?? null) && trim($action['from']) !== '' ? mb_substr(trim($action['from']), 0, 120) : null;
        $reason = is_string($action['reason'] ?? null) && trim($action['reason']) !== ''
            ? mb_substr(trim($action['reason']), 0, self::MAX_REASON) : null;

        // A sale or purchase of several things names them in "items": [{"item": "...", "count": n}, ...].
        $items = [];
        foreach (is_array($action['items'] ?? null) ? array_values($action['items']) : [] as $line) {
            $named = is_array($line) && is_string($line['item'] ?? null) ? trim($line['item']) : (is_string($line) ? trim($line) : '');
            if ($named !== '' && count($items) < self::MAX_ITEMS) {
                $items[] = ['item' => mb_substr($named, 0, 200), 'count' => is_array($line) ? ($line['count'] ?? 1) : 1];
            }
        }
        if ($item === null && $items !== []) {
            $item = $items[0]['item'];
        }
        $parsed = ['name' => mb_substr($name, 0, 40), 'item' => $item === null ? null : mb_substr($item, 0, 200),
            'count' => $action['count'] ?? ($items[0]['count'] ?? 1), 'from' => $from, 'reason' => $reason];
        if ($items !== [] && in_array($parsed['name'], ['sell', 'buy'], true)) {
            $parsed['items'] = $items;
        }

        return $parsed;
    }

    /**
     * Splits an action into one action per item: a sale or purchase with "items" gives one each, in order and without the
     * same item twice; any other action stays as it is.
     *
     * @param array<string, mixed> $action A parsed action (see parseAction()).
     * @return list<array<string, mixed>>
     */
    public static function lines(array $action): array
    {
        if (!is_array($action['items'] ?? null) || $action['items'] === []) {
            return [$action];
        }
        $lines = [];
        $seen = [];
        foreach ($action['items'] as $line) {
            $key = mb_strtolower($line['item']);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $one = ['item' => $line['item'], 'count' => $line['count']] + $action;
                unset($one['items']);
                $lines[] = $one;
            }
        }

        return $lines;
    }

    /**
     * Returns the NPC's inventory and the merchants' goods as an accepted deal leaves them, so the next item of the same
     * run is checked against what is left: sold stacks come off, and the gold moves between the NPC and the merchant.
     *
     * @param array<string, mixed> $row A ledger row settle() wrote.
     * @param array{gold: int, items: list<array<string, mixed>>, truncated: bool}|null $inventory
     * @param list<array<string, mixed>> $merchants
     * @return array{0: ?array, 1: list<array<string, mixed>>}
     */
    public static function afterDeal(array $row, ?array $inventory, array $merchants): array
    {
        if (!in_array($row['status'], [BglLedger::SIMULATED, BglLedger::PROPOSED], true) || $inventory === null) {
            return [$inventory, $merchants];
        }
        if ($row['action'] === 'sell') {
            $inventory = self::withoutSold($inventory, [mb_strtolower((string) $row['item_name']) => (int) $row['count']]);
        }
        $inventory = self::withSimulatedGold($inventory, (int) $row['gold_delta']);
        foreach ($merchants as $index => $merchant) {
            if (($row['merchant_character_id'] ?? null) !== null && $merchant['character_id'] === (int) $row['merchant_character_id']) {
                $merchants[$index]['goods']['gold'] = max(0, (int) $merchant['goods']['gold'] - (int) $row['gold_delta']);
            }
        }

        return [$inventory, $merchants];
    }

    /**
     * Checks one proposed action and writes it to the ledger; returns the stored row with its id.
     *
     * Call it inside the run's save/load guard, so the sums it reads and the row it writes belong to the same timeline.
     * An accepted deal is simulated, or proposed when $real: execute() then sends it to the game.
     *
     * @param array{name: string, item: ?string, count: mixed, from?: ?string, reason: ?string} $action
     * @param array{gold: int, items: list<array<string, mixed>>, truncated: bool}|null $inventory
     * @param list<array{character_id: int, name: string, goods: array<string, mixed>}> $merchants The merchants whose goods were read near the NPC.
     * @param array{rid: string, name: string, value: int}|null $product What a miner or farmer brings back from a shift (findItem()).
     * @return array<string, mixed>
     */
    public function settle(string $playthroughId, int $characterId, int $gamets, ?int $runId, array $action, ?array $inventory,
        array $merchants = [], bool $real = false, ?array $product = null): array
    {
        $row = [
            'playthrough_id' => $playthroughId,
            'character_id' => $characterId,
            'gamets' => $gamets,
            'run_id' => $runId,
            'action' => in_array($action['name'], self::ACTIONS, true) ? $action['name'] : 'unknown',
            'status' => BglLedger::REFUSED,
            'counterpart' => 'market',
            'item_name' => $action['item'],
            'count' => is_int($action['count']) ? $action['count'] : null,
            'gold_before' => $inventory['gold'] ?? null,
            'reason' => $action['reason'],
            'gold_delta' => 0,
        ];
        $refusal = $this->check($row, $characterId, $inventory, $merchants, $action['from'] ?? null, BglNeeds::hour($gamets), $product);
        if ($refusal === null) {
            $day = BglLedger::sumSince($playthroughId, $characterId, $gamets - self::DAY_GAMETS);
            $value = in_array($row['action'], ['sell', 'buy'], true) ? $row['count'] * $row['unit_price'] : 0;
            if ($value > (int) $this->config->get(ConfigManager::BGL_TRADE_MAX_VALUE)) {
                $refusal = 'over_trade_cap';
            } elseif ($value > 0 && $day['trade'] + $value > (int) $this->config->get(ConfigManager::BGL_TRADE_MAX_PER_DAY)) {
                $refusal = 'over_daily_cap';
            } elseif (BglLedger::findSuspended($playthroughId, [$characterId], $gamets - self::DAY_GAMETS) !== []) {
                // Once stopped, the NPC's trading stays stopped for a game day after the anomaly.
                $refusal = 'suspended';
            } elseif (abs($day['gold'] + $row['proposed_delta']) > (int) $this->config->get(ConfigManager::BGL_ANOMALY_GOLD_DELTA)) {
                $refusal = 'anomaly';
            }
        }
        if ($refusal === null) {
            $row['status'] = $real ? BglLedger::PROPOSED : BglLedger::SIMULATED;
            $row['gold_delta'] = $row['proposed_delta'];
        }
        $row['refusal'] = $refusal;
        unset($row['proposed_delta']);
        $row['id'] = BglLedger::insert($row);

        return $row;
    }

    /**
     * Asks the game to carry out a proposed deal and stores the outcome; call it with nothing locked.
     *
     * A carried-out deal closes the standing order it was noted to fulfil. A save or load during the call leaves the
     * row as it is. When the game cannot be asked now (not connected, paused, busy) the row stays proposed.
     *
     * @param array<string, mixed> $row A ledger row with status proposed.
     * @param array{plugin: string, refid: string} $actor The NPC's actor.
     * @param array{plugin: string, refid: string}|null $merchant The merchant's actor, for a purchase or a sale to a merchant.
     * @return array<string, mixed> The row with its new status.
     */
    public function execute(array $row, array $actor, ?array $merchant = null): array
    {
        $withMerchant = ($row['counterpart'] ?? 'market') === 'merchant';
        if ($row['status'] !== BglLedger::PROPOSED || ($withMerchant && $merchant === null)) {
            return $row;
        }
        $line = $row['action'] === 'work' && ($row['item_rid'] ?? null) === null ? null
            : ['item' => ['rid' => (string) $row['item_rid']], 'count' => (int) $row['count']];
        $params = [
            'transfer_id' => "ledger-{$row['id']}",
            'actor' => self::actorParam($actor),
            // A sale to a merchant is paid from its container's gold and the item goes into that container.
            'merchant' => $withMerchant ? self::actorParam($merchant) : null,
            'give' => $row['action'] === 'sell' ? $line : null,
            'take' => $row['action'] === 'buy' ? $line : null,
            'gold' => (int) $row['gold_delta'],
        ];
        // A shift that brings back an item: the game creates it in the NPC's inventory.
        if ($row['action'] === 'work' && $line !== null) {
            $params['produce'] = $line;
        }
        // A deal is carried out only in the playthrough it was decided for, and in the load being played.
        $params = BglDrive::withLoadScope($params, is_string($row['playthrough_id'] ?? null) ? $row['playthrough_id'] : null);
        $capture = Playthrough::captureWorkerControl();
        $transfer = is_array($row['transfer'] ?? null) ? $row['transfer'] : [];
        try {
            $answer = $this->callGame(self::TRANSFER_METHOD, $params);
            $status = BglLedger::EXECUTED;
            $refusal = null;
            $transfer += ['result' => $answer];
        } catch (GameCallFailedException $exception) {
            if (in_array($exception->errorCode, self::RETRY_CODES, true)) {
                Logger::log(Logger::DEBUG, 'BglEconomy', "Deal {$row['id']} postponed: {$exception->getMessage()}");

                return $row;
            }
            $status = $exception->errorCode === 'uncertain' ? BglLedger::UNCERTAIN : BglLedger::FAILED;
            $refusal = $exception->errorCode;
        } catch (GameRpcException $exception) {
            // Not connected, paused or no answer in time: the game remembers the transfer id, so asking again is safe.
            Logger::log(Logger::DEBUG, 'BglEconomy', "Deal {$row['id']} postponed: {$exception->getMessage()}");

            return $row;
        }
        Playthrough::withCurrentWorkerCapture($capture, static function () use ($row, $status, $refusal, $transfer): void {
            if (!BglLedger::finish((int) $row['id'], $status, $refusal, $transfer === [] ? null : $transfer) || $status !== BglLedger::EXECUTED) {
                return;
            }
            if (is_int($transfer['order'] ?? null)) {
                BglTask::finishOrders((int) $row['character_id'], [$transfer['order']], BglTask::DONE);
            }
            // The deal happened when the game carried it out, which a retry may do hours after the run decided it.
            $moment = BglRun::findNewestMoment((string) $row['playthrough_id']);
            $late = $moment !== null && $moment['gamets'] >= (int) $row['gamets'];
            $place = BglPosition::findLatest((string) $row['playthrough_id'], [(int) $row['character_id']])[(int) $row['character_id']]['location_id'] ?? null;
            self::recordTrade(['status' => $status] + $row, $late ? $moment['gamets'] : (int) $row['gamets'], $late ? $moment['gametm'] : 0,
                $place === null ? null : (int) $place);
            // No run of its own follows a deal: the run that made it already decided, and one more seconds later only
            // repeated its thought (and tried to sell what was gone). The NPC goes on at its next period.
        });
        if ($status !== BglLedger::EXECUTED) {
            Logger::log($status === BglLedger::UNCERTAIN ? Logger::ERROR : Logger::INFO, 'BglEconomy', "Deal {$row['id']} {$status}: {$refusal}");
        }

        return ['status' => $status, 'refusal' => $refusal, 'transfer' => $transfer] + $row;
    }

    /**
     * Sends again the real deals the game could not be asked for, and gives up those older than PENDING_MAX_HOURS.
     *
     * @return array{sent: int, expired: int}
     */
    public function retryPending(string $playthroughId, int $now): array
    {
        $done = ['sent' => 0, 'expired' => 0];
        foreach (BglLedger::findProposed($playthroughId) as $row) {
            if ($now - (int) $row['gamets'] > self::PENDING_MAX_HOURS * BglPositionResolver::GAMETS_PER_HOUR) {
                $capture = Playthrough::captureWorkerControl();
                Playthrough::withCurrentWorkerCapture($capture, static fn (): bool => BglLedger::finish((int) $row['id'], BglLedger::FAILED, 'expired', null));
                $done['expired']++;
                continue;
            }
            $actor = self::firstActor((int) $row['character_id']);
            $merchant = $row['merchant_character_id'] === null ? null : self::firstActor((int) $row['merchant_character_id']);
            if ($actor !== null && $this->execute($row, $actor, $merchant)['status'] !== BglLedger::PROPOSED) {
                $done['sent']++;
            }
        }

        return $done;
    }

    /**
     * Notes the standing order a proposed deal fulfils, so it closes when the game carries the deal out.
     */
    public static function noteOrder(int $ledgerId, int $orderId): void
    {
        BglLedger::noteOrder($ledgerId, $orderId);
    }

    /**
     * Finds the item the game knows by this exact name, for what a job brings back; null when the game knows none or cannot say now.
     *
     * Only items the game can create plainly (bgl.transfer "produce") are listed; the first one is taken.
     *
     * @return array{rid: string, name: string, value: int}|null
     */
    public function findItem(string $name, bool $throw = false): ?array
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        try {
            $answer = $this->callGame(self::ITEM_FIND_METHOD, ['name' => $name, 'limit' => 1]);
        } catch (GameRpcException $exception) {
            if ($throw) {
                throw $exception;
            }
            Logger::log(Logger::DEBUG, 'BglEconomy', "The item '{$name}' could not be looked up: {$exception->getMessage()}");

            return null;
        }
        $item = is_array($answer['items'] ?? null) ? ($answer['items'][0] ?? null) : null;
        if (!is_array($item) || !is_string($item['rid'] ?? null) || $item['rid'] === '') {
            return null;
        }

        return ['rid' => $item['rid'], 'name' => is_string($item['name'] ?? null) && $item['name'] !== '' ? $item['name'] : $name,
            'value' => is_int($item['value'] ?? null) ? max(0, $item['value']) : 0];
    }

    /**
     * Reads the goods of the merchants among the given NPCs; NPCs that are not merchants, or that the game cannot read, are left out.
     *
     * Each merchant also carries its vendor terms (see vendorTerms()). An NPC the game answers not_a_merchant for is
     * removed from the playthrough's merchant catalog: the game no longer treats it as one (a vendor faction left, or
     * one that never opens). Merchants the game did not list or could not read stay.
     *
     * @param list<array{character_id: int, name: string}> $people
     * @return list<array{character_id: int, name: string, actor: array{plugin: string, refid: string}, goods: array<string, mixed>,
     *     hours: ?array{start: int, end: int}, buys_stolen: bool, buys_non_stolen: bool}>
     */
    public function readMerchants(string $playthroughId, array $people): array
    {
        $merchants = [];
        foreach ($people as $person) {
            $actor = self::firstActor($person['character_id']);
            if ($actor === null) {
                continue;
            }
            try {
                $answer = $this->callGame(self::MERCHANT_METHOD, ['actor' => self::actorParam($actor)]);
                $goods = self::inventory($answer);
            } catch (GameRpcException $exception) {
                if (!$exception instanceof GameCallFailedException) {
                    // The game is away: no other merchant can be read now either.
                    break;
                }
                if ($exception->errorCode === 'not_a_merchant') {
                    // The catalog is auxiliary: its failure never stops the reads of the other merchants.
                    try {
                        BglMerchant::forget($playthroughId, strtolower($actor['plugin']), strtoupper($actor['refid']));
                    } catch (\Throwable $forgetFailure) {
                        Logger::log(Logger::INFO, 'BglEconomy', "The merchant catalog was not updated: {$forgetFailure->getMessage()}");
                    }
                }
                continue;
            }
            if ($goods !== null) {
                $merchants[] = ['character_id' => $person['character_id'], 'name' => $person['name'], 'actor' => $actor, 'goods' => $goods]
                    + self::vendorTerms($answer);
            }
        }

        return $merchants;
    }

    /**
     * Returns the inventory without the items already sold in simulation or waiting for the game.
     *
     * Simulated and pending sales leave the game's inventory as it was, so a later run would see the same stacks again and
     * could sell them twice. The sold counts are taken off the stacks here (unequipped ones first, in order),
     * and a stack that runs out is dropped. The gold is left as the game has it.
     *
     * @param array{gold: int, items: list<array<string, mixed>>, truncated: bool}|null $inventory
     * @param array<string, int> $sold Sales the game does not show yet, by lower-cased item name.
     * @return array{gold: int, items: list<array<string, mixed>>, truncated: bool}|null
     */
    public static function withoutSold(?array $inventory, array $sold): ?array
    {
        if ($inventory === null || $sold === []) {
            return $inventory;
        }
        $left = $sold;
        $items = [];
        foreach ($inventory['items'] as $item) {
            $name = mb_strtolower((string) $item['name']);
            $take = min($left[$name] ?? 0, (int) $item['count']);
            if ($take > 0 && !$item['equipped']) {
                $left[$name] -= $take;
                $item['count'] = (int) $item['count'] - $take;
            }
            if ($item['count'] > 0) {
                $items[] = $item;
            }
        }

        return ['gold' => $inventory['gold'], 'items' => $items, 'truncated' => $inventory['truncated']];
    }

    /**
     * Returns the inventory with the gold of the deals the game does not show yet: simulated and pending ones.
     *
     * @param array{gold: int, items: list<array<string, mixed>>, truncated: bool}|null $inventory
     * @return array{gold: int, items: list<array<string, mixed>>, truncated: bool}|null
     */
    public static function withSimulatedGold(?array $inventory, int $simulatedGold): ?array
    {
        if ($inventory === null || $simulatedGold === 0) {
            return $inventory;
        }
        $inventory['gold'] = max(0, $inventory['gold'] + $simulatedGold);

        return $inventory;
    }

    /**
     * Fills the server's numbers into a row and returns why it cannot be done, or null when it matches the game.
     *
     * @param array<string, mixed> $row
     * @param array{gold: int, items: list<array<string, mixed>>, truncated: bool}|null $inventory
     * @param list<array{character_id: int, name: string, goods: array<string, mixed>}> $merchants
     */
    private function check(array &$row, int $characterId, ?array $inventory, array $merchants, ?string $from, int $hour,
        ?array $product = null): ?string
    {
        $row['proposed_delta'] = 0;
        if ($row['action'] === 'unknown') {
            return 'unknown_action';
        }
        if ($row['action'] === 'work') {
            $job = BglJobs::find((string) $this->config->getForCharacter(ConfigManager::BGL_JOB, $characterId));
            if ($job === null) {
                return 'no_job';
            }
            $row['item_name'] = null;
            $row['count'] = null;
            // A miner or farmer brings back its item (no gold); without a known item the shift earns gold like any job.
            if ($job['produces'] !== null && $product !== null) {
                $row['item_name'] = $product['name'];
                $row['item_rid'] = $product['rid'];
                $row['unit_price'] = $product['value'];
                $row['count'] = ($this->random)($job['produces'][0], $job['produces'][1]);

                return null;
            }
            $row['proposed_delta'] = ($this->random)($job['min'], $job['max']);

            return null;
        }

        if ($inventory === null) {
            return 'no_inventory';
        }
        if ($row['action'] === 'buy') {
            return $this->checkPurchase($row, $inventory, $merchants, $from, $hour);
        }
        // A sale names its merchant; without one it goes to the market of the place, as before merchants could buy.
        $buyer = null;
        if ($from !== null) {
            $buyer = array_values(array_filter($merchants, static fn (array $merchant): bool => mb_strtolower($merchant['name']) === mb_strtolower($from)))[0] ?? null;
            if ($buyer === null) {
                return 'merchant_not_here';
            }
            $row['counterpart'] = 'merchant';
            $row['merchant_character_id'] = $buyer['character_id'];
            if (!self::isOpen($buyer['hours'] ?? null, $hour)) {
                return 'merchant_closed';
            }
            // buys_non_stolen is not checked: the game's vendor flag reads false for almost every ordinary merchant.
        }
        $wanted = mb_strtolower((string) $row['item_name']);
        $matches = array_values(array_filter($inventory['items'], static fn (array $item): bool => mb_strtolower($item['name']) === $wanted));
        if ($wanted === '' || $matches === []) {
            return 'unknown_item';
        }
        $item = $matches[0];
        $row['item_name'] = $item['name'];
        $row['item_rid'] = $item['rid'];
        $row['item_count_before'] = array_sum(array_column($matches, 'count'));
        $loose = array_sum(array_map(static fn (array $match): int => $match['equipped'] ? 0 : $match['count'], $matches));
        if ($loose === 0) {
            return 'equipped';
        }
        if (!is_int($row['count']) || $row['count'] < 1 || $row['count'] > $loose) {
            return 'bad_count';
        }
        $row['unit_price'] = $this->sellPrice($item['value']);
        if ($row['unit_price'] < 1) {
            return 'worthless';
        }
        $row['proposed_delta'] = $row['count'] * $row['unit_price'];
        if ($buyer !== null && $row['proposed_delta'] > $buyer['goods']['gold']) {
            return 'merchant_no_funds';
        }

        return null;
    }

    /**
     * Fills a purchase from a merchant's goods and returns why it cannot be done, or null.
     *
     * The merchant must be one whose goods were read for this run; without a name, the only merchant read whose goods
     * hold the item is taken.
     *
     * @param array<string, mixed> $row
     * @param array{gold: int} $inventory
     * @param list<array{character_id: int, name: string, goods: array<string, mixed>}> $merchants
     */
    private function checkPurchase(array &$row, array $inventory, array $merchants, ?string $from, int $hour): ?string
    {
        $wanted = mb_strtolower((string) $row['item_name']);
        $holding = static fn (array $merchant): array => array_values(array_filter(
            $merchant['goods']['items'],
            static fn (array $item): bool => mb_strtolower($item['name']) === $wanted && !$item['equipped']
        ));
        $candidates = array_values(array_filter($merchants, static fn (array $merchant): bool => $from === null
            ? $holding($merchant) !== [] : mb_strtolower($merchant['name']) === mb_strtolower($from)));
        if (count($candidates) !== 1) {
            return 'merchant_not_here';
        }
        $merchant = $candidates[0];
        $row['counterpart'] = 'merchant';
        $row['merchant_character_id'] = $merchant['character_id'];
        if (!self::isOpen($merchant['hours'] ?? null, $hour)) {
            return 'merchant_closed';
        }
        $matches = $holding($merchant);
        if ($wanted === '' || $matches === []) {
            return 'unknown_item';
        }
        $item = $matches[0];
        $row['item_name'] = $item['name'];
        $row['item_rid'] = $item['rid'];
        $row['item_count_before'] = array_sum(array_map(
            static fn (array $own): int => $own['count'],
            array_filter($inventory['items'] ?? [], static fn (array $own): bool => mb_strtolower($own['name']) === $wanted)
        ));
        $available = min(self::MAX_BUY_COUNT, array_sum(array_column($matches, 'count')));
        if (!is_int($row['count']) || $row['count'] < 1 || $row['count'] > $available) {
            return 'bad_count';
        }
        if ($item['value'] < 1) {
            return 'worthless';
        }
        $row['unit_price'] = $this->buyPrice($item['value']);
        $cost = $row['count'] * $row['unit_price'];
        if ($cost > $inventory['gold']) {
            return 'no_funds';
        }
        $row['proposed_delta'] = -$cost;

        return null;
    }

    /**
     * Returns the vendor terms of a bgl.merchant.get answer: its hours (null when not given) and what kind of goods it buys.
     *
     * @return array{hours: ?array{start: int, end: int}, buys_stolen: bool, buys_non_stolen: bool}
     */
    public static function vendorTerms(mixed $answer): array
    {
        $hours = is_array($answer) && is_array($answer['hours'] ?? null) ? $answer['hours'] : null;
        $start = is_int($hours['start'] ?? null) ? $hours['start'] : null;
        $end = is_int($hours['end'] ?? null) ? $hours['end'] : null;

        return [
            'hours' => $start === null || $end === null || $start < 0 || $end < 0 || $start > 24 || $end > 24 ? null : ['start' => $start, 'end' => $end],
            'buys_stolen' => is_array($answer) && ($answer['buys_stolen'] ?? false) === true,
            // An older game that does not say buys unstolen goods, as almost every vendor does.
            'buys_non_stolen' => !is_array($answer) || ($answer['buys_non_stolen'] ?? true) !== false,
        ];
    }

    /**
     * Says whether a shop with these vendor hours is open at the given game hour (0 to 23).
     *
     * No hours, or a whole day (0 to 24), mean always open. A literal same start and end (0 and 0) never opens, as the
     * game treats it. An end before the start runs past midnight.
     *
     * @param array{start: int, end: int}|null $hours
     */
    public static function isOpen(?array $hours, int $hour): bool
    {
        if ($hours === null) {
            return true;
        }
        if ($hours['start'] === $hours['end']) {
            return false;
        }
        if ($hours['start'] % 24 === $hours['end'] % 24) {
            return true;
        }

        return $hours['start'] < $hours['end']
            ? $hour >= $hours['start'] && $hour < $hours['end']
            : $hour >= $hours['start'] || $hour < $hours['end'];
    }

    /**
     * Returns what one unit of an item of this base value costs the NPC: base value times bgl.trade.buy_factor, rounded up, at least 1.
     */
    public function buyPrice(int $value): int
    {
        return max(1, (int) ceil($value * (float) $this->config->get(ConfigManager::BGL_TRADE_BUY_FACTOR)));
    }

    /**
     * Returns what one unit of an item of this base value pays the NPC: base value times bgl.trade.sell_factor, rounded down.
     *
     * Below 1 the item is worthless and cannot be sold.
     */
    public function sellPrice(int $value): int
    {
        return (int) floor($value * (float) $this->config->get(ConfigManager::BGL_TRADE_SELL_FACTOR));
    }

    /**
     * Returns the lowest price one unit of anything the NPC could sell pays, or null when it carries nothing to sell.
     *
     * A merchant with less gold than this cannot buy anything from the NPC, so the prompt says so.
     *
     * @param array{items: list<array<string, mixed>>} $inventory
     */
    public function cheapestSale(array $inventory): ?int
    {
        $prices = [];
        foreach ($inventory['items'] as $item) {
            $price = $item['equipped'] ? 0 : $this->sellPrice((int) $item['value']);
            if ($price >= 1) {
                $prices[] = $price;
            }
        }

        return $prices === [] ? null : min($prices);
    }

    /**
     * Describes a ledger row in one sentence, for the journal and the NPC's next prompt.
     *
     * @param array<string, mixed> $row
     */
    public static function describe(array $row, string $name, ?string $merchantName = null): string
    {
        $accepted = in_array($row['status'], [BglLedger::SIMULATED, BglLedger::EXECUTED, BglLedger::PROPOSED, BglLedger::UNCERTAIN], true);
        $from = $merchantName ?? 'a merchant';
        $what = match ($row['action']) {
            'work' => !$accepted ? "{$name} wanted to work"
                : (($row['item_name'] ?? null) !== null ? "{$name} worked a shift and brought back {$row['count']} {$row['item_name']}"
                    : "{$name} worked a shift and earned {$row['gold_delta']} gold"),
            'sell' => $accepted
                ? "{$name} sold {$row['count']} {$row['item_name']} " . (($row['counterpart'] ?? 'market') === 'merchant' ? "to {$from}" : 'at the market')
                    . " for {$row['gold_delta']} gold"
                : "{$name} wanted to sell " . ($row['count'] ?? '?') . ' ' . ($row['item_name'] ?? 'something') . ($merchantName === null ? '' : " to {$merchantName}"),
            'buy' => $accepted
                ? "{$name} bought {$row['count']} {$row['item_name']} from {$from} for " . (-$row['gold_delta']) . ' gold'
                : "{$name} wanted to buy " . ($row['count'] ?? '?') . ' ' . ($row['item_name'] ?? 'something') . ($merchantName === null ? '' : " from {$merchantName}"),
            default => "{$name} wanted to do something unknown",
        };

        return match ($row['status']) {
            BglLedger::SIMULATED, BglLedger::EXECUTED => "{$what}.",
            BglLedger::PROPOSED => "{$what} (waiting for the game).",
            BglLedger::UNCERTAIN => "{$what}, but the game could not confirm it.",
            // The game's own code ("gold not plain") reads to the model like a lack of money; the row keeps it as refusal.
            BglLedger::FAILED => "{$what}, but the deal fell through.",
            default => "{$what}, but could not (" . str_replace('_', ' ', (string) $row['refusal']) . ').',
        };
    }

    /**
     * Writes a purchase or sale with a merchant to the context as bgl.trade, for the NPC and the merchant only.
     *
     * Only a simulated or executed deal with a merchant CHIM knows counts: a market sale has nobody on the other side,
     * and a proposed deal has not happened yet (execute() records it once the game carries it out).
     *
     * @param array<string, mixed> $row A ledger row.
     */
    public static function recordTrade(array $row, int $gamets, int $gametm, ?int $locationId): void
    {
        $merchantId = $row['merchant_character_id'] ?? null;
        if (!in_array($row['action'] ?? null, ['sell', 'buy'], true) || ($row['counterpart'] ?? 'market') !== 'merchant' || $merchantId === null
            || !in_array($row['status'] ?? null, [BglLedger::SIMULATED, BglLedger::EXECUTED], true)) {
            return;
        }
        $characterId = (int) $row['character_id'];
        $name = Npc::findByCharacterId($characterId)?->getCanonicalName();
        $merchantName = Npc::findByCharacterId((int) $merchantId)?->getCanonicalName();
        if ($name === null || $merchantName === null) {
            return;
        }
        $selling = $row['action'] === 'sell';
        CoreEvents::bglRecorded(ContextEvent::record(
            (string) $row['playthrough_id'],
            ContextEventType::BglTrade->value,
            $gamets,
            $gametm,
            null,
            [
                ['character_id' => $characterId, 'role' => $selling ? 'seller' : 'buyer'],
                ['character_id' => (int) $merchantId, 'role' => $selling ? 'buyer' : 'seller'],
            ],
            $locationId,
            [],
            [
                'text' => self::describe(['status' => BglLedger::EXECUTED] + $row, $name, $merchantName),
                'action' => $row['action'],
                'item' => (string) $row['item_name'],
                'count' => (int) $row['count'],
                'gold' => abs((int) $row['gold_delta']),
                'ledger_id' => (int) $row['id'],
            ],
            ['source' => 'bgl-economy'],
            null,
            null,
            new DateTimeImmutable('now', new DateTimeZone('UTC'))
        ));
    }

    /**
     * Returns the first actor reference the game knows an NPC by, or null when it has none.
     *
     * @return array{plugin: string, refid: string}|null
     */
    private static function firstActor(int $characterId): ?array
    {
        $actor = NpcActor::findByCharacterId($characterId)[0] ?? null;

        return $actor === null ? null : ['plugin' => $actor->getPlugin(), 'refid' => $actor->getRefId()];
    }

    /**
     * Returns the actor parameter of a game call: plugin and refid, or the rid of an actor created at run time.
     *
     * @param array{plugin: string, refid: string} $actor
     * @return array<string, string>
     */
    private static function actorParam(array $actor): array
    {
        return $actor['plugin'] === '' ? ['rid' => $actor['refid']] : ['plugin' => $actor['plugin'], 'refid' => $actor['refid']];
    }

    /**
     * Calls the game through the injected call, or through notify-server.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function callGame(string $method, array $params): array
    {
        if ($this->callGame !== null) {
            return ($this->callGame)($method, $params, self::GAME_TIMEOUT_MS);
        }

        return GameRpcClient::fromConfig(require self::CONFIG_FILE)->call($method, $params, self::GAME_TIMEOUT_MS);
    }
}
