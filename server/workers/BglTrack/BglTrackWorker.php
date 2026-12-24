<?php

/**
 * Reads the positions of Background Life NPCs from the game when their newest one is too old; it never calls an LLM.
 *
 * Package changes already report positions for free; this worker fills the
 * gaps. An NPC is due when its newest sample is older than
 * bgl.track.max_age_hours (observed NPCs) or bgl.track.drive_max_age_hours
 * (driven NPCs) of game time, or when it has none. An NPC whose own
 * bgl.track.hourly is on is due after at most one game hour, and never
 * later than that configured age. A unit is a batch of due
 * NPCs asked for in one bgl.position.get call. A new sample carries the
 * current game time, so an NPC is not due again until game time moves on:
 * a paused game costs nothing. An NPC the game does not answer for waits
 * like any failed unit (npc:<character_id>). A call the game does not answer
 * in time means the game is busy, paused or in the background, not that the
 * NPCs are at fault: the run ends idle and nothing is marked failed.
 *
 * NPCs off the roster whose schedule the game runs now
 * (BglManager::dueScheduledPositions) are read too, in batches of their own
 * sent without the roster flag, at most one such batch per run.
 *
 * After the positions, each run settles drive mode with the game
 * (BglDrive::supervise): arrivals switch to stay, stuck travels and NPCs no
 * longer driven are released, and slots no NPC is driven in are freed.
 */
declare(strict_types=1);

namespace Chim\Workers\BglTrack;

use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Core\Entities\System\BglPosition;
use Chim\Lib\Logger;
use Chim\Managers\BglManager\BglDrive;
use Chim\Managers\BglManager\BglEconomy;
use Chim\Managers\BglManager\BglManager;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\GameTimeoutException;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use Closure;
use DomainException;

final class BglTrackWorker implements WorkerInterface
{
    public const NAME = 'bgl-track';
    public const METHOD = 'bgl.position.get';

    // NPCs asked for in one game call.
    private const BATCH_SIZE = 20;
    // Shared with the NPC editor's one-NPC refresh, which asks the game the same way.
    public const GAME_TIMEOUT_MS = 5000;
    // Only one run tracks at a time, so the game is never asked twice for the same NPCs.
    // The editor refresh takes this same lock and waits it out rather than asking alongside a run.
    public const LOCK = 0;
    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';

    /**
     * Uses the given manager and game call, or else the application's.
     *
     * @param (Closure(string, array<string, mixed>, int): array<string, mixed>)|null $callGame
     */
    public function __construct(
        private readonly ?BglManager $manager = null,
        private readonly ?Closure $callGame = null,
        private readonly ?BglDrive $drive = null,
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
        return 'Reads from the game the positions of Background Life NPCs, and of NPCs on a scheduled trip, whose newest position is too old.';
    }

    /**
     * Counts the batches of NPCs whose position is due, leaving out those waiting after a failure.
     */
    public function pendingUnits(): int
    {
        $playthroughId = Playthrough::findActiveId();
        if ($playthroughId === null) {
            return 0;
        }
        [$roster, $scheduled] = $this->dueGroups($playthroughId);

        return (int) (ceil(count($roster) / self::BATCH_SIZE) + ceil(count($scheduled) / self::BATCH_SIZE));
    }

