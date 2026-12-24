<?php

/**
 * Tests how an NPC's player aliases are read from profile and NPC metadata.
 */
declare(strict_types=1);

namespace Chim\Tests\ListenerManager;

use Chim\Managers\ListenerManager\ListenerAliases;
use PHPUnit\Framework\TestCase;

final class ListenerAliasesTest extends TestCase
{
    /**
     * Only text entries of the "player_aliases" list are kept, trimmed and once each.
     */
    public function testFromMetadataKeepsValidAliases(): void
    {
        $metadata = ['active' => true, 'player_aliases' => [' my love ', 3, '', 'My Love', 'mi amor']];

        $this->assertSame(['my love', 'mi amor'], ListenerAliases::fromMetadata($metadata));
        $this->assertSame([], ListenerAliases::fromMetadata(null));
        $this->assertSame([], ListenerAliases::fromMetadata(['player_aliases' => 'my love']));
    }

    /**
     * The NPC's aliases are added to the profile's.
     */
    public function testProfileAndNpcAliasesAreJoined(): void
    {
        $this->assertSame(['my love', 'mi amor'], ListenerAliases::merge(['my love'], ['MY LOVE', 'mi amor']));
    }

    /**
     * Every alias stands for the player; without a player name there are none.
     */
    public function testAliasesPointAtThePlayer(): void
    {
        $this->assertSame(['my love' => 'Varek', 'mi amor' => 'Varek'], ListenerAliases::forPlayer(['my love', 'mi amor'], 'Varek'));
        $this->assertSame([], ListenerAliases::forPlayer(['my love'], ' '));
    }
}
