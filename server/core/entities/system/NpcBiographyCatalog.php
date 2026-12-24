<?php

/** Exposes immutable bundled biographies with their reviewed stable identity bindings. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\NpcBiographyImportDAO;
use Chim\Core\DbManager\Dao\NpcBiographyTemplateDAO;
use Chim\Core\DbManager\Editor\EditError;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use RuntimeException;

final class NpcBiographyCatalog
{
    /** Read the installed catalog. A reset uses the registered actor and base, including alternate quest placements. */
    public static function read(array $query): array
    {
        $name = $query['name'] ?? null;
        if (array_key_exists('character_id', $query)) {
            NpcBiographyTemplate::keys($query, ['character_id']);
            $characterId = filter_var($query['character_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($characterId === false) {
                throw new InvalidArgumentException('Expected a positive character ID.');
            }
            $target = NpcBiographyImportDAO::registeredTarget($characterId);
            if ($target === null) {
                throw EditError::notFound('No unambiguous stock biography matches the registered actor and base.');
            }
            $name = $target['npc_name'];
            $options = [];
        } elseif (array_key_exists('name', $query)) {
            NpcBiographyTemplate::keys($query, ['name']);
            if (!is_string($name) || $name === '' || !mb_check_encoding($name, 'UTF-8') || str_contains($name, "\0") || mb_strlen($name) > 128) {
                throw new InvalidArgumentException('Catalog name must be UTF-8 text of at most 128 characters.');
            }
            $options = [];
        } else {
            $options = NpcBiographyTemplate::pageOptions($query, false);
        }
        $result = NpcBiographyImportDAO::browseCatalog($name, $options);
        if ($name !== null && $result['item'] === null) {
            throw EditError::notFound('Bundled biography not found.');
        }
        if ($name !== null) {
            $result['item'] += self::binding($target ?? NpcBiographyImportDAO::bindings([$name])[$name] ?? null);
        }
        return ['source' => 'bundled', 'writable' => false, 'catalog_digest' => NpcBiographyImport::CATALOG_DIGEST] + $result;
    }

    /**
     * Pages every biography the library page lists: the stock (bundled) catalog and the saved, undeleted templates,
     * by name, each with its source (stock, custom from an upload, or manual typed in the editor). ?source= keeps one.
     * A stock entry carries the catalog's list columns and reviewed binding; a template carries its saved document.
     *
     * @return array{items: list<array<string, mixed>>, total: int, limit: int, offset: int, source: string}
     */
    public static function library(array $query): array
    {
        $source = $query['source'] ?? '';
        if (!is_string($source) || !in_array($source, ['', 'stock', 'custom', 'manual'], true)) {
            throw new InvalidArgumentException('source must be empty, stock, custom or manual.');
        }
        unset($query['source']);
        $options = NpcBiographyTemplate::pageOptions($query, false);
        $page = NpcBiographyImportDAO::browseLibrary($options, $source);
        $stockNames = [];
        foreach ($page['items'] as $entry) {
            if ($entry['source'] === 'stock') {
                $stockNames[] = $entry['name'];
            }
        }
        $stock = NpcBiographyImportDAO::libraryRows($stockNames);
        $items = [];
        foreach ($page['items'] as $entry) {
            if ($entry['source'] !== 'stock') {
                $items[] = NpcBiographyTemplateDAO::read((string) $entry['id']);
                continue;
            }
            $row = $stock[$entry['name']];
            $items[] = ['source' => 'stock'] + $row;
        }

        return ['items' => $items, 'total' => $page['total'], 'limit' => $options['limit'], 'offset' => $options['offset'], 'source' => $source];
    }

    /** Preserve the single target used when cloning a stock profile into an editable template. */
    public static function binding(?array $identity): array
    {
        return [
            'target' => $identity === null ? null : [
                'kind' => 'actor', 'plugin' => $identity['plugin'], 'formid' => $identity['refid'],
                'base_plugin' => $identity['base_plugin'], 'base_formid' => $identity['base_formid'],
            ],
            'binding_status' => $identity === null ? 'unmatched_in_reviewed_map' : 'reviewed_actor_and_base',
        ];
    }

    /** Keep one text per name and every reviewed actor/base pair. Never touch registered profiles or imports. */
    public static function sync(Connection $connection): void
    {
        if (!$connection->isTransactionActive()) {
            throw new RuntimeException('Refreshing stock biographies requires the migration transaction.');
        }
        $package = NpcBiographyImport::package();
        $names = [];
        foreach ($package['identities'] as $entry) {
            $names[$entry['npc_name']] = [
                'race' => $entry['race'],
                'reason' => $entry['exact_only'] ? 'exact_only' : null,
            ];
        }
        foreach ($package['unmappedRows'] as $entry) {
            $names[$entry['npc_name']] = [
                'race' => $entry['fallback_race'] ?? null,
                'reason' => isset($entry['fallback_race']) ? null : $entry['reason'],
            ];
        }
        foreach ($package['rows'] as $name => $row) {
            $names[$name]['npc_name'] = $name;
            $names[$name]['fields'] = $row;
        }
        $connection->executeStatement(
            'DELETE FROM core_npc_biography_name WHERE npc_name NOT IN (:names)',
            ['names' => array_keys($names)],
            ['names' => ArrayParameterType::STRING]
        );
        $connection->executeStatement(
            'INSERT INTO core_npc_biography_name (npc_name, race, reason, fields)
             SELECT * FROM jsonb_to_recordset(CAST(:rows AS jsonb)) AS m(npc_name text, race text, reason text, fields jsonb)
             ON CONFLICT (npc_name) DO UPDATE SET race = excluded.race, reason = excluded.reason, fields = excluded.fields
             WHERE core_npc_biography_name IS DISTINCT FROM excluded',
            ['rows' => json_encode(array_values($names), JSON_THROW_ON_ERROR)]
        );
        $bindings = json_encode($package['identities'], JSON_THROW_ON_ERROR);
        $connection->executeStatement(
            'DELETE FROM core_npc_biography_stock s WHERE NOT EXISTS (
                SELECT FROM jsonb_to_recordset(CAST(:rows AS jsonb)) AS m(plugin text, refid text)
                WHERE (m.plugin, m.refid) = (s.plugin, s.refid)
            )',
            ['rows' => $bindings]
        );
        $connection->executeStatement(
            'INSERT INTO core_npc_biography_stock (plugin, refid, base_plugin, base_formid, npc_name, race)
             SELECT * FROM jsonb_to_recordset(CAST(:rows AS jsonb)) AS m(
                 plugin text, refid text, base_plugin text, base_formid text, npc_name text, race text
             )
             ON CONFLICT (plugin, refid) DO UPDATE SET base_plugin = excluded.base_plugin, base_formid = excluded.base_formid,
                npc_name = excluded.npc_name, race = excluded.race
             WHERE core_npc_biography_stock IS DISTINCT FROM excluded',
            ['rows' => $bindings]
        );
        // The verified map also pins the text digest and version.
        $connection->executeStatement(
            'INSERT INTO core_npc_biography_catalog_state (identity_digest, placements) VALUES (?, ?)
             ON CONFLICT (singleton) DO UPDATE SET identity_digest = excluded.identity_digest, placements = excluded.placements
             WHERE core_npc_biography_catalog_state IS DISTINCT FROM excluded',
            [NpcBiographyImport::IDENTITY_DIGEST, count($package['identities'])]
        );
    }

    /** Reject a stale package before starting writers, including content-only releases. */
    public static function requireInstalled(Connection $connection, bool $checkCounts = false): void
    {
        // Ordinary requests check only the package stamp. Installation and health checks also count the rows.
        $where = 'identity_digest = ?';
        $params = [NpcBiographyImport::IDENTITY_DIGEST];
        if ($checkCounts) {
            $where .= ' AND placements = (SELECT count(*) FROM core_npc_biography_stock)
                        AND (SELECT count(*) FROM core_npc_biography_name) = ?';
            $params[] = NpcBiographyImport::CATALOG_ROWS;
        }
        if (!$connection->fetchOne("SELECT EXISTS (SELECT FROM core_npc_biography_catalog_state WHERE {$where})", $params)) {
            throw new RuntimeException('Bundled NPC biographies need updating. Stop writers and run php bin/migrate.php.');
        }
    }
}
