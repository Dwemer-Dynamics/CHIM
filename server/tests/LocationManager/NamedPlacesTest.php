<?php

/**
 * Tests the places a player names in the game: creating, renaming and removing them, who sees them, the checks on
 * untrusted input, and the words that say where a position is (at a place, near or around a location, in the wilds).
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
use Chim\Core\Entities\System\Location;
use Chim\Managers\LocationManager\LocationManager;
use Chim\Managers\LocationManager\LocationPlaceInput;
use Chim\Managers\LocationManager\VicinityFinder;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Managers\WorldManager\LocationObservation;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NamedPlacesTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const OTHER_PLAYTHROUGH = '9a1c7d2e-0b3f-4c5a-8d6e-7f8091a2b3c4';
    private const TAMRIEL = ['rid' => '0000003C', 'editor_id' => 'Tamriel', 'name' => 'Skyrim', 'parent_rid' => null, 'uses_parent_map' => false];
    private const NEAR = 4096.0;
    private const AROUND = 12288.0;

    private Connection $connection;
    private LocationManager $manager;
    private DateTimeImmutable $now;

    /**
     * Boots fresh catalog tables with the base game's load order and a small catalog: a hold, a city in it and an interior.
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
        $this->now = new DateTimeImmutable('2026-11-20 10:00:00');
        (new LoadOrderSynchronizer())->synchronize([
            ['name' => 'Skyrim.esm', 'compile_index' => 0],
            ['name' => 'Dragonborn.esm', 'compile_index' => 2],
        ], $this->now);
        $this->manager = LocationManager::createDefault();

        $solstheim = ['rid' => '02000800', 'editor_id' => 'DLC2SolstheimWorld', 'name' => 'Solstheim', 'parent_rid' => null, 'uses_parent_map' => false];
        $this->manager->upsertRecords([
            $this->location('00016772', 'Whiterun Hold', null, [$this->mapMarker('00016773', 0.0, 0.0, self::TAMRIEL)], ['LocTypeHold']),
            $this->location('00018A56', 'Whiterun', '00016772', [$this->mapMarker('00018A57', 10000.0, 0.0, self::TAMRIEL)]),
            // An interior has no position of its own; it only inherits Whiterun's.
            $this->location('00018A58', 'The Bannered Mare', '00018A56', []),
            $this->location('02018000', 'Raven Rock', null, [$this->mapMarker('02018001', 10000.0, 0.0, $solstheim)]),
        ], null, $this->now);
    }

    /**
     * Naming a place stores a player row at the player's position, under the game location the player is in.
     */
    public function testNamesThePlaceThePlayerStandsOn(): void
    {
        $answer = $this->apply(['action' => 'create', 'kind' => 'player', 'name' => "  Hunter's   Camp ", 'radius' => 1024, 'location_rid' => '00018A56'], 40000.0, 500.0);

        $this->assertSame(200, $answer['status']);
        $this->assertSame('created', $answer['body']['outcome']);
        $this->assertSame("Hunter's Camp", $answer['body']['here']['name']);
        $this->assertSame('player', $answer['body']['here']['kind']);
        $this->assertSame([1, LocationManager::MAX_PLAYER_PLACES], [$answer['body']['count'], $answer['body']['limit']]);

        $row = $this->connection->fetchAssociative('SELECT * FROM core_location WHERE location_id = ?', [$answer['body']['here']['location_id']]);
        $this->assertSame(['player', self::PLAYTHROUGH, 'manual', 'utilities'], [$row['kind'], $row['playthrough_id'], $row['position_source'], $row['source']]);
        $this->assertEqualsWithDelta(40000.0, (float) $row['map_x'], 0.001);
        $this->assertEqualsWithDelta(1024.0, (float) $row['radius'], 0.001);
        $this->assertNull($row['plugin']);
        $description = $this->manager->describe((int) $row['location_id']);
        $this->assertSame(['Whiterun', 'Whiterun Hold'], array_column($description['parents'], 'name'));
        $this->assertSame('Whiterun Hold', $description['hold']['name']);
        $this->assertSame('manual', $description['position']['source']);
    }

    /**
     * A position is at a place only inside its radius; where two places overlap, the nearest centre wins.
     */
    public function testTheRadiusDecidesWhichPlaceHoldsAPosition(): void
    {
        $this->apply(['action' => 'create', 'kind' => 'player', 'name' => 'Wide Meadow', 'radius' => 4000], 40000.0, 0.0);
        $this->apply(['action' => 'create', 'kind' => 'player', 'name' => 'Old Oak', 'radius' => 300], 41000.0, 0.0);

        $this->assertSame('Wide Meadow', $this->apply(['action' => 'look'], 43900.0, 0.0)['body']['here']['name']);
        $this->assertSame('Old Oak', $this->apply(['action' => 'look'], 41200.0, 0.0)['body']['here']['name']);
        $outside = $this->apply(['action' => 'look'], 44100.0, 0.0);
        $this->assertSame(['none', null], [$outside['body']['outcome'], $outside['body']['here']]);
        // The same coordinates on another map are another spot.
        $this->assertNull($this->manager->placeAt('02000800', 41000.0, 0.0, self::PLAYTHROUGH));
    }

    /**
     * A place can be renamed and removed; afterwards nothing is there.
     */
    public function testRenamesAndRemovesAPlace(): void
    {
        $id = $this->apply(['action' => 'create', 'kind' => 'player', 'name' => 'Camp', 'radius' => 1024], 40000.0, 0.0)['body']['here']['location_id'];

        $renamed = $this->apply(['action' => 'rename', 'location_id' => $id, 'name' => 'Lakeside Camp'], 40000.0, 0.0);
        $this->assertSame(['renamed', 'Lakeside Camp'], [$renamed['body']['outcome'], $renamed['body']['here']['name']]);

        $removed = $this->apply(['action' => 'remove', 'location_id' => $id], 40000.0, 0.0);
        $this->assertSame(['removed', null, 0], [$removed['body']['outcome'], $removed['body']['here'], $removed['body']['count']]);
        $this->assertSame(404, $this->apply(['action' => 'remove', 'location_id' => $id], 40000.0, 0.0)['status']);
    }

    /**
     * A player place is seen and changed only by its playthrough; a curated one by all; a game location by none.
     */
    public function testAPlayerPlaceBelongsToItsPlaythrough(): void
    {
        $mine = $this->apply(['action' => 'create', 'kind' => 'player', 'name' => 'My Camp', 'radius' => 1024], 40000.0, 0.0)['body']['here']['location_id'];
        $shared = $this->apply(['action' => 'create', 'kind' => 'curated', 'name' => 'Stables Courtyard', 'radius' => 512], 60000.0, 0.0)['body']['here']['location_id'];
        $this->assertNull($this->connection->fetchOne('SELECT playthrough_id FROM core_location WHERE location_id = ?', [$shared]));

        $this->assertNull($this->apply(['action' => 'look', 'playthrough_id' => self::OTHER_PLAYTHROUGH], 40000.0, 0.0)['body']['here']);
        $this->assertSame('Stables Courtyard', $this->apply(['action' => 'look', 'playthrough_id' => self::OTHER_PLAYTHROUGH], 60000.0, 0.0)['body']['here']['name']);
        foreach (['rename', 'remove'] as $action) {
            $refused = $this->apply(['action' => $action, 'location_id' => $mine, 'name' => 'Taken over', 'playthrough_id' => self::OTHER_PLAYTHROUGH], 40000.0, 0.0);
            $this->assertSame([404, 'unknown_place'], [$refused['status'], $refused['body']['error']]);
        }
        // The other playthrough may use the same name for its own place, and counts only its own.
        $theirs = $this->apply(['action' => 'create', 'kind' => 'player', 'name' => 'My Camp', 'radius' => 1024, 'playthrough_id' => self::OTHER_PLAYTHROUGH], 80000.0, 0.0);
        $this->assertSame([200, 1], [$theirs['status'], $theirs['body']['count']]);

        $whiterun = (int) $this->manager->resolveRid('00018A56')->stableId;
        $this->assertSame(404, $this->apply(['action' => 'rename', 'location_id' => $whiterun, 'name' => 'Not Whiterun'], 40000.0, 0.0)['status']);
        $this->assertSame(404, $this->apply(['action' => 'remove', 'location_id' => $whiterun], 40000.0, 0.0)['status']);
        $this->assertSame('Whiterun', $this->manager->describe($whiterun)['name']);
        $this->assertSame('My Camp', $this->manager->describe($mine)['name']);
    }

    /**
     * A name in use is refused whatever its case, and so is one place more than the playthrough may have.
     */
    public function testRefusesATakenNameAndTooManyPlaces(): void
    {
        $first = $this->apply(['action' => 'create', 'kind' => 'player', 'name' => 'Camp', 'radius' => 1024], 40000.0, 0.0)['body']['here']['location_id'];
        $second = $this->apply(['action' => 'create', 'kind' => 'player', 'name' => 'Mill', 'radius' => 1024], 50000.0, 0.0)['body']['here']['location_id'];

        $taken = $this->apply(['action' => 'create', 'kind' => 'curated', 'name' => 'CAMP', 'radius' => 1024], 60000.0, 0.0);
        $this->assertSame([409, 'name_taken'], [$taken['status'], $taken['body']['error']]);
        $this->assertSame('name_taken', $this->apply(['action' => 'rename', 'location_id' => $second, 'name' => 'camp'], 50000.0, 0.0)['body']['error']);
        // A place may keep its own name with another case.
        $this->assertSame(200, $this->apply(['action' => 'rename', 'location_id' => $first, 'name' => 'CAMP'], 40000.0, 0.0)['status']);

        $map = (int) $this->connection->fetchOne('SELECT map_worldspace_id FROM core_location WHERE location_id = ?', [$first]);
        for ($index = 2; $index < LocationManager::MAX_PLAYER_PLACES; $index++) {
            Location::insertPlace([
                'kind' => 'player', 'name' => "Spot {$index}", 'radius' => 256.0, 'parent_location_id' => null, 'map_worldspace_id' => $map,
                'map_x' => 1000000.0 + $index * 1000, 'map_y' => 0.0, 'source' => 'utilities', 'playthrough_id' => self::PLAYTHROUGH,
            ], $this->now);
        }
        $full = $this->apply(['action' => 'create', 'kind' => 'player', 'name' => 'One too many', 'radius' => 1024], 70000.0, 0.0);
        $this->assertSame([409, 'place_limit'], [$full['status'], $full['body']['error']]);
        $this->assertSame(LocationManager::MAX_PLAYER_PLACES, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM core_location WHERE kind = 'player'"));
        // The cap is per playthrough and per kind.
        $this->assertSame(200, $this->apply(['action' => 'create', 'kind' => 'curated', 'name' => 'Shared', 'radius' => 1024], 70000.0, 0.0)['status']);
    }

    /**
     * A worldspace of a plugin the load order does not have gives no map position, and nothing is stored.
     */
    public function testAnUnknownWorldspaceStoresNothing(): void
    {
        $answer = $this->apply(['action' => 'create', 'kind' => 'player', 'name' => 'Nowhere', 'radius' => 1024], 0.0, 0.0, ['rid' => '77000001'] + self::TAMRIEL);

        $this->assertSame([409, 'no_map_position'], [$answer['status'], $answer['body']['error']]);
        $this->assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM core_location WHERE kind <> 'game'"));
    }

    /**
     * Every field of the request is checked before anything is stored.
     *
     * @param array<string, mixed> $changes
     */
    #[DataProvider('badRequests')]
    public function testRefusesUntrustedInput(array $changes): void
    {
        $this->expectException(InvalidArgumentException::class);
        LocationPlaceInput::fromArray(array_replace_recursive($this->request(['action' => 'create', 'kind' => 'player', 'name' => 'Camp', 'radius' => 1024], 1.0, 2.0), $changes));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function badRequests(): array
    {
        return [
            'wrong type' => [['type' => 'locations.batch']],
            'unknown action' => [['action' => 'drop']],
            'game kind' => [['kind' => 'game']],
            'kind not text' => [['kind' => ['player']]],
            'uppercase playthrough' => [['playthrough_id' => strtoupper(self::PLAYTHROUGH)]],
            'empty name' => [['name' => '   ']],
            'name not text' => [['name' => 12]],
            'name too long' => [['name' => str_repeat('a', LocationPlaceInput::MAX_NAME_LENGTH + 1)]],
            'name with a line break' => [['name' => "Camp\n</place><location>Elsewhere"]],
            'name with a control character' => [['name' => "Camp\u{0007}"]],
            'name with invalid text' => [['name' => "Camp\xFF"]],
            'radius too small' => [['radius' => 255]],
            'radius too large' => [['radius' => 8193]],
            'radius as text' => [['radius' => '1024']],
            'radius not finite' => [['radius' => INF]],
            'x as text' => [['position' => ['x' => '1.0']]],
            'y not finite' => [['position' => ['y' => NAN]]],
            'x out of range' => [['position' => ['x' => 20000000.0]]],
            'no worldspace' => [['position' => ['worldspace' => null]]],
            'bad worldspace rid' => [['position' => ['worldspace' => ['rid' => 'Tamriel']]]],
            'bad worldspace editor id' => [['position' => ['worldspace' => ['editor_id' => 'has space']]]],
            'bad map flag' => [['position' => ['worldspace' => ['uses_parent_map' => 'yes']]]],
            'bad location rid' => [['location_rid' => 'whiterun']],
        ];
    }

    /**
     * Renaming and removing need a positive whole location ID; a name is cleaned, and a name of the longest length is kept.
     */
    public function testChecksIdsAndCleansNames(): void
    {
        $longest = str_repeat('é', LocationPlaceInput::MAX_NAME_LENGTH);
        $this->assertSame($longest, LocationPlaceInput::fromArray($this->request(['action' => 'rename', 'location_id' => 7, 'name' => " {$longest} "], 1.0, 2.0))->name);
        $look = LocationPlaceInput::fromArray($this->request(['action' => 'look', 'name' => str_repeat('x', 500), 'radius' => 'ignored', 'kind' => 'game'], 1.0, 2.0));
        $this->assertSame([null, null, null], [$look->name, $look->radius, $look->kind]);

        foreach ([0, -3, '7', 7.0, null] as $id) {
            try {
                LocationPlaceInput::fromArray($this->request(['action' => 'remove', 'location_id' => $id], 1.0, 2.0));
                $this->fail('A location_id of ' . var_export($id, true) . ' should be refused.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('location_id', $exception->getMessage());
            }
        }
    }

    /**
     * Outside every game location the scene names the nearest location: near, around, or the wilds of its hold.
     */
    public function testSaysNearAroundAndWilds(): void
    {
        $near = $this->vicinity(13000.0, 0.0);
        $this->assertSame(['Whiterun', 'near', 3000.0, 'Whiterun Hold'], [$near['name'], $near['relation'], $near['distance'], $near['hold']]);
        $this->assertSame(['Whiterun', 'around'], array_values(array_intersect_key($this->vicinity(20000.0, 0.0), ['name' => 1, 'relation' => 1])));
        $wilds = $this->vicinity(60000.0, 0.0);
        $this->assertSame(['wilds', 'Whiterun Hold'], [$wilds['relation'], $wilds['hold']]);

        // The game already names a location there: nothing is added.
        $this->assertNull($this->vicinity(13000.0, 0.0, inGameLocation: true));
        // Raven Rock has the same coordinates on another map and is never compared with Tamriel.
        $this->assertSame('Whiterun', $this->vicinity(10000.0, 0.0)['name']);
        $this->assertSame('Raven Rock', $this->vicinity(10000.0, 0.0, worldspaceRid: '02000800')['name']);
        // The inn only inherits Whiterun's position, so it is never the nearest location.
        $tamriel = (int) $this->connection->fetchOne("SELECT map_worldspace_id FROM core_worldspace WHERE baseid = '0000003C'");
        $this->assertSame(['Whiterun Hold', 'Whiterun'], array_column(Location::positionedInMap($tamriel, null), 'name'));
        // A worldspace the catalog does not know gives nothing.
        $this->assertNull($this->vicinity(0.0, 0.0, worldspaceRid: '00012345'));
    }

    /**
     * In open country the game reports the hold as the location; a hold is not a place, so the nearest location is still named.
     */
    public function testAHoldReportedAsTheLocationStillNamesTheNearestPlace(): void
    {
        $hold = (int) $this->manager->resolveRid('00016772')->stableId;
        $city = (int) $this->manager->resolveRid('00018A56')->stableId;
        $position = ['worldspace_rid' => '0000003C', 'x' => 13000.0, 'y' => 0.0];

        $near = $this->manager->vicinity($position, self::PLAYTHROUGH, self::NEAR, self::AROUND, true, $hold);
        $this->assertSame(['Whiterun', 'near'], [$near['name'], $near['relation']]);
        // A location below the hold is a real place: the scene already names it, so nothing is added.
        $this->assertNull($this->manager->vicinity($position, self::PLAYTHROUGH, self::NEAR, self::AROUND, true, $city));
        // A reported location the catalog does not know yet still counts as one.
        $this->assertNull($this->manager->vicinity($position, self::PLAYTHROUGH, self::NEAR, self::AROUND, true, null));
        $this->assertNull($this->manager->vicinity($position, self::PLAYTHROUGH, self::NEAR, self::AROUND, true, 999999));
    }

    /**
     * A curated place is seen by every playthrough, so its name may not repeat any playthrough's own place.
     */
    public function testACuratedNameIsUniqueAcrossPlaythroughs(): void
    {
        $this->apply(['action' => 'create', 'kind' => 'player', 'name' => 'Riverside', 'radius' => 1024, 'playthrough_id' => self::OTHER_PLAYTHROUGH], 40000.0, 0.0);

        $curated = $this->apply(['action' => 'create', 'kind' => 'curated', 'name' => 'riverside', 'radius' => 1024], 60000.0, 0.0);
        $this->assertSame([409, 'name_taken'], [$curated['status'], $curated['body']['error']]);
        // A player place of this playthrough may still use it: the other playthrough's place is never seen with it.
        $this->assertSame(200, $this->apply(['action' => 'create', 'kind' => 'player', 'name' => 'Riverside', 'radius' => 1024], 60000.0, 0.0)['status']);

        $shared = $this->apply(['action' => 'create', 'kind' => 'curated', 'name' => 'Old Mill', 'radius' => 1024], 80000.0, 0.0)['body']['here']['location_id'];
        $renamed = $this->apply(['action' => 'rename', 'location_id' => $shared, 'name' => 'RIVERSIDE'], 80000.0, 0.0);
        $this->assertSame([409, 'name_taken'], [$renamed['status'], $renamed['body']['error']]);
    }

    /**
     * Naming a place never changes a worldspace the export stored, nor the computed values of game locations.
     */
    public function testNamingAPlaceLeavesTheCatalogAsItWas(): void
    {
        $worldspaceBefore = $this->connection->fetchAllAssociative('SELECT * FROM core_worldspace ORDER BY worldspace_id');
        $locationsBefore = $this->connection->fetchAllAssociative("SELECT * FROM core_location WHERE kind = 'game' ORDER BY location_id");

        $renamedWorld = ['name' => 'Somewhere Else', 'editor_id' => 'Other', 'uses_parent_map' => true, 'parent_rid' => '02000800'] + self::TAMRIEL;
        $answer = $this->apply(['action' => 'create', 'kind' => 'player', 'name' => 'Camp', 'radius' => 1024, 'location_rid' => '00018A56'], 40000.0, 0.0, $renamedWorld);

        $this->assertSame(200, $answer['status']);
        $this->assertSame($worldspaceBefore, $this->connection->fetchAllAssociative('SELECT * FROM core_worldspace ORDER BY worldspace_id'));
        $this->assertSame($locationsBefore, $this->connection->fetchAllAssociative("SELECT * FROM core_location WHERE kind = 'game' ORDER BY location_id"));
        // The new place still gets the hold of its parent.
        $this->assertSame('Whiterun Hold', $this->manager->describe($answer['body']['here']['location_id'])['hold']['name']);
    }

    /**
     * A worldspace no export has sent yet is inserted with its map, so a place can be named before the first export.
     */
    public function testAPlaceCanBeNamedBeforeItsWorldspaceIsKnown(): void
    {
        $tundra = ['rid' => '00012345', 'editor_id' => 'NewLands', 'name' => 'New Lands', 'parent_rid' => null, 'uses_parent_map' => false];

        $answer = $this->apply(['action' => 'create', 'kind' => 'player', 'name' => 'First Camp', 'radius' => 1024], 100.0, 100.0, $tundra);

        $this->assertSame(['created', 'First Camp'], [$answer['body']['outcome'], $answer['body']['here']['name']]);
        $row = $this->connection->fetchAssociative("SELECT worldspace_id, map_worldspace_id, name FROM core_worldspace WHERE baseid = '00012345'");
        $this->assertSame('New Lands', $row['name']);
        $this->assertSame((int) $row['worldspace_id'], (int) $row['map_worldspace_id']);
    }

    /**
     * Inside a named place the scene says so, even where the game names a location; another playthrough's place is not used.
     */
    public function testSaysAtANamedPlace(): void
    {
        $this->apply(['action' => 'create', 'kind' => 'player', 'name' => 'Stables Courtyard', 'radius' => 1024], 11000.0, 0.0);

        $at = $this->vicinity(11500.0, 0.0, inGameLocation: true);
        $this->assertSame(['Stables Courtyard', 'at', 'player', 500.0], [$at['name'], $at['relation'], $at['kind'], $at['distance']]);
        // Just outside the radius the place is still the nearest thing to name.
        $this->assertSame(['Stables Courtyard', 'near'], array_values(array_intersect_key($this->vicinity(12100.0, 0.0), ['name' => 1, 'relation' => 1])));

        $other = $this->manager->vicinity(['worldspace_rid' => '0000003C', 'x' => 11500.0, 'y' => 0.0], self::OTHER_PLAYTHROUGH, self::NEAR, self::AROUND, false);
        $this->assertSame(['Whiterun', 'near'], [$other['name'], $other['relation']]);
        $this->assertSame('Whiterun', $this->manager->vicinity(['worldspace_rid' => '0000003C', 'x' => 11500.0, 'y' => 0.0], null, self::NEAR, self::AROUND, false)['name']);
    }

    /**
     * The pure rules: far from everything a location without a hold gives nothing, and no locations give nothing.
     */
    public function testNeverGuessesAPlace(): void
    {
        $lonely = [['location_id' => 5, 'kind' => 'game', 'name' => 'Lost Shack', 'radius' => null, 'map_x' => 0.0, 'map_y' => 0.0, 'hold' => null]];

        $this->assertNull(VicinityFinder::find($lonely, 50000.0, 0.0, self::NEAR, self::AROUND, false));
        $this->assertSame('around', VicinityFinder::find($lonely, 5000.0, 0.0, self::NEAR, self::AROUND, false)['relation']);
        $this->assertNull(VicinityFinder::find([], 0.0, 0.0, self::NEAR, self::AROUND, false));
        // A game location has no radius, so nobody is ever "at" it by distance.
        $this->assertNull(VicinityFinder::placeAt($lonely, 0.0, 0.0));
    }

    /**
     * The player's position in a location observation must name a worldspace and hold finite coordinates.
     */
    public function testChecksThePositionOfAnObservation(): void
    {
        $canonical = LocationObservation::canonical(['name' => 'Tundra', 'position' => ['worldspace_rid' => '3c', 'x' => 10, 'y' => -2.5]], 'location');
        $this->assertSame(['worldspace_rid' => '0000003C', 'x' => 10.0, 'y' => -2.5, 'z' => 0.0], $canonical['position']);
        $this->assertArrayNotHasKey('position', LocationObservation::canonical(['name' => 'Tundra'], 'location'));

        foreach ([null, 'here', ['x' => 1.0, 'y' => 2.0], ['worldspace_rid' => '0000003C', 'x' => '1', 'y' => 2.0], ['worldspace_rid' => '0000003C', 'x' => 1.0, 'y' => INF],
            ['worldspace_rid' => '0000003C', 'x' => 1.0, 'y' => 2.0, 'z' => 'up']] as $position) {
            try {
                LocationObservation::canonical(['position' => $position], 'location');
                $this->fail('The position ' . json_encode($position, JSON_PARTIAL_OUTPUT_ON_ERROR) . ' should be refused.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('location.position', $exception->getMessage());
            }
        }
    }

    /**
     * Applies a place request for the test playthrough at a Tamriel position, unless the changes say otherwise.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed>|null $worldspace
     * @return array{status: int, body: array<string, mixed>}
     */
    private function apply(array $fields, float $x, float $y, ?array $worldspace = null): array
    {
        return $this->manager->applyPlace(LocationPlaceInput::fromArray($this->request($fields, $x, $y, $worldspace)), $this->now);
    }

    /**
     * Builds a place request as the game sends it.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed>|null $worldspace
     * @return array<string, mixed>
     */
    private function request(array $fields, float $x, float $y, ?array $worldspace = null): array
    {
        return $fields + [
            'type' => 'locations.place',
            'playthrough_id' => self::PLAYTHROUGH,
            'position' => ['x' => $x, 'y' => $y, 'z' => 0.0, 'worldspace' => $worldspace ?? self::TAMRIEL],
        ];
    }

    /**
     * Asks where a position is, for the test playthrough and with the default radii.
     *
     * @return array<string, mixed>|null
     */
    private function vicinity(float $x, float $y, bool $inGameLocation = false, string $worldspaceRid = '0000003C'): ?array
    {
        return $this->manager->vicinity(['worldspace_rid' => $worldspaceRid, 'x' => $x, 'y' => $y], self::PLAYTHROUGH, self::NEAR, self::AROUND, $inGameLocation);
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
     * Builds an outdoor map marker as the DLL sends it.
     *
     * @param array<string, mixed> $worldspace
     * @return array<string, mixed>
     */
    private function mapMarker(string $rid, float $x, float $y, array $worldspace): array
    {
        return ['type' => 'map_marker', 'rid' => $rid, 'interior' => false, 'worldspace' => $worldspace, 'position' => [$x, $y, 0.0], 'disabled' => false];
    }
}
