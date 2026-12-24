<?php

/**
 * Provides the Doctrine persistence bridge for servers.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractServer;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

class ServerDAO
{
    private static ?self $instance = null;

    private function __construct(
        private readonly EntityManagerInterface $entityManager
    ) {
    }

    /**
     * Configures the shared DAO instance with the application EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /**
     * Finds a server by its database identifier.
     */
    public static function find(int $id): ?AbstractServer
    {
        return self::getInstance()->getRepository()->find($id);
    }

    /**
     * Returns all persisted servers.
     *
     * @return array<int, AbstractServer>
     */
    public static function findAll(): array
    {
        return self::getInstance()->getRepository()->findAll();
    }

    /**
     * Returns the number of persisted servers.
     */
    public static function count(): int
    {
        return self::getInstance()->getRepository()->count([]);
    }

    /**
     * Saves a new or changed server.
     */
    public static function save(AbstractServer $server): void
    {
        $entityManager = self::getInstance()->entityManager;
        $entityManager->persist($server);
        $entityManager->flush();
    }

    /**
     * Returns the configured singleton or reports missing application setup.
     */
    private static function getInstance(): self
    {
        if (self::$instance === null) {
            throw new \LogicException(
                'Database::boot() must be called before querying servers.'
            );
        }

        return self::$instance;
    }

    /**
     * Returns the Doctrine repository for the mapped server entity.
     */
    private function getRepository(): EntityRepository
    {
        return $this->entityManager->getRepository(AbstractServer::class);
    }
}
