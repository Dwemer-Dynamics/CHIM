<?php

/**
 * Sends the game the asset lists of activated AI quests, and the list of activated quests, once per load session.
 *
 * A unit is one QuestAssetSync call: "retain" or one quest ID. Units come from
 * the data: a unit is pending while its signature differs from the one the
 * game last acknowledged (core_ai_quest_asset_sync). Activation, a stop or a
 * loaded save changes the signatures; the game places and deletes objects on
 * its own as quests advance. A game that is not connected ends the run with
 * the units still pending; a refused call waits 1, 2, 4… minutes. A call
 * acknowledged after a save, load or switch is not recorded, and the run stops.
 */
declare(strict_types=1);

namespace Chim\Workers\QuestAssets;

use Chim\Core\Entities\System\WorkerUnit;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\QuestEngine\QuestAssetSync;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;

final class QuestAssetsWorker implements WorkerInterface
{
    public const NAME = 'quest-assets';

    /**
     * Uses the given service; tests pass one with a scripted game.
     */
    public function __construct(private readonly ?QuestAssetSync $sync = null)
    {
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
        return 'Tells the game which NPCs, items and letters the activated AI quests place, and which quests ended.';
    }

    /**
     * Counts the units not yet acknowledged in the current load and not waiting to retry.
     */
    public function pendingUnits(): int
    {
        $plan = QuestAssetSync::plan();
        if ($plan === null) {
            return 0;
        }

        return count(array_diff(array_keys($plan['units']), WorkerUnit::findWaitingKeys(self::NAME)));
    }

    /**
     * Sends the pending units, "retain" first, until none is left, a limit is reached or the game is unavailable.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $sync = $this->sync ?? QuestAssetSync::createDefault();
        $report = new WorkerReport(self::NAME);
        $plan = QuestAssetSync::plan();
        if ($plan === null) {
            return $report->finish(0);
        }
        $waiting = WorkerUnit::findWaitingKeys(self::NAME);
        $attempted = 0;
        $remaining = 0;
        foreach ($plan['units'] as $key => $unit) {
            $key = (string) $key;
            if (in_array($key, $waiting, true)) {
                continue;
            }
            if ($limits->reached($attempted)) {
                $remaining++;
                continue;
            }
            $attempted++;
            try {
                $acknowledged = $sync->send($unit);
            } catch (GameCallFailedException $exception) {
                WorkerUnit::recordFailure(self::NAME, $key, $exception->errorCode);
                $report->addFailure($key, $exception->errorCode);
                continue;
            } catch (GameRpcException $exception) {
                // No game, a timeout or notify-server down: everything stays pending for a later run.
                $report->unitsSkipped++;
                return $report->finish(count($plan['units']) - $report->unitsDone);
            }
            if (!$acknowledged) {
                WorkerUnit::recordFailure(self::NAME, $key, 'invalid_ack');
                $report->addFailure($key, 'invalid_ack');
                continue;
            }
            if (!QuestAssetSync::record($plan['captured'], $key, $unit['signature'])) {
                // A save, load or switch since the capture: the next run plans again.
                return $report->finish(1);
            }
            WorkerUnit::clear(self::NAME, $key);
            $report->unitsDone++;
        }

        return $report->finish($remaining);
    }
}
