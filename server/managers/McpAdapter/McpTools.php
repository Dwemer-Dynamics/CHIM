<?php

/**
 * The tools an outside agent may call, and the edit API or journal route each one becomes.
 *
 * Every tool is declared once in TOOLS: its description, whether it writes
 * and the JSON Schema of its arguments. The same schema is shown to the agent
 * and used to check a call before any route runs. A tool never touches data
 * itself: it asks for a route ("GET edit/npc/12") and reports what the route
 * answered, refusals included.
 */
declare(strict_types=1);

namespace Chim\Managers\McpAdapter;

use Chim\Lib\ServerLogFailure;
use Chim\Lib\ServerLogTools;
use Closure;
use InvalidArgumentException;

final class McpTools
{
    public const MAX_LIMIT = 50;
    public const DEFAULT_LIMIT = 20;
    public const MAX_OFFSET = 1000000;
    public const MAX_SEARCH = 128;
    public const MAX_TEXT = 4000;
    public const MAX_TAGS = 500;
    public const MAX_CHARACTER_ID = 2147483647;
    public const JOURNAL_KINDS = ['diary', 'letter', 'thought'];

    // The NPC columns that make up a biography; no other NPC column is returned or written.
    private const BIOGRAPHY_COLUMNS = ['npc_static_bio', 'personality', 'appearance', 'occupation'];
    private const KNOWLEDGE_COLUMNS = ['basic_text', 'basic_tags', 'advanced_text', 'advanced_tags'];

