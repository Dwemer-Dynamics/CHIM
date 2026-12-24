<?php

/**
 * Lists the faction catalog for the Factions page and saves the user's name, description and visibility.
 *
 * What a faction is called and who may hear of it is worked out by
 * FactionCatalog, so searching and filtering happen here over every stored
 * faction. A large mod list stores a few thousand small rows, read with one
 * query. A change writes only the user's three values; null puts a value back
 * to the shipped or automatic one.
 */
declare(strict_types=1);

namespace Chim\Managers\FactionManager;

use Chim\Core\Entities\System\Faction;
use InvalidArgumentException;
use JsonException;

final class FactionEditor
{
    public const MAX_LIMIT = 500;
    public const MAX_BODY_BYTES = 8192;
    private const DEFAULT_LIMIT = 50;
    private const MAX_SEARCH_LENGTH = 80;
    private const ORDERS = ['name', 'members'];
    private const SOURCES = ['user', 'shipped', 'automatic'];
    // The members filter: factions with registered NPCs, or without (listed only by Send All Factions).
    private const USED = ['yes', 'no'];

    /**
     * Checks the list query and returns its filters and page.
     *
     * @param array<mixed> $query
     * @return array{q: string, plugin: string, visibility: string, source: string, used: string, order: string, limit: int, offset: int}
     * @throws InvalidArgumentException When an option is unknown or out of range.
     */
    public static function readListQuery(array $query): array
    {
        $known = ['q', 'plugin', 'visibility', 'source', 'used', 'order', 'limit', 'offset'];
        if (array_diff(array_keys($query), $known) !== [] || array_filter($query, static fn (mixed $value): bool => !is_string($value)) !== []) {
            throw new InvalidArgumentException('Unknown list option.');
        }
        $limit = self::number($query['limit'] ?? (string) self::DEFAULT_LIMIT, 1, self::MAX_LIMIT);
        $offset = self::number($query['offset'] ?? '0', 0, 1000000);
        $order = $query['order'] ?? 'name';
        if (!in_array($order, self::ORDERS, true)) {
            throw new InvalidArgumentException('Unknown order.');
        }

        return self::readFilters($query) + ['order' => $order, 'limit' => $limit, 'offset' => $offset];
    }

    /**
     * Checks the body of a change to one faction: any of name, description and visibility.
     *
     * @return array<string, string|null> The columns to write.
     * @throws InvalidArgumentException When the body is not an object of those fields with usable values.
     */
    public static function readPatch(string|false $raw): array
    {
        $body = self::object($raw);
        if ($body === [] || array_diff(array_keys($body), ['name', 'description', 'visibility']) !== []) {
            throw new InvalidArgumentException('Send any of name, description and visibility.');
        }
        $values = [];
        if (array_key_exists('name', $body)) {
            $values['custom_name'] = self::text($body['name'], FactionCatalog::MAX_NAME_LENGTH, 'name');
        }
        if (array_key_exists('description', $body)) {
            $values['custom_description'] = self::text($body['description'], FactionCatalog::MAX_DESCRIPTION_LENGTH, 'description');
        }
        if (array_key_exists('visibility', $body)) {
            $values['visibility'] = self::visibility($body['visibility']);
        }

        return $values;
    }

    /**
     * Checks the body of a change to every faction a filter finds: the filters, the new visibility and the reviewed count.
     *
     * @return array{filters: array{q: string, plugin: string, visibility: string, source: string, used: string}, set: ?string, expected: int}
     * @throws InvalidArgumentException When a field is missing, unknown or unusable.
     */
    public static function readBulk(string|false $raw): array
    {
        $body = self::object($raw);
        if (array_diff(array_keys($body), ['q', 'plugin', 'visibility', 'source', 'used', 'set', 'expected']) !== []
            || !array_key_exists('set', $body) || !is_int($body['expected'] ?? null) || $body['expected'] < 1) {
            throw new InvalidArgumentException('Send set, expected and the list filters.');
        }
        $filters = array_intersect_key($body, ['q' => true, 'plugin' => true, 'visibility' => true, 'source' => true, 'used' => true]);
        if (array_filter($filters, static fn (mixed $value): bool => !is_string($value)) !== []) {
            throw new InvalidArgumentException('The list filters must be text.');
        }

        return ['filters' => self::readFilters($filters), 'set' => self::visibility($body['set']), 'expected' => $body['expected']];
    }

