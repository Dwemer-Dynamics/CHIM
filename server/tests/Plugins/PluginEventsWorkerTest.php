<?php

declare(strict_types=1);

namespace Chim\Tests\Plugins;

use Chim\Core\Entities\System\Plugin;
use Chim\Core\Entities\System\PluginEvent;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughDeletedEvent;
use Chim\Managers\PluginManager\DatabaseEventQueue;
use Chim\Managers\PluginManager\PluginFailures;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\PluginManager\PluginRegistry;
use Chim\Managers\PluginManager\PluginState;
use Chim\Managers\PluginManager\ManifestReader;
use Chim\Tests\Plugins\Support\FixtureLog;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Chim\Workers\PluginEvents\PluginEventsWorker;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class PluginEventsWorkerTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/Fixtures/plugins';
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';

    private ?PostgresTestSchema $schema = null;

    private string $registryFile;

    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        FixtureLog::reset();
        $this->registryFile = sys_get_temp_dir() . '/chim-registry-' . bin2hex(random_bytes(4)) . '.php';
    }

    protected function tearDown(): void
    {
        $this->schema?->drop();
        @unlink($this->registryFile);
    }

    public function testQueuedEventsAreDeliveredAndRemoved(): void
    {
        $host = $this->host(['watcher']);
        $host->defer(Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent('p7', 'now'));
        $host->defer(Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent('p8', 'now'));
        $worker = new PluginEventsWorker($host);
        self::assertSame(2, $worker->pendingUnits());

        $report = $worker->run(new WorkerLimits(10));

        self::assertSame(WorkerReport::DONE, $report->status());
        self::assertSame(2, $report->unitsDone);
        self::assertSame(['deleted:p7', 'deleted:p8'], FixtureLog::$events);
        self::assertSame(0, $this->rowCount());
    }

    public function testTheUnitLimitLeavesTheRestPending(): void
    {
        $host = $this->host(['watcher']);
        $host->defer(Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent('p7', 'now'));
        $host->defer(Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent('p8', 'now'));

        $report = (new PluginEventsWorker($host))->run(new WorkerLimits(1));

        self::assertSame(WorkerReport::MORE_PENDING, $report->status());
        self::assertSame(['deleted:p7'], FixtureLog::$events);
        self::assertSame(1, $this->rowCount());
    }

    public function testAFailedEventWaitsAndIsGivenUpAfterTooManyAttempts(): void
    {
        $host = $this->host(['watcher']);
        $host->defer(Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent('unlucky', 'now'));
        $worker = new PluginEventsWorker($host);

        $report = $worker->run(new WorkerLimits(10));
        self::assertSame(1, $report->unitsFailed);
        self::assertSame(WorkerReport::DONE, $report->status(), 'The failed event waits, so nothing is due now.');
        $row = $this->schema->connection->fetchAssociative('SELECT attempts, last_error, failed_at FROM core_plugin_events');
        self::assertSame(1, (int) $row['attempts']);
        self::assertStringContainsString('unlucky playthrough', (string) $row['last_error']);
        self::assertNull($row['failed_at']);

        for ($attempt = 2; $attempt <= PluginEventsWorker::MAX_ATTEMPTS; $attempt++) {
            $this->schema->connection->executeStatement("UPDATE core_plugin_events SET available_at = NOW() - INTERVAL '1 second'");
            $worker->run(new WorkerLimits(10));
        }
        self::assertNotNull($this->schema->connection->fetchOne('SELECT failed_at FROM core_plugin_events'));
        self::assertSame(['watcher' => ['waiting' => 0, 'failed' => 1]], PluginEvent::countByPlugin());

        self::assertSame(1, PluginEvent::retryFailed('watcher', new DateTimeImmutable()));
        self::assertSame(1, $worker->pendingUnits());
    }

    public function testEventsOfAnPluginNoLongerEnabledAreDropped(): void
    {
        $this->host(['watcher'])->defer(Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent('p7', 'now'));

        $report = (new PluginEventsWorker($this->host(['alpha'])))->run(new WorkerLimits(10));

        self::assertSame(1, $report->unitsSkipped);
        self::assertSame([], FixtureLog::$events);
        self::assertSame(0, $this->rowCount());
    }

    public function testEventsOfAPluginStoppedOnlyInThisProcessAreKeptWhileItIsEnabled(): void
    {
        Plugin::create('watcher', 'Watcher', '1.0.0', PluginState::Enabled->value, null, new DateTimeImmutable());
        $host = $this->host(['watcher'], switchOff: true);
        $host->defer(Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent('unlucky', 'now'));
        $host->defer(Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent('p8', 'now'));

        $report = (new PluginEventsWorker($host))->run(new WorkerLimits(10));

        // The first failure stops it here, but the switch-off is not in the database: p8 waits for a retry.
        self::assertSame(2, $report->unitsFailed);
        self::assertSame([], FixtureLog::$events);
        self::assertSame(2, $this->rowCount());
    }

    public function testOnlyTheFirstActivationStartsAPlaythrough(): void
    {
        self::assertTrue(Playthrough::recordSave(self::PLAYTHROUGH, 10, 50)['started']);
        self::assertFalse(Playthrough::recordSave(self::PLAYTHROUGH, 20, 50)['started']);
        self::assertFalse(Playthrough::restoreLoad(self::PLAYTHROUGH, 10)['started']);
        self::assertTrue(Playthrough::restoreLoad('9a2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77', 5)['started']);
    }

    /**
     * Counts the rows of the queue.
     */
    private function rowCount(): int
    {
        return (int) $this->schema?->connection->fetchOne('SELECT COUNT(*) FROM core_plugin_events');
    }

    /**
     * Builds a host for fixture plugins that stores deferred events in the test schema.
     *
     * @param list<string> $ids
     * @param bool $switchOff Whether every failure switches the plugin off in this process.
     */
    private function host(array $ids, bool $switchOff = false): PluginHost
    {
        $reader = new ManifestReader();
        $manifests = array_map(static fn (string $id) => $reader->read(self::FIXTURES . '/' . $id), $ids);
        PluginRegistry::build($manifests, [], self::FIXTURES)->writeTo($this->registryFile);
        $failures = new class ($switchOff) implements PluginFailures {
            public function __construct(private readonly bool $switchOff)
            {
            }

            public function record(string $id, string $error): bool
            {
                return $this->switchOff;
            }
        };

        return new PluginHost(PluginRegistry::load($this->registryFile), self::FIXTURES, $failures, 50, new DatabaseEventQueue());
    }
}
