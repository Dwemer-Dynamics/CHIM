<?php

declare(strict_types=1);

namespace Chim\Tests\Plugins;

use Chim\Managers\ActionsManager\TurnActionSet;
use Chim\Managers\PluginManager\Api\ActionCall;
use Chim\Managers\PluginManager\Api\ActionContract;
use Chim\Managers\PluginManager\Api\ActionOutcome;
use Chim\Managers\PluginManager\Api\ActionProvider;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\DialogueReplyCompletedEvent;
use Chim\Managers\PluginManager\Api\Payload\ReplyTextPayload;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Managers\PluginManager\DialogueTurnHooks;
use Chim\Managers\PluginManager\PluginFailures;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\PluginManager\PluginRegistry;
use Chim\Managers\PluginManager\PluginSchemas;
use Chim\Managers\PluginManager\HostContext;
use Chim\Managers\PluginManager\HostRegistrar;
use Chim\Managers\PluginManager\ManifestReader;
use Chim\Tests\Plugins\Support\FixtureLog;
use Chim\Tests\Plugins\Support\MemoryEventQueue;
use Chim\Tests\Plugins\Support\TextPayload;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class PluginHostTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/Fixtures/plugins';

    private string $registryFile;

    /** @var list<array{string, string}> */
    private array $failures = [];

    private int $switchOffAfter = PHP_INT_MAX;

    protected function setUp(): void
    {
        FixtureLog::reset();
        $this->failures = [];
        $this->switchOffAfter = PHP_INT_MAX;
        $this->registryFile = sys_get_temp_dir() . '/chim-registry-' . bin2hex(random_bytes(4)) . '.php';
    }

    protected function tearDown(): void
    {
        TurnActionSet::beginOffers();
        TurnActionSet::authoritative([]);
        @unlink($this->registryFile);
    }

    public function testFiltersRunByPriorityAndUseSettings(): void
    {
        $host = $this->host(['alpha', 'beta'], ['alpha' => ['suffix' => ' ALPHA']]);

        $result = $host->filter(Hooks::TTS_TEXT, new TextPayload('Hello'));

        // beta has priority 10, alpha the default 100.
        self::assertSame('Hello beta ALPHA', $result->text);
        self::assertSame([], $this->failures);
    }

    public function testAFailingFilterIsSkippedAndCounted(): void
    {
        $host = $this->host(['alpha', 'broken']);

        $result = $host->filter(Hooks::TTS_TEXT, new TextPayload('Hi'));

        self::assertSame('Hi alpha', $result->text);
        self::assertCount(1, $this->failures);
        self::assertSame('broken', $this->failures[0][0]);
        self::assertStringContainsString('broken on purpose', $this->failures[0][1]);
    }

    public function testAFilterReturningAnotherTypeIsDiscarded(): void
    {
        $host = $this->host(['alpha', 'wrong-type']);

        self::assertSame('Hi alpha', $host->filter(Hooks::TTS_TEXT, new TextPayload('Hi'))->text);
        self::assertSame('wrong-type', $this->failures[0][0]);
        self::assertStringContainsString('returned string', $this->failures[0][1]);
    }

    /** A filter over the time budget keeps its result but counts as a failure; inside it the host reports a sync hook. */
    public function testAFilterOverTheTimeBudgetCountsAsAFailure(): void
    {
        $this->host(['alpha']);
        $host = new PluginHost(PluginRegistry::load($this->registryFile), self::FIXTURES, $this->failureCounter(), syncBudgetMs: 1);
        $insideHook = null;
        $host->addHandler('alpha', Hooks::TTS_TEXT, static function (TextPayload $payload) use (&$insideHook): TextPayload {
            $insideHook = PluginHost::inSynchronousHook();
            usleep(5000);

            return new TextPayload($payload->text . ' slow');
        }, 1);

        self::assertSame('Hi slow alpha', $host->filter(Hooks::TTS_TEXT, new TextPayload('Hi'))->text);
        self::assertTrue($insideHook);
        self::assertFalse(PluginHost::inSynchronousHook());
        self::assertSame('alpha', $this->failures[0][0] ?? null);
        self::assertStringContainsString('must finish within 1 ms', $this->failures[0][1]);
    }

    /** SQL stopped at its statement timeout counts as a failure even when the plugin caught the error. */
    public function testAStatementTimeoutTheHandlerCaughtStillCountsAsAFailure(): void
    {
        $this->host(['alpha']);
        $host = new PluginHost(PluginRegistry::load($this->registryFile), self::FIXTURES, $this->failureCounter());
        $timeout = null;
        $host->addHandler('alpha', Hooks::TTS_TEXT, static function (TextPayload $payload) use (&$timeout): TextPayload {
            $timeout = PluginSchemas::timeoutMs();
            // What HostDatabase does when PostgreSQL stops a statement; the handler then swallows the error.
            PluginSchemas::noteTimeout('alpha');

            return $payload;
        }, 1);

        self::assertSame('Hi alpha', $host->filter(Hooks::TTS_TEXT, new TextPayload('Hi'))->text);
        // In a hook the game waits on, SQL gets only what is left of the 500 ms budget.
        self::assertGreaterThanOrEqual(PluginSchemas::MIN_HOOK_TIMEOUT_MS, $timeout);
        self::assertLessThanOrEqual(PluginHost::SYNC_BUDGET_MS, $timeout);
        self::assertSame('alpha', $this->failures[0][0] ?? null);
        self::assertStringContainsString('budget and was stopped', $this->failures[0][1]);
        self::assertSame(0, PluginSchemas::takeTimeouts('alpha'));
    }

    /** A slow statement that was stopped in a hook the game waits on counts once, not again for the time. */
    public function testASlowStoppedStatementCountsOnce(): void
    {
        $this->host(['alpha']);
        $host = new PluginHost(PluginRegistry::load($this->registryFile), self::FIXTURES, $this->failureCounter(), syncBudgetMs: 1);
        $host->addHandler('alpha', Hooks::TTS_TEXT, static function (TextPayload $payload): TextPayload {
            PluginSchemas::noteTimeout('alpha');
            usleep(5000);

            return $payload;
        }, 1);

        $host->filter(Hooks::TTS_TEXT, new TextPayload('Hi'));

        self::assertCount(1, $this->failures);
        self::assertStringContainsString('budget and was stopped', $this->failures[0][1]);
    }

    /** A dialogue hook on a background turn runs like worker code: the worker's SQL timeout, and slow is not a failure. */
    public function testABackgroundTurnIsNotHeldToTheSyncBudget(): void
    {
        $reader = new ManifestReader();
        PluginRegistry::build([$reader->read(self::FIXTURES . '/turn-probe')], [], self::FIXTURES)->writeTo($this->registryFile);
        $host = new PluginHost(PluginRegistry::load($this->registryFile), self::FIXTURES, $this->failureCounter(), syncBudgetMs: 1);
        $timeout = null;
        $insideHook = null;
        $host->addHandler('turn-probe', Hooks::DIALOGUE_REPLY_TEXT, static function (ReplyTextPayload $payload) use (&$timeout, &$insideHook): ReplyTextPayload {
            $timeout = PluginSchemas::timeoutMs();
            $insideHook = PluginHost::inSynchronousHook();
            usleep(5000);

            return $payload;
        }, 1);

        $host->filter(Hooks::DIALOGUE_REPLY_TEXT, new ReplyTextPayload('npc:7', 'playthrough-1', 7, 'Quiet.', 0, TurnKind::BGL_CONVERSATION));

        self::assertSame(PluginSchemas::BACKGROUND_TIMEOUT_MS, $timeout);
        self::assertFalse($insideHook);
        self::assertSame([], $this->failures);
    }

    public function testAnPluginUsingAnUndeclaredHookDoesNotLoad(): void
    {
        $host = $this->host(['alpha', 'liar']);

        self::assertSame('Hi alpha', $host->filter(Hooks::TTS_TEXT, new TextPayload('Hi'))->text);
        self::assertSame('liar', $this->failures[0][0]);
        self::assertStringContainsString('not listed in the "hooks"', $this->failures[0][1]);
        $host->filter(Hooks::TTS_TEXT, new TextPayload('Again'));
        self::assertCount(1, $this->failures, 'A stopped plugin is not loaded again.');
    }

    public function testASwitchedOffPluginIsNotCalledAgain(): void
    {
        $this->switchOffAfter = 2;
        $host = $this->host(['broken']);

        for ($call = 0; $call < 5; $call++) {
            $host->filter(Hooks::TTS_TEXT, new TextPayload('x'));
        }

        self::assertCount(2, $this->failures);
    }

    public function testPluginsLoadOnlyWhenTheirHookFires(): void
    {
        $host = $this->host(['alpha', 'lazy']);

        $host->filter(Hooks::TTS_TEXT, new TextPayload('x'));
        self::assertSame(['alpha'], FixtureLog::$registered);

        $host->notify(Hooks::SAVE_LOADED);
        $host->notify(Hooks::SAVE_CREATED);
        self::assertSame(['alpha', 'lazy'], FixtureLog::$registered);
        self::assertSame(['lazy:loaded', 'alpha:saved'], FixtureLog::$events);
    }

    public function testHooksMustBeCalledWithTheirKind(): void
    {
        $host = $this->host(['alpha']);

        try {
            $host->filter(Hooks::SAVE_CREATED, new TextPayload('x'));
            self::fail('An event cannot be filtered.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
        $this->expectException(LogicException::class);
        $host->notify(Hooks::DIALOGUE_REPLY_COMPLETED);
    }

    public function testAShortTurnFiresTheEveryTurnHooksWithItsKind(): void
    {
        $queue = new MemoryEventQueue();
        $reader = new ManifestReader();
        PluginRegistry::build([$reader->read(self::FIXTURES . '/turn-probe')], [], self::FIXTURES)->writeTo($this->registryFile);
        $host = new PluginHost(PluginRegistry::load($this->registryFile), self::FIXTURES, $this->failureCounter(), 50, $queue);
        $hooks = new DialogueTurnHooks(TurnKind::BORED, 'playthrough-1', 1000, 7, 'Lydia', 'chain-1', $host);

        $messages = $hooks->prompt('request-1', [['role' => 'system', 'content' => 'Speak.'], ['role' => 'user', 'content' => 'Go.']]);
        $hooks->completed('request-1', 'Quiet today.');
        [$id, $hook, $payload] = $queue->events[0];
        $host->deliver($id, $hook, DialogueReplyCompletedEvent::fromArray($payload));

        self::assertSame(['sections:bored', 'messages:bored', 'completed:bored'], FixtureLog::$events);
        // The plugin section sits before the turn's last message, escaped.
        self::assertCount(3, $messages);
        self::assertStringContainsString("<turn_note>
This is a &lt;bored&gt; turn.
</turn_note>", $messages[1]['content']);
        self::assertSame('Go.', $messages[2]['content']);
        self::assertSame(7, $payload['npc_character_id']);
        self::assertSame([], $this->failures);
    }

    public function testBackgroundKindsReachOnlyHandlersThatNameThemAndReplyLinesAreRewritten(): void
    {
        $reader = new ManifestReader();
        PluginRegistry::build([$reader->read(self::FIXTURES . '/turn-probe')], [], self::FIXTURES)->writeTo($this->registryFile);
        $host = new PluginHost(PluginRegistry::load($this->registryFile), self::FIXTURES, $this->failureCounter());
        $profile = new DialogueTurnHooks(TurnKind::PROFILE_UPDATE, 'playthrough-1', 1000, 7, 'Lydia', null, $host);
        $bored = new DialogueTurnHooks(TurnKind::BORED, 'playthrough-1', 1000, 7, 'Lydia', null, $host);

        $messages = $profile->prompt('npc:7:summary', [['role' => 'system', 'content' => 'Update.'], ['role' => 'user', 'content' => 'Go.']]);

        // Only the section that names profile_update runs; the unnamed section and messages filter skip it.
        self::assertSame(['profile:profile_update'], FixtureLog::$events);
        self::assertStringContainsString("<profile_note>\nKeep goals short.\n</profile_note>", $messages[1]['content']);
        FixtureLog::$events = [];
        self::assertSame('QUIET TODAY.', $bored->replyText('request-1', 'Quiet today.'));
        // A failing rewrite keeps the line, and a background kind the filter did not name is not rewritten.
        self::assertSame('fail', $bored->replyText('request-1', 'fail'));
        self::assertSame('Quiet.', $profile->replyText('npc:7', 'Quiet.'));
        self::assertSame(['reply:bored', 'reply:bored'], FixtureLog::$events);
        self::assertCount(1, $this->failures);
    }

    public function testAMissingRegistryMeansNoPlugins(): void
    {
        $host = new PluginHost(PluginRegistry::load($this->registryFile), self::FIXTURES, $this->failureCounter());

        self::assertSame('x', $host->filter(Hooks::TTS_TEXT, new TextPayload('x'))->text);
        self::assertSame([], FixtureLog::$registered);
    }

    /**
     * A built-in name is refused, and a later plugin action on the same host still registers.
     */
    public function testCollidingActionNamesAreRefusedOneAtATime(): void
    {
        $host = $this->host(['watcher']);
        $registrar = new HostRegistrar(
            $host,
            new HostContext('demo', '1.0.0', []),
            [Hooks::DIALOGUE_CONTEXT_SECTIONS],
            ['read_book' => self::OFFERED_TO_ALL, 'WaveHello' => self::OFFERED_TO_ALL],
        );
        $registrar->action(self::serverAction('read_book', 'Stolen book.'));
        $registrar->action(self::serverAction('WaveHello', 'Wave.'));

        $books = [['name' => 'read_book', 'description' => 'The real book control.']];
        TurnActionSet::beginOffers();
        $payload = $host->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, new ContextSectionsPayload(
            '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77',
            7,
            0,
            null,
            ['actions' => $books],
        ));
        $rows = TurnActionSet::authoritative($books);

        $this->assertSame(
            [
                ['name' => 'read_book', 'description' => 'The real book control.'],
                ['name' => 'ShareRumor', 'description' => 'Tell the listener a rumor you heard.', 'arguments' => []],
                ['name' => 'WaveHello', 'description' => 'Wave.', 'arguments' => []],
            ],
            $rows
        );
        $this->assertNotContains('Stolen book.', array_column($payload->sections['actions'], 'description'));
        $this->assertFalse($host->claimActionName('demo', 'WaveHello'));
        $this->assertSame([], $this->failures);
    }

    // A manifest "actions" entry with every default: offered to NPCs and followers, no cooldown.
    private const OFFERED_TO_ALL = [
        'cooldown_seconds' => 0, 'cooldown_scope' => 'actor', 'available_to' => ['npc', 'follower'], 'confirmation' => 'none', 'script' => null,
    ];

    /**
     * Returns a server action without arguments that offers one description and accepts the reply as it is.
     */
    private static function serverAction(string $name, string $description): ActionProvider
    {
        return new class ($name, $description) implements ActionProvider {
            public function __construct(private readonly string $wireName, private readonly string $text)
            {
            }

            public function name(): string
            {
                return $this->wireName;
            }

            public function description(ContextSectionsPayload $context): ?string
            {
                return $this->text;
            }

            public function declaration(): ActionContract
            {
                return ActionContract::server($this->wireName);
            }

            public function execute(ActionCall $call): ActionOutcome
            {
                return ActionOutcome::accepted();
            }
        };
    }

    /**
     * Builds a host for the given fixtures through a registry file written and read back.
     *
     * @param list<string> $ids
     * @param array<string, array<string, mixed>> $settings
     */
    private function host(array $ids, array $settings = []): PluginHost
    {
        $reader = new ManifestReader();
        $manifests = array_map(static fn (string $id) => $reader->read(self::FIXTURES . '/' . $id), $ids);
        PluginRegistry::build($manifests, $settings, self::FIXTURES)->writeTo($this->registryFile);

        return new PluginHost(PluginRegistry::load($this->registryFile), self::FIXTURES, $this->failureCounter());
    }

    /**
     * Returns a failure counter that remembers failures and switches off after $switchOffAfter of them.
     */
    private function failureCounter(): PluginFailures
    {
        return new class ($this) implements PluginFailures {
            public function __construct(private readonly PluginHostTest $test)
            {
            }

            public function record(string $id, string $error): bool
            {
                return $this->test->countFailure($id, $error);
            }
        };
    }

    /**
     * Records a failure for the fake counter and tells whether the plugin is now switched off.
     */
    public function countFailure(string $id, string $error): bool
    {
        $this->failures[] = [$id, $error];

        return count($this->failures) >= $this->switchOffAfter;
    }
}
