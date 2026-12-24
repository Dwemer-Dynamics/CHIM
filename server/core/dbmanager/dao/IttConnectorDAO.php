<?php

declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractIttConnector;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

class IttConnectorDAO
{
    private static ?self $instance = null;

    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    public static function find(int $id): ?AbstractIttConnector
    {
        return self::getInstance()->getRepository()->find($id);
    }

    /** @return array<int, AbstractIttConnector> */
    public static function findAll(): array
    {
        return self::getInstance()->getRepository()->findAll();
    }

    private static function getInstance(): self
    {
        return self::$instance ?? throw new \LogicException(
            'Database::boot() must be called before querying ITT connectors.'
        );
    }

    private function getRepository(): EntityRepository
    {
        return $this->entityManager->getRepository(AbstractIttConnector::class);
    }
}
