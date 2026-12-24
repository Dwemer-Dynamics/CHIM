<?php

/**
 * A PHPUnit base class for plugin authors: loads one plugin folder and runs its handlers without a database.
 *
 * loadPlugin() reads the folder's plugin.json with chim's own checks and registers the plugin on
 * a real PluginHost, so a hook missing from "hooks", an undeclared route or a wrong return type fails
 * exactly as it would in chim. The plugin's context lives in memory (MemoryPluginContext): settings,
 * the two stores and NPC data work as they are; database(), game() and tts() use test doubles given with
 * useService(). The payload builders fill the fields a handler rarely cares about.
 *
 * Differences from a running chim: cooldowns of manifest actions are not applied (they need the database),
 * deferred events are handed over at once with deliver(), and saves do not cut the save-aware store.
 *
 *     final class MyModTest extends PluginTestCase {
 *         public function testTheSectionShowsTheLine(): void {
 *             $this->loadPlugin(__DIR__ . '/../CHIM/Plugins/my-mod', ['prompt_line' => 'Hi']);
 *             $sections = $this->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, $this->contextSections());
 *             self::assertSame(['Hi'], $sections->pluginSections()[0]['lines']);
 *         }
 *     }
 */
declare(strict_types=1);

namespace Chim\Testing;

use Chim\Managers\PluginManager\Api\ActionCall;
use Chim\Managers\PluginManager\Api\ActionContract;
use Chim\Managers\PluginManager\Api\DeferredEvent;

use Chim\Managers\PluginManager\Api\Payload\ActionCompletedPayload;
use Chim\Managers\PluginManager\Api\Payload\ApiResponse;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\DialogueReplyCompletedEvent;
use Chim\Managers\PluginManager\Api\Payload\DialogueReplyPayload;

use Chim\Managers\PluginManager\Api\Payload\GameEventRecordedEvent;
use Chim\Managers\PluginManager\Api\Payload\SaveEvent;
use Chim\Managers\PluginManager\Api\Payload\TurnRequestedPayload;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Managers\PluginManager\DeliveryOutcome;
use Chim\Managers\PluginManager\PluginFailures;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\PluginManager\PluginRegistry;
use Chim\Managers\PluginManager\PluginSettings;
use Chim\Managers\PluginManager\ManifestReader;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use Closure;
use LogicException;
use PHPUnit\Framework\TestCase;

abstract class PluginTestCase extends TestCase
{
    // The playthrough and game time the payload builders use unless a test gives others.
    public const PLAYTHROUGH_ID = '00000000-0000-4000-8000-000000000001';
    public const GAMETS = 10000000;

    private ?PluginHost $host = null;
    private ?MemoryPluginContext $context = null;
    private string $pluginId = '';
    private ?string $registryFile = null;

    /** @var array<string, object> */
    private array $services = [];

    /** @var list<string> Failures the host counted, as "Plugin '<id>' failed on '<hook>': <message>". */
    private array $failures = [];

    /**
     * Deletes the registry file loadPlugin() compiled.
     */
    protected function tearDown(): void
    {
        if ($this->registryFile !== null) {
            @unlink($this->registryFile);
            $this->registryFile = null;
        }
        parent::tearDown();
    }

    /**
     * Supplies a service the in-memory context cannot provide: "database", "game", "tts", or "<plugin id>/<name>".
     *
     * Call it before loadPlugin(); a PHPUnit stub or mock of the API interface is the usual value.
     */
    protected function useService(string $name, object $service): void
    {
        $this->services[$name] = $service;
    }

