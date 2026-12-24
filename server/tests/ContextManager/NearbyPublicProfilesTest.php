<?php

/**
 * Checks which present actors a player's direct line binds for their authored public texts.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Managers\ContextManager\NearbyPublicProfiles;
use PHPUnit\Framework\TestCase;

final class NearbyPublicProfilesTest extends TestCase
{
    /**
     * Returns a native direct player line to the NPC 0001A2B3 with the given present actors.
     *
     * @param list<mixed> $present
     * @return array<string, mixed>
     */
    private function line(array $present): array
    {
        return [
            'type' => 'dialogue.request',
            'playthrough_id' => '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77',
            'session_id' => 'session-1',
            'chain_id' => 'chain-1',
            'gamets' => 100,
            'gametm' => 200,
            'dialogue' => ['speaker_rid' => '00000014', 'input_mode' => 'standard', 'text' => 'Hello.'],
            'routing' => ['listener_rid' => '0001A2B3', 'target_mode' => 'direct'],
            'actors' => ['present' => $present],
        ];
    }

    /**
     * Only exact canonical placed actors listed once keep their row, in order, with their displayed names.
     */
    public function testBindsOnlyExactUniquePlacedActorsInOrder(): void
    {
        $binding = NearbyPublicProfiles::binding($this->line([
            ['rid' => '0001A2B3', 'name' => 'Listener'],
            ['rid' => '00000014', 'name' => 'Player'],
            ['rid' => '0002C3D4', 'name' => 'Nenya'],
            ['rid' => '00033333', 'name' => 'Twin'],
            ['rid' => '00033333', 'name' => 'Twin'],
            ['rid' => 'FF000ABC', 'name' => 'Summoned'],
            ['rid' => '0x0004E5F6', 'name' => 'Prefixed'],
            ['rid' => '0005a1b2', 'name' => 'Lower case'],
            ['rid' => '00066666', 'name' => ' '],
            ['rid' => '00077777', 'name' => 'Nenya'],
            'not an actor',
        ]));

        self::assertSame([['0002C3D4', 'Nenya'], ['00077777', 'Nenya']], $binding['actors']);
        self::assertSame('0001A2B3', $binding['owner_rid']);
    }

    /**
     * A line that is not the player's ordinary direct line, or lists nobody to describe, binds nothing.
     */
    public function testOtherTurnsBindNothing(): void
    {
        $present = [['rid' => '0002C3D4', 'name' => 'Nenya']];
        $line = $this->line($present);
        self::assertNotNull(NearbyPublicProfiles::binding($line));
        self::assertNull(NearbyPublicProfiles::binding(['type' => 'dialogue.rechat'] + $line));
        self::assertNull(NearbyPublicProfiles::binding(array_replace_recursive($line, ['routing' => ['target_mode' => 'group']])));
        self::assertNull(NearbyPublicProfiles::binding(array_replace_recursive($line, ['dialogue' => ['input_mode' => 'book_summary']])));
        self::assertNull(NearbyPublicProfiles::binding(array_replace_recursive($line, ['dialogue' => ['speaker_rid' => '0002C3D4']])));
        self::assertNull(NearbyPublicProfiles::binding($this->line([])));
        self::assertNull(NearbyPublicProfiles::binding($this->line([['rid' => 'FF000ABC', 'name' => 'Summoned']])));
    }

    /**
     * A renamed actor changes the binding, so a filter that renames or moves a row drops every text.
     */
    public function testRenamedActorChangesTheBinding(): void
    {
        $line = $this->line([['rid' => '0002C3D4', 'name' => 'Nenya']]);
        $renamed = $this->line([['rid' => '0002C3D4', 'name' => 'Not Nenya']]);
        self::assertNotSame(NearbyPublicProfiles::binding($line), NearbyPublicProfiles::binding($renamed));
    }

    /**
     * Only the first 16 rows are read, and at most 8 actors are bound.
     */
    public function testScanAndActorCaps(): void
    {
        $present = [];
        for ($i = 1; $i <= 20; $i++) {
            $present[] = ['rid' => sprintf('%08X', 0x100000 + $i), 'name' => "Actor {$i}"];
        }
        self::assertCount(8, NearbyPublicProfiles::binding($this->line($present))['actors']);

        $late = array_fill(0, 16, 'not an actor');
        $late[] = ['rid' => '0002C3D4', 'name' => 'Nenya'];
        self::assertNull(NearbyPublicProfiles::binding($this->line($late)));
    }
}
