<?php

/** Projects description administration and serializes writes through the existing custom system entity. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\Entities\System\ItemDescriptionAdmin;
use Chim\Core\Entities\System\ItemDescriptionCustom;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class ItemDescriptionAdminDAO
{
    private static ?EntityManagerInterface $entityManager = null;
    // The text CHIM generated (ItemVision: custom rows with origin game or picture) is listed beside the catalog as
    // supplied text, with its origin as catalog_version, so the page labels it Generated; c holds only authored rows.
    // A row with no text is a picture CHIM tried and did not describe; the page never shows it.
    private const SUPPLIED = "SELECT plugin, baseid, name, description, reported_plugin, catalog_version FROM core_item_description WHERE description <> '' "
        . "UNION ALL SELECT g.plugin, g.baseid, COALESCE(g.name, ''), g.description, '', g.origin FROM core_item_description_custom g "
        . "WHERE g.origin IN ('game', 'picture') AND g.description <> '' AND NOT EXISTS (SELECT 1 FROM core_item_description m "
        . "WHERE m.plugin = g.plugin AND m.baseid = g.baseid AND m.description <> '')";
    private const COMBINED = '(SELECT plugin, baseid FROM (' . self::SUPPLIED . ') s UNION SELECT plugin, baseid FROM core_item_description_custom '
        . "WHERE origin NOT IN ('game', 'picture')) k "
        . 'LEFT JOIN (' . self::SUPPLIED . ') f ON f.plugin = k.plugin AND f.baseid = k.baseid '
        . "LEFT JOIN core_item_description_custom c ON c.plugin = k.plugin AND c.baseid = k.baseid AND c.origin NOT IN ('game', 'picture')";

    // Characters matched by the prompt's PCRE whitespace test. Strip them before taking the list preview.
    private const DESCRIPTION_WHITESPACE = "\u{0009}\u{000A}\u{000B}\u{000C}\u{000D}\u{0020}\u{0085}\u{00A0}\u{1680}\u{180E}"
        . "\u{2000}\u{2001}\u{2002}\u{2003}\u{2004}\u{2005}\u{2006}\u{2007}\u{2008}\u{2009}\u{200A}"
        . "\u{2028}\u{2029}\u{202F}\u{205F}\u{3000}";

    /** Uses the same configured connection as the existing description writers. */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /** Filters before fetching bounded previews, with stable paging inside one read snapshot. */
    public static function page(array $options): array
    {
        return self::transaction(false, static function (Connection $connection) use ($options): array {
            $where = $options['scope'] === 'custom' ? 'c.plugin IS NOT NULL' : '1 = 1';
            $parameters = [];
            // Source, as every library page names it: stock (no override), custom (override from an upload), manual (typed).
            if ($options['source'] === 'stock') {
                $where .= ' AND c.plugin IS NULL';
            } elseif ($options['source'] === 'custom' || $options['source'] === 'manual') {
                $where .= ' AND c.origin = :origin';
                $parameters['origin'] = $options['source'] === 'custom' ? 'import' : 'manual';
            }
            $name = "COALESCE(NULLIF(trim(c.name), ''), f.name)";
            if ($options['letter'] !== '') {
                $where .= " AND lower({$name}) LIKE :letter";
                $parameters['letter'] = strtolower($options['letter']) . '%';
            }
            if ($options['q'] !== '') {
                $where .= " AND (lower(k.plugin) LIKE :q ESCAPE '!' OR lower(k.baseid) LIKE :q ESCAPE '!' OR lower({$name}) LIKE :q ESCAPE '!' OR lower(c.tags) LIKE :q ESCAPE '!' OR lower(c.description) LIKE :q ESCAPE '!' OR lower(f.description) LIKE :q ESCAPE '!')";
                $parameters['q'] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($options['q'])) . '%';
            }
            $total = (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . self::COMBINED . ' WHERE ' . $where, $parameters);
            $parameters['supplied_whitespace'] = self::DESCRIPTION_WHITESPACE;
            $parameters['custom_whitespace'] = self::DESCRIPTION_WHITESPACE;
            // DESC reverses only the display name. plugin and baseid stay ascending, so equal names keep one tie order.
            $orderBy = $options['order'] === 'desc'
                ? ' ORDER BY lower(COALESCE(' . $name . ", '')) DESC, k.plugin, k.baseid"
                : ' ORDER BY lower(COALESCE(' . $name . ", '')), k.plugin, k.baseid";
            $items = $connection->fetchAllAssociative('SELECT k.plugin, k.baseid, c.tags, substr(' . $name . ', 1, 255) AS name, '
                . 'CASE WHEN c.plugin IS NOT NULL THEN 1 ELSE 0 END AS has_custom, '
                . 'CASE WHEN f.plugin IS NOT NULL THEN 1 ELSE 0 END AS has_supplied, c.origin AS custom_origin, f.catalog_version AS supplied_version, '
                . 'substr(f.description, 1, 200) AS supplied_preview, substr(c.description, 1, 200) AS custom_preview, '
                . 'substr(ltrim(f.description, :supplied_whitespace), 1, 200) AS supplied_text_preview, '
                . 'substr(ltrim(c.description, :custom_whitespace), 1, 200) AS custom_text_preview '
                . 'FROM ' . self::COMBINED . ' WHERE ' . $where . $orderBy
                . ' LIMIT ' . $options['limit'] . ' OFFSET ' . $options['offset'], $parameters);
            foreach ($items as &$item) {
                $item['has_custom'] = (bool) $item['has_custom'];
                $item['has_supplied'] = (bool) $item['has_supplied'];
                $item['source'] = 'stock';
                if ($item['has_custom']) {
                    $item['source'] = $item['custom_origin'] === 'import' ? 'custom' : 'manual';
                }
                $item['replaces_stock'] = $item['has_custom'] && $item['has_supplied'];
                // Text CHIM generated itself, so the page can tell it from the shipped catalog: game_text, picture or null.
                $item['supplied_origin'] = match ($item['supplied_version']) {
                    ItemDescriptionCustom::ORIGIN_GAME_TEXT => 'game_text',
                    ItemDescriptionCustom::ORIGIN_PICTURE => 'picture',
                    default => null,
                };
                unset($item['custom_origin'], $item['supplied_version']);
                $custom = $item['custom_text_preview'];
                $supplied = $item['supplied_text_preview'];
                if ($custom !== null && $custom !== '') {
                    $item['effective_source'] = 'custom';
                    $item['effective_preview'] = $custom;
                } elseif ($supplied !== null && $supplied !== '') {
                    $item['effective_source'] = 'supplied';
                    $item['effective_preview'] = $supplied;
                } else {
                    $item['effective_source'] = null;
                    $item['effective_preview'] = null;
                }
                unset($item['supplied_text_preview'], $item['custom_text_preview']);
            }
            return ['items' => $items, 'total' => $total, ...$options];
        });
    }

    /** Returns raw layers rather than guessing that an authored blank suppresses the supplied prompt text. */
    public static function entry(array $key): array
    {
        return self::transaction(false, static fn (Connection $connection): array => self::readEntry($connection, $key));
    }

    /** Excludes all custom writers, including the pre-existing CLI/system writer, before checking a revision. */
    public static function change(array $row, ?string $revision, bool $remove): array
    {
        return self::transaction(true, static function (Connection $connection) use ($row, $revision, $remove): array {
            $current = self::readEntry($connection, $row);
            if ($current['revision'] !== $revision) {
                throw EditError::conflict('This override changed. Reload and review it again.');
            }
            if ($remove) {
                if ($current['custom'] === null) {
                    throw EditError::notFound('There is no authored override to remove.');
                }
                ItemDescriptionCustom::remove($row['plugin'], $row['baseid']);
            } else {
                ItemDescriptionCustom::put($row['plugin'], $row['baseid'], $row['name'], $row['description'], new DateTimeImmutable('now', new DateTimeZone('UTC')), 'manual', $row['tags'] ?? null);
            }
            return self::readEntry($connection, $row);
        });
    }

    /** Returns the complete bounded authored snapshot, excluding internal revision timestamps. */
    public static function export(): array
    {
        return self::transaction(false, static fn (Connection $connection): array => self::publicRows(self::snapshot($connection)));
    }

    /**
     * Binds the reviewed input and complete saved state to a digest; applies all writes or none.
     *
     * An upload never replaces a description typed in the editor (Manual) unless $replaceManual is set: a differing
     * row for such a key is left as it is and counted as "protected" (its keys listed). The flag is part of the
     * reviewed digest, so the apply does exactly what the review showed.
     */
    public static function transfer(array $rows, bool $apply, bool $reset, ?string $expectedDigest, bool $replaceManual = false): array
    {
        return self::transaction($apply, static function (Connection $connection) use ($rows, $apply, $reset, $expectedDigest, $replaceManual): array {
            $stored = self::snapshot($connection);
            $byKey = [];
            foreach ($stored as $item) {
                $byKey[$item['plugin'] . '|' . $item['baseid']] = $item;
            }
            // Older four-column exports and creator CSVs can omit fields. Preview the exact merged values.
            foreach ($rows as $index => $incoming) {
                $old = $byKey[$incoming['plugin'] . '|' . $incoming['baseid']] ?? [];
                $rows[$index] = array_replace([
                    'plugin' => $incoming['plugin'],
                    'baseid' => $incoming['baseid'],
                    'name' => $old['name'] ?? null,
                    'description' => $old['description'] ?? null,
                    'tags' => $old['tags'] ?? '',
                ], $incoming);
            }
            $digest = hash('sha256', json_encode([$reset ? 'reset' : ($replaceManual ? 'import+manual' : 'import'), $rows, $stored], JSON_THROW_ON_ERROR));
            if ($apply && !hash_equals($digest, $expectedDigest ?? '')) {
                throw EditError::conflict('Items or import contents changed. Preview again.');
            }
            $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'protected' => 0, 'removed' => $reset ? count($stored) : 0];
            $protectedKeys = [];
            foreach ($rows as $row) {
                $outcome = self::importOutcome($byKey[$row['plugin'] . '|' . $row['baseid']] ?? null, $row, $replaceManual);
                $counts[$outcome]++;
                if (!$reset && $outcome === 'protected') {
                    $protectedKeys[] = ['plugin' => $row['plugin'], 'baseid' => $row['baseid']];
                }
            }
            if (!$reset) {
                $merged = $byKey;
                foreach ($rows as $row) {
                    // Reserve timestamp space too, so a successful import remains completely exportable.
                    $merged[$row['plugin'] . '|' . $row['baseid']] = [...$row,
                        'created_at' => str_repeat('0', 64), 'updated_at' => str_repeat('0', 64)];
                }
                if (count($merged) > ItemDescriptionAdmin::MAX_TRANSFER_ROWS
                    || strlen(json_encode(array_values($merged), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > ItemDescriptionAdmin::MAX_TRANSFER_BYTES) {
                    throw EditError::invalid('The merged description set would exceed the complete transfer limit.');
                }
            }
            if ($apply) {
                $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                if ($reset) {
                    foreach ($stored as $row) {
                        ItemDescriptionCustom::remove($row['plugin'], $row['baseid']);
                    }
                } else {
                    foreach ($rows as $row) {
                        $outcome = self::importOutcome($byKey[$row['plugin'] . '|' . $row['baseid']] ?? null, $row, $replaceManual);
                        if ($outcome === 'inserted' || $outcome === 'updated') {
                            ItemDescriptionCustom::put($row['plugin'], $row['baseid'], $row['name'], $row['description'], $now, 'import', $row['tags']);
                        }
                    }
                }
            }
            return ['applied' => $apply, 'preview_digest' => $digest, ...$counts,
                'kept' => $reset ? 0 : count($stored) - $counts['updated'] - $counts['unchanged'] - $counts['protected'],
                'protected_keys' => $protectedKeys, 'replace_manual' => $replaceManual,
                'rows' => $rows, 'backup' => ['format' => 'chim-item-descriptions-1', 'rows' => self::publicRows($stored)]];
        });
    }

    /**
     * Says what an uploaded row does to the saved override of its key: inserted, unchanged, updated, or protected
     * when the saved one was typed in the editor (Manual) and differs, which an upload replaces only with $replaceManual.
     *
     * @param array<string, mixed>|null $old
     * @param array<string, mixed> $row
     */
    private static function importOutcome(?array $old, array $row, bool $replaceManual): string
    {
        if ($old === null) {
            return 'inserted';
        }
        if ($old['name'] === $row['name'] && $old['description'] === $row['description'] && $old['tags'] === $row['tags']) {
            return 'unchanged';
        }
        if (!$replaceManual && ($old['origin'] ?? 'manual') === 'manual') {
            return 'protected';
        }

        return 'updated';
    }

    /**
     * Preflights stored size in SQL, so complete exports and destructive reviews never truncate or overfetch.
     *
     * Only authored rows (manual, import) are exported, imported over and reset; the generated ones CHIM keeps
     * changing in the background (ItemVision) stay out, so a reviewed digest still matches at apply time.
     */
    private static function snapshot(Connection $connection): array
    {
        $sizes = array_map(static fn (string $field): string => 'COALESCE('
            . (self::postgres($connection) ? "octet_length({$field})" : "length(CAST({$field} AS blob))") . ', 0)', ['plugin', 'baseid', 'name', 'description', 'tags']);
        $summary = $connection->fetchAssociative('SELECT COUNT(*) AS rows, COALESCE(SUM(' . implode(' + ', $sizes)
            . "), 0) AS bytes FROM core_item_description_custom WHERE origin NOT IN ('game', 'picture')");
        if ((int) $summary['rows'] > ItemDescriptionAdmin::MAX_TRANSFER_ROWS || (int) $summary['bytes'] > ItemDescriptionAdmin::MAX_TRANSFER_BYTES) {
            throw EditError::invalid('Complete description transfer exceeds 10000 rows or 4 MiB; no partial result is available.');
        }
        $rows = $connection->fetchAllAssociative('SELECT plugin, baseid, name, description, tags, created_at, updated_at, origin FROM core_item_description_custom '
            . "WHERE origin NOT IN ('game', 'picture') ORDER BY plugin, baseid");
        if (strlen(json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > ItemDescriptionAdmin::MAX_TRANSFER_BYTES) {
            throw EditError::invalid('Complete description transfer exceeds 4 MiB encoded; no partial result is available.');
        }
        return $rows;
    }

    /** Reads one key with a size preflight; the revision tracks authored content and precise timestamps. */
    private static function readEntry(Connection $connection, array $key): array
    {
        $parameters = ['plugin' => $key['plugin'], 'baseid' => $key['baseid']];
        $fields = ['f.name', 'f.description', 'f.reported_plugin', 'f.catalog_version', 'c.name', 'c.description', 'c.tags'];
        $size = implode(' + ', array_map(static fn (string $field): string => "COALESCE(length({$field}), 0)", $fields));
        $columns = array_map(static fn (string $field): string => "CASE WHEN ({$size}) <= 262144 THEN {$field} ELSE NULL END AS "
            . str_replace('.', '_', $field), $fields);
        $found = $connection->fetchAssociative('SELECT (' . $size . ') AS characters, f.plugin AS supplied_key, c.plugin AS custom_key, '
            . implode(', ', $columns) . ', c.created_at, c.updated_at, c.origin AS custom_origin FROM ' . self::COMBINED
            . ' WHERE k.plugin = :plugin AND k.baseid = :baseid', $parameters);
        if ($found !== false && (int) $found['characters'] > 262144) {
            throw EditError::invalid('Description detail exceeds the safe read limit; no partial text is returned.');
        }
        $supplied = $found === false || $found['supplied_key'] === null ? null : ['name' => $found['f_name'], 'description' => $found['f_description'],
            'reported_plugin' => $found['f_reported_plugin'], 'catalog_version' => $found['f_catalog_version']];
        $custom = $found === false || $found['custom_key'] === null ? null : ['name' => $found['c_name'], 'description' => $found['c_description'], 'tags' => $found['c_tags'],
            'created_at' => $found['created_at'], 'updated_at' => $found['updated_at']];
        // source: stock (no override), custom (uploaded) or manual (typed); kept out of the revision.
        $source = 'stock';
        if ($custom !== null) {
            $source = $found['custom_origin'] === 'import' ? 'custom' : 'manual';
        }
        return [...$parameters, 'supplied' => $supplied, 'custom' => $custom, 'source' => $source,
            'revision' => $custom === null ? null : hash('sha256', json_encode($custom, JSON_THROW_ON_ERROR))];
    }

    /** Removes revision metadata from portable authored data without changing nulls or whitespace. */
    private static function publicRows(array $rows): array
    {
        return array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['plugin', 'baseid', 'name', 'description', 'tags'])), $rows);
    }

    /** Provides one snapshot for reads or a lock held across revision checks and existing system writes. */
    private static function transaction(bool $write, callable $work): mixed
    {
        $connection = (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Description administration needs its own transaction.');
        }
        return $connection->transactional(static function (Connection $connection) use ($write, $work): mixed {
            if (self::postgres($connection)) {
                if ($write) {
                    $connection->executeStatement('LOCK TABLE core_item_description_custom IN SHARE ROW EXCLUSIVE MODE');
                } else {
                    $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                }
            } elseif (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
                throw new LogicException('Description administration requires PostgreSQL or SQLite.');
            }
            return $work($connection);
        });
    }

    /** Selects supported SQL byte-length expressions without relying on connection-global settings. */
    private static function postgres(Connection $connection): bool
    {
        return $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }
}
