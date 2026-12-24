<?php

/**
 * Carries the player's letters to Background Life NPCs: sends the game's courier for them, then delivers each when it arrives.
 *
 * One pass does two things, with no LLM call. First, every collected letter
 * whose travel time has passed reaches its NPC
 * (BglLetters::deliver), dated the game time it arrives, and the NPC is asked
 * to write back. The travel time is the walk along the navmesh route from
 * where the player was when the courier took the letter to where the NPC was
 * last seen (BglDrive::route()), never less than bgl.courier.delay_hours;
 * without a route it is bgl.courier.delay_hours. Second, the letters still waiting for the courier are offered
 * to the game in one bgl.letter.collect call: one courier walks up to the
 * player, takes every waiting letter and the fee (bgl.courier.fee each), and
 * leaves. The call is repeated on later passes until the game says the courier
 * collected them. The letters go anyway, without a courier and without the
 * fee, when the game says the courier failed, when the game has no courier
 * (a chim.dll or notify-server that does not know the call), or when the
 * courier has not collected them bgl.courier.timeout_seconds real seconds
 * after it was first asked for. While no game is running, or it is paused,
 * nothing is asked and nothing times out of the courier's patience on that
 * account: the pass is idle.
 *
 * Each step is a receipt with the game time it happened (requested,
 * collected, received), written only while the load the pass started in is
 * still the active one, so loading an earlier save takes it back.
 */
declare(strict_types=1);

namespace Chim\Workers\BglLetters;

use Chim\Core\Entities\System\BglLetter;
use Chim\Core\Entities\System\BglPosition;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\BglRun;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\PlayerName;
use Chim\Managers\BglManager\BglDrive;
use Chim\Managers\BglManager\BglGameState;
use Chim\Managers\BglManager\BglLetters;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\GameTimeoutException;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use Closure;
use Throwable;

final class BglLettersWorker implements WorkerInterface
{
    public const NAME = 'bgl-letters';
    public const COLLECT_METHOD = 'bgl.letter.collect';
    // The courier's name in the game; distinct from the vanilla Courier, so neither is taken for the other.
    public const COURIER_NAME = 'Letter Carrier';
    // Letters one pass offers the courier and letters one pass delivers.
    private const BATCH = 20;
    // How long the game has to answer one collect call.
    private const TIMEOUT_MS = 2500;
    // Game errors that mean this game has no courier for player letters, so the letters go without one.
    private const NO_COURIER_ERRORS = ['unknown_method', 'bad_params'];

    /**
     * Uses the given settings; $callGame and $gameState replace the game in tests.
     *
     * @param (Closure(string, array<string, mixed>, int): array<string, mixed>)|null $callGame
     */
    public function __construct(
        private readonly ConfigManager $config = new ConfigManager(),
        private readonly ?Closure $callGame = null,
        private readonly ?BglGameState $gameState = null,
    ) {
    }

    /**
     * Returns the worker's command-line name.
     */
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Describes the worker for "bin/worker.php list".
     */
    public function description(): string
    {
        return 'Sends the courier for the letters the player writes to Background Life NPCs and delivers them when they arrive (no LLM).';
    }

    /**
     * Counts the letters waiting for the courier and the letters that have arrived but were not delivered yet.
     */
    public function pendingUnits(): int
    {
        $playthroughId = Playthrough::findActiveId();
        $moment = $playthroughId === null ? null : BglRun::findNewestMoment($playthroughId);
        if ($moment === null) {
            return 0;
        }

        return count(BglLetter::findAwaitingCourier($playthroughId, $moment['gamets'], self::BATCH))
            + count($this->dueDeliveries($playthroughId, $moment['gamets']));
    }

