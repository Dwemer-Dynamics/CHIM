<?php

/**
 * Stores sparse overrides for code-owned chim Interact recipes, one row per recipe.
 *
 * No row means revision 0 and the code recipe. The first edit must expect 0.
 * A later edit, a disable and a reset must expect the row revision they read.
 * Reset stores NULL and still advances that revision, so the published revision
 * does not fall back to the code revision. Several changes run in one transaction:
 * any stale revision, exhausted counter or invalid recipe rolls the whole batch back.
 * Rows are never deleted. Admitted runs are not stored here.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Managers\InteractManager\InteractCompositions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class InteractCompositionDAO
{
    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    public const MAX_BATCH = 16;

    private const SCOPE = 'chim.interact_composition';

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application's EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Reads every stored recipe row. One query is one snapshot.
     *
     * A revision or base this server cannot read is returned as null so the
     * projection can leave that recipe out. Invalid override JSON is false.
     *
     * @return list<array{id: string, revision: int|null, based_on_code_rev: int|null, overrides: mixed}>
     * @throws LogicException When configure() has not been called.
     */
    public static function readRows(): array
    {
        $rows = self::readOrStock(static function (Connection $connection): array {
            return $connection->fetchAllAssociative(
                'SELECT composition_id, revision, based_on_code_rev, overrides::text AS overrides '
                . 'FROM core_interact_composition ORDER BY composition_id'
            );
        }, []);
        $decoded = [];
        foreach ($rows as $row) {
            $read = self::readRow($row, true);
            if ($read !== null) {
                $decoded[] = $read;
            }
        }

        return $decoded;
    }

    /**
     * Reads one recipe row, or null when nothing is stored for that id.
     *
     * @return array{id: string, revision: int|null, based_on_code_rev: int|null, overrides: mixed}|null
     */
    public static function readOne(string $id): ?array
    {
        if (InteractCompositions::definition($id) === null) {
            return null;
        }
        $row = self::readOrStock(static function (Connection $connection) use ($id): array|false {
            return $connection->fetchAssociative(
                'SELECT composition_id, revision, based_on_code_rev, overrides::text AS overrides '
                . 'FROM core_interact_composition WHERE composition_id = :id',
                ['id' => $id]
            );
        }, false);

        return $row === false ? null : self::readRow($row, true);
    }

    /**
     * Applies every change or none of them.
     *
     * Each change names one editable chim recipe once. reset_composition stores
     * NULL when the expected revision still matches. Otherwise set and clear are
     * applied to the locked row. The same resulting overrides, on the current
     * code revision, do not move the counter. A reset of a real override does.
     *
     * @param list<array{id: string, expected_revision: int, reset_composition: bool, set: array<string, mixed>, clear: list<string>}> $changes
     * @return array<string, mixed>
     * @throws InvalidArgumentException When a change names a recipe or a field this server does not edit.
     */
    public static function apply(array $changes): array
    {
        self::checkChanges($changes);
        try {
            return self::connection()->transactional(static function (Connection $connection) use ($changes): array {
                foreach (self::sorted($changes) as $change) {
                    $connection->executeStatement(
                        'SELECT pg_advisory_xact_lock(hashtext(:scope), hashtext(:target))',
                        ['scope' => self::SCOPE, 'target' => $change['id']]
                    );
                }
                $planned = [];
                foreach ($changes as $index => $change) {
                    $definition = InteractCompositions::definition($change['id']);
                    if ($definition === null) {
                        throw new InvalidArgumentException('The composition is not editable.');
                    }
                    $row = self::lockRow($connection, $change['id']);
                    $revision = $row === null ? 0 : $row['revision'];
                    if (!is_int($revision) || $revision !== $change['expected_revision']) {
                        return self::rejected('stale_revision', $index, $change['id'], $definition, $row, null);
                    }
                    $plan = InteractCompositions::planEdit(
                        $definition,
                        $row,
                        $change['reset_composition'],
                        $change['set'],
                        $change['clear']
                    );
                    if ($plan['kind'] === 'invalid') {
                        return self::rejected('invalid_override', $index, $change['id'], $definition, $row, $plan['detail']);
                    }
                    if ($plan['kind'] === 'exhausted') {
                        return self::rejected('revision_exhausted', $index, $change['id'], $definition, $row, null);
                    }
                    $planned[$index] = $plan;
                }
                $changed = false;
                $compositions = [];
                foreach ($changes as $index => $change) {
                    $written = self::writeOne($connection, $index, $change, $planned[$index]);
                    $changed = $changed || $written['changed'];
                    $compositions[] = $written['composition'];
                }

                return ['outcome' => self::ACCEPTED, 'changed' => $changed, 'compositions' => $compositions];
            });
        } catch (InteractCompositionWriteConflict $conflict) {
            $definition = InteractCompositions::definition($conflict->id);

            return self::rejected(
                'stale_revision',
                $conflict->index,
                $conflict->id,
                $definition ?? ['id' => $conflict->id, 'rev' => 1, 'label' => '', 'target' => 'living', 'failure_narration' => '', 'steps' => []],
                self::readOne($conflict->id),
                null
            );
        }
    }

    /**
     * Checks the batch before a transaction starts.
     *
     * @param list<array<string, mixed>> $changes
     * @throws InvalidArgumentException When a change is not one editable recipe, or the same recipe is named twice.
     */
    private static function checkChanges(array $changes): void
    {
        if ($changes === []) {
            throw new InvalidArgumentException('Name at least one composition.');
        }
        if (count($changes) > self::MAX_BATCH) {
            throw new InvalidArgumentException('A composition batch is too large.');
        }
        $seen = [];
        foreach ($changes as $change) {
            if (!is_array($change) || !isset($change['id'], $change['expected_revision'], $change['reset_composition'], $change['set'], $change['clear'])) {
                throw new InvalidArgumentException('A composition change is incomplete.');
            }
            $id = $change['id'];
            if (!is_string($id) || !InteractCompositions::editable($id)) {
                throw new InvalidArgumentException('The composition is not editable.');
            }
            if (!is_int($change['expected_revision']) || $change['expected_revision'] < 0) {
                throw new InvalidArgumentException('The expected revision is not usable.');
            }
            if (!is_bool($change['reset_composition']) || !is_array($change['set']) || !is_array($change['clear']) || !array_is_list($change['clear'])) {
                throw new InvalidArgumentException('A composition change is incomplete.');
            }
            if (isset($seen[$id])) {
                throw new InvalidArgumentException('Each composition can change once in a batch.');
            }
            $seen[$id] = true;
            InteractCompositions::checkEdit($change['reset_composition'], $change['set'], $change['clear']);
        }
    }

    /**
     * Locks one stored row, or returns null when the recipe has no override yet.
     *
     * @return array{id: string, revision: int|null, based_on_code_rev: int|null, overrides: mixed}|null
     */
    private static function lockRow(Connection $connection, string $id): ?array
    {
        $row = $connection->fetchAssociative(
            'SELECT composition_id, revision, based_on_code_rev, overrides::text AS overrides '
            . 'FROM core_interact_composition WHERE composition_id = :id FOR UPDATE',
            ['id' => $id]
        );
        if ($row === false) {
            return null;
        }
        $read = self::readRow($row, false);
        if ($read === null || !is_int($read['revision']) || !is_int($read['based_on_code_rev'])) {
            throw new LogicException('A stored interact composition revision could not be read.');
        }

        return $read;
    }

    /**
     * Writes one planned change. The revision was checked, and a revision that cannot move was refused, before any write.
     *
     * @param array{id: string, expected_revision: int} $change
     * @param array{kind: string, overrides: array<string, mixed>|null, revision: int, detail: string|null} $plan
     * @return array{changed: bool, composition: array<string, mixed>}
     */
    private static function writeOne(Connection $connection, int $index, array $change, array $plan): array
    {
        $definition = InteractCompositions::definition($change['id']);
        if ($definition === null) {
            throw new InvalidArgumentException('The composition is not editable.');
        }
        $codeRev = $definition['rev'];
        if ($plan['kind'] === 'same') {
            $row = $plan['revision'] === 0 ? null : [
                'revision' => $plan['revision'],
                'based_on_code_rev' => $codeRev,
                'overrides' => $plan['overrides'],
            ];

            return ['changed' => false, 'composition' => InteractCompositions::projectStored($definition, $row)];
        }
        $encoded = InteractCompositions::encodeOverrides($plan['overrides']);
        $overrideSql = 'NULL';
        $params = ['id' => $change['id'], 'base' => $codeRev];
        $types = ['base' => ParameterType::INTEGER];
        if ($encoded !== null) {
            $overrideSql = 'CAST(:overrides AS jsonb)';
            $params['overrides'] = $encoded;
            $types['overrides'] = ParameterType::STRING;
        }
        if ($plan['kind'] === 'insert') {
            $inserted = $connection->fetchOne(
                'INSERT INTO core_interact_composition (composition_id, revision, based_on_code_rev, overrides) '
                . "VALUES (:id, 1, :base, {$overrideSql}) "
                . 'ON CONFLICT (composition_id) DO NOTHING RETURNING revision',
                $params,
                $types
            );
            if ($inserted === false) {
                throw new InteractCompositionWriteConflict($index, $change['id']);
            }
            $row = ['revision' => 1, 'based_on_code_rev' => $codeRev, 'overrides' => $plan['overrides']];

            return ['changed' => true, 'composition' => InteractCompositions::projectStored($definition, $row)];
        }
        $updated = $connection->fetchOne(
            "UPDATE core_interact_composition SET overrides = {$overrideSql}, based_on_code_rev = :base, "
            . 'revision = revision + 1, updated_at = CURRENT_TIMESTAMP '
            . 'WHERE composition_id = :id AND revision = :revision RETURNING revision',
            $params + ['revision' => $plan['revision']],
            $types + ['revision' => ParameterType::INTEGER]
        );
        if ($updated === false) {
            throw new InteractCompositionWriteConflict($index, $change['id']);
        }
        $revision = self::boundedInt($updated, 1, InteractCompositions::MAX_ROW_REVISION);
        if ($revision === null) {
            throw new LogicException('An updated interact composition revision could not be read.');
        }
        $row = ['revision' => $revision, 'based_on_code_rev' => $codeRev, 'overrides' => $plan['overrides']];

        return ['changed' => true, 'composition' => InteractCompositions::projectStored($definition, $row)];
    }

    /**
     * Reports a batch that wrote nothing. The composition is the row as it stands now.
     *
     * @param array<string, mixed> $definition
     * @param array{id?: string, revision: int|null, based_on_code_rev: int|null, overrides: mixed}|null $row
     * @return array<string, mixed>
     */
    private static function rejected(string $reason, int $index, string $id, array $definition, ?array $row, ?string $detail): array
    {
        $revision = 0;
        if (is_array($row) && is_int($row['revision'] ?? null)) {
            $revision = $row['revision'];
        }
        $body = [
            'outcome' => self::REJECTED,
            'reason' => $reason,
            'index' => $index,
            'id' => $id,
            'revision' => $revision,
            'composition' => InteractCompositions::projectStored($definition, $row),
        ];
        if ($detail !== null) {
            $body['detail'] = $detail;
        }

        return $body;
    }

    /**
     * Orders changes by recipe id so two batches lock rows in the same order.
     *
     * @param list<array{id: string}> $changes
     * @return list<array{id: string}>
     */
    private static function sorted(array $changes): array
    {
        $sorted = $changes;
        usort($sorted, static function (array $left, array $right): int {
            return $left['id'] <=> $right['id'];
        });

        return $sorted;
    }

    /**
     * Maps one driver row. An id this server does not recognise is dropped.
     *
     * @param array<string, mixed> $row
     * @return array{id: string, revision: int|null, based_on_code_rev: int|null, overrides: mixed}|null
     */
    private static function readRow(array $row, bool $allowUnreadRevision): ?array
    {
        $id = $row['composition_id'] ?? null;
        if (!is_string($id) || preg_match(InteractCompositions::ID_PATTERN, $id) !== 1) {
            return null;
        }
        $revision = self::boundedInt($row['revision'] ?? null, 1, InteractCompositions::MAX_ROW_REVISION);
        $based = self::boundedInt($row['based_on_code_rev'] ?? null, 1, InteractCompositions::MAX_CODE_REV);
        if (!$allowUnreadRevision && ($revision === null || $based === null)) {
            return null;
        }
        $text = $row['overrides'] ?? null;

        return [
            'id' => $id,
            'revision' => $revision,
            'based_on_code_rev' => $based,
            'overrides' => self::decodeOverrides($text),
        ];
    }

    /**
     * Decodes override JSON. NULL is a reset. A list, scalar or broken document is false.
     */
    private static function decodeOverrides(mixed $text): mixed
    {
        if ($text === null) {
            return null;
        }
        if (!is_string($text)) {
            return false;
        }
        $decoded = json_decode($text, false, 32);
        if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
            return false;
        }
        if ($decoded === null) {
            return null;
        }
        if (!$decoded instanceof \stdClass) {
            return false;
        }

        return self::jsonValue($decoded);
    }

    /**
     * Turns JSON objects into associative arrays and leaves lists as lists.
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

    /**
     * Returns an in-range integer, or null when the driver value is not one.
     */
    private static function boundedInt(mixed $value, int $min, int $max): ?int
    {
        if (is_int($value) && $value >= $min && $value <= $max) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]+\z/', $value) === 1) {
            $number = (int) $value;
            if ((string) $number === $value && $number >= $min && $number <= $max) {
                return $number;
            }
        }

        return null;
    }

    /**
     * Runs one composition read. No table means $missing, so the code recipes still stand.
     *
     * Inside an open transaction the read runs in a savepoint. PostgreSQL aborts
     * that transaction when a statement fails, and catching the error in PHP
     * leaves it aborted. Rolling back to the savepoint keeps the caller's
     * transaction usable, then a missing table returns $missing. Any other
     * error is raised again after the same rollback. One successful query
     * remains one snapshot.
     *
     * @template T
     * @param callable(Connection): T $read
     * @param T $missing
     * @return T
     */
    private static function readOrStock(callable $read, mixed $missing): mixed
    {
        $connection = self::connection();
        if (!$connection->isTransactionActive()) {
            try {
                return $read($connection);
            } catch (Throwable $exception) {
                if (self::missingTable($exception)) {
                    return $missing;
                }
                throw $exception;
            }
        }
        $savepoint = 'interact_composition_read';
        $connection->createSavepoint($savepoint);
        try {
            $result = $read($connection);
            $connection->releaseSavepoint($savepoint);

            return $result;
        } catch (Throwable $exception) {
            $connection->rollbackSavepoint($savepoint);
            if (self::missingTable($exception)) {
                return $missing;
            }
            throw $exception;
        }
    }

    /**
     * Tells whether the override table has not been migrated yet.
     *
     * No table means no stored revisions, so the code recipes still stand.
     * Any other database error fails the read.
     */
    private static function missingTable(Throwable $exception): bool
    {
        for ($current = $exception; $current instanceof Throwable; $current = $current->getPrevious()) {
            if ($current instanceof DriverException && $current->getSQLState() === '42P01') {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the connection behind the shared EntityManager.
     */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
    }
}
