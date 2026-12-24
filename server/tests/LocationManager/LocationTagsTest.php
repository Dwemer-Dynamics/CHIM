<?php

/**
 * Tests deriving readable tags from location keyword editor IDs.
 */
declare(strict_types=1);

namespace Chim\Tests\LocationManager;

use Chim\Managers\LocationManager\LocationTags;
use PHPUnit\Framework\TestCase;

final class LocationTagsTest extends TestCase
{
    /**
     * LocType keywords become words; overrides win; other keywords and duplicates are dropped.
     */
    public function testDerivesTagsFromLocationTypeKeywords(): void
    {
        $this->assertSame(
            ['Bandit Camp', 'Dwelling', 'Major Hold', 'DLC2 Temple'],
            LocationTags::fromKeywords(['LocTypeBanditCamp', 'LocTypeDwelling', 'LocTypeClearable', 'LocTypeHoldMajor', 'LocSetCave', 'LocTypeDwelling', 'LocTypeDLC2Temple'])
        );
    }
}
