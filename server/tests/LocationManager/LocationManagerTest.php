<?php

/**
 * Tests storing exported location records, the hierarchy, holds, global positions and location references.
 */
declare(strict_types=1);

namespace Chim\Tests\LocationManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractLocation;
use Chim\Core\Entities\Base\AbstractLocationMarker;
use Chim\Core\Entities\Base\AbstractLocationCatalogState;
use Chim\Core\Entities\Base\AbstractLocationCustom;
use Chim\Core\Entities\Base\AbstractLocationState;
use Chim\Core\Entities\Base\AbstractGameFile;
use Chim\Core\Entities\Base\AbstractWorldspace;
use Chim\Managers\LocationManager\LocationManager;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Managers\ReferenceResolver\UnresolvedReason;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class LocationManagerTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const TAMRIEL = ['rid' => '0000003C', 'editor_id' => 'Tamriel', 'name' => 'Skyrim'];

    private Connection $connection;
    private LocationManager $manager;
    private DateTimeImmutable $now;

    /**
     * Boots fresh catalog tables with a load order of the base game and one mod at index 1A.
     */
    protected function setUp(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $entityManager = new EntityManager($this->connection, $configuration);
        (new SchemaTool($entityManager))->createSchema(array_map(
            $entityManager->getClassMetadata(...),
            [AbstractGameFile::class, AbstractWorldspace::class, AbstractLocation::class, AbstractLocationMarker::class, AbstractLocationState::class, AbstractLocationCustom::class, AbstractLocationCatalogState::class]
        ));
        Database::bootWith($entityManager);
        $this->now = new DateTimeImmutable('2026-11-09 10:00:00');
        $this->loadOrder(['Skyrim.esm', 'Update.esm', 'Dawnguard.esm'], 0x1A);
        $this->manager = LocationManager::createDefault();
    }

    /**
     * A location with a map marker in Tamriel gets that marker's coordinates, and resolves by its rid.
     */
    public function testStoresALocationWithItsMapMarkerPosition(): void
    {
        $summary = $this->manager->upsertRecords([$this->hold(), $this->location('000C342D', 'Hall of the Vigilant', '00016772', [
            $this->marker('map_marker', '000C342A', [20037.6, 67241.6, 9800.0], false, self::TAMRIEL),
            $this->marker('location_center', '0010F7BD', [10.0, 20.0, 0.0], true),
        ])], self::PLAYTHROUGH, $this->now);

        $this->assertSame(2, $summary['inserted']);
        $this->assertSame([], $summary['refused']);
        $resolution = $this->manager->resolveRid('000C342D');
        $this->assertTrue($resolution->isResolved());
        $description = $this->manager->describe((int) $resolution->stableId, self::PLAYTHROUGH);
        $this->assertSame('Hall of the Vigilant', $description['name']);
        $this->assertSame('The Pale', $description['hold']['name']);
        $this->assertSame([['location_id' => $description['hold']['location_id'], 'name' => 'The Pale']], $description['parents']);
        $this->assertSame('map_marker', $description['position']['source']);
        $this->assertEqualsWithDelta(20037.6, $description['position']['x'], 0.001);
        $this->assertFalse($description['cleared']);
    }

    /**
     * An interior without an outdoor marker takes the position of its grandparent, even when the parent arrives later.
     */
    public function testAnInteriorInheritsTheNearestAncestorPosition(): void
    {
        $inn = $this->location('00020000', 'Silver-Blood Inn', '00020001', [
            $this->marker('location_center', '00020010', [1.0, 2.0, 3.0], true),
        ]);
        $this->manager->upsertRecords([$inn], null, $this->now);
        $this->assertNull($this->describeRid('00020000')['position']);

        $city = $this->location('00020001', 'Markarth', '00020002', []);
        $hold = $this->location('00020002', 'The Reach', null, [
            $this->marker('map_marker', '00020020', [-170000.0, 5000.0, 0.0], false, self::TAMRIEL),
        ], ['LocTypeHold']);
        $this->manager->upsertRecords([$city, $hold], null, $this->now);

        $description = $this->describeRid('00020000');
        $this->assertSame('parent', $description['position']['source']);
        $this->assertEqualsWithDelta(-170000.0, $description['position']['x'], 0.001);
        $this->assertSame(['Markarth', 'The Reach'], array_column($description['parents'], 'name'));
        $this->assertSame('The Reach', $description['hold']['name']);
    }

    /**
     * A marker in a walled-city worldspace counts as a Tamriel position; one in a worldspace with its own map does too, on that map.
     */
    public function testCityWorldspacesShareTheTamrielMap(): void
    {
        $riften = ['rid' => '0001691D', 'editor_id' => 'RiftenWorld', 'name' => 'Riften', 'parent_rid' => '0000003C'];
        $this->manager->upsertRecords([
            $this->location('00030000', 'Tamriel anchor', null, [$this->marker('map_marker', '00030001', [0.0, 0.0, 0.0], false, self::TAMRIEL)]),
            $this->location('00030002', 'Riften Market', null, [$this->marker('map_marker', '00030003', [174259.2, -97022.5, 0.0], false, $riften)]),
        ], null, $this->now);

        $tamriel = $this->describeRid('00030000')['position']['map_worldspace_id'];
        $this->assertSame($tamriel, $this->describeRid('00030002')['position']['map_worldspace_id']);
    }

    /**
     * Disabled markers and markers indoors are not used for the location's own position.
     */
    public function testDisabledAndInteriorMarkersGiveNoPosition(): void
    {
        $this->manager->upsertRecords([$this->location('00040000', 'Closed Fort', null, [
            $this->marker('map_marker', '00040001', [5.0, 5.0, 0.0], false, self::TAMRIEL, true),
            $this->marker('location_center', '00040002', [6.0, 6.0, 0.0], true, self::TAMRIEL),
            $this->marker('outside_entrance', '00040003', [7.0, 8.0, 0.0], false, self::TAMRIEL),
        ])], null, $this->now);

        $position = $this->describeRid('00040000')['position'];
        $this->assertSame('outside_entrance', $position['source']);
        $this->assertEqualsWithDelta(7.0, $position['x'], 0.001);
    }

    /**
     * A mod location is stored by plugin and local FormID, so it is found again after the mod moves in the load order.
     */
    public function testAModLocationSurvivesALoadOrderChange(): void
    {
        $this->manager->upsertRecords([$this->location('1A01F15C', 'Forest Den', null, [], ['LocTypeBanditCamp'])], null, $this->now);
        $before = $this->manager->resolveRid('1A01F15C')->stableId;

        $this->loadOrder(['Skyrim.esm', 'Update.esm', 'Dawnguard.esm'], 0x05);
        $summary = $this->manager->upsertRecords([$this->location('0501F15C', 'Forest Den', null, [], ['LocTypeBanditCamp'])], null, $this->now);

        $this->assertSame(1, $summary['updated']);
        $this->assertSame($before, $this->manager->resolveRid('0501F15C')->stableId);
        $this->assertSame(UnresolvedReason::UnknownPluginPrefix, $this->manager->resolveRid('1A01F15C')->reason);
        $this->assertSame(['Bandit Camp'], $this->describeRid('0501F15C')['tags']);
    }

    /**
     * Sending the same record twice changes nothing, and a marker listed twice is stored once.
     */
    public function testUpsertIsIdempotentAndDeduplicatesMarkers(): void
    {
        $marker = $this->marker('map_marker', '000C342A', [1.0, 2.0, 3.0], false, self::TAMRIEL);
        $record = $this->location('000C342D', 'Hall of the Vigilant', null, [$marker, $marker]);

        $this->manager->upsertRecords([$record], null, $this->now);
        $summary = $this->manager->upsertRecords([$record], null, $this->now);

        $this->assertSame(1, $summary['unchanged']);
        $this->assertSame(0, $summary['recomputed']);
        $this->assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_location_marker'));
    }

    /**
     * Invalid records, runtime forms and unknown plugins are refused one by one; the rest are stored.
     */
    public function testRefusesBadRecordsAndKeepsTheOthers(): void
    {
        $summary = $this->manager->upsertRecords([
            ['rid' => 'nope'],
            $this->location('0000A001', '  ', null, []),
            $this->location('FF000123', 'Runtime place', null, []),
            $this->location('7700ABCD', 'Unknown mod', null, []),
            $this->location('0000A000', 'Good', null, [$this->marker('map_marker', 'FF000001', [1.0, 1.0, 1.0], false, self::TAMRIEL)]),
        ], null, $this->now);

        $this->assertSame(['invalid_record', 'invalid_record', 'runtime_form', 'unknown_plugin_prefix'], array_column($summary['refused'], 'reason'));
        $this->assertSame('Location 0000A001 has no name.', $summary['refused'][1]['error']);
        $this->assertSame(1, $summary['inserted']);
        $this->assertSame(1, $summary['skipped_markers']);
    }

    /**
     * More than the batch limit is refused as a whole.
     */
    public function testRefusesTooManyRecords(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->manager->upsertRecords(array_fill(0, LocationManager::MAX_RECORDS + 1, $this->location('0000A000', 'x', null, [])), null, $this->now);
    }

    /**
     * Describes the location stored for a runtime ID.
     *
     * @return array<string, mixed>
     */
    private function describeRid(string $rid): array
    {
        $resolution = $this->manager->resolveRid($rid);
        $this->assertTrue($resolution->isResolved(), "{$rid} should resolve");

        return $this->manager->describe((int) $resolution->stableId);
    }

    /**
     * Stores a load order of the given masters plus MyMod.esp at the given index.
     *
     * @param list<string> $masters
     */
    private function loadOrder(array $masters, int $modIndex): void
    {
        $plugins = [];
        foreach ($masters as $index => $name) {
            $plugins[] = ['name' => $name, 'compile_index' => $index];
        }
        $plugins[] = ['name' => 'MyMod.esp', 'compile_index' => $modIndex];
        (new LoadOrderSynchronizer())->synchronize($plugins, $this->now);
    }

    /**
     * Returns The Pale, a hold with a map marker.
     *
     * @return array<string, mixed>
     */
    private function hold(): array
    {
        return $this->location('00016772', 'The Pale', null, [
            $this->marker('map_marker', '00016773', [30000.0, 70000.0, 0.0], false, self::TAMRIEL),
        ], ['LocTypeHold']);
    }

    /**
     * Builds a location record as the DLL sends it.
     *
     * @param list<array<string, mixed>> $markers
     * @param list<string> $keywords
     * @return array<string, mixed>
     */
    private function location(string $rid, string $name, ?string $parentRid, array $markers, array $keywords = []): array
    {
        return ['rid' => $rid, 'name' => $name, 'parent_rid' => $parentRid, 'keywords' => $keywords, 'cleared' => false, 'markers' => $markers];
    }

    /**
     * Builds a marker as the DLL sends it.
     *
     * @param array{0: float, 1: float, 2: float} $position
     * @param array<string, mixed>|null $worldspace
     * @return array<string, mixed>
     */
    private function marker(string $type, string $rid, array $position, bool $interior, ?array $worldspace = null, bool $disabled = false): array
    {
        return ['type' => $type, 'rid' => $rid, 'interior' => $interior, 'worldspace' => $interior ? null : $worldspace, 'position' => $position, 'disabled' => $disabled];
    }
}