    /**
     * Delivers the letters that have arrived, then asks the game's courier to collect the waiting ones.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $session = Playthrough::findActiveSession();
        if ($session === null) {
            return WorkerReport::idle(self::NAME, 'no game load is active');
        }
        $playthroughId = $session['playthrough_id'];
        $moment = BglRun::findNewestMoment($playthroughId);
        if ($moment === null) {
            return WorkerReport::idle(self::NAME, 'the playthrough has no game time yet');
        }
        $report = new WorkerReport(self::NAME);
        $letters = new BglLetters($this->config);

        foreach ($this->dueDeliveries($playthroughId, $moment['gamets']) as $letter) {
            if ($limits->reached($report->unitsDone)) {
                break;
            }
            try {
                $letters->deliver($playthroughId, $session['session_id'], $letter) ? $report->unitsDone++ : $report->unitsSkipped++;
            } catch (Throwable $exception) {
                $report->addFailure("letter:{$letter['id']}", $exception->getMessage());
                Logger::log(Logger::ERROR, 'BglLettersWorker', "Letter {$letter['id']} was not delivered: {$exception->getMessage()}");
            }
        }

        $waiting = BglLetter::findAwaitingCourier($playthroughId, $moment['gamets'], self::BATCH);
        if ($waiting !== [] && !$limits->reached($report->unitsDone)) {
            $wait = ($this->gameState ?? new BglGameState())->waitReason();
            if ($wait !== null) {
                $report->unitsSkipped += count($waiting);
            } else {
                $report->unitsDone += $this->sendCourier($session, $moment['gamets'], $waiting);
            }
        }

        return $report->finish(count(BglLetter::findAwaitingCourier($playthroughId, $moment['gamets'], self::BATCH))
            + count($this->dueDeliveries($playthroughId, $moment['gamets'])));
    }

    /**
     * Asks the game's courier for the waiting letters and stores what it answered; returns how many letters moved on.
     *
     * The first ask of a letter is stored as its requested receipt. The letters the courier collected get a
     * collected receipt. The rest wait for a later pass, unless the courier failed, the game has none, or it
     * took longer than bgl.courier.timeout_seconds: then every waiting letter is collected without it.
     *
     * @param array{playthrough_id: string, session_id: string} $session
     * @param list<array{id: int, recipient_character_id: int, recipient: string, fee: int, requested_seconds: ?int}> $waiting
     */
    private function sendCourier(array $session, int $gamets, array $waiting): int
    {
        $playthroughId = $session['playthrough_id'];
        $moved = 0;
        foreach ($waiting as $letter) {
            if ($letter['requested_seconds'] === null
                && BglLetter::addReceipt($playthroughId, $session['session_id'], $letter['id'], $gamets, BglLetter::REQUESTED)) {
                $moved++;
            }
        }

        $answer = $this->callCourier($session, $waiting);
        if ($answer === null) {
            return $moved;
        }
        if ($answer['state'] === 'collected') {
            $ids = array_column($waiting, 'id');
            foreach (array_intersect($answer['letter_ids'], $ids) as $letterId) {
                $moved += $this->collect($session, $letterId, $gamets) ? 1 : 0;
            }

            return $moved;
        }

        $timeout = (int) $this->config->get(ConfigManager::BGL_COURIER_TIMEOUT_SECONDS);
        $oldest = max(array_map(static fn (array $letter): int => $letter['requested_seconds'] ?? 0, $waiting));
        $reason = match (true) {
            $answer['state'] === 'no_courier' => 'the game has no courier for letters',
            $answer['state'] === 'failed' => 'the courier could not reach the player',
            $oldest > $timeout => "the courier did not collect them within {$timeout} seconds",
            default => null,
        };
        if ($reason === null) {
            return $moved;
        }
        Logger::log(Logger::INFO, 'BglLettersWorker', 'Sending ' . count($waiting) . " letters without a courier: {$reason}.");
        foreach ($waiting as $letter) {
            $moved += $this->collect($session, $letter['id'], $gamets) ? 1 : 0;
        }

        return $moved;
    }

