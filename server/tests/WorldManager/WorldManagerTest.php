<?php

/**
 * Tests that WorldManager turns gamets into a Skyrim date and time, reports the crosshair target
 * and copies hold, interior and weather from an observation.
 */
declare(strict_types=1);

namespace Chim\Tests\WorldManager;

use Chim\Managers\WorldManager\WorldManager;
use PHPUnit\Framework\TestCase;

final class WorldManagerTest extends TestCase
{
    /**
     * Day 0 is the 17th of Last Seed, 4E 201; the fraction of the day is the time.
     */
    public function testDescribesGameDateAndTime(): void
    {
        $world = (new WorldManager())->describe(5000000, 'Whiterun', null);

        $this->assertSame('17th of Last Seed, 4E 201', $world['date']);
        $this->assertSame('12:00 PM', $world['time']);
        $this->assertSame('midday', $world['period']);
        $this->assertSame('Whiterun', $world['location']);
        $this->assertNull($world['hold']);
        $this->assertSame([], $world['items']);
    }

    /**
     * Months and years roll over: 137 days after the start is the 1st of Morning Star, 4E 202.
     */
    public function testRollsOverMonthsAndYears(): void
    {
        $world = (new WorldManager())->describe(137 * 10000000 + 9300000, null, null);

        $this->assertSame('1st of Morning Star, 4E 202', $world['date']);
        $this->assertSame('10:19 PM', $world['time']);
        $this->assertSame('night', $world['period']);
    }

    /**
     * The crosshair target is the only nearby item the game sends.
     */
    public function testReportsCrosshairTargetAsItem(): void
    {
        $world = (new WorldManager())->describe(0, null, ['name' => 'Iron Sword', 'form_type' => 'WEAP', 'distance' => 65.4]);

        $this->assertSame([['name' => 'Iron Sword', 'type' => 'WEAP', 'distance' => 65.4, 'looking_at' => true]], $world['items']);
    }

    /**
     * Callers that pass no observation get null hold, interior and weather and the same other values as before.
     */
    public function testWithoutObservationHoldInteriorAndWeatherAreNull(): void
    {
        $manager = new WorldManager();
        $world = $manager->describe(5000000, 'Whiterun', null);

        $this->assertNull($world['hold']);
        $this->assertNull($world['interior']);
        $this->assertNull($world['weather']);
        $this->assertSame($world, $manager->describe(5000000, 'Whiterun', null, null));
        $this->assertSame(['location', 'hold', 'interior', 'weather', 'date', 'time', 'period', 'items'], array_keys($world));
    }

    /**
     * Outdoors, a known hold and weather are reported as sent.
     */
    public function testReportsHoldAndWeatherOutdoors(): void
    {
        $world = (new WorldManager())->describe(0, 'Whiterun', null, ['hold' => 'Whiterun Hold', 'interior' => false, 'weather' => 'rain']);

        $this->assertSame('Whiterun Hold', $world['hold']);
        $this->assertFalse($world['interior']);
        $this->assertSame('rain', $world['weather']);
    }

    /**
     * Indoors the weather is not described, even when the game sends it.
     */
    public function testIndoorsHidesWeather(): void
    {
        $world = (new WorldManager())->describe(0, 'Dragonsreach', null, ['hold' => 'Whiterun Hold', 'interior' => true, 'weather' => 'snow']);

        $this->assertSame('Whiterun Hold', $world['hold']);
        $this->assertTrue($world['interior']);
        $this->assertNull($world['weather']);
    }

    /**
     * Missing, empty or unexpected values stay unknown instead of being guessed.
     */
    public function testUnknownObservationValuesStayNull(): void
    {
        $manager = new WorldManager();

        $this->assertSame([null, null, null], self::observed($manager->describe(0, null, null, [])));
        $this->assertSame([null, null, null], self::observed($manager->describe(0, null, null, ['hold' => null, 'interior' => null, 'weather' => null])));
        $this->assertSame([null, null, null], self::observed($manager->describe(0, null, null, ['hold' => '', 'interior' => 'yes', 'weather' => 'ashstorm'])));
        // Unknown indoors-ness does not hide a known weather.
        $this->assertSame([null, null, 'cloudy'], self::observed($manager->describe(0, null, null, ['weather' => 'cloudy'])));
    }

    /**
     * A vicinity worked out by the caller is copied into the world; a malformed one is left out.
     */
    public function testCopiesAWellFormedVicinity(): void
    {
        $manager = new WorldManager();
        $vicinity = ['location_id' => 7, 'name' => "Hunter's Camp", 'kind' => 'player', 'relation' => 'at', 'distance' => 12.5, 'hold' => null];

        $world = $manager->describe(0, 'Whiterun', null, ['vicinity' => $vicinity]);
        $this->assertSame($vicinity, $world['vicinity']);
        $this->assertSame(['location', 'vicinity', 'hold', 'interior', 'weather', 'date', 'time', 'period', 'items'], array_keys($world));

        foreach ([null, 'Whiterun', ['name' => '', 'relation' => 'at'], ['name' => 'Camp', 'relation' => 'inside'], ['relation' => 'near']] as $malformed) {
            $this->assertArrayNotHasKey('vicinity', $manager->describe(0, 'Whiterun', null, ['vicinity' => $malformed]));
        }
    }

    /**
     * Picks hold, interior and weather from a description so tests can compare them together.
     *
     * @param array<string, mixed> $world
     * @return array{0: mixed, 1: mixed, 2: mixed}
     */
    private static function observed(array $world): array
    {
        return [$world['hold'], $world['interior'], $world['weather']];
    }
}