    private const LIMIT = ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'description' => 'Page size, 20 by default.'];
    private const OFFSET = ['type' => 'integer', 'minimum' => 0, 'maximum' => self::MAX_OFFSET, 'description' => 'Records to skip.'];
    private const SEARCH = ['type' => 'string', 'maxLength' => self::MAX_SEARCH, 'description' => 'Search text, matched as written.'];
    private const CHARACTER = ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_CHARACTER_ID, 'description' => 'An NPC\'s character_id.'];
    private const RECORD_ID = ['type' => 'integer', 'minimum' => 1];
    private const TEXT = ['type' => 'string', 'maxLength' => self::MAX_TEXT];
    private const TAGS = ['type' => 'string', 'maxLength' => self::MAX_TAGS];
    private const CLEARABLE_TEXT = ['type' => ['string', 'null'], 'maxLength' => self::MAX_TEXT];
    private const CLEARABLE_TAGS = ['type' => ['string', 'null'], 'maxLength' => self::MAX_TAGS];
    // MCP tool name => ServerLogTools tool name.
    private const LOG_TOOLS = ['server_log_overview' => 'overview', 'server_log_read' => 'read_log', 'server_log_trace' => 'trace_id'];
    private const TOPIC = ['type' => 'string', 'minLength' => 1, 'maxLength' => 128, 'description' => 'The knowledge topic.'];

    /**
     * Every tool. "one_of" names arguments of which a call must give at least one; it is not part of the schema.
     */
    private const TOOLS = [
        'server_log_overview' => [
            'description' => 'Read-only diagnostics: error and warning counts of the last hour in the main server logs, the newest errors and the server build. Credentials are redacted.',
            'properties' => [],
        ],
        'server_log_read' => [
            'description' => 'Read-only diagnostics: reads one server log newest first (journal views, application, php, php-fpm, apache-error, apache-access). Credentials are redacted.',
            'properties' => [
                'source' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 32, 'description' => 'Log ID, such as "server", "php" or "application".'],
                'levels' => ['type' => 'string', 'maxLength' => 32, 'description' => 'Comma list of error, warn, info, debug.'],
                'query' => ['type' => 'string', 'maxLength' => 80, 'description' => 'Search text in the message, event, component or IDs.'],
                'minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10080, 'description' => 'Only entries from the last N minutes.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60, 'description' => 'Rows, 30 by default.'],
            ],
            'required' => ['source'],
        ],
        'server_log_trace' => [
            'description' => 'Read-only diagnostics: every server journal event with one exact request, chain or session ID.',
            'properties' => ['id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 80]],
            'required' => ['id'],
        ],
        'memory_list' => [
            'description' => 'Lists memories of the current playthrough, newest first. Route: GET /edit/playthrough/{active}/memories.',
            'properties' => [
                'owner' => ['type' => 'string', 'maxLength' => 10, 'description' => '"all" (default), "public", or a character_id as text.'],
                'character_id' => self::CHARACTER,
                'q' => self::SEARCH,
                'source' => ['type' => 'string', 'maxLength' => self::MAX_SEARCH, 'description' => 'Exact source type.'],
                'limit' => self::LIMIT,
                'offset' => self::OFFSET,
            ],
        ],
        'memory_read' => [
            'description' => 'Reads one memory of the current playthrough in full. Route: GET /edit/playthrough/{active}/memories/{memory_id}.',
            'properties' => ['memory_id' => self::RECORD_ID],
            'required' => ['memory_id'],
        ],
        'event_list' => [
            'description' => 'Lists recorded events of the current playthrough (dialogue, actions, books read), newest first. '
                . 'Route: GET /edit/context-event.',
            'properties' => [
                'event_type' => ['type' => 'string', 'maxLength' => 64, 'description' => 'Exact event type, such as "dialogue".'],
                'q' => self::SEARCH,
                'limit' => self::LIMIT,
                'offset' => self::OFFSET,
            ],
        ],
        'event_read' => [
            'description' => 'Reads one recorded event of the current playthrough. Route: GET /edit/context-event/{event_id}.',
            'properties' => ['event_id' => self::RECORD_ID],
            'required' => ['event_id'],
        ],
        'journal_list' => [
            'description' => 'Lists what NPCs wrote in their diaries and letters (and optionally thought) in the current playthrough, '
                . 'newest first. The limit applies before the kind filter. Route: GET /bgl/journal.',
            'properties' => [
                'character_id' => self::CHARACTER,
                'limit' => self::LIMIT,
                'kinds' => [
                    'type' => 'array', 'items' => ['type' => 'string', 'enum' => self::JOURNAL_KINDS], 'maxItems' => 3,
                    'description' => 'Entry kinds to return; diary and letter by default.',
                ],
            ],
        ],
        'npc_list' => [
            'description' => 'Finds NPCs by name or other text; returns character_id, name and occupation. Route: GET /edit/npc.',
            'properties' => ['q' => self::SEARCH, 'limit' => self::LIMIT, 'offset' => self::OFFSET],
        ],
        'npc_biography_read' => [
            'description' => 'Reads one NPC\'s biography: background, personality, appearance and occupation. Route: GET /edit/npc/{character_id}.',
            'properties' => ['character_id' => self::CHARACTER],
            'required' => ['character_id'],
        ],
        'knowledge_list' => [
            'description' => 'Lists the knowledge additions authored on this server. Route: GET /edit/oghma-custom.',
            'properties' => ['q' => self::SEARCH, 'limit' => self::LIMIT, 'offset' => self::OFFSET],
        ],
        'knowledge_read' => [
            'description' => 'Reads the knowledge addition of one topic. Route: GET /edit/oghma-custom/{topic}.',
            'properties' => ['topic' => self::TOPIC],
            'required' => ['topic'],
        ],
        'memory_update' => [
            'write' => true,
            'description' => 'WRITES. Changes the text or tags of one memory of the current playthrough. Route: PATCH /edit/memory-edits/{playthrough_id}/memories/{memory_id}.',
            'properties' => ['memory_id' => self::RECORD_ID, 'text' => self::TEXT, 'tags' => self::TAGS],
            'required' => ['memory_id'],
            'one_of' => ['text', 'tags'],
        ],
        'npc_biography_update' => [
            'write' => true,
            'description' => 'WRITES. Changes biography fields of one NPC; fields left out are kept. Route: PATCH /edit/npc/{character_id}.',
            'properties' => [
                'character_id' => self::CHARACTER,
                'npc_static_bio' => self::TEXT,
                'personality' => self::TEXT,
                'appearance' => self::TEXT,
                'occupation' => ['type' => 'string', 'maxLength' => 255],
            ],
            'required' => ['character_id'],
            'one_of' => self::BIOGRAPHY_COLUMNS,
        ],
        'knowledge_create' => [
            'write' => true,
            'description' => 'WRITES. Creates the knowledge addition of a topic that has none yet. Route: POST /edit/oghma-custom.',
            'properties' => [
                'topic' => self::TOPIC,
                'basic_text' => self::TEXT,
                'basic_tags' => self::TAGS,
                'advanced_text' => self::TEXT,
                'advanced_tags' => self::TAGS,
            ],
            'required' => ['topic'],
        ],
        'knowledge_update' => [
            'write' => true,
            'description' => 'WRITES. Changes fields of a topic\'s knowledge addition; null clears a field. Route: PATCH /edit/oghma-custom/{topic}.',
            'properties' => [
                'topic' => self::TOPIC,
                'basic_text' => self::CLEARABLE_TEXT,
                'basic_tags' => self::CLEARABLE_TAGS,
                'advanced_text' => self::CLEARABLE_TEXT,
                'advanced_tags' => self::CLEARABLE_TAGS,
            ],
            'required' => ['topic'],
            'one_of' => self::KNOWLEDGE_COLUMNS,
        ],
    ];

    /**
     * @param Closure(string, string, array<string, mixed>, ?array<string, mixed>): array{status: int, body: array<string, mixed>} $routes
     *        Runs a route; EditRoutes::request() in the server.
     * @param Closure(): ?string $activePlaythroughId Returns the playthrough the server follows, or null before the first save or load.
     */
    public function __construct(
        private readonly Closure $routes,
        private readonly Closure $activePlaythroughId,
        private readonly bool $allowWrites,
        private readonly ?Closure $logTools = null
    ) {
    }

    /**
     * Returns whether a tool of that name exists, callable or not.
     */
    public static function exists(string $name): bool
    {
        return array_key_exists($name, self::TOOLS);
    }

    /**
     * Lists the tools the agent may call now: the write tools only when writing is switched on.
     *
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>}>
     */
    public function definitions(): array
    {
        $definitions = [];
        foreach (self::TOOLS as $name => $tool) {
            if (($tool['write'] ?? false) && !$this->allowWrites) {
                continue;
            }
            $definitions[] = [
                'name' => $name,
                'description' => $tool['description'],
                'inputSchema' => [
                    'type' => 'object',
                    // An empty map must stay a JSON object.
                    'properties' => $tool['properties'] === [] ? new \stdClass() : $tool['properties'],
                    'required' => $tool['required'] ?? [],
                    'additionalProperties' => false,
                ],
            ];
        }

        return $definitions;
    }

    /**
     * Checks a call, runs its route and returns the data for the agent.
     *
     * @param array<mixed> $arguments
     * @return array<string, mixed>
     * @throws ToolRefusal when the call is not allowed, an argument is wrong, or the route refuses.
     */
    public function call(string $name, array $arguments): array
    {
        $tool = self::TOOLS[$name];
        if (($tool['write'] ?? false) && !$this->allowWrites) {
            throw new ToolRefusal('read_only: the local administrator has disabled MCP edits.');
        }
        $this->checkArguments($tool, $arguments);
        $page = ['limit' => (string) ($arguments['limit'] ?? self::DEFAULT_LIMIT)];
        if (isset($arguments['offset'])) {
            $page['offset'] = (string) $arguments['offset'];
        }
        $search = isset($arguments['q']) && $arguments['q'] !== '' ? ['q' => $arguments['q']] : [];
        if (isset(self::LOG_TOOLS[$name])) {
            return $this->serverLogs(self::LOG_TOOLS[$name], $arguments);
        }

        switch ($name) {
            case 'memory_list':
                return $this->route('GET', $this->memoriesPath(), $this->memoryFilters($arguments) + $search + $page);
            case 'memory_read':
                return $this->route('GET', $this->memoriesPath() . '/' . $arguments['memory_id']);
            case 'memory_update':
                // The scoped read refuses a memory of another playthrough before anything is written, and gives the revision
                // the edit is made at; MemoryEditor re-embeds changed text and writes the edit audit (channel mcp).
                $read = $this->route('GET', $this->memoriesPath() . '/' . $arguments['memory_id']);
                $revision = (int) ($read['item']['revision'] ?? 0);
                return $this->route('PATCH', 'edit/memory-edits/' . $this->playthrough() . '/memories/' . $arguments['memory_id'], [],
                    $this->only($arguments, ['text', 'tags']) + ['expected_revision' => $revision]);
            case 'event_list':
                $filter = ['playthrough_id' => $this->playthrough()];
                if (isset($arguments['event_type'])) {
                    $filter['event_type'] = $arguments['event_type'];
                }
                return $this->route('GET', 'edit/context-event', ['filter' => $filter, 'event_order' => 'log'] + $search + $page);
            case 'event_read':
                return $this->readEvent($arguments['event_id']);
            case 'journal_list':
                return $this->listJournal($arguments);
            case 'npc_list':
                $answer = $this->route('GET', 'edit/npc', ['order' => 'canonical_name'] + $search + $page);
                $answer['items'] = array_map(
                    fn (array $npc): array => $this->only($npc, ['character_id', 'canonical_name', 'occupation']),
                    $answer['items'] ?? []
                );
                return $answer;
            case 'npc_biography_read':
                return $this->biography($this->route('GET', 'edit/npc/' . $arguments['character_id']));
            case 'npc_biography_update':
                return $this->biography($this->route(
                    'PATCH',
                    'edit/npc/' . $arguments['character_id'],
                    [],
                    $this->only($arguments, self::BIOGRAPHY_COLUMNS)
                ));
            case 'knowledge_list':
                return $this->route('GET', 'edit/oghma-custom', $search + $page);
            case 'knowledge_read':
                return $this->route('GET', 'edit/oghma-custom/' . rawurlencode($arguments['topic']));
            case 'knowledge_create':
                return $this->route('POST', 'edit/oghma-custom', [], $this->only($arguments, ['topic', ...self::KNOWLEDGE_COLUMNS]));
            default:
                return $this->route(
                    'PATCH',
                    'edit/oghma-custom/' . rawurlencode($arguments['topic']),
                    [],
                    $this->only($arguments, self::KNOWLEDGE_COLUMNS)
                );
        }
    }

    /**
     * Runs a read-only server log tool; a refused argument or an unreadable log refuses the call.
     *
     * @param array<string, mixed> $arguments
     * @return array{summary: string, text: string}
     */
    private function serverLogs(string $tool, array $arguments): array
    {
        try {
            $result = ($this->logTools ?? ServerLogTools::call(...))($tool, $arguments);
        } catch (InvalidArgumentException $exception) {
            throw new ToolRefusal('invalid_argument: ' . $exception->getMessage());
        } catch (ServerLogFailure $failure) {
            throw new ToolRefusal('unavailable: ' . $failure->reason(), 503);
        }

        return ['summary' => $result['summary'], 'text' => $result['text']];
    }

    /**
     * Runs a route and returns its body, or refuses with the route's own status and message.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function route(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $answer = ($this->routes)($method, $path, $query, $body);
        if ($answer['status'] >= 400) {
            $error = $answer['body']['error'] ?? null;
            throw new ToolRefusal(is_string($error) ? $error : 'The route refused the request.', $answer['status']);
        }

        return $answer['body'];
    }

    /**
     * Returns the playthrough the server follows, refusing the call when there is none yet.
     */
    private function playthrough(): string
    {
        return ($this->activePlaythroughId)()
            ?? throw new ToolRefusal('no_playthrough: the server follows no playthrough until the game saves or loads.');
    }

    /**
     * Returns the route of the current playthrough's memories.
     */
    private function memoriesPath(): string
    {
        return 'edit/playthrough/' . $this->playthrough() . '/memories';
    }

    /**
     * Turns the memory list arguments into the route's own filter names.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, string>
     */
    private function memoryFilters(array $arguments): array
    {
        $filters = $this->only($arguments, ['owner', 'source']);
        if (isset($arguments['character_id'])) {
            $filters['character'] = (string) $arguments['character_id'];
        }

        return $filters;
    }

    /**
     * Reads one event and hides it unless it belongs to the playthrough the server follows.
     *
     * @return array<string, mixed>
     */
    private function readEvent(int $eventId): array
    {
        $playthroughId = $this->playthrough();
        $answer = $this->route('GET', 'edit/context-event/' . $eventId);
        if (($answer['item']['playthrough_id'] ?? null) !== $playthroughId) {
            throw new ToolRefusal('Event not found in the current playthrough.', 404);
        }

        return $answer;
    }

    /**
     * Reads the journal and keeps the entry kinds asked for.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function listJournal(array $arguments): array
    {
        $this->playthrough();
        $query = ['limit' => (string) ($arguments['limit'] ?? self::DEFAULT_LIMIT)];
        if (isset($arguments['character_id'])) {
            $query['character_id'] = (string) $arguments['character_id'];
        }
        $kinds = $arguments['kinds'] ?? ['diary', 'letter'];
        $answer = $this->route('GET', 'bgl/journal', $query);
        $entries = array_filter(
            $answer['entries'] ?? [],
            static fn (array $entry): bool => in_array($entry['kind'] ?? null, $kinds, true)
        );

        return ['entries' => array_values($entries)];
    }

    /**
     * Reduces an NPC record to its identity and biography columns.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private function biography(array $answer): array
    {
        return ['item' => $this->only($answer['item'] ?? [], ['character_id', 'canonical_name', ...self::BIOGRAPHY_COLUMNS])];
    }

    /**
     * Returns the named entries of an array that are present, null values included.
     *
     * @param array<string, mixed> $values
     * @param list<string> $names
     * @return array<string, mixed>
     */
    private function only(array $values, array $names): array
    {
        return array_intersect_key($values, array_flip($names));
    }

    /**
     * Refuses a call whose arguments do not fit the tool's schema, naming the argument at fault.
     *
     * Only the schema words the tools use are checked: type, minimum,
     * maximum, minLength, maxLength, enum and string lists.
     *
     * @param array<string, mixed> $tool
     * @param array<mixed> $arguments
     */
    private function checkArguments(array $tool, array $arguments): void
    {
        foreach ($arguments as $name => $value) {
            $schema = is_string($name) ? ($tool['properties'][$name] ?? null) : null;
            if ($schema === null) {
                throw new ToolRefusal('invalid_argument: unknown argument "' . mb_substr((string) $name, 0, 64) . '".');
            }
            $this->checkValue($name, $value, $schema);
        }
        foreach ($tool['required'] ?? [] as $name) {
            if (!array_key_exists($name, $arguments)) {
                throw new ToolRefusal("invalid_argument: \"{$name}\" is required.");
            }
        }
        $oneOf = $tool['one_of'] ?? [];
        if ($oneOf !== [] && array_intersect_key($arguments, array_flip($oneOf)) === []) {
            throw new ToolRefusal('invalid_argument: give at least one of ' . implode(', ', $oneOf) . '.');
        }
    }

    /**
     * Checks one argument against its schema.
     *
     * @param array<string, mixed> $schema
     */
    private function checkValue(string $name, mixed $value, array $schema): void
    {
        $types = (array) $schema['type'];
        if ($value === null && in_array('null', $types, true)) {
            return;
        }
        if (in_array('integer', $types, true)) {
            if (!is_int($value) || $value < $schema['minimum'] || $value > ($schema['maximum'] ?? PHP_INT_MAX)) {
                throw new ToolRefusal("invalid_argument: \"{$name}\" must be a whole number from {$schema['minimum']}"
                    . (isset($schema['maximum']) ? " to {$schema['maximum']}." : ' up.'));
            }
            return;
        }
        if (in_array('array', $types, true)) {
            if (!is_array($value) || !array_is_list($value) || count($value) > $schema['maxItems']
                || $value !== array_filter($value, 'is_string') || array_diff($value, $schema['items']['enum']) !== []) {
                throw new ToolRefusal("invalid_argument: \"{$name}\" must be a list holding only " . implode(', ', $schema['items']['enum']) . '.');
            }
            return;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw new ToolRefusal("invalid_argument: \"{$name}\" must be text.");
        }
        $length = mb_strlen($value);
        if ($length > $schema['maxLength'] || $length < ($schema['minLength'] ?? 0)) {
            throw new ToolRefusal("invalid_argument: \"{$name}\" must be " . ($schema['minLength'] ?? 0) . " to {$schema['maxLength']} characters.");
        }
    }
}
