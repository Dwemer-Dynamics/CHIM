<?php

declare(strict_types=1);

namespace Chim\Tests\Plugins;

use Chim\Core\DbManager\Dao\OghmaArticleDAO;
use Chim\Core\DbManager\Dao\NpcDAO;
use Chim\Core\DbManager\Dao\PluginDataDAO;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Plugin;
use Chim\Core\Entities\System\PluginData;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\PluginManager;
use Chim\Managers\PluginManager\SettingsInvalidException;
use Chim\Managers\PluginManager\PluginSchemas;
use Chim\Managers\PluginManager\HostContext;
use Chim\Tests\Plugins\Support\FixtureLog;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PluginDataTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/Fixtures/plugins';
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';

    private ?PostgresTestSchema $schema = null;

    private string $workDirectory;

    private PluginManager $manager;

    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        FixtureLog::reset();
        $this->workDirectory = sys_get_temp_dir() . '/chim-plugins-' . bin2hex(random_bytes(4));
        $this->copyFolder(self::FIXTURES . '/ledger', $this->workDirectory . '/plugins/ledger');
        // The second migration arrives with the upgrade test.
        unlink($this->workDirectory . '/plugins/ledger/migrations/0002_add_seen.sql');
        $this->manager = new PluginManager(
            $this->workDirectory . '/plugins',
            $this->workDirectory . '/cache/plugins.php',
            backupDirectory: $this->workDirectory . '/backups'
        );
    }

    protected function tearDown(): void
    {
        $this->schema?->drop();
        if (isset($this->workDirectory)) {
            $this->removeFolder($this->workDirectory);
        }
    }

    public function testInstallRunsTheMigrationsBeforeTheInstallStep(): void
    {
        self::assertSame('installed (disabled)', $this->manager->scan()['ledger']);

        self::assertSame(['0001_create_entries'], PluginData::appliedMigrations('ledger'));
        self::assertSame('opened', $this->schema?->connection->fetchOne('SELECT note FROM plugin_ledger.entries'));
        self::assertSame('1.0.0', $this->context()->globalStore()->get('installed'));
        self::assertSame(['ledger:install'], FixtureLog::$events);
    }

    public function testUpgradeRunsOnlyTheNewMigrations(): void
    {
        $this->manager->scan();
        $folder = $this->workDirectory . '/plugins/ledger';
        copy(self::FIXTURES . '/ledger/migrations/0002_add_seen.sql', $folder . '/migrations/0002_add_seen.sql');
        file_put_contents($folder . '/plugin.json', str_replace('"1.0.0"', '"1.1.0"', (string) file_get_contents($folder . '/plugin.json')));

        $this->manager->scan();
        $this->manager->upgrade('ledger');

        self::assertSame(['0001_create_entries', '0002_add_seen'], PluginData::appliedMigrations('ledger'));
        self::assertFalse((bool) $this->schema?->connection->fetchOne('SELECT seen FROM plugin_ledger.entries'));
        self::assertSame(1, (int) $this->schema?->connection->fetchOne('SELECT COUNT(*) FROM plugin_ledger.entries'));
        self::assertContains('ledger:upgrade:1.0.0', FixtureLog::$events);
        // The schema was saved before 0002 changed it.
        self::assertCount(1, glob($this->workDirectory . '/backups/ledger/ledger-1.0.0-*.{dump,sql}', GLOB_BRACE) ?: []);
    }

    public function testTheStoreKeepsValuesPerPlugin(): void
    {
        $store = $this->context()->globalStore();
        $other = $this->context('other')->globalStore();

        $store->set('mood:7', ['calm' => true, 'level' => 2.0]);
        $store->set('mood:8', 'angry');
        $store->set('count', 3);
        $other->set('mood:7', 'other value');

        self::assertSame(['calm' => true, 'level' => 2.0], $store->get('mood:7'));
        self::assertSame(['mood:7', 'mood:8'], $store->keys('mood:'));
        self::assertTrue($store->delete('mood:8'));
        self::assertFalse($store->delete('mood:8'));
        self::assertSame('fallback', $store->get('mood:8', 'fallback'));
        self::assertSame('other value', $other->get('mood:7'));

        $this->expectException(InvalidArgumentException::class);
        $store->set('', 1);
    }

    public function testNpcDataChangesOnlyThePluginsOwnEntry(): void
    {
        $characterId = $this->addNpc('Lydia');
        $context = $this->context();

        self::assertSame([], $context->npcData($characterId));
        self::assertTrue($context->setNpcData($characterId, ['trust' => 3]));
        self::assertTrue($this->context('other')->setNpcData($characterId, ['seen' => true]));
        self::assertSame(['trust' => 3], $context->npcData($characterId));

        self::assertTrue($context->setNpcData($characterId, []));
        self::assertSame([], $context->npcData($characterId));
        self::assertSame(['seen' => true], $this->context('other')->npcData($characterId));
        self::assertFalse($context->setNpcData(999999, ['x' => 1]));

        $this->expectException(InvalidArgumentException::class);
        $context->setNpcData($characterId, ['text' => str_repeat('x', 70000)]);
    }

    public function testCoreHelpersReadAndWriteTheActivePlaythrough(): void
    {
        $lydia = $this->addNpc('Lydia');
        $core = $this->context()->core();
        self::assertNull($core->playthrough());
        self::assertFalse($core->memories()->add($lydia, 'Saw a dragon.'));

        Playthrough::recordSave(self::PLAYTHROUGH, 100, 50);

        self::assertSame(['id' => self::PLAYTHROUGH, 'gamets' => 100, 'gametm' => 0], $core->playthrough());
        self::assertSame('Lydia', $core->npcs()->get($lydia)['name'] ?? null);
        self::assertNull($core->npcs()->get(999999));
        self::assertSame([], $core->party());
        self::assertSame([], $core->events()->recent(['location']));
        self::assertNull($core->world()->location());
        self::assertSame([], $core->npcs()->factions($lydia));
        self::assertNull($core->npcs()->inventory($lydia));
        NpcDAO::storeGameState($lydia, [], ['actor' => ['rid' => '0001A694'], 'items' => [['name' => 'Iron Sword', 'count' => 1, 'equipped' => true]],
            'gold' => 30, 'truncated' => false, 'gamets' => 90]);
        self::assertSame(['items' => [['name' => 'Iron Sword', 'count' => 1, 'equipped' => true]], 'gold' => 30, 'truncated' => false, 'gamets' => 90],
            $core->npcs()->inventory($lydia));
        self::assertSame([], $core->player()->bounties());
        self::assertIsArray($core->world()->holds());
        self::assertSame('The Narrator', $core->narrator()->name());
        self::assertTrue($core->memories()->add($lydia, 'Saw a dragon.'));
        self::assertSame('ledger:', substr((string) $this->schema?->connection->fetchOne(
            "SELECT source_key FROM core_memory WHERE source_type = 'plugin' AND owner_character_id = ?", [$lydia]
        ), 0, 7));
        // remove() deletes only a memory this plugin added.
        $memoryId = (int) $this->schema?->connection->fetchOne("SELECT id FROM core_memory WHERE source_type = 'plugin' AND owner_character_id = ?", [$lydia]);
        $this->schema?->connection->executeStatement("UPDATE core_memory SET plugin_id = 'other' WHERE id = ?", [$memoryId]);
        self::assertFalse($core->memories()->remove($memoryId));
        $this->schema?->connection->executeStatement("UPDATE core_memory SET plugin_id = 'ledger' WHERE id = ?", [$memoryId]);
        self::assertTrue($core->memories()->remove($memoryId));
        self::assertFalse($core->memories()->remove($memoryId));
        self::assertFalse($core->addPrivateThought($lydia, 'I miss Whiterun.'));

        // An event type no enabled plugin declares is refused, as the game's own would be.
        $this->expectException(InvalidArgumentException::class);
        $core->recordEvent('omen_seen', [$lydia], ['witness'], ['text' => 'A comet.']);
    }

    public function testAFollowerProfileAndThePartyReadEachOther(): void
    {
        $lydia = $this->addNpc('Lydia');
        $core = $this->context()->core();
        Playthrough::recordSave(self::PLAYTHROUGH, 100, 50);
        // The game's newest event saw Lydia in the party. get() asks party() whether she follows, and party()
        // names its members: each must stop at the other.
        ContextEvent::record(self::PLAYTHROUGH, 'time.skip', 90, 0, null, [], null,
            [['character_id' => $lydia, 'rid' => '0001A694']], ['cause' => 'wait', 'hours' => 1, 'interrupted' => false], [], null, null,
            new DateTimeImmutable());

        self::assertSame([['characterId' => $lydia, 'name' => 'Lydia', 'rid' => '0001A694', 'order' => null]], $core->party());
        $profile = $core->npcs()->get($lydia);
        self::assertSame('Lydia', $profile['name'] ?? null);
        self::assertTrue($profile['isFollower'] ?? null);
    }

    public function testServicesNeedNoPermission(): void
    {
        // Plugins are trusted, so a manifest without "permissions" still gets every service.
        $context = new HostContext('ledger', '1.0.0', []);

        self::assertSame($context->llm(), $context->llm());
        self::assertSame($context->database(), $context->database());
    }

    public function testUninstallWithDataRemovesTablesStoreAndNpcData(): void
    {
        $this->manager->scan();
        $characterId = $this->addNpc('Faendal');
        $this->context()->setNpcData($characterId, ['owes' => 10]);
        $this->context('other')->setNpcData($characterId, ['keep' => 1]);
        Playthrough::recordSave(self::PLAYTHROUGH, 100, 50);
        $this->manager->enable('ledger');

        try {
            $this->manager->uninstall('ledger', true);
            self::fail('An enabled plugin cannot be uninstalled.');
        } catch (InvalidArgumentException) {
        }
        $this->manager->disable('ledger');
        $this->manager->uninstall('ledger', true);

        $connection = $this->schema?->connection;
        self::assertNull($connection?->fetchOne("SELECT to_regnamespace('plugin_ledger')::text"), 'Delete data drops the schema.');
        self::assertNull(Plugin::find('ledger'));
        self::assertSame([], PluginData::appliedMigrations('ledger'));
        self::assertNull($this->context()->globalStore()->get('installed'));
        self::assertSame(['other' => ['keep' => 1]], json_decode((string) $connection?->fetchOne(
            'SELECT plugins_data FROM core_npc WHERE character_id = ?',
            [$characterId]
        ), true));
        $history = $connection?->fetchAssociative('SELECT state, state_hash FROM core_npc_runtime_history WHERE character_id = ?', [$characterId]);
        self::assertSame(['other' => ['keep' => 1]], json_decode((string) $history['state'], true)['plugins_data']);
        self::assertSame(md5((string) $connection?->fetchOne('SELECT state::text FROM core_npc_runtime_history WHERE character_id = ?', [$characterId])), $history['state_hash']);
        self::assertContains('ledger:uninstall:delete', FixtureLog::$events);
    }

    /** Profile, setting and event changes through core() are tagged with the plugin and go back on uninstall. */
    public function testCoreChangesAreTaggedAndUndoneOnUninstall(): void
    {
        $this->manager->scan();
        $lydia = $this->addNpc('Lydia');
        $locked = $this->addNpc('Faendal');
        $connection = $this->schema?->connection;
        $connection?->executeStatement('UPDATE core_npc SET lock_profile = 1 WHERE character_id = ?', [$locked]);
        Playthrough::recordSave(self::PLAYTHROUGH, 100, 50);
        $core = $this->context()->core();
        $line = ContextEvent::record(self::PLAYTHROUGH, 'dialogue', 90, 0, null, [['character_id' => $lydia, 'role' => 'speaker']], null, [],
            ['text' => 'The dragon is dead.'], [], null, null, new DateTimeImmutable());
        $eventId = (int) $line->getId();

        self::assertSame(['status' => 'changed', 'fields' => ['personality']],
            $core->profiles()->update($lydia, ['personality' => 'Grim and loyal.'], 'Saw the dragon fall.'));
        self::assertSame('Grim and loyal.', $core->npcs()->get($lydia)['personality'] ?? null);
        $core->profiles()->update($lydia, ['appearance' => 'A scar over one eye.', 'speechStyle' => 'Curt.'], 'Test.');
        self::assertSame(['A scar over one eye.', 'Curt.'], [$core->npcs()->get($lydia)['appearance'] ?? null, $core->npcs()->get($lydia)['speechStyle'] ?? null]);
        self::assertSame('locked', $core->profiles()->update($locked, ['personality' => 'Changed.'], 'Test.')['status']);
        self::assertTrue($core->config()->set('player.spectator', true, 'A cutscene.'));
        self::assertTrue($core->config()->get('player.spectator'));
        self::assertSame('The dragon is dead.', $core->speech()->recent($lydia)[0]['text'] ?? null);
        self::assertTrue($core->events()->hide($eventId));
        self::assertTrue($core->events()->annotate($eventId, 'Said in jest.'));
        self::assertSame(['hidden' => true, 'note' => 'Said in jest.'], $core->events()->marks($eventId));
        // Marks count only while the plugin is enabled.
        self::assertSame([], PluginDataDAO::enabledEventMarks([$eventId]));
        $this->manager->enable('ledger');
        self::assertSame([$eventId => ['hidden' => true, 'notes' => ['Said in jest.']]], PluginDataDAO::enabledEventMarks([$eventId]));
        $this->manager->disable('ledger');

        $this->manager->uninstall('ledger', true);

        self::assertSame('', $core->npcs()->get($lydia)['personality'] ?? null);
        self::assertFalse((new ConfigManager())->get('player.spectator'));
        self::assertNull($core->events()->marks($eventId));
        self::assertSame(0, (int) $connection?->fetchOne("SELECT COUNT(*) FROM core_plugin_change WHERE plugin_id = 'ledger'"));
        $this->expectException(InvalidArgumentException::class);
        $core->config()->set('no.such.setting', true, 'Not a setting.');
    }

    /** A read from the outgoing playthrough cannot be applied to the newly active one. */
    public function testNpcDataWriteRefusesAReadFromAnEarlierPlaythrough(): void
    {
        $characterId = $this->addNpc('Faendal');
        $context = $this->context();
        Playthrough::recordSave(self::PLAYTHROUGH, 100, 50);
        self::assertTrue($context->setNpcData($characterId, ['first' => 100]));
        self::assertSame(['first' => 100], $context->npcData($characterId));

        Playthrough::recordSave('a0000000-0000-4000-8000-000000000001', 200, 50);
        self::assertFalse($context->setNpcData($characterId, ['first' => 100, 'last' => 200]));
        self::assertSame([], $context->npcData($characterId));
        self::assertTrue($context->setNpcData($characterId, ['first' => 200]));
        $context->withNpcDataPlaythrough(self::PLAYTHROUGH, static function () use ($context, $characterId): void {
            self::assertSame([], $context->npcData($characterId));
            self::assertFalse($context->setNpcData($characterId, ['first' => 100]));
        });
        self::assertSame(['first' => 200], $context->npcData($characterId));
    }

    public function testUninstallKeepingDataLeavesTablesForTheNextInstall(): void
    {
        $this->manager->scan();
        $this->manager->uninstall('ledger', false);

        self::assertNull(Plugin::find('ledger'));
        self::assertSame(['0001_create_entries'], PluginData::appliedMigrations('ledger'));
        self::assertSame('installed (disabled)', $this->manager->scan()['ledger']);
        self::assertSame(2, (int) $this->schema?->connection->fetchOne('SELECT COUNT(*) FROM plugin_ledger.entries'));
    }

    public function testSettingsAreCheckedAgainstTheManifest(): void
    {
        $this->manager->scan();

        self::assertSame(['currency' => 'gold', 'limit' => 100], $this->manager->changeSettings('ledger', ['currency' => 'gold']));
        try {
            $this->manager->changeSettings('ledger', ['currency' => 'dollar', 'missing' => 1, 'limit' => '5']);
            self::fail('Bad settings must be refused.');
        } catch (SettingsInvalidException $exception) {
            self::assertSame([
                'currency' => 'Must be one of: septim, gold.',
                'missing' => 'This plugin has no setting with this name.',
                'limit' => 'Must be a whole number.',
            ], $exception->fields);
        }

        $description = $this->manager->describe('ledger');
        self::assertSame('disabled', $description['state']);
        self::assertSame('gold', $description['settings']->currency['value']);
        self::assertSame(['waiting' => 0, 'failed' => 0], $description['events']);
        self::assertCount(1, $this->manager->describeAll());
    }

    /** Migrations run in the plugin's own schema; Delete data drops that schema and nothing else. */
    public function testMigrationsRunInTheOwnSchemaAndDeleteDataDropsOnlyIt(): void
    {
        file_put_contents(
            $this->workDirectory . '/plugins/ledger/migrations/0003_any.sql',
            "CREATE FUNCTION double(n integer) RETURNS integer LANGUAGE sql AS $$ SELECT n * 2 $$;\n"
            . "CREATE TABLE extra (id integer);\nCREATE VIEW recent AS SELECT * FROM extra;\n"
        );
        $connection = $this->schema?->connection;
        // The schema of another plugin, "ledger-book", whose id starts with this one's.
        $connection?->executeStatement('CREATE SCHEMA plugin_ledger_book');
        $connection?->executeStatement('CREATE TABLE plugin_ledger_book.entries (id integer)');

        self::assertSame('installed (disabled)', $this->manager->scan()['ledger']);
        self::assertSame(4, (int) $connection?->fetchOne('SELECT plugin_ledger.double(2)'));
        self::assertSame(['entries', 'extra'], $this->manager->describe('ledger')['tables']);
        self::assertSame('plugin_ledger', $this->manager->describe('ledger')['schema']);
        self::assertNull($connection?->fetchOne("SELECT to_regclass('entries')::text"), 'Nothing lands in the core schema.');
        self::assertSame('"plugin_ledger"."entries"', $this->context()->database()->table('entries'));

        $this->manager->uninstall('ledger', true);

        self::assertNull($connection?->fetchOne("SELECT to_regnamespace('plugin_ledger')::text"));
        self::assertSame('plugin_ledger_book.entries', $connection?->fetchOne("SELECT to_regclass('plugin_ledger_book.entries')::text"));
        $this->expectException(InvalidArgumentException::class);
        $this->context()->database()->table('Entries; DROP');
    }

    /**
     * Plugin SQL reads core tables but cannot write them when the chim_plugins role is usable; core code after it,
     * even after a refused statement inside a transaction, runs as the login again. A statement past its timeout
     * is stopped and noted for the host to count.
     */
    public function testPluginSqlReadsButCannotWriteCoreTables(): void
    {
        $this->manager->scan();
        $database = $this->context()->database();
        $connection = $this->schema?->connection;
        $login = $connection?->fetchOne('SELECT current_user');
        $guard = PluginSchemas::status();
        // The test runner sets CHIM_TEST_PLUGIN_ROLE to 1 or 0 when it knows whether its account may create roles.
        $expected = getenv('CHIM_TEST_PLUGIN_ROLE');
        if ($expected === '1' || $expected === '0') {
            self::assertSame($expected === '1', $guard['guarded'], (string) $guard['message']);
        }

        self::assertSame(1, (int) $database->fetchOne('SELECT COUNT(*) AS n FROM core_plugins')['n']);
        self::assertSame(1, $database->execute('INSERT INTO entries (character_id, amount) VALUES (?, ?)', [1, 2]));
        if (!$guard['guarded']) {
            self::assertStringContainsString('CREATE ROLE chim_plugins', (string) $guard['message']);
        } else {
            $database->transactional(function () use ($database, $connection, $login): void {
                try {
                    $database->execute("UPDATE core_plugins SET name = 'changed'");
                    self::fail('Plugin SQL must not write a core table.');
                } catch (\Throwable $exception) {
                    self::assertStringContainsString('permission denied', $exception->getMessage());
                }
                self::assertSame($login, $connection?->fetchOne('SELECT current_user'));
                $this->context()->globalStore()->set('after', 1);
            });
            self::assertSame(1, $this->context()->globalStore()->get('after'));
            self::assertSame('Test ledger', $connection?->fetchOne("SELECT name FROM core_plugins WHERE id = 'ledger'"));
        }
        self::assertSame($login, $connection?->fetchOne('SELECT current_user'));

        try {
            PluginSchemas::withTimeout(50, static fn () => $database->fetchAll('SELECT pg_sleep(2)'));
            self::fail('The statement must stop at its timeout.');
        } catch (\Throwable $exception) {
            self::assertTrue(PluginData::isStatementTimeout($exception));
        }
        self::assertSame(1, PluginSchemas::takeTimeouts('ledger'));
    }

    /**
     * With the role, plugin SQL writes its own plugins_data key and its own Oghma rows, and
     * nothing else of those tables.
     */
    public function testPluginSqlWritesOnlyItsOwnExtensionPoints(): void
    {
        $this->manager->scan();
        if (!PluginSchemas::status()['guarded']) {
            self::markTestSkipped('The chim_plugins role is not usable with this database account.');
        }
        $connection = $this->schema?->connection;
        $database = $this->context()->database();
        $characterId = $this->addNpc('Lydia');
        $this->context('other')->setNpcData($characterId, ['seen' => true]);
        $connection?->executeStatement("INSERT INTO core_oghma_custom (topic, kind, source, basic_text) VALUES ('house_rules', 'custom_only', 'manual', 'No blades.')");
        // A row of the plugin's own content.lore: only the lore file changes it.
        $connection?->executeStatement("INSERT INTO core_oghma_custom (topic, kind, source, plugin_id, provenance, basic_text) "
            . "VALUES ('ledger_lore', 'custom_only', 'import', 'ledger', '{\"plugin\": \"ledger\"}', 'From the lore file.')");
        $refused = static function (callable $write, string $message): void {
            try {
                $write();
                self::fail('Plugin SQL must not do this.');
            } catch (\Throwable $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        };

        self::assertSame(1, $database->execute(
            "UPDATE core_npc SET plugins_data = jsonb_set(COALESCE(plugins_data, '{}'), '{ledger}', '{\"owes\": 5}') WHERE character_id = ?",
            [$characterId]
        ));
        self::assertSame(['owes' => 5], $this->context()->npcData($characterId));
        $refused(static fn () => $database->execute("UPDATE core_npc SET plugins_data = '{}' WHERE character_id = ?", [$characterId]), 'its own key');
        $refused(static fn () => $database->execute("UPDATE core_npc SET personality = 'Changed.' WHERE character_id = ?", [$characterId]), 'permission denied');
        self::assertSame(['seen' => true], $this->context('other')->npcData($characterId));

        self::assertSame(1, $database->execute(
            "INSERT INTO core_oghma_custom (topic, kind, source, plugin_id, basic_text) VALUES ('ledger_debts', 'custom_only', 'import', 'ledger', 'Debts.')"
        ));
        self::assertSame(1, $database->execute("UPDATE core_oghma_custom SET basic_text = 'Debts are owed.' WHERE topic = 'ledger_debts'"));
        self::assertSame(0, $database->execute("UPDATE core_oghma_custom SET basic_text = 'Changed.' WHERE topic = 'house_rules'"));
        self::assertSame(0, $database->execute("DELETE FROM core_oghma_custom WHERE topic = 'house_rules'"));
        self::assertSame(0, $database->execute("UPDATE core_oghma_custom SET basic_text = 'Changed.' WHERE topic = 'ledger_lore'"));
        $refused(static fn () => $database->execute(
            "INSERT INTO core_oghma_custom (topic, kind, source, plugin_id, basic_text) VALUES ('other_debts', 'custom_only', 'import', 'other', 'Debts.')"
        ), 'row-level security');
        $refused(static fn () => $database->execute("UPDATE core_oghma_custom SET plugin_id = 'other' WHERE topic = 'ledger_debts'"), 'permission denied');
        self::assertSame(3, (int) $database->fetchOne('SELECT COUNT(*) AS n FROM core_oghma_custom')['n']);
        self::assertSame('No blades.', $connection?->fetchOne("SELECT basic_text FROM core_oghma_custom WHERE topic = 'house_rules'"));
        self::assertSame(['ledger_debts'], array_column($this->context()->core()->oghma()->list(), 'topic'));
        self::assertSame(1, $database->execute("DELETE FROM core_oghma_custom WHERE topic = 'ledger_debts'"));
    }

    /** core()->oghma() topics belong to the plugin: Oghma search reads them while it is enabled, and Delete data removes them. */
    public function testOghmaTopicsAreThePluginsOwn(): void
    {
        $this->schema?->importOghmaCatalog([['topic' => 'whiterun', 'basic_text' => 'A city.']]);
        $this->manager->scan();
        $oghma = $this->context()->core()->oghma();
        $other = $this->context('other')->core()->oghma();
        $searched = static fn (): array => array_column(OghmaArticleDAO::searchIndex(), 'topic');

        self::assertTrue($oghma->add('ledger_debts', ['basic_text' => 'Debts are owed.']));
        self::assertFalse($oghma->add('ledger_debts', ['basic_text' => 'Again.']));
        self::assertTrue($oghma->add('whiterun', ['basic_text' => 'Debts are paid here.']));
        self::assertTrue($other->add('other_topic', ['basic_text' => 'Kept.']));
        self::assertFalse($other->update('ledger_debts', ['basic_text' => 'Mine now.']));
        self::assertFalse($other->remove('ledger_debts'));
        self::assertTrue($oghma->update('ledger_debts', ['basic_text' => 'Debts are paid.']));
        self::assertSame([['ledger_debts', 'custom_only'], ['whiterun', 'addition']], array_map(
            static fn (array $row): array => [$row['topic'], $row['kind']],
            $oghma->list()
        ));
        self::assertNotContains('ledger_debts', $searched());

        $this->manager->enable('ledger');
        self::assertContains('ledger_debts', $searched());
        self::assertSame('Debts are paid.', OghmaArticleDAO::findCombined(['ledger_debts'])['ledger_debts']['custom']['basic_text']);
        self::assertSame('Debts are paid here.', OghmaArticleDAO::findCombined(['whiterun'])['whiterun']['custom']['basic_text']);

        $this->manager->disable('ledger');
        self::assertNotContains('ledger_debts', $searched());
        self::assertNull(OghmaArticleDAO::findCombined(['whiterun'])['whiterun']['custom']);
        $this->manager->uninstall('ledger', true);
        self::assertSame([], $oghma->list());
        self::assertSame(['other_topic'], array_column($other->list(), 'topic'));
    }

    /** withSyncLock() takes the sync lock once, nested calls run inside it, and it is free again afterwards. */
    public function testTheSyncLockIsTakenOnceAndFreedAfterNestedCalls(): void
    {
        $held = static fn (): int => (int) PluginData::fetchAll(
            "SELECT count(*) AS held FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid() AND granted",
            []
        )[0]['held'];

        self::assertSame([1, 1], PluginManager::withSyncLock(static fn (): array => [$held(), PluginManager::withSyncLock($held)]));
        self::assertSame(0, $held());
    }

    /** The save-aware store follows saves and loads of the active playthrough; another playthrough has its own values. */
    public function testTheSaveStoreRewindsWhenAnOlderSaveLoads(): void
    {
        $store = $this->context()->saveStore();
        Playthrough::recordSave(self::PLAYTHROUGH, 100, 50);
        $store->set('stage', 1);
        Playthrough::recordSave(self::PLAYTHROUGH, 200, 50);
        $store->set('stage', 2);
        $store->set('late', true);
        self::assertSame(['late', 'stage'], $store->keys());

        Playthrough::restoreLoad(self::PLAYTHROUGH, 100);
        self::assertSame(1, $store->get('stage'));
        self::assertNull($store->get('late'));
        self::assertTrue($store->delete('stage'));
        self::assertSame([], $store->keys());

        Playthrough::recordSave('a0000000-0000-4000-8000-000000000001', 300, 50);
        self::assertSame('none', $store->get('stage', 'none'));
        self::assertNull($this->context()->globalStore()->get('stage'), 'The global store is separate.');
    }

    /**
     * Returns the context a plugin's handlers receive.
     */
    private function context(string $id = 'ledger'): HostContext
    {
        return new HostContext($id, '1.0.0', []);
    }

    /**
     * Registers an NPC and returns its character_id.
     */
    private function addNpc(string $name): int
    {
        return Npc::registerActor(0, $name, 'skyrim.esm', strtoupper(substr(md5($name), 0, 8)), null, null, null, null, null)['character_id'];
    }

    /**
     * Copies a folder recursively.
     */
    private function copyFolder(string $from, string $to): void
    {
        mkdir($to, 0777, true);
        foreach (scandir($from) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            is_dir("{$from}/{$name}") ? $this->copyFolder("{$from}/{$name}", "{$to}/{$name}") : copy("{$from}/{$name}", "{$to}/{$name}");
        }
    }

    /**
     * Deletes a folder recursively.
     */
    private function removeFolder(string $folder): void
    {
        foreach (scandir($folder) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            is_dir("{$folder}/{$name}") ? $this->removeFolder("{$folder}/{$name}") : unlink("{$folder}/{$name}");
        }
        @rmdir($folder);
    }
}
