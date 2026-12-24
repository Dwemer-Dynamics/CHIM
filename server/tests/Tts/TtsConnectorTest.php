<?php

/**
 * Tests loading, changing, and saving a TTS connector through the system class, on an in-memory SQLite database.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractApiBadge;
use Chim\Core\Entities\Base\AbstractTtsConnector;
use Chim\Core\Entities\System\TtsConnector;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use LogicException;
use PHPUnit\Framework\TestCase;

final class TtsConnectorTest extends TestCase
{
    private EntityManagerInterface $entityManager;

    /**
     * Creates a database holding connector #4 with the seeded audio.cpp settings.
     */
    protected function setUp(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $this->entityManager = new EntityManager($connection, $configuration);
        (new SchemaTool($this->entityManager))->createSchema([
            $this->entityManager->getClassMetadata(AbstractApiBadge::class),
            $this->entityManager->getClassMetadata(AbstractTtsConnector::class),
        ]);
        $connection->insert('core_tts_connector', [
            'id' => 4,
            'driver' => 'pockettts',
            'label' => 'audio.cpp',
            'metadata' => '{"language":"en"}',
            'url' => 'http://127.0.0.1:8086',
            'voice_field' => 'voiceid',
        ]);
        Database::bootWith($this->entityManager);
    }

    /**
     * New metadata is stored and the other columns stay as they were.
     */
    public function testChangedMetadataIsSaved(): void
    {
        $metadata = [
            'extra_parameters' => [],
            'disable_streaming' => false,
            'remove_action_prompt' => false,
            'extra_parameters_enabled' => true,
        ];
        $connector = TtsConnector::findById(4);

        $connector?->setMetadata($metadata);
        $connector?->save();

        $stored = $this->entityManager->getConnection()->fetchAssociative('SELECT * FROM core_tts_connector WHERE id = 4');
        $this->assertSame($metadata, json_decode((string) $stored['metadata'], true));
        $this->assertSame('pockettts', $stored['driver']);
        $this->assertSame('http://127.0.0.1:8086', $stored['url']);
        $this->assertSame($metadata, TtsConnector::findById(4)?->getMetadata());
    }

    /**
     * Changing a loaded connector without saving it leaves the database untouched.
     */
    public function testChangesNeedSave(): void
    {
        TtsConnector::findById(4)?->setMetadata(['language' => 'es']);
        $this->entityManager->flush();

        $this->assertSame(['language' => 'en'], TtsConnector::findById(4)?->getMetadata());
    }

    /**
     * A connector that was never stored cannot be saved yet.
     */
    public function testUnstoredConnectorCannotBeSaved(): void
    {
        $this->expectException(LogicException::class);

        (new TtsConnector())->save();
    }
}
