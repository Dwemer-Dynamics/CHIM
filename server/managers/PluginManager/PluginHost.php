<?php

/**
 * Runs the handlers plugins attached to a hook, and keeps a failing plugin from breaking the request.
 *
 * Core code calls filter() or notify() at a hook point. The first time a hook
 * fires, the host loads only the enabled plugins that declared it and
 * lets them register. Each handler runs inside its own try/catch: a failed
 * filter is skipped and the value continues unchanged, a failed event is
 * logged. Failures are counted through PluginFailures; a plugin that
 * fails too often is switched off and no longer called in this process.
 * Deferred events are not run here: defer() stores one row per plugin in
 * the queue, and the plugin-events worker hands each one over with
 * deliver().
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\ActionContract;
use Chim\Managers\PluginManager\Api\DeferredEvent;
use Chim\Managers\PluginManager\Api\PluginContext;

use Chim\Managers\PluginManager\Api\PluginRoute;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\DialogueReplyPayload;
use Chim\Managers\PluginManager\Api\Payload\ApiResponse;
use Chim\Managers\PluginManager\Api\TurnKind;

use Chim\Workers\WorkerInterface;
use Closure;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class PluginHost
{
    private const DEFAULT_SLOW_HANDLER_MS = 50;
    // A handler the game waits on (filter, event, action) that runs longer than this counts as a failure.
    public const SYNC_BUDGET_MS = 500;

    private static ?self $shared = null;

    // How many handlers the game waits on are running in this process; LLM and TTS calls refuse to run inside one.
    private static int $synchronousDepth = 0;

    /** @var array<string, true> Plugins that already ran register() in this process. */
    private array $registered = [];

    /** @var array<string, true> Plugins that failed to load or were switched off; never called again here. */
    private array $stopped = [];

    /** @var array<string, int> Plugin id => failures this process could not record in the database. */
    private array $unrecordedFailures = [];

    /** @var array<string, list<array{id: string, priority: int, sequence: int, handler: callable}>> */
    private array $handlers = [];

    /** @var array<string, array<string, callable>> Plugin id => "METHOD pattern" => handler. */
    private array $routes = [];

    /** @var array<string, PluginContext> Plugin id => the context it registered with, for its web pages. */
    private array $contexts = [];

    /** @var array<string, array<string, WorkerInterface>> Plugin id => worker name => worker. */
    private array $workers = [];

    /** @var array<string, array<string, object>> Plugin id => service name => the object it provides. */
    private array $services = [];

    /** @var array<string, string> Action name => the plugin that registered it on this host. */
    private array $actionNames = [];

    /** @var array<string, array{id: string, handler: callable, priority: int, sequence: int, admits: Closure|null, release: Closure|null}> */
    private array $actionInvokers = [];

    /** @var array<string, array<string, Closure(): void>> Hook => key => work run once before each pass of that filter. */
    private array $filterPreparers = [];

    /** @var array<string, ActionContract> Wire name => the declaration stored at registration. */
    private array $actionContracts = [];

    /** @var array<string, array<string, bool|int|string>> Wire name => the arguments of the handler call that just ran. */
    private array $actionArguments = [];

    private int $sequence = 0;

    private ?string $lastFailure = null;

    /** @var array<string, array{types: array<string, array<string, mixed>>, settings: array<string, mixed>}>|null Set by registryRebuilt(). */
    private ?array $rebuiltEventTypes = null;

    /**
     * Creates a host for a compiled registry; tests pass their own registry and failure counter.
     *
     * $contextFactory, when given, builds each plugin's PluginContext from its id and compiled registry entry
     * instead of the database-backed HostContext; Chim\Testing\PluginTestCase passes an in-memory one.
     *
     * @param (Closure(string, array<string, mixed>): PluginContext)|null $contextFactory
     */
    public function __construct(
        private readonly PluginRegistry $registry,
        private readonly string $pluginsDirectory,
        private readonly PluginFailures $failures,
        private readonly int $slowHandlerMs = self::DEFAULT_SLOW_HANDLER_MS,
        private readonly ?PluginEventQueue $queue = null,
        private readonly ?Closure $contextFactory = null,
        private readonly int $syncBudgetMs = self::SYNC_BUDGET_MS,
    ) {
    }

    /**
     * Tells whether a handler the game waits on (a filter, an event or an action) is running in this process.
     */
    public static function inSynchronousHook(): bool
    {
        return self::$synchronousDepth > 0;
    }

    /**
     * Returns the host of this process, built from cache/plugins.php on first use.
     */
    public static function shared(): self
    {
        if (self::$shared === null) {
            $manager = PluginManager::createDefault();
            self::$shared = new self(
                $manager->loadRegistry(),
                $manager->pluginsDirectory(),
                $manager,
                self::DEFAULT_SLOW_HANDLER_MS,
                new DatabaseEventQueue()
            );
        }

        return self::$shared;
    }

    /**
     * Replaces the host of this process, or forgets it with null so the next shared() rebuilds it.
     */
    public static function setShared(?self $host): void
    {
        self::$shared = $host;
    }

    /**
     * Gives an already built process host the event types of a registry just compiled in this process.
     *
     * Without it, a request that enables a plugin would check that plugin's triggers against the event
     * types of the registry it started with. Code, hooks and routes still follow the old registry until
     * the next process; only the event type descriptions move.
     */
    public static function registryRebuilt(PluginRegistry $registry): void
    {
        if (self::$shared !== null) {
            self::$shared->rebuiltEventTypes = $registry->eventTypes();
        }
    }

    /**
     * Tells whether the accepted registry lists an enabled plugin that declares actions.
     *
     * A missing or empty registry does not build the process host. Disabled and uninstalled
     * plugins are absent from that registry, so they declare nothing here.
     */
    public static function acceptedRegistryDeclaresActions(): bool
    {
        $registry = self::$shared !== null ? self::$shared->registry : PluginManager::createDefault()->loadRegistry();
        foreach ($registry->ids() as $id) {
            if (($registry->plugin($id)['provides']['actions'] ?? []) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Publishes action metadata from the accepted registry.
     *
     * Owners are loaded only when an enabled plugin declares actions, in the registry's
     * existing order. A core-only registry leaves the process host unbuilt. Stored override
     * rows are not consulted: a declaration comes from the plugin registering its action.
     */
    public static function registerMetadataOwners(): void
    {
        if (self::$shared !== null) {
            self::$shared->registerDeclaredActions();

            return;
        }
        if (!self::acceptedRegistryDeclaresActions()) {
            return;
        }
        self::shared()->registerDeclaredActions();
    }

    /**
     * Loads enabled plugins that declare actions, in registry order, and lets them register.
     *
     * This is registration only. Dialogue filters, offers, models and action handlers are not called.
     * A plugin that is already registered or stopped is left as it is.
     */
    public function registerDeclaredActions(): void
    {
        foreach ($this->registry->ids() as $id) {
            $plugin = $this->registry->plugin($id);
            if (($plugin['provides']['actions'] ?? []) === []) {
                continue;
            }
            if (!isset($this->registered[$id]) && !isset($this->stopped[$id])) {
                $this->register($id);
            }
        }
    }

    /**
     * Passes a value object through every filter of a hook and returns the result.
     *
     * A handler must return an object of the same class it received; anything
     * else, or an exception, counts as a failure and its result is discarded.
     *
     * @template T of object
     * @param T $value
     * @return T
     * @throws InvalidArgumentException When the hook is not a filter.
     */
    public function filter(string $hook, object $value): object
    {
        $this->requireKind($hook, [Hooks::FILTER]);
        $handlers = $this->handlersFor($hook);
        foreach ($this->filterPreparers[$hook] ?? [] as $prepare) {
            $prepare();
        }

        foreach ($handlers as $entry) {
            $result = $this->call($entry, $hook, $value);
            if ($result === null) {
                continue;
            }
            if (!is_object($result[0]) || $result[0]::class !== $value::class) {
                $this->fail($entry['id'], $hook, 'The filter returned ' . get_debug_type($result[0])
                    . ' instead of ' . $value::class . '.');
                continue;
            }
            $value = $result[0];
        }

        return $value;
    }

    /**
     * Runs one plugin's handlers of a filter hook, and no other plugin's; used for hooks about the plugin's own work.
     *
     * @template T of object
     * @param T $value
     * @return T
     * @throws InvalidArgumentException When the hook is not a filter.
     */
    public function filterFor(string $id, string $hook, object $value): object
    {
        $this->requireKind($hook, [Hooks::FILTER]);
        foreach ($this->handlersFor($hook) as $entry) {
            if ($entry['id'] !== $id) {
                continue;
            }
            $result = $this->call($entry, $hook, $value);
            if ($result === null) {
                continue;
            }
            if (!is_object($result[0]) || $result[0]::class !== $value::class) {
                $this->fail($entry['id'], $hook, 'The filter returned ' . get_debug_type($result[0]) . ' instead of ' . $value::class . '.');
                continue;
            }
            $value = $result[0];
        }

        return $value;
    }

    /**
     * Tells every handler of an event hook that something happened.
     *
     * @throws InvalidArgumentException When the hook is not an event that runs while the game waits.
     */
    public function notify(string $hook, ?object $event = null): void
    {
        $this->requireKind($hook, [Hooks::EVENT]);

        foreach ($this->handlersFor($hook) as $entry) {
            $this->call($entry, $hook, $event);
        }
    }

    /**
     * Tells one plugin's handlers of an event hook, and no other plugin's, that something happened to its own work.
     *
     * Only that plugin is loaded, and only when it declared the hook.
     *
     * @throws InvalidArgumentException When the hook is not an event that runs while the caller waits.
     */
    public function notifyFor(string $id, string $hook, ?object $event = null): void
    {
        $this->requireKind($hook, [Hooks::EVENT]);
        if (!in_array($id, $this->registry->idsFor($hook), true)) {
            return;
        }
        if (!isset($this->registered[$id]) && !isset($this->stopped[$id])) {
            $this->register($id);
        }
        $handlers = array_values(array_filter($this->handlers[$hook] ?? [], static fn (array $entry): bool => $entry['id'] === $id));
        usort($handlers, static fn (array $a, array $b): int => [$a['priority'], $a['sequence']] <=> [$b['priority'], $b['sequence']]);
        foreach ($handlers as $entry) {
            $this->call($entry, $hook, $event);
        }
    }

    /**
     * Queues a deferred event for every enabled plugin that declared the hook; it never delays or breaks the caller.
     *
     * Nothing is loaded here: the plugins run later, in the plugin-events
     * worker. A queue that cannot store the event only logs the error. $onlyId
     * keeps the event for that one plugin, as an event about its own work;
     * $exceptId leaves out the plugin whose own write caused it.
     *
     * @throws InvalidArgumentException When the hook is not a deferred event, or the payload is not its class.
     */
    public function defer(string $hook, DeferredEvent $event, ?string $onlyId = null, ?string $exceptId = null): void
    {
        $this->requireDeferred($hook, $event);
        $ids = $this->registry->idsFor($hook);
        if ($onlyId !== null) {
            $ids = in_array($onlyId, $ids, true) ? [$onlyId] : [];
        }
        if ($exceptId !== null && in_array($exceptId, $ids, true)) {
            $ids = array_values(array_diff($ids, [$exceptId]));
            Logger::log(Logger::INFO, 'Plugins', "Plugin '{$exceptId}' made this change itself, so '{$hook}' is not sent back to it.");
        }
        if ($ids === []) {
            return;
        }

        $payload = $event->toArray();
        foreach ($ids as $id) {
            try {
                if ($this->queue === null) {
                    throw new LogicException('No event queue is configured.');
                }
                $this->queue->push($id, $hook, $payload);
            } catch (Throwable $exception) {
                Logger::log(Logger::ERROR, 'Plugins', "Could not queue '{$hook}' for plugin '{$id}': " . $exception->getMessage());
            }
        }
    }

    /**
     * Hands one deferred event to the handlers one plugin attached to the hook; used by the plugin-events worker.
     *
     * The handlers run in priority order and stop at the first failure, which
     * counts against the plugin; lastFailure() then tells what went wrong.
     *
     * @throws InvalidArgumentException When the hook is not a deferred event, or the payload is not its class.
     */
    public function deliver(string $id, string $hook, DeferredEvent $event): DeliveryOutcome
    {
        $this->requireDeferred($hook, $event);
        $this->lastFailure = null;
        if (!in_array($id, $this->registry->idsFor($hook), true)) {
            return DeliveryOutcome::Unavailable;
        }
        if (!isset($this->registered[$id]) && !isset($this->stopped[$id])) {
            $this->register($id);
        }
        if (isset($this->stopped[$id])) {
            // The worker keeps the event while the plugin is still enabled in the database.
            $this->lastFailure = "Plugin '{$id}' is stopped in this process.";
            return DeliveryOutcome::Stopped;
        }

        $handlers = array_values(array_filter(
            $this->handlers[$hook] ?? [],
            static fn (array $entry): bool => $entry['id'] === $id
        ));
        usort($handlers, static fn (array $a, array $b): int => [$a['priority'], $a['sequence']] <=> [$b['priority'], $b['sequence']]);
        foreach ($handlers as $entry) {
            if ($this->call($entry, $hook, $event) === null) {
                return DeliveryOutcome::Failed;
            }
        }

        return DeliveryOutcome::Delivered;
    }

    /**
     * Returns the error of the last failure counted by this host, or null.
     */
    public function lastFailure(): ?string
    {
        return $this->lastFailure;
    }

    /**
     * Returns the command-line names of the workers enabled plugins provide, as "<id>:<name>".
     *
     * @return list<string>
     */
    public function workerNames(): array
    {
        $names = [];
        foreach ($this->registry->ids() as $id) {
            foreach ($this->registry->plugin($id)['provides']['workers'] ?? [] as $name) {
                $names[] = "{$id}:{$name}";
            }
        }

        return $names;
    }

    /**
     * Returns the workers of kind "persistent" of the enabled plugins, by "<id>:<name>".
     *
     * They are also in workerNames(), so worker() creates them; the supervisor keeps them running instead of planning
     * bounded runs.
     *
     * @return list<string>
     */
    public function persistentWorkerNames(): array
    {
        $names = [];
        foreach ($this->registry->ids() as $id) {
            foreach ($this->registry->plugin($id)['persistent_workers'] ?? [] as $name) {
                $names[] = "{$id}:{$name}";
            }
        }

        return $names;
    }

    /**
     * Returns a plugin's worker by its "<id>:<name>", loading the plugin, or null when it has none by that name.
     */
    public function worker(string $fullName): ?WorkerInterface
    {
        if (!in_array($fullName, $this->workerNames(), true)) {
            return null;
        }
        [$id, $name] = explode(':', $fullName, 2);
        if (!isset($this->registered[$id]) && !isset($this->stopped[$id])) {
            $this->register($id);
        }
        $worker = isset($this->stopped[$id]) ? null : ($this->workers[$id][$name] ?? null);

        return $worker === null ? null : new GuardedWorker($this, $id, $fullName, $worker);
    }

    /**
     * Returns the run interval of every enabled plugin worker that declares one, by "<id>:<name>".
     *
     * @return array<string, int>
     */
    public function workerIntervals(): array
    {
        $intervals = [];
        foreach ($this->registry->ids() as $id) {
            foreach ($this->registry->plugin($id)['worker_intervals'] ?? [] as $name => $seconds) {
                $intervals["{$id}:{$name}"] = (int) $seconds;
            }
        }

        return $intervals;
    }

    /**
     * Stores a worker; called by HostRegistrar while a plugin registers.
     */
    public function addWorker(string $id, string $name, WorkerInterface $worker): void
    {
        $this->workers[$id][$name] = $worker;
    }

    /**
     * Stores a service object; called by HostRegistrar while a plugin registers.
     */
    public function addService(string $id, string $name, object $service): void
    {
        $this->services[$id][$name] = $service;
    }

    /**
     * Returns the service another enabled plugin provides, loading it first, or null when it is off or has none.
     *
     * $userId must list $providerId in "requires" or "suggests". chim loads required plugins first,
     * so a required provider is enabled whenever the user is. A suggested one may be missing, switched off or outside
     * the suggested version range; the answer is then null.
     *
     * @throws InvalidArgumentException When $userId neither requires nor suggests $providerId.
     */
    public function service(string $userId, string $providerId, string $name): ?object
    {
        $user = $this->registry->plugin($userId) ?? [];
        $suggested = $user['suggests'][$providerId] ?? null;
        if ($providerId !== $userId && $suggested === null && !in_array($providerId, $user['requires'] ?? [], true)) {
            throw new InvalidArgumentException("Plugin '{$userId}' must list '{$providerId}' in \"requires\" or \"suggests\" to use its services.");
        }
        $provider = $this->registry->plugin($providerId);
        if ($provider === null) {
            return null;
        }
        if (is_string($suggested) && !VersionConstraint::parse($suggested)->allows((string) ($provider['version'] ?? ''))) {
            return null;
        }
        if (!isset($this->registered[$providerId]) && !isset($this->stopped[$providerId])) {
            $this->register($providerId);
        }

        return isset($this->stopped[$providerId]) ? null : ($this->services[$providerId][$name] ?? null);
    }

    /**
     * Counts a failure that happened outside a hook, such as in a plugin's worker.
     */
    public function reportFailure(string $id, string $where, string $message): void
    {
        $this->fail($id, $where, $message);
    }

    /**
     * Tells whether any enabled plugin declared the hook, so callers can skip preparing its value.
     */
    public function isUsed(string $hook): bool
    {
        return $this->registry->idsFor($hook) !== [];
    }

    /**
     * Returns the enabled plugins that listed a core happening in "game_events", in load order.
     *
     * @return list<string>
     */
    public function gameEventListeners(string $gameEvent): array
    {
        return $this->registry->idsForGameEvent($gameEvent);
    }

    /**
     * Tells whether one enabled plugin declared the hook and still runs in this process; for hooks only its owner hears.
     */
    public function isUsedBy(string $id, string $hook): bool
    {
        return !isset($this->stopped[$id]) && in_array($id, $this->registry->idsFor($hook), true);
    }

    /**
     * Returns the context event types of the enabled plugins that still run in this process.
     *
     * The declarations come from the compiled registry, so no plugin code
     * is loaded to know them. A plugin switched off after failures no
     * longer provides its types.
     *
     * @return array<string, array{types: array<string, array<string, mixed>>, settings: array<string, mixed>}>
     *     Plugin id => its "event_types" declarations and its settings.
     */
    public function eventTypes(): array
    {
        return array_diff_key($this->rebuiltEventTypes ?? $this->registry->eventTypes(), $this->stopped);
    }

    /**
     * Returns the biography texts enabled plugins ship for a base NPC record, by prompt key.
     *
     * Read from the compiled registry; a plugin switched off after failures in this process gives none.
     *
     * @return array<string, string>
     */
    public function npcBio(string $key): array
    {
        return $this->registry->npcBio($key, $this->stopped);
    }

    /**
     * Returns the World Oghma rules enabled plugins ship, by plugin id (see PluginRegistry::worldRules()).
     *
     * Unlike biographies, a plugin this process stopped after failures keeps its rules: the rules decide the game's
     * watch version, which must not differ between processes.
     *
     * @return array<string, array{name: string, rules: list<array<string, mixed>>, labels: array<string, string>}>
     */
    public function worldRules(): array
    {
        return $this->registry->worldRules();
    }

    /**
     * Tells whether an enabled plugin ships NPC biographies at all.
     */
    public function hasNpcBios(): bool
    {
        return $this->registry->hasNpcBios();
    }

    /**
     * Answers a request to /api/v1/plugin/<id>/<path> with the plugin's route, or returns null when none matches.
     *
     * A route that fails, or returns something other than an ApiResponse,
     * counts as a failure of the plugin and answers 500.
     *
     * @param array<string, string> $query
     * @param array{playthrough_id: string, session_id: string}|null $game The load of a call the game forwarded.
     */
    public function handleRoute(string $id, string $method, string $path, string $body, array $query = [], ?array $game = null): ?ApiResponse
    {
        if ($this->registry->plugin($id) === null) {
            return null;
        }
        if (!isset($this->registered[$id]) && !isset($this->stopped[$id])) {
            $this->register($id);
        }
        if (isset($this->stopped[$id])) {
            return new ApiResponse(503, ['error' => "Plugin '{$id}' is not available."]);
        }

        $method = strtoupper($method);
        $path = trim($path, '/');
        foreach ($this->routes[$id] ?? [] as $route => $handler) {
            [$routeMethod, $pattern] = explode(' ', $route, 2);
            $parameters = $routeMethod === $method ? self::match($pattern, $path) : null;
            if ($parameters === null) {
                continue;
            }
            $result = $this->call(
                ['id' => $id, 'priority' => 0, 'sequence' => 0, 'handler' => $handler],
                "route {$route}",
                new PluginRoute($method, $path, $parameters, $body, $query, $game)
            );
            if ($result !== null && $result[0] instanceof ApiResponse) {
                return $result[0];
            }
            if ($result !== null) {
                $this->fail($id, "route {$route}", 'The route returned ' . get_debug_type($result[0]) . ' instead of an ApiResponse.');
            }

            return new ApiResponse(500, ['error' => "Plugin '{$id}' failed to answer."]);
        }

        return null;
    }

    /**
     * Runs one "content.asks" question of an enabled plugin for the game, or returns null when the plugin is not
     * enabled. Asks need no PHP, so the plugin is not registered for them; the answer is PluginAsks::answer()'s.
     *
     * @param array<string, mixed> $args
     */
    public function answerAsk(string $id, string $name, array $args): ?ApiResponse
    {
        $plugin = $this->registry->plugin($id);

        return $plugin === null ? null : PluginAsks::answer($id, $plugin, $name, $args);
    }

    /**
     * Returns an enabled plugin's context for one of its PHP web pages, or null when it is not available.
     *
     * The plugin registers first, as it does before a route, so its classes autoload and its services exist. An
     * plugin that failed to load or was switched off gets null.
     */
    public function contextOf(string $id): ?PluginContext
    {
        if ($this->registry->plugin($id) === null) {
            return null;
        }
        if (!isset($this->registered[$id]) && !isset($this->stopped[$id])) {
            $this->register($id);
        }
        if (isset($this->stopped[$id])) {
            return null;
        }

        return $this->contexts[$id] ?? null;
    }

    /**
     * Stores a route; called by HostRegistrar while a plugin registers.
     */
    public function addRoute(string $id, string $route, callable $handler): void
    {
        $this->routes[$id][$route] = $handler;
    }

    /**
     * Adds work that runs once before each pass of a filter, after its plugins registered; one entry per key.
     *
     * HostRegistrar uses it so every action offer of one dialogue.context.sections pass shares one metadata read.
     *
     * @param Closure(): void $prepare
     */
    public function prepareBeforeFilter(string $hook, string $key, Closure $prepare): void
    {
        $this->filterPreparers[$hook][$key] = $prepare;
    }

    /**
     * Reserves an action name for one plugin.
     *
     * A name another plugin on this host already reserved is refused; HostRegistrar refuses built-in names first.
     * The caller skips that one action and goes on registering the rest of the plugin.
     */
    public function claimActionName(string $pluginId, string $name): bool
    {
        if (isset($this->actionNames[$name])) {
            Logger::log(
                Logger::INFO,
                'Plugins',
                "Plugin '{$pluginId}' cannot register action '{$name}': plugin '{$this->actionNames[$name]}' already uses that name."
            );

            return false;
        }
        $this->actionNames[$name] = $pluginId;

        return true;
    }

    /**
     * Drops one reserved name, its handler and its declaration, only when this plugin still owns it.
     */
    public function releaseAction(string $pluginId, string $name): void
    {
        if (($this->actionNames[$name] ?? null) !== $pluginId) {
            return;
        }
        $release = $this->actionInvokers[$name]['release'] ?? null;
        unset($this->actionNames[$name], $this->actionInvokers[$name], $this->actionContracts[$name]);
        if ($release !== null) {
            $release();
        }
    }

    /**
     * Drops every action this plugin reserved, including one left behind by a registration that failed.
     */
    public function releaseOwnedActions(string $pluginId): void
    {
        foreach (array_keys($this->actionNames) as $name) {
            $this->releaseAction($pluginId, $name);
        }
    }

    /**
     * Returns the wire names plugins have reserved, whether or not this turn offers them.
     *
     * @return list<string>
     */
    public function reservedActionNames(): array
    {
        return array_keys($this->actionNames);
    }

    /**
     * Returns the declaration stored for a wire name, or null when no plugin registered it.
     */
    public function registeredAction(string $name): ?ActionContract
    {
        return $this->actionContracts[$name] ?? null;
    }

    /**
     * Stores the callback separately from reply filters so those filters can suppress a choice before it runs.
     *
     * $admits decides whether a choice may run, given the owner and revision admitted at offer time (null, null when
     * none was); without it only a choice with no admission runs. $release runs when the name is released.
     *
     * @param (Closure(?string, ?int): bool)|null $admits
     * @param (Closure(): void)|null $release
     */
    public function addActionInvoker(
        string $id,
        string $name,
        callable $handler,
        ?ActionContract $contract = null,
        ?Closure $admits = null,
        ?Closure $release = null,
    ): void {
        $this->actionInvokers[$name] = [
            'id' => $id, 'handler' => $handler, 'priority' => 0, 'sequence' => 0, 'admits' => $admits, 'release' => $release,
        ];
        if ($contract !== null) {
            $this->actionContracts[$name] = $contract->withOwner($id);
        }
    }

    /**
     * Calls the one registered provider for a choice the dialogue route has already validated.
     *
     * $trustedOwner and $trustedRevision are the opted-in admission copied from that offer.
     * They are omitted for a built-in and an action with no metadata.
     * An opted-in choice runs only when that invoker and its opt-in contract are still bound to
     * the admitted owner and a fresh read of the current policy is still that revision.
     * A removed invoker, a removed contract, an unconfigured replacement, another owner,
     * a partial binding, a moved revision, or a policy that can no longer run clears the action
     * and leaves the spoken line alone. A call with no admission runs an action without metadata.
     */
    public function invokeOfferedAction(
        DialogueReplyPayload $reply,
        ?string $trustedOwner = null,
        ?int $trustedRevision = null,
        ?int $actorCharacterId = null,
    ): DialogueReplyPayload {
        $name = $reply->data['action'] ?? null;
        $entry = is_string($name) ? ($this->actionInvokers[$name] ?? null) : null;
        $owner = $trustedOwner !== null && $trustedOwner !== '' ? $trustedOwner : null;
        $admitted = $owner !== null || $trustedRevision !== null;
        if ($entry === null) {
            return $admitted ? $this->clearOfferedAction($reply) : $reply;
        }
        $allowed = $entry['admits'] !== null ? ($entry['admits'])($owner, $trustedRevision) : !$admitted;
        if (!$allowed) {
            return $this->clearOfferedAction($reply);
        }
        $where = "action {$name}";
        $result = $this->call($entry, $where, $reply);
        if ($result === null) {
            return $this->clearOfferedAction($reply);
        }
        if (!$result[0] instanceof DialogueReplyPayload || $result[0]->requestId !== $reply->requestId) {
            $this->fail($entry['id'], $where, 'An action provider returned an invalid reply.');
            return $reply;
        }
        if ($actorCharacterId !== null && ($result[0]->data['action'] ?? null) === $name) {
            $this->runActionInGame($entry['id'], $name, $actorCharacterId);
        }

        return $result[0];
    }

    /**
     * Keeps the arguments and outcome data of the action handler that just ran, for its game script.
     *
     * @param array<string, mixed> $arguments
     */
    public function rememberActionArguments(string $name, array $arguments): void
    {
        $this->actionArguments[$name] = $arguments;
    }

    /**
     * Sends an action the NPC chose in dialogue to its game script, when the manifest names one.
     *
     * A failure only logs: the spoken line still goes out, and the action simply does not run in game.
     */
    private function runActionInGame(string $id, string $name, int $actorCharacterId): void
    {
        $arguments = $this->actionArguments[$name] ?? [];
        unset($this->actionArguments[$name]);
        $declaration = $this->registry->plugin($id)['actions'][$name] ?? null;
        if (!is_array($declaration) || ($declaration['script'] ?? null) === null) {
            return;
        }
        try {
            $requestId = (new GameBridge())->runAction($id, $name, $declaration, $actorCharacterId, null, 0.0, $arguments, 'dialogue');
            Logger::log(Logger::INFO, 'Plugins', "Plugin '{$id}' action '{$name}' sent to the game as {$requestId}.");
        } catch (Throwable $exception) {
            Logger::log(Logger::INFO, 'Plugins', "Plugin '{$id}' action '{$name}' did not reach the game: " . $exception->getMessage());
        }
    }

    /**
     * Drops the chosen action and keeps the spoken line.
     */
    private function clearOfferedAction(DialogueReplyPayload $reply): DialogueReplyPayload
    {
        $data = $reply->data;
        $data['action'] = '';

        return $reply->withData($data);
    }

    /**
     * Stores a handler; called by HostRegistrar while a plugin registers.
     */
    public function addHandler(string $id, string $hook, callable $handler, int $priority): void
    {
        $this->handlers[$hook][] = [
            'id' => $id,
            'priority' => $priority,
            'sequence' => $this->sequence++,
            'handler' => $handler,
        ];
    }

    /**
     * Lets one plugin register, if it has not yet, and returns the hooks it attached handlers to.
     *
     * PluginHookCheck uses it to compare a plugin's code with the hooks its manifest declares.
     *
     * @return list<string>
     */
    public function registeredHooks(string $id): array
    {
        if (!isset($this->registered[$id])) {
            $this->register($id);
        }
        $hooks = [];
        foreach ($this->handlers as $hook => $entries) {
            if (array_filter($entries, static fn (array $entry): bool => $entry['id'] === $id) !== []) {
                $hooks[] = (string) $hook;
            }
        }

        return $hooks;
    }

    /**
     * Loads the plugins that declared the hook, then returns its handlers in running order.
     *
     * Order: lower priority first, then the registry's load order (required
     * plugins before the ones that need them), then registration order.
     *
     * @return list<array{id: string, priority: int, sequence: int, handler: callable}>
     */
    private function handlersFor(string $hook): array
    {
        $loadOrder = array_flip($this->registry->ids());
        foreach ($this->registry->idsFor($hook) as $id) {
            if (!isset($this->registered[$id]) && !isset($this->stopped[$id])) {
                $this->register($id);
            }
        }

        $handlers = array_values(array_filter(
            $this->handlers[$hook] ?? [],
            fn (array $entry): bool => !isset($this->stopped[$entry['id']])
        ));
        usort($handlers, static fn (array $a, array $b): int => [$a['priority'], $loadOrder[$a['id']] ?? PHP_INT_MAX, $a['sequence']]
            <=> [$b['priority'], $loadOrder[$b['id']] ?? PHP_INT_MAX, $b['sequence']]);

        return $handlers;
    }

    /**
     * Creates a plugin and lets it register; a failure stops it for this process.
     */
    private function register(string $id): void
    {
        $this->registered[$id] = true;
        $plugin = $this->registry->plugin($id);
        // A plugin that ships only content has no code to register.
        if ($plugin === null || $plugin['entry'] === '') {
            return;
        }

        // Bundled folders are relative to plugins/; copies in the plugin store are absolute.
        $root = rtrim($this->pluginsDirectory, '/\\') . DIRECTORY_SEPARATOR;
        $autoload = array_map(
            static fn (string $path): string => preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $path) === 1 ? $path : $root . $path,
            $plugin['autoload']
        );
        try {
            $instance = PluginLoader::create($id, $plugin['entry'], $autoload);
            $context = $this->contextFactory !== null ? ($this->contextFactory)($id, $plugin) : new HostContext(
                $id,
                $plugin['version'],
                $plugin['settings'],
                $plugin['setting_types'] ?? [],
                $plugin['actions'] ?? [],
                $plugin['provides']['workers'] ?? [],
                fn (string $providerId, string $name): ?object => $this->service($id, $providerId, $name)
            );
            $this->contexts[$id] = $context;
            $instance->register(new HostRegistrar(
                $this,
                $context,
                $plugin['hooks'],
                $plugin['actions'] ?? [],
                $plugin['provides']['workers'] ?? []
            ));
        } catch (Throwable $exception) {
            $this->stopped[$id] = true;
            $this->releaseOwnedActions($id);
            $this->fail($id, 'register', $exception->getMessage(), true);
        }
    }

    /**
     * Runs one handler, timing it; returns [result] on success or null after a failure.
     *
     * @param array{id: string, priority: int, sequence: int, handler: callable} $entry
     * @return array{0: mixed}|null
     */
    private function call(array $entry, string $hook, ?object $value): ?array
    {
        if (isset($this->stopped[$entry['id']])) {
            return null;
        }

        // A dialogue hook on a background turn (Background Life talk, a memory summary, a profile update) runs in a
        // worker nobody waits on, like a deferred event.
        $background = $value !== null && method_exists($value, 'turnKind') && in_array($value->turnKind(), TurnKind::BACKGROUND, true);
        // Filters, events and actions run while the game waits; routes, deferred events and background turns do not.
        $synchronous = !$background
            && (in_array(Hooks::kindOf($hook), [Hooks::FILTER, Hooks::EVENT], true) || str_starts_with($hook, 'action '));
        // Deferred events and background turns run in workers, so their SQL gets the longer timeout.
        $timeout = $background || Hooks::kindOf($hook) === Hooks::DEFERRED_EVENT
            ? PluginSchemas::BACKGROUND_TIMEOUT_MS
            : PluginSchemas::SYNC_TIMEOUT_MS;
        PluginSchemas::takeTimeouts($entry['id']);
        $started = hrtime(true);
        if ($synchronous) {
            self::$synchronousDepth++;
        }
        try {
            // In a hook the game waits on, SQL gets only what is left of the budget (PluginSchemas::timeoutMs()).
            $deadline = $synchronous ? $started + $this->syncBudgetMs * 1_000_000 : null;
            $result = PluginSchemas::withTimeout($timeout, static fn (): mixed => ($entry['handler'])($value), $deadline);
        } catch (Throwable $exception) {
            PluginSchemas::takeTimeouts($entry['id']);
            $this->fail($entry['id'], $hook, $exception::class . ': ' . $exception->getMessage());
            return null;
        } finally {
            if ($synchronous) {
                self::$synchronousDepth--;
            }
        }
        $sqlTimedOut = PluginSchemas::takeTimeouts($entry['id']) > 0;
        if ($sqlTimedOut) {
            // The plugin caught the error itself; a statement stopped at its timeout still counts once.
            $this->fail($entry['id'], $hook, $synchronous
                ? "its SQL ran past the hook's {$this->syncBudgetMs} ms budget and was stopped."
                : "its SQL ran past the {$timeout} ms statement timeout and was stopped.");
        }

        $milliseconds = (hrtime(true) - $started) / 1e6;
        if ($synchronous && $milliseconds > $this->syncBudgetMs && !$sqlTimedOut) {
            // The result still counts; the time counts toward switching the plugin off, like an exception.
            $this->fail($entry['id'], $hook, sprintf(
                'took %.0f ms; a hook the game waits on must finish within %d ms. Move slow work to a deferred event or a worker.',
                $milliseconds,
                $this->syncBudgetMs
            ));
        } elseif ($milliseconds > $this->slowHandlerMs) {
            Logger::log(Logger::INFO, 'Plugins', sprintf(
                "Plugin '%s' took %.1f ms on '%s' (limit %d ms).",
                $entry['id'],
                $milliseconds,
                $hook,
                $this->slowHandlerMs
            ));
        }

        return [$result];
    }

    /**
     * Logs a failure and counts it; a plugin switched off by the count is not called again here.
     */
    private function fail(string $id, string $hook, string $message, bool $alreadyStopped = false): void
    {
        $error = "Plugin '{$id}' failed on '{$hook}': {$message}";
        $this->lastFailure = $message;
        Logger::log(Logger::ERROR, 'Plugins', $error);

        try {
            $switchedOff = $this->failures->record($id, $error);
        } catch (Throwable $exception) {
            // The database count is lost, so this process counts it and stops the plugin itself at the same limit.
            $unrecorded = $this->unrecordedFailures[$id] = ($this->unrecordedFailures[$id] ?? 0) + 1;
            $switchedOff = $unrecorded >= PluginManager::MAX_FAILURES;
            Logger::log(Logger::ERROR, 'Plugins', "Plugin '{$id}': could not record the failure ({$unrecorded} of "
                . PluginManager::MAX_FAILURES . ' unrecorded in this process' . ($switchedOff ? ', so it is stopped in this process only' : '')
                . '): ' . $exception->getMessage());
        }
        if ($switchedOff || $alreadyStopped) {
            $this->stopped[$id] = true;
        }
    }

    /**
     * Matches a path against a route pattern and returns the {name} values, or null when it does not match.
     *
     * @return array<string, string>|null
     */
    private static function match(string $pattern, string $path): ?array
    {
        $patternParts = explode('/', $pattern);
        $pathParts = $path === '' ? [] : explode('/', $path);
        if (count($patternParts) !== count($pathParts)) {
            return null;
        }

        $parameters = [];
        foreach ($patternParts as $index => $part) {
            if (preg_match('/^\{(\w+)\}$/', $part, $name) === 1) {
                $parameters[$name[1]] = rawurldecode($pathParts[$index]);
            } elseif ($part !== $pathParts[$index]) {
                return null;
            }
        }

        return $parameters;
    }

    /**
     * Refuses a hook that is not a deferred event, or a payload of another class than the hook's.
     *
     * @throws InvalidArgumentException When the hook or the payload is wrong.
     */
    private function requireDeferred(string $hook, DeferredEvent $event): void
    {
        $class = Hooks::DEFERRED_PAYLOADS[$hook] ?? throw new InvalidArgumentException("'{$hook}' is not a deferred event.");
        if (!$event instanceof $class) {
            throw new InvalidArgumentException("'{$hook}' carries {$class}, not " . $event::class . '.');
        }
    }

    /**
     * Refuses a hook called with the wrong method, which is a mistake in chim itself.
     *
     * @param list<string> $kinds
     * @throws InvalidArgumentException When the hook does not exist or has another kind.
     * @throws LogicException When a deferred event is notified directly.
     */
    private function requireKind(string $hook, array $kinds): void
    {
        $kind = Hooks::kindOf($hook);
        if ($kind === Hooks::DEFERRED_EVENT) {
            throw new LogicException("'{$hook}' is a deferred event; it is handled by the plugin-events worker.");
        }
        if ($kind === null || !in_array($kind, $kinds, true)) {
            throw new InvalidArgumentException("'{$hook}' cannot be called this way.");
        }
    }
}
