<?php

/**
 * The PluginContext the host gives one plugin: its identity, settings, log channel and data services.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\PluginData;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\Core\CoreService;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginDatabase;
use Chim\Managers\PluginManager\Api\PluginStore;
use Chim\Managers\PluginManager\Api\GameService;
use Chim\Managers\PluginManager\Api\LlmService;
use Chim\Managers\PluginManager\Api\SttService;
use Chim\Managers\PluginManager\Api\TtsService;
use Chim\Managers\PluginManager\Api\VisionService;
use Chim\Workers\Supervisor\WorkerWake;
use Closure;
use InvalidArgumentException;
use LogicException;

final class HostContext implements PluginContext
{
    private const MAX_NPC_DATA_BYTES = 65536;

    private ?PluginStore $globalStore = null;

    private ?PluginStore $saveStore = null;

    private ?PluginDatabase $database = null;

    private ?CoreService $core = null;

    private ?LlmService $llm = null;

    private ?GameService $game = null;

    private ?TtsService $tts = null;

    private ?SttService $stt = null;

    private ?VisionService $vision = null;

    /** @var array<int, int> Timeline revision of the last NPC read, by character. */
    private array $npcDataRevisions = [];

    private ?string $npcDataPlaythrough = null;

    /**
     * @param array<string, mixed> $settings Every declared setting with its saved value or default.
     * @param array<string, string> $settingTypes The declared type of each setting.
     * @param array<string, array<string, mixed>> $actions The manifest "actions", for game()->runAction().
     * @param list<string> $workerNames The names in the manifest "workers" object, for wakeWorker().
     * @param (Closure(string, string): ?object)|null $services Returns another plugin's service; null has none.
     */
    public function __construct(
        private readonly string $id,
        private readonly string $version,
        private readonly array $settings,
        private readonly array $settingTypes = [],
        private readonly array $actions = [],
        private readonly array $workerNames = [],
        private readonly ?Closure $services = null,
    ) {
    }

    /** Limits NPC data access to the owner of a deferred event while its handler runs. */
    public function withNpcDataPlaythrough(string $playthroughId, callable $handler): mixed
    {
        $previous = $this->npcDataPlaythrough;
        $this->npcDataPlaythrough = $playthroughId;
        try {
            return $handler();
        } finally {
            $this->npcDataPlaythrough = $previous;
        }
    }

    /**
     * Returns the plugin id.
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Returns the installed version.
     */
    public function version(): string
    {
        return $this->version;
    }

    /**
     * Returns a declared setting; an undeclared name is a programming error in the plugin.
     */
    public function setting(string $name): mixed
    {
        if (!array_key_exists($name, $this->settings)) {
            throw new InvalidArgumentException("Plugin '{$this->id}' has no setting '{$name}' in its plugin.json.");
        }

        return $this->settings[$name];
    }

    /**
     * Writes to the application log under "Plugin:<id>".
     */
    public function log(int $level, string $message): void
    {
        Logger::log($level, 'Plugin:' . $this->id, $message);
    }

    /**
     * Returns the plugin's entry of an NPC's plugins_data.
     *
     * @return array<string, mixed>
     */
    public function npcData(int $characterId): array
    {
        Database::boot();
        $read = Playthrough::captureWorkerControl(
            fn (array $control): ?string => $this->npcDataPlaythrough === null || $this->npcDataPlaythrough === $control['playthrough_id']
                ? PluginData::npcData($characterId, $this->id)
                : null
        );
        $this->npcDataRevisions[$characterId] = $read['control_revision'];
        $json = $read['input'];
        $data = $json === null ? null : json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : [];
    }

    /**
     * Replaces, or with [] removes, the plugin's entry of an NPC's plugins_data.
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException When the data is too large or not JSON.
     */
    public function setNpcData(int $characterId, array $data): bool
    {
        $json = $data === [] ? null : HostStore::encode($data, self::MAX_NPC_DATA_BYTES);
        Database::boot();

        $revision = $this->npcDataRevisions[$characterId] ?? null;
        if ($this->npcDataPlaythrough !== null) {
            $control = Playthrough::captureWorkerControl();
            if ($control['playthrough_id'] !== $this->npcDataPlaythrough) {
                return false;
            }
            $revision ??= $control['control_revision'];
        }

        return PluginData::setNpcData($characterId, $this->id, $json, $revision);
    }

    /**
     * Returns the plugin's global key/value store, which does not follow saves.
     */
    public function globalStore(): PluginStore
    {
        return $this->globalStore ??= new HostStore($this->id);
    }

    /**
     * Returns the plugin's save-aware key/value store.
     */
    public function saveStore(): PluginStore
    {
        return $this->saveStore ??= new HostSaveStore($this->id);
    }

    /**
     * Returns access to the plugin's own tables.
     */
    public function database(): PluginDatabase
    {
        return $this->database ??= new HostDatabase($this->id);
    }

    /**
     * Returns the helpers that read and write chim's own data.
     */
    public function core(): CoreService
    {
        return $this->core ??= new CoreService($this->id);
    }

    /**
     * Returns the LLM service.
     *
     */
    public function llm(): LlmService
    {
        self::refuseInInstallStep('llm()');

        return $this->llm ??= new LlmService($this->id, $this->connectorSetting(...));
    }

    /**
     * Returns the service that sends this plugin's pushes to the running game.
     */
    public function game(): GameService
    {
        self::refuseInInstallStep('game()');

        return $this->game ??= new HostGameService($this->id, $this->actions);
    }

    /**
     * Returns the TTS service.
     *
     */
    public function tts(): TtsService
    {
        self::refuseInInstallStep('tts()');

        return $this->tts ??= new HostTtsService($this->id, fn (): GameService => $this->game(), $this->connectorSetting(...));
    }

    /**
     * Returns the speech-to-text service.
     */
    public function stt(): SttService
    {
        self::refuseInInstallStep('stt()');

        return $this->stt ??= new SttService($this->id, $this->connectorSetting(...));
    }

    /**
     * Returns the vision service.
     */
    public function vision(): VisionService
    {
        self::refuseInInstallStep('vision()');

        return $this->vision ??= new VisionService($this->id, $this->connectorSetting(...));
    }

    /**
     * Returns the connector id a connector setting holds, 0 for the Global connector, after checking its declared type.
     *
     * @throws InvalidArgumentException When the setting is undeclared, of another type or holds no connector id.
     */
    private function connectorSetting(string $name, string $type): int
    {
        $value = $this->setting($name);
        if (($this->settingTypes[$name] ?? $type) !== $type || !is_int($value) || $value < 0) {
            throw new InvalidArgumentException("Setting '{$name}' of plugin '{$this->id}' is not a {$type} setting.");
        }

        return $value;
    }

    /**
     * Asks the worker supervisor to run one of this plugin's workers soon; false when the signal was not written.
     *
     * @throws InvalidArgumentException When the worker has no entry in the manifest "workers" object.
     */
    public function wakeWorker(string $name): bool
    {
        if (!in_array($name, $this->workerNames, true)) {
            throw new InvalidArgumentException("Worker '{$name}' has no entry in the \"workers\" object of plugin '{$this->id}'.");
        }

        return (new WorkerWake())->signal("{$this->id}:{$name}");
    }

    /**
     * Returns a service another plugin offers, or null when that plugin is off or offers no such service.
     *
     * @throws InvalidArgumentException When this plugin lists $pluginId in neither "requires" nor "suggests".
     */
    public function service(string $pluginId, string $name): ?object
    {
        return $this->services === null ? null : ($this->services)($pluginId, $name);
    }

    /**
     * Refuses a model, voice or game call in install() or upgrade(): they run inside the install transaction, which is
     * for database work only.
     */
    private static function refuseInInstallStep(string $service): void
    {
        if (PluginManager::inInstallStep()) {
            throw new LogicException("{$service} cannot run in install() or upgrade(): they run inside the install transaction,"
                . ' which is for database work only. Call it from a deferred event, a worker or a route.');
        }
    }
}
