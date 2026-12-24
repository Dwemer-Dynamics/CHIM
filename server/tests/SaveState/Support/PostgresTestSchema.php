<?php

/**
 * Creates the application tables in a temporary PostgreSQL schema for code that relies on PostgreSQL SQL.
 *
 * The schema gets a random name inside the dedicated test database named by
 * CHIM_TEST_DATABASE_URL and is dropped afterwards. The database in
 * config/config.inc.php is never used: without a test database, the tests
 * that need PostgreSQL are skipped (see tests/README.md).
 */
declare(strict_types=1);

namespace Chim\Tests\SaveState\Support;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\ReleaseDatabase;
use Chim\Core\Entities\System\OghmaCatalogState;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use PHPUnit\Framework\Assert;
use Throwable;

final class PostgresTestSchema
{
    // Names the dedicated test database, as postgresql://user:password@host:port/database.
    public const URL_VARIABLE = 'CHIM_TEST_DATABASE_URL';

    // Set to 1 to let the test database share a server with a live chim database.
    public const SHARE_LIVE_SERVER_VARIABLE = 'CHIM_TEST_SHARE_LIVE_SERVER';

    // chim configs whose PostgreSQL server the tests stay off: this checkout's and the installed runtime's.
    private const LIVE_CONFIGS = [
        __DIR__ . '/../../../config/config.inc.php',
        '/opt/chim/config/config.inc.php',
    ];

    /**
     * Keeps the connection and the temporary schema name; use create() to make one.
     */
    private function __construct(
        public readonly Connection $connection,
        private readonly string $schema,
        private readonly array $existingPluginSchemas,
    ) {
    }

    /**
     * Creates an empty private schema and boots the application database layer on it.
     *
     * Skips the running test when no test database is configured, when it names
     * the database in config/config.inc.php, or when it cannot be reached.
     */
    public static function createEmpty(): self
    {
        $parameters = self::connectionParameters();
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        try {
            $connection = DriverManager::getConnection($parameters, $configuration);
            $schema = 'chim_test_' . bin2hex(random_bytes(6));
            $connection->executeStatement("CREATE SCHEMA {$schema}");
            // public stays on the path for the pgvector types, which live there.
            $connection->executeStatement("SET search_path TO {$schema}, public");
        } catch (Throwable $error) {
            Assert::markTestSkipped(sprintf(
                'The PostgreSQL test database in %s is not reachable: %s',
                self::URL_VARIABLE,
                $error->getMessage()
            ));
        }

        if (!$connection->fetchOne("SELECT EXISTS (SELECT FROM pg_extension WHERE extname = 'vector' AND extnamespace = 'public'::regnamespace)")) {
            $connection->executeStatement("DROP SCHEMA {$schema}");
            Assert::fail('PostgreSQL tests require pgvector in public. See tests/README.md.');
        }
        Database::bootWith(new EntityManager($connection, $configuration));

        $plugins = $connection->fetchFirstColumn("SELECT nspname FROM pg_namespace WHERE nspname LIKE 'plugin\\_%'");
        return new self($connection, $schema, $plugins);
    }

