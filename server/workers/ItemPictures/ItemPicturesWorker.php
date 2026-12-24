<?php

/**
 * Describes the queued item pictures with the default vision connector, one at a time, outside any game request.
 *
 * A unit is one picture the game sent for a claimed item (ItemVision::queue()).
 * Units come from the queue folder: a picture is pending until it was
 * described, refused or replaced, and then deleted. ItemVision::describeQueued()
 * calls nothing for an item that got text meanwhile, so a picture is described
 * at most once. A provider failure keeps the picture and waits 1, 2, 4…
 * minutes. With item descriptions off, or no vision connector, the run does
 * nothing and the pictures wait. Item descriptions belong to no playthrough,
 * so a save or load changes nothing here. The hourly limit is applied when the
 * item is claimed, before the game draws it.
 */
declare(strict_types=1);

namespace Chim\Workers\ItemPictures;

use Chim\Core\Entities\System\IttConnector;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Drivers\Itt\SceneDescription;
use Chim\Lib\Logger;
use Chim\Managers\CharacterManager\NpcVision;
use Chim\Managers\VisionManager\ItemVision;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use Closure;

final class ItemPicturesWorker implements WorkerInterface
{
    public const NAME = 'item-pictures';

    private readonly ?Closure $describer;

    /**
     * Uses the default vision connector rule unless a test passes its own describer and ItemVision.
     *
     * @param (callable(string, string): string)|null $describer Describes a JPEG with an instruction.
     */
    public function __construct(private readonly ?ItemVision $vision = null, ?callable $describer = null)
    {
        $this->describer = $describer === null ? null : Closure::fromCallable($describer);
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
        return 'Describes the item pictures the game sent, so NPCs know what items look like.';
    }

    /**
     * Counts the queued pictures not waiting to retry.
     */
    public function pendingUnits(): int
    {
        $waiting = WorkerUnit::findWaitingKeys(self::NAME);

        return count(array_filter($this->vision()->queuedPictures(), static fn (string $path): bool => !in_array(basename($path), $waiting, true)));
    }

    /**
     * Describes queued pictures, oldest first, until none is left or a limit is reached.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $vision = $this->vision();
        if (!$vision->enabled()) {
            return WorkerReport::idle(self::NAME, 'disabled');
        }
        $describer = $this->describer ?? self::defaultDescriber();
        if ($describer === null) {
            return WorkerReport::idle(self::NAME, 'no_connector');
        }
        // One picture is described at a time on this server, whoever started the run.
        if (!WorkerUnit::tryLock(self::NAME, 0)) {
            return WorkerReport::idle(self::NAME, 'locked');
        }
        $report = new WorkerReport(self::NAME);
        $waiting = WorkerUnit::findWaitingKeys(self::NAME);
        $attempted = 0;
        $remaining = 0;
        try {
            foreach ($vision->queuedPictures() as $path) {
                $unit = basename($path);
                if (in_array($unit, $waiting, true)) {
                    continue;
                }
                if ($limits->reached($attempted)) {
                    $remaining++;
                    continue;
                }
                $attempted++;
                $answer = $vision->describeQueued($path, $describer);
                if ($answer['outcome'] === 'model_busy') {
                    return $report->deferred();
                }
                if ($answer['keep']) {
                    WorkerUnit::recordFailure(self::NAME, $unit, $answer['outcome']);
                    $report->addFailure($answer['item'], $answer['outcome']);
                    continue;
                }
                @unlink($path);
                WorkerUnit::clear(self::NAME, $unit);
                Logger::log(Logger::INFO, 'ItemVision', sprintf('item=%s queued picture outcome=%s', $answer['item'], $answer['outcome']));
                if ($answer['outcome'] === 'stored') {
                    $report->unitsDone++;
                } else {
                    $report->unitsSkipped++;
                }
            }
        } finally {
            WorkerUnit::unlock(self::NAME, 0);
        }

        return $report->finish($remaining);
    }

    /**
     * Returns the ItemVision this worker uses.
     */
    private function vision(): ItemVision
    {
        return $this->vision ?? new ItemVision();
    }

    /**
     * Returns a describer for the connector the default vision rule chooses, or null when it chooses none.
     *
     * @return (Closure(string, string): string)|null
     */
    private static function defaultDescriber(): ?Closure
    {
        $connectorId = NpcVision::connectorFor(null)['connector_id'];
        $connector = $connectorId === null ? null : IttConnector::findById($connectorId);

        return $connector === null
            ? null
            : static fn (string $jpeg, string $instruction): string => SceneDescription::describe($connector, $jpeg, $instruction, background: true);
    }
}
