<?php

/**
 * Performs an edit API or journal route inside this process and returns its status and JSON body.
 *
 * The MCP tools speak in routes ("GET edit/npc/12"). The server cannot call
 * its own address reliably, and the edit script cannot run twice in one
 * request, so this class runs the same calls those route scripts run, for the
 * few route shapes the tools need, and answers refusals with the same status
 * and message. It adds no rule of its own and can only do less than the
 * routes: four named entities, the MCP memory edit (MemoryEditor), never a delete.
 */
declare(strict_types=1);

namespace Chim\Managers\McpAdapter;

use Chim\Core\DbManager\Dao\EditArchiveDAO;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\System\MemoryRecords;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Managers\BglManager\BglManager;
use Chim\Managers\MemoryManager\MemoryEditor;
use Closure;
use InvalidArgumentException;
use JsonException;
use Throwable;

final class EditRoutes
{
    // The only entities reachable through the generic list, read, create and update routes.
    public const ENTITIES = ['memory', 'context-event', 'npc', 'oghma-custom'];

    /**
     * @param Closure(?int, int): list<array<string, mixed>> $journal Reads the active playthrough's journal entries.
     */
    public function __construct(private readonly EntityEditor $editor, private readonly Closure $journal)
    {
    }

    /**
     * Builds the caller the endpoint uses: the default editor and the Background Life journal.
     */
    public static function createDefault(): self
    {
        // The journal route answers an empty list before the first save or load; so does this.
        $journal = static function (?int $characterId, int $limit): array {
            $playthroughId = Playthrough::findActiveId();

            return $playthroughId === null ? [] : BglManager::createDefault()->journal($playthroughId, $characterId, $limit);
        };

        return new self(EntityEditor::createDefault(), $journal);
    }

    /**
     * Runs one route and returns what the route script would have answered.
     *
     * The path is the part after /api/v1/, with each segment URL-encoded as
     * in a real request. Query values are text, as they arrive in $_GET.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: array<string, mixed>}
     */
    public function request(string $method, string $path, array $query = [], ?array $body = null): array
    {
        try {
            if ($path === 'bgl/journal') {
                return $this->journal($method, $query);
            }
            $segments = array_map('rawurldecode', explode('/', $path));
            if (array_shift($segments) !== 'edit' || $segments === []) {
                throw EditError::notFound('Route not found');
            }

            return $this->edit($method, $segments[0], array_slice($segments, 1), $query, $body ?? []);
        } catch (EditError $exception) {
            return ['status' => $exception->getStatus(), 'body' => ['error' => $exception->getMessage()]];
        } catch (JsonException|InvalidArgumentException $exception) {
            return ['status' => 400, 'body' => ['error' => $exception->getMessage()]];
        } catch (Throwable $exception) {
            // Database messages can hold stored text, so only a fixed marker and the class are logged.
            Logger::log(Logger::ERROR, 'McpAdapter', 'route_failed (' . $exception::class . ')');

            return ['status' => 500, 'body' => ['error' => 'The edit could not be completed.']];
        }
    }

    /**
     * Runs an edit route: the scoped memory reader, or list, read, create and update on a named entity.
     *
     * @param list<string> $key
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>}
     */
    private function edit(string $method, string $entity, array $key, array $query, array $body): array
    {
        if ($entity === 'playthrough' && ($key[1] ?? null) === 'memories' && in_array(count($key), [2, 3], true)) {
            $this->requireMethod($method, ['GET']);
            $result = MemoryRecords::read($key[0], $query, $key[2] ?? null) ?? throw EditError::notFound('Playthrough not found.');
            if (count($key) === 3 && $result['item'] === null) {
                throw EditError::notFound('Memory not found within these timeline and owner filters.');
            }

            return ['status' => 200, 'body' => $result];
        }
        if ($entity === 'memory-edits' && count($key) === 3 && $key[1] === 'memories') {
            return $this->memoryEdit($method, $key[0], $key[2], $body);
        }
        if (!in_array($entity, self::ENTITIES, true)) {
            throw EditError::notFound('This entity is not available to the MCP adapter.');
        }
        if ($key === []) {
            $this->requireMethod($method, ['GET', 'POST']);

            return $method === 'GET'
                ? ['status' => 200, 'body' => ['entity' => $entity] + $this->editor->list($entity, $query)]
                : ['status' => 201, 'body' => ['item' => $this->editor->create($entity, $body)]];
        }
        // The edit API also deletes here; the adapter never does.
        $this->requireMethod($method, ['GET', 'PATCH']);

        return ['status' => 200, 'body' => ['item' => $method === 'GET'
            ? $this->editor->read($entity, $key)
            : $this->editor->update($entity, $key, $body)]];
    }

    /**
     * Runs PATCH edit/memory-edits/{playthrough}/memories/{id} for the MCP memory tool: text and tags at expected_revision.
     *
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>}
     */
    private function memoryEdit(string $method, string $playthroughId, string $memoryId, array $body): array
    {
        $this->requireMethod($method, ['PATCH']);
        if (preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $playthroughId) !== 1
            || preg_match('/\A[1-9][0-9]{0,17}\z/', $memoryId) !== 1) {
            throw EditError::notFound('Memory not found.');
        }
        $revision = $body['expected_revision'] ?? null;
        unset($body['expected_revision']);
        if (!is_int($revision) || array_diff(array_keys($body), ['text', 'tags']) !== []) {
            throw new InvalidArgumentException('Change text or tags at expected_revision.');
        }
        $result = MemoryEditor::edit($playthroughId, (int) $memoryId, $revision, $body, EditArchiveDAO::CHANNEL_MCP, null);

        return match ($result['outcome']) {
            'not_found' => ['status' => 404, 'body' => ['error' => 'Memory not found.']],
            'conflict' => ['status' => 409, 'body' => ['error' => 'The memory changed meanwhile; read it again.']],
            default => ['status' => 200, 'body' => ['item' => $result['memory']]],
        };
    }

    /**
     * Runs GET bgl/journal with the checks of its route script and returns the entries without the roster.
     *
     * @param array<string, mixed> $query
     * @return array{status: int, body: array<string, mixed>}
     */
    private function journal(string $method, array $query): array
    {
        $this->requireMethod($method, ['GET']);
        $characterId = $query['character_id'] ?? null;
        $limit = $query['limit'] ?? '50';
        if (($characterId !== null && (!is_string($characterId) || preg_match('/^[1-9][0-9]{0,9}$/', $characterId) !== 1))
            || !is_string($limit) || preg_match('/^[1-9][0-9]{0,3}$/', $limit) !== 1) {
            throw new InvalidArgumentException('character_id must be a positive integer and limit 1 to ' . BglManager::MAX_JOURNAL . '.');
        }
        $entries = ($this->journal)($characterId === null ? null : (int) $characterId, (int) $limit);

        return ['status' => 200, 'body' => ['type' => 'bgl.journal', 'entries' => $entries]];
    }

    /**
     * Refuses a method the route does not offer, as the edit API does.
     *
     * @param list<string> $allowed
     */
    private function requireMethod(string $method, array $allowed): void
    {
        if (!in_array($method, $allowed, true)) {
            throw EditError::notAllowed('Method not allowed. Use ' . implode(' or ', $allowed) . '.');
        }
    }
}