    /**
     * Asks the game for due positions, batch by batch, until none is left, a limit is reached or the game is away.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $playthroughId = Playthrough::findActiveId();
        if ($playthroughId === null) {
            return WorkerReport::idle(self::NAME, 'no active playthrough');
        }
        if (!WorkerUnit::tryLock(self::NAME, self::LOCK)) {
            return WorkerReport::idle(self::NAME, 'another run is tracking positions');
        }

        $report = new WorkerReport(self::NAME);
        try {
            $attempted = 0;
            $scheduledDone = false;
            while (!$limits->reached($attempted)) {
                // Roster batches first, then one batch of scheduled NPCs; a batch never mixes the two.
                [$roster, $scheduled] = $this->dueGroups($playthroughId);
                $isScheduled = $roster === [];
                $batch = array_slice($isScheduled ? $scheduled : $roster, 0, self::BATCH_SIZE);
                if ($batch === [] || ($isScheduled && $scheduledDone)) {
                    break;
                }
                $attempted++;
                $scheduledDone = $scheduledDone || $isScheduled;
                if (!$this->trackBatch($playthroughId, $batch, $report, $isScheduled)) {
                    break;
                }
            }
            $this->superviseDrive($playthroughId, $report);
        } catch (GameNotConnectedException) {
            WorkerUnit::unlock(self::NAME, self::LOCK);
            return WorkerReport::idle(self::NAME, 'the game is not connected');
        } catch (GameTimeoutException) {
            WorkerUnit::unlock(self::NAME, self::LOCK);
            return WorkerReport::idle(self::NAME, 'the game did not answer in time (paused or in the background)');
        }
        WorkerUnit::unlock(self::NAME, self::LOCK);

        return $report->finish($this->pendingUnits());
    }

    /**
     * Reads the position of every roster NPC from the game now, for the UI's Refresh positions.
     *
     * Unlike a run it asks for every NPC the game knows an actor of, due or
     * not, and does not settle drive mode. An NPC the game sends nothing for
     * is listed in missing and is not marked failed: the next run asks again
     * when it is due. A failed call stops the refresh; the batches already
     * stored are kept.
     *
     * @return array{asked: int, stored: int, missing: list<int>}
     * @throws DomainException busy (a run is tracking positions) or stale (a save or load happened during the read).
     * @throws GameRpcException when the game is not connected, does not answer in time or refuses the call.
     */
    public function refreshAll(string $playthroughId): array
    {
        if (!WorkerUnit::tryLock(self::NAME, self::LOCK)) {
            throw new DomainException('busy');
        }
        try {
            $npcs = array_values(array_filter($this->manager()->roster(), static fn (array $npc): bool => $npc['actors'] !== []));
            $stored = [];
            foreach (array_chunk($npcs, self::BATCH_SIZE) as $batch) {
                $actors = [];
                foreach ($batch as $npc) {
                    $actor = $npc['actors'][0];
                    $actors[] = $actor['plugin'] === '' ? ['rid' => $actor['refid']] : $actor;
                }
                $capture = Playthrough::captureWorkerControl();
                $answer = $this->callGame(self::METHOD, ['actors' => $actors, 'roster' => true], self::GAME_TIMEOUT_MS);
                $published = Playthrough::withCurrentWorkerCapture(
                    $capture,
                    fn (): array => $this->manager()->recordPositions($playthroughId, 'rpc', $answer['samples'] ?? null)
                );
                if ($published['outcome'] !== Playthrough::ACCEPTED) {
                    throw new DomainException('stale');
                }
                foreach ($published['result']['character_ids'] as $characterId) {
                    $stored[$characterId] = true;
                    WorkerUnit::clear(self::NAME, "npc:{$characterId}");
                }
            }
        } finally {
            WorkerUnit::unlock(self::NAME, self::LOCK);
        }
        $missing = [];
        foreach ($npcs as $npc) {
            if (!isset($stored[$npc['character_id']])) {
                $missing[] = $npc['character_id'];
            }
        }

        return ['asked' => count($npcs), 'stored' => count($stored), 'missing' => $missing];
    }

    /**
     * Asks the game for one batch and stores the answer if no save or load happened meanwhile; false ends the run.
     *
     * Every NPC of the batch the game gave no stored sample for counts as a
     * failed unit and waits before it is asked for again. A scheduled batch
     * (NPCs off the roster) is sent without the roster flag, so the game does
     * not resynchronize its roster, and only those NPCs' samples are stored.
     *
     * @param list<array{character_id: int, actors: list<array{plugin: string, refid: string}>}> $batch
     */
    private function trackBatch(string $playthroughId, array $batch, WorkerReport $report, bool $scheduled = false): bool
    {
        $actors = [];
        foreach ($batch as $npc) {
            $actor = $npc['actors'][0];
            $actors[] = $actor['plugin'] === '' ? ['rid' => $actor['refid']] : $actor;
        }
        $capture = Playthrough::captureWorkerControl();
        try {
            $answer = $this->callGame(self::METHOD, ['actors' => $actors, 'roster' => !$scheduled], self::GAME_TIMEOUT_MS);
        } catch (GameNotConnectedException | GameTimeoutException $exception) {
            // Neither says anything about these NPCs; run() ends idle.
            throw $exception;
        } catch (GameRpcException $exception) {
            foreach ($batch as $npc) {
                $this->recordFailure($capture, $npc['character_id'], $exception->getMessage(), $report);
            }
            return false;
        }

        $allowed = $scheduled ? array_column($batch, 'character_id') : [];
        $published = Playthrough::withCurrentWorkerCapture(
            $capture,
            fn (): array => $this->manager()->recordPositions($playthroughId, 'rpc', $answer['samples'] ?? null, $allowed)
        );
        // A save or load since the call makes the answer stale: nothing is stored and the next run asks again.
        if ($published['outcome'] !== Playthrough::ACCEPTED) {
            $report->unitsSkipped++;
            return false;
        }

        $stored = $published['result']['character_ids'];
        foreach ($batch as $npc) {
            if (in_array($npc['character_id'], $stored, true)) {
                WorkerUnit::clear(self::NAME, "npc:{$npc['character_id']}");
            } else {
                $this->recordFailure($capture, $npc['character_id'], 'the game sent no usable position', $report, $scheduled);
            }
        }
        $report->unitsDone++;

        return true;
    }

