<?php

/**
 * Checks whether the server is ready to use: PHP and its extensions, the
 * Composer packages and configuration, pending database migrations, the
 * server plugins in plugins/, NPC memories (their LLM connectors,
 * MiniMe and the worker supervisor), and the notification server.
 *
 * The root page uses it to decide between sending the browser to the UI and
 * showing what still needs attention. It is loaded without Composer, so it
 * can still report a missing vendor/ folder.
 */
declare(strict_types=1);

namespace Chim\Managers\ServerStatus;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\ReleaseDatabase;
use Chim\Lib\DiagnosticEvents;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Core\Entities\System\Memory;
use Chim\Core\Entities\System\Server;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\PluginManager;
use Chim\Managers\PluginManager\PluginSchemas;
use Chim\Managers\PluginManager\PluginState;
use Chim\Managers\MemoryManager\MiniMe\MiniMeClient;
use Chim\Workers\Supervisor\WorkerSupervisor;
use RuntimeException;
use Throwable;

// The status page also runs when Composer was not installed.
require_once __DIR__ . '/../../lib/DiagnosticEvents.php';

final class ServerStatus
{
    public const OK = 'ok';
    public const PENDING = 'pending';
    // Advice only: the page shows it, but it does not keep the server from being ready.
    public const NOTICE = 'notice';
    public const ERROR = 'error';

    private const MINIMUM_PHP_VERSION = '8.4.0';

    // PHP extensions the application calls directly or through Doctrine.
    private const REQUIRED_PHP_EXTENSIONS = ['pdo', 'pdo_pgsql', 'curl', 'mbstring', 'json', 'ctype'];

    private const ROOT = __DIR__ . '/../..';
    private const AUTOLOAD_FILE = self::ROOT . '/vendor/autoload.php';
    private const LOCK_FILE = self::ROOT . '/composer.lock';
    private const INSTALLED_FILE = self::ROOT . '/vendor/composer/installed.json';
    private const CONFIG_FILE = self::ROOT . '/config/config.inc.php';

    private const NOTIFY_TIMEOUT_SECONDS = 2;
    // Long enough for MiniMe to load its embedding model, which it does on the first /embed call.
    private const MINIME_TIMEOUT_MS = 5000;

    /** @var list<array{group: string, name: string, status: string, detail: string, fix: string, action: array{label: string, url: string}|null}> */
    private array $checks = [];

    // The last migration the database applied, once the migration check ran.
    private ?string $schemaVersion = null;

    /** @var array<string, array{version: string, state: string}> Every installed plugin, once that check ran. */
    private array $pluginStates = [];

    /**
     * Runs every check and returns one line per check, in the order the page shows them.
     *
     * Later checks that cannot run because an earlier one failed are reported
     * as errors that point back to it, instead of being left out.
     *
     * @return list<array{group: string, name: string, status: string, detail: string, fix: string, action: array{label: string, url: string}|null}>
     */
    public function run(): array
    {
        $this->checks = [];
        $this->schemaVersion = null;
        $this->pluginStates = [];
        $this->checkPhp();
        $canUseComposer = $this->checkComposer();
        $config = $this->checkConfiguration();
        if ($config !== null) {
            $this->checkPlayerName($config);
        }
        $canUseDatabase = $canUseComposer && $config !== null && $this->checkDatabaseConnection();

        if ($canUseDatabase) {
            // The plugin tables come from the migrations, so they are read only once those are done.
            if ($this->checkMigrations()) {
                $this->checkPlugins();
                $this->checkMemories();
            } else {
                $this->add('Plugins', 'Server plugins', self::ERROR, 'Not checked: run the database migrations first.', '');
            }
        } else {
            $skipped = $canUseComposer && $config !== null
                ? 'Not checked: the database is not reachable.'
                : 'Not checked: fix the setup items above first.';
            $this->add('Database', 'Migrations', self::ERROR, $skipped, '');
            $this->add('Plugins', 'Server plugins', self::ERROR, $skipped, '');
        }

        $this->checkNotifyServer($config);
        if ($canUseDatabase && $this->schemaVersion !== null) {
            $this->recordOnServer();
        }

        return $this->checks;
    }

