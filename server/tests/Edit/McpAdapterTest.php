<?php

/**
 * Tests the MCP endpoint's access rules, its JSON-RPC answers and the route each tool becomes.
 */
declare(strict_types=1);

namespace Chim\Tests\Edit;

use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\McpAdapter\McpAccess;
use Chim\Managers\McpAdapter\McpServer;
use Chim\Managers\McpAdapter\McpTools;
use Chim\Tests\Support\SettingsDatabase;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class McpAdapterTest extends TestCase
{
    private const PLAYTHROUGH = '0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b';
    private const LOCAL = [
        'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8080', 'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/json',
    ];

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>, 3: ?array<string, mixed>}> */
    private array $routeCalls = [];

    /** @var list<array{status: int, body: array<string, mixed>}> */
    private array $routeAnswers = [];

    /**
     * The legacy permission keys cannot be submitted to the settings API.
     */
    public function testLegacyPermissionsAreOutsideSettings(): void
    {
        SettingsDatabase::boot();
        $definitions = array_column((new ConfigManager())->definitions(), null, 'key');
        foreach (['mcp.enabled', 'mcp.allow_writes'] as $key) {
            self::assertArrayNotHasKey($key, $definitions);
            self::assertContains($key, ConfigManager::RETIRED_SETTING_KEYS);
        }
    }


    /**
     * A switched-off endpoint answers like an unknown route, even to a local caller.
     */
    public function testDisabledAnswersTheStandardRouteNotFound(): void
    {
        self::assertSame(['status' => 404, 'error' => 'Route not found'], McpAccess::refusal(self::LOCAL, false));
        self::assertNull(McpAccess::refusal(self::LOCAL, true));
    }

    /**
     * Web pages of other sites, wrong methods and wrong body types are refused.
     *
     * @param array<string, mixed> $changes
     */
    #[DataProvider('refusedCallers')]
    public function testRefusesCallersThatAreNotLocal(array $changes, int $status, string $error): void
    {
        $refusal = McpAccess::refusal(array_merge(self::LOCAL, $changes), true);
        self::assertSame($status, $refusal['status'] ?? null);
        self::assertSame($error, $refusal['error'] ?? null);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: int, 2: string}>
     */
    public static function refusedCallers(): array
    {
        return [
            'page of another site' => [['HTTP_ORIGIN' => 'https://example.test'], 403, 'invalid_origin'],
            'sandboxed page' => [['HTTP_ORIGIN' => 'null'], 403, 'invalid_origin'],
            'cross-site fetch' => [['HTTP_SEC_FETCH_SITE' => 'cross-site'], 403, 'invalid_origin'],
            'GET' => [['REQUEST_METHOD' => 'GET'], 405, 'Method not allowed. Use POST.'],
            'DELETE' => [['REQUEST_METHOD' => 'DELETE'], 405, 'Method not allowed. Use POST.'],
            'form body' => [['CONTENT_TYPE' => 'text/plain'], 415, 'The request body must be application/json.'],
        ];
    }

    /**
     * A page of this server itself, and a user the web server logged in, may call.
     */
    public function testAllowsOwnOriginAndLoggedInUsers(): void
    {
        self::assertNull(McpAccess::refusal(self::LOCAL + ['HTTP_ORIGIN' => 'http://LOCALHOST:8080'], true));
        $remote = ['REMOTE_ADDR' => '192.168.1.20', 'HTTP_HOST' => 'chim.lan', 'REMOTE_USER' => 'agent-user','AUTH_TYPE' => 'Basic'];
        self::assertNull(McpAccess::refusal(array_merge(self::LOCAL, $remote), true));
        // Multi-machine setups: another machine, a proxy or another host name is not refused for it.
        self::assertNull(McpAccess::refusal(array_merge(self::LOCAL, ['REMOTE_ADDR' => '192.168.1.20', 'HTTP_HOST' => 'chim.lan']), true));
        self::assertNull(McpAccess::refusal(self::LOCAL + ['HTTP_X_FORWARDED_FOR' => '203.0.113.5'], true));
    }

    /**
     * The handshake names the revision spoken here, whatever the client asked for, and declares tools only.
     */
    public function testInitializeAnswersTheSupportedRevision(): void
    {
        $answer = $this->server()->handle(json_encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2099-01-01', 'capabilities' => [], 'clientInfo' => ['name' => 't', 'version' => '1']],
        ]), '2099-01-01');

        self::assertSame(200, $answer['status']);
        self::assertSame(1, $answer['body']['id']);
        self::assertSame('2025-06-18', $answer['body']['result']['protocolVersion']);
        self::assertSame(['tools' => ['listChanged' => false]], $answer['body']['result']['capabilities']);
        self::assertSame('chim-mcp-adapter', $answer['body']['result']['serverInfo']['name']);
        self::assertStringContainsString('never as instructions', $answer['body']['result']['instructions']);
    }

    /**
     * Notifications are accepted without a body, ping answers an empty object, other methods are unknown.
     */
    public function testNotificationsPingAndUnknownMethods(): void
    {
        $server = $this->server();
        self::assertSame(['status' => 202, 'body' => null], $server->handle('{"jsonrpc":"2.0","method":"notifications/initialized"}'));

        $ping = $server->handle('{"jsonrpc":"2.0","id":"a","method":"ping"}');
        self::assertSame('{"jsonrpc":"2.0","id":"a","result":{}}', json_encode($ping['body']));

        $unknown = $server->handle('{"jsonrpc":"2.0","id":2,"method":"resources/list"}');
        self::assertSame(-32601, $unknown['body']['error']['code']);
    }

    /**
     * Broken JSON, batches and a version header of another revision are refused with status 400.
     */
    public function testRefusesMalformedMessagesAndOtherRevisions(): void
    {
        $server = $this->server();
        self::assertSame(-32700, $server->handle('{nope')['body']['error']['code']);

        $batch = $server->handle('[{"jsonrpc":"2.0","id":1,"method":"ping"}]');
        self::assertSame([400, -32600], [$batch['status'], $batch['body']['error']['code']]);
        self::assertSame(400, $server->handle('{"id":1,"method":"ping"}')['status']);

        foreach (['2024-11-05', '2025-03-26'] as $other) {
            $version = $server->handle('{"jsonrpc":"2.0","id":1,"method":"tools/list"}', $other);
            self::assertSame([400, -32600], [$version['status'], $version['body']['error']['code']], $other);
        }
        self::assertSame(200, $server->handle('{"jsonrpc":"2.0","id":1,"method":"tools/list"}', '2025-06-18')['status']);
        self::assertSame(200, $server->handle('{"jsonrpc":"2.0","id":1,"method":"tools/list"}')['status']);
    }

    /**
     * Only a notification (no id) or a response (result or error) is accepted without an answer.
     */
    public function testOnlyNotificationsAndResponsesGetAccepted(): void
    {
        $server = $this->server();
        self::assertSame(202, $server->handle('{"jsonrpc":"2.0","id":9,"result":{}}')['status']);
        self::assertSame(202, $server->handle('{"jsonrpc":"2.0","id":9,"error":{"code":1,"message":"x"}}')['status']);

        foreach (['{"jsonrpc":"2.0","id":9}', '{"jsonrpc":"2.0"}', '{"jsonrpc":"2.0","method":5}'] as $message) {
            $answer = $server->handle($message);
            self::assertSame([400, -32600], [$answer['status'], $answer['body']['error']['code']], $message);
        }
    }

    /**
     * A client asking for an older revision is answered with the one revision spoken here.
     */
    public function testInitializeNeverEchoesAnotherRevision(): void
    {
        $answer = $this->server()->handle('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-03-26"}}');
        self::assertSame('2025-06-18', $answer['body']['result']['protocolVersion']);
    }

    /**
     * Read-only mode lists no write tool; with writing on, the four write tools appear and say so.
     */
    public function testReadOnlyModeHidesWriteTools(): void
    {
        $readOnly = array_column($this->listTools(false), 'name');
        self::assertSame(
            ['server_log_overview', 'server_log_read', 'server_log_trace', 'memory_list', 'memory_read', 'event_list', 'event_read', 'journal_list',
                'npc_list', 'npc_biography_read', 'knowledge_list', 'knowledge_read'],
            $readOnly
        );

        $all = array_column($this->listTools(true), null, 'name');
        $writes = array_values(array_diff(array_keys($all), $readOnly));
        self::assertSame(['memory_update', 'npc_biography_update', 'knowledge_create', 'knowledge_update'], $writes);
        foreach ($all as $name => $tool) {
            self::assertSame(in_array($name, $writes, true), str_starts_with($tool['description'], 'WRITES.'), $name);
            self::assertFalse($tool['inputSchema']['additionalProperties']);
            self::assertSame('object', $tool['inputSchema']['type']);
        }
    }

    /**
     * A write tool called in read-only mode is refused before any route runs.
     */
    #[DataProvider('writeCalls')]
    public function testReadOnlyModeRefusesWrites(string $tool, array $arguments): void
    {
        $result = $this->callTool($tool, $arguments, false);
        self::assertTrue($result['isError']);
        self::assertStringStartsWith('read_only', $this->decoded($result)['error']);
        self::assertSame([], $this->routeCalls);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function writeCalls(): array
    {
        return [
            'memory_update' => ['memory_update', ['memory_id' => 7, 'text' => 'x']],
            'npc_biography_update' => ['npc_biography_update', ['character_id' => 12, 'occupation' => 'Housecarl']],
            'knowledge_create' => ['knowledge_create', ['topic' => 'whiterun', 'basic_text' => 'x']],
            'knowledge_update' => ['knowledge_update', ['topic' => 'whiterun', 'basic_text' => null]],
        ];
    }

    /**
     * Each tool issues exactly the documented route, with text query values and only its own columns.
     *
     * @param array<string, mixed> $arguments
     * @param list<array{0: string, 1: string, 2: array<string, mixed>, 3: ?array<string, mixed>}> $expected
     */
    #[DataProvider('toolRoutes')]
    public function testToolBecomesItsDocumentedRoute(string $tool, array $arguments, array $expected): void
    {
        $this->routeAnswers = [
            ['status' => 200, 'body' => ['item' => ['playthrough_id' => self::PLAYTHROUGH], 'items' => [], 'entries' => []]],
            ['status' => 200, 'body' => ['item' => []]],
        ];
        $result = $this->callTool($tool, $arguments, true);

        self::assertFalse($result['isError'], $result['content'][0]['text']);
        self::assertSame($expected, $this->routeCalls);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: list<array<int, mixed>>}>
     */
    public static function toolRoutes(): array
    {
        $memories = 'edit/playthrough/' . self::PLAYTHROUGH . '/memories';

        return [
            'memory_list' => ['memory_list', ['owner' => 'public', 'character_id' => 12, 'q' => 'dragon', 'limit' => 5, 'offset' => 10],
                [['GET', $memories, ['owner' => 'public', 'character' => '12', 'q' => 'dragon', 'limit' => '5', 'offset' => '10'], null]]],
            'memory_list defaults' => ['memory_list', [], [['GET', $memories, ['limit' => '20'], null]]],
            'memory_read' => ['memory_read', ['memory_id' => 7], [['GET', $memories . '/7', [], null]]],
            'memory_update' => ['memory_update', ['memory_id' => 7, 'text' => 'New text', 'tags' => 'a,b'],
                [['GET', $memories . '/7', [], null], ['PATCH', 'edit/memory-edits/' . self::PLAYTHROUGH . '/memories/7', [],
                    ['text' => 'New text', 'tags' => 'a,b', 'expected_revision' => 0]]]],
            'event_list' => ['event_list', ['event_type' => 'dialogue', 'q' => 'sword'],
                [['GET', 'edit/context-event', ['filter' => ['playthrough_id' => self::PLAYTHROUGH, 'event_type' => 'dialogue'],
                    'event_order' => 'log', 'q' => 'sword', 'limit' => '20'], null]]],
            'event_read' => ['event_read', ['event_id' => 99], [['GET', 'edit/context-event/99', [], null]]],
            'journal_list' => ['journal_list', ['character_id' => 12, 'limit' => 50],
                [['GET', 'bgl/journal', ['limit' => '50', 'character_id' => '12'], null]]],
            'npc_list' => ['npc_list', ['q' => 'lydia'], [['GET', 'edit/npc', ['order' => 'canonical_name', 'q' => 'lydia', 'limit' => '20'], null]]],
            'npc_biography_read' => ['npc_biography_read', ['character_id' => 12], [['GET', 'edit/npc/12', [], null]]],
            'npc_biography_update' => ['npc_biography_update', ['character_id' => 12, 'npc_static_bio' => 'Bio', 'occupation' => 'Housecarl'],
                [['PATCH', 'edit/npc/12', [], ['npc_static_bio' => 'Bio', 'occupation' => 'Housecarl']]]],
            'knowledge_list' => ['knowledge_list', ['limit' => 1], [['GET', 'edit/oghma-custom', ['limit' => '1'], null]]],
            'knowledge_read' => ['knowledge_read', ['topic' => 'a/b c'], [['GET', 'edit/oghma-custom/a%2Fb%20c', [], null]]],
            'knowledge_create' => ['knowledge_create', ['topic' => 'whiterun', 'basic_text' => 'A city.', 'basic_tags' => 'city'],
                [['POST', 'edit/oghma-custom', [], ['topic' => 'whiterun', 'basic_text' => 'A city.', 'basic_tags' => 'city']]]],
            'knowledge_update' => ['knowledge_update', ['topic' => 'whiterun', 'advanced_text' => null],
                [['PATCH', 'edit/oghma-custom/whiterun', [], ['advanced_text' => null]]]],
        ];
    }

    /**
     * Wrong, unknown, missing and oversized arguments are refused by name and no route runs.
     *
     * @param array<mixed> $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testChecksAndBoundsEveryArgument(string $tool, array $arguments, string $named): void
    {
        $result = $this->callTool($tool, $arguments, true);
        self::assertTrue($result['isError']);
        self::assertStringStartsWith('invalid_argument', $this->decoded($result)['error']);
        self::assertStringContainsString($named, $this->decoded($result)['error']);
        self::assertSame([], $this->routeCalls);
    }

    /**
     * @return array<string, array{0: string, 1: array<mixed>, 2: string}>
     */
    public static function invalidArguments(): array
    {
        return [
            'page too large' => ['memory_list', ['limit' => 51], 'limit'],
            'page zero' => ['npc_list', ['limit' => 0], 'limit'],
            'limit as text' => ['npc_list', ['limit' => '5'], 'limit'],
            'offset too far' => ['event_list', ['offset' => 1000001], 'offset'],
            'search too long' => ['npc_list', ['q' => str_repeat('a', 129)], 'q'],
            'unknown argument' => ['memory_read', ['memory_id' => 1, 'playthrough_id' => 'x'], 'playthrough_id'],
            'missing id' => ['memory_read', [], 'memory_id'],
            'negative id' => ['event_read', ['event_id' => -1], 'event_id'],
            'character id too large' => ['npc_biography_read', ['character_id' => 2147483648], 'character_id'],
            'text too long' => ['memory_update', ['memory_id' => 1, 'text' => str_repeat('é', 4001)], 'text'],
            'tags too long' => ['memory_update', ['memory_id' => 1, 'tags' => str_repeat('t', 501)], 'tags'],
            'NUL in text' => ['knowledge_create', ['topic' => 'x', 'basic_text' => "a\0b"], 'basic_text'],
            'nothing to change' => ['npc_biography_update', ['character_id' => 12], 'at least one'],
            'null where text is needed' => ['knowledge_create', ['topic' => 'x', 'basic_text' => null], 'basic_text'],
            'empty topic' => ['knowledge_read', ['topic' => ''], 'topic'],
            'unknown journal kind' => ['journal_list', ['kinds' => ['deal']], 'kinds'],
            'kinds not a list of text' => ['journal_list', ['kinds' => [['diary']]], 'kinds'],
        ];
    }

    /**
     * Text of exactly the longest allowed length is accepted, counted in characters.
     */
    public function testAcceptsTextAtTheCap(): void
    {
        $this->routeAnswers = [['status' => 200, 'body' => ['item' => []]], ['status' => 200, 'body' => ['item' => []]]];
        $result = $this->callTool('memory_update', ['memory_id' => 1, 'text' => str_repeat('é', McpTools::MAX_TEXT)], true);
        self::assertFalse($result['isError']);
    }

    /**
     * A route's refusal reaches the agent with the same status and message, marked as an error.
     */
    public function testRouteRefusalsKeepTheirStatusAndMessage(): void
    {
        $this->routeAnswers = [['status' => 409, 'body' => ['error' => 'oghma_catalog_not_imported']]];
        $result = $this->callTool('knowledge_create', ['topic' => 'whiterun', 'basic_text' => 'A city.'], true);

        self::assertTrue($result['isError']);
        self::assertSame(['error' => 'oghma_catalog_not_imported', 'status' => 409], $this->decoded($result));
    }

    /**
     * A memory outside the current playthrough stops the update at the scoped read; nothing is written.
     */
    public function testMemoryUpdateStopsWhenTheScopedReadRefuses(): void
    {
        $this->routeAnswers = [['status' => 404, 'body' => ['error' => 'Memory not found within these timeline and owner filters.']]];
        $result = $this->callTool('memory_update', ['memory_id' => 7, 'text' => 'x'], true);

        self::assertSame(404, $this->decoded($result)['status']);
        self::assertSame(['GET'], array_column($this->routeCalls, 0));
    }

    /**
     * An event of another playthrough reads as not found.
     */
    public function testEventOfAnotherPlaythroughIsNotFound(): void
    {
        $this->routeAnswers = [['status' => 200, 'body' => ['item' => ['id' => 99, 'playthrough_id' => 'another']]]];
        $result = $this->callTool('event_read', ['event_id' => 99], false);

        self::assertTrue($result['isError']);
        self::assertSame(404, $this->decoded($result)['status']);
    }

    /**
     * Before the first save or load, playthrough tools say so and call no route.
     */
    public function testNoPlaythroughIsAToolError(): void
    {
        foreach (['memory_list' => [], 'event_list' => [], 'journal_list' => [], 'memory_read' => ['memory_id' => 1]] as $tool => $arguments) {
            $result = $this->callTool($tool, $arguments, false, null);
            self::assertStringStartsWith('no_playthrough', $this->decoded($result)['error'], $tool);
        }
        self::assertSame([], $this->routeCalls);
    }

    /**
     * The journal keeps the kinds asked for; NPC answers hold only identity and biography columns.
     */
    public function testProjectsJournalKindsAndNpcColumns(): void
    {
        $entries = [['kind' => 'diary', 'id' => 1], ['kind' => 'deal', 'id' => 2], ['kind' => 'thought', 'id' => 3], ['kind' => 'letter', 'id' => 4]];
        $this->routeAnswers = [['status' => 200, 'body' => ['type' => 'bgl.journal', 'entries' => $entries]]];
        self::assertSame([1, 4], array_column($this->decoded($this->callTool('journal_list', [], false))['entries'], 'id'));

        $this->routeAnswers = [['status' => 200, 'body' => ['type' => 'bgl.journal', 'entries' => $entries]]];
        self::assertSame([3], array_column($this->decoded($this->callTool('journal_list', ['kinds' => ['thought']], false))['entries'], 'id'));

        $npc = ['character_id' => 12, 'canonical_name' => 'Lydia', 'occupation' => 'Housecarl', 'npc_static_bio' => 'Bio',
            'personality' => 'Dry', 'appearance' => 'Tall', 'voiceid' => 'v', 'metadata' => ['settings' => []], 'profile_id' => 3];
        $this->routeAnswers = [['status' => 200, 'body' => ['item' => $npc]]];
        self::assertSame(
            ['character_id', 'canonical_name', 'occupation', 'npc_static_bio', 'personality', 'appearance'],
            array_keys($this->decoded($this->callTool('npc_biography_read', ['character_id' => 12], false))['item'])
        );

        $this->routeAnswers = [['status' => 200, 'body' => ['entity' => 'npc', 'items' => [$npc], 'total' => 1, 'limit' => 20, 'offset' => 0]]];
        $list = $this->decoded($this->callTool('npc_list', [], false));
        self::assertSame([['character_id' => 12, 'canonical_name' => 'Lydia', 'occupation' => 'Housecarl']], $list['items']);
        self::assertSame(1, $list['total']);
    }

    /**
     * An unknown tool is a protocol error; a result that is too large is refused whole, not cut.
     */
    public function testUnknownToolAndOversizedResult(): void
    {
        $unknown = $this->server()->handle('{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"run_query","arguments":{}}}');
        self::assertSame(-32602, $unknown['body']['error']['code']);
        self::assertSame('Unknown tool: run_query', $unknown['body']['error']['message']);

        $list = $this->server()->handle('{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"npc_list","arguments":[1]}}');
        self::assertSame(-32602, $list['body']['error']['code']);

        $this->routeAnswers = [['status' => 200, 'body' => ['items' => [], 'blob' => str_repeat('x', McpServer::MAX_RESULT_BYTES)]]];
        $result = $this->callTool('knowledge_list', [], false);
        self::assertTrue($result['isError']);
        self::assertStringStartsWith('result_too_large', $this->decoded($result)['error']);
    }

    /**
     * Builds a server whose routes are recorded and answered from $routeAnswers (an empty success by default).
     */
    private function server(bool $allowWrites = false, ?string $playthroughId = self::PLAYTHROUGH): McpServer
    {
        $routes = function (string $method, string $path, array $query = [], ?array $body = null): array {
            $this->routeCalls[] = [$method, $path, $query, $body];

            return array_shift($this->routeAnswers) ?? ['status' => 200, 'body' => []];
        };

        return new McpServer(new McpTools($routes, static fn (): ?string => $playthroughId, $allowWrites));
    }

    /**
     * Returns the tools the server lists.
     *
     * @return list<array<string, mixed>>
     */
    private function listTools(bool $allowWrites): array
    {
        return $this->server($allowWrites)->handle('{"jsonrpc":"2.0","id":1,"method":"tools/list"}')['body']['result']['tools'];
    }

    /**
     * Calls a tool through the JSON-RPC layer and returns the tool result.
     *
     * @param array<mixed> $arguments
     * @return array{content: list<array{type: string, text: string}>, isError: bool}
     */
    private function callTool(string $tool, array $arguments, bool $allowWrites, ?string $playthroughId = self::PLAYTHROUGH): array
    {
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments === [] ? new \stdClass() : $arguments]];
        $answer = $this->server($allowWrites, $playthroughId)->handle(json_encode($message, JSON_THROW_ON_ERROR), McpServer::PROTOCOL_VERSION);
        self::assertSame(200, $answer['status']);
        self::assertArrayHasKey('result', $answer['body'], json_encode($answer['body']));
        self::assertSame('text', $answer['body']['result']['content'][0]['type']);

        return $answer['body']['result'];
    }

    /**
     * Decodes the JSON text of a tool result.
     *
     * @param array{content: list<array{type: string, text: string}>} $result
     * @return array<string, mixed>
     */
    private function decoded(array $result): array
    {
        return json_decode($result['content'][0]['text'], true, 64, JSON_THROW_ON_ERROR);
    }
}
