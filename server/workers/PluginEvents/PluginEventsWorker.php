<?php

/**
 * Hands deferred plugin events (dialogue.reply.completed, memory.recorded...) to the plugins that wait for them.
 *
 * Each row of core_plugin_events is one event for one plugin, and one
 * unit of work. A delivered row is deleted. A failed delivery is retried
 * later, waiting longer each time, and given up after MAX_ATTEMPTS failures
 * ("php bin/plugins.php retry-events" makes those deliverable again).
 * Rows of a plugin that is no longer enabled, or no longer declares the
 * hook, are dropped. That includes a plugin switched off automatically
 * (auto_disabled): enabling it again starts with an empty queue, so it never
 * gets a burst of old events, and the queue never holds rows nobody reads. Delivery is at least once: a handler may see the same
 * event again after a failure, so it must tolerate repeats.
 *
 * It also sends the delayed game pushes of plugins (notify and
 * sendModEvent with delay_seconds) once they are due, and drops those whose
 * load ended meanwhile (GameBridge::deliverDue).
 */
declare(strict_types=1);

namespace Chim\Workers\PluginEvents;

use Chim\Core\Entities\System\Plugin;
use Chim\Core\Entities\System\PluginEvent;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Managers\PluginManager\Api\DeferredEvent;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\DeliveryOutcome;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\PluginManager\PluginState;
use Chim\Managers\PluginManager\GameBridge;
use Chim\Lib\Logger;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

final class PluginEventsWorker implements WorkerInterface
{
    public const NAME = 'plugin-events';
    public const MAX_ATTEMPTS = 5;

    // Rows read from the queue at a time.
    private const BATCH = 50;

    /**
     * Uses the given host; null means the process's shared host.
     */
    public function __construct(private readonly ?PluginHost $host = null)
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
        return 'Hands deferred events (replies completed, NPCs registered, game events...) to the plugins that wait for them.';
    }

    /**
     * Counts the events that may be delivered now, and the delayed game pushes that are due.
     */
    public function pendingUnits(): int
    {
        return PluginEvent::countDue(self::now()) + GameBridge::countDue();
    }

    /**
     * Delivers due events, oldest first, until none is left or a limit is reached.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $host = $this->host ?? PluginHost::shared();
        $report = new WorkerReport(self::NAME);
        $attempted = 0;
        $locked = [];
        // Due game pushes go first: they are short and their moment matters. A failure here never stops event delivery.
        try {
            $report->unitsDone += (new GameBridge())->deliverDue();
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'Plugins', 'Delayed game pushes not sent: ' . $exception->getMessage());
        }

        while (!$limits->reached($attempted)) {
            $ids = PluginEvent::findDueIds(self::now(), self::BATCH, $locked);
            if ($ids === []) {
                break;
            }
            foreach ($ids as $id) {
                if ($limits->reached($attempted)) {
                    break 2;
                }
                if (!WorkerUnit::tryLock(self::NAME, $id)) {
                    $locked[] = $id;
                    $report->unitsSkipped++;
                    continue;
                }
                try {
                    $attempted++;
                    $this->deliverOne($host, $id, $report);
                } finally {
                    WorkerUnit::unlock(self::NAME, $id);
                }
            }
        }

        return $report->finish(max(0, PluginEvent::countDue(self::now()) - count($locked)));
    }

    /**
     * Delivers one locked row and deletes it, drops it, or schedules a retry.
     */
    private function deliverOne(PluginHost $host, int $id, WorkerReport $report): void
    {
        // Another run may have delivered it between the read and the lock.
        $row = PluginEvent::find($id);
        if ($row === null || $row->getFailedAt() !== null || $row->getAvailableAt() > self::now()) {
            $report->unitsSkipped++;
            return;
        }

        $unit = "{$row->getPluginId()} {$row->getHook()} #{$id}";
        try {
            $outcome = $host->deliver($row->getPluginId(), $row->getHook(), self::payloadOf($row));
            $error = $host->lastFailure() ?? 'The handler failed.';
        } catch (Throwable $exception) {
            // A payload that cannot be rebuilt will never be delivered.
            $outcome = DeliveryOutcome::Failed;
            $error = $exception->getMessage();
        }

        if ($outcome === DeliveryOutcome::Stopped) {
            // Stopped here only (a failed register(), or a switch-off not saved yet): keep the event while it is enabled.
            if (Plugin::find($row->getPluginId())?->getState() === PluginState::Enabled->value) {
                Logger::log(Logger::WARN, 'Plugins', "Plugin '{$row->getPluginId()}' is stopped in this worker but still enabled; '{$row->getHook()}' #{$id} is kept for a retry.");
                $outcome = DeliveryOutcome::Failed;
            } else {
                $outcome = DeliveryOutcome::Unavailable;
            }
        }

        if ($outcome === DeliveryOutcome::Failed) {
            PluginEvent::recordFailure($id, $error, self::MAX_ATTEMPTS, self::now());
            $report->addFailure($unit, $error);
            return;
        }

        PluginEvent::remove($id);
        if ($outcome === DeliveryOutcome::Delivered) {
            $report->unitsDone++;
        } else {
            $report->unitsSkipped++;
        }
    }

    /**
     * Rebuilds the payload object of a stored row.
     *
     * @throws InvalidArgumentException When the hook is unknown or the stored data does not fit its payload.
     */
    private static function payloadOf(PluginEvent $row): DeferredEvent
    {
        $class = Hooks::DEFERRED_PAYLOADS[$row->getHook()]
            ?? throw new InvalidArgumentException("'{$row->getHook()}' is not a deferred event.");

        return $class::fromArray($row->getPayload());
    }

    /**
     * Returns the current time in UTC.
     */
    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
