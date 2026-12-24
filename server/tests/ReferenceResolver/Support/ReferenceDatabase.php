<?php

/**
 * Creates the reference and NPC registration tables in memory for tests.
 */
declare(strict_types=1);

namespace Chim\Tests\ReferenceResolver\Support;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractNpc;
use Chim\Core\Entities\Base\AbstractNpcActor;
use Chim\Core\Entities\Base\AbstractNpcBiographyApplication;
use Chim\Core\Entities\Base\AbstractNpcBiographyTemplate;
use Chim\Core\Entities\Base\AbstractNpcProfileRule;
use Chim\Core\Entities\Base\AbstractGameFile;
use Chim\Core\Entities\Base\AbstractProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;

final class ReferenceDatabase
{
    /**
     * Boots the application database layer on fresh tables and returns the raw connection for seeding.
     */
    public static function boot(): Connection
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $entityManager = new EntityManager($connection, $configuration);
        (new SchemaTool($entityManager))->createSchema([
            $entityManager->getClassMetadata(AbstractGameFile::class),
            $entityManager->getClassMetadata(AbstractNpc::class),
            $entityManager->getClassMetadata(AbstractNpcActor::class),
            $entityManager->getClassMetadata(AbstractNpcBiographyApplication::class),
            $entityManager->getClassMetadata(AbstractNpcBiographyTemplate::class),
            $entityManager->getClassMetadata(AbstractProfile::class),
            $entityManager->getClassMetadata(AbstractNpcProfileRule::class),
        ]);
        // Registration checks the creator's migration-owned placement key before reusing a runtime ID.
        $connection->executeStatement('CREATE TABLE core_character_creation (character_id INTEGER PRIMARY KEY, creation_key TEXT)');
        Database::bootWith($entityManager);

        return $connection;
    }

    /**
     * Stores one actor link the way the NPC import would.
     */
    public static function addActor(Connection $connection, int $characterId, string $plugin, string $refId, string $name): void
    {
        $connection->insert('core_npc_actor', [
            'character_id' => $characterId,
            'plugin' => $plugin,
            'refid' => $refId,
            'name' => $name,
        ]);
    }
}
