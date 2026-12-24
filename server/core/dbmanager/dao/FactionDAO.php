<?php

/**
 * Reads and writes the faction catalog (core_faction) and the memberships of NPCs (core_npc_faction).
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

class FactionDAO
{
    private const COLUMNS = 'f.id, f.plugin, f.local_formid, f.game_name, f.is_vendor, f.editor_id, f.custom_name, f.custom_description, f.visibility';
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

    private static ?self $instance = null;

    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Gives the DAO the shared entity manager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /**
     * Stores the factions the game reported and returns their rows by "plugin|local_formid".
     *
     * A new faction is inserted and a known one takes the game's current name
     * and vendor flag; the user's values are never written here. Known and
     * unchanged factions cost one read however many there are.
     *
     * @param array<string, array{plugin: string, local_formid: string, game_name: string, is_vendor: bool}> $factions By key.
     * @return array<string, array<string, mixed>>
     */
    public static function synchronize(array $factions): array
    {
        if ($factions === []) {
            return [];
        }
        $connection = self::connection();
        $rows = self::readForms($connection, $factions);

        $missing = array_diff_key($factions, $rows);
        if ($missing !== []) {
            $values = [];
            $parameters = [];
            $types = [];
            foreach (array_values($missing) as $faction) {
                $values[] = '(?, ?, ?, ?)';
                array_push($parameters, $faction['plugin'], $faction['local_formid'], $faction['game_name'], $faction['is_vendor']);
                array_push($types, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BOOLEAN);
            }
            // Another registration may insert the same faction first; its row is read below.
            $connection->executeStatement(
                'INSERT INTO core_faction (plugin, local_formid, game_name, is_vendor) VALUES ' . implode(', ', $values)
                . ' ON CONFLICT (plugin, local_formid) DO NOTHING',
                $parameters,
                $types
            );
        }
        foreach (array_intersect_key($factions, $rows) as $key => $faction) {
            if ($rows[$key]['game_name'] === $faction['game_name'] && (bool) $rows[$key]['is_vendor'] === $faction['is_vendor']) {
                continue;
            }
            $connection->executeStatement(
                'UPDATE core_faction SET game_name = ?, is_vendor = ? WHERE id = ?',
                [$faction['game_name'], $faction['is_vendor'], $rows[$key]['id']],
                [ParameterType::STRING, ParameterType::BOOLEAN, ParameterType::INTEGER]
            );
            $rows[$key] = ['game_name' => $faction['game_name'], 'is_vendor' => $faction['is_vendor']] + $rows[$key];
        }

        return $missing === [] ? $rows : $rows + self::readForms($connection, $missing);
    }

    /**
     * Stores one batch of the game's faction export and counts what changed.
     *
     * Like synchronize(), a new faction is inserted and a known one takes the
     * game's name and vendor flag; an editor ID is written when the game sent
     * one. The user's values are never written. Every statement is an
     * idempotent upsert, so a batch the game sends again stores the same rows.
     *
     * @param array<string, array{plugin: string, local_formid: string, game_name: string, is_vendor: bool, editor_id: ?string}> $factions By key.
     * @return array{inserted: int, updated: int, unchanged: int}
     */
    public static function import(array $factions): array
    {
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        if ($factions === []) {
            return $counts;
        }
        $connection = self::connection();
        $rows = self::readForms($connection, $factions);

        $missing = array_diff_key($factions, $rows);
        if ($missing !== []) {
            $values = [];
            $parameters = [];
            $types = [];
            foreach (array_values($missing) as $faction) {
                $values[] = '(?, ?, ?, ?, ?)';
                array_push($parameters, $faction['plugin'], $faction['local_formid'], $faction['game_name'], $faction['is_vendor'], $faction['editor_id']);
                array_push($types, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BOOLEAN, ParameterType::STRING);
            }
            // A registration may insert the same faction first; it then counts as unchanged.
            $counts['inserted'] = (int) $connection->executeStatement(
                'INSERT INTO core_faction (plugin, local_formid, game_name, is_vendor, editor_id) VALUES ' . implode(', ', $values)
                . ' ON CONFLICT (plugin, local_formid) DO NOTHING',
                $parameters,
                $types
            );
            $counts['unchanged'] += count($missing) - $counts['inserted'];
        }
        foreach (array_intersect_key($factions, $rows) as $key => $faction) {
            $editorId = $faction['editor_id'] ?? $rows[$key]['editor_id'];
            if ($rows[$key]['game_name'] === $faction['game_name'] && (bool) $rows[$key]['is_vendor'] === $faction['is_vendor']
                && $rows[$key]['editor_id'] === $editorId) {
                ++$counts['unchanged'];
                continue;
            }
            $connection->executeStatement(
                'UPDATE core_faction SET game_name = ?, is_vendor = ?, editor_id = ? WHERE id = ?',
                [$faction['game_name'], $faction['is_vendor'], $editorId, $rows[$key]['id']],
                [ParameterType::STRING, ParameterType::BOOLEAN, ParameterType::STRING, ParameterType::INTEGER]
            );
            ++$counts['updated'];
        }

        return $counts;
    }

    /**
     * Returns how many factions the catalog holds.
     */
    public static function countAll(): int
    {
        return (int) self::connection()->fetchOne('SELECT COUNT(*) FROM core_faction');
    }

    /**
     * Returns the record of the last complete faction export, or null before the first one.
     *
     * @return array{export_id: ?string, load_order_fingerprint: ?string, game_factions: int, last_full_export_at: ?string}|null
     */
    public static function catalogState(): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT export_id, load_order_fingerprint, game_factions, last_full_export_at FROM core_faction_catalog_state WHERE id = 1'
        );
        if ($row === false) {
            return null;
        }
        $finished = $row['last_full_export_at'] === null ? null
            : (new DateTimeImmutable((string) $row['last_full_export_at']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

        return [
            'export_id' => $row['export_id'] === null ? null : (string) $row['export_id'],
            'load_order_fingerprint' => $row['load_order_fingerprint'] === null ? null : (string) $row['load_order_fingerprint'],
            'game_factions' => (int) $row['game_factions'],
            'last_full_export_at' => $finished,
        ];
    }

    /**
     * Records that a complete faction export finished: its ID, the plugins loaded then (as a fingerprint) and the catalog size.
     */
    public static function recordFullExport(?string $exportId, string $fingerprint, int $gameFactions, DateTimeImmutable $now): void
    {
        $connection = self::connection();
        $values = [
            'export_id' => $exportId,
            'load_order_fingerprint' => $fingerprint,
            'game_factions' => $gameFactions,
            'last_full_export_at' => $now->format(self::TIME_FORMAT),
            'updated_at' => $now->format(self::TIME_FORMAT),
        ];
        if ($connection->update('core_faction_catalog_state', $values, ['id' => 1]) === 0) {
            $connection->insert('core_faction_catalog_state', ['id' => 1] + $values);
        }
    }

    /**
     * Replaces the memberships of one NPC; memberships equal to the stored ones are not written.
     *
     * @param array<int, array{rank: int, crime: bool}> $memberships By faction ID.
     */
    public static function replaceMemberships(int $characterId, array $memberships): void
    {
        $connection = self::connection();
        $stored = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT faction_id, faction_rank, is_crime FROM core_npc_faction WHERE character_id = ?',
            [$characterId]
        ) as $row) {
            $stored[(int) $row['faction_id']] = ['rank' => (int) $row['faction_rank'], 'crime' => (bool) $row['is_crime']];
        }
        ksort($stored);
        ksort($memberships);
        if ($stored === $memberships) {
            return;
        }
        // An NPC's rows are one reading: a reader sees the earlier set or the new one, never a part of either.
        $connection->transactional(static function (Connection $connection) use ($characterId, $memberships): void {
            $connection->executeStatement('DELETE FROM core_npc_faction WHERE character_id = ?', [$characterId]);
            if ($memberships === []) {
                return;
            }
            $values = [];
            $parameters = [];
            $types = [];
            foreach ($memberships as $factionId => $membership) {
                $values[] = '(?, ?, ?, ?)';
                array_push($parameters, $characterId, $factionId, $membership['rank'], $membership['crime']);
                array_push($types, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::BOOLEAN);
            }
            $connection->executeStatement(
                'INSERT INTO core_npc_faction (character_id, faction_id, faction_rank, is_crime) VALUES ' . implode(', ', $values)
                . ' ON CONFLICT (character_id, faction_id) DO UPDATE SET faction_rank = EXCLUDED.faction_rank, is_crime = EXCLUDED.is_crime',
                $parameters,
                $types
            );
        });
    }

    /**
     * Returns the factions of each of these NPCs, with the membership's rank and crime flag.
     *
     * @param list<int> $characterIds
     * @return array<int, list<array<string, mixed>>> By character_id; an NPC without memberships is left out.
     */
    public static function findByCharacters(array $characterIds): array
    {
        if ($characterIds === []) {
            return [];
        }
        $rows = self::connection()->fetchAllAssociative(
            'SELECT m.character_id, m.faction_rank, m.is_crime, ' . self::COLUMNS
            . ' FROM core_npc_faction m JOIN core_faction f ON f.id = m.faction_id WHERE m.character_id IN (?) ORDER BY f.id',
            [$characterIds],
            [ArrayParameterType::INTEGER]
        );
        $factions = [];
        foreach ($rows as $row) {
            $factions[(int) $row['character_id']][] = $row;
        }

        return $factions;
    }

    /**
     * Returns the stored rows of these plugin and local FormID pairs by "plugin|local_formid".
     *
     * @param array<string, array{plugin: string, local_formid: string}> $factions By key.
     * @return array<string, array<string, mixed>>
     */
    public static function findByForms(array $factions): array
    {
        return $factions === [] ? [] : self::readForms(self::connection(), $factions);
    }

    /**
     * Returns every stored faction with the number of NPCs that belong to it.
     *
     * @return list<array<string, mixed>>
     */
    public static function findAllWithMemberCounts(): array
    {
        return self::connection()->fetchAllAssociative(
            'SELECT ' . self::COLUMNS . ', COUNT(m.character_id) AS members'
            . ' FROM core_faction f LEFT JOIN core_npc_faction m ON m.faction_id = f.id GROUP BY f.id ORDER BY f.id'
        );
    }

    /**
     * Writes the user's values of these factions and returns how many exist; a null value clears it.
     *
     * @param list<int> $ids
     * @param array<string, string|null> $values Any of custom_name, custom_description and visibility.
     */
    public static function saveUserValues(array $ids, array $values): int
    {
        $values = array_intersect_key($values, ['custom_name' => true, 'custom_description' => true, 'visibility' => true]);
        if ($ids === [] || $values === []) {
            return 0;
        }
        $assignments = array_map(static fn (string $column): string => "{$column} = ?", array_keys($values));

        return (int) self::connection()->executeStatement(
            'UPDATE core_faction SET ' . implode(', ', $assignments) . ' WHERE id IN (?)',
            [...array_values($values), $ids],
            [...array_fill(0, count($values), ParameterType::STRING), ArrayParameterType::INTEGER]
        );
    }

    /**
     * Reads the rows of these pairs with one query and keeps only the exact pairs.
     *
     * @param array<string, array{plugin: string, local_formid: string}> $factions By key.
     * @return array<string, array<string, mixed>>
     */
    private static function readForms(Connection $connection, array $factions): array
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT ' . self::COLUMNS . ' FROM core_faction f WHERE f.plugin IN (?) AND f.local_formid IN (?)',
            [
                array_values(array_unique(array_column($factions, 'plugin'))),
                array_values(array_unique(array_column($factions, 'local_formid'))),
            ],
            [ArrayParameterType::STRING, ArrayParameterType::STRING]
        );
        $found = [];
        foreach ($rows as $row) {
            $key = $row['plugin'] . '|' . $row['local_formid'];
            if (isset($factions[$key])) {
                $found[$key] = $row;
            }
        }

        return $found;
    }

    /**
     * Returns the shared connection, or fails when the database layer was not booted.
     */
    private static function connection(): Connection
    {
        if (self::$instance === null) {
            throw new \RuntimeException('FactionDAO is not configured.');
        }

        return self::$instance->entityManager->getConnection();
    }
}
