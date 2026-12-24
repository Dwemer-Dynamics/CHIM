<?php

/**
 * Tests copying written sources (diaries, letters) into long-term memory, against PostgreSQL.
 */
declare(strict_types=1);

namespace Chim\Tests\Workers;

use Chim\Core\Entities\System\Memory;
use Chim\Tests\Workers\Support\WorkerDatabase;
use Chim\Workers\MemorySources\MemorySourceInterface;
use Chim\Workers\MemorySources\MemorySourcesWorker;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use PHPUnit\Framework\TestCase;

final class MemorySourcesWorkerTest extends TestCase
{
    private ?WorkerDatabase $database = null;

    /**
     * Creates the tables, or skips when PostgreSQL is unavailable.
     */
    protected function setUp(): void
    {
        $this->database = WorkerDatabase::create();
        if ($this->database === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    /**
     * Entries are copied once with their owner and characters; running again copies nothing new.
     */
    public function testEntriesAreCopiedOnce(): void
    {
        $lydia = $this->database->addNpc('Lydia');
        $faendal = $this->database->addNpc('Faendal');
        $diaries = $this->source('diary', [
            [1, 1000, 'Dear diary, I met the Dragonborn.', $lydia, [$lydia]],
            [2, 2000, 'Dear diary, Faendal was rude.', $lydia, [$lydia]],
        ]);
        $letters = $this->source('letter', [[7, 1500, 'Lydia wrote to Faendal.', null, [$lydia, $faendal]]]);
        $worker = new MemorySourcesWorker([$diaries, $letters]);
        $this->assertSame(2, $worker->pendingUnits());

        $report = $worker->run(new WorkerLimits(10));
        $again = $worker->run(new WorkerLimits(10));

        $this->assertSame(2, $report->unitsDone);
        $this->assertSame(WorkerReport::DONE, $report->status());
        $this->assertSame(0, $again->unitsDone);
        $this->assertSame(3, $this->database->count('core_memory'));
        $faendalRemembers = Memory::findRememberedAfter(WorkerDatabase::PLAYTHROUGH, $faendal, -1, 10);
        $this->assertSame(['Lydia wrote to Faendal.'], array_map(static fn (Memory $memory): string => $memory->getText(), $faendalRemembers));
        $this->assertCount(3, Memory::findRememberedAfter(WorkerDatabase::PLAYTHROUGH, $lydia, -1, 10));
    }

    /**
     * Copied entries take part in the timeline: a load deletes the ones after the save.
     */
    public function testLoadDeletesLaterCopies(): void
    {
        $lydia = $this->database->addNpc('Lydia');
        $worker = new MemorySourcesWorker([$this->source('diary', [[1, 1000, 'Early', $lydia, [$lydia]], [2, 3000, 'Late', $lydia, [$lydia]]])]);
        $worker->run(new WorkerLimits(10));
        $this->database->save(2000);

        $this->database->load(2000);

        $this->assertSame(1, $this->database->count('core_memory'));
    }

    /**
     * With no sources there is nothing to do.
     */
    public function testWithoutSourcesNothingIsPending(): void
    {
        $worker = new MemorySourcesWorker();

        $this->assertSame(0, $worker->pendingUnits());
        $this->assertSame(WorkerReport::DONE, $worker->run(new WorkerLimits(1))->status());
    }

    /**
     * Builds a source adapter over fixed entries: [id, gamets, text, owner, characters].
     *
     * Like a real adapter, it lists only the entries whose key is not in core_memory yet.
     *
     * @param array<int, array{0: int, 1: int, 2: string, 3: int|null, 4: array<int, int>}> $rows
     */
    private function source(string $type, array $rows): MemorySourceInterface
    {
        $connection = $this->database->connection;

        return new class ($type, $rows, $connection) implements MemorySourceInterface {
            /**
             * Keeps the type, the entries and the connection used to see what was copied.
             *
             * @param array<int, array{0: int, 1: int, 2: string, 3: int|null, 4: array<int, int>}> $rows
             */
            public function __construct(private readonly string $type, private readonly array $rows, private readonly \Doctrine\DBAL\Connection $connection)
            {
            }

            /**
             * Returns the source type.
             */
            public function sourceType(): string
            {
                return $this->type;
            }

            /**
             * Counts the entries not copied yet.
             */
            public function countNew(string $playthroughId): int
            {
                return count($this->newEntries($playthroughId, PHP_INT_MAX));
            }

            /**
             * Returns the entries not copied yet, as memory rows.
             */
            public function newEntries(string $playthroughId, int $limit): array
            {
                $copied = $this->connection->fetchFirstColumn(
                    'SELECT source_key FROM core_memory WHERE playthrough_id = :playthrough AND source_type = :type',
                    ['playthrough' => $playthroughId, 'type' => $this->type]
                );
                $entries = [];
                foreach ($this->rows as [$id, $gamets, $text, $owner, $characters]) {
                    if (!in_array((string) $id, $copied, true)) {
                        $entries[] = [
                            'playthrough_id' => $playthroughId, 'gamets' => $gamets, 'gametm' => 0, 'source_type' => $this->type,
                            'source_key' => (string) $id, 'source_id' => $id, 'owner_character_id' => $owner,
                            'character_ids' => $characters, 'location_id' => null, 'text' => $text, 'tags' => '',
                        ];
                    }
                }

                return array_slice($entries, 0, $limit);
            }
        };
    }
}