    /**
     * Calls bgl.letter.collect and reads its answer as {state, letter_ids}, or null when the game cannot answer now.
     *
     * state is collected, pending or failed as the game said, or no_courier when this game does not know the call.
     * An answer for another load, or one that is not well formed, is read as pending.
     *
     * @param array{playthrough_id: string, session_id: string} $session
     * @param list<array{id: int, recipient_character_id: int, recipient: string, fee: int, requested_seconds: ?int}> $waiting
     * @return array{state: string, letter_ids: list<int>}|null
     */
    private function callCourier(array $session, array $waiting): ?array
    {
        $params = $session + [
            // One trip per first waiting letter: the same trip is asked again until it ends.
            'request_id' => 'courier-' . $waiting[0]['id'],
            'courier_name' => self::COURIER_NAME,
            'player_name' => PlayerName::forDisplay(),
            'fee' => array_sum(array_column($waiting, 'fee')),
            'letters' => array_map(static fn (array $letter): array => [
                'letter_id' => $letter['id'], 'recipient' => $letter['recipient'], 'fee' => $letter['fee'],
            ], $waiting),
        ];
        try {
            $call = $this->callGame;
            if ($call === null) {
                $config = require __DIR__ . '/../../config/config.inc.php';
                if (empty($config['internal_api'])) {
                    return ['state' => 'no_courier', 'letter_ids' => []];
                }
                $call = GameRpcClient::fromConfig($config)->call(...);
            }
            $reply = $call(self::COLLECT_METHOD, $params, self::TIMEOUT_MS);
        } catch (GameNotConnectedException | GameTimeoutException) {
            return null;
        } catch (GameCallFailedException $exception) {
            return in_array($exception->errorCode, self::NO_COURIER_ERRORS, true)
                ? ['state' => 'no_courier', 'letter_ids' => []] : null;
        } catch (GameRpcException) {
            // notify-server refuses a method it does not list: this installation has no courier yet.
            return ['state' => 'no_courier', 'letter_ids' => []];
        }

        $sameLoad = is_array($reply) && ($reply['playthrough_id'] ?? null) === $session['playthrough_id']
            && ($reply['session_id'] ?? null) === $session['session_id'] && ($reply['request_id'] ?? null) === $params['request_id'];
        $state = $sameLoad && in_array($reply['state'] ?? null, ['collected', 'failed', 'pending'], true) ? $reply['state'] : 'pending';
        $ids = $sameLoad && is_array($reply['letter_ids'] ?? null) ? array_values(array_filter($reply['letter_ids'], 'is_int')) : [];

        return ['state' => $state, 'letter_ids' => $ids];
    }

    /**
     * Stores that the courier took one letter at this game time; false when the load changed or it already had.
     *
     * @param array{playthrough_id: string, session_id: string} $session
     */
    private function collect(array $session, int $letterId, int $gamets): bool
    {
        return BglLetter::addReceipt($session['playthrough_id'], $session['session_id'], $letterId, $gamets, BglLetter::COLLECTED);
    }

    /**
     * Returns the collected letters that have arrived by now, each dated when it arrives.
     *
     * The setting's delay is the shortest travel; a letter whose route from
     * the player to its NPC takes longer arrives that much later. Letters past
     * the shortest delay are read a page at a time until BATCH have arrived,
     * so letters on long routes never hold back newer ones that arrived.
     *
     * @return list<array{id: int, recipient_character_id: int, due_gamets: int}>
     */
    private function dueDeliveries(string $playthroughId, int $gamets): array
    {
        $floor = $this->delayGamets();
        $drive = new BglDrive($this->config);
        $due = [];
        for ($offset = 0; ; $offset += self::BATCH) {
            $page = BglLetter::findDueDeliveries($playthroughId, $gamets, $floor, self::BATCH, $offset);
            foreach ($page as $letter) {
                $collected = $letter['due_gamets'] - $floor;
                $from = ContextEvent::findLocationIdAt($playthroughId, $collected, PHP_INT_MAX);
                $to = BglPosition::findLatest($playthroughId, [$letter['recipient_character_id']])[$letter['recipient_character_id']]['location_id'] ?? null;
                $hours = $drive->route($from, $to === null ? null : (int) $to)['hours'] ?? 0.0;
                $letter['due_gamets'] = $collected + max($floor, (int) ceil($hours * WorldManager::GAMETS_PER_HOUR));
                if ($letter['due_gamets'] <= $gamets) {
                    $due[] = $letter;
                }
                if (count($due) === self::BATCH) {
                    return $due;
                }
            }
            if (count($page) < self::BATCH) {
                return $due;
            }
        }
    }

    /**
     * Returns the shortest travel time of a letter in game time: bgl.courier.delay_hours.
     */
    private function delayGamets(): int
    {
        return (int) $this->config->get(ConfigManager::BGL_COURIER_DELAY_HOURS) * WorldManager::GAMETS_PER_HOUR;
    }
}
