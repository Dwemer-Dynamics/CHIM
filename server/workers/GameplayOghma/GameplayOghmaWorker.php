<?php

/**
 * Runs Gameplay Dynamic Oghma: turns what happens in play into who-knows-whom name tags, witnessed facts and rumors.
 *
 * Each unit is one batch (GameplayOghmaBatch) of the active playthrough's new
 * events and deaths, applied in one short
 * database-only transaction that holds the active playthrough. No model or
 * network is called, and nothing runs inside a dialogue request. Off
 * (oghma.gameplay.enabled), the worker only moves its cursors past new play,
 * so nothing from that time is learned once it is turned back on.
 */
declare(strict_types=1);

namespace Chim\Workers\GameplayOghma;

use Chim\Core\DbManager\Dao\OghmaGameplayDAO;
use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Lib\Logger;
use Chim\Managers\OghmaManager\OghmaGameplaySettings;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use Throwable;

final class GameplayOghmaWorker implements WorkerInterface
{
    public const NAME = 'gameplay-oghma';
    // Pending work is counted only this far; the count only tells "more" from "none".
    private const PENDING_CAP = 10000;

    /**
     * Exposes the stable CLI name.
     */
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Describes the worker in one line.
     */
    public function description(): string
    {
        return 'Writes Gameplay Dynamic Oghma: who knows whom, witnessed deaths and crimes, and rumors spreading through the holds.';
    }

    /**
     * Counts the events and deaths after the active playthrough's cursors; 0 while off.
     */
    public function pendingUnits(): int
    {
        if (!OghmaGameplaySettings::load()->enabled) {
            return 0;
        }
        $playthroughId = PlaythroughDAO::findActiveId();

        return $playthroughId === null ? 0 : OghmaGameplayDAO::pendingCount($playthroughId, self::PENDING_CAP);
    }

    /**
     * Runs batches until nothing is left or a limit is reached.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $settings = OghmaGameplaySettings::load();
        $playthroughId = PlaythroughDAO::findActiveId();
        if ($playthroughId === null) {
            return WorkerReport::idle(self::NAME, $settings->enabled ? 'no_active_playthrough' : 'disabled');
        }
        if (!$settings->enabled) {
            PlaythroughDAO::withActivePlaythrough($playthroughId, static fn () => OghmaGameplayDAO::skipToLatest($playthroughId));

            return WorkerReport::idle(self::NAME, 'disabled');
        }
        $report = new WorkerReport(self::NAME);
        $attempted = 0;
        while (!$limits->reached($attempted)) {
            $attempted++;
            $batch = new GameplayOghmaBatch($playthroughId, $settings);
            try {
                $outcome = PlaythroughDAO::withActivePlaythrough($playthroughId, $batch->run(...));
            } catch (Throwable $exception) {
                Logger::log(Logger::ERROR, 'GameplayOghmaWorker', 'A gameplay Oghma batch failed (' . $exception::class . ': ' . $exception->getMessage() . ')');
                $report->addFailure('batch', 'batch_failed');
                break;
            }
            if ($outcome['outcome'] !== PlaythroughDAO::ACCEPTED) {
                return WorkerReport::idle(self::NAME, 'inactive_playthrough');
            }
            if ($outcome['result'] !== true) {
                break;
            }
            $report->unitsDone++;
        }

        return $report->finish($this->pendingUnits());
    }
}
