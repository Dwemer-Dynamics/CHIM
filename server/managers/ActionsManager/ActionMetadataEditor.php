<?php

/**
 * Checks and answers the action metadata routes of /api/v1/edit/action-metadata, apart from HTTP.
 *
 * Every edit names the action's owner and stable ID. Writes are local and
 * same-origin only. expected_revision is a JSON integer: 0 when no override
 * is stored, then the revision returned by the last change. false and 0 are
 * real values; a field is cleared only by listing it in reset, and an action
 * is cleared only by its reset route or by reset_action in a batch.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Lib\LocalAccess;
use Chim\Lib\SameOriginRequest;
use InvalidArgumentException;
use JsonException;

final class ActionMetadataEditor
{
    public const MARKER = 'action-metadata';
    public const MAX_BODY_BYTES = 16384;
    public const MAX_BATCH = 16;

    /**
     * Returns why a request is refused before any database work, or null when it may go on.
     *
     * @param array<string, mixed> $server The request's $_SERVER values.
     */
    public static function refusal(array $server, string $method): ?string
    {
        if (!LocalAccess::allows($server)) {
            return 'forbidden';
        }

        return $method !== 'GET' && !SameOriginRequest::check($server, self::MARKER) ? 'invalid_origin' : null;
    }

    /**
     * Reads the path shape after /edit/action-metadata without asking which actions are declared.
     *
     * List and batch are recognized by name. An action path is owner/id or owner/id/reset
     * when the owner and id have a storable shape. Whether that action is declared is a
     * later check, so a plugin action can be named before its provider is registered.
     *
     * @param list<string> $segments
     * @return array{kind: string, owner?: string, id?: string}|null
     */
    public static function requestShape(array $segments): ?array
    {
        if ($segments === [] || $segments === ['']) {
            return ['kind' => 'list'];
        }
        if ($segments === ['batch']) {
            return ['kind' => 'batch'];
        }
        if (count($segments) < 2 || count($segments) > 3
            || !ActionMetadata::acceptsOwner($segments[0])
            || !ActionMetadata::acceptsActionId($segments[1])) {
            return null;
        }
        if (count($segments) === 3) {
            return $segments[2] === 'reset'
                ? ['kind' => 'reset', 'owner' => $segments[0], 'id' => $segments[1]]
                : null;
        }

        return ['kind' => 'action', 'owner' => $segments[0], 'id' => $segments[1]];
    }

    /**
     * Checks the size and shape of a write body before the action's declaration is required.
     *
     * Field values are not checked here. A body that names an action this server does not
     * edit still has to be one JSON object of the allowed size, with the keys that route uses.
     * The returned object is that decode, so a batch's owners can be read from it without
     * decoding the body again.
     *
     * @param array{kind: string, owner?: string, id?: string} $shape
     * @throws InvalidArgumentException When the body is missing, too large, or not that shape.
     */
    public static function boundedBody(string|false $body, array $shape): \stdClass
    {
        $values = self::object($body);
        if ($shape['kind'] === 'reset') {
            self::exactKeys($values, ['expected_revision']);
            self::revision($values->expected_revision);

            return $values;
        }
        if ($shape['kind'] === 'action') {
            self::exactKeys($values, ['expected_revision', 'reset', 'set']);
            self::revision($values->expected_revision);
            self::boundedAssignment($values);

            return $values;
        }
        if ($shape['kind'] !== 'batch') {
            throw new InvalidArgumentException('This route does not accept a request body.');
        }
        self::exactKeys($values, ['changes']);
        if (!is_array($values->changes) || !array_is_list($values->changes) || $values->changes === []) {
            throw new InvalidArgumentException('changes must be a non-empty array.');
        }
        if (count($values->changes) > self::MAX_BATCH) {
            throw new InvalidArgumentException('A batch can change at most ' . self::MAX_BATCH . ' actions.');
        }
        $seen = [];
        foreach ($values->changes as $index => $change) {
            if (!$change instanceof \stdClass) {
                throw new InvalidArgumentException('Each batch change must be an object.');
            }
            $keys = array_keys(get_object_vars($change));
            sort($keys);
            if ($keys !== ['expected_revision', 'id', 'owner', 'reset_action']
                && $keys !== ['expected_revision', 'id', 'owner', 'reset', 'set']) {
                throw new InvalidArgumentException('Each batch change must set fields or reset the action, and nothing else.');
            }
            if (!is_string($change->owner ?? null) || !ActionMetadata::acceptsOwner($change->owner)
                || !is_string($change->id ?? null) || !ActionMetadata::acceptsActionId($change->id)) {
                throw new InvalidArgumentException('The action at changes[' . $index . '] is not editable.');
            }
            $key = $change->owner . "\0" . $change->id;
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('Each action can change once in a batch.');
            }
            $seen[$key] = true;
            self::revision($change->expected_revision);
            if ($keys === ['expected_revision', 'id', 'owner', 'reset_action']) {
                if ($change->reset_action !== true) {
                    throw new InvalidArgumentException('reset_action must be true.');
                }
                continue;
            }
            self::boundedAssignment($change);
        }

        return $values;
    }

    /**
     * Tells whether a bounded batch names an action this process has not already declared.
     *
     * The object is the one boundedBody returned. This does not read or decode the request.
     * Core actions are declared with no plugin, so a batch of only those needs no owner
     * discovery. One action that is not yet declared still does, which is how a mixed batch
     * finds its plugin action. A change that is not the bounded shape is skipped, so a
     * malformed body cannot ask for that load.
     */
    public static function batchNeedsOwnerDiscovery(\stdClass $body): bool
    {
        if (!is_array($body->changes ?? null)) {
            return false;
        }
        foreach ($body->changes as $change) {
            if (!$change instanceof \stdClass
                || !is_string($change->owner ?? null)
                || !is_string($change->id ?? null)) {
                continue;
            }
            if (ActionMetadata::definition($change->owner, $change->id) === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads the path after /edit/action-metadata.
     *
     * Nothing lists every editable action. "batch" is the batch write.
     * {owner}/{id} reads or replaces one action's fields. {owner}/{id}/reset clears that action.
     * An owner or ID this server does not edit is an unknown path.
     *
     * @param list<string> $segments
     * @return array{kind: string, owner?: string, id?: string}|null
     */
    public static function readPath(array $segments): ?array
    {
        if ($segments === [] || $segments === ['']) {
            return ['kind' => 'list'];
        }
        if ($segments === ['batch']) {
            return ['kind' => 'batch'];
        }
        if (count($segments) < 2 || count($segments) > 3
            || !ActionMetadata::acceptsOwner($segments[0])
            || !ActionMetadata::acceptsActionId($segments[1])) {
            return null;
        }
        if (ActionMetadata::definition($segments[0], $segments[1]) === null) {
            return null;
        }
        if (count($segments) === 2) {
            return ['kind' => 'action', 'owner' => $segments[0], 'id' => $segments[1]];
        }

        return $segments[2] === 'reset'
            ? ['kind' => 'reset', 'owner' => $segments[0], 'id' => $segments[1]]
            : null;
    }

    /**
     * Returns the methods a path accepts.
     *
     * @param array{kind: string} $path
     * @return list<string>
     */
    public static function methods(array $path): array
    {
        return match ($path['kind']) {
            'list' => ['GET'],
            'action' => ['GET', 'PUT'],
            'batch', 'reset' => ['POST'],
            default => [],
        };
    }

    /**
     * Checks a write body and returns the changes it asks for.
     *
     * A field edit is {"expected_revision", "set", "reset"}. set is an object and reset is an
     * array of field names. An action reset is {"expected_revision"}. A batch is
     * {"changes": [ ... ]} where each item is one of those two shapes plus "owner" and "id".
     *
     * @return list<array{owner: string, id: string, expected_revision: int, reset_action: bool, set: array<string, mixed>, reset: list<string>}>
     * @throws InvalidArgumentException When the body is not one of those shapes or a value is not allowed.
     */
    public static function readBody(string|false $body, array $path): array
    {
        $values = self::object($body);
        if ($path['kind'] === 'reset') {
            self::exactKeys($values, ['expected_revision']);

            return [self::resetChange($path['owner'], $path['id'], self::revision($values->expected_revision))];
        }
        if ($path['kind'] === 'action') {
            return [self::fieldChange($path['owner'], $path['id'], $values, true)];
        }
        if ($path['kind'] !== 'batch') {
            throw new InvalidArgumentException('This route does not accept a request body.');
        }
        self::exactKeys($values, ['changes']);
        if (!is_array($values->changes) || !array_is_list($values->changes) || $values->changes === []) {
            throw new InvalidArgumentException('changes must be a non-empty array.');
        }
        if (count($values->changes) > self::MAX_BATCH) {
            throw new InvalidArgumentException('A batch can change at most ' . self::MAX_BATCH . ' actions.');
        }
        $changes = [];
        $seen = [];
        foreach ($values->changes as $index => $change) {
            if (!$change instanceof \stdClass) {
                throw new InvalidArgumentException('Each batch change must be an object.');
            }
            $keys = array_keys(get_object_vars($change));
            sort($keys);
            if ($keys !== ['expected_revision', 'id', 'owner', 'reset_action']
                && $keys !== ['expected_revision', 'id', 'owner', 'reset', 'set']) {
                throw new InvalidArgumentException('Each batch change must set fields or reset the action, and nothing else.');
            }
            $owner = self::batchAction($change->owner ?? null, $change->id ?? null, $index);
            if ($keys === ['expected_revision', 'id', 'owner', 'reset_action']) {
                if ($change->reset_action !== true) {
                    throw new InvalidArgumentException('reset_action must be true.');
                }
                $parsed = self::resetChange($owner['owner'], $owner['id'], self::revision($change->expected_revision));
            } else {
                $parsed = self::fieldChange($owner['owner'], $owner['id'], $change, false);
            }
            $key = $parsed['owner'] . "\0" . $parsed['id'];
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('Each action can change once in a batch.');
            }
            $seen[$key] = true;
            $changes[] = $parsed;
        }

        return $changes;
    }

    /**
     * Runs one checked request and returns its HTTP status and JSON body.
     *
     * @param array{kind: string, owner?: string, id?: string} $path
     * @param list<array{owner: string, id: string, expected_revision: int, reset_action: bool, set: array<string, mixed>, reset: list<string>}>|null $changes
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function answer(array $path, ?array $changes): array
    {
        if ($changes === null) {
            $rows = ActionMetadataDAO::readRows();
            if ($path['kind'] === 'list') {
                return ['status' => 200, 'body' => self::listBody($rows)];
            }
            $action = self::find($rows, (string) $path['owner'], (string) $path['id']);

            return ['status' => 200, 'body' => ['action' => $action]];
        }
        $result = ActionMetadataDAO::apply($changes);
        if ($result['outcome'] !== ActionMetadataDAO::ACCEPTED) {
            $body = [
                'error' => $result['reason'],
                'owner' => $result['owner'],
                'id' => $result['id'],
                'revision' => $result['revision'],
            ];
            if ($path['kind'] === 'batch') {
                $body['index'] = $result['index'];
            }
            if (isset($result['action'])) {
                $body['action'] = $result['action'];
            }

            return ['status' => 409, 'body' => $body];
        }
        if ($path['kind'] === 'batch') {
            return ['status' => 200, 'body' => ['actions' => $result['actions'], 'changed' => $result['changed']]];
        }

        return ['status' => 200, 'body' => ['action' => $result['actions'][0], 'changed' => $result['changed']]];
    }

    /**
     * Builds the list answer from stored rows and the declarations.
     *
     * @param list<array{owner: string, id: string, revision: int, overrides: mixed}> $rows
     * @return array{actions: list<array<string, mixed>>, unowned: list<array<string, mixed>>}
     */
    private static function listBody(array $rows): array
    {
        $actions = [];
        $known = [];
        foreach (ActionMetadata::definitions() as $definition) {
            $row = null;
            foreach ($rows as $candidate) {
                if ($candidate['owner'] === $definition['owner'] && $candidate['id'] === $definition['id']) {
                    $row = $candidate;
                    break;
                }
            }
            $known[$definition['owner'] . "\0" . $definition['id']] = true;
            $actions[] = ActionMetadata::project(
                $definition,
                $row['revision'] ?? 0,
                $row === null ? [] : $row['overrides']
            );
        }
        $unowned = [];
        foreach ($rows as $row) {
            // A row with no overrides keeps only an offer policy (ActionEligibility); it owns no field here.
            if (isset($known[$row['owner'] . "\0" . $row['id']])
                || ($row['overrides'] === [] && $row['owner'] === ActionMetadata::OWNER && ActionEligibility::fields($row['id']) !== null)) {
                continue;
            }
            $unowned[] = ActionMetadata::unowned($row['owner'], $row['id'], $row['revision']);
        }

        return ['actions' => $actions, 'unowned' => $unowned];
    }

    /**
     * Returns the projection of one declared action.
     *
     * @param list<array{owner: string, id: string, revision: int, overrides: mixed}> $rows
     * @return array<string, mixed>
     */
    private static function find(array $rows, string $owner, string $id): array
    {
        $definition = ActionMetadata::definition($owner, $id);
        if ($definition === null) {
            throw new InvalidArgumentException('The action is not editable.');
        }
        foreach ($rows as $row) {
            if ($row['owner'] === $owner && $row['id'] === $id) {
                return ActionMetadata::project($definition, $row['revision'], $row['overrides']);
            }
        }

        return ActionMetadata::project($definition, 0, []);
    }

    /**
     * Reads one field edit. The path already named the action when $pathOwned is true; a batch item carries owner and id too.
     *
     * @return array{owner: string, id: string, expected_revision: int, reset_action: bool, set: array<string, mixed>, reset: list<string>}
     */
    private static function fieldChange(string $owner, string $id, \stdClass $values, bool $pathOwned): array
    {
        $keys = $pathOwned ? ['expected_revision', 'reset', 'set'] : ['expected_revision', 'id', 'owner', 'reset', 'set'];
        self::exactKeys($values, $keys);
        $definition = ActionMetadata::definition($owner, $id);
        if ($definition === null) {
            throw new InvalidArgumentException('The action is not editable.');
        }
        if (!$values->set instanceof \stdClass) {
            throw new InvalidArgumentException('set must be an object.');
        }
        if (!is_array($values->reset) || !array_is_list($values->reset)) {
            throw new InvalidArgumentException('reset must be an array of field names.');
        }
        $set = get_object_vars($values->set);
        $reset = [];
        foreach ($values->reset as $name) {
            if (!is_string($name)) {
                throw new InvalidArgumentException('reset must be an array of field names.');
            }
            $reset[] = $name;
        }
        if (count($reset) !== count(array_unique($reset))) {
            throw new InvalidArgumentException('A field cannot be reset twice in the same change.');
        }
        ActionMetadata::checkEdit($definition, $set, $reset);

        return [
            'owner' => $owner,
            'id' => $id,
            'expected_revision' => self::revision($values->expected_revision),
            'reset_action' => false,
            'set' => $set,
            'reset' => $reset,
        ];
    }

    /**
     * @return array{owner: string, id: string, expected_revision: int, reset_action: bool, set: array<string, mixed>, reset: list<string>}
     */
    private static function resetChange(string $owner, string $id, int $revision): array
    {
        if (ActionMetadata::definition($owner, $id) === null) {
            throw new InvalidArgumentException('The action is not editable.');
        }

        return [
            'owner' => $owner,
            'id' => $id,
            'expected_revision' => $revision,
            'reset_action' => true,
            'set' => [],
            'reset' => [],
        ];
    }

    /**
     * Checks that set is an object and reset is a list of field names, without reading a declaration.
     *
     * @throws InvalidArgumentException When set or reset has the wrong shape.
     */
    private static function boundedAssignment(\stdClass $values): void
    {
        if (!$values->set instanceof \stdClass) {
            throw new InvalidArgumentException('set must be an object.');
        }
        if (!is_array($values->reset) || !array_is_list($values->reset)) {
            throw new InvalidArgumentException('reset must be an array of field names.');
        }
        $names = [];
        foreach ($values->reset as $name) {
            if (!is_string($name)) {
                throw new InvalidArgumentException('reset must be an array of field names.');
            }
            $names[] = $name;
        }
        if (count($names) !== count(array_unique($names))) {
            throw new InvalidArgumentException('A field cannot be reset twice in the same change.');
        }
    }

    /**
     * Decodes one JSON object, refusing nested values deeper than a batch change.
     *
     * @throws InvalidArgumentException When the body is not a JSON object within the size limit.
     */
    private static function object(string|false $body): \stdClass
    {
        if ($body === false || $body === '' || strlen($body) > self::MAX_BODY_BYTES || !str_starts_with(ltrim($body), '{')) {
            throw new InvalidArgumentException('The request body must be a JSON object of at most ' . self::MAX_BODY_BYTES . ' bytes.');
        }
        try {
            $values = json_decode($body, false, 5, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The request body must be one JSON object.');
        }
        if (!$values instanceof \stdClass) {
            throw new InvalidArgumentException('The request body must be one JSON object.');
        }

        return $values;
    }

    /**
     * Requires the object to have exactly these keys.
     *
     * @param list<string> $expected
     */
    private static function exactKeys(\stdClass $values, array $expected): void
    {
        $keys = array_keys(get_object_vars($values));
        $wanted = $expected;
        sort($keys);
        sort($wanted);
        if ($keys !== $wanted) {
            throw new InvalidArgumentException('The request body must have exactly: ' . implode(', ', $wanted) . '.');
        }
    }

    /**
     * Returns a JSON integer revision, including zero. Numeric strings are refused.
     */
    private static function revision(mixed $revision): int
    {
        if (!is_int($revision) || $revision < 0) {
            throw new InvalidArgumentException('expected_revision must be a non-negative integer.');
        }

        return $revision;
    }

    /**
     * Returns the owner and ID of one batch item, or refuses it without echoing the submitted text.
     *
     * @return array{owner: string, id: string}
     */
    private static function batchAction(mixed $owner, mixed $id, int $index): array
    {
        if (!is_string($owner) || !ActionMetadata::acceptsOwner($owner)
            || !is_string($id) || !ActionMetadata::acceptsActionId($id)
            || ActionMetadata::definition($owner, $id) === null) {
            throw new InvalidArgumentException('The action at changes[' . $index . '] is not editable.');
        }

        return ['owner' => $owner, 'id' => $id];
    }
}
