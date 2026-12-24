<?php

declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractLlmConnector;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

class LlmConnectorDAO
{
    private static ?self $instance = null;

    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    public static function find(int $id): ?AbstractLlmConnector
    {
        return self::getInstance()->getRepository()->find($id);
    }

    /** Check a queued request against the current row, bypassing the entity cache. */
    public static function stillTargets(int $id, string $url, string $model): bool
    {
        return (bool) self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT 1 FROM core_llm_connector WHERE id = ? AND trim(url) = ? AND trim(model) = ?',
            [$id, trim($url), trim($model)]
        );
    }

    /** @return array<int, AbstractLlmConnector> */
    public static function findAll(): array
    {
        return self::getInstance()->getRepository()->findAll();
    }

    /**
     * Loads the connectors with these ids in one query.
     *
     * @param list<int> $ids
     * @return list<AbstractLlmConnector>
     */
    public static function findByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return self::getInstance()->getRepository()->findBy(['id' => $ids]);
    }

    private static function getInstance(): self
    {
        return self::$instance ?? throw new \LogicException(
            'Database::boot() must be called before querying LLM connectors.'
        );
    }

    private function getRepository(): EntityRepository
    {
        return $this->entityManager->getRepository(AbstractLlmConnector::class);
    }
}
