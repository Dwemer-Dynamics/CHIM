<?php

/**
 * Copies the entries of diaries, inner thoughts, letters and other written sources into long-term memory.
 *
 * The equivalent of the old PackIntoSummary(true). No LLM is involved: an
 * entry becomes one memory with its own text. Each batch of one source is a
 * unit of work. Entries already copied are never copied again, because their
 * source_key can only be stored once.
 */
declare(strict_types=1);

namespace Chim\Workers\MemorySources;

use Chim\Core\Entities\System\Memory;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Lib\Logger;
use Chim\Managers\PluginManager\CoreEvents;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use RuntimeException;
use Throwable;

final class MemorySourcesWorker implements WorkerInterface
{
    public const NAME = 'memory-sources';

    // Entries copied per unit of work.
    private const BATCH_SIZE = 200;

    /** @var array<int, MemorySourceInterface> */
    private readonly array $sources;

    /**
     * Uses the given sources, or else the registered ones.
     *
     * @param array<int, MemorySourceInterface>|null $sources
     */
    public function __construct(?array $sources = null)
    {
        $this->sources = $sources ?? self::defaultSources();
    }

    /**
     * Returns the sources the application has; each subsystem adds its adapter here when it exists.
     *
     * @return array<int, MemorySourceInterface>
     */
    public static function defaultSources(): array
    {
        // Diary entries and letters are written once and never changed, so their row IDs are stable source keys.
        return [new BglDiarySource(), new BglLetterSource()];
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
        return 'Copies diaries, inner thoughts, letters and other written sources into long-term memory (no LLM).';
    }

    /**
     * Counts the batches waiting to be copied, over every source.
     */
    public function pendingUnits(): int
    {
        $playthroughId = Playthrough::findActiveId();
        if ($playthroughId === null) {
            return 0;
        }

        return array_sum(array_map(
            static fn (MemorySourceInterface $source): int => (int) ceil($source->countNew($playthroughId) / self::BATCH_SIZE),
            $this->sources
        ));
    }

    /**
     * Copies batches from each source in turn until nothing is left or a limit is reached.
     *
     * The raw timeline control values are captured before each batch is
     * asked for. A batch is stored, all of it in one transaction, only while
     * those values hold and every entry names the captured playthrough and
     * this source with a source key; otherwise nothing of it is stored and
     * the run stops (a stale batch is skipped, not recorded as a failure).
     * The source interface does not promise its rows are still unchanged at
     * that point: an adapter added later must give stable source keys and
     * be revalidated here before it is registered.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $playthroughId = Playthrough::findActiveId();
        if ($playthroughId === null) {
            return WorkerReport::idle(self::NAME, 'no active playthrough');
        }

        $report = new WorkerReport(self::NAME);
        $waiting = WorkerUnit::findWaitingKeys(self::NAME);
        $attempted = 0;
        foreach ($this->sources as $source) {
            $unitKey = $source->sourceType();
            if (in_array($unitKey, $waiting, true)) {
                $report->unitsSkipped++;
                continue;
            }
            while (!$limits->reached($attempted)) {
                $capture = null;
                try {
                    $capture = Playthrough::captureWorkerControl();
                    if ($capture['playthrough_id'] !== $playthroughId) {
                        $report->unitsSkipped++;
                        break 2;
                    }
                    $entries = $source->newEntries($playthroughId, self::BATCH_SIZE);
                    if ($entries === []) {
                        break;
                    }
                    // Only a batch with something to copy counts against the unit limit.
                    $attempted++;
                    foreach ($entries as $entry) {
                        if (($entry['playthrough_id'] ?? null) !== $playthroughId || ($entry['source_type'] ?? null) !== $unitKey
                            || !is_string($entry['source_key'] ?? null) || $entry['source_key'] === '') {
                            throw new RuntimeException("Source {$unitKey} returned an entry of another playthrough or source, or without a source key.");
                        }
                    }
                    $published = Playthrough::withCurrentWorkerCapture($capture, static function () use ($entries, $unitKey): void {
                        Memory::recordCopies($entries);
                        WorkerUnit::clear(self::NAME, $unitKey);
                    });
                    if ($published['outcome'] !== Playthrough::ACCEPTED) {
                        $report->unitsSkipped++;
                        break 2;
                    }
                    $report->unitsDone++;
                    CoreEvents::memoriesStored($playthroughId, $unitKey, array_values(array_unique(array_column($entries, 'source_key'))));
                } catch (Throwable $exception) {
                    $recorded = $capture === null ? ['outcome' => Playthrough::REJECTED] : Playthrough::withCurrentWorkerCapture(
                        $capture,
                        static fn () => WorkerUnit::recordFailure(self::NAME, $unitKey, $exception->getMessage())
                    );
                    $report->addFailure($unitKey, $exception->getMessage());
                    Logger::log(Logger::ERROR, 'MemorySourcesWorker', "Source {$unitKey} failed: {$exception->getMessage()}"
                        . ($recorded['outcome'] === Playthrough::ACCEPTED ? '' : ' (not recorded: the load changed)'));
                    break;
                }
            }
        }

        return $report->finish($this->pendingUnits());
    }
}
