<?php

/**
 * The PluginContext a plugin gets inside PluginTestCase: settings, stores and NPC data in memory.
 *
 * It follows the real context's rules for settings and sizes, so a test fails where chim
 * would. Services that need chim's database or a running game (database, game, tts) come from the test
 * through PluginTestCase::useService(), usually as PHPUnit stubs; core(), llm(), stt() and vision() need a real
 * chim and throw here. Log lines are kept for the test to read.
 */
declare(strict_types=1);

namespace Chim\Testing;

use Chim\Managers\PluginManager\Api\Core\CoreService;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginDatabase;
use Chim\Managers\PluginManager\Api\PluginStore;
use Chim\Managers\PluginManager\Api\GameService;
use Chim\Managers\PluginManager\Api\LlmService;
use Chim\Managers\PluginManager\Api\SttService;
use Chim\Managers\PluginManager\Api\TtsService;
use Chim\Managers\PluginManager\Api\VisionService;
use Chim\Managers\PluginManager\HostStore;
use InvalidArgumentException;
use LogicException;

final class MemoryPluginContext implements PluginContext
{
    // The limit of one plugin's entry in an NPC's plugins_data, as JSON.
    private const MAX_NPC_DATA_BYTES = 65536;

    private readonly MemoryPluginStore $globalStore;
    private readonly MemoryPluginStore $saveStore;

    /** @var array<int, array<string, mixed>> Character id => this plugin's NPC data. */
    private array $npcData = [];

    /** @var list<array{level: int, message: string}> */
    private array $logs = [];

    /** @var list<string> Worker names wakeWorker() was asked for. */
    private array $wokenWorkers = [];

    /**
     * Keeps what the compiled registry says about the plugin, and the services the test supplied.
     *
     * @param array<string, mixed> $settings Every declared setting with its value.
     * @param list<string> $workerNames The names in the manifest "workers" object.
     * @param array<string, object> $services Test services by name: "database", "game", "tts", or "<plugin id>/<name>".
     */
    public function __construct(
        private readonly string $id,
        private readonly string $version,
        private readonly array $settings,
        private readonly array $workerNames,
        private readonly array $services,
    ) {
        $this->globalStore = new MemoryPluginStore();
        $this->saveStore = new MemoryPluginStore();
    }

    /**
     * Returns the plugin id.
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Returns the version in plugin.json.
     */
    public function version(): string
    {
        return $this->version;
    }

    /**
     * Returns a declared setting; an undeclared name throws as it does in chim.
     */
    public function setting(string $name): mixed
    {
        if (!array_key_exists($name, $this->settings)) {
            throw new InvalidArgumentException("Plugin '{$this->id}' has no setting '{$name}' in its plugin.json.");
        }

        return $this->settings[$name];
    }

    /**
     * Keeps the log line for the test instead of writing chim's log.
     */
    public function log(int $level, string $message): void
    {
        $this->logs[] = ['level' => $level, 'message' => $message];
    }

    /**
     * Returns this plugin's data of an NPC, [] when none.
     *
     * @return array<string, mixed>
     */
    public function npcData(int $characterId): array
    {
        return $this->npcData[$characterId] ?? [];
    }

    /**
     * Replaces this plugin's data of an NPC after the real size check; [] removes it. Always true here.
     *
     * @param array<string, mixed> $data
     */
    public function setNpcData(int $characterId, array $data): bool
    {
        if ($data === []) {
            unset($this->npcData[$characterId]);
            return true;
        }
        $this->npcData[$characterId] = json_decode(HostStore::encode($data, self::MAX_NPC_DATA_BYTES), true, 512, JSON_THROW_ON_ERROR);

        return true;
    }

    /**
     * Returns the in-memory global key/value store.
     */
    public function globalStore(): PluginStore
    {
        return $this->globalStore;
    }

    /**
     * Returns the in-memory save-aware store. Saves and loads do not cut it here: a test has no save timeline, and its
     * set() works without a loaded save.
     */
    public function saveStore(): PluginStore
    {
        return $this->saveStore;
    }

    /**
     * Returns the database service the test supplied.
     *
     * @throws LogicException When the test supplied none.
     */
    public function database(): PluginDatabase
    {
        return $this->requireService('database', PluginDatabase::class);
    }

    /**
     * Always throws: core data needs a real chim database.
     *
     * @throws LogicException
     */
    public function core(): CoreService
    {
        throw new LogicException('core() needs chim\'s database; PluginTestCase has none. Test the code around it, or link the plugin in dev mode.');
    }

    /**
     * Always throws: LLM calls need a real chim.
     *
     * @throws LogicException
     */
    public function llm(): LlmService
    {
        throw new LogicException('llm() needs a real chim; PluginTestCase has none. Test the code around it, or link the plugin in dev mode.');
    }

    /**
     * Returns the game service the test supplied.
     *
     * @throws LogicException When the test supplied none.
     */
    public function game(): GameService
    {
        return $this->requireService('game', GameService::class);
    }

    /**
     * Returns the TTS service the test supplied.
     *
     * @throws LogicException When the test supplied none.
     */
    public function tts(): TtsService
    {
        return $this->requireService('tts', TtsService::class);
    }

    /**
     * Always throws: speech-to-text calls need a real chim.
     *
     * @throws LogicException
     */
    public function stt(): SttService
    {
        throw new LogicException('stt() needs a real chim; PluginTestCase has none. Test the code around it, or link the plugin in dev mode.');
    }

    /**
     * Always throws: vision calls need a real chim.
     *
     * @throws LogicException
     */
    public function vision(): VisionService
    {
        throw new LogicException('vision() needs a real chim; PluginTestCase has none. Test the code around it, or link the plugin in dev mode.');
    }

    /**
     * Records the wake-up of a worker in the manifest "workers" object and returns true, as a running supervisor would.
     *
     * @throws InvalidArgumentException When the worker is not listed.
     */
    public function wakeWorker(string $name): bool
    {
        if (!in_array($name, $this->workerNames, true)) {
            throw new InvalidArgumentException("Worker '{$name}' has no entry in the \"workers\" object of plugin '{$this->id}'.");
        }
        $this->wokenWorkers[] = $name;

        return true;
    }

    /**
     * Returns another plugin's service the test supplied as "<plugin id>/<name>", or null.
     */
    public function service(string $pluginId, string $name): ?object
    {
        return $this->services["{$pluginId}/{$name}"] ?? null;
    }

    /**
     * Returns the log lines written so far.
     *
     * @return list<array{level: int, message: string}>
     */
    public function logs(): array
    {
        return $this->logs;
    }

    /**
     * Returns the workers woken so far, in order.
     *
     * @return list<string>
     */
    public function wokenWorkers(): array
    {
        return $this->wokenWorkers;
    }

    /**
     * Returns a test service of the expected type.
     *
     * @template T of object
     * @param class-string<T> $type
     * @return T
     * @throws LogicException When the test supplied none, or one of another type.
     */
    private function requireService(string $name, string $type): object
    {
        $service = $this->services[$name] ?? null;
        if (!$service instanceof $type) {
            throw new LogicException("{$name}() has no test double: call \$this->useService('{$name}', \$this->createStub(\\{$type}::class)) before loadPlugin().");
        }

        return $service;
    }
}
