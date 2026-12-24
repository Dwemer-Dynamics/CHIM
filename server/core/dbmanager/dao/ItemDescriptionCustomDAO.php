<?php

/**
 * Writes and removes authored item descriptions (core_item_description_custom).
 *
 * Generated rows (origin game or picture) in the same table are written by
 * ItemDescriptionDAO for ItemVision; save() turns one into an authored row.
 *
 * Plain SQL through DBAL, like the supplied rows, so writing one never flushes
 * other pending entity changes. The keys come already checked from the
 * ItemDescriptionCustom system entity.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class ItemDescriptionCustomDAO
{
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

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
     * Creates or replaces the authored row of one key; created_at of an existing row is kept.
     */
    public static function save(string $plugin, string $baseid, ?string $name, ?string $description, DateTimeImmutable $now, string $origin = 'manual', ?string $tags = null): void
    {
        // origin: 'manual' (typed in the editor) or 'import' (stored from an uploaded file); the last write decides.
        self::getInstance()->connection()->executeStatement(
            'INSERT INTO core_item_description_custom (plugin, baseid, name, description, created_at, updated_at, origin, tags) '
            . 'VALUES (:plugin, :baseid, :name, :description, :now, :now, :origin, :tags) '
            . 'ON CONFLICT (plugin, baseid) DO UPDATE SET name = EXCLUDED.name, description = EXCLUDED.description, updated_at = EXCLUDED.updated_at, '
            . 'origin = EXCLUDED.origin' . ($tags === null ? '' : ', tags = EXCLUDED.tags'),
            ['plugin' => $plugin, 'baseid' => $baseid, 'tags' => $tags ?? '', 'name' => $name, 'description' => $description, 'now' => $now->format(self::TIME_FORMAT),
                'origin' => $origin === 'import' ? 'import' : 'manual']
        );
    }

    /**
     * Deletes the authored row of one key and tells whether there was one.
     */
    public static function delete(string $plugin, string $baseid): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'DELETE FROM core_item_description_custom WHERE plugin = :plugin AND baseid = :baseid',
            ['plugin' => $plugin, 'baseid' => $baseid]
        ) > 0;
    }

    /**
     * Returns the number of authored rows.
     */
    public static function count(): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            "SELECT COUNT(*) FROM core_item_description_custom WHERE origin NOT IN ('game', 'picture')"
        );
    }

    /**
     * Returns the number of generated rows with text, from the game's text or a picture.
     */
    public static function countGenerated(): int
    {
        return (int) self::getInstance()->connection()->fetchOne(
            "SELECT COUNT(*) FROM core_item_description_custom WHERE origin IN ('game', 'picture') AND description <> ''"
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
            'Database::boot() must be called before writing authored item descriptions.'
        );
    }
}
