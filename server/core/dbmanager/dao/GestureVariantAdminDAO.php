<?php

/**
 * Stores the author's Enabled choice for one shipped gesture variant.
 *
 * The stock row in core_gesture_variant is never written: the choice is a
 * row of core_gesture_variant_choice, kept while it differs from the stock
 * default and removed when the author switches back to that default. The
 * write locks the catalog so the validity check and the choice agree. Direct
 * clips keep their own switches outside the stock record namespace.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\Entities\System\GestureVariant;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class GestureVariantAdminDAO
{
    // The donor list seeded by the catalog migration. The ownership check reserves 1001–1128 for custom rows.
    private const SHIPPED_DONOR_ROW_MIN = 1;

    private const SHIPPED_DONOR_ROW_MAX = 36;

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Uses the same configured connection as the gesture catalog reads.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Applies a user toggle without changing the record or its qualification.
     *
     * "chosen" says whether the variant now differs from its stock default, so lists as Manual.
     *
     * @return array{key: string, enabled: bool, chosen: bool}
     */
    public static function setEnabled(string $key, bool $enabled): array
    {
        return self::transaction(static function (Connection $connection) use ($key, $enabled): array {
            if (str_starts_with($key, 'custom:')) {
                $count = $connection->executeStatement(
                    'UPDATE core_gesture_clip SET enabled = ? WHERE id = ?',
                    [$enabled, substr($key, 7)],
                    [ParameterType::BOOLEAN, ParameterType::STRING]
                );
                if (!$count) {
                    throw EditError::notFound('Unknown custom animation.');
                }

                return ['key' => $key, 'enabled' => $enabled, 'chosen' => false];
            }
            $row = $connection->fetchAssociative(
                'SELECT cue_key, donor_identity, donor_event, record_match, record_editor_id, plugin, local_form_id, '
                . 'qualification_status, enabled FROM core_gesture_variant WHERE donor_identity = ? AND NOT is_custom '
                . 'AND donor_row BETWEEN ? AND ?',
                [$key, self::SHIPPED_DONOR_ROW_MIN, self::SHIPPED_DONOR_ROW_MAX]
            );
            if ($row === false) {
                throw EditError::notFound('Unknown gesture variant.');
            }
            if ($enabled && !GestureVariant::canEnableMapping($row)) {
                throw EditError::conflict('This variant does not have a valid idle mapping that can be enabled.');
            }
            $chosen = $enabled !== (bool) $row['enabled'];
            if ($chosen) {
                $connection->executeStatement(
                    'INSERT INTO core_gesture_variant_choice (donor_identity, enabled, updated_at) VALUES (?, ?, NOW()) '
                    . 'ON CONFLICT (donor_identity) DO UPDATE SET enabled = EXCLUDED.enabled, updated_at = NOW() '
                    . 'WHERE core_gesture_variant_choice.enabled <> EXCLUDED.enabled',
                    [$key, $enabled],
                    [ParameterType::STRING, ParameterType::BOOLEAN]
                );
            } else {
                $connection->executeStatement('DELETE FROM core_gesture_variant_choice WHERE donor_identity = ?', [$key]);
            }

            return ['key' => $key, 'enabled' => $enabled, 'chosen' => $chosen];
        });
    }

    /** Return the bounded custom catalog in stable export order. */
    public static function clips(): array
    {
        return self::$entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, name, category, mod, animation, gender, enabled FROM core_gesture_clip ORDER BY mod, id LIMIT 129'
        );
    }

    /**
     * Replace one mod's clips with the file, serialized with switches. IDs that stay keep the user's current switch;
     * that mod's IDs the file no longer lists are removed, as Remove pack would.
     */
    public static function importClips(array $rows): void
    {
        self::transaction(static function (Connection $connection) use ($rows): void {
            $connection->executeStatement(
                'DELETE FROM core_gesture_clip WHERE mod = ? AND id NOT IN (?)',
                [reset($rows)['mod'], array_column($rows, 'id')],
                [ParameterType::STRING, ArrayParameterType::STRING]
            );
            foreach ($rows as $row) {
                $count = $connection->executeStatement(
                    'INSERT INTO core_gesture_clip (id, name, category, mod, animation, gender, enabled) '
                    . 'VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT (id) DO UPDATE SET name = excluded.name, '
                    . 'category = excluded.category, animation = excluded.animation, gender = excluded.gender '
                    . 'WHERE core_gesture_clip.mod = excluded.mod',
                    array_values($row)
                );
                if (!$count) {
                    throw EditError::conflict('An animation ID already belongs to another mod.');
                }
            }
            // Check the final combined catalog inside the transaction so an oversized pack rolls back whole.
            $counts = $connection->fetchAllKeyValue(
                'SELECT cue, count(*) FROM (SELECT cue_key AS cue FROM core_gesture_variant WHERE donor_row BETWEEN 1 AND 36 '
                . 'UNION ALL SELECT category FROM core_gesture_clip) catalog GROUP BY cue'
            );
            if (count(self::clips()) > 128 || count($counts) > GestureVariant::MAX_CUES || max($counts) > GestureVariant::MAX_VARIANTS_PER_CUE) {
                throw EditError::conflict('Limit of 128 custom clips, 64 categories or 16 variants per category exceeded.');
            }
        });
    }

    /** Remove only the selected custom pack, preserving all stock choices. */
    public static function removePack(string $mod): void
    {
        self::transaction(static function (Connection $connection) use ($mod): void {
            $connection->executeStatement('DELETE FROM core_gesture_clip WHERE mod = ?', [$mod]);
        });
    }

    /**
     * Holds a write lock across the eligibility check and the choice write.
     */
    private static function transaction(callable $work): mixed
    {
        $connection = (self::$entityManager ?? throw new LogicException(
            'Database::boot() must be called before updating gesture variants.'
        ))->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Gesture catalog updates need their own transaction.');
        }
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            throw new LogicException('Gesture catalog updates require PostgreSQL.');
        }

        return $connection->transactional(static function (Connection $connection) use ($work): mixed {
            $connection->executeStatement('LOCK TABLE core_gesture_variant, core_gesture_variant_choice IN SHARE ROW EXCLUSIVE MODE');

            return $work($connection);
        });
    }
}