    /**
     * Reads a plugin folder with chim's manifest checks and loads it on a fresh host, with optional setting values.
     *
     * The folder is the plugin folder itself (the one holding plugin.json, named after the id). Values in
     * $settings must be declared settings with values PluginSettings accepts; the others keep their defaults.
     *
     * @param array<string, mixed> $settings
     */
    protected function loadPlugin(string $folder, array $settings = []): void
    {
        $manifest = (new ManifestReader())->read($folder);
        foreach (PluginSettings::validate($manifest->settings, $settings) as $name => $problem) {
            self::fail("'{$name}' is not a setting of '{$manifest->id}', or its value is refused: {$problem}");
        }

        // The real registry, compiled to a temporary file; cooldowns are dropped because they read the database.
        // Each file gets a new name, so a cached copy of an earlier file is never read instead.
        $compiledFile = (string) tempnam(sys_get_temp_dir(), 'chim-plugin-test-');
        PluginRegistry::build([$manifest], [$manifest->id => $settings], dirname($manifest->directory))
            ->writeTo($compiledFile);
        $compiled = include $compiledFile;
        @unlink($compiledFile);
        foreach ($compiled['plugins'][$manifest->id]['actions'] ?? [] as $name => $action) {
            $compiled['plugins'][$manifest->id]['actions'][$name]['cooldown_seconds'] = 0;
        }
        $this->registryFile = (string) tempnam(sys_get_temp_dir(), 'chim-plugin-test-');
        file_put_contents($this->registryFile, '<?php return ' . var_export($compiled, true) . ";\n");
        $registry = PluginRegistry::load($this->registryFile);

        $this->pluginId = $manifest->id;
        $this->failures = [];
        $this->context = new MemoryPluginContext(
            $manifest->id,
            $manifest->version,
            $registry->plugin($manifest->id)['settings'] ?? [],
            $manifest->provides['workers'] ?? [],
            $this->services
        );
        // The failure counter keeps each failure for the test and never switches the plugin off.
        $failures = new class (function (string $error): void {
            $this->failures[] = $error;
        }) implements PluginFailures {
            // Keeps the callback that adds a failure to the test's list.
            public function __construct(private readonly Closure $keep)
            {
            }

            // Hands the failure to the test and answers that the plugin stays on.
            public function record(string $id, string $error): bool
            {
                ($this->keep)($error);
                return false;
            }
        };
        $context = $this->context;
        $this->host = new PluginHost(
            $registry,
            dirname($manifest->directory),
            $failures,
            PHP_INT_MAX,
            null,
            static fn (): MemoryPluginContext => $context
        );
    }

    /**
     * Returns the host the plugin runs on, for anything the helpers below do not cover.
     */
    protected function host(): PluginHost
    {
        return $this->host ?? throw new LogicException('Call loadPlugin() first.');
    }

    /**
     * Returns the plugin's in-memory context: its settings, stores, NPC data, log lines and woken workers.
     */
    protected function context(): MemoryPluginContext
    {
        return $this->context ?? throw new LogicException('Call loadPlugin() first.');
    }

    /**
     * Returns every failure the host counted since loadPlugin().
     *
     * @return list<string>
     */
    protected function failures(): array
    {
        return $this->failures;
    }

    /**
     * Runs a filter hook through the host and fails the test when a handler failed.
     *
     * @template T of object
     * @param T $payload
     * @return T
     */
    protected function filter(string $hook, object $payload): object
    {
        $known = count($this->failures);
        $result = $this->host()->filter($hook, $payload);
        $this->assertNoNewFailures($known);

        return $result;
    }

    /**
     * Runs an event hook through the host and fails the test when a handler failed.
     */
    protected function notify(string $hook, ?object $event = null): void
    {
        $known = count($this->failures);
        $this->host()->notify($hook, $event);
        $this->assertNoNewFailures($known);
    }

    /**
     * Hands a deferred event to the plugin at once, as the plugin-events worker would, and requires success.
     */
    protected function deliver(string $hook, DeferredEvent $event): void
    {
        $known = count($this->failures);
        $outcome = $this->host()->deliver($this->pluginId, $hook, $event);
        $this->assertNoNewFailures($known);
        self::assertSame(DeliveryOutcome::Delivered, $outcome, "'{$hook}' was not delivered; is it in \"hooks\"?");
    }

    /**
     * Calls one of the plugin's HTTP routes; null when no route matches.
     *
     * @param array<string, string> $query
     */
    protected function route(string $method, string $path, string $body = '', array $query = []): ?ApiResponse
    {
        $known = count($this->failures);
        $response = $this->host()->handleRoute($this->pluginId, $method, $path, $body, $query);
        $this->assertNoNewFailures($known);

        return $response;
    }