    /**
     * Settles drive mode with the game once per run, after the positions are stored.
     */
    private function superviseDrive(string $playthroughId, WorkerReport $report): void
    {
        $now = BglPosition::findNewestGamets($playthroughId);
        if ($now === null) {
            return;
        }
        try {
            $done = $this->drive()->supervise($playthroughId, $this->manager()->roster(), $now);
        } catch (GameCallFailedException $exception) {
            // An older chim.dll or CHIM.esp without drive mode answers with an error; positions still work.
            Logger::log(Logger::DEBUG, 'BglTrackWorker', "Drive mode not settled: {$exception->getMessage()}");
            return;
        }
        if (array_sum($done) > 0) {
            $report->unitsDone++;
            Logger::log(Logger::INFO, 'BglTrackWorker', 'Drive mode: ' . json_encode($done));
        }
        // Real deals the game could not be asked for when their run was stored are sent again here.
        $deals = (new BglEconomy(callGame: $this->callGame))->retryPending($playthroughId, $now);
        if (array_sum($deals) > 0) {
            $report->unitsDone++;
            Logger::log(Logger::INFO, 'BglTrackWorker', 'Real deals: ' . json_encode($deals));
        }
    }

    /**
     * Records that the game gave no position for an NPC, so it waits before it is asked for again.
     *
     * A scheduled NPC off the roster is logged at INFO: the game often has no
     * actor for one in an unloaded area, which is not an error.
     *
     * @param array<string, mixed> $capture
     */
    private function recordFailure(array $capture, int $characterId, string $error, WorkerReport $report, bool $scheduled = false): void
    {
        $unitKey = "npc:{$characterId}";
        Playthrough::withCurrentWorkerCapture($capture, static fn () => WorkerUnit::recordFailure(self::NAME, $unitKey, $error));
        $report->addFailure($unitKey, $error);
        Logger::log($scheduled ? Logger::INFO : Logger::ERROR, 'BglTrackWorker', "{$unitKey}: {$error}");
    }

    /**
     * Returns the due roster NPCs and the due scheduled NPCs off the roster, without those waiting after a failure.
     *
     * @return array{0: list<array{character_id: int, actors: list<array{plugin: string, refid: string}>}>,
     *     1: list<array{character_id: int, actors: list<array{plugin: string, refid: string}>, scheduled: true}>}
     */
    private function dueGroups(string $playthroughId): array
    {
        $waiting = WorkerUnit::findWaitingKeys(self::NAME);
        $ready = static fn (array $npc): bool => !in_array("npc:{$npc['character_id']}", $waiting, true);

        return [
            array_values(array_filter($this->manager()->duePositions($playthroughId), $ready)),
            array_values(array_filter($this->manager()->dueScheduledPositions($playthroughId), $ready)),
        ];
    }

    /**
     * Calls the game through the injected call, or through notify-server.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function callGame(string $method, array $params, int $timeoutMs): array
    {
        if ($this->callGame !== null) {
            return ($this->callGame)($method, $params, $timeoutMs);
        }

        return GameRpcClient::fromConfig(require self::CONFIG_FILE)->call($method, $params, $timeoutMs);
    }

    /**
     * Returns the injected drive mode or one that calls the game the way this worker does.
     */
    private function drive(): BglDrive
    {
        return $this->drive ?? new BglDrive(callGame: $this->callGame);
    }

    /**
     * Returns the injected manager or the application's.
     */
    private function manager(): BglManager
    {
        return $this->manager ?? BglManager::createDefault();
    }
}
