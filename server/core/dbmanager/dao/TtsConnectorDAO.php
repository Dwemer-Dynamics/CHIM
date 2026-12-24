<?php

declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractTtsConnector;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

class TtsConnectorDAO
{
    private static ?self $instance = null;

    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    public static function find(int $id): ?AbstractTtsConnector
    {
        return self::getInstance()->getRepository()->find($id);
    }

    /**
     * Writes the changes made to a connector loaded by this DAO.
     */
    public static function save(AbstractTtsConnector $connector): void
    {
        $entityManager = self::getInstance()->entityManager;
        $entityManager->persist($connector);
        $entityManager->flush();
    }

    /** @return array<int, AbstractTtsConnector> */
    public static function findAll(): array
    {
        return self::getInstance()->getRepository()->findAll();
    }

    private static function getInstance(): self
    {
        return self::$instance ?? throw new \LogicException(
            'Database::boot() must be called before querying TTS connectors.'
        );
    }

    private function getRepository(): EntityRepository
    {
        return $this->entityManager->getRepository(AbstractTtsConnector::class);
    }
}