    /**
     * Runs one of the plugin's workers once, by its name in the manifest "workers" object.
     */
    protected function runWorker(string $name, ?WorkerLimits $limits = null): WorkerReport
    {
        $worker = $this->host()->worker("{$this->pluginId}:{$name}");
        if ($worker === null) {
            self::fail("Worker '{$name}' did not register: " . implode(' ', $this->failures));
        }

        return $worker->run($limits ?? new WorkerLimits());
    }

    /**
     * Builds the context sections of one AI turn: an NPC answering the player, with no core sections unless given.
     *
     * @param array<string, mixed> $sections
     */
    protected function contextSections(
        ?int $npcCharacterId = 1,
        string $npcName = 'Lydia',
        int $gamets = self::GAMETS,
        array $sections = [],
        string $turnKind = TurnKind::PLAYER,
    ): ContextSectionsPayload {
        return new ContextSectionsPayload(
            self::PLAYTHROUGH_ID,
            $npcCharacterId,
            $gamets,
            null,
            $sections,
            $npcName,
            null,
            'Player',
            turnKind: $turnKind
        );
    }

    /**
     * Builds a stored context event as game.event.recorded hands it over, such as "plugin.my-mod.noticed".
     *
     * @param array<string, mixed> $payload The event's fields; "text" is the line prompts show.
     * @param list<int> $charactersPresent
     */
    protected function gameEventRecorded(
        string $eventType,
        array $payload = [],
        int $eventId = 1,
        int $gamets = self::GAMETS,
        array $charactersPresent = [],
    ): GameEventRecordedEvent {
        return new GameEventRecordedEvent($eventId, self::PLAYTHROUGH_ID, $eventType, $gamets, $charactersPresent, null, $payload);
    }

    /**
     * Builds a turn the game asked for (plugin.turn.requested), before the plugin answered it.
     *
     * @param array<string, mixed> $details
     */
    protected function turnRequested(
        string $eventType,
        array $details = [],
        int $speakerCharacterId = 1,
        string $speakerName = 'Lydia',
        int $gamets = self::GAMETS,
        bool $inCombat = false,
    ): TurnRequestedPayload {
        return new TurnRequestedPayload(
            'a0000000-0000-4000-8000-0000000000aa', self::PLAYTHROUGH_ID, $eventType, $speakerCharacterId, $speakerName, $gamets, $details, $inCombat
        );
    }

    /**
     * Builds the save.loaded event of the test playthrough.
     */
    protected function saveLoaded(int $gamets = self::GAMETS, bool $playthroughSwitched = false): SaveEvent
    {
        return new SaveEvent(self::PLAYTHROUGH_ID, $gamets, $playthroughSwitched);
    }

    /**
     * Builds the result the game reported for one of the plugin's actions.
     */
    protected function actionCompleted(string $action, string $status = 'succeeded', string $detail = '', ?int $actorCharacterId = 1): ActionCompletedPayload
    {
        return new ActionCompletedPayload($this->pluginId, 'test-request', $action, $actorCharacterId, $status, $detail);
    }

    /**
     * Builds dialogue.reply.completed for a line an NPC said to the player.
     *
     * @param array<string, mixed> $data The answer fields.
     */
    protected function replyCompleted(string $text, ?int $npcCharacterId = 1, array $data = [], int $gamets = self::GAMETS): DialogueReplyCompletedEvent
    {
        return new DialogueReplyCompletedEvent('test-request', self::PLAYTHROUGH_ID, null, $npcCharacterId, $text, $data, $gamets);
    }

    /**
     * Builds the call a versioned action's execute() receives when the model chose it, with checked arguments.
     *
     * @param array<string, bool|int|string> $arguments
     */
    protected function actionCall(string $wireName, array $arguments = [], string $message = 'As you wish.'): ActionCall
    {
        $reply = new DialogueReplyPayload('test-request', ['message' => $message, 'action' => $wireName] + $arguments);

        return new ActionCall($this->pluginId . '/' . $wireName, $wireName, ActionContract::VERSION, $arguments, $reply);
    }

    /**
     * Fails the test when the host counted failures beyond the $known first ones, naming them.
     */
    private function assertNoNewFailures(int $known): void
    {
        $new = array_slice($this->failures, $known);
        if ($new !== []) {
            self::fail(implode("\n", $new));
        }
    }
}
