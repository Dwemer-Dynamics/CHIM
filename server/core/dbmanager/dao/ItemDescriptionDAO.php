<?php

/**
 * Reads and writes supplied item descriptions (core_item_description), and reads one together with its custom row.
 *
 * Only the catalog import writes the supplied table. The text CHIM generates
 * for a key the catalog does not describe, the game's own text or a picture of
 * the item, goes to core_item_description_custom with origin game or picture
 * (ItemDescriptionCustom::ORIGIN_GAME_TEXT, ORIGIN_PICTURE). Generated rows
 * never replace an authored row or a row with text, and a catalog import that
 * describes the key removes them.
 *
 * Plain SQL through DBAL is used, so an import never flushes other pending
 * entity changes. The prompt reads the supplied and the authored row of one
 * key in a single statement, by primary key, so it never mixes two states.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class ItemDescriptionDAO
{
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

    // The package columns, in the order the import writes them.
    private const ROW_COLUMNS = ['reported_plugin', 'name', 'description', 'tags', 'row_sha256'];

    private static ?self $instance = null;

    /**
     * Creates a DAO connected to the shared EntityManager.
     */
    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Configures the shared DAO instance.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /**
     * Runs the work in one transaction that no other catalog import can enter at the same time.
     *
     * On PostgreSQL the supplied table is locked against other writers (reads
     * go on); the lock is released when the transaction ends.
     */
    public static function inImportTransaction(callable $work): mixed
    {
        $connection = self::getInstance()->connection();

        return $connection->transactional(static function (Connection $connection) use ($work): mixed {
            if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                $connection->executeStatement('LOCK TABLE core_item_description IN SHARE ROW EXCLUSIVE MODE');
            }

            return $work();
        });
    }

    /**
     * Returns the checksum of every stored row, by "plugin|baseid".
     *
     * @return array<string, string>
     */
    public static function checksums(): array
    {
        $checksums = [];
        foreach (self::getInstance()->connection()->fetchAllAssociative('SELECT plugin, baseid, row_sha256 FROM core_item_description') as $row) {
            $checksums[$row['plugin'] . '|' . $row['baseid']] = (string) $row['row_sha256'];
        }

        return $checksums;
    }

    /**
     * Writes package rows: new keys are inserted, changed ones rewritten, unchanged ones left alone.
     *
     * Keys missing from the package are kept. Called inside inImportTransaction(),
     * with the checksums read in the same transaction.
     *
     * @param list<array{plugin: string, baseid: string, reported_plugin: string, name: string, description: string, tags: string, row_sha256: string}> $rows
     * @param array<string, string> $storedChecksums "plugin|baseid" => row_sha256 already stored.
     * @return array{inserted: int, updated: int, unchanged: int}
     */
    public static function saveRows(array $rows, array $storedChecksums, string $catalogVersion, DateTimeImmutable $now): array
    {
        $connection = self::getInstance()->connection();
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        $assignments = implode(', ', array_map(static fn (string $column): string => "{$column} = :{$column}", self::ROW_COLUMNS));
        $updateSql = "UPDATE core_item_description SET {$assignments}, catalog_version = :version, updated_at = :now "
            . 'WHERE plugin = :plugin AND baseid = :baseid';
        $insertSql = 'INSERT INTO core_item_description (plugin, baseid, ' . implode(', ', self::ROW_COLUMNS) . ', catalog_version, created_at, updated_at) '
            . 'VALUES (:plugin, :baseid, :' . implode(', :', self::ROW_COLUMNS) . ', :version, :now, :now)';

        foreach ($rows as $row) {
            $stored = $storedChecksums[$row['plugin'] . '|' . $row['baseid']] ?? null;
            if ($stored === $row['row_sha256']) {
                $counts['unchanged']++;
                continue;
            }
            $parameters = [
                'plugin' => $row['plugin'],
                'baseid' => $row['baseid'],
                'version' => $catalogVersion,
                'now' => $now->format(self::TIME_FORMAT),
            ];
            foreach (self::ROW_COLUMNS as $column) {
                $parameters[$column] = $row[$column];
            }
            $connection->executeStatement($stored === null ? $insertSql : $updateSql, $parameters);
            $counts[$stored === null ? 'inserted' : 'updated']++;
        }

        return $counts;
    }

    /**
     * Returns the number of stored rows and the catalog versions that wrote them, for the status command.
     *
     * @return array{rows: int, catalog_versions: array<string, int>}
     */
    public static function summary(): array
    {
        $versions = [];
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT catalog_version, COUNT(*) AS row_count FROM core_item_description GROUP BY catalog_version ORDER BY catalog_version'
        );
        foreach ($rows as $row) {
            $versions[(string) $row['catalog_version']] = (int) $row['row_count'];
        }

        return ['rows' => array_sum($versions), 'catalog_versions' => $versions];
    }

    /**
     * Returns the supplied and the authored description of one exact key, read in one statement.
     *
     * Each value is null when that row does not exist; the authored one is
     * also null when its row has no description.
     *
     * @return array{factory: ?string, custom: ?string}
     */
    public static function findForPrompt(string $plugin, string $baseid): array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT f.description AS factory, c.description AS custom FROM (SELECT 1 AS one) k '
            . 'LEFT JOIN core_item_description f ON f.plugin = :plugin AND f.baseid = :baseid '
            . 'LEFT JOIN core_item_description_custom c ON c.plugin = :plugin AND c.baseid = :baseid',
            ['plugin' => $plugin, 'baseid' => $baseid]
        );

        return [
            'factory' => is_array($row) && $row['factory'] !== null ? (string) $row['factory'] : null,
            'custom' => is_array($row) && $row['custom'] !== null ? (string) $row['custom'] : null,
        ];
    }

    /**
     * Returns the catalog and Items page tags of these keys, keyed "plugin|baseid"; a key neither table has is left out.
     *
     * factory is null when the catalog has no row for the key, custom when no authored or generated row exists.
     *
     * @param list<array{plugin: string, baseid: string}> $keys Canonical keys.
     * @return array<string, array{factory: ?string, custom: ?string}>
     */
    public static function findTags(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $wanted = array_map(static fn (array $key): string => $key['plugin'] . '|' . $key['baseid'], $keys);
        $tags = [];
        foreach (self::getInstance()->connection()->fetchAllAssociative(
            "SELECT COALESCE(f.plugin, c.plugin) AS plugin, COALESCE(f.baseid, c.baseid) AS baseid, f.tags AS factory, c.tags AS custom "
            . 'FROM core_item_description f FULL JOIN core_item_description_custom c ON c.plugin = f.plugin AND c.baseid = f.baseid '
            . "WHERE (COALESCE(f.plugin, c.plugin) || '|' || COALESCE(f.baseid, c.baseid)) IN (:keys)",
            ['keys' => $wanted],
            ['keys' => ArrayParameterType::STRING]
        ) as $row) {
            $tags[$row['plugin'] . '|' . $row['baseid']] = [
                'factory' => $row['factory'] === null ? null : (string) $row['factory'],
                'custom' => $row['custom'] === null ? null : (string) $row['custom'],
            ];
        }

        return $tags;
    }

    /** Send only installed keys to the game. Report authored rows excluded before native lookup. */
    public static function creatorCandidates(Connection $db, ?array &$skips = null): array
    {
        $rows = $db->fetchAllAssociative(<<<'SQL'
            WITH described AS (
                -- Authored rows (manual, import) come first; generated rows count only with text, like supplied ones.
                SELECT plugin, baseid, CASE WHEN origin IN ('game', 'picture') THEN 1 ELSE 0 END AS priority
                FROM core_item_description_custom WHERE origin NOT IN ('game', 'picture') OR description <> ''
                UNION ALL
                SELECT plugin, baseid, 1 FROM core_item_description WHERE description <> ''
            ), checked AS (
                SELECT d.plugin, d.baseid, min(d.priority) AS priority,
                    CASE
                        WHEN d.baseid = '00000000' THEN 'Invalid local ID'
                        WHEN d.plugin !~ '^[^/\\:*?"<>|[:cntrl:]]{1,124}\.es[mpl]$' THEN 'Invalid plugin filename'
                        WHEN g.formid_prefix IS NULL THEN 'Plugin not loaded'
                        WHEN g.is_light AND left(d.baseid, 5) <> '00000' THEN 'Local ID exceeds light plugin range'
                        WHEN EXISTS (SELECT 1 FROM core_game_files other WHERE other.formid_prefix = g.formid_prefix
                            AND other.is_light = g.is_light AND other.canonical_name <> d.plugin)
                            THEN 'Ambiguous load order'
                    END AS reason
                FROM described d LEFT JOIN core_game_files g ON g.canonical_name = d.plugin
                WHERE d.plugin NOT IN ('skyrim.esm', 'chim.esp') AND (d.priority = 0 OR g.formid_prefix IS NOT NULL)
                GROUP BY d.plugin, d.baseid, g.formid_prefix, g.is_light
            ), ranked AS (
                SELECT *, row_number() OVER by_status AS position, count(*) OVER (PARTITION BY reason IS NULL) AS total
                FROM checked WHERE reason IS NULL OR priority = 0
                WINDOW by_status AS (PARTITION BY reason IS NULL ORDER BY priority, plugin, baseid)
            )
            SELECT plugin || ':' || right(baseid, 6) AS id, reason, total FROM ranked
            WHERE position <= CASE WHEN reason IS NULL THEN 8193 ELSE 32 END
            ORDER BY position
            SQL);
        $keys = [];
        $skips = ['count' => 0, 'examples' => []];
        foreach ($rows as $row) {
            if ($row['reason'] === null) {
                $keys[] = $row['id'];
            } else {
                $skips['count'] = (int) $row['total'];
                $skips['examples'][$row['id']] = $row['reason'];
            }
        }
        return $keys;
    }

    /** Overlay authored labels and tags only on keys already allowed by the creator. */
    public static function creatorOverrides(Connection $db, array $ids): array
    {
        return $db->fetchAllAssociative(<<<'SQL'
            SELECT id, c.name, c.tags
            FROM jsonb_array_elements_text(?::jsonb) AS k(id)
            JOIN core_item_description_custom c
                ON c.plugin = CASE WHEN strpos(id, ':') > 0 THEN split_part(id, ':', 1) ELSE 'skyrim.esm' END
                AND c.baseid = '00' || right(id, 6)
            WHERE (c.tags <> '' OR trim(c.name) <> '') AND c.origin NOT IN ('game', 'picture')
            SQL, [json_encode(array_values($ids), JSON_THROW_ON_ERROR)]);
    }

    /** Match a search phrase or draft keywords against the effective text, including authored overrides. */
    public static function creatorMatches(Connection $db, array $ids, array $terms, bool $words): array
    {
        if (!$terms || !$ids) {
            return [];
        }
        $sql = <<<'SQL'
            WITH wanted AS (
                SELECT id, CASE WHEN strpos(id, ':') > 0 THEN split_part(id, ':', 1) ELSE 'skyrim.esm' END AS plugin,
                    '00' || right(id, 6) AS baseid
                FROM jsonb_array_elements_text(?::jsonb) AS k(id)
            ), effective AS (
                SELECT id, CASE WHEN c.description ~ '[^[:space:]]' THEN c.description ELSE f.description END AS description
                FROM wanted w LEFT JOIN core_item_description f USING (plugin,baseid)
                    LEFT JOIN core_item_description_custom c USING (plugin,baseid)
            )
            SQL;
        $keys = json_encode(array_values($ids), JSON_THROW_ON_ERROR);
        if (!$words) {
            return $db->fetchAllKeyValue($sql . ' SELECT id, 1 FROM effective WHERE strpos(lower(description), lower(?)) > 0',
                [$keys, $terms[0]]);
        }
        // Count distinct terms, never repeated words. Only the final shortlist needs actual excerpts.
        return $db->fetchAllKeyValue($sql . <<<'SQL'

            , terms AS (SELECT jsonb_array_elements_text(?::jsonb) AS word)
            SELECT id, count(DISTINCT word) FROM effective
                CROSS JOIN LATERAL regexp_split_to_table(lower(left(description, 2048)), '[^[:alnum:]]+') AS tokens(word)
                JOIN terms USING (word)
            GROUP BY id
            SQL, [$keys, json_encode(array_values($terms), JSON_THROW_ON_ERROR)]);
    }

    /**
     * Read one bounded creator selection by resolved plugin and local ID, independent of load order.
     * @param list<array{string, string, string}> $keys Creator key, canonical plugin and local base ID.
     */
    public static function findForCreator(array $keys): array
    {
        if (!$keys) {
            return [];
        }
        $values = implode(', ', array_fill(0, count($keys), '(?, ?, ?)'));
        return self::getInstance()->connection()->fetchAllAssociative(
            "WITH wanted(id, plugin, baseid) AS (VALUES {$values}) "
            . 'SELECT w.id, f.description AS factory, c.description AS custom FROM wanted w '
            . 'LEFT JOIN core_item_description f ON f.plugin = w.plugin AND f.baseid = w.baseid '
            . 'LEFT JOIN core_item_description_custom c ON c.plugin = w.plugin AND c.baseid = w.baseid',
            array_merge(...$keys)
        );
    }

    /**
     * Verifies the reported owners and reads the nearby sample's exact catalog keys in one statement.
     * An inactive or ambiguous prefix never contributes a row, even when its catalog entry exists.
     *
     * @param list<array{string, int, string, string}> $keys Prefix, light flag, canonical plugin and local base ID.
     */
    public static function findNearbyForPrompt(array $keys): array {
        if ($keys === []) {
            return [];
        }
        $values = implode(', ', array_fill(0, count($keys), '(?, CAST(? AS BOOLEAN), ?, ?)'));
        return self::getInstance()->connection()->fetchAllAssociative(
            "WITH wanted(prefix, is_light, plugin, baseid) AS (VALUES {$values}) "
            . 'SELECT w.prefix, w.plugin, w.baseid, f.description AS factory, c.description AS custom FROM wanted w '
            . 'JOIN core_game_files p ON p.canonical_name = w.plugin AND p.formid_prefix = w.prefix AND p.is_light = w.is_light '
            . 'LEFT JOIN core_item_description f ON f.plugin = w.plugin AND f.baseid = w.baseid '
            . 'LEFT JOIN core_item_description_custom c ON c.plugin = w.plugin AND c.baseid = w.baseid '
            . 'WHERE NOT EXISTS (SELECT 1 FROM core_game_files other WHERE other.formid_prefix = w.prefix '
            . 'AND other.is_light = w.is_light AND other.canonical_name <> w.plugin)',
            array_merge(...$keys)
        );
    }

    /**
     * Stores the game's own text for a key that has no custom row yet, or replaces a blank picture claim of it.
     *
     * The row is written to core_item_description_custom with origin
     * $gameOrigin. A row with text (the game's or a picture's) and an authored
     * row are never touched, so the first text kept for a key stays until an
     * author replaces it or a catalog import describes the key.
     */
    public static function saveGameText(string $plugin, string $baseid, string $name, string $description, string $pictureOrigin, string $gameOrigin, DateTimeImmutable $now): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'INSERT INTO core_item_description_custom (plugin, baseid, name, description, origin, created_at, updated_at) '
            . 'VALUES (:plugin, :baseid, :name, :description, :game, :now, :now) '
            . 'ON CONFLICT (plugin, baseid) DO UPDATE SET name = EXCLUDED.name, description = EXCLUDED.description, origin = EXCLUDED.origin, '
            . 'created_at = EXCLUDED.created_at, updated_at = EXCLUDED.updated_at '
            . "WHERE core_item_description_custom.description = '' AND core_item_description_custom.origin = :picture",
            ['plugin' => $plugin, 'baseid' => $baseid, 'name' => $name, 'description' => $description, 'game' => $gameOrigin,
                'picture' => $pictureOrigin, 'now' => $now->format(self::TIME_FORMAT)]
        ) > 0;
    }

    /**
     * Returns what ItemVision needs to know about one key: the authored row, the catalog text, and the generated text with its origin.
     *
     * authored is true for a custom row that is not generated (manual or
     * import), with or without a description. catalog is the supplied text.
     * description and version are the generated custom row (origin $gameOrigin
     * or $pictureOrigin). unspent is true for a generated row whose updated_at
     * still equals its created_at, which for a picture claim means its picture
     * has not arrived.
     *
     * @return array{authored: bool, catalog: ?string, description: ?string, version: ?string, unspent: bool}
     */
    public static function findForVision(string $plugin, string $baseid, string $gameOrigin, string $pictureOrigin): array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT c.origin, c.description AS custom_text, f.description AS catalog, '
            . 'COALESCE(c.updated_at = c.created_at, FALSE) AS unspent FROM (SELECT 1 AS one) k '
            . 'LEFT JOIN core_item_description f ON f.plugin = :plugin AND f.baseid = :baseid '
            . 'LEFT JOIN core_item_description_custom c ON c.plugin = :plugin AND c.baseid = :baseid',
            ['plugin' => $plugin, 'baseid' => $baseid]
        );
        $origin = is_array($row) && $row['origin'] !== null ? (string) $row['origin'] : null;
        $generated = $origin === $gameOrigin || $origin === $pictureOrigin;
        $text = is_array($row) && $row['custom_text'] !== null ? (string) $row['custom_text'] : null;

        return [
            'authored' => $origin !== null && !$generated,
            'catalog' => is_array($row) && $row['catalog'] !== null ? (string) $row['catalog'] : null,
            'description' => $generated ? $text : null,
            'version' => $generated ? $origin : null,
            'unspent' => $generated && in_array($row['unspent'], [true, 1, 't'], true),
        ];
    }

    /**
     * Claims a key for one picture description.
     *
     * Claimable are a key with no custom row (a blank claim row is written), a
     * row holding only the game's text (it becomes a claim that keeps the text,
     * so readers still show it), and a claim older than $retryBefore that is
     * blank or whose picture never arrived. The claim is the attempt: created_at
     * and updated_at are both set to its time, so countWrittenSince() counts it
     * once whether or not a picture ever arrives. False for any other row: an
     * authored row, a finished picture, or a newer claim.
     */
    public static function claimForPicture(string $plugin, string $baseid, string $name, string $pictureOrigin, string $gameOrigin, DateTimeImmutable $now, DateTimeImmutable $retryBefore): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'INSERT INTO core_item_description_custom (plugin, baseid, name, description, origin, created_at, updated_at) '
            . "VALUES (:plugin, :baseid, :name, '', :picture, :now, :now) "
            . 'ON CONFLICT (plugin, baseid) DO UPDATE SET name = EXCLUDED.name, '
            . 'origin = EXCLUDED.origin, created_at = EXCLUDED.created_at, updated_at = EXCLUDED.updated_at '
            . "WHERE (core_item_description_custom.origin = :game AND core_item_description_custom.description <> '') "
            . 'OR (core_item_description_custom.origin = :picture AND core_item_description_custom.updated_at < :retry_before '
            . "AND (core_item_description_custom.description = '' OR core_item_description_custom.updated_at = core_item_description_custom.created_at))",
            ['plugin' => $plugin, 'baseid' => $baseid, 'name' => $name, 'picture' => $pictureOrigin, 'game' => $gameOrigin,
                'now' => $now->format(self::TIME_FORMAT), 'retry_before' => $retryBefore->format(self::TIME_FORMAT)]
        ) > 0;
    }

    /**
     * Spends a fresh claim once, when its picture arrives, and returns the item's name and the text the claim holds.
     *
     * The text is blank, or the game's own text the claim kept. An unspent
     * claim has updated_at equal to created_at; spending moves updated_at on, so
     * a second picture for the same claim gets null and is never queued. A claim
     * made before $claimedAfter has expired.
     *
     * @return array{name: string, description: string}|null
     */
    public static function spendPictureClaim(string $plugin, string $baseid, string $pictureOrigin, DateTimeImmutable $now, DateTimeImmutable $claimedAfter): ?array
    {
        $claim = self::getInstance()->connection()->fetchAssociative(
            // Always later than the claim, even when the clock did not move or went back.
            "UPDATE core_item_description_custom SET updated_at = GREATEST(CAST(:now AS TIMESTAMPTZ), created_at + INTERVAL '1 microsecond') "
            . 'WHERE plugin = :plugin AND baseid = :baseid AND origin = :picture '
            . 'AND updated_at = created_at AND created_at > :claimed_after RETURNING name, description',
            ['plugin' => $plugin, 'baseid' => $baseid, 'picture' => $pictureOrigin, 'now' => $now->format(self::TIME_FORMAT),
                'claimed_after' => $claimedAfter->format(self::TIME_FORMAT)]
        );

        return is_array($claim) ? ['name' => (string) $claim['name'], 'description' => (string) $claim['description']] : null;
    }

    /**
     * Writes the text a picture gave into its claim while the claim still holds $before; false when it changed meanwhile.
     */
    public static function savePictureText(string $plugin, string $baseid, string $description, string $before, string $pictureOrigin, DateTimeImmutable $now): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'UPDATE core_item_description_custom SET description = :description, updated_at = :now '
            . 'WHERE plugin = :plugin AND baseid = :baseid AND description = :before AND origin = :picture',
            ['plugin' => $plugin, 'baseid' => $baseid, 'description' => $description, 'before' => $before,
                'picture' => $pictureOrigin, 'now' => $now->format(self::TIME_FORMAT)]
        ) > 0;
    }

    /**
     * Counts the generated custom rows of one origin written or claimed since $since, for the hourly limits.
     */
    public static function countWrittenSince(string $origin, DateTimeImmutable $since): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            'SELECT COUNT(*) FROM core_item_description_custom WHERE origin = :origin AND created_at >= :since',
            ['origin' => $origin, 'since' => $since->format(self::TIME_FORMAT)]
        );
    }

    /**
     * Removes the generated custom rows of keys the catalog now describes, so its text shows; authored rows stay.
     *
     * Called inside inImportTransaction() after the package rows are written.
     */
    public static function removeGeneratedCovered(string $gameOrigin, string $pictureOrigin): int
    {
        return self::getInstance()->connection()->executeStatement(
            'DELETE FROM core_item_description_custom WHERE origin IN (:game, :picture) AND EXISTS (SELECT 1 FROM core_item_description f '
            . "WHERE f.plugin = core_item_description_custom.plugin AND f.baseid = core_item_description_custom.baseid AND f.description <> '')",
            ['game' => $gameOrigin, 'picture' => $pictureOrigin]
        );
    }

    /**
     * Returns the database connection behind the shared EntityManager.
     */
    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    /**
     * Returns the configured DAO.
     */
    private static function getInstance(): self
    {
        return self::$instance ?? throw new LogicException(
            'Database::boot() must be called before reading or writing item descriptions.'
        );
    }
}
