<?php

/**
 * "Sync now" and "Rebuild digests" for the Memories page: ask the worker supervisor to run the memory chain at once.
 *
 * Nothing here calls an LLM. The memory workers already do only what is
 * missing and run one bounded pass at a time (workers/README.md), so Sync now
 * only writes their wake signals (WorkerWake); the supervisor runs them on its
 * next check, in chain order. A second press, or a page reload, can never pay
 * twice for the same work. The workers serve the active playthrough only, so
 * both actions refuse any other one.
 *
 * Rebuild digests removes every stored middle-term digest of one NPC (written
 * to the edit audit with their text) and wakes the middle-term worker, which
 * writes a new one from the memories it remembers, forgotten ones left out.
 */
declare(strict_types=1);

namespace Chim\Managers\MemoryManager;

use Chim\Core\DbManager\Dao\EditArchiveDAO;
use Chim\Core\DbManager\Dao\MemoryRecordDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Workers\IndividualMemory\IndividualMemoryWorker;
use Chim\Workers\MemoryContext\MemoryContextWorker;
use Chim\Workers\MemoryEmbedding\MemoryEmbeddingWorker;
use Chim\Workers\MemorySources\MemorySourcesWorker;
use Chim\Workers\MiddleTerm\MiddleTermMemoryWorker;
use Chim\Workers\Supervisor\WorkerSupervisor;
use Chim\Workers\Supervisor\WorkerWake;
use Chim\Workers\WorkerRegistry;
use Throwable;

final class MemorySync
{
    // The memory chain, in the order each worker makes what the next one reads (bin/worker-supervisor.php).
    public const CHAIN = [
        MemoryContextWorker::NAME => 'Summaries of recent events',
        MemorySourcesWorker::NAME => 'Diaries and letters to remember',
        IndividualMemoryWorker::NAME => 'NPC memories to write',
        MemoryEmbeddingWorker::NAME => 'Memories to make searchable',
        MiddleTermMemoryWorker::NAME => 'Recollections',
    ];

    public function __construct(private readonly WorkerWake $wake = new WorkerWake())
    {
    }

    /**
     * Returns whether the playthrough is the active one, the supervisor's state and each worker's pending count.
     *
     * @return array{active: bool, supervisor: string, workers: list<array{name: string, label: string, pending: int|null}>}
     */
    public function status(string $playthroughId): array
    {
        $active = Playthrough::findActiveId() === $playthroughId;
        $workers = [];
        foreach (self::CHAIN as $name => $label) {
            $pending = null;
            if ($active && in_array($name, WorkerRegistry::names(), true)) {
                try {
                    $pending = WorkerRegistry::create($name)->pendingUnits();
                } catch (Throwable $exception) {
                    Logger::log(Logger::WARN, 'MemorySync', "pending_unreadable {$name} (" . $exception::class . ')');
                }
            }
            $workers[] = ['name' => $name, 'label' => $label, 'pending' => $pending];
        }

        return ['active' => $active, 'supervisor' => self::supervisorState(), 'workers' => $workers];
    }

    /**
     * Wakes the memory chain for the active playthrough; returns the workers signalled, or null when it is not active.
     *
     * @return list<string>|null
     */
    public function syncNow(string $playthroughId): ?array
    {
        if (Playthrough::findActiveId() !== $playthroughId) {
            return null;
        }
        $signalled = [];
        foreach (array_keys(self::CHAIN) as $name) {
            if ($this->wake->signal($name)) {
                $signalled[] = $name;
            }
        }
        Logger::log(Logger::INFO, 'MemorySync', 'sync_now (' . count($signalled) . ' workers woken)');

        return $signalled;
    }

    /**
     * Removes every stored digest of one NPC at the witnessed latest key and wakes the middle-term worker.
     *
     * Outcomes: accepted (with the number removed), not_active, and the
     * digest store's own refusals (EditError 404 or 409) as exceptions.
     *
     * @return array{outcome: string, removed?: int, audit_id?: string}
     */
    public function rebuildDigests(string $playthroughId, int $characterId, string $expectedGamets, string $channel, ?string $remote): array
    {
        if (Playthrough::findActiveId() !== $playthroughId) {
            return ['outcome' => 'not_active'];
        }
        $removed = MemoryRecordDAO::clearAllDigests($playthroughId, (string) $characterId, $expectedGamets);
        if ($removed === null) {
            return ['outcome' => 'not_found'];
        }
        $connection = Database::getEntityManager()->getConnection();
        $auditId = EditArchiveDAO::audit(
            $connection,
            $playthroughId,
            $channel,
            $remote,
            'digest.rebuild',
            'digest',
            [(string) $characterId],
            ['character_id' => $characterId, 'digests' => $removed],
            ['character_id' => $characterId, 'digests' => []]
        );
        $this->wake->signal(MiddleTermMemoryWorker::NAME);

        return ['outcome' => 'accepted', 'removed' => count($removed), 'audit_id' => $auditId];
    }

    /**
     * Reads the supervisor heartbeat: running, stopped or not_running.
     */
    private static function supervisorState(): string
    {
        $heartbeat = is_file(WorkerSupervisor::HEARTBEAT_FILE)
            ? json_decode((string) @file_get_contents(WorkerSupervisor::HEARTBEAT_FILE), true)
            : null;
        $updatedAt = is_array($heartbeat) ? (int) ($heartbeat['updated_at_unix'] ?? 0) : 0;
        if ($updatedAt === 0) {
            return 'not_running';
        }

        return time() - $updatedAt > WorkerSupervisor::HEARTBEAT_STALE_SECONDS ? 'stopped' : 'running';
    }
}
