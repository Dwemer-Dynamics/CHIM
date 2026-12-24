<?php

/**
 * Tests the NPC schedule editor's checks before any database work: local and same-origin access, the exact
 * playthrough and character in the path, the methods each path takes and the strict write bodies.
 */
declare(strict_types=1);

namespace Chim\Tests\ScheduleManager;

use Chim\Managers\ScheduleManager\ScheduleEditor;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ScheduleEditorTest extends TestCase
{
    private const PLAYTHROUGH = '0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b';

    /**
     * Reads are local only; a change must also come from a page of this server with the editor's marker.
     */
    public function testWritesNeedALocalSameOriginPage(): void
    {
        $local = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8081'];
        $page = $local + [
            'HTTP_X_CHIM_REQUEST' => ScheduleEditor::MARKER,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost:8081',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];

        $this->assertNull(ScheduleEditor::refusal($local, 'GET'));
        $this->assertNotSame('forbidden', ScheduleEditor::refusal(['REMOTE_ADDR' => '192.168.1.20', 'HTTP_HOST' => 'localhost'], 'GET'));
        $this->assertSame('invalid_origin', ScheduleEditor::refusal($local, 'POST'));
        $this->assertNull(ScheduleEditor::refusal($page, 'PUT'));
        $this->assertSame('invalid_origin', ScheduleEditor::refusal(['HTTP_ORIGIN' => 'http://evil.example'] + $page, 'PUT'));
        $this->assertSame('invalid_origin', ScheduleEditor::refusal(['HTTP_X_CHIM_REQUEST' => 'locations-edit'] + $page, 'POST'));
    }

    /**
     * The path names the exact owner; no other spelling of the UUID or the IDs is taken, and nothing falls back to the active playthrough.
     */
    public function testPathNamesTheExactOwner(): void
    {
        $this->assertSame(
            ['playthrough_id' => self::PLAYTHROUGH, 'character_id' => 12, 'schedule_id' => null, 'occurrences' => false],
            ScheduleEditor::readPath([self::PLAYTHROUGH, '12'])
        );
        $this->assertSame(7, ScheduleEditor::readPath([self::PLAYTHROUGH, '12', '7'])['schedule_id']);
        $this->assertTrue(ScheduleEditor::readPath([self::PLAYTHROUGH, '12', 'occurrences'])['occurrences']);
        $this->assertSame(2147483647, ScheduleEditor::readPath([self::PLAYTHROUGH, '2147483647'])['character_id']);

        foreach ([
            [],
            [self::PLAYTHROUGH],
            ['active', '12'],
            [strtoupper(self::PLAYTHROUGH), '12'],
            [self::PLAYTHROUGH, '012'],
            [self::PLAYTHROUGH, '0'],
            [self::PLAYTHROUGH, '-1'],
            [self::PLAYTHROUGH, '2147483648'],
            [self::PLAYTHROUGH, 'Lydia'],
            [self::PLAYTHROUGH, '12', '9223372036854775808'],
            [self::PLAYTHROUGH, '12', '7', 'occurrences'],
            [self::PLAYTHROUGH, '12', ''],
        ] as $segments) {
            $this->assertNull(ScheduleEditor::readPath($segments), implode('/', $segments));
        }
    }

    /**
     * A list creates, a schedule is replaced, and occurrences are read only: no route claims, defers or marks an arrival.
     */
    public function testMethodsPerPath(): void
    {
        $this->assertSame(['GET', 'POST'], ScheduleEditor::methods(ScheduleEditor::readPath([self::PLAYTHROUGH, '12'])));
        $this->assertSame(['GET', 'PUT'], ScheduleEditor::methods(ScheduleEditor::readPath([self::PLAYTHROUGH, '12', '7'])));
        $this->assertSame(['GET'], ScheduleEditor::methods(ScheduleEditor::readPath([self::PLAYTHROUGH, '12', 'occurrences'])));
    }

    /**
     * An occurrence is listed without its token, which only commands to the game and reports back may carry.
     */
    public function testOccurrencesLeaveOutTheToken(): void
    {
        $out = ScheduleEditor::occurrenceOut([
            'occurrence_id' => 5,
            'token' => '3b2f6c1e-8a4d-4f0b-9c7e-1d2a3b4c5d6e',
            'schedule_id' => 7,
            'revision' => 3,
            'destination_location_id' => 31,
            'state' => 'reserved',
        ]);

        $this->assertArrayNotHasKey('token', $out);
        $this->assertSame(['occurrence_id' => '5', 'schedule_id' => '7', 'revision' => '3', 'destination_location_id' => '31', 'state' => 'reserved'], $out);
    }

    /**
     * A create carries exactly the seven fields, a change also its revision text and rebind key; IDs are decimal text.
     */
    public function testBodiesAreStrict(): void
    {
        $fields = $this->fields();

        $create = ScheduleEditor::readBody(json_encode($fields), false);
        $this->assertSame(31, $create['fields']['destination_location_id']);
        $this->assertNull($create['expected_revision']);

        $change = ScheduleEditor::readBody(json_encode($fields + ['expected_revision' => '3', 'rebind_key' => null]), true);
        $this->assertSame(3, $change['expected_revision']);
        $this->assertNull($change['rebind_key']);
        $rebind = ScheduleEditor::readBody(json_encode($fields + ['expected_revision' => '3', 'rebind_key' => 'curated:31']), true);
        $this->assertSame('curated:31', $rebind['rebind_key']);
        // meeting is optional like recurrence; NpcScheduleDAO checks its value.
        $meeting = ScheduleEditor::readBody(json_encode($fields + ['meeting' => 'player']), false);
        $this->assertSame('player', $meeting['fields']['meeting']);

        foreach ([
            'extra key' => [$fields + ['playthrough_id' => self::PLAYTHROUGH], false],
            'missing field' => [array_diff_key($fields, ['enabled' => true]), false],
            'revision on create' => [$fields + ['expected_revision' => '3'], false],
            'no rebind key' => [$fields + ['expected_revision' => '3'], true],
            'numeric revision' => [$fields + ['expected_revision' => 3, 'rebind_key' => null], true],
            'zero revision' => [$fields + ['expected_revision' => '0', 'rebind_key' => null], true],
            'numeric location' => [['destination_location_id' => 31] + $fields, false],
            'empty rebind key' => [$fields + ['expected_revision' => '3', 'rebind_key' => ''], true],
            'nested' => [['name' => ['Market']] + $fields, false],
        ] as $label => [$body, $isChange]) {
            try {
                ScheduleEditor::readBody(json_encode($body), $isChange);
                $this->fail("Accepted a body with {$label}.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        ScheduleEditor::readBody('[]', false);
    }

    /**
     * A body over the limit is refused before it is parsed.
     */
    public function testRefusesALargeBody(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ScheduleEditor::readBody('{"name": "' . str_repeat('a', ScheduleEditor::MAX_BODY_BYTES) . '"}', false);
    }

    /**
     * Returns the seven fields of a valid schedule, as a page sends them.
     *
     * @return array<string, mixed>
     */
    private function fields(): array
    {
        return [
            'name' => 'Market',
            'kind' => 'visit',
            'destination_location_id' => '31',
            'arrive_minute' => 600,
            'travel_minutes' => 60,
            'duration_minutes' => 120,
            'enabled' => true,
        ];
    }
}