    /** Prepare the domain fixtures with the released constraints but without the shipped user defaults. */
    public static function create(): self
    {
        $fixture = self::createEmpty();
        $connection = $fixture->connection;
        $connection->transactional(ReleaseDatabase::migrateSchema(...));
        // Domain fixtures supply their own profiles and connectors. Preserve the baseline constraints,
        // Standard chat mode, timeline, gesture catalog and built-in action definitions.
        $connection->executeStatement('TRUNCATE core_profiles, core_config_setting, core_api_badge,
            core_llm_connector, core_tts_connector, core_stt_connector, core_itt_connector, core_music_connector,
            core_oghma_catalog_state, core_game_files, core_vanilla_quest_rule, core_tts_filler RESTART IDENTITY CASCADE');
        $connection->executeStatement("INSERT INTO core_chat_mode (mode_key, name, position, is_standard)
            VALUES ('standard', 'Standard', 0, true)");
        \Chim\Managers\ActionsManager\ActionBase::sync($connection);

        return $fixture;
    }

    /**
     * Returns the DBAL connection parameters of the dedicated test database, or skips the running test.
     *
     * The parameters come from CHIM_TEST_DATABASE_URL only. The test is
     * skipped when it is unset or malformed, when it names the same
     * database as config/config.inc.php, which on a dev box is the live one,
     * or when it points at the same PostgreSQL server as a chim config,
     * unless CHIM_TEST_SHARE_LIVE_SERVER=1.
     *
     * @return array{driver: 'pdo_pgsql', host: string, port: int, dbname: string, user: string, password: string, sslmode: string}
     */
    public static function connectionParameters(): array
    {
        $url = getenv(self::URL_VARIABLE);
        if (!is_string($url) || trim($url) === '') {
            Assert::markTestSkipped(sprintf(
                '%s is not set. PostgreSQL tests need a dedicated test database; see tests/README.md.',
                self::URL_VARIABLE
            ));
        }
        $parts = parse_url(trim($url));
        $database = is_array($parts) ? rawurldecode(ltrim((string) ($parts['path'] ?? ''), '/')) : '';
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['postgres', 'postgresql'], true) || $database === '') {
            Assert::markTestSkipped(sprintf(
                '%s must look like postgresql://user:password@host:5432/database; see tests/README.md.',
                self::URL_VARIABLE
            ));
        }
        $liveConfig = __DIR__ . '/../../../config/config.inc.php';
        if (is_file($liveConfig)) {
            $live = require $liveConfig;
            if (is_array($live) && strcasecmp((string) ($live['database'] ?? ''), $database) === 0) {
                Assert::markTestSkipped(sprintf(
                    '%s names "%s", the database in config/config.inc.php. Use a separate test database; see tests/README.md.',
                    self::URL_VARIABLE,
                    $database
                ));
            }
        }
        $host = (string) ($parts['host'] ?? '127.0.0.1');
        $port = (int) ($parts['port'] ?? 5432);
        $liveServer = self::liveServerSharedWith($host, $port);
        if ($liveServer !== null && getenv(self::SHARE_LIVE_SERVER_VARIABLE) !== '1') {
            Assert::markTestSkipped(sprintf(
                '%s points at %s:%d, the PostgreSQL server of %s. Test databases there fill the live server\'s write-ahead log; use a separate server or cluster (see tests/README.md), or set %s=1 to accept that.',
                self::URL_VARIABLE,
                $host,
                $port,
                $liveServer,
                self::SHARE_LIVE_SERVER_VARIABLE
            ));
        }
        parse_str((string) ($parts['query'] ?? ''), $query);

        return [
            'driver' => 'pdo_pgsql',
            'host' => $host,
            'port' => $port,
            'dbname' => $database,
            'user' => rawurldecode((string) ($parts['user'] ?? '')),
            'password' => rawurldecode((string) ($parts['pass'] ?? '')),
            'sslmode' => is_string($query['sslmode'] ?? null) ? $query['sslmode'] : 'disable',
        ];
    }

    /**
     * Returns the path of the chim config whose PostgreSQL server is at this host and port, or null.
     */
    private static function liveServerSharedWith(string $host, int $port): ?string
    {
        foreach (self::LIVE_CONFIGS as $path) {
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }
            $live = require $path;
            if (!is_array($live)) {
                continue;
            }
            $liveHost = (string) ($live['host'] ?? '127.0.0.1');
            $livePort = (int) ($live['port'] ?? 5432);
            if ($livePort === $port && self::sameHost($liveHost, $host)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Compares two host names, treating every loopback spelling as the same host.
     */
    private static function sameHost(string $first, string $second): bool
    {
        $loopback = ['', 'localhost', '127.0.0.1', '::1', '[::1]'];
        $first = strtolower(trim($first));
        $second = strtolower(trim($second));
        if (in_array($first, $loopback, true) && in_array($second, $loopback, true)) {
            return true;
        }

        return $first === $second;
    }

    /**
     * Adds the Oghma state row as the migration does, then imports the given articles as a small test catalog.
     *
     * The tables come from the mapping, which has no state row, so a context
     * for an NPC fails with oghma_catalog_not_imported until this runs. With
     * no articles the catalog is imported but empty: every NPC knows nothing.
     *
     * @param list<array<string, string>> $articles Each with topic and any article columns; the others stay empty.
     */
    public function importOghmaCatalog(array $articles = []): void
    {
        $this->connection->executeStatement('INSERT INTO core_oghma_catalog_state (id) VALUES (1) ON CONFLICT (id) DO NOTHING');
        $empty = array_fill_keys(
            ['aliases', 'retrieval_phrases', 'basic_text', 'basic_tags', 'advanced_text', 'advanced_tags', 'keywords', 'category'],
            ''
        );
        $rows = array_map(
            static fn (array $article): array => $article + $empty + ['row_sha256' => hash('sha256', json_encode($article, JSON_THROW_ON_ERROR))],
            $articles
        );
        OghmaCatalogState::importCatalog([
            'catalog_version' => 'test-catalog',
            'articles_sha256' => str_repeat('0', 64),
            'manifest_sha256' => str_repeat('0', 64),
            'row_count' => count($rows),
            'rows' => $rows,
        ], new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }

    /**
     * Drops the temporary schema and everything in it, and the plugin schemas (plugin_<id>) a test made beside it.
     */
    public function drop(): void
    {
        $plugins = $this->connection->fetchFirstColumn("SELECT nspname FROM pg_namespace WHERE nspname LIKE 'plugin\\_%'");
        foreach (array_diff($plugins, $this->existingPluginSchemas) as $plugin) {
            $this->connection->executeStatement('DROP SCHEMA ' . $this->connection->quoteSingleIdentifier((string) $plugin) . ' CASCADE');
        }
        $this->connection->executeStatement("DROP SCHEMA {$this->schema} CASCADE");
        $this->connection->close();
    }
}
