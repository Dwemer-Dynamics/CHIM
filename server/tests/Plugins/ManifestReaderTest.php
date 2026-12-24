<?php

declare(strict_types=1);

namespace Chim\Tests\Plugins;

use Chim\Drivers\Stt\OpenMicRateLimit;
use Chim\Managers\PluginManager\InvalidManifestException;
use Chim\Managers\PluginManager\ManifestReader;
use Chim\Managers\PluginManager\PluginAsks;
use Chim\Managers\PluginManager\PluginPromptFragments;
use PHPUnit\Framework\TestCase;

final class ManifestReaderTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/Fixtures/plugins';

    public function testValidManifestIsRead(): void
    {
        $manifest = (new ManifestReader())->read(self::FIXTURES . '/alpha');

        self::assertSame('alpha', $manifest->id);
        self::assertSame('1.0.0', $manifest->version);
        self::assertSame(['tts.text', 'save.created'], $manifest->hooks);
        self::assertSame(['suffix' => ' alpha'], $manifest->defaultSettings());
        self::assertSame(realpath(self::FIXTURES . '/alpha/src'), $manifest->autoload['ExtFixtures\\Alpha\\']);
        self::assertNull($manifest->incompatibility('1.0.0', '8.3.6'));
        self::assertNotNull($manifest->incompatibility('2.0.0', '8.3.6'));
        self::assertNotNull($manifest->incompatibility('1.0.0', '8.2.0'));
        self::assertNull($manifest->page);
    }

    public function testEveryProblemIsReportedTogether(): void
    {
        try {
            (new ManifestReader())->read(self::FIXTURES . '/bad-manifest');
            self::fail('The manifest should have been refused.');
        } catch (InvalidManifestException $exception) {
            $problems = implode("\n", $exception->problems);
            self::assertStringContainsString('Unknown field "colour"', $problems);
            self::assertStringContainsString('"id" must be lowercase', $problems);
            self::assertStringContainsString('"name" is required', $problems);
            self::assertStringContainsString('"version" must be a SemVer version', $problems);
            self::assertStringContainsString('"entry" must be a fully qualified class name', $problems);
            self::assertStringContainsString('reserved for chim', $problems);
            self::assertStringContainsString('"dialogue.made.up", which is not a hook', $problems);
            self::assertStringContainsString('Setting "limit" has a default that is not a integer', $problems);
            // The plugin API has no "provides", "permissions", "pages" or per-NPC settings.
            self::assertStringContainsString('Unknown field "provides"', $problems);
            self::assertStringContainsString('Unknown field "pages"', $problems);
            self::assertStringContainsString('Setting "mood" has unknown field "per_profile"', $problems);
            self::assertStringContainsString('"page" needs a "title"', $problems);
            self::assertStringContainsString('"page" needs a "url" inside the plugin\'s web/ folder', $problems);
            self::assertStringContainsString('"page" must give "frame" as shell or none', $problems);
            self::assertStringContainsString('"npc_tab" needs a "title" of 1 to 30 characters', $problems);
            self::assertStringContainsString('"npc_tab" needs a "url" inside the plugin\'s web/ folder', $problems);
            self::assertStringContainsString('"requires.game_api_level" must be a whole number', $problems);
            self::assertStringContainsString('"game_events" lists "weather"', $problems);
            self::assertStringNotContainsString('lists "memory"', $problems);
            self::assertStringContainsString('"games" lists "morrowind"', $problems);
        }
    }

    public function testIdMustMatchTheFolder(): void
    {
        $directory = sys_get_temp_dir() . '/chim-manifest-' . bin2hex(random_bytes(4)) . '/other-name';
        mkdir($directory . '/src', 0777, true);
        copy(self::FIXTURES . '/alpha/plugin.json', $directory . '/plugin.json');

        try {
            (new ManifestReader())->read($directory);
            self::fail('The manifest should have been refused.');
        } catch (InvalidManifestException $exception) {
            self::assertStringContainsString('the folder is "other-name"', implode(' ', $exception->problems));
        } finally {
            unlink($directory . '/plugin.json');
            rmdir($directory . '/src');
            rmdir($directory);
            rmdir(dirname($directory));
        }
    }

    public function testOfferedNamesComeFromTheirObjectsAndEventSwitchesAreDerived(): void
    {
        // The actions, workers and event types are named by their objects, and chim adds a
        // missing include_<event> switch itself.
        $directory = sys_get_temp_dir() . '/chim-manifest-' . bin2hex(random_bytes(4)) . '/omens';
        mkdir($directory . '/src', 0777, true);
        $data = json_decode((string) file_get_contents(self::FIXTURES . '/omens/plugin.json'), true);
        unset($data['settings']['include_omen_noted']);
        $data['actions'] = ['ReadOmen' => ['cooldown_seconds' => 5, 'confirmation' => 'ask']];
        $data['workers'] = ['omens-tidy' => ['interval_seconds' => 60]];
        // "script_extender" is not a plugin id.
        $data['requires'] = ['game_api_level' => 0, 'script_extender' => ['OmenWatch']];
        file_put_contents($directory . '/plugin.json', json_encode($data));

        try {
            $manifest = (new ManifestReader())->read($directory);
            self::assertSame(['omen_seen', 'omen_noted'], $manifest->provides['context_event_types']);
            self::assertSame(['ReadOmen'], $manifest->provides['actions']);
            self::assertSame(['omens-tidy'], $manifest->provides['workers']);
            self::assertSame(['type' => 'boolean', 'default' => true], array_intersect_key(
                $manifest->settings['include_omen_noted'],
                ['type' => true, 'default' => true]
            ));
            self::assertSame(0, $manifest->gameApiLevel);
            self::assertSame([], $manifest->requires);
            // Confirmation "ask" is kept, and a manifest without "games" is for Skyrim.
            self::assertSame('ask', $manifest->actions['ReadOmen']['confirmation']);
            self::assertSame(['skyrim'], $manifest->games);
        } finally {
            unlink($directory . '/plugin.json');
            rmdir($directory . '/src');
            rmdir($directory);
            rmdir(dirname($directory));
        }
    }

    public function testAsksAreCheckedAndAnsweredWithoutAModelForBadCalls(): void
    {
        // content.asks needs no PHP; a broken ask refuses the manifest, and bad calls never reach a model.
        $directory = sys_get_temp_dir() . '/chim-manifest-' . bin2hex(random_bytes(4)) . '/asker';
        mkdir($directory . '/assets', 0777, true);
        file_put_contents($directory . '/assets/worthy.md', "Is {{priest}} pleased?\n");
        $manifest = ['id' => 'asker', 'name' => 'Asker', 'version' => '1.0.0', 'api' => '^1.0',
            'settings' => ['model' => ['type' => 'llm_connector', 'default' => 0, 'label' => 'Model']],
            'content' => ['asks' => 'assets/asks.json']];
        file_put_contents($directory . '/plugin.json', json_encode($manifest));
        $asks = ['asks' => [
            ['name' => 'worthy', 'kind' => 'decide', 'prompt' => 'assets/worthy.md'],
            ['name' => 'bless', 'kind' => 'talk', 'prompt' => 'assets/worthy.md', 'connector' => 'model', 'max_words' => 20],
        ]];
        file_put_contents($directory . '/assets/asks.json', json_encode($asks));

        try {
            $read = (new ManifestReader())->read($directory);
            self::assertSame('assets/asks.json', $read->content['asks']);
            $problems = [];
            $checked = PluginAsks::read($directory . '/assets/asks.json', 'asks', $directory, $read->settings, $problems);
            self::assertSame(['yes', 'no'], $checked['worthy']['options']);
            self::assertSame('no', $checked['worthy']['fallback']);

            $plugin = ['settings' => ['model' => 0], 'asks' => $checked];
            $limit = new OpenMicRateLimit($directory . '/rate.json');
            self::assertSame(404, PluginAsks::answer('asker', $plugin, 'missing', [], $limit)->status);
            self::assertSame(['error' => 'missing_arg'], PluginAsks::answer('asker', $plugin, 'worthy', [], $limit)->body);
            self::assertSame(['error' => 'bad_args'], PluginAsks::answer('asker', $plugin, 'worthy', ['priest' => ['x']], $limit)->body);

            $asks['asks'][] = ['name' => 'worthy', 'kind' => 'talk', 'prompt' => 'assets/none.md', 'connector' => 'suffix'];
            file_put_contents($directory . '/assets/asks.json', json_encode($asks));
            try {
                (new ManifestReader())->read($directory);
                self::fail('A broken ask must refuse the manifest.');
            } catch (InvalidManifestException $exception) {
                self::assertStringContainsString('name worthy is listed twice', $exception->getMessage());
            }
        } finally {
            array_map('unlink', glob($directory . '/assets/*') ?: []);
            array_map('unlink', glob($directory . '/*.json') ?: []);
            rmdir($directory . '/assets');
            rmdir($directory);
            rmdir(dirname($directory));
        }
    }

    public function testPromptFragmentsAreReadAndCheckedWithTheirRules(): void
    {
        // A content-only plugin ships Markdown prompt sections with content action rules as their "when".
        $directory = sys_get_temp_dir() . '/chim-manifest-' . bin2hex(random_bytes(4)) . '/shrine-blessings';
        mkdir($directory . '/assets', 0777, true);
        file_put_contents($directory . '/plugin.json', json_encode(['id' => 'shrine-blessings', 'name' => 'Shrine blessings',
            'version' => '1.0.0', 'api' => '^1.0', 'content' => ['prompt_fragments' => 'assets/fragments.json']]));
        file_put_contents($directory . '/assets/shrine.md', "{{npc}} knows the shrines of {{location}}.\n");
        $fragments = ['fragments' => [['id' => 'shrine_lore', 'anchor' => 'world', 'file' => 'assets/shrine.md',
            'when' => ['hours_from' => 6, 'hours_to' => 20, 'allow_locations' => ['Temple']]]]];

        try {
            file_put_contents($directory . '/assets/fragments.json', json_encode($fragments));
            $manifest = (new ManifestReader())->read($directory);
            self::assertSame('assets/fragments.json', $manifest->content['prompt_fragments']);
            $problems = [];
            self::assertSame([['id' => 'shrine_lore', 'anchor' => 'world', 'text' => '{{npc}} knows the shrines of {{location}}.',
                'when' => ['allow_locations' => ['Temple'], 'hours_from' => 6, 'hours_to' => 20],
                'kinds' => null]],
                PluginPromptFragments::read($directory, 'assets/fragments.json', 'x', 'shrine-blessings', $problems));
            self::assertSame('plugin_shrine_blessings__shrine_lore', PluginPromptFragments::templateId('shrine-blessings', 'shrine_lore'));

            file_put_contents($directory . '/assets/shrine.md', 'For {{guild}}.');
            $fragments['fragments'][0]['anchor'] = 'history';
            $fragments['fragments'][0]['when'] = ['cooldown_seconds' => 5];
            file_put_contents($directory . '/assets/fragments.json', json_encode($fragments));
            try {
                (new ManifestReader())->read($directory);
                self::fail('The manifest should have been refused.');
            } catch (InvalidManifestException $exception) {
                $problems = implode("\n", $exception->problems);
                self::assertStringContainsString('fragment 1: anchor must be one of world', $problems);
                self::assertStringContainsString('fragment 1: unknown placeholder {{guild}}', $problems);
                self::assertStringContainsString('fragment 1: when: policy field cooldown_seconds is not editable', $problems);
            }
        } finally {
            array_map('unlink', glob($directory . '/assets/*'));
            unlink($directory . '/plugin.json');
            rmdir($directory . '/assets');
            rmdir($directory);
            rmdir(dirname($directory));
        }
    }

    public function testScriptsAndTriggersAreCheckedWithTheScriptRules(): void
    {
        // Saved NPC scripts and their triggers, checked with the script checks; names stay unresolved here.
        $directory = sys_get_temp_dir() . '/chim-manifest-' . bin2hex(random_bytes(4)) . '/shrine-blessings';
        mkdir($directory . '/assets', 0777, true);
        file_put_contents($directory . '/plugin.json', json_encode(['id' => 'shrine-blessings', 'name' => 'Shrine blessings',
            'version' => '1.0.0', 'api' => '^1.0', 'content' => ['triggers' => 'assets/triggers.json', 'scripts' => 'assets/scripts.json']]));
        $scripts = ['scripts' => [['name' => 'bless', 'description' => 'A priest blesses the player.',
            'params' => [['name' => 'who', 'type' => 'actor', 'default' => 'Danica Pure-Spring']],
            'program' => [['type' => 'say', 'actor' => ['param' => 'who'], 'text' => 'Kynareth guide you.']]]]];
        $triggers = ['triggers' => [['script' => 'bless', 'event' => 'enter', 'filter' => ['place' => 'Temple of Kynareth'], 'once' => true]]];

        try {
            file_put_contents($directory . '/assets/scripts.json', json_encode($scripts));
            file_put_contents($directory . '/assets/triggers.json', json_encode($triggers));
            $manifest = (new ManifestReader())->read($directory);
            self::assertSame(['scripts' => 'assets/scripts.json', 'triggers' => 'assets/triggers.json'], $manifest->content);

            $scripts['scripts'][0]['program'][0]['text'] = '';
            $triggers['triggers'][] = ['script' => 'curse', 'event' => 'time', 'filter' => ['hour' => 25]];
            file_put_contents($directory . '/assets/scripts.json', json_encode($scripts));
            file_put_contents($directory . '/assets/triggers.json', json_encode($triggers));
            try {
                (new ManifestReader())->read($directory);
                self::fail('The manifest should have been refused.');
            } catch (InvalidManifestException $exception) {
                $problems = implode("\n", $exception->problems);
                self::assertStringContainsString('"content.scripts" scripts[0]: With the defaults: program[0]: text must be 1 to', $problems);
                self::assertStringContainsString('"content.triggers" triggers[0].script must name a script of this plugin', $problems);
                self::assertStringContainsString('"content.triggers" triggers[1].script must name a script', $problems);
            }
        } finally {
            array_map('unlink', glob($directory . '/assets/*'));
            unlink($directory . '/plugin.json');
            rmdir($directory . '/assets');
            rmdir($directory);
            rmdir(dirname($directory));
        }
    }

    public function testMissingManifestIsReported(): void
    {
        $this->expectException(InvalidManifestException::class);
        (new ManifestReader())->read(self::FIXTURES . '/does-not-exist');
    }
}
