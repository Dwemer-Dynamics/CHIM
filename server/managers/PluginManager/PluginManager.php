<?php

/**
 * Manages the life of server plugins: finding and installing them, enabling and disabling them, upgrading,
 * changing their settings, uninstalling, switching off the ones that keep failing, and compiling the registry.
 *
 * Installing and upgrading run the plugin's SQL migrations (PluginMigrator)
 * before its install() or upgrade() step. When migrations will change a schema
 * that holds tables, PluginSchemas::backup() first saves it to the backup
 * folder: CHIM_PLUGIN_BACKUPS, or "plugins" in the Control Panel backup folder.
 *
 * The plugins folder holds the code and core_plugins holds the
 * decisions. Every change of state rebuilds cache/plugins.php, so game
 * requests never scan folders or query core_plugins to find plugins.
 *
 * Plugins from the game mod (source "mod") are not in the plugins
 * folder: PluginSync places each copy in the plugin store, outside the
 * deployed code, and installCopy() switches the row to it. scan() leaves
 * those rows alone.
 *
 * Dev mode: link() runs a plugin straight from an author's
 * folder (source "dev"). Sync and scan never touch a linked plugin, and
 * loadRegistry() links it again when its manifest or migration files change.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Plugin;
use Chim\Core\Entities\System\PluginData;
use Chim\Core\Entities\System\PluginEvent;
use Chim\Core\Entities\System\OghmaCustom;
use Chim\Lib\GameProfile;
use Chim\Lib\Logger;
use Chim\Managers\DatabaseBackups\BackupStore;
use Chim\Managers\PluginManager\Api\Core\ActionEditor;
use Chim\Managers\PluginManager\Api\Core\ConfigAccess;
use Chim\Managers\PluginManager\Api\Core\NpcEditor;
use Chim\Managers\PluginManager\Api\Core\NpcProfiles;
use Chim\Managers\PluginManager\Api\Core\ProfileWriter;
use Chim\Managers\PluginManager\Api\Core\PromptEditor;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\PluginApi;
use Chim\Managers\PluginManager\Api\InstallablePlugin;
use Chim\Managers\PluginManager\Api\Payload\SettingsChangedEvent;
use Chim\Managers\MessageHandler\Notification\HttpMessageNotifier;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class PluginManager implements PluginFailures
{
    // A plugin that fails this many times within the window is switched off.
    public const MAX_FAILURES = 5;
    public const FAILURE_WINDOW_SECONDS = 600;

    private const DEFAULT_PLUGINS_DIRECTORY = __DIR__ . '/../../plugins';
    private const DEFAULT_REGISTRY_FILE = __DIR__ . '/../../cache/plugins.php';
    // Where copies from the game mod live, unless CHIM_PLUGIN_STORE names another folder.
    private const DEFAULT_STORE_DIRECTORY = '/var/lib/chim/plugins';
    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';

    public const SOURCE_MOD = 'mod';
    public const SOURCE_BUNDLED = 'bundled';
    // An author's folder linked with "bin/plugins.php link".
    public const SOURCE_DEV = 'dev';
    // A plugin draft the assistant builds through /api/v1/plugins/drafts (PluginDrafts); it runs in place like a dev link.
    public const SOURCE_STUDIO = 'studio';
    // Sources that run straight from a folder outside the store's hashed copies; sync and scan leave them alone.
    public const LINKED_SOURCES = [self::SOURCE_DEV, self::SOURCE_STUDIO];
    // The advisory lock every sync, install and change of plugin state holds (withSyncLock()).
    public const SYNC_LOCK_KEY = 'chim.plugin_sync';
    // With the plugin id: held while an install or upgrade migrates a plugin (whileMigrating()).
    private const MIGRATING_LOCK_PREFIX = 'chim.plugin_migrating.';

    // The README in a plugin description (the admin API) is cut at this size.
    private const MAX_README_BYTES = 65536;

    // How many withSyncLock() calls are running in this process; only the outermost takes and frees the lock.
    private static int $syncLockDepth = 0;

    // How many install() or upgrade() steps are running in this process; llm(), tts() and game() refuse to run in one.
    private static int $installStepDepth = 0;

    /**
     * Creates a manager for a plugins folder, the registry file it compiles and the plugin store.
     */
    public function __construct(
        private readonly string $pluginsDirectory,
        private readonly string $registryFile,
        private readonly ManifestReader $reader = new ManifestReader(),
        private readonly PluginMigrator $migrator = new PluginMigrator(),
        private readonly string $storeDirectory = self::DEFAULT_STORE_DIRECTORY,
        private readonly ?\Closure $statusPush = null,
        private readonly ?string $backupDirectory = null,
    ) {
    }

    /**
     * Runs $work while holding the database-wide advisory lock of plugin syncs, installs and state changes.
     *
     * Every method that changes core_plugins or rebuilds the registry runs inside it, so a sync and a click on
     * Server Plugins never interleave. A call made while this process already holds it (a sync that installs, an
     * enable that rebuilds) runs at once instead of waiting on itself.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function withSyncLock(callable $work): mixed
    {
        $outermost = self::$syncLockDepth === 0;
        if ($outermost) {
            Database::boot();
            PluginData::holdAdvisoryLock(self::SYNC_LOCK_KEY);
        }
        self::$syncLockDepth++;
        try {
            return $work();
        } finally {
            self::$syncLockDepth--;
            if ($outermost) {
                PluginData::releaseAdvisoryLock(self::SYNC_LOCK_KEY);
            }
        }
    }

    /**
     * Tells whether a plugin's install() or upgrade() step is running in this process.
     */
    public static function inInstallStep(): bool
    {
        return self::$installStepDepth > 0;
    }

    /**
     * Runs an install() or upgrade() step. It runs inside the install transaction, which is for database work only,
     * so it gets the background statement timeout and HostContext refuses llm(), tts() and game() in it.
     */
    private static function installStep(callable $work): void
    {
        self::$installStepDepth++;
        try {
            PluginSchemas::withTimeout(PluginSchemas::BACKGROUND_TIMEOUT_MS, $work);
        } finally {
            self::$installStepDepth--;
        }
    }

    /**
     * Runs the migrations of a plugin that may be running (an upgrade, a new mod copy) under its migrating lock.
     *
     * Its hooks in other requests may time out on the tables the migrations lock; record() does not count those
     * failures while the lock is held, so an update cannot switch the plugin off.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private static function whileMigrating(string $id, callable $work): mixed
    {
        PluginData::holdAdvisoryLock(self::MIGRATING_LOCK_PREFIX . $id);
        try {
            return $work();
        } finally {
            PluginData::releaseAdvisoryLock(self::MIGRATING_LOCK_PREFIX . $id);
        }
    }

    /**
     * Returns the manager for the project's plugins/ folder, cache/plugins.php and the plugin store.
     */
    public static function createDefault(): self
    {
        $store = getenv('CHIM_PLUGIN_STORE');
        // Plugin schema backups go next to the Control Panel backups unless CHIM_PLUGIN_BACKUPS names another folder.
        $backups = getenv('CHIM_PLUGIN_BACKUPS');
        if (!is_string($backups) || $backups === '') {
            $config = is_file(self::CONFIG_FILE) ? require self::CONFIG_FILE : [];
            $backups = BackupStore::fromConfig(is_array($config) ? $config : [])->directory() . '/plugins';
        }

        return new self(
            self::DEFAULT_PLUGINS_DIRECTORY,
            self::DEFAULT_REGISTRY_FILE,
            storeDirectory: is_string($store) && $store !== '' ? $store : self::DEFAULT_STORE_DIRECTORY,
            // Status changes outside a sync reach the game's status cache at once; saved settings ride along, with
            // the names of the settings a save changed.
            statusPush: static function (array $status, array $settings = [], array $changed = []): void {
                $message = ['type' => 'plugins.status', 'status' => $status];
                if ($settings !== []) {
                    $message['settings'] = $settings;
                }
                if ($changed !== []) {
                    $message['changed'] = $changed;
                }
                HttpMessageNotifier::fromConfig(require self::CONFIG_FILE)->push($message);
            },
            backupDirectory: $backups
        );
    }

    /**
     * Pushes a plugin's new status to the game on its socket ({"type": "plugins.status", "status": {id: status}}).
     *
     * With $withSettings the push also carries {"settings": {id: values}}, which the game puts in place of the
     * plugin's old values, as a sync answer does. After a save, $changed adds {"changed": {id: [names]}}: the settings
     * whose value the save changed, secret ones included (by name only). A game that is not connected, or a
     * notify-server that is down, only logs: the next sync answers the status and settings anyway.
     *
     * @param list<string> $changed
     */
    private function announceStatus(string $id, bool $withSettings = false, array $changed = []): void
    {
        if ($this->statusPush === null) {
            return;
        }
        try {
            $row = Plugin::find($id);
            if ($row !== null) {
                // "Secret" settings never reach the game, here as in the sync answer.
                $settings = $withSettings ? [$id => (object) $this->publicSettingsOf($id)] : [];
                ($this->statusPush)([$id => PluginStatus::of($row)], $settings, $changed === [] ? [] : [$id => $changed]);
            }
        } catch (Throwable $exception) {
            Logger::log(Logger::INFO, 'Plugins', "Status of '{$id}' not pushed to the game: " . $exception->getMessage());
        }
    }

    /**
     * Returns the folder that holds the copies of mod plugins, one subfolder per id.
     */
    public function storeDirectory(): string
    {
        return rtrim($this->storeDirectory, '/\\');
    }

    /**
     * Returns the saved problems the game reported and the folders chim refused (PluginProblems).
     */
    public function problems(): PluginProblems
    {
        return new PluginProblems($this->storeDirectory());
    }

    /**
     * Returns the folder that holds one subfolder per plugin.
     */
    public function pluginsDirectory(): string
    {
        return $this->pluginsDirectory;
    }

    /**
     * Returns the path of the compiled registry.
     */
    public function registryFile(): string
    {
        return $this->registryFile;
    }

    /**
     * Compares the plugin folders with core_plugins and brings the rows up to date.
     *
     * New valid plugins are installed disabled. A folder with a newer
     * version asks for an upgrade, an older one is refused, a broken manifest
     * or an incompatible API marks the row, and a vanished folder marks it
     * missing. Returns one line per plugin describing what happened.
     *
     * @return array<string, string> Plugin id => outcome.
     */
    public function scan(): array
    {
        return self::withSyncLock(function (): array {
            $now = self::now();
            $report = [];
            $rows = [];
            foreach (Plugin::findAll() as $row) {
                $rows[$row->getId()] = $row;
            }
            // Scan also turns the plugin SQL guard on once a database admin made the role usable.
            PluginSchemas::setUpInstalled();

            foreach ($this->folders() as $id => $directory) {
                $row = $rows[$id] ?? null;
                unset($rows[$id]);
                if ($row !== null && $row->getSource() === self::SOURCE_MOD) {
                    // A mod copy runs instead of this folder; sync decides between them.
                    $report[$id] = 'mod copy active';
                    continue;
                }
                if ($row !== null && in_array($row->getSource(), self::LINKED_SOURCES, true)) {
                    // A linked folder or draft runs instead of this one until it is unlinked or deleted.
                    $report[$id] = 'dev link active';
                    continue;
                }
                try {
                    $manifest = $this->reader->read($directory);
                } catch (InvalidManifestException $exception) {
                    $reason = implode(' ', $exception->problems);
                    if ($row === null) {
                        Plugin::create($id, $id, '0.0.0', PluginState::Invalid->value, $reason, $now);
                        Plugin::changeCopy($id, self::SOURCE_BUNDLED, null, null, $now);
                    } else {
                        Plugin::changeState($id, PluginState::Invalid->value, $reason, $now);
                    }
                    $report[$id] = 'invalid: ' . implode(' ', $exception->problems);
                    continue;
                }
                $report[$id] = $this->scanOne($manifest, $row, $now);
            }

            foreach ($rows as $id => $row) {
                if (in_array($row->getSource(), [self::SOURCE_MOD, ...self::LINKED_SOURCES], true)) {
                    continue;
                }
                if ($row->getState() !== PluginState::Missing->value) {
                    Plugin::changeState($id, PluginState::Missing->value, 'The plugin folder was removed.', $now);
                }
                $report[$id] = 'missing';
            }

            $this->rebuildRegistry();
            ksort($report);

            return $report;
        });
    }

    /**
     * Switches a plugin on after checking its state, its compatibility, and the plugins it requires or conflicts with.
     *
     * This is the user's choice, so it also clears an earlier "off" by the user.
     *
     * @throws InvalidArgumentException When the plugin cannot be enabled; the message says why.
     */
    public function enable(string $id): void
    {
        self::withSyncLock(function () use ($id): void {
            $row = $this->row($id);
            $state = PluginState::from($row->getState());
            if ($state === PluginState::Enabled) {
                return;
            }
            if (!$state->canBeEnabled()) {
                throw new InvalidArgumentException("Plugin '{$id}' is {$state->value} and cannot be enabled.");
            }

            $problem = $this->blockingProblem($this->readManifest($id));
            if ($problem !== null) {
                throw new InvalidArgumentException($problem[1]);
            }

            $now = self::now();
            Plugin::resetFailures($id, $now);
            Plugin::changeUserDisabled($id, false, $now);
            Plugin::changeStateReason($id, null, $now);
            Plugin::changeState($id, PluginState::Enabled->value, null, $now);
            $this->rebuildRegistry();
            // Settings ride along: a save while it was disabled pushed nothing, so the game may hold older values.
            $this->announceStatus($id, true);
        });
    }

    /**
     * Switches a plugin off at the user's request; refused while another enabled plugin requires it.
     *
     * The choice is remembered: a sync from the game never switches it back on.
     *
     * @throws InvalidArgumentException When the plugin is unknown or still required.
     */
    public function disable(string $id): void
    {
        self::withSyncLock(function () use ($id): void {
            $row = $this->row($id);
            if ($row->getState() !== PluginState::Enabled->value) {
                if ($row->getState() === PluginState::Disabled->value && !$row->isUserDisabled()) {
                    $now = self::now();
                    Plugin::changeUserDisabled($id, true, $now);
                    Plugin::changeStateReason($id, 'user', $now);
                    $this->rebuildRegistry();
                    $this->announceStatus($id);
                }
                return;
            }

            $dependents = [];
            foreach (array_keys($this->enabledVersions()) as $otherId) {
                if ($otherId !== $id && isset($this->readManifest($otherId)->requires[$id])) {
                    $dependents[] = $otherId;
                }
            }
            if ($dependents !== []) {
                throw new InvalidArgumentException("Plugin '{$id}' is required by " . implode(', ', $dependents) . '; disable them first.');
            }

            $now = self::now();
            Plugin::changeUserDisabled($id, true, $now);
            Plugin::changeStateReason($id, 'user', $now);
            Plugin::changeState($id, PluginState::Disabled->value, null, $now);
            $this->rebuildRegistry();
            $this->announceStatus($id);
        });
    }

    /**
     * Installs, upgrades or downgrades a plugin to the copy in $directory, and enables it unless it is sticky off.
     *
     * Sync uses it for mod copies in the plugin store, and for a bundled
     * folder taking over again when its mod copy is gone. It checks the
     * manifest, the API and the plugins it requires or conflicts with. A
     * downgrade first runs the active copy's .down.sql files for the
     * migrations the older copy lacks, and is refused when one is missing.
     * Those undo files, the new migrations and the install() or upgrade() step
     * run in one transaction, so a failure leaves a previous copy active.
     * Returns the wire status of the copy that was offered.
     *
     * @return array{state: string, code: int, version: string, source: string, reason: string|null, message: string}
     */
    public function installCopy(string $id, string $directory, string $source, ?string $folderHash): array
    {
        return self::withSyncLock(function () use ($id, $directory, $source, $folderHash): array {
            $now = self::now();
            $row = Plugin::find($id);
            // Bundled copies are found by id in plugins/; mod and dev copies keep their own folder.
            $storePath = $source === self::SOURCE_BUNDLED ? null : $directory;
            try {
                $manifest = $this->reader->read($directory, $id);
            } catch (InvalidManifestException $exception) {
                return $this->refuseCopy($row, $id, $source, $folderHash, $storePath, PluginState::Invalid, 'bad_manifest', implode(' ', $exception->problems), null);
            }

            $problem = $this->blockingProblem($manifest);
            if ($problem !== null) {
                return $this->refuseCopy($row, $id, $source, $folderHash, $storePath, PluginState::Incompatible, $problem[0], $problem[1], $manifest);
            }

            // A downgrade undoes, newest first, what the active copy applied and the offered copy does not know.
            $undo = [];
            $activeDirectory = $row === null ? null : $this->folderOf($row);
            $downgrade = $row !== null && version_compare($manifest->version, $row->getVersion()) < 0;
            if ($downgrade) {
                $offered = PluginMigrator::files($directory);
                $active = is_dir((string) $activeDirectory) ? PluginMigrator::files((string) $activeDirectory) : [];
                foreach (array_reverse(PluginData::appliedMigrations($id)) as $name) {
                    if (isset($offered[$name])) {
                        continue;
                    }
                    if (($active[$name]['down'] ?? null) === null) {
                        // The newer copy keeps running as it was and nothing is dropped; only the older copy is refused.
                        $message = "Older version {$manifest->version} of {$manifest->name} can't be used: {$row->getVersion()} cannot be"
                            . " rolled back (it has no {$name}.down.sql). Reinstall {$row->getVersion()} or newer.";
                        Plugin::changeState($id, $row->getState(), $message, $now);
                        return PluginStatus::make('incompatible', $manifest->version, $source, 'cannot_downgrade', $message);
                    }
                    $undo[$name] = (string) file_get_contents($active[$name]['down']);
                }
            }

            PluginSchemas::setUp([$id]);
            $stage = 'migration_failed';
            try {
                self::whileMigrating($id, function () use ($id, $manifest, $row, $undo, $downgrade, &$stage): void {
                    $this->backUpBeforeMigrating($id, $row?->getVersion(), $manifest->directory, $undo !== []);
                    PluginData::transactional(function () use ($id, $manifest, $row, $undo, $downgrade, &$stage): void {
                        foreach ($undo as $name => $sql) {
                            $this->migrator->revert($id, $name, $sql);
                        }
                        $this->migrator->migrate($id, $manifest->directory);
                        $stage = 'install_failed';
                        $instance = PluginLoader::create($id, $manifest->entry, $manifest->autoload);
                        self::installStep(function () use ($instance, $manifest, $row, $downgrade): void {
                            if ($instance instanceof InstallablePlugin && $row === null) {
                                $instance->install($this->contextFor($manifest, []));
                            } elseif ($instance instanceof InstallablePlugin && !$downgrade) {
                                $instance->upgrade($this->contextFor($manifest, $row->getSettings()), $row->getVersion());
                            }
                        });
                    });
                });
            } catch (Throwable $exception) {
                $message = ($stage === 'migration_failed' ? 'Migration failed: ' : 'Install failed: ') . $exception->getMessage();
                return $this->refuseCopy($row, $id, $source, $folderHash, $storePath, PluginState::Invalid, $stage, $message, $manifest);
            }

            if ($row === null) {
                $row = Plugin::create($id, $manifest->name, $manifest->version, PluginState::Disabled->value, null, $now);
            }
            Plugin::changeVersion($id, $manifest->name, $manifest->version, $now);
            Plugin::changeCopy($id, $source, $folderHash, $storePath, $now);
            $this->migrateSettings($manifest, $row->getSettings());
            if ($row->isUserDisabled()) {
                // An error of an earlier refused copy no longer applies to the copy now installed.
                Plugin::resetFailures($id, $now);
                Plugin::changeState($id, PluginState::Disabled->value, null, $now);
                Plugin::changeStateReason($id, 'user', $now);
            } elseif ($row->getState() === PluginState::AutoDisabled->value) {
                // Sticky: only the user enables it again, on Server Plugins.
                Plugin::changeStateReason($id, 'auto_disabled', $now);
            } else {
                Plugin::resetFailures($id, $now);
                Plugin::changeState($id, PluginState::Enabled->value, null, $now);
                Plugin::changeStateReason($id, null, $now);
            }
            $this->rebuildRegistry();
            $this->problems()->forget([$id]);
            if ($activeDirectory !== null && $activeDirectory !== $storePath) {
                $this->pruneCopies($id, $storePath, $activeDirectory);
            }

            return PluginStatus::of($this->row($id));
        });
    }

    /**
     * Runs a plugin straight from an author's folder (dev mode, source "dev") and returns its wire status.
     *
     * The folder is installed like a mod copy: migrations, then install() or
     * upgrade(), then enabled unless the user switched it off. A store copy it
     * replaces stays in the store. Sync and scan leave a linked plugin
     * alone, and loadRegistry() links it again whenever its manifest or
     * migration files change. PluginDrafts links a draft with $source "studio".
     *
     * @return array{state: string, code: int, version: string, source: string, reason: string|null, message: string}
     * @throws InvalidArgumentException When the folder has no valid manifest or the plugin cannot run.
     */
    public function link(string $folder, string $source = self::SOURCE_DEV): array
    {
        return self::withSyncLock(function () use ($folder, $source): array {
            $directory = realpath($folder);
            if ($directory === false || !is_file($directory . DIRECTORY_SEPARATOR . ManifestReader::FILE_NAME)) {
                throw new InvalidArgumentException('No ' . ManifestReader::FILE_NAME . " in '{$folder}'.");
            }
            try {
                $id = $this->reader->read($directory)->id;
            } catch (InvalidManifestException $exception) {
                throw new InvalidArgumentException(implode(' ', $exception->problems));
            }

            $status = $this->installCopy($id, $directory, $source, null);
            if (in_array($status['state'], ['failed', 'incompatible'], true)) {
                throw new InvalidArgumentException("Linking '{$id}' failed: {$status['message']}");
            }
            $this->announceStatus($id);

            return $status;
        });
    }

    /**
     * Stops running a plugin from its linked folder and returns its wire status; its data stays.
     *
     * A bundled folder of the same id takes over at once. Otherwise the
     * plugin waits, disabled with reason "unlinked", for the game's copy,
     * which the next sync uploads and enables.
     *
     * @return array{state: string, code: int, version: string, source: string, reason: string|null, message: string}
     * @throws InvalidArgumentException When the plugin is unknown or not linked.
     */
    public function unlink(string $id): array
    {
        return self::withSyncLock(function () use ($id): array {
            $row = $this->row($id);
            if ($row->getSource() !== self::SOURCE_DEV) {
                throw new InvalidArgumentException("Plugin '{$id}' is not linked; its source is {$row->getSource()}.");
            }

            $bundled = rtrim($this->pluginsDirectory, '/\\') . DIRECTORY_SEPARATOR . $id;
            if (is_file($bundled . DIRECTORY_SEPARATOR . ManifestReader::FILE_NAME)) {
                $status = $this->installCopy($id, $bundled, self::SOURCE_BUNDLED, null);
                if (in_array($status['state'], ['failed', 'incompatible'], true)) {
                    throw new InvalidArgumentException("The bundled copy of '{$id}' cannot take over: {$status['message']}");
                }
            } else {
                $now = self::now();
                Plugin::changeCopy($id, self::SOURCE_MOD, null, null, $now);
                Plugin::changeState($id, PluginState::Disabled->value, null, $now);
                Plugin::changeStateReason($id, 'unlinked', $now);
                $this->rebuildRegistry();
            }
            $this->announceStatus($id);

            return PluginStatus::of($this->row($id));
        });
    }

    /**
     * Reads the compiled registry for a request, first linking again the dev folders whose manifest or migrations changed.
     *
     * Without linked plugins this is PluginRegistry::load(). With them
     * it checks each linked manifest and migration folder; after a change it
     * links the folder again (new migrations, then install() or upgrade())
     * under the sync lock and rebuilds. A failure is logged and the registry
     * read first is used. A file in an older format is compiled again first.
     */
    public function loadRegistry(): PluginRegistry
    {
        if (PluginRegistry::isStale($this->registryFile)) {
            // A file an older chim compiled would run no plugin at all, so it is compiled again once, under the sync lock.
            try {
                self::withSyncLock(function (): void {
                    if (PluginRegistry::isStale($this->registryFile)) {
                        $this->rebuildRegistry();
                        Logger::log(Logger::WARN, 'Plugins', 'Rebuilt the plugin registry, which was in an older format.');
                    }
                });
            } catch (Throwable $exception) {
                Logger::log(Logger::ERROR, 'Plugins', 'Old plugin registry not rebuilt: ' . $exception::class . ': ' . $exception->getMessage());
            }
        }
        $registry = PluginRegistry::load($this->registryFile);
        if ($registry->changedDevLinks() === []) {
            return $registry;
        }

        try {
            self::withSyncLock(function (): void {
                // Another request may have refreshed the links while this one waited for the lock.
                foreach (PluginRegistry::load($this->registryFile)->changedDevLinks() as $id) {
                    $this->relink($id);
                }
            });
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'Plugins', 'Linked plugins not refreshed: ' . $exception::class . ': ' . $exception->getMessage());
            return $registry;
        }

        return PluginRegistry::load($this->registryFile);
    }

    /**
     * Links a changed dev folder again, then rebuilds even when the copy is refused, so the new stamp is kept.
     */
    private function relink(string $id): void
    {
        $row = Plugin::find($id);
        if ($row === null || !in_array($row->getSource(), self::LINKED_SOURCES, true) || $row->getStorePath() === null) {
            return;
        }
        $status = $this->installCopy($id, $row->getStorePath(), $row->getSource(), null);
        if (in_array($status['state'], ['failed', 'incompatible'], true)) {
            Logger::log(Logger::ERROR, 'Plugins', "Linked plugin '{$id}' not refreshed: {$status['message']}");
        } else {
            Logger::log(Logger::INFO, 'Plugins', "Linked plugin '{$id}' refreshed from {$row->getStorePath()}.");
        }
        $this->rebuildRegistry();
    }

    /**
     * Switches a mod plugin off because the game no longer has it (reason "absent"); its data stays.
     *
     * The user's own "off" and an automatic switch-off are kept as they are.
     * When chim bundles the same id, that folder takes over again.
     */
    public function markAbsent(string $id): void
    {
        self::withSyncLock(function () use ($id): void {
            $row = $this->row($id);
            if ($row->getSource() !== self::SOURCE_MOD) {
                return;
            }
            $bundled = rtrim($this->pluginsDirectory, '/\\') . DIRECTORY_SEPARATOR . $id;
            if (is_file($bundled . DIRECTORY_SEPARATOR . ManifestReader::FILE_NAME)) {
                $status = $this->installCopy($id, $bundled, self::SOURCE_BUNDLED, null);
                if (!in_array($status['state'], ['incompatible', 'failed'], true)) {
                    return;
                }
                $row = $this->row($id);
            }

            $sticky = $row->isUserDisabled() || $row->getState() === PluginState::AutoDisabled->value;
            if ($sticky || ($row->getState() === PluginState::Disabled->value && $row->getStateReason() === 'absent')) {
                return;
            }
            $now = self::now();
            Plugin::changeState($id, PluginState::Disabled->value, null, $now);
            Plugin::changeStateReason($id, 'absent', $now);
            $this->rebuildRegistry();
        });
    }

    /**
     * Enables a plugin sync found again, unless the user or chim switched it off; returns its wire status.
     *
     * Covers a mod that returns (reason "absent"), a copy that waited for an
     * plugin it requires or for a conflicting one to go, and the game going
     * back to the installed copy after a refused downgrade.
     *
     * @return array{state: string, code: int, version: string, source: string, reason: string|null, message: string}
     */
    public function resume(string $id): array
    {
        return self::withSyncLock(function () use ($id): array {
            $row = $this->row($id);
            $waiting = ($row->getState() === PluginState::Disabled->value && !$row->isUserDisabled())
                || ($row->getState() === PluginState::Incompatible->value
                    && in_array($row->getStateReason(), ['missing_plugin', 'conflict', 'cannot_downgrade'], true));
            if ($waiting) {
                $now = self::now();
                $manifest = $this->manifest($id);
                $problem = $manifest === null ? ['bad_manifest', 'The plugin manifest cannot be read.'] : $this->blockingProblem($manifest);
                if ($problem === null) {
                    Plugin::resetFailures($id, $now);
                    Plugin::changeState($id, PluginState::Enabled->value, null, $now);
                    Plugin::changeStateReason($id, null, $now);
                } else {
                    $state = $problem[0] === 'bad_manifest' ? PluginState::Invalid : PluginState::Incompatible;
                    Plugin::changeState($id, $state->value, $problem[1], $now);
                    Plugin::changeStateReason($id, $problem[0], $now);
                }
                $this->rebuildRegistry();
            } elseif ($row->getState() === PluginState::Enabled->value && $row->getFailureCount() === 0 && $row->getLastError() !== null) {
                // The game is back on the running copy, so the error of a refused other copy is old news.
                Plugin::resetFailures($id, self::now());
            }

            return PluginStatus::of($this->row($id));
        });
    }

    /**
     * Runs the upgrade step of a plugin whose folder holds a newer version, and leaves it disabled.
     *
     * @throws InvalidArgumentException When no upgrade is waiting.
     */
    public function upgrade(string $id): void
    {
        self::withSyncLock(function () use ($id): void {
            $row = $this->row($id);
            if ($row->getState() !== PluginState::NeedsUpgrade->value) {
                throw new InvalidArgumentException("Plugin '{$id}' has no upgrade waiting.");
            }

            $manifest = $this->readManifest($id);
            $incompatibility = $manifest->gameProblem(GameProfile::current()) ?? $manifest->incompatibility(PluginApi::VERSION, PHP_VERSION);
            if ($incompatibility !== null) {
                throw new InvalidArgumentException("Plugin '{$id}' cannot run here. {$incompatibility}");
            }
            PluginSchemas::setUp([$id]);
            self::whileMigrating($id, function () use ($id, $manifest, $row): void {
                $this->backUpBeforeMigrating($id, $row->getVersion(), $manifest->directory, false);
                // As in installCopy(): the migrations, upgrade() and the new version commit together or not at all.
                PluginData::transactional(function () use ($id, $manifest, $row): void {
                    $this->migrator->migrate($id, $manifest->directory);
                    $instance = PluginLoader::create($id, $manifest->entry, $manifest->autoload);
                    if ($instance instanceof InstallablePlugin) {
                        self::installStep(fn () => $instance->upgrade($this->contextFor($manifest, $row->getSettings()), $row->getVersion()));
                    }
                    $now = self::now();
                    Plugin::changeVersion($id, $manifest->name, $manifest->version, $now);
                    Plugin::changeState($id, PluginState::Disabled->value, null, $now);
                    $this->migrateSettings($manifest, $row->getSettings());
                });
            });
            $this->rebuildRegistry();
        });
    }

    /**
     * Saves new values for some of a plugin's settings and returns every setting.
     *
     * The same as saveSettings(), for callers that want the values rather than the changed names.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed> Every setting, as settingsOf() returns it.
     * @throws InvalidArgumentException When the plugin is unknown; SettingsInvalidException when a name or value is not acceptable.
     */
    public function changeSettings(string $id, array $values): array
    {
        $this->saveSettings($id, $values);

        return $this->settingsOf($id);
    }

    /**
     * Saves new values for some of a plugin's settings and returns the names of the settings whose value changed.
     *
     * Each name must be declared in plugin.json and each value must pass PluginSettings::problem(); null resets a
     * setting to its default (for a secret: clears it). Nothing is saved unless every value passes. Values left out
     * keep what was saved before. An enabled plugin sees the new values from the next request on; when values
     * changed, the plugin's plugin.settings.changed handlers run at once, and the game gets the values and the changed
     * names in a status push.
     *
     * @param array<array-key, mixed> $values
     * @return list<string> The changed settings, in manifest order.
     * @throws InvalidArgumentException When the plugin is unknown; SettingsInvalidException when a name or value is not acceptable.
     */
    public function saveSettings(string $id, array $values): array
    {
        $saved = self::withSyncLock(function () use ($id, $values): array {
            $row = $this->row($id);
            $manifest = $this->readManifest($id);
            $fields = PluginSettings::validate($manifest->settings, $values);
            if ($fields !== []) {
                throw new SettingsInvalidException($fields);
            }

            $before = PluginSettings::effective($manifest->settings, $row->getSettings());
            [$next, $changed] = PluginSettings::apply($manifest->settings, $row->getSettings(), $values);
            Plugin::changeSettings($id, $next, self::now());
            $enabled = $row->getState() === PluginState::Enabled->value;
            if ($changed !== [] && $enabled) {
                $this->rebuildRegistry();
                $this->announceStatus($id, true, $changed);
            }
            // Secret values never travel in the event; their names do.
            $shown = array_diff_key(array_flip($changed), array_flip($manifest->secretSettings()));

            return [
                'changed' => $changed,
                'notify' => $changed !== [] && $enabled,
                'old' => array_intersect_key($before, $shown),
                'new' => array_intersect_key(PluginSettings::effective($manifest->settings, $next), $shown),
            ];
        });
        if ($saved['notify']) {
            // The handlers run after the lock is released, against the registry just written, so setting() returns
            // the new values; a failing handler counts against the plugin but never undoes the save.
            try {
                (new PluginHost(PluginRegistry::load($this->registryFile), $this->pluginsDirectory, $this, queue: new DatabaseEventQueue()))
                    ->notifyFor($id, Hooks::PLUGIN_SETTINGS_CHANGED, new SettingsChangedEvent($saved['changed'], $saved['old'], $saved['new']));
            } catch (Throwable $exception) {
                Logger::log(Logger::ERROR, 'Plugins', "plugin.settings.changed not delivered to '{$id}': " . $exception::class . ': ' . $exception->getMessage());
            }
        }

        return $saved['changed'];
    }

    /**
     * Returns the value of every declared setting: the saved one, or the default (PluginSettings::effective()).
     *
     * Saved values of settings the manifest no longer declares are left out;
     * without a readable manifest only the saved values are returned.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the plugin is unknown.
     */
    public function settingsOf(string $id): array
    {
        $saved = $this->row($id)->getSettings();
        $manifest = $this->manifest($id);
        if ($manifest === null) {
            return $saved;
        }

        return PluginSettings::effective($manifest->settings, $saved);
    }

    /**
     * Returns one plugin's settings form: the plugin's header and its settings in sections (PluginSettings::form()).
     *
     * With $forGame the settings declared "ingame": false are left out. "image" is the picture's path below the
     * server root (api/v1/plugins/<id>/image), or null; "page" is the plugin's web page with its "path" below /ui/.
     *
     * @return array{plugin: array<string, mixed>, sections: list<array{title: string, settings: list<array<string, mixed>>}>}
     * @throws InvalidArgumentException When the plugin is unknown or its manifest cannot be read.
     */
    public function settingsForm(string $id, bool $forGame): array
    {
        $row = $this->row($id);
        try {
            $manifest = $this->readManifest($id);
        } catch (InvalidManifestException $exception) {
            throw new InvalidArgumentException("Plugin '{$id}' has an invalid manifest: " . implode(' ', $exception->problems));
        }

        return [
            'plugin' => $this->summaryOf($row, $manifest),
            'sections' => PluginSettings::form($manifest->settings, $row->getSettings(), $forGame),
        ];
    }

    /**
     * Describes every installed plugin briefly, ordered by id, for the in-game Plugins window.
     *
     * Each entry is summaryOf(): far smaller than describeAll(), with no README, tables or settings.
     *
     * @return list<array<string, mixed>>
     */
    public function summaries(): array
    {
        $shown = array_filter(Plugin::findAll(), static fn (Plugin $row): bool => $row->getVersion() !== '0.0.0'
            || $row->getStateReason() !== 'absent');

        return array_values(array_map(fn (Plugin $row): array => $this->summaryOf($row, $this->manifest($row->getId())), $shown));
    }

    /**
     * Describes one plugin briefly: who it is, its state, its picture and which of its pages and forms exist.
     *
     * "has_settings" tells whether the in-game form has any setting; "ingame_page" is the path of its in-game page
     * inside the plugin's mod folder, which the game loads itself. "problem" is why it does not run, or null.
     *
     * @return array<string, mixed>
     */
    private function summaryOf(Plugin $row, ?PluginManifest $manifest): array
    {
        $id = $row->getId();
        $state = $row->getState();
        $problemStates = [PluginState::Invalid->value, PluginState::Incompatible->value, PluginState::AutoDisabled->value,
            PluginState::Missing->value, PluginState::NeedsUpgrade->value];
        $inGame = array_filter($manifest?->settings ?? [], static fn (array $setting): bool => ($setting['ingame'] ?? true) !== false);

        return [
            'id' => $id,
            'name' => $row->getName(),
            'version' => $row->getVersion(),
            'state' => $state,
            'state_reason' => $row->getStateReason(),
            'enabled' => $state === PluginState::Enabled->value,
            'image' => $manifest?->image === null ? null : 'api/v1/plugins/' . rawurlencode($id) . '/image',
            'has_settings' => $inGame !== [],
            'has_web_page' => $manifest?->page !== null,
            'page' => $manifest?->page === null ? null : [
                'title' => $manifest->page['title'],
                'icon' => $manifest->page['icon'],
                'frame' => $manifest->page['frame'],
                'path' => "plugin/{$id}/web/{$manifest->page['url']}",
            ],
            'has_ingame_page' => $manifest?->ingamePage !== null,
            'ingame_page' => $manifest?->ingamePage,
            'problem' => in_array($state, $problemStates, true)
                ? mb_substr($row->getLastError() ?? '', 0, 300) ?: $state
                : null,
        ];
    }

    /**
     * Saves a plugin's settings cleaned by PluginSettings::migrate(): renamed keys moved, undeclared ones dropped.
     *
     * Writes only when something changed, and logs each rename once (the old key is gone afterwards). Returns the
     * saved values as they are now.
     *
     * @param array<string, mixed> $saved
     * @return array<string, mixed>
     */
    private function migrateSettings(PluginManifest $manifest, array $saved): array
    {
        [$migrated, $moves] = PluginSettings::migrate($manifest->settings, $saved);
        if ($migrated === $saved) {
            return $saved;
        }
        Plugin::changeSettings($manifest->id, $migrated, self::now());
        foreach ($moves as [$old, $new]) {
            Logger::log(Logger::INFO, 'Plugins', "{$manifest->id}: setting {$old} renamed to {$new}.");
        }
        $dropped = array_diff(array_keys($saved), array_keys($migrated), array_column($moves, 0));
        if ($dropped !== []) {
            Logger::log(Logger::INFO, 'Plugins', "{$manifest->id}: saved values of settings it no longer declares removed: "
                . implode(', ', $dropped) . '.');
        }

        return $migrated;
    }

    /**
     * Returns settingsOf() without the "secret" settings, for every answer that leaves the server.
     *
     * Only the plugin's own PHP reads a secret, through its context. The browser, the game and the command line
     * see whether one is set with secretsSetOf() instead.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the plugin is unknown.
     */
    public function publicSettingsOf(string $id): array
    {
        return array_diff_key($this->settingsOf($id), array_flip($this->manifest($id)?->secretSettings() ?? []));
    }

    /**
     * Tells, for each "secret" setting, whether a value other than "" is saved, without the value.
     *
     * @return array<string, bool>
     * @throws InvalidArgumentException When the plugin is unknown.
     */
    public function secretsSetOf(string $id): array
    {
        $values = $this->settingsOf($id);
        $set = [];
        foreach ($this->manifest($id)?->secretSettings() ?? [] as $name) {
            $set[$name] = is_string($values[$name] ?? null) && $values[$name] !== '';
        }

        return $set;
    }

    /**
     * Removes a plugin that is not enabled; with $deleteData also everything it stored.
     *
     * The plugin's uninstall() step runs first, when its folder can still
     * be read. Deleting data undoes its migrations (with their .down.sql
     * files when the folder is there), drops its schema (plugin_<snake id>)
     * with everything in it, and removes its stores,
     * queued events, per-NPC settings and NPC data, saved NPC states included,
     * retires the narrators it shipped (PluginNarrators::forget()) and deletes
     * its saved NPC scripts and their triggers (PluginScripts::forget()), and
     * its event hides and notes. Without $deleteData all of that stays, and
     * scanning the folder again installs the plugin anew on top of it. Either
     * way, the NPC profile texts and Global settings it changed through core()
     * are put back where nobody changed them since. The folder itself is never
     * deleted: remove it, or the next scan finds it again.
     *
     * The schema backups made before its migrations (<backups>/plugins/<id>) stay, even with $deleteData, unless
     * $deleteBackups is set too.
     *
     * @throws InvalidArgumentException When the plugin is unknown or enabled, or $deleteBackups comes without $deleteData.
     */
    public function uninstall(string $id, bool $deleteData, bool $deleteBackups = false): void
    {
        if ($deleteBackups && !$deleteData) {
            throw new InvalidArgumentException('Backups are deleted only together with the data.');
        }
        self::withSyncLock(function () use ($id, $deleteData, $deleteBackups): void {
            $row = $this->row($id);
            if ($row->getState() === PluginState::Enabled->value) {
                throw new InvalidArgumentException("Plugin '{$id}' is enabled; disable it first.");
            }

            $manifest = $this->manifest($id);
            if ($manifest !== null) {
                $instance = PluginLoader::create($id, $manifest->entry, $manifest->autoload);
                if ($instance instanceof InstallablePlugin) {
                    PluginSchemas::withTimeout(
                        PluginSchemas::BACKGROUND_TIMEOUT_MS,
                        fn () => $instance->uninstall($this->contextFor($manifest, $row->getSettings()), $deleteData)
                    );
                }
            }
            // Value changes made through core() go back, each where nobody changed it since. Each runs in its own
            // transaction, before the data steps, so one that is kept never rolls the uninstall back.
            ProfileWriter::undoAll($id);
            ConfigAccess::undoAll($id);
            ConfigAccess::undoOverrides($id);
            NpcEditor::undoAll($id);
            NpcProfiles::undoAll($id);
            PromptEditor::undoAll($id);
            ActionEditor::undoAll($id);
            if ($deleteData) {
                // The database steps commit together, so a failed undo file leaves the plugin and its data as they were.
                PluginData::transactional(function () use ($id): void {
                    $this->migrator->rollback($id, is_dir($this->folder($id)) ? $this->folder($id) : null);
                    $this->migrator->dropSchema($id);
                    PluginData::purge($id);
                    PluginNarrators::forget($id);
                });
                // Also tells the game to drop condition watches, so it runs after that commit.
                PluginScripts::forget($id);
                if ($deleteBackups && $this->backupDirectory !== null) {
                    PluginSchemas::deleteBackups($this->backupDirectory, $id);
                }
            }
            Plugin::remove($id);
            $this->rebuildRegistry();
            $this->problems()->forget([$id]);
            if ($row->getSource() === self::SOURCE_MOD) {
                // The code of a mod copy goes too; if the game still has the folder, the next sync installs it fresh.
                self::removeTree($this->storeDirectory() . DIRECTORY_SEPARATOR . $id);
            }
        });
    }

    /**
     * Returns the manifest in a plugin's folder, or null when the folder is missing or its manifest is invalid.
     */
    public function manifest(string $id): ?PluginManifest
    {
        if (!is_dir($this->folder($id))) {
            return null;
        }
        try {
            return $this->readManifest($id);
        } catch (InvalidManifestException) {
            return null;
        }
    }

    /**
     * Describes every installed plugin for the UI and the API, ordered by id.
     *
     * A mod folder that was refused before it ever installed, and is gone from the game, is left out: its row
     * only holds version 0.0.0 and an old error.
     *
     * @return list<array<string, mixed>>
     */
    public function describeAll(): array
    {
        $events = PluginEvent::countByPlugin();
        $shown = array_filter(Plugin::findAll(), static fn (Plugin $row): bool => $row->getVersion() !== '0.0.0'
            || $row->getStateReason() !== 'absent');
        $failedBackups = $this->backupDirectory === null ? [] : PluginSchemas::failedBackups($this->backupDirectory);

        return array_values(array_map(fn (Plugin $row): array => $this->describeRow($row, $events, $failedBackups), $shown));
    }

    /**
     * Describes one installed plugin: its row, what its manifest declares, its settings and its queued events.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the plugin is unknown.
     */
    public function describe(string $id): array
    {
        return $this->describeRow($this->row($id), PluginEvent::countByPlugin(),
            $this->backupDirectory === null ? [] : PluginSchemas::failedBackups($this->backupDirectory));
    }

    /**
     * Returns every plugin row, ordered by id.
     *
     * @return list<Plugin>
     */
    public function all(): array
    {
        return Plugin::findAll();
    }

    /**
     * Counts a failure reported by the host and switches the plugin off when it fails too often.
     */
    public function record(string $id, string $error): bool
    {
        // A hook can fire before the entry point connected to the database.
        Database::boot();
        if (Plugin::find($id) === null) {
            return false;
        }

        if (PluginData::advisoryLockHeldElsewhere(self::MIGRATING_LOCK_PREFIX . $id)) {
            // Its migrations lock its tables for a moment; an update does not count toward switching it off.
            Logger::log(Logger::INFO, 'Plugins', "Plugin '{$id}' is being updated, so this failure is not counted.");
            return false;
        }

        $now = self::now();
        $row = Plugin::recordFailure($id, mb_substr($error, 0, 2000), $now, self::FAILURE_WINDOW_SECONDS);
        if ($row->getState() !== PluginState::Enabled->value || $row->getFailureCount() < self::MAX_FAILURES) {
            return false;
        }

        // Only the switch-off takes the lock, and never waits for it: a dialogue request must not stall behind an
        // install or a migration. When it is busy the caller stops the plugin in its own process; the next failure
        // elsewhere or the next sync (rebuildRegistry()) saves the switch-off.
        if (self::$syncLockDepth === 0 && !PluginData::tryAdvisoryLock(self::SYNC_LOCK_KEY)) {
            Logger::log(Logger::WARN, 'Plugins', "Plugin '{$id}' reached {$row->getFailureCount()} failures, but a plugin sync or install holds the lock; it is stopped in this process only, and the switch-off is saved on its next failure or the next sync.");
            return true;
        }

        // The row is read again: a sync may have changed the state, and an install or a Resume may have reset the
        // count meanwhile.
        $outermost = self::$syncLockDepth === 0;
        self::$syncLockDepth++;
        try {
            $row = $this->row($id);
            if ($row->getState() !== PluginState::Enabled->value) {
                return $row->getState() === PluginState::AutoDisabled->value;
            }
            if (!self::failsTooOften($row, $now)) {
                return false;
            }
            self::switchOff($row, $error, $now);
            $this->rebuildRegistry();
            $this->announceStatus($id);

            return true;
        } finally {
            self::$syncLockDepth--;
            if ($outermost) {
                PluginData::releaseAdvisoryLock(self::SYNC_LOCK_KEY);
            }
        }
    }

    /**
     * Tells whether an enabled plugin reached MAX_FAILURES within FAILURE_WINDOW_SECONDS of its first counted failure.
     */
    private static function failsTooOften(Plugin $row, DateTimeImmutable $now): bool
    {
        $since = $row->getFailuresSince();

        return $row->getFailureCount() >= self::MAX_FAILURES && $since !== null
            && $now->getTimestamp() - $since->getTimestamp() <= self::FAILURE_WINDOW_SECONDS;
    }

    /**
     * Marks a plugin switched off after too many failures; the caller holds the sync lock and rebuilds the registry.
     */
    private static function switchOff(Plugin $row, string $error, DateTimeImmutable $now): void
    {
        Plugin::changeState(
            $row->getId(),
            PluginState::AutoDisabled->value,
            "Switched off after {$row->getFailureCount()} failures in " . (self::FAILURE_WINDOW_SECONDS / 60)
                . ' minutes. Last: ' . mb_substr($error, 0, 1500),
            $now
        );
        Logger::log(Logger::WARN, 'Plugins', "Plugin '{$row->getId()}' switched off after {$row->getFailureCount()} failures.");
    }

    /**
     * Compiles cache/plugins.php from the enabled plugins, required ones first.
     *
     * An enabled plugin whose manifest no longer reads is marked invalid and left out.
     */
    public function rebuildRegistry(): void
    {
        self::withSyncLock(function (): void {
            $manifests = [];
            $settings = [];
            $known = [];
            $devFolders = [];
            $switchedOff = [];
            $now = self::now();
            foreach (Plugin::findAll() as $row) {
                if (in_array($row->getSource(), self::LINKED_SOURCES, true) && $row->getStorePath() !== null) {
                    $devFolders[$row->getId()] = $row->getStorePath();
                }
                if ($row->getState() === PluginState::Enabled->value && self::failsTooOften($row, $now)) {
                    // A switch-off record() could not save while another process held the lock.
                    self::switchOff($row, $row->getLastError() ?? '', $now);
                    $row = $this->row($row->getId());
                    $switchedOff[] = $row->getId();
                }
                if ($row->getState() === PluginState::Enabled->value) {
                    try {
                        $manifests[$row->getId()] = $this->reader->read($this->folderOf($row), $row->getId());
                        $settings[$row->getId()] = $this->migrateSettings($manifests[$row->getId()], $row->getSettings());
                    } catch (InvalidManifestException $exception) {
                        Plugin::changeState($row->getId(), PluginState::Invalid->value, implode(' ', $exception->problems), self::now());
                        $row = $this->row($row->getId());
                    }
                }
                $status = PluginStatus::of($row);
                $known[$row->getId()] = ['version' => $status['version'], 'state' => $status['state'], 'source' => $status['source']];
            }

            $registry = PluginRegistry::build(self::loadOrder($manifests), $settings, $this->pluginsDirectory, $known, $devFolders);
            $registry->writeTo($this->registryFile);
            PluginHost::registryRebuilt($registry);
            $this->syncLore($manifests);
            // Saved NPC scripts and triggers of "content.scripts" and "content.triggers" join, hide or come back.
            PluginScripts::sync($registry->npcScripts());
            foreach ($switchedOff as $id) {
                $this->announceStatus($id);
            }
        });
    }

    /**
     * Makes the Oghma rows plugins own match the "content.lore" of the enabled ones.
     *
     * A disabled, removed or uninstalled plugin's articles go away; an enabled one's come back. A failure is only
     * logged: lore never blocks an install, an enable or a disable.
     *
     * @param array<string, PluginManifest> $manifests The enabled plugins.
     */
    private function syncLore(array $manifests): void
    {
        $lore = [];
        foreach ($manifests as $id => $manifest) {
            if (!isset($manifest->content['lore'])) {
                continue;
            }
            $data = json_decode((string) @file_get_contents($manifest->directory . DIRECTORY_SEPARATOR . $manifest->content['lore']), true, 16);
            $lore[$id] = is_array($data['articles'] ?? null) ? array_values($data['articles']) : [];
        }
        try {
            $result = OghmaCustom::syncPluginLore($lore, self::now());
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'Plugins', 'Plugin lore not synchronised: ' . $exception::class . ': ' . $exception->getMessage());
            return;
        }
        if ($result['added'] + $result['updated'] + $result['removed'] > 0 || $result['skipped'] !== []) {
            Logger::log(Logger::INFO, 'Plugins', "Plugin lore: {$result['added']} added, {$result['updated']} updated, "
                . "{$result['removed']} removed" . ($result['skipped'] === [] ? '.' : '; skipped ' . implode('; ', array_slice($result['skipped'], 0, 20)) . '.'));
        }
    }

    /**
     * Builds the description of one row, with its manifest when the folder still reads.
     *
     * Besides the row and the manifest lists it names the tables "Delete
     * data" drops, the one page and the README.
     *
     * @param array<string, array{waiting: int, failed: int}> $events
     * @param array<string, array<string, string>> $failedBackups PluginSchemas::failedBackups()
     * @return array<string, mixed>
     */
    private function describeRow(Plugin $row, array $events, array $failedBackups): array
    {
        $id = $row->getId();
        $manifest = $this->manifest($id);
        $readmeFile = $manifest === null ? null : $manifest->directory . DIRECTORY_SEPARATOR . 'README.md';
        $readme = $readmeFile !== null && is_file($readmeFile) ? file_get_contents($readmeFile, false, null, 0, self::MAX_README_BYTES) : false;
        $settings = [];
        foreach ($manifest?->settings ?? [] as $name => $declaration) {
            $settings[$name] = $declaration;
        }
        $values = $this->publicSettingsOf($id);
        $secrets = $this->secretsSetOf($id);
        foreach ($settings as $name => $declaration) {
            if (array_key_exists($name, $secrets)) {
                // A secret is write-only here; the form shows only whether one is saved.
                $settings[$name]['value'] = null;
                $settings[$name]['is_set'] = $secrets[$name];
                continue;
            }
            $settings[$name]['value'] = $values[$name] ?? $declaration['default'];
        }

        return [
            'id' => $id,
            'name' => $row->getName(),
            'version' => $row->getVersion(),
            'state' => $row->getState(),
            'source' => $row->getSource(),
            'folder_hash' => $row->getFolderHash(),
            'user_disabled' => $row->isUserDisabled(),
            'state_reason' => $row->getStateReason(),
            'last_seen_at' => $row->getLastSeenAt()?->format(DATE_ATOM),
            'last_error' => $row->getLastError(),
            'last_error_at' => $row->getLastErrorAt()?->format(DATE_ATOM),
            'installed_at' => $row->getInstalledAt()->format(DATE_ATOM),
            'updated_at' => $row->getUpdatedAt()->format(DATE_ATOM),
            'folder_version' => $manifest?->version,
            'description' => $manifest?->description,
            'homepage' => $manifest?->homepage,
            'image' => $manifest?->image,
            'hooks' => $manifest?->hooks ?? [],
            'provides' => $manifest?->provides ?? [],
            'requires' => $manifest?->requires ?? [],
            'suggests' => $manifest?->suggests ?? [],
            'settings' => (object) $settings,
            'events' => $events[$id] ?? ['waiting' => 0, 'failed' => 0],
            'event_types' => array_keys($manifest?->eventTypes ?? []),
            // The content kinds it ships ("lore", "bios", "world_rules", "actions"); Server Plugins lists them.
            'content' => array_keys($manifest?->content ?? []),
            // The one page, which Open shows; its path is its URL in the web folder.
            'page' => $manifest?->page === null ? null : $manifest->page + ['path' => "plugin/{$id}/web/{$manifest->page['url']}"],
            'tables' => PluginData::schemaTables(PluginSchemas::schemaOf($id)),
            'schema' => PluginSchemas::schemaOf($id),
            // {version, at, message} when the schema backup before its last migrations failed; the update went on.
            'backup_failed' => $failedBackups[$id] ?? null,
            // A cut README can end inside a character; mb_scrub keeps the answer valid JSON.
            'readme' => is_string($readme) && $readme !== '' ? mb_scrub($readme, 'UTF-8') : null,
        ];
    }

    /**
     * Decides the new state of one plugin whose manifest is valid, installing it when it is new.
     */
    private function scanOne(PluginManifest $manifest, ?Plugin $row, DateTimeImmutable $now): string
    {
        $incompatibility = $manifest->gameProblem(GameProfile::current()) ?? $manifest->incompatibility(PluginApi::VERSION, PHP_VERSION);

        $id = $manifest->id;
        if ($row === null) {
            if ($incompatibility !== null) {
                Plugin::create($id, $manifest->name, $manifest->version, PluginState::Incompatible->value, $incompatibility, $now);
                Plugin::changeCopy($id, self::SOURCE_BUNDLED, null, null, $now);
                return 'incompatible: ' . $incompatibility;
            }
            // Data an uninstall kept may still be there; it is saved before the migrations run.
            PluginSchemas::setUp([$id]);
            $this->backUpBeforeMigrating($id, null, $manifest->directory, false);
            try {
                // As in installCopy(): a failed migration or install() step leaves nothing behind.
                PluginData::transactional(function () use ($id, $manifest): void {
                    $this->migrator->migrate($id, $manifest->directory);
                    $instance = PluginLoader::create($manifest->id, $manifest->entry, $manifest->autoload);
                    if ($instance instanceof InstallablePlugin) {
                        self::installStep(fn () => $instance->install($this->contextFor($manifest, [])));
                    }
                });
            } catch (Throwable $exception) {
                $reason = 'Install failed: ' . $exception->getMessage();
                Plugin::create($id, $manifest->name, $manifest->version, PluginState::Invalid->value, $reason, $now);
                Plugin::changeCopy($id, self::SOURCE_BUNDLED, null, null, $now);
                return 'invalid: ' . $reason;
            }
            Plugin::create($id, $manifest->name, $manifest->version, PluginState::Disabled->value, null, $now);
            Plugin::changeCopy($id, self::SOURCE_BUNDLED, null, null, $now);
            return 'installed (disabled)';
        }

        $comparison = version_compare($manifest->version, $row->getVersion());
        $state = PluginState::from($row->getState());
        if ($comparison < 0) {
            $reason = "The folder holds {$manifest->version}, older than the installed {$row->getVersion()}.";
            Plugin::changeState($id, PluginState::Invalid->value, $reason, $now);
            return 'invalid: ' . $reason;
        }
        if ($incompatibility !== null) {
            Plugin::changeState($id, PluginState::Incompatible->value, $incompatibility, $now);
            return 'incompatible: ' . $incompatibility;
        }
        if ($comparison > 0) {
            Plugin::changeState($id, PluginState::NeedsUpgrade->value, null, $now);
            return "upgrade waiting: {$row->getVersion()} -> {$manifest->version}";
        }
        if (in_array($state, [PluginState::Invalid, PluginState::Incompatible, PluginState::Missing], true)) {
            // The problem is gone; the user decides again whether it runs.
            Plugin::changeVersion($id, $manifest->name, $manifest->version, $now);
            Plugin::changeState($id, PluginState::Disabled->value, null, $now);
            return 'disabled';
        }

        return $state->value;
    }

    /**
     * Backs up a plugin's schema when migrations or undo files are about to change it.
     *
     * Runs before the install transaction opens, so pg_dump sees the data as it was. A manager built without a
     * backup folder (tests) saves nothing.
     */
    private function backUpBeforeMigrating(string $id, ?string $installedVersion, string $directory, bool $undoing): void
    {
        if ($this->backupDirectory === null) {
            return;
        }
        $pending = array_diff(array_keys(PluginMigrator::files($directory)), PluginData::appliedMigrations($id));
        if ($pending !== [] || $undoing) {
            PluginSchemas::backup($this->backupDirectory, $id, $installedVersion ?? 'kept');
        }
    }

    /**
     * Returns the plugin folders that contain something, by folder name.
     *
     * @return array<string, string>
     */
    private function folders(): array
    {
        $folders = [];
        foreach (glob(rtrim($this->pluginsDirectory, '/\\') . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $folders[basename($directory)] = $directory;
        }
        ksort($folders);

        return $folders;
    }

    /**
     * Returns the folder of a plugin's active copy: its store folder, or its folder in plugins/.
     */
    private function folder(string $id): string
    {
        $row = Plugin::find($id);

        return $row === null ? rtrim($this->pluginsDirectory, '/\\') . DIRECTORY_SEPARATOR . $id : $this->folderOf($row);
    }

    /**
     * Returns the folder of a row's active copy.
     */
    private function folderOf(Plugin $row): string
    {
        return $row->getStorePath() ?? rtrim($this->pluginsDirectory, '/\\') . DIRECTORY_SEPARATOR . $row->getId();
    }

    /**
     * Reads the manifest of a plugin's active copy.
     *
     * @throws InvalidManifestException When it breaks a rule.
     */
    private function readManifest(string $id): PluginManifest
    {
        return $this->reader->read($this->folder($id), $id);
    }

    /**
     * Tells what keeps a manifest from running now, as [reason code, message], or null when nothing does.
     *
     * Checks the game it is made for ("games"), the API and PHP ranges, the plugins it requires (enabled and
     * in range) and conflicts in both directions.
     *
     * @return array{0: string, 1: string}|null
     */
    private function blockingProblem(PluginManifest $manifest): ?array
    {
        $id = $manifest->id;
        $wrongGame = $manifest->gameProblem(GameProfile::current());
        if ($wrongGame !== null) {
            return ['wrong_game', "Plugin '{$id}' cannot run here. {$wrongGame}"];
        }
        $incompatibility = $manifest->incompatibility(PluginApi::VERSION, PHP_VERSION);
        if ($incompatibility !== null) {
            // A range on an older major API, such as "^1.9", means the plugin is out of date, not chim.
            $major = preg_match('/\d+/', $manifest->api, $match) === 1 ? (int) $match[0] : null;
            if ($major !== null && $major < (int) PluginApi::VERSION) {
                return ['built_for_older_plugin_api', "Plugin '{$id}' was built for plugin API {$major}. "
                    . 'Update the plugin to a version made for plugin API ' . (int) PluginApi::VERSION . '.'];
            }

            return ['needs_newer_server_api', "Plugin '{$id}' cannot run here. {$incompatibility}"];
        }

        $enabled = $this->enabledVersions();
        unset($enabled[$id]);
        foreach ($manifest->requires as $required => $range) {
            if (!isset($enabled[$required]) || !VersionConstraint::parse($range)->allows($enabled[$required])) {
                return ['missing_plugin', "Plugin '{$id}' needs '{$required}' {$range} enabled first."];
            }
        }
        foreach ($enabled as $otherId => $otherVersion) {
            $other = $this->readManifest($otherId);
            $theyRefuseUs = isset($other->conflicts[$id]) && VersionConstraint::parse($other->conflicts[$id])->allows($manifest->version);
            $weRefuseThem = isset($manifest->conflicts[$otherId])
                && VersionConstraint::parse($manifest->conflicts[$otherId])->allows($otherVersion);
            if ($theyRefuseUs || $weRefuseThem) {
                return ['conflict', "Plugin '{$id}' conflicts with the enabled plugin '{$otherId}'."];
            }
        }

        return null;
    }

    /**
     * Records an offered copy that cannot run and returns its wire status.
     *
     * A new plugin gets a row in $state that points at the copy. An
     * existing one keeps its active copy and state; only the error is kept.
     *
     * @return array{state: string, code: int, version: string, source: string, reason: string|null, message: string}
     */
    private function refuseCopy(
        ?Plugin $row,
        string $id,
        string $source,
        ?string $folderHash,
        ?string $storePath,
        PluginState $state,
        string $reason,
        string $message,
        ?PluginManifest $manifest,
    ): array {
        $now = self::now();
        $version = $manifest?->version ?? '0.0.0';
        if ($row === null) {
            Plugin::create($id, $manifest?->name ?? $id, $version, $state->value, $message, $now);
            Plugin::changeCopy($id, $source, $folderHash, $storePath, $now);
            Plugin::changeStateReason($id, $reason, $now);
            $this->rebuildRegistry();
        } else {
            Plugin::changeState($id, $row->getState(), $message, $now);
        }

        return PluginStatus::make($state === PluginState::Incompatible ? 'incompatible' : 'failed', $version, $source, $reason, $message);
    }

    /**
     * Deletes the store copies of a plugin other than the active one and the one it replaced.
     *
     * The replaced copy stays until the next switch, so a request or worker
     * that started on it can finish.
     */
    private function pruneCopies(string $id, ?string $activePath, string $previousPath): void
    {
        $normalize = static fn (string $path): string => rtrim(str_replace('\\', '/', $path), '/');
        $keep = array_map($normalize, array_filter([$activePath, $previousPath], static fn (?string $path): bool => $path !== null));
        foreach (glob($this->storeDirectory() . '/' . $id . '/*', GLOB_ONLYDIR) ?: [] as $copy) {
            if (!in_array($normalize($copy), $keep, true)) {
                self::removeTree($copy);
            }
        }
    }

    /**
     * Deletes a folder and everything in it; a missing folder is fine.
     */
    public static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . DIRECTORY_SEPARATOR . $entry);
            }
        }
        @rmdir($path);
    }

    /**
     * Returns the row of a plugin.
     *
     * @throws InvalidArgumentException When it was never found by a scan.
     */
    private function row(string $id): Plugin
    {
        return Plugin::find($id) ?? throw new InvalidArgumentException(
            "Unknown plugin '{$id}'. Run 'php bin/plugins.php scan' after adding its folder."
        );
    }

    /**
     * Returns the installed version of every enabled plugin, by id.
     *
     * @return array<string, string>
     */
    private function enabledVersions(): array
    {
        $versions = [];
        foreach (Plugin::findAll() as $row) {
            if ($row->getState() === PluginState::Enabled->value) {
                $versions[$row->getId()] = $row->getVersion();
            }
        }

        return $versions;
    }

    /**
     * Builds the context an install or upgrade step receives.
     *
     * @param array<string, mixed> $saved
     */
    private function contextFor(PluginManifest $manifest, array $saved): HostContext
    {
        // A saved value that no longer fits falls back to the default, so it never blocks an install or upgrade.
        return new HostContext(
            $manifest->id,
            $manifest->version,
            PluginSettings::effective($manifest->settings, $saved),
            settingTypes: array_map(static fn (array $declaration): string => (string) ($declaration['type'] ?? ''), $manifest->settings),
            actions: $manifest->actions
        );
    }

    /**
     * Sorts manifests so every plugin comes after the ones it requires or suggests, otherwise by id.
     *
     * A suggested plugin that is not enabled is not in $manifests and is skipped. A cycle through "suggests" is
     * broken where it is found, as one through "requires" is.
     *
     * @param array<string, PluginManifest> $manifests
     * @return list<PluginManifest>
     */
    private static function loadOrder(array $manifests): array
    {
        ksort($manifests);
        $ordered = [];
        $visiting = [];
        $visit = static function (string $id) use (&$visit, &$ordered, &$visiting, $manifests): void {
            if (isset($ordered[$id]) || isset($visiting[$id]) || !isset($manifests[$id])) {
                return;
            }
            $visiting[$id] = true;
            foreach ([...array_keys($manifests[$id]->requires), ...array_keys($manifests[$id]->suggests)] as $before) {
                $visit((string) $before);
            }
            $ordered[$id] = $manifests[$id];
        };
        foreach (array_keys($manifests) as $id) {
            $visit($id);
        }

        return array_values($ordered);
    }

    /**
     * Returns the current time in UTC.
     */
    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