    /**
     * Tells whether every check in a list passed; a notice counts as passed.
     *
     * @param list<array{status: string}> $checks
     */
    public static function allPassed(array $checks): bool
    {
        foreach ($checks as $check) {
            if ($check['status'] !== self::OK && $check['status'] !== self::NOTICE) {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks the PHP version and that every required PHP extension is loaded.
     */
    private function checkPhp(): void
    {
        $versionIsSupported = version_compare(PHP_VERSION, self::MINIMUM_PHP_VERSION, '>=');
        $this->add(
            'PHP',
            'PHP version',
            $versionIsSupported ? self::OK : self::ERROR,
            'Running PHP ' . PHP_VERSION . ' (' . PHP_SAPI . '); ' . self::MINIMUM_PHP_VERSION . ' or newer is required.',
            $versionIsSupported ? '' : 'Install PHP ' . self::MINIMUM_PHP_VERSION . ' or newer for the web server.'
        );

        foreach (self::REQUIRED_PHP_EXTENSIONS as $extension) {
            $loaded = extension_loaded($extension);
            $version = $loaded ? phpversion($extension) : false;
            $this->add(
                'PHP',
                "Extension {$extension}",
                $loaded ? self::OK : self::ERROR,
                $loaded ? 'Loaded' . (is_string($version) ? " ({$version})" : '') . '.' : 'Not loaded.',
                // The web server's PHP may read a different php.ini than the command line.
                $loaded ? '' : "Enable the {$extension} extension for the web server's PHP and restart it."
            );
        }
    }

    /**
     * Checks that the Composer packages match composer.lock and loads their autoloader.
     *
     * A vendor/ folder left from before a pull that added or changed packages
     * makes the UI or the API fail with "class not found", so it counts as pending.
     */
    private function checkComposer(): bool
    {
        if (!is_file(self::AUTOLOAD_FILE)) {
            $this->add('Setup', 'Composer packages', self::ERROR, 'vendor/autoload.php is missing.', 'Run: composer install');

            return false;
        }

        $outdated = self::outdatedPackages();
        if ($outdated === null) {
            $this->add(
                'Setup',
                'Composer packages',
                self::ERROR,
                'composer.lock or vendor/composer/installed.json cannot be read.',
                'Run: composer install'
            );

            return false;
        }
        if ($outdated !== []) {
            $this->add(
                'Setup',
                'Composer packages',
                self::PENDING,
                'vendor/ does not match composer.lock: ' . self::listSome($outdated) . '.',
                'Run: composer install'
            );

            return false;
        }

        require_once self::AUTOLOAD_FILE;
        $this->add('Setup', 'Composer packages', self::OK, 'Installed and matching composer.lock.', '');

        return true;
    }

    /**
     * Lists the packages in composer.lock that vendor/ lacks or has in another version, or null when a file cannot be read.
     *
     * Only the packages the application needs are compared; development tools such as PHPUnit are left out.
     *
     * @return list<string>|null
     */
    private static function outdatedPackages(): ?array
    {
        $lock = json_decode((string) @file_get_contents(self::LOCK_FILE), true);
        $installed = json_decode((string) @file_get_contents(self::INSTALLED_FILE), true);
        if (!is_array($lock) || !is_array($installed)) {
            return null;
        }

        $installedVersions = [];
        // Composer 2 wraps the list in "packages"; Composer 1 wrote the bare list.
        foreach ($installed['packages'] ?? $installed as $package) {
            $installedVersions[$package['name']] = $package['version'];
        }

        $outdated = [];
        foreach ($lock['packages'] ?? [] as $package) {
            $version = $installedVersions[$package['name']] ?? null;
            if ($version === null) {
                $outdated[] = "{$package['name']} missing";
            } elseif ($version !== $package['version']) {
                $outdated[] = "{$package['name']} {$version} instead of {$package['version']}";
            }
        }

        return $outdated;
    }

    /**
     * Reads config/config.inc.php and returns it, or null when it is missing or not an array.
     *
     * @return array<string, mixed>|null
     */
    private function checkConfiguration(): ?array
    {
        if (!is_file(self::CONFIG_FILE)) {
            $this->add(
                'Setup',
                'Configuration',
                self::ERROR,
                'config/config.inc.php is missing.',
                'Copy config/config.inc.tmpl.php to config/config.inc.php and fill in the database settings.'
            );

            return null;
        }

        $config = require self::CONFIG_FILE;
        if (!is_array($config)) {
            $this->add('Setup', 'Configuration', self::ERROR, 'config/config.inc.php does not return an array.', '');

            return null;
        }

        $this->add('Setup', 'Configuration', self::OK, 'config/config.inc.php found.', '');

        return $config;
    }

    /**
     * Checks that the name of the player's character is configured; without it events keep the word "Player".
     *
     * An unset name is only a notice, so a fresh install still opens the UI.
     *
     * @param array<string, mixed> $config
     */
    private function checkPlayerName(array $config): void
    {
        $name = is_string($config['player_name'] ?? null) ? trim($config['player_name']) : '';
        $this->add(
            'Setup',
            'Player name',
            $name !== '' ? self::OK : self::NOTICE,
            $name !== '' ? "Set to {$name}." : 'player_name is not set in config/config.inc.php, so events call the player "Player".',
            $name !== '' ? '' : "Set 'player_name' in config/config.inc.php to the name of your character."
        );
    }

    /**
     * Connects to PostgreSQL through the shared Database setup.
     */
    private function checkDatabaseConnection(): bool
    {
        try {
            Database::bootForMaintenance();
            $connection = Database::getEntityManager()->getConnection();
            $serverVersion = $connection->fetchOne('SHOW server_version');
            $this->add('Database', 'Connection', self::OK, "Connected to PostgreSQL {$serverVersion}.", '');
            DiagnosticEvents::recover(DiagnosticEvents::DB_RECOVERED);

            return true;
        } catch (Throwable $exception) {
            DiagnosticEvents::failure(DiagnosticEvents::DB_UNAVAILABLE);
            $this->add(
                'Database',
                'Connection',
                self::ERROR,
                self::shorten($exception->getMessage()),
                'Check that PostgreSQL is running and the settings in config/config.inc.php are right.'
            );

            return false;
        }
    }

    /**
     * Compares the Doctrine migrations in core/dbmanager/migrations with the ones the database has run.
     *
     * It only reads: a database that never ran a migration reports all of them as pending.
     * Returns true when none is pending.
     */
    private function checkMigrations(): bool
    {
        try {
            ReleaseDatabase::checkHistory(Database::getEntityManager()->getConnection());
            $factory = ReleaseDatabase::factory(Database::getEntityManager()->getConnection());
            $calculator = $factory->getMigrationStatusCalculator();
            $pending = [];
            foreach ($calculator->getNewMigrations()->getItems() as $migration) {
                $pending[] = self::shortVersion((string) $migration->getVersion());
            }
            $executed = $factory->getMetadataStorage()->getExecutedMigrations()->getItems();
            $executedCount = count($executed);
            $latest = $executed === [] ? null : end($executed);
            if ($pending === []) {
                ReleaseDatabase::verify(Database::getEntityManager()->getConnection());
            }
        } catch (Throwable $exception) {
            DiagnosticEvents::failure(DiagnosticEvents::MIGRATION_FAILED);
            $this->add('Database', 'Migrations', self::ERROR, self::shorten($exception->getMessage()), '');

            return false;
        }

        // The server table only has the status columns once every migration ran.
        if ($pending === [] && $latest !== null) {
            $this->schemaVersion = self::shortVersion((string) $latest->getVersion());
        }

        if ($pending === []) {
            $this->add('Database', 'Migrations', self::OK, "Up to date ({$executedCount} applied).", '');
            DiagnosticEvents::recover(DiagnosticEvents::MIGRATION_RECOVERED);
        } else {
            $this->add(
                'Database',
                'Migrations',
                self::PENDING,
                count($pending) . ' pending: ' . self::listSome($pending) . '.',
                'Run php bin/migrate.php with the game and workers stopped.',
                ['label' => 'Run migrations', 'url' => '?run=migrations']
            );
        }

        return $pending === [];
    }

    /**
     * Prepare the database, including shipped content, and report newly applied versions.
     *
     * It follows core/dbmanager/migrations.php, so all of them run in one
     * transaction and a failure leaves the database as it was.
     *
     * @return list<string>
     * @throws Throwable When the database cannot be reached or a migration fails.
     */
    public static function runPendingMigrations(): array
    {
        require_once self::AUTOLOAD_FILE;
        try {
            Database::bootForMaintenance();
            $connection = Database::getEntityManager()->getConnection();
            $applied = $connection->transactional(static function () use ($connection): array {
                if (!$connection->fetchOne("SELECT pg_try_advisory_xact_lock(hashtext(current_database()), hashtext('chim.migrate'))")) {
                    throw new RuntimeException('Another CHIM database update is running.');
                }
                $pending = ReleaseDatabase::migrateSchema($connection);
                ReleaseDatabase::syncContent($connection);
                if ($pending !== [] && $connection->fetchOne('SELECT current_schema()') === 'public') {
                    // Preserve the plugin role grants for new core objects. Scan handles roles provisioned later.
                    PluginSchemas::setUp([]);
                }

                return array_map(self::shortVersion(...), $pending);
            });
        } catch (Throwable $exception) {
            DiagnosticEvents::failure(DiagnosticEvents::MIGRATION_FAILED);
            throw $exception;
        }

        if ($applied === []) {
            DiagnosticEvents::recover(DiagnosticEvents::MIGRATION_RECOVERED);
        } else {
            DiagnosticEvents::migrationFinished(count($applied));
        }
        return $applied;
    }

    /**
     * Reports server plugins that are not installed yet or are stuck in a state that needs a person.
     *
     * Disabled plugins are fine: switching them on is a choice, not a pending task.
     */
    private function checkPlugins(): void
    {
        try {
            $manager = PluginManager::createDefault();
            $installed = [];
            foreach ($manager->all() as $row) {
                $installed[$row->getId()] = $row;
                $this->pluginStates[$row->getId()] = ['version' => $row->getVersion(), 'state' => $row->getState()];
            }
            $folders = glob($manager->pluginsDirectory() . '/*/plugin.json') ?: [];
        } catch (Throwable $exception) {
            $this->add('Plugins', 'Server plugins', self::ERROR, self::shorten($exception->getMessage()), '');

            return;
        }

        $problems = 0;
        foreach ($folders as $manifestFile) {
            $id = basename(dirname($manifestFile));
            if (!isset($installed[$id])) {
                $problems++;
                $this->add(
                    'Plugins',
                    $id,
                    self::PENDING,
                    'Found in plugins/ but not installed yet.',
                    'Run: php bin/plugins.php scan',
                    ['label' => 'Install', 'url' => 'api/v1/plugins/scan']
                );
            }
        }

        foreach ($installed as $id => $row) {
            $state = PluginState::tryFrom($row->getState());
            $fix = match ($state) {
                PluginState::Enabled, PluginState::Disabled => null,
                PluginState::NeedsUpgrade => "Run: php bin/plugins.php upgrade {$id}",
                PluginState::AutoDisabled => "Fix the error, then run: php bin/plugins.php enable {$id}",
                PluginState::Missing => "Put the folder back in plugins/, or run: php bin/plugins.php uninstall {$id}",
                default => 'Fix the plugin, then run: php bin/plugins.php scan',
            };
            if ($fix === null) {
                continue;
            }

            // Only the states a single command can settle get a button; the rest need a person to look.
            $encodedId = rawurlencode($id);
            $action = match ($state) {
                PluginState::NeedsUpgrade => ['label' => 'Upgrade', 'url' => "api/v1/plugins/{$encodedId}/upgrade"],
                PluginState::AutoDisabled => ['label' => 'Enable again', 'url' => "api/v1/plugins/{$encodedId}/enable"],
                PluginState::Invalid, PluginState::Incompatible => ['label' => 'Scan again', 'url' => 'api/v1/plugins/scan'],
                default => null,
            };

            $problems++;
            $detail = "Version {$row->getVersion()} is {$row->getState()}.";
            if ($row->getLastError() !== null && $row->getLastError() !== '') {
                $detail .= ' ' . self::shorten($row->getLastError());
            }
            $this->add('Plugins', $id, self::PENDING, $detail, $fix, $action);
        }

        if ($problems === 0) {
            $enabled = 0;
            foreach ($installed as $row) {
                $enabled += $row->getState() === PluginState::Enabled->value ? 1 : 0;
            }
            $this->add(
                'Plugins',
                'Server plugins',
                self::OK,
                count($installed) . " installed, {$enabled} enabled, none waiting.",
                ''
            );
        }
    }

    /**
     * Checks what NPC memories need: the LLM connectors that write them, MiniMe, and the worker supervisor.
     *
     * A worker whose last run failed gets a line of its own with the error,
     * read from the supervisor's heartbeat, so the page never runs a worker.
     */
    private function checkMemories(): void
    {
        $config = new ConfigManager();
        $connectors = [
            'Summary connector' => [ConfigManager::memorySummaryConnectorId() ?? 0,
                'Choose a large background model (' . ConfigManager::LLM_BACKGROUND_LARGE . ') in the settings of /ui/.'],
            'Recollections connector' => [ConfigManager::resolveTaskConnector(
                ConfigManager::MIDDLE_TERM_LLM_CONNECTOR_ID,
                ConfigManager::LLM_BACKGROUND_LARGE
            )['connector_id'] ?? 0,
                'Choose an LLM connector for ' . ConfigManager::MIDDLE_TERM_LLM_CONNECTOR_ID . ' in the settings of /ui/.'],
        ];
        foreach ($connectors as $name => [$id, $repair]) {
            $connector = $id > 0 ? LlmConnector::findById($id) : null;
            if ($connector !== null) {
                $label = $connector->getLabel() ?? $connector->getModel() ?? '';
                $this->add('Memories', $name, self::OK, "LLM connector {$id}" . ($label !== '' ? " ({$label})." : '.'), '');
                continue;
            }
            $this->add(
                'Memories',
                $name,
                $id === 0 ? self::OK : self::PENDING,
                $id === 0 ? 'Not set, so these memories are not written.' : "LLM connector {$id} does not exist.",
                $id === 0 ? '' : $repair
            );
        }

        $miniMe = MiniMeClient::fromConfig(self::MINIME_TIMEOUT_MS);
        if ($miniMe === null) {
            $this->add(
                'Memories',
                'MiniMe',
                self::PENDING,
                'Off: memories get no embeddings and are found by full-text search only.',
                'Turn on minime.enabled and set minime.url (such as http://127.0.0.1:8000) in the settings of /ui/.'
            );
        } else {
            // This call also makes MiniMe load its embedding model, so the first dialogue line does not wait for it.
            $answered = $miniMe->embed('Status check') !== null;
            $this->add(
                'Memories',
                'MiniMe',
                $answered ? self::OK : self::PENDING,
                $answered
                    ? Memory::EMBEDDING_MODEL . ' answers at ' . ConfigManager::getMiniMeUrl() . '.'
                    : ConfigManager::getMiniMeUrl() . '/embed did not return ' . Memory::EMBEDDING_DIMENSIONS
                        . ' compatible numbers within ' . self::MINIME_TIMEOUT_MS . ' ms.',
                $answered ? '' : 'Start MiniMe (uvicorn main:app --host 127.0.0.1 --port 8000) or fix minime.url; see log/MiniMe.log.'
            );
        }

        $this->checkWorkerSupervisor();
    }

    /**
     * Reads the heartbeat the worker supervisor writes, and reports each worker whose last run failed.
     */
    private function checkWorkerSupervisor(): void
    {
        $fix = 'Start it from the project folder: php bin/worker-supervisor.php';
        $heartbeat = is_file(WorkerSupervisor::HEARTBEAT_FILE)
            ? json_decode((string) file_get_contents(WorkerSupervisor::HEARTBEAT_FILE), true)
            : null;
        $updatedAt = is_array($heartbeat) ? (int) ($heartbeat['updated_at_unix'] ?? 0) : 0;
        if ($updatedAt === 0) {
            $this->add('Memories', 'Worker supervisor', self::PENDING, 'Not running, so no memory is written.', $fix);

            return;
        }
        $age = time() - $updatedAt;
        if ($age > WorkerSupervisor::HEARTBEAT_STALE_SECONDS) {
            $this->add('Memories', 'Worker supervisor', self::PENDING, "Stopped: its last heartbeat is {$age} s old.", $fix);

            return;
        }

        $pending = [];
        foreach ((array) ($heartbeat['workers'] ?? []) as $worker => $run) {
            $report = is_array($run) ? (array) ($run['report'] ?? []) : [];
            if (($report['units_pending'] ?? 0) > 0) {
                $pending[] = "{$worker} {$report['units_pending']}";
            }
            $errors = array_filter((array) ($report['errors'] ?? []), 'is_string');
            if (($report['status'] ?? '') === 'failed' || $errors !== []) {
                $this->add(
                    'Memories',
                    "Worker {$worker}",
                    self::PENDING,
                    self::shorten(implode(' ', $errors) ?: 'Its last run failed.'),
                    'See log/WorkerSupervisor.log; it is retried by itself after the cause is fixed.'
                );
            }
        }
        $this->add(
            'Memories',
            'Worker supervisor',
            self::OK,
            "Running (process {$heartbeat['pid']}). Pending: " . ($pending === [] ? 'nothing' : implode(', ', $pending)) . '.',
            ''
        );
    }

    /**
     * Saves the outcome of this check, the schema version and every plugin's state on the server row.
     *
     * A failure here is logged and does not change the page: the report is
     * what matters to the person looking at it.
     */
    private function recordOnServer(): void
    {
        $lines = array_map(
            static fn (array $check): array => array_diff_key($check, ['action' => true]),
            $this->checks
        );
        try {
            Server::saveStatusCheck(
                self::allPassed($this->checks) ? self::OK : self::PENDING,
                $this->schemaVersion,
                ['php' => PHP_VERSION, 'checks' => $lines, 'plugins' => (object) $this->pluginStates]
            );
        } catch (Throwable $exception) {
            \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'ServerStatus', 'Unable to record the server status: ' . $exception->getMessage());
        }
    }

    /**
     * Asks the notification server's internal API for /health.
     *
     * @param array<string, mixed>|null $config
     */
    private function checkNotifyServer(?array $config): void
    {
        $fix = 'Start it from the project folder: php bin/notify-server.php';
        $url = $config['internal_api'] ?? null;
        $parts = is_string($url) ? parse_url(rtrim($url, '/')) : false;
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'http' || !isset($parts['host'])) {
            DiagnosticEvents::failure(DiagnosticEvents::NOTIFY_UNAVAILABLE);
            $this->add(
                'Notification server',
                'Internal API',
                self::ERROR,
                'internal_api in config/config.inc.php is missing or is not an http:// URL.',
                "Set 'internal_api' => 'http://127.0.0.1:8102'."
            );

            return;
        }

        $address = $parts['host'] . ':' . ($parts['port'] ?? 80);
        try {
            $statusLine = self::requestHealth($parts['host'], (int) ($parts['port'] ?? 80));
        } catch (RuntimeException $exception) {
            DiagnosticEvents::failure(DiagnosticEvents::NOTIFY_UNAVAILABLE);
            $this->add('Notification server', 'Internal API', self::ERROR, $exception->getMessage(), $fix);

            return;
        }

        $healthy = preg_match('/^HTTP\/1\.[01] 200(?:\s|$)/', $statusLine) === 1;
        if ($healthy) {
            DiagnosticEvents::recover(DiagnosticEvents::NOTIFY_RECOVERED);
        } else {
            DiagnosticEvents::failure(DiagnosticEvents::NOTIFY_UNAVAILABLE);
        }
        $this->add(
            'Notification server',
            'Internal API',
            $healthy ? self::OK : self::ERROR,
            $healthy ? "Running at {$address}." : "{$address}/health answered: {$statusLine}",
            $healthy ? '' : $fix
        );
    }

    /**
     * Sends GET /health to the notification server and returns the status line of its answer.
     *
     * @throws RuntimeException When the server cannot be reached or does not answer in time.
     */
    private static function requestHealth(string $host, int $port): string
    {
        $errorNumber = 0;
        $errorMessage = '';
        $socket = @stream_socket_client(
            "tcp://{$host}:{$port}",
            $errorNumber,
            $errorMessage,
            self::NOTIFY_TIMEOUT_SECONDS
        );
        if (!is_resource($socket)) {
            throw new RuntimeException("Not reachable at {$host}:{$port}: {$errorMessage}");
        }

        stream_set_timeout($socket, self::NOTIFY_TIMEOUT_SECONDS);
        fwrite($socket, "GET /health HTTP/1.1\r\nHost: {$host}\r\nConnection: close\r\n\r\n");
        $statusLine = fgets($socket);
        fclose($socket);
        if (!is_string($statusLine) || trim($statusLine) === '') {
            throw new RuntimeException("No answer from {$host}:{$port}/health.");
        }

        return trim($statusLine);
    }

    /**
     * Adds one line to the report.
     *
     * $action, when given, is a POST that fixes the line, shown as a button; its url is relative to the application root.
     *
     * @param array{label: string, url: string}|null $action
     */
    private function add(
        string $group,
        string $name,
        string $status,
        string $detail,
        string $fix,
        ?array $action = null
    ): void {
        $this->checks[] = [
            'group' => $group,
            'name' => $name,
            'status' => $status,
            'detail' => $detail,
            'fix' => $fix,
            'action' => $action,
        ];
    }

    /**
     * Turns "Chim\Migrations\Version00000000000001" into "Version00000000000001" for display.
     */
    private static function shortVersion(string $version): string
    {
        $position = strrpos($version, '\\');

        return $position === false ? $version : substr($version, $position + 1);
    }

    /**
     * Joins the first few names of a list and says how many more there are, so a fresh database stays readable.
     *
     * @param list<string> $names
     */
    private static function listSome(array $names): string
    {
        $shown = implode(', ', array_slice($names, 0, 5));

        return count($names) > 5 ? $shown . ' and ' . (count($names) - 5) . ' more' : $shown;
    }

    /**
     * Keeps error messages to one readable line on the page.
     *
     * It avoids mbstring, which may be one of the missing extensions being reported.
     */
    private static function shorten(string $message): string
    {
        $message = trim(preg_replace('/\s+/', ' ', $message) ?? $message);

        return strlen($message) > 300 ? substr($message, 0, 300) . '...' : $message;
    }
}
