<?php

/**
 * Reads and syncs the shipped defaults of the built-in actions (core_action), one row per action.
 *
 * Only ActionBase::sync() writes the table, from the code definitions; a user edit never does. Reads go
 * through core_action_combined, like every other action read. Installation configuration, not save data.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class ActionBaseDAO
{
    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application's EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Reads every built-in's shipped defaults, keyed by action id. JSON columns are decoded.
     *
     * @return array<string, array{label: string, summary: string, description: string, return_message: string, category: string, enabled: bool, confirmation: string|null, cooldown_seconds: int|null, policy: array<string, mixed>, settings: array<string, mixed>}>
     * @throws LogicException When configure() has not been called.
     */
    public static function readAll(): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT action_id, label, summary, description, return_message, category, enabled, confirmation, cooldown_seconds, '
            . 'base_policy::text AS policy, settings::text AS settings FROM core_action_combined WHERE vanilla ORDER BY action_id'
        );
        $defaults = [];
        foreach ($rows as $row) {
            $policy = json_decode((string) $row['policy'], true);
            $settings = json_decode((string) $row['settings'], true);
            $defaults[(string) $row['action_id']] = [
                'label' => (string) $row['label'],
                'summary' => (string) $row['summary'],
                'description' => (string) $row['description'],
                'return_message' => (string) $row['return_message'],
                'category' => (string) $row['category'],
                'enabled' => $row['enabled'] === true || $row['enabled'] === 't' || $row['enabled'] === 1,
                'confirmation' => is_string($row['confirmation']) ? $row['confirmation'] : null,
                'cooldown_seconds' => $row['cooldown_seconds'] === null ? null : (int) $row['cooldown_seconds'],
                'policy' => is_array($policy) ? $policy : [],
                'settings' => is_array($settings) ? $settings : [],
            ];
        }

        return $defaults;
    }

    /**
     * Makes core_action hold exactly the given rows, writing only rows whose hash changed. Returns how many rows
     * were written or deleted. A user row in core_action_custom is never touched.
     *
     * @param array<string, array<string, mixed>> $rows Keyed by action id; each holds the column values and defaults_hash.
     */
    public static function sync(Connection $connection, array $rows): int
    {
        return $connection->transactional(static function (Connection $connection) use ($rows): int {
            $stored = [];
            foreach ($connection->fetchAllAssociative('SELECT action_id, defaults_hash FROM core_action FOR UPDATE') as $row) {
                $stored[(string) $row['action_id']] = (string) $row['defaults_hash'];
            }
            $written = 0;
            foreach ($rows as $id => $row) {
                if (($stored[$id] ?? null) === $row['defaults_hash']) {
                    continue;
                }
                $connection->executeStatement(
                    'INSERT INTO core_action (action_id, label, summary, description, return_message, category, enabled, confirmation, '
                    . 'cooldown_seconds, policy, settings, defaults_hash) VALUES (:id, :label, :summary, :description, :return_message, '
                    . ':category, :enabled, :confirmation, :cooldown, CAST(:policy AS jsonb), CAST(:settings AS jsonb), :hash) '
                    . 'ON CONFLICT (action_id) DO UPDATE SET label = EXCLUDED.label, summary = EXCLUDED.summary, '
                    . 'description = EXCLUDED.description, return_message = EXCLUDED.return_message, category = EXCLUDED.category, '
                    . 'enabled = EXCLUDED.enabled, confirmation = EXCLUDED.confirmation, cooldown_seconds = EXCLUDED.cooldown_seconds, '
                    . 'policy = EXCLUDED.policy, settings = EXCLUDED.settings, defaults_hash = EXCLUDED.defaults_hash, '
                    . 'updated_at = CURRENT_TIMESTAMP',
                    [
                        'id' => $id,
                        'label' => $row['label'],
                        'summary' => $row['summary'],
                        'description' => $row['description'],
                        'return_message' => $row['return_message'],
                        'category' => $row['category'],
                        'enabled' => $row['enabled'],
                        'confirmation' => $row['confirmation'],
                        'cooldown' => $row['cooldown_seconds'],
                        'policy' => json_encode((object) $row['policy'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'settings' => json_encode((object) $row['settings'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'hash' => $row['defaults_hash'],
                    ],
                    [
                        'enabled' => ParameterType::BOOLEAN,
                        'cooldown' => $row['cooldown_seconds'] === null ? ParameterType::NULL : ParameterType::INTEGER,
                    ]
                );
                $written++;
            }
            foreach (array_diff(array_keys($stored), array_keys($rows)) as $gone) {
                // A built-in the code no longer ships. The user's row stays, reported as unowned.
                $written += $connection->executeStatement('DELETE FROM core_action WHERE action_id = :id', ['id' => $gone]);
            }

            return $written;
        });
    }

    /**
     * Returns the connection behind the shared EntityManager.
     */
    public static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
    }
}
