<?php

/**
 * Test plugin used by tests/Plugins: deferred and save events, a worker and an action.
 *
 * Its npc.registered handler fails for character 13, and its worker fails
 * when FixtureLog::$events holds "fail-worker", so tests can see failures.
 */
declare(strict_types=1);

namespace ExtFixtures\Watcher;

use Chim\Managers\PluginManager\Api\ActionCall;
use Chim\Managers\PluginManager\Api\ActionContract;
use Chim\Managers\PluginManager\Api\ActionOutcome;
use Chim\Managers\PluginManager\Api\ActionProvider;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughDeletedEvent;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughStartedEvent;
use Chim\Managers\PluginManager\Api\Payload\SaveEvent;
use Chim\Tests\Plugins\Support\FixtureLog;
// The plugin API names of the worker types, aliases of the Chim\Workers ones.
use Chim\Managers\PluginManager\Api\WorkerInterface;
use Chim\Managers\PluginManager\Api\WorkerLimits;
use Chim\Managers\PluginManager\Api\WorkerReport;
use RuntimeException;

final class WatcherPlugin implements PluginInterface
{
    /**
     * Registers the test handlers, worker and action.
     */
    public function register(PluginRegistrar $registrar): void
    {
        FixtureLog::$registered[] = 'watcher';
        $registrar->on(Hooks::PLAYTHROUGH_DELETED, static function (PlaythroughDeletedEvent $event): void {
            if ($event->playthroughId === 'unlucky') {
                throw new RuntimeException('unlucky playthrough');
            }
            FixtureLog::$events[] = "deleted:{$event->playthroughId}";
        });
        $registrar->on(Hooks::PLAYTHROUGH_STARTED, static function (PlaythroughStartedEvent $event): void {
            FixtureLog::$events[] = "playthrough:{$event->playthroughId}";
        });
        $registrar->on(Hooks::SAVE_CREATED, static function (SaveEvent $event): void {
            FixtureLog::$events[] = "save:{$event->gamets}";
        });
        $registrar->worker(new class implements WorkerInterface {
            public function name(): string
            {
                return 'tidy';
            }

            public function description(): string
            {
                return 'Tidies test data.';
            }

            public function pendingUnits(): int
            {
                return 2;
            }

            public function run(WorkerLimits $limits): WorkerReport
            {
                if (in_array('fail-worker', FixtureLog::$events, true)) {
                    throw new RuntimeException('worker broken on purpose');
                }
                $report = new WorkerReport('tidy');
                $report->unitsDone = 2;

                return $report->finish(0);
            }
        });
        $registrar->action(new class implements ActionProvider {
            public function name(): string
            {
                return 'ShareRumor';
            }

            public function description(ContextSectionsPayload $context): ?string
            {
                return $context->npcCharacterId === null ? null : 'Tell the listener a rumor you heard.';
            }

            public function declaration(): ActionContract
            {
                return ActionContract::server('ShareRumor');
            }

            public function execute(ActionCall $call): ActionOutcome
            {
                return ActionOutcome::accepted($call->reply->message() . ' *whispers*');
            }
        });
    }
}
