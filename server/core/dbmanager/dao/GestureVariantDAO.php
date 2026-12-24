<?php

/**
 * Reads the global vanilla gesture catalog (core_gesture_variant).
 *
 * Reads and cue selection include only donor rows 1 through 36. The ownership
 * check reserves a later band for custom rows, so those rows are never
 * exposed. The catalog is written only by its migration and by authored
 * edits; this DAO only reads it. Every read is bounded and always comes from
 * the database, so a variant enabled by an author is seen by the next
 * request. A catalog row keeps its stock Enabled default; an author's own
 * choice (core_gesture_variant_choice) overrides it, and is only honoured
 * while the mapping can still be enabled.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractGestureVariant;
use Chim\Core\Entities\Base\AbstractGestureVariantChoice;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use LogicException;

final class GestureVariantDAO
{
    // The author's choice wins over the stock default. The enabled constraint keeps an enabled stock row valid;
    // a choice is checked here, as its row may have been rejected or lost its record since.
    private const ELIGIBLE = "(c.enabled = true OR (c.donorIdentity IS NULL AND g.enabled = true)) "
        . "AND g.qualificationStatus <> 'rejected' AND g.recordMatch <> 'absent'";

    // Joins each row to the author's choice for it, when there is one.
    private const WITH_CHOICE = ' LEFT JOIN ' . AbstractGestureVariantChoice::class . ' c WITH c.donorIdentity = g.donorIdentity';

    // Shipped donor rows. Custom rows cannot use this band.
    private const SHIPPED_ROWS = 'g.donorRow BETWEEN 1 AND 36';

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
     * Returns the cues that have at least one playable variant, in alphabetical order, at most $limit of them.
     *
     * @return list<string>
     */
    public static function enabledCueKeys(int $limit): array
    {
        $rows = self::getInstance()->entityManager
            ->createQuery(
                'SELECT DISTINCT g.cueKey FROM ' . AbstractGestureVariant::class . ' g' . self::WITH_CHOICE . ' WHERE ' . self::ELIGIBLE
                . ' AND ' . self::SHIPPED_ROWS . ' ORDER BY g.cueKey ASC'
            )
            ->setMaxResults($limit)
            ->getScalarResult();

        return array_values(array_map(static fn (array $row): string => (string) $row['cueKey'], $rows));
    }

    /**
     * Returns the playable variants of one cue in donor order, at most $limit of them, always read from the database.
     *
     * @return list<AbstractGestureVariant>
     */
    public static function eligibleForCue(string $cueKey, int $limit): array
    {
        return self::getInstance()->entityManager
            ->createQuery(
                'SELECT g FROM ' . AbstractGestureVariant::class . ' g' . self::WITH_CHOICE . ' WHERE g.cueKey = :cueKey AND ' . self::ELIGIBLE
                . ' AND ' . self::SHIPPED_ROWS . ' ORDER BY g.donorRow ASC'
            )
            ->setParameter('cueKey', $cueKey)
            ->setMaxResults($limit)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /**
     * Returns every variant in donor order, enabled or not, at most $limit of them, always read from the database.
     *
     * @return list<AbstractGestureVariant>
     */
    public static function all(int $limit): array
    {
        return self::getInstance()->entityManager
            ->createQuery(
                'SELECT g FROM ' . AbstractGestureVariant::class . ' g WHERE ' . self::SHIPPED_ROWS
                . ' ORDER BY g.donorRow ASC'
            )
            ->setMaxResults($limit)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /**
     * Returns the variant with this donor name, always read from the database, or null when there is none.
     */
    public static function findByDonorIdentity(string $donorIdentity): ?AbstractGestureVariant
    {
        return self::getInstance()->entityManager
            ->createQuery(
                'SELECT g FROM ' . AbstractGestureVariant::class . ' g WHERE g.donorIdentity = :donorIdentity AND '
                . self::SHIPPED_ROWS
            )
            ->setParameter('donorIdentity', $donorIdentity)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /**
     * Returns the author's Enabled choices, by donor name; a variant without one keeps its stock default.
     *
     * @return array<string, bool>
     */
    public static function choices(): array
    {
        $rows = self::getInstance()->entityManager->getConnection()->fetchAllKeyValue(
            'SELECT donor_identity, enabled FROM core_gesture_variant_choice ORDER BY donor_identity LIMIT 256'
        );

        return array_map(static fn (mixed $enabled): bool => (bool) $enabled, $rows);
    }

    /**
     * Returns the configured DAO instance.
     */
    private static function getInstance(): self
    {
        return self::$instance ?? throw new LogicException(
            'Database::boot() must be called before reading the gesture catalog.'
        );
    }
}
