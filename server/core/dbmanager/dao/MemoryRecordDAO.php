<?php

/** Projects bounded administrative memory records, and creates, replaces or clears one NPC's middle-term summaries. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\Entities\System\MemoryRecords;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\WorldManager\WorldManager;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use RuntimeException;

final class MemoryRecordDAO
{
    private static ?EntityManagerInterface $entityManager = null;

    /** Uses the shared connection without changing MemoryDAO or the worker contract. */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /** Applies ownership and timeline predicates before reading previews or full private text. */
    public static function read(string $scope, array $options, ?string $id): ?array
    {
        $connection = (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Memory record reads need their own transaction.');
        }
        return $connection->transactional(static function (Connection $connection) use ($scope, $options, $id): ?array {
            $platform = $connection->getDatabasePlatform();
            $postgres = $platform instanceof PostgreSQLPlatform;
            if ($postgres) {
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } elseif (!$platform instanceof SQLitePlatform) {
                throw new RuntimeException('Memory record reads require PostgreSQL or SQLite.');
            }
            if ($connection->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = ?', [$scope]) === false) {
                return null;
            }
            $where = 'm.playthrough_id = :scope';
            $parameters = ['scope' => $scope];
            if ($options['owner'] === 'public') {
                $where .= ' AND m.owner_character_id IS NULL';
            } elseif ($options['owner'] !== 'all') {
                $where .= ' AND m.owner_character_id = :owner';
                $parameters['owner'] = $options['owner'];
            }
            $arrayType = $postgres ? 'jsonb_typeof(m.character_ids)' : 'json_type(m.character_ids)';
            $arrayLength = $postgres ? 'jsonb_array_length(m.character_ids)' : 'json_array_length(m.character_ids)';
            if ($options['character'] !== '') {
                $where .= ' AND ' . self::membershipSql($postgres, 'character', 'characters');
                $parameters[$postgres ? 'characters' : 'character'] = $postgres ? json_encode([(int) $options['character']]) : $options['character'];
            }
            if ($options['known_by'] !== '') {
                $where .= ' AND ' . self::knownBySql($postgres);
                $parameters += self::knownByParameters($postgres, $options['known_by']);
            }
            if ($options['q'] !== '') {
                $where .= " AND (lower(m.text) LIKE :q ESCAPE '!' OR lower(m.tags) LIKE :q ESCAPE '!')";
                $parameters['q'] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($options['q'])) . '%';
            }
            if ($options['source'] !== '') {
                $where .= ' AND m.source_type = :source';
                $parameters['source'] = $options['source'];
            }
            if (($options['status'] ?? 'active') !== 'all') {
                $where .= ' AND m.status = :status';
                $parameters['status'] = $options['status'] ?? 'active';
            } else {
                // The markers of windows with no dialogue hold no memory, so even "all" leaves them out.
                $where .= " AND m.status <> 'skipped'";
            }
            if ($id !== null) {
                $where .= ' AND m.id = :id';
                $parameters['id'] = $id;
                $length = $postgres ? 'octet_length' : 'length';
                $bytes = [];
                foreach (['text', 'tags', 'source_type', 'source_key', 'character_ids'] as $field) {
                    $cast = $postgres ? 'TEXT' : 'BLOB';
                    $bytes[] = $length . '(CAST(m.' . $field . ' AS ' . $cast . '))';
                }
                $size = $connection->fetchOne('SELECT ' . implode(' + ', $bytes) . ' FROM core_memory m WHERE ' . $where, $parameters);
                if ($size !== false && (int) $size > MemoryRecords::MAX_DETAIL_BYTES) {
                    throw EditError::invalid('This memory exceeds the 1 MiB detail budget. No partial detail was returned.');
                }
            }
            $total = (int) $connection->fetchOne('SELECT count(*) FROM core_memory m WHERE ' . $where, $parameters);
            $fields = $id === null
                ? "substr(m.source_type,1,128) AS source_type, substr(m.source_key,1,160) AS source_key_preview, substr(m.text,1,400) AS text_preview, substr(m.tags,1,200) AS tags_preview"
                : 'm.source_type, m.source_key, m.text, m.tags, CAST(m.source_id_from AS TEXT) AS source_id_from, '
                    . 'CAST(m.source_id_to AS TEXT) AS source_id_to, CAST(m.character_ids AS TEXT) AS character_ids_json';
            $items = $connection->fetchAllAssociative('SELECT CAST(m.id AS TEXT) AS memory_id, m.playthrough_id, '
                . 'CAST(m.gamets AS TEXT) AS gamets, CAST(m.gametm AS TEXT) AS gametm, CAST(m.from_gamets AS TEXT) AS from_gamets, '
                . 'm.episode, m.owner_character_id, substr(n.canonical_name,1,200) AS owner_name, '
                . 'CAST(m.location_id AS TEXT) AS location_id, substr(l.name,1,200) AS location_name, m.created_at, '
                . 'substr(m.emotion,1,64) AS emotion, m.importance, substr(m.memory_type,1,64) AS memory_type, m.status, m.revision, '
                . "CASE WHEN {$arrayType} = 'array' THEN {$arrayLength} ELSE NULL END AS character_count, " . $fields
                . ' FROM core_memory m LEFT JOIN core_npc n ON n.character_id = m.owner_character_id '
                . 'LEFT JOIN core_location l ON l.location_id = m.location_id WHERE ' . $where
                . ' ORDER BY m.gamets DESC, m.gametm DESC, m.id DESC LIMIT ' . ($id === null ? $options['limit'] : 1)
                . ' OFFSET ' . ($id === null ? $options['offset'] : 0), $parameters);
            foreach ($items as &$item) {
                foreach (['memory_id', 'gamets', 'gametm', 'from_gamets', 'location_id', 'source_id_from', 'source_id_to'] as $field) {
                    if (array_key_exists($field, $item) && $item[$field] !== null) {
                        $item[$field] = (string) $item[$field];
                    }
                }
                $item['owner_character_id'] = $item['owner_character_id'] === null ? null : (int) $item['owner_character_id'];
                $item['episode'] = (int) $item['episode'];
                $item['revision'] = (int) $item['revision'];
                $item['importance'] = round((float) $item['importance'], 3);
                $item['character_count'] = $item['character_count'] === null ? null : (int) $item['character_count'];
                $item['visibility'] = $item['owner_character_id'] === null ? 'public' : 'private';
                $item['clock'] = WorldManager::clock((int) $item['gamets']);
                $item['created_at'] = (new DateTimeImmutable($item['created_at']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
            }
            unset($item);
            return $id === null ? ['playthrough_id' => $scope, 'items' => $items, 'total' => $total, 'limit' => $options['limit'], 'offset' => $options['offset']]
                : ['playthrough_id' => $scope, 'item' => $items[0] ?? null];
        });
    }

    /**
     * Returns at most MAX_CHARACTERS catalog names after confirming the playthrough exists.
     *
     * @return array{playthrough_id: string, characters: list<array{id: string, name: string}>}|null
     */
    public static function characters(string $scope, string $q): ?array
    {
        return self::readOnly(static function (Connection $connection, bool $postgres) use ($scope, $q): ?array {
            if ($connection->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = ?', [$scope]) === false) {
                return null;
            }
            $where = '1 = 1';
            $parameters = [];
            if ($q !== '') {
                $where = "lower(canonical_name) LIKE :q ESCAPE '!'";
                $parameters['q'] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($q)) . '%';
            }
            $rows = $connection->fetchAllAssociative(
                'SELECT CAST(character_id AS TEXT) AS id, substr(canonical_name, 1, 200) AS name FROM core_npc WHERE ' . $where
                . ' ORDER BY canonical_name, character_id LIMIT ' . MemoryRecords::MAX_CHARACTERS,
                $parameters
            );
            $characters = [];
            foreach ($rows as $row) {
                $characters[] = ['id' => (string) $row['id'], 'name' => (string) $row['name']];
            }

            return ['playthrough_id' => $scope, 'characters' => $characters];
        });
    }

    /**
     * Returns stored digest versions only when this playthrough is active and the character exists.
     *
     * @return array{playthrough_id: string, character_id: string, digests: list<array{gamets: string, text: string}>}|null
     */
    public static function digests(string $scope, string $characterId): ?array
    {
        return self::readOnly(static function (Connection $connection, bool $postgres) use ($scope, $characterId): ?array {
            $playthrough = $connection->fetchAssociative('SELECT active FROM core_playthrough WHERE playthrough_id = ?', [$scope]);
            if ($playthrough === false) {
                return null;
            }
            if (!self::isActive($playthrough['active'])) {
                throw EditError::notFound('Recollections are only available for the active playthrough.');
            }
            $row = $connection->fetchAssociative(
                'SELECT ' . ($postgres
                    ? "extended_data->'middle_term_memory'"
                    : "json_extract(extended_data, '$.middle_term_memory')")
                . ' AS summaries FROM core_npc WHERE character_id = :id',
                ['id' => $characterId]
            );
            if ($row === false) {
                throw EditError::notFound('Character not found.');
            }
            $stored = $row['summaries'];
            $digests = self::digestVersions(is_string($stored) ? $stored : ($stored === null ? 'null' : json_encode($stored, JSON_THROW_ON_ERROR)));

            return ['playthrough_id' => $scope, 'character_id' => $characterId, 'digests' => $digests];
        });
    }

    /**
     * Replaces the latest text summary when it is still the expected key and text.
     *
     * The control row is locked shared first, then the active playthrough row
     * shared, then the NPC row. That is the order a save, load or switch uses
     * before it changes NPC rows, so this edit cannot sit between those locks.
     * Null when the playthrough does not exist. Nothing is inserted or removed:
     * no stored text summary is a 404, and a moved latest key or text is a 409.
     * A JSON array is read by index. Only a different text rewrites it as an
     * object with those same indexes; the same text or a stale witness does not.
     *
     * @return array{playthrough_id: string, character_id: string, digests: list<array{gamets: string, text: string}>}|null
     */
    public static function replaceLatestDigest(string $scope, string $characterId, string $expectedGamets, string $expectedText, string $text): ?array
    {
        return self::changeDigests($scope, $characterId, static function (
            Connection $connection,
            bool $postgres,
            mixed $extended,
            mixed $middle,
            array $digests,
            bool $extendedUnreadable
        ) use ($scope, $characterId, $expectedGamets, $expectedText, $text): array {
            unset($extended, $extendedUnreadable);
            if ($digests === []) {
                throw EditError::notFound('No recollections are stored for this character.');
            }
            $latest = $digests[array_key_last($digests)];
            if ($latest['gamets'] !== $expectedGamets || $latest['text'] !== $expectedText) {
                throw EditError::conflict('The latest version of recollections no longer matches.');
            }
            $bytes = strlen($text) - strlen($latest['text']);
            foreach ($digests as $digest) {
                $bytes += strlen($digest['text']);
            }
            if ($bytes > MemoryRecords::MAX_DETAIL_BYTES) {
                throw EditError::invalid('Stored digests exceed the 1 MiB detail budget. No partial digest list was returned.');
            }
            if ($text !== $expectedText) {
                // The key is digits only, checked before this transaction, so it can be quoted as its own JSON key.
                $key = $expectedGamets;
                if (self::isLegacyArray($middle)) {
                    self::writeLegacyArray($connection, $postgres, $characterId, $key, $expectedText, $text);
                } else {
                    $updated = $postgres
                        ? $connection->executeStatement(
                            "UPDATE core_npc SET extended_data = jsonb_set(extended_data, ARRAY['middle_term_memory', '{$key}'], to_jsonb(CAST(:text AS text)), false) "
                            . "WHERE character_id = :id AND extended_data->'middle_term_memory'->>'{$key}' = :expected",
                            ['text' => $text, 'id' => $characterId, 'expected' => $expectedText]
                        )
                        : $connection->executeStatement(
                            'UPDATE core_npc SET extended_data = json_set(extended_data, :path, :text) '
                            . 'WHERE character_id = :id AND json_extract(extended_data, :path) = :expected',
                            ['path' => '$.middle_term_memory."' . $key . '"', 'text' => $text, 'id' => $characterId, 'expected' => $expectedText]
                        );
                    if ($updated !== 1) {
                        throw EditError::conflict('The latest version of recollections no longer matches.');
                    }
                }
            }
            $digests[array_key_last($digests)]['text'] = $text;

            return ['playthrough_id' => $scope, 'character_id' => $characterId, 'digests' => $digests];
        });
    }

    /**
     * Stores text at key 0 when the locked row has no editable numeric text summary.
     *
     * Uses the same control, active-playthrough and NPC locks as a latest-text
     * replacement. Null when the playthrough does not exist. A numeric text
     * key, any value already at key 0, a non-empty array, or another middle-term
     * value that is not an object is a 409 and writes nothing. An empty array
     * is replaced by the key-0 object. Key 0 is the donor's initial slot.
     * The worker's cursor is the maximum numeric key in that object, whether
     * or not the value is text, so a stored 0 is coverage through game time 0
     * and this method does not change that rule. A non-text 0 is left as stored.
     *
     * @return array{playthrough_id: string, character_id: string, digests: list<array{gamets: string, text: string}>}|null
     */
    public static function createInitialDigest(string $scope, string $characterId, string $text): ?array
    {
        return self::changeDigests($scope, $characterId, static function (
            Connection $connection,
            bool $postgres,
            mixed $extended,
            mixed $middle,
            array $digests,
            bool $extendedUnreadable
        ) use ($scope, $characterId, $text): array {
            if ($digests !== []) {
                throw EditError::conflict('Recollections are already stored for this character.');
            }
            // The ordinary editor can store an empty document as a JSON list.
            if ($extended === []) {
                $extended = null;
            }
            if ($extendedUnreadable || ($extended !== null && !$extended instanceof \stdClass)) {
                throw EditError::conflict('Stored extended data is not an object. Nothing was written.');
            }
            if (is_array($middle)) {
                if ($middle !== [] || !self::isLegacyArray($middle)) {
                    throw EditError::conflict('Stored recollections must be a JSON object. Nothing was written.');
                }
            } elseif ($middle !== null && !$middle instanceof \stdClass) {
                throw EditError::conflict('Stored recollections must be a JSON object. Nothing was written.');
            }
            if ($middle instanceof \stdClass && self::objectHasKey($middle, '0')) {
                throw EditError::conflict('The initial key for recollections is already occupied. Nothing was written.');
            }
            if (strlen($text) > MemoryRecords::MAX_DETAIL_BYTES) {
                throw EditError::invalid('Stored digests exceed the 1 MiB detail budget. No partial digest list was returned.');
            }
            self::insertInitialDigest($connection, $postgres, $characterId, $text, $extended, $middle);

            return [
                'playthrough_id' => $scope,
                'character_id' => $characterId,
                'digests' => [['gamets' => '0', 'text' => $text]],
            ];
        });
    }

    /**
     * Removes only the latest numeric text key when it is still the witnessed key and text.
     *
     * Uses the same locks as a replacement. Null when the playthrough does not
     * exist. No text summary is a 404. A witness for any other key, including
     * one this method just exposed, is a 409 and writes nothing. Older numeric
     * text keys and non-text keys stay in the object. A JSON array is rewritten
     * as an object under the same indexes, so removing one does not move the
     * others down. A stale witness leaves the array as stored.
     *
     * @return array{playthrough_id: string, character_id: string, digests: list<array{gamets: string, text: string}>}|null
     */
    public static function clearLatestDigest(string $scope, string $characterId, string $expectedGamets, string $expectedText): ?array
    {
        return self::changeDigests($scope, $characterId, static function (
            Connection $connection,
            bool $postgres,
            mixed $extended,
            mixed $middle,
            array $digests,
            bool $extendedUnreadable
        ) use ($scope, $characterId, $expectedGamets, $expectedText): array {
            unset($extended, $extendedUnreadable);
            if ($digests === []) {
                throw EditError::notFound('No recollections are stored for this character.');
            }
            $latest = $digests[array_key_last($digests)];
            if ($latest['gamets'] !== $expectedGamets || $latest['text'] !== $expectedText) {
                throw EditError::conflict('The latest version of recollections no longer matches.');
            }
            // The key is digits only, checked before this transaction, so it can be quoted as its own JSON key.
            $key = $expectedGamets;
            if (self::isLegacyArray($middle)) {
                self::writeLegacyArray($connection, $postgres, $characterId, $key, $expectedText, null);
            } else {
                $updated = $postgres
                    ? $connection->executeStatement(
                        "UPDATE core_npc SET extended_data = extended_data #- ARRAY['middle_term_memory', '{$key}'] "
                        . "WHERE character_id = :id AND extended_data->'middle_term_memory'->>'{$key}' = :expected",
                        ['id' => $characterId, 'expected' => $expectedText]
                    )
                    : $connection->executeStatement(
                        'UPDATE core_npc SET extended_data = json_remove(extended_data, :path) '
                        . 'WHERE character_id = :id AND json_extract(extended_data, :path) = :expected',
                        ['path' => '$.middle_term_memory."' . $key . '"', 'id' => $characterId, 'expected' => $expectedText]
                    );
                if ($updated !== 1) {
                    throw EditError::conflict('The latest version of recollections no longer matches.');
                }
            }
            unset($digests[array_key_last($digests)]);

            return ['playthrough_id' => $scope, 'character_id' => $characterId, 'digests' => array_values($digests)];
        });
    }

    /**
     * Removes every stored middle-term summary of one NPC when the latest is still the witnessed key.
     *
     * Uses the same locks as the other digest edits. Returns the removed
     * versions (oldest first) so the caller can audit them, or null when the
     * playthrough does not exist. No summary is a 404; another latest key is a
     * 409 and writes nothing. The middle-term worker then starts again from
     * the beginning, as for an NPC that never had a summary.
     *
     * @return list<array{gamets: string, text: string}>|null
     */
    public static function clearAllDigests(string $scope, string $characterId, string $expectedGamets): ?array
    {
        return self::changeDigests($scope, $characterId, static function (
            Connection $connection,
            bool $postgres,
            mixed $extended,
            mixed $middle,
            array $digests,
            bool $extendedUnreadable
        ) use ($characterId, $expectedGamets): array {
            unset($extended, $middle, $extendedUnreadable);
            if ($digests === []) {
                throw EditError::notFound('No recollections are stored for this character.');
            }
            if ($digests[array_key_last($digests)]['gamets'] !== $expectedGamets) {
                throw EditError::conflict('The latest version of recollections no longer matches.');
            }
            $sql = $postgres
                ? "UPDATE core_npc SET extended_data = extended_data - 'middle_term_memory' WHERE character_id = :id"
                : "UPDATE core_npc SET extended_data = json_remove(extended_data, '$.middle_term_memory') WHERE character_id = :id";
            $connection->executeStatement($sql, ['id' => $characterId]);

            return $digests;
        });
    }

    /**
     * Locks the active NPC row and passes its middle-term object to one edit.
     *
     * PostgreSQL locks core_timeline_control, then the active playthrough, then
     * the NPC. SQLite holds those reads in the same write transaction. The
     * sixth argument is true when extended_data is not null and is not JSON.
     *
     * @template T
     * @param callable(Connection, bool, mixed, mixed, list<array{gamets: string, text: string}>, bool): T $change
     * @return T|null
     */
    private static function changeDigests(string $scope, string $characterId, callable $change): mixed
    {
        $connection = (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Edits to recollections need their own transaction.');
        }

        return $connection->transactional(static function (Connection $connection) use ($scope, $characterId, $change): mixed {
            $platform = $connection->getDatabasePlatform();
            $postgres = $platform instanceof PostgreSQLPlatform;
            if (!$postgres && !$platform instanceof SQLitePlatform) {
                throw new RuntimeException('Edits to recollections require PostgreSQL or SQLite.');
            }
            if ($postgres) {
                $revision = $connection->fetchOne('SELECT control_revision FROM core_timeline_control WHERE control_id = 1 FOR SHARE');
                if ($revision === false) {
                    throw new RuntimeException('The core_timeline_control row is missing; run the database migrations before saving or loading.');
                }
            }
            if ($connection->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = ?', [$scope]) === false) {
                return null;
            }
            $active = $connection->fetchOne(
                'SELECT playthrough_id FROM core_playthrough WHERE active' . ($postgres ? ' FOR SHARE' : ''),
            );
            if ((string) $active !== $scope) {
                throw EditError::notFound('Recollections are only available for the active playthrough.');
            }
            $row = $connection->fetchAssociative(
                'SELECT ' . ($postgres ? 'extended_data::text' : 'extended_data')
                . ' AS extended_data FROM core_npc WHERE character_id = :id' . ($postgres ? ' FOR UPDATE' : ''),
                ['id' => $characterId]
            );
            if ($row === false) {
                throw EditError::notFound('Character not found.');
            }
            $storedDocument = $row['extended_data'];
            $raw = is_string($storedDocument) ? $storedDocument : 'null';
            $extended = json_decode($raw);
            $extendedUnreadable = $raw !== 'null' && $extended === null && json_last_error() !== JSON_ERROR_NONE;
            $middle = $extended instanceof \stdClass && self::objectHasKey($extended, 'middle_term_memory')
                ? $extended->middle_term_memory
                : null;
            $encoded = $middle instanceof \stdClass || self::isLegacyArray($middle) ? json_encode($middle, JSON_THROW_ON_ERROR) : 'null';
            $digests = self::digestVersions($encoded);

            return $change($connection, $postgres, $extended, $middle, $digests, $extendedUnreadable);
        });
    }

    /**
     * Inserts key 0 without replacing the rest of extended_data.
     *
     * An empty middle-term array is replaced by the one-key object. The WHERE
     * repeats the empty-slot checks so a text summary, a non-empty array, or
     * an occupied 0 cannot be overwritten if the locked document changed.
     */
    private static function insertInitialDigest(
        Connection $connection,
        bool $postgres,
        string $characterId,
        string $text,
        mixed $extended,
        mixed $middle
    ): void {
        if ($postgres) {
            if ($extended === null) {
                $sql = "UPDATE core_npc SET extended_data = jsonb_build_object('middle_term_memory', jsonb_build_object('0', to_jsonb(CAST(:text AS text)))) "
                    . "WHERE character_id = :id AND (extended_data IS NULL OR jsonb_typeof(extended_data) = 'null' "
                    . "OR extended_data = '[]'::jsonb)";
            } elseif (is_array($middle)) {
                $sql = "UPDATE core_npc SET extended_data = jsonb_set(extended_data, '{middle_term_memory}', jsonb_build_object('0', to_jsonb(CAST(:text AS text))), false) "
                    . "WHERE character_id = :id AND jsonb_typeof(extended_data) = 'object' "
                    . "AND CASE WHEN jsonb_typeof(extended_data->'middle_term_memory') = 'array' "
                    . "THEN jsonb_array_length(extended_data->'middle_term_memory') = 0 ELSE FALSE END";
            } elseif (!$middle instanceof \stdClass) {
                $sql = "UPDATE core_npc SET extended_data = jsonb_set(extended_data, '{middle_term_memory}', jsonb_build_object('0', to_jsonb(CAST(:text AS text))), true) "
                    . "WHERE character_id = :id AND jsonb_typeof(extended_data) = 'object' "
                    . "AND (NOT jsonb_exists(extended_data, 'middle_term_memory') OR extended_data->'middle_term_memory' IS NULL "
                    . "OR jsonb_typeof(extended_data->'middle_term_memory') = 'null')";
            } else {
                $sql = "UPDATE core_npc SET extended_data = jsonb_set(extended_data, '{middle_term_memory,0}', to_jsonb(CAST(:text AS text)), true) "
                    . "WHERE character_id = :id AND jsonb_typeof(extended_data->'middle_term_memory') = 'object' "
                    . "AND NOT jsonb_exists(extended_data->'middle_term_memory', '0') "
                    . "AND NOT EXISTS (SELECT 1 FROM jsonb_each(extended_data->'middle_term_memory') entry "
                    . "WHERE entry.key ~ '^[0-9]{1,19}$' AND jsonb_typeof(entry.value) = 'string' "
                    . "AND NOT (char_length(entry.key) = 19 AND entry.key > '9223372036854775807'))";
            }
            $updated = $connection->executeStatement($sql, ['text' => $text, 'id' => $characterId]);
        } else {
            $parameters = ['text' => $text, 'id' => $characterId];
            if ($extended === null) {
                $sql = "UPDATE core_npc SET extended_data = json_set('{}', '$.middle_term_memory.\"0\"', :text) "
                    . "WHERE character_id = :id AND (extended_data IS NULL OR json_type(extended_data) = 'null' "
                    . "OR (json_type(extended_data) = 'array' AND json_array_length(extended_data) = 0))";
            } elseif (is_array($middle)) {
                $sql = "UPDATE core_npc SET extended_data = json_set(extended_data, '$.middle_term_memory', json_object('0', :text)) "
                    . "WHERE character_id = :id AND json_type(extended_data) = 'object' "
                    . "AND json_type(extended_data, '$.middle_term_memory') = 'array' "
                    . "AND json_array_length(extended_data, '$.middle_term_memory') = 0";
            } elseif (!$middle instanceof \stdClass) {
                $sql = 'UPDATE core_npc SET extended_data = json_set('
                    . "CASE WHEN json_type(extended_data, '$.middle_term_memory') = 'null' "
                    . "THEN json_remove(extended_data, '$.middle_term_memory') ELSE extended_data END, "
                    . "'$.middle_term_memory.\"0\"', :text) WHERE character_id = :id AND json_type(extended_data) = 'object' "
                    . "AND (json_type(extended_data, '$.middle_term_memory') IS NULL "
                    . "OR json_type(extended_data, '$.middle_term_memory') = 'null')";
            } else {
                $sql = "UPDATE core_npc SET extended_data = json_set(extended_data, '$.middle_term_memory.\"0\"', :text) "
                    . "WHERE character_id = :id AND json_type(extended_data, '$.middle_term_memory') = 'object' "
                    . "AND json_type(extended_data, '$.middle_term_memory.\"0\"') IS NULL "
                    . 'AND NOT EXISTS (SELECT 1 FROM json_each(json_extract(extended_data, \'$.middle_term_memory\')) entry '
                    . "WHERE entry.type = 'text' AND length(entry.key) BETWEEN 1 AND 19 "
                    . "AND replace(replace(replace(replace(replace(replace(replace(replace(replace(replace(entry.key,"
                    . "'0',''),'1',''),'2',''),'3',''),'4',''),'5',''),'6',''),'7',''),'8',''),'9','') = '' "
                    . "AND NOT (length(entry.key) = 19 AND entry.key > '9223372036854775807'))";
            }
            $updated = $connection->executeStatement($sql, $parameters);
        }
        if ($updated !== 1) {
            throw EditError::conflict('The first version of recollections could not be stored.');
        }
    }

    /** Tells whether a decoded object has this key, including the numeric key 0. */
    private static function objectHasKey(\stdClass $object, string $key): bool
    {
        return property_exists($object, $key);
    }

    /** A JSON array decoded in object mode. Its indexes are the digest keys. */
    private static function isLegacyArray(mixed $middle): bool
    {
        return is_array($middle) && array_is_list($middle);
    }

    /**
     * Rewrites a legacy array as an object, changing only the accepted index.
     *
     * PostgreSQL array removal compacts later indexes, and an in-place element
     * update would leave the value an array. The whole middle-term value is
     * replaced only after the witnessed element still matches. Other indexes,
     * including non-text values, keep their numbers. Null text removes the key.
     *
     */
    private static function writeLegacyArray(
        Connection $connection,
        bool $postgres,
        string $characterId,
        string $key,
        string $expectedText,
        ?string $text
    ): void {
        if (preg_match('/\A[0-9]{1,19}\z/', $key) !== 1) {
            throw EditError::conflict('The latest version of recollections no longer matches.');
        }
        // Keep untouched entries as native JSON so wide numbers cannot be rounded through PHP.
        $parameters = ['id' => $characterId, 'index' => $key, 'expected' => $expectedText, 'text' => $text];
        $updated = $postgres
            ? $connection->executeStatement(
                "UPDATE core_npc SET extended_data = jsonb_set(extended_data, '{middle_term_memory}', COALESCE(("
                . "SELECT jsonb_object_agg((n - 1)::text, CASE WHEN n - 1 = CAST(:index AS integer) "
                . "THEN to_jsonb(CAST(:text AS text)) ELSE entry END) "
                . "FROM jsonb_array_elements(extended_data->'middle_term_memory') WITH ORDINALITY AS a(entry, n) "
                . "WHERE n - 1 <> CAST(:index AS integer) OR CAST(:text AS text) IS NOT NULL"
                . "), '{}'::jsonb), false) "
                . "WHERE character_id = :id AND jsonb_typeof(extended_data->'middle_term_memory') = 'array' "
                . "AND extended_data->'middle_term_memory'->>CAST(:index AS integer) = :expected",
                $parameters
            )
            : $connection->executeStatement(
                "UPDATE core_npc SET extended_data = json_set(extended_data, '$.middle_term_memory', ("
                . "SELECT json_group_object(CAST(a.key AS text), json(CASE WHEN a.key = CAST(:index AS integer) "
                . "THEN json_quote(:text) ELSE extended_data -> a.fullkey END)) "
                . "FROM json_each(extended_data, '$.middle_term_memory') a "
                . "WHERE a.key <> CAST(:index AS integer) OR :text IS NOT NULL)) "
                . "WHERE character_id = :id AND json_type(extended_data, '$.middle_term_memory') = 'array' "
                . 'AND json_extract(extended_data, :path) = :expected',
                $parameters + ['path' => '$.middle_term_memory[' . $key . ']']
            );
        if ($updated !== 1) {
            throw EditError::conflict('The latest version of recollections no longer matches.');
        }
    }

    /**
     * Returns the stored origin and exact memory.recall rows for one memory in this playthrough.
     *
     * @return array{playthrough_id: string, memory_id: string, origin: array<string, mixed>, recalls: list<array{id: string, gamets: string, score: float}>}|null
     */
    public static function evidence(string $scope, string $memoryId, string $knownBy): ?array
    {
        return self::readOnly(static function (Connection $connection, bool $postgres) use ($scope, $memoryId, $knownBy): ?array {
            if ($connection->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = ?', [$scope]) === false) {
                return null;
            }
            $where = 'm.playthrough_id = :scope AND m.id = :id';
            $parameters = ['scope' => $scope, 'id' => $memoryId];
            if ($knownBy !== '') {
                $where .= ' AND ' . self::knownBySql($postgres);
                $parameters += self::knownByParameters($postgres, $knownBy);
            }
            $memory = $connection->fetchAssociative(
                'SELECT m.source_type, m.source_key, CAST(m.source_id_from AS TEXT) AS source_id_from, '
                . 'CAST(m.source_id_to AS TEXT) AS source_id_to, m.owner_character_id, '
                . 'CAST(m.character_ids AS TEXT) AS character_ids FROM core_memory m WHERE ' . $where,
                $parameters
            );
            if ($memory === false) {
                throw EditError::notFound('Memory not found within these timeline and owner filters.');
            }
            $playthrough = $connection->fetchAssociative('SELECT active FROM core_playthrough WHERE playthrough_id = ?', [$scope]);
            $active = self::isActive($playthrough === false ? null : $playthrough['active']);

            return [
                'playthrough_id' => $scope,
                'memory_id' => $memoryId,
                'origin' => self::origin($connection, $postgres, $scope, $memory, $active),
                'recalls' => self::recalls($connection, $postgres, $scope, $memoryId, $knownBy),
            ];
        });
    }

    /**
     * Runs one snapshot read. PostgreSQL is repeatable and read-only; SQLite uses one transaction.
     *
     * @template T
     * @param callable(Connection, bool): T $read
     * @return T
     */
    private static function readOnly(callable $read): mixed
    {
        $connection = (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Memory record reads need their own transaction.');
        }

        return $connection->transactional(static function (Connection $connection) use ($read): mixed {
            $platform = $connection->getDatabasePlatform();
            $postgres = $platform instanceof PostgreSQLPlatform;
            if ($postgres) {
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } elseif (!$platform instanceof SQLitePlatform) {
                throw new RuntimeException('Memory record reads require PostgreSQL or SQLite.');
            }

            return $read($connection, $postgres);
        });
    }

    /** Shared-member test: the JSON array contains this character id as an integer. */
    private static function membershipSql(bool $postgres, string $sqliteParameter, string $postgresParameter): string
    {
        $arrayType = $postgres ? 'jsonb_typeof(m.character_ids)' : 'json_type(m.character_ids)';

        return $postgres
            ? "{$arrayType} = 'array' AND m.character_ids @> CAST(:{$postgresParameter} AS jsonb)"
            : "{$arrayType} = 'array' AND EXISTS (SELECT 1 FROM json_each(m.character_ids) p WHERE p.type = 'integer' AND CAST(p.value AS INTEGER) = :{$sqliteParameter})";
    }

    /** Private owner, or a shared memory that lists the character. Another NPC's private row never matches. */
    private static function knownBySql(bool $postgres): string
    {
        return '(m.owner_character_id = :known_by OR (m.owner_character_id IS NULL AND '
            . self::membershipSql($postgres, 'known_member', 'known_characters') . '))';
    }

    /** @return array<string, int|string> */
    private static function knownByParameters(bool $postgres, string $knownBy): array
    {
        $parameters = ['known_by' => $knownBy];
        if ($postgres) {
            $parameters['known_characters'] = json_encode([(int) $knownBy], JSON_THROW_ON_ERROR);
        } else {
            $parameters['known_member'] = $knownBy;
        }

        return $parameters;
    }

    private static function isActive(mixed $active): bool
    {
        return $active === true || $active === 1 || $active === '1' || $active === 't';
    }

    /**
     * @return list<array{gamets: string, text: string}>
     */
    private static function digestVersions(mixed $stored): array
    {
        $decoded = is_string($stored) ? json_decode($stored, true) : null;
        $digests = [];
        foreach (is_array($decoded) ? $decoded : [] as $gamets => $text) {
            $key = (string) $gamets;
            if (preg_match('/\A[0-9]{1,19}\z/', $key) !== 1 || (strlen($key) === 19 && $key > '9223372036854775807') || !is_string($text)) {
                continue;
            }
            $digests[] = ['gamets' => $key, 'text' => $text];
        }
        usort($digests, static function (array $left, array $right): int {
            return strlen($left['gamets']) === strlen($right['gamets'])
                ? $left['gamets'] <=> $right['gamets']
                : strlen($left['gamets']) <=> strlen($right['gamets']);
        });
        if (count($digests) > MemoryRecords::MAX_DIGESTS) {
            throw EditError::invalid('Stored digests exceed the bounded read. No partial digest list was returned.');
        }
        $bytes = 0;
        foreach ($digests as $digest) {
            $bytes += strlen($digest['text']);
        }
        if ($bytes > MemoryRecords::MAX_DETAIL_BYTES) {
            throw EditError::invalid('Stored digests exceed the 1 MiB detail budget. No partial digest list was returned.');
        }

        return $digests;
    }

    /**
     * @param array<string, mixed> $memory
     * @return array<string, mixed>
     */
    private static function origin(Connection $connection, bool $postgres, string $scope, array $memory, bool $active): array
    {
        unset($postgres);
        $type = (string) $memory['source_type'];
        if ($type === 'context') {
            return self::eventOrigin($connection, $scope, $memory);
        }
        if ($type === 'npc_diary' || $type === 'bgl_letter') {
            return self::copiedOrigin($connection, $scope, $memory, $type, $active);
        }
        if ($type === 'editor_event') {
            return ['kind' => $type, 'label' => 'Injected event'];
        }
        if ($type === 'schedule_outcome') {
            return ['kind' => $type, 'label' => 'Meeting with the player'];
        }
        $kind = preg_match('/\A[a-z0-9_]{1,32}\z/', $type) === 1 ? $type : 'unknown';

        return ['kind' => $kind, 'label' => 'Unknown source'];
    }

    /**
     * @param array<string, mixed> $memory
     * @return array<string, mixed>
     */
    private static function eventOrigin(Connection $connection, string $scope, array $memory): array
    {
        $bounds = self::windowBounds($memory);
        $unavailable = ['kind' => 'events', 'label' => 'Source window endpoints are not stored in this playthrough'];
        if ($bounds === null) {
            return $unavailable;
        }
        [$from, $to] = $bounds;
        $idType = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'BIGINT' : 'INTEGER';
        $endpoints = $connection->fetchFirstColumn(
            'SELECT CAST(id AS TEXT) FROM core_context_event WHERE playthrough_id = :scope AND (id = CAST(:from AS ' . $idType . ') OR id = CAST(:to AS ' . $idType . '))',
            ['scope' => $scope, 'from' => $from, 'to' => $to]
        );
        $endpoints = array_map('strval', $endpoints);
        if (!in_array($from, $endpoints, true) || !in_array($to, $endpoints, true)) {
            return $unavailable;
        }
        $origin = [
            'kind' => 'events',
            'label' => 'Stored events in the recorded source window',
            'url' => self::roleplayUrl(['section' => 'roleplay', 'tab' => 'events', 'playthrough' => $scope, 'record' => $to]),
        ];
        $events = $connection->fetchAllAssociative(
            'SELECT CAST(id AS TEXT) AS id, CAST(gamets AS TEXT) AS gamets FROM core_context_event '
            . 'WHERE playthrough_id = :scope AND id >= CAST(:from AS ' . $idType . ') AND id <= CAST(:to AS ' . $idType . ') '
            . "AND event_type NOT IN (:excluded) AND (dialogue_status IS NULL OR dialogue_status = 'spoken') "
            . 'ORDER BY id ASC LIMIT ' . (MemoryRecords::MAX_WINDOW_EVENTS + 1),
            ['scope' => $scope, 'from' => $from, 'to' => $to, 'excluded' => array_column(ContextEventType::NEVER_SUMMARIZED, 'value')],
            ['excluded' => ArrayParameterType::STRING]
        );
        if (count($events) > MemoryRecords::MAX_WINDOW_EVENTS) {
            $origin['label'] = 'Stored source window exceeds the bounded event read';

            return $origin;
        }
        $origin['events'] = array_map(
            static fn (array $event): array => ['id' => (string) $event['id'], 'gamets' => (string) $event['gamets']],
            $events
        );

        return $origin;
    }

    /**
     * @param array<string, mixed> $memory
     * @return array{0: string, 1: string}|null
     */
    private static function windowBounds(array $memory): ?array
    {
        $from = self::positiveId(isset($memory['source_id_from']) ? (string) $memory['source_id_from'] : '');
        $to = self::positiveId(isset($memory['source_id_to']) ? (string) $memory['source_id_to'] : '');
        $key = [];
        if (preg_match('/\A([1-9][0-9]*)-([1-9][0-9]*)\z/', (string) $memory['source_key'], $key) === 1) {
            $keyFrom = self::positiveId($key[1]);
            $keyTo = self::positiveId($key[2]);
            if ($keyFrom === null || $keyTo === null) {
                return null;
            }
            if (($from !== null && $from !== $keyFrom) || ($to !== null && $to !== $keyTo)) {
                return null;
            }
            $from ??= $keyFrom;
            $to ??= $keyTo;
        }
        if ($from === null || $to === null || self::compareIds($from, $to) > 0) {
            return null;
        }

        return [$from, $to];
    }

    /**
     * @param array<string, mixed> $memory
     * @return array<string, mixed>
     */
    private static function copiedOrigin(Connection $connection, string $scope, array $memory, string $type, bool $active): array
    {
        $diary = $type === 'npc_diary';
        $kind = $diary ? 'diary' : 'letter';
        $missing = ['kind' => $kind, 'label' => ($diary ? 'Diary' : 'Letter') . ' origin is not stored in this playthrough'];
        $sourceId = self::positiveId((string) $memory['source_key']);
        if ($sourceId === null) {
            return $missing;
        }
        foreach (['source_id_from', 'source_id_to'] as $field) {
            $recorded = $memory[$field] ?? null;
            if ($recorded !== null && $recorded !== '' && (string) $recorded !== $sourceId) {
                return $missing;
            }
        }
        $table = $diary ? 'core_npc_diary' : 'core_bgl_letter';
        $columns = $diary
            ? 'character_id, NULL AS title, substr(text, 1, 4000) AS preview'
            : 'author_character_id, recipient_character_id, substr(title, 1, 200) AS title, substr(body, 1, 4000) AS preview';
        $row = $connection->fetchAssociative(
            'SELECT ' . $columns . ' FROM ' . $table . ' WHERE id = :id AND playthrough_id = :scope',
            ['id' => $sourceId, 'scope' => $scope]
        );
        if ($row === false) {
            return $missing;
        }
        if ($diary && (int) $row['character_id'] !== (int) $memory['owner_character_id']) {
            return $missing;
        }
        if (!$diary) {
            $participants = json_decode($memory['character_ids'], true);
            if ($memory['owner_character_id'] !== null || !is_array($participants) || !array_is_list($participants)
                || array_filter($participants, 'is_int') !== $participants) {
                return $missing;
            }
            $letterParticipants = array_unique(array_filter([(int) $row['author_character_id'], (int) $row['recipient_character_id']]));
            sort($letterParticipants);
            sort($participants);
            if ($participants !== $letterParticipants) {
                return $missing;
            }
        }
        $origin = [
            'kind' => $kind, 'label' => $diary ? 'Diary' : 'Letter', 'source_id' => $sourceId,
            'title' => $row['title'], 'preview' => $row['preview'],
        ];
        if ($active) {
            $query = ['section' => 'roleplay', 'tab' => 'backgroundlife', 'bgl_tab' => 'history', 'kind' => $kind];
            $character = $diary
                ? self::positiveId((string) ($row['character_id'] ?? ''))
                : (self::positiveId((string) ($row['author_character_id'] ?? ''))
                    ?? self::positiveId((string) ($row['recipient_character_id'] ?? '')));
            if ($character !== null) {
                $query['character'] = $character;
            }
            $origin['url'] = self::roleplayUrl($query);
        }

        return $origin;
    }

    /**
     * Exact retained memory.recall rows for this memory id. Text, time, or prompt capture is never a match.
     *
     * @return list<array{id: string, gamets: string, score: float}>
     */
    private static function recalls(Connection $connection, bool $postgres, string $scope, string $memoryId, string $knownBy): array
    {
        $where = "e.playthrough_id = :scope AND e.event_type = 'memory.recall'";
        $parameters = ['scope' => $scope, 'memory_id' => $memoryId];
        if ($postgres) {
            $where .= " AND jsonb_typeof(e.payload->'memory_id') = 'number' AND (e.payload->>'memory_id') = :memory_id"
                . " AND jsonb_typeof(e.payload->'score') = 'number'";
            $score = "(e.payload->>'score')";
            if ($knownBy !== '') {
                $where .= ' AND e.characters_present @> CAST(:recallers AS jsonb)';
                $parameters['recallers'] = json_encode([['character_id' => (int) $knownBy]], JSON_THROW_ON_ERROR);
            }
        } else {
            $where .= " AND json_type(e.payload, '$.memory_id') = 'integer' AND json_extract(e.payload, '$.memory_id') = CAST(:memory_id AS INTEGER)"
                . " AND json_type(e.payload, '$.score') IN ('integer', 'real')";
            $score = "json_extract(e.payload, '$.score')";
            if ($knownBy !== '') {
                $where .= " AND EXISTS (SELECT 1 FROM json_each(e.characters_present) c"
                    . " WHERE json_type(c.value, '$.character_id') = 'integer' AND json_extract(c.value, '$.character_id') = CAST(:known_by AS INTEGER))";
                $parameters['known_by'] = $knownBy;
            }
        }
        $rows = $connection->fetchAllAssociative(
            'SELECT CAST(e.id AS TEXT) AS id, CAST(e.gamets AS TEXT) AS gamets, ' . $score . ' AS score FROM core_context_event e WHERE '
            . $where . ' ORDER BY e.gamets DESC, e.id DESC LIMIT ' . MemoryRecords::MAX_RECALLS,
            $parameters
        );
        $recalls = [];
        foreach ($rows as $row) {
            if (!is_numeric($row['score']) || !is_finite((float) $row['score'])) {
                continue;
            }
            $recalls[] = ['id' => (string) $row['id'], 'gamets' => (string) $row['gamets'], 'score' => (float) $row['score']];
        }

        return $recalls;
    }

    /** @param array<string, string> $query */
    private static function roleplayUrl(array $query): string
    {
        $prefix = '';
        $requestUri = $_SERVER['REQUEST_URI'] ?? '';
        $path = is_string($requestUri) ? parse_url($requestUri, PHP_URL_PATH) : false;
        if (is_string($path)) {
            $api = strpos($path, '/api/v1');
            if ($api !== false) {
                $prefix = rtrim(substr($path, 0, $api), '/');
            }
        }

        return $prefix . '/ui/?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private static function positiveId(string $value): ?string
    {
        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $value) !== 1 || (strlen($value) === 19 && $value > '9223372036854775807')) {
            return null;
        }

        return $value;
    }

    private static function compareIds(string $left, string $right): int
    {
        return strlen($left) === strlen($right) ? $left <=> $right : strlen($left) <=> strlen($right);
    }
}
