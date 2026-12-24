<?php

/** Minimal settings store, including the chat modes exposed by the settings schema. */
declare(strict_types=1);

namespace Chim\Tests\Support;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractChatMode;
use Chim\Core\Entities\Base\AbstractConfigSetting;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;

final class SettingsDatabase
{
    public static function boot(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $manager = new EntityManager($connection, $configuration);
        (new SchemaTool($manager))->createSchema([
            $manager->getClassMetadata(AbstractConfigSetting::class),
            $manager->getClassMetadata(AbstractChatMode::class),
        ]);
        $connection->insert('core_chat_mode', ['mode_key' => 'standard', 'name' => 'Standard', 'is_standard' => 1]);
        Database::bootWith($manager);
    }
}
