<?php

declare(strict_types=1);

namespace Chim\Tests\Plugins;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Plugin;
use Chim\Core\Entities\System\PluginData;
use Chim\Managers\NpcPlanManager\NpcScriptStarters;
use Chim\Managers\NpcPlanManager\NpcScriptTriggers;
use Chim\Managers\PluginManager\Api\Core\Automations;
use Chim\Managers\PluginManager\PluginDrafts;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\PluginManager\PluginManager;
use Chim\Managers\PluginManager\PluginScripts;
use Chim\Managers\PluginManager\PluginState;
use Chim\Managers\PluginManager\PluginSync;
use Chim\Managers\PluginManager\PluginSyncException;
use Chim\Managers\PluginManager\ManifestReader;
use Chim\Tests\Plugins\Support\FixtureLog;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use PHPUnit\Framework\TestCase;

/**
 * Installing plugins from the game mod: sync, upload and install, full sync and the sticky "off" states.
 */
final class PluginSyncTest extends TestCase
{
    private const LEDGER = __DIR__ . '/Fixtures/plugins/ledger';

    private ?PostgresTestSchema $schema = null;

    private string $workDirectory;

    private PluginManager $manager;

    private PluginSync $sync;

    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        FixtureLog::reset();
        $this->workDirectory = sys_get_temp_dir() . '/chim-plugin-sync-' . bin2hex(random_bytes(4));
        mkdir($this->workDirectory . '/plugins', 0775, true);
        $this->manager = new PluginManager(
            $this->workDirectory . '/plugins',
            $this->workDirectory . '/cache/plugins.php',
            new ManifestReader(),
            storeDirectory: $this->workDirectory . '/store'
        );
        $this->sync = new PluginSync($this->manager);
    }

    protected function tearDown(): void
    {
        $this->schema?->drop();
        if (isset($this->workDirectory)) {
            PluginManager::removeTree($this->workDirectory);
        }
    }

    public function testANewModPluginIsUploadedInstalledAndEnabledAndAResyncSendsNothing(): void
    {
        $mod = $this->modCopy('1.0.0');

        $status = $this->deliver($mod);

        self::assertSame('enabled', $status['state']);
        self::assertSame('mod', $status['source']);
        self::assertSame(['0001_create_entries'], PluginData::appliedMigrations('ledger'));
        self::assertStringStartsWith($this->workDirectory . '/store/ledger/', (string) Plugin::find('ledger')?->getStorePath());
        $answer = $this->sync->sync($this->request([$mod]));
        self::assertSame([], $answer['need']);
        self::assertSame('enabled', $answer['status']->ledger['state']);
    }

    public function testAnPluginMissingFromTheGameIsDisabledWithItsDataAndComesBack(): void
    {
        $mod = $this->modCopy('1.0.0');
        $this->deliver($mod);

        $this->sync->sync($this->request([]));

        $row = Plugin::find('ledger');
        self::assertSame(PluginState::Disabled->value, $row?->getState());
        self::assertSame('absent', $row?->getStateReason());
        self::assertSame(1, (int) $this->schema?->connection->fetchOne('SELECT COUNT(*) FROM plugin_ledger.entries'));
        self::assertSame('enabled', $this->sync->sync($this->request([$mod]))['status']->ledger['state']);
    }

    public function testSyncNeverSwitchesBackOnWhatTheUserOrChimSwitchedOff(): void
    {
        $this->deliver($this->modCopy('1.0.0'));
        $this->manager->disable('ledger');

        $status = $this->deliver($this->modCopy('1.1.0'));

        self::assertSame('user_disabled', $status['state']);
        self::assertSame('1.1.0', Plugin::find('ledger')?->getVersion());

        $this->manager->enable('ledger');
        for ($failure = 0; $failure < PluginManager::MAX_FAILURES; $failure++) {
            $this->manager->record('ledger', 'broken');
        }
        $answer = $this->sync->sync($this->request([$this->modCopy('1.1.0')]));
        self::assertSame([], $answer['need']);
        self::assertSame(['state' => 'failed', 'reason' => 'auto_disabled'], array_intersect_key(
            $answer['status']->ledger,
            ['state' => 0, 'reason' => 0]
        ));
    }

    public function testADowngradeWithoutTheUndoFileIsRefusedAndKeepsTheData(): void
    {
        $this->deliver($this->modCopy('1.1.0'));

        $status = $this->deliver($this->modCopy('1.0.0'));

        self::assertSame(['state' => 'incompatible', 'reason' => 'cannot_downgrade'], array_intersect_key($status, ['state' => 0, 'reason' => 0]));
        self::assertSame(['0001_create_entries', '0002_add_seen'], PluginData::appliedMigrations('ledger'));
        self::assertSame('1.1.0', Plugin::find('ledger')?->getVersion());
        // The newer copy keeps running, and the refused folder is not asked for again.
        self::assertSame(PluginState::Enabled->value, Plugin::find('ledger')?->getState());
        $again = $this->sync->sync($this->request([$this->modCopy('1.0.0')]));
        self::assertSame([], $again['need']);
        self::assertSame('cannot_downgrade', $again['status']->ledger['reason']);
        // Back on the installed folder, the refusal and its error are forgotten.
        self::assertSame('enabled', $this->sync->sync($this->request([$this->modCopy('1.1.0')]))['status']->ledger['state']);
        self::assertNull(Plugin::find('ledger')?->getLastError());
        self::assertNull($this->manager->problems()->find('ledger'));
    }

    public function testProblemsTheGameFindsAreSavedAndForgottenWhenTheFolderIsFine(): void
    {
        $request = $this->request([$this->modCopy('1.0.0')]);
        $request['plugins'][0] = ['id' => 'ledger', 'version' => '1.0.0', 'folder_hash' => '', 'missing' => [], 'error' => 'bad_manifest'];
        $this->sync->sync($request);
        self::assertSame('bad_manifest', $this->manager->problems()->gameProblems()[0]['reason'] ?? null);

        $saved = $this->sync->reportProblem(['type' => 'plugins.problem', 'sync' => 1, 'id' => 'ledger', 'version' => '1.0.0', 'reason' => 'upload_failed']);
        self::assertSame('failed', $saved['status']['state']);
        self::assertSame('upload_failed', $this->manager->problems()->gameProblems()[0]['reason'] ?? null);

        $this->deliver($this->modCopy('1.0.0'));
        self::assertSame([], $this->manager->problems()->gameProblems());
    }

    public function testAPluginForAnotherGameAndASyncFromAnotherGameAreRefused(): void
    {
        $mod = $this->modCopy('1.2.0');
        $manifest = json_decode((string) file_get_contents($mod . '/plugin.json'), true);
        $manifest['games'] = ['fallout4'];
        file_put_contents($mod . '/plugin.json', json_encode($manifest));

        $status = $this->deliver($mod);

        self::assertSame(['state' => 'incompatible', 'reason' => 'wrong_game'], array_intersect_key($status, ['state' => 0, 'reason' => 0]));
        $request = $this->request([]) + ['game' => 'fallout4', 'host' => 'synth'];
        try {
            $this->sync->sync($request);
            self::fail('A sync from a game this chim does not serve should be refused.');
        } catch (PluginSyncException $exception) {
            self::assertSame([409, 'wrong_game'], [$exception->status, $exception->error]);
        }
        self::assertSame([], $this->sync->sync($this->request([]) + ['game' => 'skyrim', 'host' => 'chim'])['need']);
    }

    public function testAnAssistantDraftChecksRunsInPlaceOutlivesASyncAndExports(): void
    {
        $drafts = new PluginDrafts($this->manager);
        $drafts->create('ledger', 'Ledger', 'Guards remark on stolen goods.');
        $drafts->put('ledger', 'assets/lore.json', (string) json_encode(['articles' => [[
            'topic' => 'stolen_goods', 'basic_text' => 'Guards notice stolen goods.', 'basic_tags' => 'guards',
            'advanced_text' => '', 'advanced_tags' => '',
        ]]]));
        $drafts->put('ledger', 'assets/actions.json', (string) json_encode(['actions' => [[
            'id' => 'remark', 'description' => 'Remark on stolen goods the player carries.', 'script' => 'LedgerChim',
        ]]]));
        $manifest = json_decode((string) file_get_contents($this->workDirectory . '/store/drafts/ledger/plugin.json'), true);
        $manifest['content'] = ['lore' => 'assets/lore.json', 'actions' => 'assets/missing.json'];
        $put = $drafts->put('ledger', 'plugin.json', (string) json_encode($manifest));
        self::assertNotSame([], $put['problems']);

        $manifest['content']['actions'] = 'assets/actions.json';
        self::assertSame([], $drafts->put('ledger', 'plugin.json', (string) json_encode($manifest))['problems']);
        self::assertSame('enabled', $drafts->enable('ledger')['state']);
        self::assertSame(PluginManager::SOURCE_STUDIO, Plugin::find('ledger')?->getSource());

        // The game's own copy waits while the draft runs.
        $answer = $this->sync->sync($this->request([$this->modCopy('1.0.0')]));
        self::assertSame([], $answer['need']);
        self::assertSame(PluginManager::SOURCE_STUDIO, $answer['status']->ledger['source']);

        $zip = new \ZipArchive();
        $file = $drafts->export('ledger');
        self::assertTrue($zip->open($file));
        $names = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = $zip->getNameIndex($index);
        }
        $zip->close();
        unlink($file);
        sort($names);
        self::assertSame(['CHIM/Plugins/ledger/assets/actions.json', 'CHIM/Plugins/ledger/assets/lore.json', 'CHIM/Plugins/ledger/plugin.json'], $names);

        $drafts->delete('ledger');
        self::assertNull(Plugin::find('ledger'));
        self::assertSame([], $drafts->all());
    }

    public function testTheAssistantsScriptsAndTriggersBecomeADraftWithTheScriptsTheyNeed(): void
    {
        $db = Database::getEntityManager()->getConnection();
        $playthrough = '5c0a2e8e-0000-4000-8000-000000000001';
        $db->executeStatement('INSERT INTO core_playthrough (playthrough_id, active, created_at, updated_at) VALUES (?, true, NOW(), NOW())', [$playthrough]);
        $program = (string) json_encode([['type' => 'wait', 'seconds' => 1]]);
        $defs = [];
        foreach (['tavern brawl', 'brawl aftermath'] as $name) {
            $defs[$name] = (string) $db->fetchOne("INSERT INTO core_npc_script_def (def_id, name, description, program) VALUES (gen_random_uuid(), ?, '', ?) RETURNING def_id",
                [$name, $program]);
        }
        $trigger = static fn (string $script, string $event, array $filter): string => (string) $db->fetchOne(
            'INSERT INTO core_npc_script_trigger (trigger_id, playthrough_id, def_id, event, filter) VALUES (gen_random_uuid(), ?, ?, ?, ?) RETURNING trigger_id',
            [$playthrough, $defs[$script], $event, json_encode((object) $filter)]
        );
        $chain = $trigger('brawl aftermath', 'script_finished', ['script' => 'tavern brawl', 'status' => 'completed']);
        $start = $trigger('tavern brawl', 'event', ['type' => 'location']);
        $bell = $trigger('tavern brawl', 'event', ['type' => 'plugin.brawl.bell_rung']);
        $drafts = new PluginDrafts($this->manager);
        $drafts->create('brawl', 'Brawl', 'A tavern brawl and its aftermath.');

        try {
            $drafts->fromLibrary('brawl', [], [$chain], false);
            self::fail('A trigger whose scripts are left out is refused without include_dependencies.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('include_dependencies', $error->getMessage());
        }
        $copied = $drafts->fromLibrary('brawl', [], [$chain, $start, $bell]);
        self::assertSame([], $copied['problems']);
        self::assertSame(['brawl aftermath', 'tavern brawl'], $copied['added_dependencies']);
        // A second copy adds no trigger twice.
        self::assertSame([], $drafts->fromLibrary('brawl', ['tavern brawl'], [$start])['problems']);
        $folder = $this->workDirectory . '/store/drafts/brawl';
        self::assertCount(3, json_decode((string) file_get_contents($folder . '/assets/triggers.json'), true)['triggers']);
        $manifest = json_decode((string) file_get_contents($folder . '/plugin.json'), true);
        $manifest['event_types'] = ['bell_rung' => ['description' => 'The tavern bell rang.']];
        self::assertSame([], $drafts->put('brawl', 'plugin.json', (string) json_encode($manifest))['problems']);

        // A process host built before the enable still lets the plugin's trigger on its own event type in.
        PluginHost::setShared(new PluginHost($this->manager->loadRegistry(), $this->workDirectory . '/plugins', $this->manager));
        try {
            self::assertSame('enabled', $drafts->enable('brawl')['state']);
        } finally {
            PluginHost::setShared(null);
        }
        self::assertEqualsCanonicalizing(['brawl.brawl aftermath', 'brawl.tavern brawl'],
            $db->fetchFirstColumn("SELECT name FROM core_npc_script_def WHERE plugin_id = 'brawl'"));
        self::assertEqualsCanonicalizing(['script_finished', 'event', 'event'],
            $db->fetchFirstColumn("SELECT event FROM core_npc_script_trigger WHERE plugin_id = 'brawl' AND playthrough_id = ?", [$playthrough]));
        $zip = new \ZipArchive();
        $file = $drafts->export('brawl');
        self::assertTrue($zip->open($file));
        self::assertNotFalse($zip->locateName('CHIM/Plugins/brawl/assets/scripts.json'));
        self::assertNotFalse($zip->locateName('CHIM/Plugins/brawl/assets/triggers.json'));
        $zip->close();
        unlink($file);
        // And back: the draft's script overwrites the assistant's own copy only with replace.
        self::assertTrue($drafts->toLibrary('brawl', ['tavern brawl'], true)['saved'][0]['replaced']);
    }

    public function testTheAutomationsPageAddsAStarterAndEditsOnlyThePlayersTriggers(): void
    {
        $db = Database::getEntityManager()->getConnection();
        $playthrough = '5c0a2e8e-0000-4000-8000-000000000002';
        $db->executeStatement('INSERT INTO core_playthrough (playthrough_id, active, created_at, updated_at) VALUES (?, true, NOW(), NOW())', [$playthrough]);
        $triggers = new NpcScriptTriggers($db);
        $starters = new NpcScriptStarters($db, $triggers);

        try {
            $starters->add('battle-cry', ['who' => ' ']);
            self::fail('A template names no NPC of its own.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('Fill in Follower.', $error->getMessage());
        }
        $added = $starters->add('nightfall', []);
        self::assertFalse($added['reused']);
        // Adding it again reuses the same saved script for a second trigger.
        self::assertTrue($starters->add('nightfall', [])['reused']);
        $edited = $triggers->edit($added['trigger_id'], null, true, 30);
        self::assertSame([true, 30], [$edited['once'], $edited['cooldown_minutes']]);
        // npc_trigger edit may also change the filter, checked as add checks it; the trigger stays the player's own.
        self::assertStringContainsString('22:00', $triggers->edit($added['trigger_id'], null, null, null, ['hour' => 22])['when']);
        $row = array_column($triggers->overview($playthrough), null, 'trigger_id')[$added['trigger_id']];
        self::assertSame([22, true, 30, 'player'], [$row['filter']['hour'], $row['once'], $row['cooldown_minutes'], $row['added_by']]);
        foreach ([[['who' => 'Hulda'], null, 'no such parameter', null], [null, -5, 'cooldown_minutes', null], [null, null, 'hour', ['hour' => 30]]] as [$args, $cooldown, $message, $filter]) {
            try {
                $triggers->edit($added['trigger_id'], $args, null, $cooldown, $filter);
                self::fail("Refused: {$message}");
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString($message, $error->getMessage());
            }
        }
        // A firing whose script row is gone has no outcome.
        $db->executeStatement('UPDATE core_npc_script_trigger SET history = ? WHERE trigger_id = ?',
            [json_encode([['gamets' => 1, 'started' => true, 'what' => '21:00', 'script_id' => '5c0a2e8e-0000-4000-8000-000000000009']]), $added['trigger_id']]);
        $history = array_column($triggers->overview($playthrough), 'history', 'trigger_id')[$added['trigger_id']];
        self::assertNull($history[0]['outcome']);
        $db->executeStatement("UPDATE core_npc_script_trigger SET plugin_id = 'ledger' WHERE trigger_id = ?", [$added['trigger_id']]);
        $this->expectExceptionMessage('only be switched on or off');
        $triggers->edit($added['trigger_id'], null, false, null);
    }

    public function testAutomationsHaveNoCountLimitAndATypeOfPlaceAndARoleNeedNoNames(): void
    {
        $db = Database::getEntityManager()->getConnection();
        $playthrough = '5c0a2e8e-0000-4000-8000-000000000003';
        $db->executeStatement('INSERT INTO core_playthrough (playthrough_id, active, created_at, updated_at) VALUES (?, true, NOW(), NOW())', [$playthrough]);
        $triggers = new NpcScriptTriggers($db);
        // The innkeeper template: any inn, and the innkeeper near the player when it fires.
        $added = (new NpcScriptStarters($db, $triggers))->add('inn-welcome', []);
        $row = array_column($triggers->overview($playthrough), null, 'trigger_id')[$added['trigger_id']];
        self::assertSame([['place_type' => 'Inn'], ['who' => ['role' => 'innkeeper']]], [$row['filter'], $row['args']]);
        try {
            $triggers->add('enter', ['place_type' => 'Moon base'], "Innkeeper's welcome", null, false, 0);
            self::fail('A type no place carries is refused.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('Locations page knows', $error->getMessage());
        }
        // Past the old limit of 20 triggers and past one list page, the player and a plugin can still add more.
        $def = (string) $db->fetchOne('SELECT def_id FROM core_npc_script_def WHERE name = ?', ["Innkeeper's welcome"]);
        for ($count = 1; $count <= NpcScriptTriggers::LIST_PAGE; $count++) {
            $db->executeStatement("INSERT INTO core_npc_script_trigger (trigger_id, playthrough_id, def_id, event, filter) VALUES (gen_random_uuid(), ?, ?, 'time', ?)",
                [$playthrough, $def, json_encode(['hour' => $count % 24, 'minute' => 0])]);
        }
        $automations = new Automations('ledger');
        self::assertSame('ledger.nap', $automations->saveScript('nap', 'A short wait.', [], [['type' => 'wait', 'seconds' => 1]]));
        $own = $automations->addTrigger('time', ['hour' => 6], 'nap');
        self::assertSame([[$own['trigger_id'], true]], array_map(static fn (array $item): array => [$item['trigger_id'], $item['runtime']], $automations->triggers()));
        $page = $triggers->list();
        self::assertSame([NpcScriptTriggers::LIST_PAGE, NpcScriptTriggers::LIST_PAGE + 2, true], [count($page['triggers']), $page['total'], $page['more']]);
        $more = $triggers->add('time', ['hour' => 7], "Innkeeper's welcome", null, false, 0);
        self::assertSame('active', array_column($triggers->overview($playthrough), 'status', 'trigger_id')[$more['trigger_id']]);
        // A sync keeps what the plugin made at run time, though it ships neither.
        PluginScripts::sync(['ledger' => ['scripts' => [], 'triggers' => []]]);
        self::assertSame(1, (int) $db->fetchOne("SELECT count(*) FROM core_npc_script_trigger WHERE plugin_id = 'ledger'"));
        self::assertTrue($automations->removeTrigger($own['trigger_id']));
        self::assertTrue($automations->deleteScript('nap'));
        self::assertFalse($automations->deleteScript('nap'));
    }

    /**
     * Copies the ledger fixture as the game's folder at a version; 1.0.0 lacks the second migration.
     */
    private function modCopy(string $version): string
    {
        $folder = $this->workDirectory . '/game-' . $version . '/ledger';
        if (is_dir($folder)) {
            return $folder;
        }
        mkdir($folder . '/migrations', 0775, true);
        mkdir($folder . '/src', 0775, true);
        foreach (['plugin.json', 'src/LedgerPlugin.php', 'migrations/0001_create_entries.sql',
            'migrations/0001_create_entries.down.sql', 'migrations/0002_add_seen.sql'] as $path) {
            copy(self::LEDGER . '/' . $path, $folder . '/' . $path);
        }
        if ($version === '1.0.0') {
            unlink($folder . '/migrations/0002_add_seen.sql');
        }
        file_put_contents($folder . '/plugin.json', str_replace('"1.0.0"', "\"{$version}\"", (string) file_get_contents($folder . '/plugin.json')));

        return $folder;
    }

    /**
     * Plays the game's side for one folder: sync, file list, the files chim asks for, install. Returns the install status.
     *
     * @return array<string, mixed>
     */
    private function deliver(string $folder): array
    {
        $described = PluginSync::describeFolder($folder);
        $answer = $this->sync->sync($this->request([$folder]));
        if (!in_array('ledger', $answer['need'], true)) {
            return $answer['status']->ledger;
        }
        $hash = $described['folder_hash'];
        $upload = $this->sync->upload('ledger', $hash, PluginSync::LIST_PATH, 0, $described['list']);
        foreach ($upload['need_files'] as $path) {
            self::assertTrue($this->sync->upload('ledger', $hash, $path, 0, (string) file_get_contents($folder . '/' . $path))['complete']);
        }

        return $this->sync->install('ledger', $hash)['status'];
    }

    /**
     * Builds the game's sync request for some ledger folders (at most one).
     *
     * @param list<string> $folders
     * @return array<string, mixed>
     */
    private function request(array $folders): array
    {
        $plugins = [];
        foreach ($folders as $folder) {
            $described = PluginSync::describeFolder($folder);
            $manifest = json_decode((string) file_get_contents($folder . '/plugin.json'), true);
            $plugins[] = [
                'id' => 'ledger',
                'version' => $manifest['version'],
                'folder_hash' => $described['folder_hash'],
                'files' => $described['files'],
                'size' => $described['size'],
                'missing' => [],
                'error' => null,
            ];
        }

        return ['type' => 'plugins.sync', 'sync' => 1, 'dll' => 'test', 'profile_name' => '', 'plugins' => $plugins];
    }
}
