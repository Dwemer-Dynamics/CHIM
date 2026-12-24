<?php

declare(strict_types=1);

namespace Chim\Tests\Plugins;

use Chim\Managers\PluginManager\Api\PluginDatabase;
use Chim\Managers\PluginManager\Api\PluginWebRequest;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\PluginManager;
use Chim\Managers\PluginManager\PluginScaffold;
use Chim\Managers\PluginManager\PluginWebFolder;
use Chim\Testing\PluginTestCase;
use Chim\Workers\WorkerReport;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Writes a skeleton with every --with part and runs each of its handlers through PluginTestCase, without a database.
 */
final class PluginScaffoldTest extends PluginTestCase
{
    private string $folder = '';

    protected function tearDown(): void
    {
        PluginManager::removeTree($this->folder);
        parent::tearDown();
    }

    public function testEverySkeletonPartLoadsAndRuns(): void
    {
        $this->folder = sys_get_temp_dir() . '/chim-scaffold-' . bin2hex(random_bytes(4));
        mkdir($this->folder);
        $scaffold = new PluginScaffold('scaffold-probe', ['section', 'action', 'page', 'npc_tab', 'worker', 'papyrus']);
        $files = $scaffold->write($this->folder);
        self::assertSame(PluginScaffold::PARTS, $scaffold->parts(), 'papyrus brings the event part along');
        self::assertContains('Scripts/Source/ScaffoldProbeChim.psc', $files);
        self::assertContains('build.ps1', $files);

        $executed = [];
        $database = $this->createStub(PluginDatabase::class);
        $database->method('table')->willReturnCallback(static fn (string $name): string => 'plugin_scaffold_probe_' . $name);
        $database->method('fetchAll')->willReturn([['playthrough_id' => self::PLAYTHROUGH_ID, 'gamets' => 5, 'note' => 'a raven']]);
        $database->method('execute')->willReturnCallback(static function (string $sql) use (&$executed): int {
            $executed[] = strtok($sql, ' ');
            return 1;
        });
        $this->useService('database', $database);
        $this->loadPlugin($this->folder . '/scaffold-probe/' . $scaffold->pluginPath(), ['prompt_line' => 'Ravens gather.']);

        $sections = $this->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, $this->contextSections());
        $section = array_values(array_filter($sections->pluginSections(), static fn (array $entry): bool => $entry['name'] === 'scaffold_probe'));
        self::assertSame(['Ravens gather.', 'Noticed: a raven'], $section[0]['lines']);

        $this->deliver(Hooks::GAME_EVENT_RECORDED, $this->gameEventRecorded('plugin.scaffold-probe.noticed', ['text' => 'Lydia noticed a raven.']));
        $this->notify(Hooks::SAVE_LOADED, $this->saveLoaded());
        self::assertSame(['INSERT', 'DELETE'], $executed);

        $action = new \ScaffoldProbe\ScaffoldProbeAction($this->context());
        self::assertSame(['uses' => 1], $action->execute($this->actionCall('ScaffoldProbeAction'))->data);
        self::assertSame(1, $this->context()->globalStore()->get('uses'));
        $done = $this->filter(Hooks::PLUGIN_ACTION_COMPLETED, $this->actionCompleted('ScaffoldProbeAction'));
        self::assertNotNull($done->followUpInstruction);

        // One page served from web/, and no permissions or provides lists.
        $manifest = json_decode((string) file_get_contents($this->folder . '/scaffold-probe/' . $scaffold->pluginPath() . '/plugin.json'), true);
        self::assertSame('web/index.php', $manifest['page']['url']);
        self::assertArrayNotHasKey('permissions', $manifest);
        self::assertArrayNotHasKey('provides', $manifest);
        self::assertArrayNotHasKey('include_noticed', $manifest['settings'], 'chim derives the event switch.');
        self::assertSame(200, $this->route('GET', 'notes')?->status);
        // The npc_tab part: its tab saves a note per NPC through its own routes, into the plugin's NPC data.
        self::assertSame('web/npc.php', $manifest['npc_tab']['url']);
        self::assertSame(200, $this->route('PUT', 'npc/7', '{"note": "Owes me a mead."}')?->status);
        self::assertSame(['note' => 'Owes me a mead.'], $this->route('GET', 'npc/7')?->body);
        self::assertSame(400, $this->route('PUT', 'npc/7', '{"note": 5}')?->status);
        self::assertSame(WorkerReport::DONE, $this->runWorker('scaffold-probe-tidy')->status());
        self::assertSame([], $this->failures());

        // The page part: its PHP page keeps a form POST in globalStore() and shows it with the installed version.
        $pluginFolder = $this->folder . '/scaffold-probe/' . $scaffold->pluginPath();
        $web = PluginWebFolder::open($pluginFolder, 'web');
        self::assertNotNull($web);
        self::assertNull($web->resolve('../plugin.json'), 'a path cannot leave the web folder');
        self::assertNull($web->resolve('missing.php'));
        $index = $web->resolve('');
        self::assertSame('index.php', $index['path'] ?? null);
        $run = function (string $method) use ($web, $index): string {
            $request = (new ServerRequestFactory())->createServerRequest($method, '/ui/plugin/scaffold-probe/web/');
            $page = new PluginWebRequest('scaffold-probe', 'Scaffold Probe', '0.1.0', 'index.php', null, $request,
                '/ui/plugin/scaffold-probe/web/', '/api/v1/plugin/scaffold-probe/', '/ui/plugin/scaffold-probe/assets/', '/ui',
                $this->context(), static fn (): string => '<nav>bar</nav>');
            return (string) $web->runPhp($index['file'], $page, $this->context(), (new ResponseFactory())->createResponse())->getBody();
        };
        $_POST = ['message' => 'Ravens <gather>'];
        $run('POST');
        $_POST = [];
        self::assertSame('Ravens <gather>', $this->context()->globalStore()->get('message'));
        $html = $run('GET');
        self::assertStringContainsString('Installed version 0.1.0', $html);
        self::assertStringContainsString('Ravens &lt;gather&gt;', $html);
        self::assertStringContainsString('a raven', $html);
        self::assertStringNotContainsString('<html', $html, 'A shell page prints a fragment, not a whole document.');
    }

    /**
     * A section-only skeleton is a manifest and an entry class: no notes table, save.loaded cleanup or page.
     */
    public function testASectionOnlySkeletonHasNoStorage(): void
    {
        $this->folder = sys_get_temp_dir() . '/chim-scaffold-' . bin2hex(random_bytes(4));
        mkdir($this->folder);
        $scaffold = new PluginScaffold('quiet-probe', ['section']);
        $files = $scaffold->write($this->folder);
        $server = $scaffold->pluginPath();

        self::assertSame(['README.md', 'assets/cover.png', 'plugin.json', 'src/QuietProbePlugin.php'], array_values(array_map(
            static fn (string $path): string => substr($path, strlen($server) + 1),
            array_filter($files, static fn (string $path): bool => str_starts_with($path, $server . '/'))
        )));
        $this->loadPlugin($this->folder . '/quiet-probe/' . $server, ['prompt_line' => 'It is quiet.']);
        $sections = $this->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, $this->contextSections());
        $section = array_values(array_filter($sections->pluginSections(), static fn (array $entry): bool => $entry['name'] === 'quiet_probe'));
        self::assertSame(['It is quiet.'], $section[0]['lines']);
        self::assertSame([], $this->failures());
    }
}
