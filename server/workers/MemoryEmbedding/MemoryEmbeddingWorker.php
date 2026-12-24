<?php

/**
 * Gives long-term memories the embedding that memory search compares with the player's line, using MiniMe.
 *
 * A memory needs one when its 384-number vector is missing and no other model
 * name is stored on the row. Vectors already named minime-384 are kept.
 * Vectors named for another model, including anything in the 768 column, are
 * left as they are and are not searched as minime-384. The worker does
 * nothing while MiniMe is off, before any memory is read and again before
 * every MiniMe call, so turning MiniMe off during a run stops the calls.
 * Memory search then uses full-text search only.
 */
declare(strict_types=1);

namespace Chim\Workers\MemoryEmbedding;

use Chim\Core\Entities\System\Memory;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\MemoryManager\MiniMe\MiniMeClient;
use Chim\Managers\MemoryManager\MiniMe\MiniMeClientInterface;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use Throwable;

final class MemoryEmbeddingWorker implements WorkerInterface
{
    public const NAME = 'memory-embedding';

    // Memories embedded per unit of work.
    private const BATCH_SIZE = 50;
    // Background work can wait longer for MiniMe than a dialogue can.
    private const TIMEOUT_MS = 10000;
    // Only one run embeds at a time, so two runs never embed the same memories.
    private const LOCK = 0;

    /**
     * Uses the given MiniMe client, or else the configured one.
     */
    public function __construct(
        private readonly ?MiniMeClientInterface $miniMe = null,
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
        return 'Adds the MiniMe embedding that memory search needs to each long-term memory.';
    }

    /**
     * Counts the batches of memories still waiting for a minime-384 vector; none while MiniMe is off.
     */
    public function pendingUnits(): int
    {
        if ($this->client() === null) {
            return 0;
        }

        return (int) ceil(Memory::countUnembedded(Memory::EMBEDDING_DIMENSIONS, Memory::EMBEDDING_MODEL) / self::BATCH_SIZE);
    }

    /**
     * Embeds batches of memories, newest first, until none is left or a limit is reached.
     *
     * A memory MiniMe cannot embed waits before it is tried again, and the
     * run stops there, since MiniMe is most likely down. With MiniMe off the
     * run is idle before any memory is read and before any MiniMe call.
     * Turned off during a run, it stops before the next memory and keeps what
     * was already stored. A saved embedding size or embedding switch does not
     * change this.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $miniMe = $this->client();
        if ($miniMe === null) {
            return WorkerReport::idle(self::NAME, 'MiniMe is not enabled');
        }
        if ($miniMe->modelName() !== Memory::EMBEDDING_MODEL) {
            return WorkerReport::idle(self::NAME, 'MiniMe is not ' . Memory::EMBEDDING_MODEL);
        }
        if (!WorkerUnit::tryLock(self::NAME, self::LOCK)) {
            return WorkerReport::idle(self::NAME, 'another run is embedding memories');
        }

        $report = new WorkerReport(self::NAME);
        try {
            $attempted = 0;
            while (!$limits->reached($attempted)) {
                if (!$this->stillEnabled($report)) {
                    break;
                }
                $batch = $this->nextBatch();
                if ($batch === []) {
                    break;
                }
                $attempted++;
                if (!$this->embedBatch($batch, $miniMe, $report)) {
                    break;
                }
                $report->unitsDone++;
            }
        } finally {
            WorkerUnit::unlock(self::NAME, self::LOCK);
        }

        return $report->finish($this->pendingUnits());
    }

    /**
     * Returns the next memories to embed, leaving out those waiting after a failure.
     *
     * @return array<int, array{id: int, text: string}>
     */
    private function nextBatch(): array
    {
        $waiting = WorkerUnit::findWaitingKeys(self::NAME);
        $memories = array_filter(
            Memory::findUnembedded(Memory::EMBEDDING_DIMENSIONS, Memory::EMBEDDING_MODEL, self::BATCH_SIZE + count($waiting)),
            static fn (array $memory): bool => !in_array("memory:{$memory['id']}", $waiting, true)
        );

        return array_slice(array_values($memories), 0, self::BATCH_SIZE);
    }

