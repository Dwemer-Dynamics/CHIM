<?php

/**
 * Reads and writes the rows of core_plugins for the Plugin entity.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractPlugin;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class PluginDAO
{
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
     * Returns the row of one plugin, or null when it was never found.
     */
    public static function find(string $id): ?AbstractPlugin
    {
        return self::getInstance()->entityManager->find(AbstractPlugin::class, $id);
    }

    /**
     * Returns every plugin row, ordered by id.
     *
     * @return array<int, AbstractPlugin>
     */
    public static function findAll(): array
    {
        return self::getInstance()->entityManager
            ->getRepository(AbstractPlugin::class)
            ->findBy([], ['id' => 'ASC']);
    }

    /**
     * Stores the row of a newly found plugin.
     */
    public static function add(AbstractPlugin $plugin): AbstractPlugin
    {
        $entityManager = self::getInstance()->entityManager;
        $entityManager->persist($plugin);
        $entityManager->flush();

        return $plugin;
    }

    /**
     * Applies a change to the stored row of a plugin and saves it.
     *
     * @param callable(AbstractPlugin): void $change
     * @throws LogicException When the plugin has no row.
     */
    public static function update(string $id, callable $change): AbstractPlugin
    {
        $plugin = self::find($id) ?? throw new LogicException("Plugin '{$id}' has no row in core_plugins.");
        $change($plugin);
        self::getInstance()->entityManager->flush();

        return $plugin;
    }

    /**
     * Deletes the row of a plugin, if it has one.
     */
    public static function remove(string $id): void
    {
        $entityManager = self::getInstance()->entityManager;
        $plugin = self::find($id);
        if ($plugin !== null) {
            $entityManager->remove($plugin);
            $entityManager->flush();
        }
    }

    /**
     * Returns the configured instance.
     *
     * @throws LogicException When Database::boot() has not configured it.
     */
    private static function getInstance(): self
    {
        return self::$instance ?? throw new LogicException(
            'PluginDAO must be configured through Database::boot() before use.'
        );
    }
}
