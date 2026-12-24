<?php

declare(strict_types=1);

namespace Chim\Tests\Plugins;

use Chim\Drivers\Llm\Response\DialogueResponseParser;
use Chim\Managers\ContextManager\DialogueContext;
use Chim\Managers\ContextManager\DialogueContextRequest;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\ResponseSchemaPayload;
use Chim\Managers\PluginManager\PluginFailures;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\PluginManager\PluginRegistry;
use Chim\Managers\PluginManager\ManifestReader;
use Chim\Managers\PromptManager\PromptManager;
use Chim\Tests\Plugins\Support\FixtureLog;
use PHPUnit\Framework\TestCase;

/**
 * Checks that a context section, an extra answer field and routes of a plugin reach the prompt, the parser and the API.
 */
final class HooksInUseTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/Fixtures/plugins';

    private PluginHost $host;

    /** @var list<string> */
    private array $failures = [];

    protected function setUp(): void
    {
        FixtureLog::reset();
        $this->failures = [];
        $file = sys_get_temp_dir() . '/chim-registry-' . bin2hex(random_bytes(4)) . '.php';
        PluginRegistry::build([(new ManifestReader())->read(self::FIXTURES . '/notes')], [], self::FIXTURES)->writeTo($file);
        $failures = new class ($this->failures) implements PluginFailures {
            /** @param list<string> $failures */
            public function __construct(private array &$failures)
            {
            }

            public function record(string $id, string $error): bool
            {
                $this->failures[] = $error;
                return false;
            }
        };
        $this->host = new PluginHost(PluginRegistry::load($file), self::FIXTURES, $failures);
        unlink($file);
    }

    public function testContextSectionIsWrittenAfterItsAnchorAndEscaped(): void
    {
        $request = new DialogueContextRequest('3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77', 10, 0, npcCharacterId: 7);
        $sections = ['character' => ['name' => 'Lydia'], 'party' => ['Svenja']];
        $filtered = $this->host->filter(
            Hooks::DIALOGUE_CONTEXT_SECTIONS,
            new ContextSectionsPayload($request->playthroughId, 7, 10, null, $sections)
        );

        $system = (new PromptManager())->render(new DialogueContext($request, [], [], 0, $filtered->sections), 'Lydia')[0]['content'];

        self::assertStringContainsString("<mood_notes>\nNPC 7 feels &lt;calm&gt;.\n</mood_notes>", $system);
        self::assertLessThan(strpos($system, '<general_instructions>'), strpos($system, '<mood_notes>'));
        self::assertGreaterThan(strpos($system, '<character>'), strpos($system, '<mood_notes>'));
        self::assertSame([], $this->failures);
    }

    public function testExtraAnswerFieldReachesThePromptAndTheParser(): void
    {
        $fields = $this->host->filter(Hooks::DIALOGUE_RESPONSE_SCHEMA, new ResponseSchemaPayload())->fields;
        self::assertSame(['mood_change' => 'calmer, angrier or an empty string'], $fields);

        $request = new DialogueContextRequest('3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77', 10, 0);
        $messages = (new PromptManager())->render(new DialogueContext($request, [], [], 0, []), 'Lydia', $fields);
        $format = end($messages)['content'];
        self::assertStringContainsString('"lang":', $format);
        self::assertStringEndsWith(',"mood_change":"calmer, angrier or an empty string"}', $format);

        $parser = new DialogueResponseParser($fields);
        $parser->feed('{"character":"Lydia","listener":"Varek","emotion":"calm","emotion_intensity":"weak","message":"Fine.","gesture":"","mood_change":"calmer"}');
        self::assertSame('calmer', $parser->finish()['mood_change']);
    }

    public function testRoutesAnswerAndFailuresAreContained(): void
    {
        self::assertSame(['note' => 'Hello Lydia'], $this->host->handleRoute('notes', 'GET', 'notes/Lydia', '')?->body);
        $saved = $this->host->handleRoute('notes', 'post', '/notes/', '{"a":1}');
        self::assertSame(201, $saved?->status);
        self::assertSame(['saved' => ['a' => 1]], $saved->body);
        self::assertNull($this->host->handleRoute('notes', 'GET', 'nothing', ''));
        self::assertNull($this->host->handleRoute('unknown', 'GET', 'notes/x', ''));

        self::assertSame(500, $this->host->handleRoute('notes', 'GET', 'fails', '')?->status);
        self::assertStringContainsString('route broken on purpose', $this->failures[0]);
    }
}