    /**
     * Returns one page of the factions the filters find, with the plugin choices and the totals by visibility.
     *
     * @param array{q: string, plugin: string, visibility: string, source: string, used: string, order: string, limit: int, offset: int} $query
     * @return array<string, mixed>
     */
    public function page(array $query): array
    {
        $all = $this->items();
        $found = self::matching($all, $query);
        usort($found, $query['order'] === 'members'
            ? static fn (array $left, array $right): int => [$right['members'], $left['sort']] <=> [$left['members'], $right['sort']]
            : static fn (array $left, array $right): int => [$left['name'] === '', $left['sort'], $left['id']]
                <=> [$right['name'] === '', $right['sort'], $right['id']]);
        $plugins = array_values(array_unique(array_column($all, 'plugin')));
        sort($plugins);

        return [
            'total' => count($found),
            'items' => array_map(self::item(...), array_slice($found, $query['offset'], $query['limit'])),
            'plugins' => $plugins,
            'counts' => array_count_values(array_column($all, 'visibility')) + array_fill_keys(FactionCatalog::VISIBILITIES, 0),
        ];
    }

    /**
     * Saves the user's values of one faction and returns it, or null when it does not exist.
     *
     * @param array<string, string|null> $values
     * @return array<string, mixed>|null
     */
    public function update(int $id, array $values): ?array
    {
        if (Faction::saveUserValues([$id], $values) === 0) {
            return null;
        }
        foreach ($this->items() as $item) {
            if ($item['id'] === $id) {
                return ['item' => self::item($item)];
            }
        }

        return null;
    }

    /**
     * Sets the visibility of every faction the filters find, only while they still find the reviewed number.
     *
     * @param array{filters: array{q: string, plugin: string, visibility: string, source: string, used: string}, set: ?string, expected: int} $change
     * @return array{status: int, body: array<string, mixed>}
     */
    public function updateMatching(array $change): array
    {
        $ids = array_column(self::matching($this->items(), $change['filters']), 'id');
        if (count($ids) !== $change['expected']) {
            return ['status' => 409, 'body' => ['error' => 'list_changed', 'total' => count($ids)]];
        }

        return ['status' => 200, 'body' => ['updated' => Faction::saveUserValues($ids, ['visibility' => $change['set']])]];
    }

    /**
     * Returns every stored faction with its resolved values.
     *
     * @return list<array<string, mixed>>
     */
    private function items(): array
    {
        return array_map(static function (array $row): array {
            $faction = FactionCatalog::describe($row);

            return [
                'id' => (int) $row['id'],
                'plugin' => $row['plugin'],
                'local_formid' => $row['local_formid'],
                'game_name' => $row['game_name'],
                'editor_id' => $row['editor_id'],
                'name' => $faction['label'],
                'description' => $faction['description'],
                'visibility' => $faction['visibility'],
                'source' => $faction['source'],
                'vendor' => $faction['vendor'],
                'members' => (int) $row['members'],
                'custom_name' => $row['custom_name'],
                'custom_description' => $row['custom_description'],
                'sort' => mb_strtolower($faction['label'] !== '' ? $faction['label'] : $row['plugin'] . '|' . $row['local_formid']),
            ];
        }, Faction::findAllWithMemberCounts());
    }