    /**
     * Embeds and stores each memory of a batch; returns false when one failed, MiniMe was turned off, the load changed or its text changed, which ends the run.
     *
     * The queue spans every playthrough, as before. Right before each embed
     * the raw timeline control values and the memory's own row (ID,
     * playthrough, text, tags) are captured in one short transaction; the
     * vector, made from the text and its tags (Memory::embeddingInput()), is
     * stored only while those control values hold and the exact row still
     * has that text and those tags and no other model's vector, so a load, a deletion, an
     * edit or a foreign vector meanwhile stores nothing and never recreates
     * a row; such a stale memory is counted as skipped, not done, and the
     * run stops. A memory gone before its capture is skipped without calling
     * MiniMe.
     *
     * @param array<int, array{id: int, text: string}> $batch
     */
    private function embedBatch(array $batch, MiniMeClientInterface $miniMe, WorkerReport $report): bool
    {
        foreach ($batch as $memory) {
            // Turned off since the last memory: stop before capturing or embedding, keeping what is stored.
            if (!$this->stillEnabled($report)) {
                return false;
            }
            $unitKey = "memory:{$memory['id']}";
            $capture = Playthrough::captureWorkerControl(static fn (): ?array => Memory::captureEmbeddingWork($memory['id']));
            $work = $capture['input'];
            if ($work === null) {
                continue;
            }
            $embedding = $miniMe->embed(Memory::embeddingInput($work['text'], $work['tags']));
            if ($embedding === null || count($embedding) !== Memory::EMBEDDING_DIMENSIONS) {
                $error = 'MiniMe returned no embedding of ' . Memory::EMBEDDING_DIMENSIONS . ' dimensions';
                $recorded = Playthrough::withCurrentWorkerCapture(
                    $capture,
                    static fn () => WorkerUnit::recordFailure(self::NAME, $unitKey, $error)
                );
                $report->addFailure($unitKey, $error);
                Logger::log(Logger::ERROR, 'MemoryEmbeddingWorker', "{$unitKey}: {$error}"
                    . ($recorded['outcome'] === Playthrough::ACCEPTED ? '' : ' (not recorded: the load changed)'));
                return false;
            }
            $published = Playthrough::withCurrentWorkerCapture($capture, static function () use ($work, $embedding, $unitKey): bool {
                if (!Memory::commitEmbedding($work, Memory::EMBEDDING_DIMENSIONS, $embedding, Memory::EMBEDDING_MODEL)) {
                    return false;
                }
                WorkerUnit::clear(self::NAME, $unitKey);

                return true;
            });
            // A newer load, a foreign vector, or a text edited or deleted since capture (nothing written), is stale, not a failure:
            // this run stops and the next run captures the memory again.
            if ($published['outcome'] !== Playthrough::ACCEPTED || $published['result'] !== true) {
                $report->unitsSkipped++;
                return false;
            }
        }

        return true;
    }

    /**
     * Reports whether MiniMe is still on, read fresh with no lock (none is held across the /embed call).
     *
     * A failed read counts as a failure of the switch and as off, so the run stops.
     * Saved embedding settings are not read.
     */
    private function stillEnabled(WorkerReport $report): bool
    {
        try {
            return ConfigManager::getMiniMeUrl() !== null;
        } catch (Throwable $readError) {
            $report->addFailure(ConfigManager::MINIME_ENABLED, $readError->getMessage());
            Logger::log(Logger::ERROR, 'MemoryEmbeddingWorker', 'Reading ' . ConfigManager::MINIME_ENABLED . " failed: {$readError->getMessage()}");
            return false;
        }
    }

    /**
     * Returns the MiniMe client, or null when MiniMe is off.
     */
    private function client(): ?MiniMeClientInterface
    {
        if ($this->miniMe === null) {
            return MiniMeClient::fromConfig(self::TIMEOUT_MS);
        }

        return ConfigManager::getMiniMeUrl() === null ? null : $this->miniMe;
    }
}
