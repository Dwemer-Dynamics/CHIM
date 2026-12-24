<?php

/**
 * Checks and answers the stock Interact recipe routes of /api/v1/edit/interact-compositions, apart from HTTP.
 *
 * Only the chim recipes declared in code can be named. An edit sends the row
 * revision it last read: 0 when nothing is stored. false is a real enabled
 * value; a field is removed only by listing it in clear. Reset drops the stored
 * override and still advances the row revision. The answer is the shared projection:
 * default is the code recipe, supplied is the stored override, and effective
 * is the recipe the game list would publish. Admitted runs are not read or written.
 */
declare(strict_types=1);

namespace Chim\Managers\InteractManager;

use Chim\Core\DbManager\Dao\InteractCompositionDAO;
use Chim\Lib\LocalAccess;
use Chim\Lib\SameOriginRequest;
use InvalidArgumentException;
use JsonException;

final class InteractCompositionEditor
{
    public const MARKER = 'interact-compositions';

    /** A batch of step lists is larger than a flat metadata edit, and still bounded. */
    public const MAX_BODY_BYTES = 65536;

    /** Root, batch item, set, step list, step, and its requires list, with room for one more object. */
    private const MAX_JSON_DEPTH = 8;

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
     * Reads the path after /edit/interact-compositions.
     *
     * The recipe id is one segment, colon included, such as chim:mend.
     * batch is the batch write. {id}/reset clears that recipe's override.
     * An id this server does not declare, including a plugin id, is an unknown path.
     *
     * @param list<string> $segments
     * @return array{kind: string, id?: string}|null
     */
    public static function readPath(array $segments): ?array
    {
        if ($segments === [] || $segments === ['']) {
            return ['kind' => 'list'];
        }
        if ($segments === ['batch']) {
            return ['kind' => 'batch'];
        }
        if (count($segments) > 2 || !self::knownId($segments[0])) {
            return null;
        }
        if (count($segments) === 2) {
            return $segments[1] === 'reset'
                ? ['kind' => 'reset', 'id' => $segments[0]]
                : null;
        }

        return ['kind' => 'composition', 'id' => $segments[0]];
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
            'composition' => ['GET', 'PUT'],
            'batch', 'reset' => ['POST'],
            default => [],
        };
    }

    /**
     * Checks a write body and returns the changes it asks for.
     *
     * A field edit is {"expected_revision", "set", "clear"}. set is an object and clear is an
     * array of field names. A recipe reset is {"expected_revision"}. A batch is
     * {"changes": [ ... ]} where each item is one of those two shapes plus "id".
     * Free-text keys and plugin ids are refused here, before any row is locked.
     *
     * @param array{kind: string, id?: string} $path
     * @return list<array{id: string, expected_revision: int, reset_composition: bool, set: array<string, mixed>, clear: list<string>}>
     * @throws InvalidArgumentException When the body is not one of those shapes or a value is not allowed.
     */
    public static function readBody(string|false $body, array $path): array
    {
        $values = self::object($body);
        if ($path['kind'] === 'reset') {
            self::exactKeys($values, ['expected_revision']);

            return [self::resetChange((string) $path['id'], self::revision($values->expected_revision))];
        }
        if ($path['kind'] === 'composition') {
            return [self::fieldChange((string) $path['id'], $values, true)];
        }
        if ($path['kind'] !== 'batch') {
            throw new InvalidArgumentException('This route does not accept a request body.');
        }
        self::exactKeys($values, ['changes']);
        if (!is_array($values->changes) || !array_is_list($values->changes) || $values->changes === []) {
            throw new InvalidArgumentException('changes must be a non-empty array.');
        }
        if (count($values->changes) > InteractCompositionDAO::MAX_BATCH) {
            throw new InvalidArgumentException('A batch can change at most ' . InteractCompositionDAO::MAX_BATCH . ' compositions.');
        }
        $changes = [];
        $seen = [];
        foreach ($values->changes as $index => $change) {
            if (!$change instanceof \stdClass) {
                throw new InvalidArgumentException('Each batch change must be an object.');
            }
            $keys = array_keys(get_object_vars($change));
            sort($keys);
            if ($keys !== ['expected_revision', 'id', 'reset_composition']
                && $keys !== ['clear', 'expected_revision', 'id', 'set']) {
                throw new InvalidArgumentException('Each batch change must set fields or reset the composition, and nothing else.');
            }
            $id = self::batchId($change->id ?? null, $index);
            if ($keys === ['expected_revision', 'id', 'reset_composition']) {
                if ($change->reset_composition !== true) {
                    throw new InvalidArgumentException('reset_composition must be true.');
                }
                $parsed = self::resetChange($id, self::revision($change->expected_revision));
            } else {
                $parsed = self::fieldChange($id, $change, false);
            }
            if (isset($seen[$parsed['id']])) {
                throw new InvalidArgumentException('Each composition can change once in a batch.');
            }
            $seen[$parsed['id']] = true;
            $changes[] = $parsed;
        }

        return $changes;
    }

    /**
     * Runs one checked request and returns its HTTP status and JSON body.
     *
     * A refused write is 409 and names a stable reason. detail is the validator
     * code when the merged recipe was refused. The composition is the shared
     * projection of the row as it stands, so the caller can retry from it.
     *
     * @param array{kind: string, id?: string} $path
     * @param list<array{id: string, expected_revision: int, reset_composition: bool, set: array<string, mixed>, clear: list<string>}>|null $changes
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function answer(array $path, ?array $changes): array
    {
        if ($changes === null) {
            $projected = InteractCompositions::projectRows(InteractCompositionDAO::readRows());
            if ($path['kind'] === 'list') {
                return ['status' => 200, 'body' => ['compositions' => $projected['projections']]];
            }
            $composition = self::find($projected['projections'], (string) $path['id']);

            return ['status' => 200, 'body' => ['composition' => $composition]];
        }
        $result = InteractCompositionDAO::apply($changes);
        if ($result['outcome'] !== InteractCompositionDAO::ACCEPTED) {
            $body = [
                'error' => $result['reason'],
                'id' => $result['id'],
                'revision' => $result['revision'],
            ];
            if ($path['kind'] === 'batch') {
                $body['index'] = $result['index'];
            }
            if (isset($result['detail']) && is_string($result['detail'])) {
                $body['detail'] = $result['detail'];
            }
            $body['composition'] = $result['composition'];

            return ['status' => 409, 'body' => $body];
        }
        if ($path['kind'] === 'batch') {
            return ['status' => 200, 'body' => [
                'compositions' => $result['compositions'],
                'changed' => $result['changed'],
            ]];
        }

        return ['status' => 200, 'body' => [
            'composition' => $result['compositions'][0],
            'changed' => $result['changed'],
        ]];
    }

    /**
     * Returns the projection of one declared recipe from a list already built.
     *
     * @param list<array<string, mixed>> $projections
     * @return array<string, mixed>
     */
    private static function find(array $projections, string $id): array
    {
        foreach ($projections as $projection) {
            if (($projection['id'] ?? null) === $id) {
                return $projection;
            }
        }

        throw new InvalidArgumentException('The composition is not editable.');
    }

    /**
     * Reads one field edit. The path already named the recipe when $pathOwned is true.
     *
     * @return array{id: string, expected_revision: int, reset_composition: bool, set: array<string, mixed>, clear: list<string>}
     */
    private static function fieldChange(string $id, \stdClass $values, bool $pathOwned): array
    {
        $keys = $pathOwned ? ['clear', 'expected_revision', 'set'] : ['clear', 'expected_revision', 'id', 'set'];
        self::exactKeys($values, $keys);
        if (!self::knownId($id)) {
            throw new InvalidArgumentException('The composition is not editable.');
        }
        if (!$values->set instanceof \stdClass) {
            throw new InvalidArgumentException('set must be an object.');
        }
        $set = self::jsonValue($values->set);
        if (!is_array($set)) {
            throw new InvalidArgumentException('set must be an object.');
        }
        $clear = self::clearNames($values->clear ?? null);
        InteractCompositions::checkEdit(false, $set, $clear);

        return [
            'id' => $id,
            'expected_revision' => self::revision($values->expected_revision),
            'reset_composition' => false,
            'set' => $set,
            'clear' => $clear,
        ];
    }

    /**
     * Reads a full reset. The stored row stays, with no override, and its revision still advances.
     *
     * @return array{id: string, expected_revision: int, reset_composition: bool, set: array<string, mixed>, clear: list<string>}
     */
    private static function resetChange(string $id, int $revision): array
    {
        if (!self::knownId($id)) {
            throw new InvalidArgumentException('The composition is not editable.');
        }

        return [
            'id' => $id,
            'expected_revision' => $revision,
            'reset_composition' => true,
            'set' => [],
            'clear' => [],
        ];
    }

    /**
     * Reads clear as a list of field names, once each.
     *
     * @return list<string>
     */
    private static function clearNames(mixed $clear): array
    {
        if (!is_array($clear) || !array_is_list($clear)) {
            throw new InvalidArgumentException('clear must be an array of field names.');
        }
        $names = [];
        foreach ($clear as $name) {
            if (!is_string($name)) {
                throw new InvalidArgumentException('clear must be an array of field names.');
            }
            $names[] = $name;
        }
        if (count($names) !== count(array_unique($names))) {
            throw new InvalidArgumentException('A field cannot be cleared twice in the same change.');
        }

        return $names;
    }

    /**
     * Tells whether this server declares that stock recipe.
     */
    private static function knownId(string $id): bool
    {
        return InteractCompositions::editable($id);
    }

    /**
     * Decodes one JSON object, refusing a body that is nested deeper than a step list.
     *
     * @throws InvalidArgumentException When the body is not a JSON object within the size limit.
     */
    private static function object(string|false $body): \stdClass
    {
        if ($body === false || $body === '' || strlen($body) > self::MAX_BODY_BYTES || !str_starts_with(ltrim($body), '{')) {
            throw new InvalidArgumentException('The request body must be a JSON object of at most ' . self::MAX_BODY_BYTES . ' bytes.');
        }
        try {
            $values = json_decode($body, false, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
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
     * Returns a JSON integer revision, including zero. Numeric strings and decimals are refused.
     */
    private static function revision(mixed $revision): int
    {
        if (!is_int($revision) || $revision < 0) {
            throw new InvalidArgumentException('expected_revision must be a non-negative integer.');
        }

        return $revision;
    }

    /**
     * Returns the id of one batch item, or refuses it without echoing the submitted text.
     */
    private static function batchId(mixed $id, int $index): string
    {
        if (!is_string($id) || !self::knownId($id)) {
            throw new InvalidArgumentException('The composition at changes[' . $index . '] is not editable.');
        }

        return $id;
    }

    /**
     * Turns JSON objects into associative arrays and leaves lists as lists.
     *
     * A step list stays a list, so 15.25 remains a float and 25 remains an integer.
     */
    private static function jsonValue(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $converted = [];
            foreach (get_object_vars($value) as $key => $item) {
                $converted[$key] = self::jsonValue($item);
            }

            return $converted;
        }
        if (is_array($value)) {
            return array_map(self::jsonValue(...), $value);
        }

        return $value;
    }
}
