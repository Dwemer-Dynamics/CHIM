<?php

/**
 * Tests how a raw Background Life position sample becomes a place, a map position and a confidence.
 */
declare(strict_types=1);

namespace Chim\Tests\BglManager;

use Chim\Managers\BglManager\BglPositionResolver;
use PHPUnit\Framework\TestCase;

final class BglPositionResolverTest extends TestCase
{
    private const HOUR = BglPositionResolver::GAMETS_PER_HOUR;

    private BglPositionResolver $resolver;

    /**
     * Builds a catalog with Tamriel, Whiterun's walled-city worldspace, an interior-only location and two mapped places.
     */
    protected function setUp(): void
    {
        $this->resolver = new BglPositionResolver(
            [
                ['worldspace_id' => 1, 'plugin' => 'skyrim.esm', 'baseid' => '0000003C', 'map_worldspace_id' => 1],
                ['worldspace_id' => 2, 'plugin' => 'skyrim.esm', 'baseid' => '0001A26F', 'map_worldspace_id' => 1],
                ['worldspace_id' => 3, 'plugin' => 'skyrim.esm', 'baseid' => '0002EE41', 'map_worldspace_id' => null],
            ],
            [
                $this->location(10, '00018A56', 1, 20000.0, -10000.0),
                $this->location(11, '00013163', 1, 100000.0, 100000.0),
                $this->location(12, '00016BD0', null, null, null),
            ]
        );
    }

    /**
     * Outdoors with a known reported location: that location, the sample's own map position, confidence reported.
     */
    public function testReportedLocationOutdoorsKeepsTheSamplePosition(): void
    {
        $result = $this->resolver->resolve($this->sample(['x' => 21000.0, 'y' => -9000.0, 'location' => ['Skyrim.esm', '00018a56']]), null);

        self::assertSame(10, $result['location_id']);
        self::assertSame('reported', $result['confidence']);
        self::assertSame([1, 21000.0, -9000.0], [$result['map_worldspace_id'], $result['map_x'], $result['map_y']]);
        self::assertNull($result['flag']);
    }

    /**
     * A walled city shares Tamriel's map, so its outdoor coordinates are map positions on Tamriel.
     */
    public function testWalledCityUsesTamrielMap(): void
    {
        $result = $this->resolver->resolve($this->sample(['worldspace' => '0001A26F', 'x' => 20500.0, 'y' => -10200.0]), null);

        self::assertSame(1, $result['map_worldspace_id']);
        self::assertSame(10, $result['location_id']);
        self::assertSame('near', $result['confidence']);
    }

    /**
     * A place a player named is never an NPC's location, however close it is: only game locations are matched.
     */
    public function testNamedPlacesAreNotMatched(): void
    {
        $resolver = new BglPositionResolver(
            [['worldspace_id' => 1, 'plugin' => 'skyrim.esm', 'baseid' => '0000003C', 'map_worldspace_id' => 1]],
            [
                $this->location(10, '00018A56', 1, 20000.0, -10000.0),
                ['kind' => 'player', 'plugin' => null, 'baseid' => null] + $this->location(20, '00000000', 1, 20900.0, -10000.0),
                ['kind' => 'curated', 'plugin' => null, 'baseid' => null] + $this->location(21, '00000000', 1, 61000.0, 60000.0),
            ]
        );

        self::assertSame(10, $resolver->resolve($this->sample(['x' => 21000.0, 'y' => -10000.0]), null)['location_id']);
        self::assertNull($resolver->resolve($this->sample(['x' => 60000.0, 'y' => 60000.0]), null)['location_id']);
    }

    /**
     * Unmarked wilderness far from every place: no location, but the map position is kept.
     */
    public function testWildernessHasNoLocationButKeepsMapPosition(): void
    {
        $result = $this->resolver->resolve($this->sample(['x' => 60000.0, 'y' => 60000.0]), null);

        self::assertNull($result['location_id']);
        self::assertSame('none', $result['confidence']);
        self::assertSame(60000.0, $result['map_x']);
    }

