<?php

/**
 * Stores sparse action-metadata overrides and offer policies in core_action_custom, one row per owner and action,
 * revision-checked. Reads go through core_action_combined, beside the shipped defaults; writes never touch core_action.
 *
 * No row means revision 0 and every field at its default. The first write must expect 0.
 * A later write, a field reset and an action reset must expect the revision they read.
 * Several changes run in one transaction: any stale revision or lost insert rolls the
 * whole batch back. Saves and loads do not copy this table; it is installation configuration.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Managers\ActionsManager\ActionMetadata;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use LogicException;

final class ActionMetadataDAO
{
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';

    private const SCOPE = 'chim.action_metadata';

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application's EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Reads every stored override. Revisions are integers. Override JSON is decoded.
     *
     * @return list<array{owner: string, id: string, revision: int, overrides: mixed}>
     * @throws LogicException When configure() has not been called.
     */
    public static function readRows(): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT owner, action_id, revision, overrides::text AS overrides FROM core_action_combined WHERE revision >= 1 ORDER BY owner, action_id'
        );
        $decoded = [];
        foreach ($rows as $row) {
            $revision = self::revisionOf($row['revision'] ?? null);
            $owner = $row['owner'] ?? null;
            $id = $row['action_id'] ?? null;
            if ($revision === null || !is_string($owner) || !is_string($id)
                || !ActionMetadata::acceptsOwner($owner) || !ActionMetadata::acceptsActionId($id)) {
                continue;
            }
            $text = $row['overrides'] ?? '';
            $decoded[] = [
                'owner' => $owner,
                'id' => $id,
                'revision' => $revision,
                'overrides' => is_string($text) ? self::decodeOverrides($text) : null,
            ];
        }

        return $decoded;
    }

    /**
     * Reads one policy without scanning unrelated action overrides.
     *
     * @return array{overrides: mixed}|null
     */
    public static function readOverride(string $owner, string $id): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT overrides::text AS overrides FROM core_action_combined WHERE owner = :owner AND action_id = :id AND revision >= 1',
            ['owner' => $owner, 'id' => $id]
        );
        if ($row === false) {
            return null;
        }

        return ['overrides' => is_string($row['overrides']) ? self::decodeOverrides($row['overrides']) : null];
    }

    /**
     * Reads every stored offer policy with its row revision. Policy JSON is decoded the same way as overrides.
     *
     * @return list<array{owner: string, id: string, revision: int, policy: mixed}>
     * @throws LogicException When configure() has not been called.
     */
    public static function readPolicies(): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT owner, action_id, revision, policy::text AS policy FROM core_action_combined WHERE revision >= 1 ORDER BY owner, action_id'
        );
        $decoded = [];
        foreach ($rows as $row) {
            $revision = self::revisionOf($row['revision'] ?? null);
            $owner = $row['owner'] ?? null;
            $id = $row['action_id'] ?? null;
            if ($revision === null || !is_string($owner) || !is_string($id)
                || !ActionMetadata::acceptsOwner($owner) || !ActionMetadata::acceptsActionId($id)) {
                continue;
            }
            $text = $row['policy'] ?? '';
            $decoded[] = [
                'owner' => $owner,
                'id' => $id,
                'revision' => $revision,
                'policy' => is_string($text) ? self::decodeOverrides($text) : null,
            ];
        }

        return $decoded;
    }

    /**
     * Reads one action's stored policy, or null when it has no row or the policy is not an object.
     *
     * @return array<string, mixed>|null
     */
    public static function readPolicy(string $owner, string $id): ?array
    {
        $text = self::connection()->fetchOne(
            'SELECT policy::text FROM core_action_combined WHERE owner = :owner AND action_id = :id AND revision >= 1',
            ['owner' => $owner, 'id' => $id]
        );
        if (!is_string($text)) {
            return null;
        }
        $policy = self::decodeOverrides($text);

        return is_array($policy) ? $policy : null;
    }

    /**
     * Replaces one action's policy when the row still has the expected revision.
     *
     * The policy is already normalized. The row's revision covers overrides and policy, so either
     * edit refuses the other's stale revision. The same policy does not move the revision. A
     * policy for an action with no row inserts one with empty overrides.
     *
     * @param array<string, mixed> $policy
     * @return array{outcome: string, changed: bool, revision: int, policy: mixed}
     */
    public static function applyPolicy(string $owner, string $id, int $expectedRevision, array $policy): array
    {
        ksort($policy);
        $encoded = json_encode((object) $policy, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return self::connection()->transactional(static function (Connection $connection) use ($owner, $id, $expectedRevision, $policy, $encoded): array {
            $connection->executeStatement(
                'SELECT pg_advisory_xact_lock(hashtext(:scope), hashtext(:target))',
                ['scope' => self::SCOPE, 'target' => $owner . "\n" . $id]
            );
            $row = $connection->fetchAssociative(
                'SELECT revision, policy::text AS policy FROM core_action_custom WHERE owner = :owner AND action_id = :id FOR UPDATE',
                ['owner' => $owner, 'id' => $id]
            );
            $revision = 0;
            $current = [];
            if ($row !== false) {
                $revision = self::revisionOf($row['revision'] ?? null)
                    ?? throw new LogicException('A stored action metadata revision could not be read.');
                $current = is_string($row['policy'] ?? null) ? self::decodeOverrides($row['policy']) : null;
            }
            if ($revision !== $expectedRevision) {
                return ['outcome' => self::REJECTED, 'changed' => false, 'revision' => $revision, 'policy' => $current];
            }
            if (is_array($current)) {
                ksort($current);
            }
            if ($current === $policy) {
                return ['outcome' => self::ACCEPTED, 'changed' => false, 'revision' => $revision, 'policy' => $current];
            }
            if ($row === false) {
                $connection->executeStatement(
                    "INSERT INTO core_action_custom (owner, action_id, revision, overrides, policy) "
                    . "VALUES (:owner, :id, 1, '{}'::jsonb, CAST(:policy AS jsonb))",
                    ['owner' => $owner, 'id' => $id, 'policy' => $encoded]
                );

                return ['outcome' => self::ACCEPTED, 'changed' => true, 'revision' => 1, 'policy' => $policy];
            }
            if ($revision === PHP_INT_MAX) {
                return ['outcome' => self::REJECTED, 'changed' => false, 'revision' => $revision, 'policy' => $current];
            }
            $connection->executeStatement(
                'UPDATE core_action_custom SET policy = CAST(:policy AS jsonb), revision = revision + 1, updated_at = CURRENT_TIMESTAMP '
                . 'WHERE owner = :owner AND action_id = :id AND revision = :revision',
                ['owner' => $owner, 'id' => $id, 'policy' => $encoded, 'revision' => $revision],
                ['revision' => ParameterType::INTEGER]
            );

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'revision' => $revision + 1, 'policy' => $policy];
        });
    }

    /**
     * Applies every change or none of them.
     *
     * Each change names one editable action once. reset_action clears the row when the
     * expected revision still matches. Otherwise set and reset are applied to the locked
     * row. An empty result retains the latest revision with no overrides.
     * The same resulting overrides do not move the revision.
     *
     * @param list<array{owner: string, id: string, expected_revision: int, reset_action: bool, set: array<string, mixed>, reset: list<string>}> $changes
     * @return array<string, mixed>
     * @throws InvalidArgumentException When a change names an action or a field this server does not edit.
     */
    public static function apply(array $changes): array
    {
        self::checkChanges($changes);
        try {
            return self::connection()->transactional(static function (Connection $connection) use ($changes): array {
                foreach (self::sorted($changes) as $change) {
                    $connection->executeStatement(
                        'SELECT pg_advisory_xact_lock(hashtext(:scope), hashtext(:target))',
                        ['scope' => self::SCOPE, 'target' => $change['owner'] . "\n" . $change['id']]
                    );
                }
                $planned = [];
                foreach ($changes as $index => $change) {
                    $row = self::lockRow($connection, $change['owner'], $change['id']);
                    $revision = $row === null ? 0 : $row['revision'];
                    if ($revision !== $change['expected_revision']) {
                        return self::stale($index, $change, $row);
                    }
                    $plan = self::plan($change, $row);
                    if ($plan['kind'] === 'increment' && $revision === PHP_INT_MAX) {
                        return self::exhausted($index, $change, $row);
                    }
                    $planned[$index] = $plan;
                }
                $changed = false;
                $actions = [];
                foreach ($changes as $index => $change) {
                    $written = self::writeOne($connection, $index, $change, $planned[$index]);
                    $changed = $changed || $written['changed'];
                    $actions[] = $written['action'];
                }

                return ['outcome' => self::ACCEPTED, 'changed' => $changed, 'actions' => $actions];
            });
        } catch (ActionMetadataWriteConflict $conflict) {
            $rows = self::readRows();
            $row = null;
            foreach ($rows as $candidate) {
                if ($candidate['owner'] === $conflict->owner && $candidate['id'] === $conflict->id) {
                    $row = $candidate;
                    break;
                }
            }

            return self::stale($conflict->index, ['owner' => $conflict->owner, 'id' => $conflict->id], $row);
        }
    }

    /**
     * Checks the batch before a transaction starts.
     *
     * @param list<array<string, mixed>> $changes
     * @throws InvalidArgumentException When a change is not one editable action, or the same action is named twice.
     */
    private static function checkChanges(array $changes): void
    {
        if ($changes === []) {
            throw new InvalidArgumentException('Name at least one action.');
        }
        $seen = [];
        foreach ($changes as $change) {
            $definition = ActionMetadata::definition($change['owner'], $change['id']);
            if ($definition === null) {
                throw new InvalidArgumentException('The action is not editable.');
            }
            $key = $change['owner'] . "\0" . $change['id'];
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('Each action can change once in a batch.');
            }
            $seen[$key] = true;
            if ($change['reset_action']) {
                continue;
            }
            ActionMetadata::checkEdit($definition, $change['set'], $change['reset']);
        }
    }

    /**
     * Locks one stored row, or returns null when the action has no override yet.
     *
     * @return array{revision: int, overrides: mixed}|null
     */
    private static function lockRow(Connection $connection, string $owner, string $id): ?array
    {
        $row = $connection->fetchAssociative(
            'SELECT revision, overrides::text AS overrides FROM core_action_custom '
            . 'WHERE owner = :owner AND action_id = :id FOR UPDATE',
            ['owner' => $owner, 'id' => $id]
        );
        if ($row === false) {
            return null;
        }
        $revision = self::revisionOf($row['revision'] ?? null);
        if ($revision === null) {
            throw new LogicException('A stored action metadata revision could not be read.');
        }
        $text = $row['overrides'] ?? '';

        return ['revision' => $revision, 'overrides' => is_string($text) ? self::decodeOverrides($text) : null];
    }

    /**
     * Decides what one locked change would write. Nothing is written here, so a later refusal can still abort the batch.
     *
     * @param array{owner: string, id: string, reset_action: bool, set: array<string, mixed>, reset: list<string>} $change
     * @param array{revision: int, overrides: mixed}|null $row
     * @return array{kind: string, definition: array<string, mixed>, stored: mixed, next: array<string, mixed>, revision: int}
     */
    private static function plan(array $change, ?array $row): array
    {
        $definition = ActionMetadata::definition($change['owner'], $change['id']);
        if ($definition === null) {
            throw new InvalidArgumentException('The action is not editable.');
        }
        $stored = $row === null ? [] : $row['overrides'];
        $next = $change['reset_action']
            ? []
            : ActionMetadata::nextOverrides($definition, $stored, $change['set'], $change['reset']);
        $current = $stored;
        ksort($next);
        if (is_array($current)) {
            ksort($current);
        }
        $same = $next === $current;
        $kind = $same || ($next === [] && $row === null) ? 'same' : ($row === null ? 'insert' : 'increment');

        return [
            'kind' => $kind,
            'definition' => $definition,
            'stored' => $stored,
            'next' => $next,
            'revision' => $row['revision'] ?? 0,
        ];
    }

    /**
     * Writes one planned change. The revision was checked, and a revision that cannot move on was refused, before any write.
     *
     * @param array{owner: string, id: string} $change
     * @param array{kind: string, definition: array<string, mixed>, stored: mixed, next: array<string, mixed>, revision: int} $plan
     * @return array{changed: bool, action: array<string, mixed>}
     */
    private static function writeOne(Connection $connection, int $index, array $change, array $plan): array
    {
        $definition = $plan['definition'];
        $next = $plan['next'];
        $revision = $plan['revision'];
        if ($plan['kind'] === 'same') {
            return ['changed' => false, 'action' => ActionMetadata::project($definition, $revision, $plan['stored'])];
        }
        $encoded = json_encode((object) $next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($plan['kind'] === 'insert') {
            $inserted = $connection->fetchOne(
                'INSERT INTO core_action_custom (owner, action_id, revision, overrides) '
                . 'VALUES (:owner, :id, 1, CAST(:overrides AS jsonb)) '
                . 'ON CONFLICT (owner, action_id) DO NOTHING RETURNING revision',
                ['owner' => $change['owner'], 'id' => $change['id'], 'overrides' => $encoded]
            );
            if ($inserted === false) {
                throw new ActionMetadataWriteConflict($index, $change['owner'], $change['id']);
            }

            return ['changed' => true, 'action' => ActionMetadata::project($definition, 1, $next)];
        }
        $updated = $connection->fetchOne(
            'UPDATE core_action_custom SET overrides = CAST(:overrides AS jsonb), revision = revision + 1, updated_at = CURRENT_TIMESTAMP '
            . 'WHERE owner = :owner AND action_id = :id AND revision = :revision RETURNING revision',
            ['owner' => $change['owner'], 'id' => $change['id'], 'overrides' => $encoded, 'revision' => $revision],
            ['revision' => ParameterType::INTEGER]
        );
        if ($updated === false) {
            throw new ActionMetadataWriteConflict($index, $change['owner'], $change['id']);
        }
        $updatedRevision = self::revisionOf($updated);
        if ($updatedRevision === null) {
            throw new LogicException('An updated action metadata revision could not be read.');
        }

        return ['changed' => true, 'action' => ActionMetadata::project($definition, $updatedRevision, $next)];
    }

    /**
     * Reports a revision that can no longer be incremented. Nothing in the batch is written.
     *
     * @param array{owner: string, id: string} $change
     * @param array{revision: int, overrides: mixed}|null $row
     * @return array<string, mixed>
     */
    private static function exhausted(int $index, array $change, ?array $row): array
    {
        $refusal = self::stale($index, $change, $row);
        $refusal['reason'] = 'revision_exhausted';

        return $refusal;
    }

    /**
     * Reports a revision that is no longer the one the client read. Nothing in the batch is written.
     *
     * @param array{owner: string, id: string} $change
     * @param array{revision: int, overrides: mixed}|null $row
     * @return array<string, mixed>
     */
    private static function stale(int $index, array $change, ?array $row): array
    {
        $definition = ActionMetadata::definition($change['owner'], $change['id']);
        $revision = $row['revision'] ?? 0;
        $body = [
            'outcome' => self::REJECTED,
            'reason' => 'stale_revision',
            'index' => $index,
            'owner' => $change['owner'],
            'id' => $change['id'],
            'revision' => $revision,
        ];
        if ($definition !== null) {
            $body['action'] = ActionMetadata::project($definition, $revision, $row === null ? [] : $row['overrides']);
        }

        return $body;
    }

    /**
     * Orders changes by owner and action so two batches lock rows in the same order.
     *
     * @param list<array{owner: string, id: string}> $changes
     * @return list<array{owner: string, id: string}>
     */
    private static function sorted(array $changes): array
    {
        $sorted = $changes;
        usort($sorted, static function (array $left, array $right): int {
            return [$left['owner'], $left['id']] <=> [$right['owner'], $right['id']];
        });

        return $sorted;
    }

    /**
     * Decodes override JSON. A list or invalid JSON is returned as null so the projection can report it.
     */
    private static function decodeOverrides(string $text): mixed
    {
        $decoded = json_decode($text);
        if (!$decoded instanceof \stdClass) {
            return null;
        }
        $values = [];
        foreach (get_object_vars($decoded) as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            $values[$key] = $value;
        }

        return $values;
    }

    /**
     * Returns a stored revision as an integer, or null when the driver value is not one. A built-in nobody
     * edited yet reads as 0 through core_action_combined; the reads above leave such rows out.
     */
    private static function revisionOf(mixed $revision): ?int
    {
        if (is_int($revision) && $revision >= 0) {
            return $revision;
        }
        if (is_string($revision) && preg_match('/\A(?:0|[1-9][0-9]*)\z/', $revision) === 1) {
            $number = (int) $revision;
            if ((string) $number === $revision) {
                return $number;
            }
        }

        return null;
    }

    /**
     * Returns the connection behind the shared EntityManager.
     */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
    }
}