    /**
     * Drops the sorting helper from an item.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function item(array $item): array
    {
        unset($item['sort']);

        return $item;
    }

    /**
     * Keeps the items every filter accepts. The search reads names, the editor ID, the plugin and the FormID.
     *
     * used "yes" keeps factions with at least one registered member, "no" those without.
     *
     * @param list<array<string, mixed>> $items
     * @param array{q: string, plugin: string, visibility: string, source: string, used: string} $filters
     * @return list<array<string, mixed>>
     */
    private static function matching(array $items, array $filters): array
    {
        $search = mb_strtolower($filters['q']);

        return array_values(array_filter($items, static function (array $item) use ($filters, $search): bool {
            foreach (['plugin', 'visibility', 'source'] as $field) {
                if ($filters[$field] !== '' && $item[$field] !== $filters[$field]) {
                    return false;
                }
            }
            if ($filters['used'] !== '' && ($item['members'] > 0) !== ($filters['used'] === 'yes')) {
                return false;
            }

            return $search === '' || str_contains(
                mb_strtolower($item['name'] . "\n" . $item['game_name'] . "\n" . ($item['editor_id'] ?? '') . "\n" . $item['plugin'] . '|' . $item['local_formid']),
                $search
            );
        }));
    }

    /**
     * Reads the five list filters; an absent or empty one accepts everything.
     *
     * @param array<mixed> $values
     * @return array{q: string, plugin: string, visibility: string, source: string, used: string}
     * @throws InvalidArgumentException When a filter is unknown or too long.
     */
    private static function readFilters(array $values): array
    {
        $search = trim($values['q'] ?? '');
        $plugin = trim($values['plugin'] ?? '');
        $visibility = $values['visibility'] ?? '';
        $source = $values['source'] ?? '';
        $used = $values['used'] ?? '';
        if (!mb_check_encoding($search . $plugin, 'UTF-8') || mb_strlen($search) > self::MAX_SEARCH_LENGTH || mb_strlen($plugin) > 255
            || ($visibility !== '' && !in_array($visibility, FactionCatalog::VISIBILITIES, true))
            || ($source !== '' && !in_array($source, self::SOURCES, true))
            || ($used !== '' && !in_array($used, self::USED, true))) {
            throw new InvalidArgumentException('A list filter is not valid.');
        }

        return ['q' => $search, 'plugin' => $plugin, 'visibility' => $visibility, 'source' => $source, 'used' => $used];
    }

    /**
     * Reads a whole number of the query within a range.
     *
     * @throws InvalidArgumentException When it is not such a number.
     */
    private static function number(string $value, int $minimum, int $maximum): int
    {
        if (preg_match('/\A(0|[1-9][0-9]{0,6})\z/', $value) !== 1 || (int) $value < $minimum || (int) $value > $maximum) {
            throw new InvalidArgumentException('A page option is out of range.');
        }

        return (int) $value;
    }

    /**
     * Decodes a request body that must be a JSON object.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException When it is not one.
     */
    private static function object(string|false $raw): array
    {
        try {
            $body = $raw === false || strlen($raw) > self::MAX_BODY_BYTES ? null : json_decode($raw, false, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $body = null;
        }
        if (!is_object($body)) {
            throw new InvalidArgumentException('The request body must be a JSON object.');
        }

        return get_object_vars($body);
    }

    /**
     * Returns a user's text as one trimmed line, or null when it is null or blank.
     *
     * @throws InvalidArgumentException When it is not text, has control characters or is too long.
     */
    private static function text(mixed $value, int $maxLength, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/\p{Cc}/u', $value) !== 0 || mb_strlen(trim($value)) > $maxLength) {
            throw new InvalidArgumentException("The {$field} must be one line of at most {$maxLength} characters.");
        }

        return trim($value) === '' ? null : trim($value);
    }

    /**
     * Accepts a visibility, or null for the shipped or automatic one.
     *
     * @throws InvalidArgumentException When it is neither.
     */
    private static function visibility(mixed $value): ?string
    {
        if ($value !== null && !in_array($value, FactionCatalog::VISIBILITIES, true)) {
            throw new InvalidArgumentException('Visibility must be public, secret, hidden or null.');
        }

        return $value;
    }
}
