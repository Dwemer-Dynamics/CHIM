<?php

declare(strict_types=1);

namespace Chim\Tests\Plugins;

use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\DialogueReplyCompletedEvent;
use Chim\Managers\PluginManager\Api\Payload\DialogueReplyPayload;
use Chim\Managers\PluginManager\Api\Payload\DiaryPublishedEvent;
use Chim\Managers\PluginManager\Api\Payload\GameEventRecordedEvent;
use Chim\Managers\PluginManager\Api\Payload\MemoryRecordedEvent;
use Chim\Managers\PluginManager\Api\Payload\NpcPlanFinishedEvent;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughDeletedEvent;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughStartedEvent;
use Chim\Managers\PluginManager\Api\Payload\SaveEvent;
use Chim\Managers\PluginManager\DeliveryOutcome;
use Chim\Managers\PluginManager\PluginFailures;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\PluginManager\PluginRegistry;
use Chim\Managers\PluginManager\ManifestReader;
use Chim\Tests\Plugins\Support\FixtureLog;
use Chim\Tests\Plugins\Support\MemoryEventQueue;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DeferredEventsTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/Fixtures/plugins';
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';

    private string $registryFile;

    private MemoryEventQueue $queue;

    /** @var list<array{string, string}> */
    private array $failures = [];

    protected function setUp(): void
    {
        FixtureLog::reset();
        $this->failures = [];
        $this->queue = new MemoryEventQueue();
        $this->registryFile = sys_get_temp_dir() . '/chim-registry-' . bin2hex(random_bytes(4)) . '.php';
    }

    protected function tearDown(): void
    {
        @unlink($this->registryFile);
    }

    public function testDeferQueuesOneEventPerDeclaringPluginWithoutLoadingIt(): void
    {
        $host = $this->host(['alpha', 'watcher']);

        $host->defer(Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent(self::PLAYTHROUGH, '2026-12-10T10:00:00+00:00'));
        $host->defer(Hooks::GAME_EVENT_RECORDED, new GameEventRecordedEvent(1, self::PLAYTHROUGH, 'death', 5, [], null, []));

        self::assertSame(
            [['watcher', Hooks::PLAYTHROUGH_DELETED, ['playthrough_id' => self::PLAYTHROUGH, 'deleted_at' => '2026-12-10T10:00:00+00:00']]],
            $this->queue->events
        );
        self::assertSame([], FixtureLog::$registered);
    }

    public function testDeferLeavesOutThePluginWhoseWriteCausedTheEvent(): void
    {
        $host = $this->host(['watcher']);

        $host->defer(Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent(self::PLAYTHROUGH, 'now'), exceptId: 'watcher');

        self::assertSame([], $this->queue->events);
    }

    public function testDeferRefusesOtherHooksAndPayloads(): void
    {
        $host = $this->host(['watcher']);

        $this->expectException(InvalidArgumentException::class);
        $host->defer(Hooks::PLAYTHROUGH_DELETED, new PlaythroughStartedEvent(self::PLAYTHROUGH, 0));
    }

    public function testDeliverRunsOnlyTheNamedPlugin(): void
    {
        $host = $this->host(['alpha', 'watcher']);

        self::assertSame(DeliveryOutcome::Delivered, $host->deliver('watcher', Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent('p7', 'now')));
        self::assertSame(['deleted:p7'], FixtureLog::$events);
        self::assertSame(['watcher'], FixtureLog::$registered);
        self::assertSame(DeliveryOutcome::Unavailable, $host->deliver('alpha', Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent('p8', 'now')));
        self::assertSame(DeliveryOutcome::Unavailable, $host->deliver('gone', Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent('p8', 'now')));
    }

    public function testAFailedDeliveryIsCountedAndExplained(): void
    {
        $host = $this->host(['watcher']);

        self::assertSame(DeliveryOutcome::Failed, $host->deliver('watcher', Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent('unlucky', 'now')));
        self::assertStringContainsString('unlucky playthrough', (string) $host->lastFailure());
        self::assertSame('watcher', $this->failures[0][0]);
    }

    public function testSaveEventsRunWhileTheGameWaits(): void
    {
        $host = $this->host(['watcher']);

        $host->notify(Hooks::SAVE_CREATED, new SaveEvent(self::PLAYTHROUGH, 1200, false));

        self::assertSame(['save:1200'], FixtureLog::$events);
    }

    public function testDeferredPayloadsSurviveTheQueue(): void
    {
        $events = [
            new PlaythroughDeletedEvent(self::PLAYTHROUGH, '2026-12-10T10:00:00+00:00'),
            new PlaythroughStartedEvent(self::PLAYTHROUGH, 42),
            new GameEventRecordedEvent(9, self::PLAYTHROUGH, 'dialogue', 10, [['character_id' => 7, 'role' => 'speaker']], 3, ['text' => 'Hi']),
            new DialogueReplyCompletedEvent('req-1', null, null, 7, 'Well met.', ['message' => 'Well met.', 'action' => ''], 500),
            new MemoryRecordedEvent(self::PLAYTHROUGH, 'context', '3-9', 500,
                [['id' => 4, 'owner_character_id' => 7, 'character_ids' => [7, 8], 'type' => 'experience', 'text' => 'Met the Dragonborn.']]),
            new DiaryPublishedEvent(self::PLAYTHROUGH, DiaryPublishedEvent::PLAYER, 2, null, 600, 'Dear diary.'),
            new NpcPlanFinishedEvent(self::PLAYTHROUGH, 'plan-1', NpcPlanFinishedEvent::SCRIPT, null, 'failed', 'timeout', 'assistant'),
        ];
        foreach ($events as $event) {
            $stored = json_decode(json_encode($event->toArray(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            self::assertEquals($event, $event::fromArray($stored));
        }

        $this->expectException(InvalidArgumentException::class);
        PlaythroughStartedEvent::fromArray(['playthrough_id' => self::PLAYTHROUGH, 'gamets' => '42']);
    }

    public function testPluginWorkersAreNamedAfterTheirPlugin(): void
    {
        $host = $this->host(['alpha', 'watcher']);

        self::assertSame(['watcher:tidy'], $host->workerNames());
        self::assertNull($host->worker('watcher:other'));
        self::assertSame([], FixtureLog::$registered, 'Listing workers does not load plugins.');

        $worker = $host->worker('watcher:tidy');
        self::assertNotNull($worker);
        self::assertSame('watcher:tidy', $worker->name());
        self::assertSame(2, $worker->pendingUnits());
        self::assertSame(WorkerReport::DONE, $worker->run(new WorkerLimits())->status());
    }

    public function testAFailingPluginWorkerReportsAndCounts(): void
    {
        $host = $this->host(['watcher']);
        FixtureLog::$events[] = 'fail-worker';

        $report = $host->worker('watcher:tidy')?->run(new WorkerLimits());

        self::assertSame(WorkerReport::FAILED, $report?->status());
        self::assertSame('watcher', $this->failures[0][0]);
        self::assertStringContainsString('worker broken on purpose', $this->failures[0][1]);
    }

    public function testActionsAreOfferedAndToldWhenChosen(): void
    {
        $host = $this->host(['watcher']);
        $sections = new ContextSectionsPayload(self::PLAYTHROUGH, 7, 0, null, ['actions' => [['name' => 'Follow', 'description' => 'Follow the player.']]]);

        $offered = $host->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, $sections);
        $withoutNpc = $host->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, new ContextSectionsPayload(self::PLAYTHROUGH, null, 0, null, []));
        $selection = new DialogueReplyPayload('r', ['message' => 'Listen.', 'action' => 'ShareRumor']);
        $chosen = $host->invokeOfferedAction($selection);
        $other = $host->invokeOfferedAction(new DialogueReplyPayload('r', ['message' => 'Listen.', 'action' => 'Follow']));

        self::assertSame([
            ['name' => 'Follow', 'description' => 'Follow the player.'],
            ['name' => 'ShareRumor', 'description' => 'Tell the listener a rumor you heard.', 'arguments' => []],
        ], $offered->sections['actions']);
        self::assertSame([], $withoutNpc->sections['actions']);
        self::assertSame('Listen. *whispers*', $chosen->message());
        self::assertSame('Listen.', $other->message());
        self::assertSame([], $this->failures);
    }

    public function testWorkerAndActionNamesAreChecked(): void
    {
        $directory = sys_get_temp_dir() . '/chim-plugin-' . bin2hex(random_bytes(4)) . '/bad-names';
        mkdir($directory . '/src', 0777, true);
        file_put_contents($directory . '/plugin.json', json_encode([
            'id' => 'bad-names',
            'name' => 'Bad names',
            'version' => '1.0.0',
            'api' => '^1.0',
            'entry' => 'X\\Y',
            'autoload' => ['psr-4' => ['X\\' => 'src/']],
            'workers' => ['Tidy Up' => []],
            'actions' => ['share rumor' => []],
        ]));

        try {
            (new ManifestReader())->read($directory);
            self::fail('The manifest should be refused.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Worker "Tidy Up"', $exception->getMessage());
            self::assertStringContainsString('Action "share rumor"', $exception->getMessage());
        } finally {
            unlink($directory . '/plugin.json');
            rmdir($directory . '/src');
            rmdir($directory);
            rmdir(dirname($directory));
        }
    }

    /**
     * Builds a host for the given fixture plugins with the in-memory queue and the fake failure counter.
     *
     * @param list<string> $ids
     */
    private function host(array $ids): PluginHost
    {
        $reader = new ManifestReader();
        $manifests = array_map(static fn (string $id) => $reader->read(self::FIXTURES . '/' . $id), $ids);
        PluginRegistry::build($manifests, [], self::FIXTURES)->writeTo($this->registryFile);
        $failures = new class ($this) implements PluginFailures {
            public function __construct(private readonly DeferredEventsTest $test)
            {
            }

            public function record(string $id, string $error): bool
            {
                $this->test->countFailure($id, $error);

                return false;
            }
        };

        return new PluginHost(PluginRegistry::load($this->registryFile), self::FIXTURES, $failures, 50, $this->queue);
    }

    /**
     * Records a failure reported to the fake counter.
     */
    public function countFailure(string $id, string $error): void
    {
        $this->failures[] = [$id, $error];
    }
}
