<?php

/**
 * Tests how the ContextManager adds the player's vicinity to the scene: the off switch, a location the game reports,
 * and positions with whole or fractional coordinates.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractConfigSetting;
use Chim\Core\Entities\Base\AbstractLocation;
use Chim\Core\Entities\Base\AbstractLocationMarker;
use Chim\Core\Entities\Base\AbstractLocationCatalogState;
use Chim\Core\Entities\Base\AbstractLocationCustom;
use Chim\Core\Entities\Base\AbstractLocationState;
use Chim\Core\Entities\Base\AbstractGameFile;
use Chim\Core\Entities\Base\AbstractWorldspace;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\DialogueContextRequest;
use Chim\Managers\LocationManager\LocationManager;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class ContextVicinityTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const TAMRIEL = ['rid' => '0000003C', 'editor_id' => 'Tamriel', 'name' => 'Skyrim', 'parent_rid' => null, 'uses_parent_map' => false];

    private LocationManager $locations;

    /**
     * Boots the settings and catalog tables with a hold and a city in it, both placed on Tamriel's map.
     */
    protected function setUp(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $entityManager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration), $configuration);
        (new SchemaTool($entityManager))->createSchema(array_map($entityManager->getClassMetadata(...), [
            AbstractConfigSetting::class, AbstractGameFile::class, AbstractWorldspace::class,
            AbstractLocation::class, AbstractLocationMarker::class, AbstractLocationState::class, AbstractLocationCustom::class, AbstractLocationCatalogState::class,
        ]));
        Database::bootWith($entityManager);
        $now = new DateTimeImmutable('2026-11-20 10:00:00');
        (new LoadOrderSynchronizer())->synchronize([['name' => 'Skyrim.esm', 'compile_index' => 0]], $now);
        $this->locations = LocationManager::createDefault();
        $marker = static fn (string $rid, float $x): array => ['type' => 'map_marker', 'rid' => $rid, 'interior' => false,
            'worldspace' => self::TAMRIEL, 'position' => [$x, 0.0, 0.0], 'disabled' => false];
        $this->locations->upsertRecords([
            ['rid' => '00016772', 'name' => 'Whiterun Hold', 'keywords' => ['LocTypeHold'], 'markers' => [$marker('00016773', 0.0)]],
            ['rid' => '00018A56', 'name' => 'Whiterun', 'parent_rid' => '00016772', 'markers' => [$marker('00018A57', 10000.0)]],
        ], null, $now);
    }

    /**
     * Outdoors with whole or fractional coordinates, the nearest location is added; the off switch removes it.
     */
    public function testAddsTheNearestLocationUnlessSwitchedOff(): void
    {
        foreach ([['x' => 13000, 'y' => 0], ['x' => 13000.5, 'y' => -0.5]] as $coordinates) {
            $observation = $this->withVicinity(null, ['position' => ['worldspace_rid' => '0000003C'] + $coordinates]);
            $this->assertSame(['Whiterun', 'near'], [$observation['vicinity']['name'], $observation['vicinity']['relation']]);
        }

        (new ConfigManager())->set(ConfigManager::LOCATION_VICINITY, false);
        $this->assertArrayNotHasKey('vicinity', $this->withVicinity(null, ['position' => ['worldspace_rid' => '0000003C', 'x' => 13000.0, 'y' => 0.0]]));
    }

    /**
     * A reported city keeps the scene as it is; a reported hold, as in open country, still gets the nearest location.
     */
    public function testAReportedLocationDecidesWhetherTheNearestPlaceIsNamed(): void
    {
        $position = ['worldspace_rid' => '0000003C', 'x' => 13000.0, 'y' => 0.0];
        $city = (int) $this->locations->resolveRid('00018A56')->stableId;
        $hold = (int) $this->locations->resolveRid('00016772')->stableId;

        $this->assertArrayNotHasKey('vicinity', $this->withVicinity($city, ['location_rid' => '00018A56', 'position' => $position]));
        $this->assertSame('Whiterun', $this->withVicinity($hold, ['location_rid' => '00016772', 'position' => $position])['vicinity']['name']);
    }

    /**
     * Without a usable position nothing is looked up and the observation stays as it was.
     */
    public function testNeedsAUsablePosition(): void
    {
        foreach ([[], ['position' => 'here'], ['position' => ['x' => 1.0, 'y' => 2.0]], ['position' => ['worldspace_rid' => '0000003C', 'x' => '1', 'y' => 2.0]]] as $observation) {
            $this->assertSame($observation, $this->withVicinity(null, $observation));
        }
    }

    /**
     * Calls the ContextManager's private step for one dialogue request with the given catalog location.
     *
     * @param array<string, mixed> $observation
     * @return array<string, mixed>
     */
    private function withVicinity(?int $locationId, array $observation): array
    {
        $request = new DialogueContextRequest(self::PLAYTHROUGH, 0, 0, locationId: $locationId, location: $observation);

        return (new ReflectionMethod(ContextManager::class, 'withVicinity'))->invoke(null, $request, $observation);
    }
}
