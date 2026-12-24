<?php

/**
 * Stores the dynamic Oghma rules an author writes or overrides (core_oghma_update_rule).
 *
 * Rows are checked by OghmaUpdateRules before they reach here. A row with a
 * bundled (stock) rule's ID replaces or turns off that rule; deleting it
 * returns to the stock rule. Each row keeps its origin: the rule form
 * (manual) or an uploaded rules file (import).
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class OghmaUpdateRuleDAO
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_DISABLED = 'disabled';
    // Where a row came from: written in the rule form (shown as Manual) or stored from an uploaded file (shown as Custom).
    public const ORIGIN_MANUAL = 'manual';
    public const ORIGIN_IMPORT = 'import';
    // Authored rules are hand-written; more than this is a mistake and is not read past.
    public const MAX_ROWS = 2000;

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application's EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Returns every authored row by rule ID, oldest first.
     *
     * @return array<string, array{rule: array<string, mixed>, status: string, origin: string, updated_at: string}>
     */
    public static function all(): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT rule_id, rule, status, origin, updated_at FROM core_oghma_update_rule ORDER BY created_at, rule_id LIMIT ' . self::MAX_ROWS
        );
        $all = [];
        foreach ($rows as $row) {
            $rule = json_decode((string) $row['rule'], true);
            if (is_array($rule)) {
                $all[(string) $row['rule_id']] = ['rule' => $rule, 'status' => (string) $row['status'], 'origin' => (string) $row['origin'], 'updated_at' => (string) $row['updated_at']];
            }
        }

        return $all;
    }

    /**
     * Writes rules as authored, replacing rows with the same IDs, all in one transaction.
     *
     * @param list<array<string, mixed>> $rules Checked rules, each with its "id".
     * @param array<string, string> $statuses A rule's status by ID (STATUS_ACTIVE or STATUS_DISABLED); active when absent.
     * @param string $origin ORIGIN_MANUAL for the rule form, ORIGIN_IMPORT for an uploaded file.
     */
    public static function saveAll(array $rules, array $statuses = [], string $origin = self::ORIGIN_MANUAL): void
    {
        $origin = $origin === self::ORIGIN_IMPORT ? self::ORIGIN_IMPORT : self::ORIGIN_MANUAL;
        $connection = self::connection();
        $connection->transactional(static function (Connection $connection) use ($rules, $statuses, $origin): void {
            $count = (int) $connection->fetchOne('SELECT count(*) FROM core_oghma_update_rule');
            foreach ($rules as $rule) {
                $exists = $connection->fetchOne('SELECT 1 FROM core_oghma_update_rule WHERE rule_id = :id', ['id' => $rule['id']]) !== false;
                if (!$exists && ++$count > self::MAX_ROWS) {
                    throw new \DomainException('oghma_update_rule_limit');
                }
                $connection->executeStatement(
                    'INSERT INTO core_oghma_update_rule (rule_id, rule, status, origin) VALUES (:id, CAST(:rule AS JSONB), :status, :origin) '
                    . 'ON CONFLICT (rule_id) DO UPDATE SET rule = EXCLUDED.rule, status = EXCLUDED.status, origin = EXCLUDED.origin, updated_at = CURRENT_TIMESTAMP',
                    [
                        'id' => $rule['id'],
                        'rule' => json_encode($rule, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        'status' => ($statuses[(string) $rule['id']] ?? self::STATUS_ACTIVE) === self::STATUS_DISABLED
                            ? self::STATUS_DISABLED : self::STATUS_ACTIVE,
                        'origin' => $origin,
                    ]
                );
            }
        });
    }

    /**
     * Turns one rule off or on: an authored row changes status; a bundled rule gets a disabled copy of itself.
     *
     * @param array<string, mixed>|null $bundled The bundled rule of this ID, when there is one.
     * @return bool False when there is no such rule.
     */
    public static function setStatus(string $ruleId, string $status, ?array $bundled): bool
    {
        $connection = self::connection();
        $changed = $connection->executeStatement(
            'UPDATE core_oghma_update_rule SET status = :status, updated_at = CURRENT_TIMESTAMP WHERE rule_id = :id',
            ['status' => $status, 'id' => $ruleId]
        );
        if ($changed > 0) {
            return true;
        }
        if ($bundled === null || $status === self::STATUS_ACTIVE) {
            return $bundled !== null;
        }
        $connection->executeStatement(
            'INSERT INTO core_oghma_update_rule (rule_id, rule, status) VALUES (:id, CAST(:rule AS JSONB), :status) ON CONFLICT (rule_id) DO NOTHING',
            ['id' => $ruleId, 'rule' => json_encode($bundled, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'status' => $status]
        );

        return true;
    }

    /**
     * Deletes one authored row; a bundled rule of that ID applies again. Returns false when there was none.
     */
    public static function delete(string $ruleId): bool
    {
        return self::connection()->executeStatement('DELETE FROM core_oghma_update_rule WHERE rule_id = :id', ['id' => $ruleId]) > 0;
    }

    /**
     * Returns the connection behind the shared EntityManager.
     */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
    }
}
