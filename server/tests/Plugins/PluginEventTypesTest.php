<?php

/**
 * Tests the context event types a plugin declares: how the manifest is checked, how events are validated, and refusal when disabled.
 */
declare(strict_types=1);

namespace Chim\Tests\Plugins;

use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\EventTypeDefinition;
use Chim\Managers\ContextManager\EventTypeRegistry;
use Chim\Managers\PluginManager\PluginFailures;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\PluginManager\PluginRegistry;
use Chim\Managers\PluginManager\InvalidManifestException;
use Chim\Managers\PluginManager\ManifestReader;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PluginEventTypesTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/Fixtures/plugins';
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const SEEN = 'plugin.omens.omen_seen';

    private string $registryFile;

    /**
     * Picks a fresh file for the compiled registry.
     */
    protected function setUp(): void
    {
        $this->registryFile = sys_get_temp_dir() . '/chim-event-types-' . bin2hex(random_bytes(4)) . '.php';
    }

    /**
     * Removes the compiled registry.
     */
    protected function tearDown(): void
    {
        @unlink($this->registryFile);
    }

    /**
     * The declarations are read in a fixed shape and survive the compiled registry file.
     */
    public function testDeclaredTypesAreReadAndCompiled(): void
    {
        $manifest = (new ManifestReader())->read(self::FIXTURES . '/omens');

        self::assertSame(['omen_seen', 'omen_noted'], array_keys($manifest->eventTypes));
        self::assertSame(['witness'], $manifest->eventTypes['omen_seen']['roles']);
        self::assertSame(6, $manifest->eventTypes['omen_seen']['lifetime_hours']);
        self::assertTrue($manifest->eventTypes['omen_seen']['visible_to_npcs']);
        self::assertFalse($manifest->eventTypes['omen_noted']['visible_to_npcs']);
        self::assertSame(['omen', 'brightness', 'repeated'], array_keys($manifest->eventTypes['omen_seen']['fields']));

        $types = $this->host([])->eventTypes();
        self::assertSame([], $types);
        $types = $this->host(['omens' => ['include_omen_seen' => false]])->eventTypes();
        self::assertSame($manifest->eventTypes, $types['omens']['types']);
        self::assertFalse($types['omens']['settings']['include_omen_seen']);
    }

    /**
     * An enabled plugin's type is described in the registry and offered to prompts only when visible and switched on.
     */
    public function testRegistryDescribesPluginTypes(): void
    {
        $registry = $this->registry(['omens' => []]);
        $seen = $registry->find(self::SEEN);

        self::assertNotNull($seen);
        self::assertSame('omens', $seen->pluginId);
        self::assertSame(EventTypeDefinition::VISIBLE_PRESENT_OR_PARTY, $seen->visibleTo);
        self::assertSame('include_omen_seen', $seen->includeSwitch);
        self::assertSame(6.0, $seen->lifetimeHours);
        self::assertSame(['text', 'omen', 'brightness', 'repeated'], array_column($seen->fields, 'name'));
        self::assertSame(EventTypeDefinition::VISIBLE_NEVER, $registry->find('plugin.omens.omen_noted')->visibleTo);
        self::assertSame([self::SEEN], $registry->offeredPluginTypes());
        // The core types come first, in the enum's order, then the plugin types by name.
        $names = array_keys($registry->all());
        self::assertSame(['plugin.omens.omen_noted', self::SEEN], array_slice($names, -2));

        self::assertSame([], $this->registry(['omens' => ['include_omen_seen' => false]])->offeredPluginTypes());
    }

    /**
     * An event of the type validates against the declared fields and roles, and gets the type's lifetime.
     */
    public function testEventOfAnPluginTypeIsValidated(): void
    {
        $registry = $this->registry(['omens' => []]);
        $input = ContextEventInput::fromGameRequest($this->event(['text' => 'A comet crossed the sky.', 'omen' => 'comet', 'brightness' => 0.8]), $registry);

        self::assertSame(self::SEEN, $input->typeName);
        self::assertNull($input->eventType);
        self::assertSame(1000 + 6 * 416667, $input->expiresGamets());
        $own = ContextEventInput::fromGameRequest($this->event(['text' => 'A comet.', 'omen' => 'comet'], ['lifetime_hours' => 1]), $registry);
        self::assertSame(1000 + 416667, $own->expiresGamets());

        $refused = [
            'needs payload.text' => [['omen' => 'comet'], []],
            'needs payload.omen' => [['text' => 'Something.'], []],
            'must be one of: comet, eclipse, aurora' => [['text' => 'Something.', 'omen' => 'dragon'], []],
            'payload.brightness of a plugin.omens.omen_seen event must be a number' => [['text' => 'Something.', 'omen' => 'comet', 'brightness' => 'bright'], []],
            'has no payload field "colour"' => [['text' => 'Something.', 'omen' => 'comet', 'colour' => 'red'], []],
            'needs a character with the role witness' => [['text' => 'Something.', 'omen' => 'comet'], ['characters_present' => [['rid' => '00000014', 'role' => 'actor']]]],
            'lifetime_hours field must be a number above 0' => [['text' => 'Something.', 'omen' => 'comet'], ['lifetime_hours' => 0]],
        ];
        foreach ($refused as $message => [$payload, $extra]) {
            try {
                ContextEventInput::fromGameRequest($this->event($payload, $extra), $registry);
                self::fail("The event should have been refused: {$message}");
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    /**
     * Without the plugin enabled, its type is refused before anything is stored, and prompts are not offered it.
     */
    public function testTypeIsRefusedWhenThePluginIsDisabled(): void
    {
        $registry = $this->registry([]);

        try {
            ContextEventInput::fromGameRequest($this->event(['text' => 'A comet.', 'omen' => 'comet']), $registry);
            self::fail('The event should have been refused.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('The event type plugin.omens.omen_seen is not declared by an enabled plugin.', $exception->getMessage());
        }
        self::assertNull($registry->find(self::SEEN));
        self::assertSame([], $registry->offeredPluginTypes());
        // A name that is not of the plugin form is refused exactly as before, with the list of core types.
        $this->expectExceptionMessage('The event_type field must be one of: dialogue, ambient_dialogue');
        ContextEventInput::fromGameRequest($this->event([], ['event_type' => 'quest']), $registry);
    }

    /**
     * Bad declarations are all reported, and a switch the manifest declares must be a boolean.
     */
    public function testBadDeclarationsAreReported(): void
    {
        $directory = sys_get_temp_dir() . '/chim-event-types-' . bin2hex(random_bytes(4)) . '/omens';
        mkdir($directory . '/src', 0777, true);
        $manifest = json_decode((string) file_get_contents(self::FIXTURES . '/omens/plugin.json'), true);
        $manifest['settings']['include_omen_seen'] = ['type' => 'string', 'default' => 'yes'];
        $manifest['event_types']['omen_seen']['fields']['omen']['options'] = [];
        $manifest['event_types']['omen_seen']['fields']['text'] = ['type' => 'string'];
        $manifest['event_types']['omen_seen']['fields']['when'] = ['type' => 'date'];
        $manifest['event_types']['omen_seen']['lifetime_hours'] = 9999;
        $manifest['event_types']['omen_seen']['colour'] = 'red';
        file_put_contents($directory . '/plugin.json', json_encode($manifest));

        try {
            (new ManifestReader())->read($directory);
            self::fail('The manifest should have been refused.');
        } catch (InvalidManifestException $exception) {
            $problems = implode("\n", $exception->problems);
            self::assertStringContainsString('Event type "omen_seen" has unknown field "colour"', $problems);
            self::assertStringContainsString('"lifetime_hours" as a number above 0 and at most 744', $problems);
            self::assertStringContainsString('has a setting "include_omen_seen", its switch for prompts, that is not a boolean', $problems);
            self::assertStringContainsString('field "omen" needs "options"', $problems);
            self::assertStringContainsString('"text" is always there already', $problems);
            self::assertStringContainsString('field "when" needs a "type"', $problems);

        } finally {
            unlink($directory . '/plugin.json');
            rmdir($directory . '/src');
            rmdir($directory);
            rmdir(dirname($directory));
        }
    }

    /**
     * A text_template makes text optional and writes the line; an unknown placeholder refuses the manifest.
     */
    public function testTextTemplateWritesTheLineAndRefusesUnknownPlaceholders(): void
    {
        $declaration = json_decode((string) file_get_contents(self::FIXTURES . '/omens/plugin.json'), true)['event_types']['omen_seen'];
        $declaration['text_template'] = '{{witness}} saw a **{{omen}}** (repeated: {{repeated}}){{brightness}}.';
        $type = EventTypeDefinition::fromPlugin('omens', 'omen_seen', $declaration, true);

        self::assertFalse($type->fields[0]['required']);
        $type->checkPayload(['omen' => 'comet', 'repeated' => true]);
        self::assertSame('Lydia saw a **comet** (repeated: true).', $type->textFromTemplate(['omen' => 'comet', 'repeated' => true], ['witness' => 'Lydia', 'player' => 'Dovahkiin']));
        self::assertNull(EventTypeDefinition::fromPlugin('omens', 'omen_seen', ['text_template' => null] + $declaration, true)->textFromTemplate([], []));

        $problems = [];
        EventTypeDefinition::checkTextTemplate('{{omen}} by {{player}} and {{colour}}', ['omen'], ['witness'], 'Event type "omen_seen"', $problems);
        self::assertSame(['Event type "omen_seen" has "text_template" with an unknown placeholder {{colour}}; use {{omen}}, {{witness}}, {{player}}.'], $problems);
    }

    /**
     * Builds a game event of the omen type, seen by the player as a witness.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $extra Top-level fields that replace the defaults.
     * @return array<string, mixed>
     */
    private function event(array $payload, array $extra = []): array
    {
        return array_replace([
            'type' => 'context.event',
            'playthrough_id' => self::PLAYTHROUGH,
            'event_type' => self::SEEN,
            'gamets' => 1000,
            'gametm' => 0,
            'characters_present' => [['rid' => '00000014', 'role' => 'witness']],
            'payload' => $payload,
        ], $extra);
    }

    /**
     * Builds the event type registry with the given enabled plugins and their saved settings.
     *
     * @param array<string, array<string, mixed>> $enabled Plugin id => saved settings.
     */
    private function registry(array $enabled): EventTypeRegistry
    {
        return new EventTypeRegistry(ContextManager::defaultNormalizers(), $this->host($enabled)->eventTypes());
    }

    /**
     * Builds a host for the enabled fixtures through a registry file written and read back.
     *
     * @param array<string, array<string, mixed>> $enabled Plugin id => saved settings.
     */
    private function host(array $enabled): PluginHost
    {
        $reader = new ManifestReader();
        $manifests = array_map(static fn (string $id) => $reader->read(self::FIXTURES . '/' . $id), array_keys($enabled));
        PluginRegistry::build($manifests, $enabled, self::FIXTURES)->writeTo($this->registryFile);

        return new PluginHost(PluginRegistry::load($this->registryFile), self::FIXTURES, new class () implements PluginFailures {
            public function record(string $id, string $error): bool
            {
                return false;
            }
        });
    }
}
