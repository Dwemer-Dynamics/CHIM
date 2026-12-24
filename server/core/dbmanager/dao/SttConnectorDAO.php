<?php

/**
 * Reads STT connectors for the system entity; Database::boot() configures it.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractSttConnector;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

class SttConnectorDAO
{
    private static ?self $instance = null;

    /**
     * Keeps the shared EntityManager; use configure().
     */
    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Hands the DAO the shared EntityManager; called by Database.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /**
     * Returns the STT connector with the given ID, or null when it does not exist.
     */
    public static function find(int $id): ?AbstractSttConnector
    {
        return self::getInstance()->getRepository()->find($id);
    }

    /**
     * Returns the configured DAO, or fails when the database was never booted.
     */
    private static function getInstance(): self
    {
        return self::$instance ?? throw new \LogicException(
            'Database::boot() must be called before querying STT connectors.'
        );
    }

    /**
     * Returns the Doctrine repository of STT connectors.
     */
    private function getRepository(): EntityRepository
    {
        return $this->entityManager->getRepository(AbstractSttConnector::class);
    }
}