    /**
     * Indoors the place is the reported location, with that location's map position.
     */
    public function testInteriorUsesTheLocationPosition(): void
    {
        $result = $this->resolver->resolve($this->sample(['interior' => true, 'worldspace' => null, 'x' => 5.0, 'y' => 5.0, 'location' => ['skyrim.esm', '00013163']]), null);

        self::assertSame(11, $result['location_id']);
        self::assertSame([1, 100000.0, 100000.0], [$result['map_worldspace_id'], $result['map_x'], $result['map_y']]);
    }

    /**
     * Indoors without a known location nothing is guessed: never (0, 0), never the interior's own coordinates.
     */
    public function testUnknownInteriorIsNotGuessed(): void
    {
        $result = $this->resolver->resolve($this->sample(['interior' => true, 'worldspace' => null, 'x' => 0.0, 'y' => 0.0, 'location' => ['skyrim.esm', 'FFFFFFFF']]), null);

        self::assertSame(['location_id' => null, 'confidence' => 'none', 'map_worldspace_id' => null, 'map_x' => null, 'map_y' => null, 'flag' => null], $result);
    }

    /**
     * A known location without a map position, indoors, is still named but has no map position.
     */
    public function testLocationWithoutMapPosition(): void
    {
        $result = $this->resolver->resolve($this->sample(['interior' => true, 'worldspace' => null, 'location' => ['skyrim.esm', '00016BD0']]), null);

        self::assertSame(12, $result['location_id']);
        self::assertNull($result['map_x']);
    }

    /**
     * A worldspace without a map (such as a separate realm) gives no map position outdoors.
     */
    public function testWorldspaceWithoutMap(): void
    {
        $result = $this->resolver->resolve($this->sample(['worldspace' => '0002EE41']), null);

        self::assertNull($result['map_worldspace_id']);
        self::assertSame('none', $result['confidence']);
    }

    /**
     * Crossing the map in one game hour is flagged as a jump; the same trip over a game day is not.
     */
    public function testImpossibleMoveIsFlagged(): void
    {
        $previous = ['gamets' => 10 * self::HOUR, 'map_worldspace_id' => 1, 'map_x' => -200000.0, 'map_y' => 0.0];

        $quick = $this->resolver->resolve($this->sample(['x' => 100000.0, 'y' => 0.0, 'gamets' => 11 * self::HOUR]), $previous);
        $slow = $this->resolver->resolve($this->sample(['x' => 100000.0, 'y' => 0.0, 'gamets' => 34 * self::HOUR]), $previous);
        $short = $this->resolver->resolve($this->sample(['x' => -190000.0, 'y' => 0.0, 'gamets' => 10 * self::HOUR]), $previous);

        self::assertSame('jump', $quick['flag']);
        self::assertNull($slow['flag']);
        self::assertNull($short['flag']);
    }

    /**
     * Returns a catalog location row.
     *
     * @return array<string, mixed>
     */
    private function location(int $id, string $baseid, ?int $map, ?float $x, ?float $y): array
    {
        return ['location_id' => $id, 'kind' => 'game', 'plugin' => 'skyrim.esm', 'baseid' => $baseid,
            'map_worldspace_id' => $map, 'map_x' => $x, 'map_y' => $y];
    }

    /**
     * Returns a decoded sample in Tamriel at the origin, with the given changes.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function sample(array $changes): array
    {
        $worldspace = array_key_exists('worldspace', $changes) ? $changes['worldspace'] : '0000003C';
        $location = $changes['location'] ?? null;

        return [
            'interior' => $changes['interior'] ?? false,
            'worldspace_plugin' => $worldspace === null ? null : 'skyrim.esm',
            'worldspace_baseid' => $worldspace,
            'x' => $changes['x'] ?? 0.0,
            'y' => $changes['y'] ?? 0.0,
            'reported_location_plugin' => $location[0] ?? null,
            'reported_location_baseid' => $location[1] ?? null,
            'gamets' => $changes['gamets'] ?? 0,
        ];
    }
}
