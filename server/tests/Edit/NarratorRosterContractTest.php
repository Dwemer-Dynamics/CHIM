<?php

/**
 * Locks the narration-page roster contract that does not need a database.
 *
 * A witnessed sync stores confirmedApplied() of the parent checkpoint only. The child
 * prepared in that same call is not a confirmation until a later sync names it as
 * parent. GET then reports observed once such a row is stored, and no stored row is not.
 */
declare(strict_types=1);

namespace Chim\Tests\Edit;

use Chim\Core\DbManager\Dao\NarratorAuthoredDAO;
use Chim\Managers\Narrator\NarratorAuthoring;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NarratorRosterContractTest extends TestCase
{
    private const PLAY = '11111111-1111-4111-8111-111111111111';
    private const ORDINARY = '22222222-2222-4222-8222-222222222222';
    private const OTHER = '33333333-3333-4333-8333-333333333333';
    private const ADDED_ON_CHILD = '44444444-4444-4444-8444-444444444444';
    private const DEFINITION = '55555555-5555-4555-8555-555555555555';
    private const REQUEST = '66666666-6666-4666-8666-666666666666';

    /**
     * Keeps only whole revisions of narrator ids, and only from the parent that was passed in.
     */
    public function testAppliedRevisionsComeFromTheConfirmedParent(): void
    {
        $parent = [
            'selected' => self::ORDINARY,
            'narrators' => [
                self::ORDINARY => ['definition' => self::DEFINITION, 'head' => self::REQUEST],
                self::OTHER => ['definition' => self::DEFINITION, 'head' => self::REQUEST],
            ],
            'authored_applied' => [self::ORDINARY => 4, self::OTHER => 2, 'loose' => 9, self::ADDED_ON_CHILD => '3'],
            'token' => self::REQUEST,
        ];
        $child = $parent;
        $child['authored_applied'][self::ORDINARY] = 5;

        self::assertSame([self::ORDINARY => 4, self::OTHER => 2], NarratorAuthoring::confirmedApplied($parent));
        self::assertSame([self::ORDINARY => 5, self::OTHER => 2], NarratorAuthoring::confirmedApplied($child));
        self::assertSame([], NarratorAuthoring::confirmedApplied(['selected' => null, 'narrators' => []]));
        self::assertSame([self::ORDINARY => 4], NarratorAuthoring::storedApplied([self::ORDINARY => 4, 'nope' => 1, 0 => 2]));
    }

    /**
     * The shipped narrator is one stable id and revision, with the install's own profile and voice left unset.
     */
    public function testShippedNarratorUsesTheInstallFallback(): void
    {
        $preset = NarratorAuthoring::defaultNarrator();
        $settings = $preset['settings'];
        $joined = implode("\n", [$settings['personality'], $settings['background'], $settings['style']]);

        self::assertSame(NarratorAuthoring::DEFAULT_ID, $preset['id']);
        self::assertSame(1, $preset['revision']);
        self::assertTrue($preset['built_in']);
        self::assertSame(NarratorAuthoring::DEFAULT_NAME, $settings['name']);
        self::assertSame('', $settings['voice']);
        self::assertNull($settings['profile_id']);
        self::assertFalse($settings['read_all_history']);
        self::assertSame(
            ['name', 'personality', 'background', 'style', 'voice', 'profile_id', 'read_all_history'],
            array_keys($settings)
        );
        self::assertDoesNotMatchRegularExpression('/[#*]/', $joined);
        self::assertLessThanOrEqual(4000, strlen($settings['personality']));
        self::assertLessThanOrEqual(8000, strlen($settings['background']));
        self::assertLessThanOrEqual(4000, strlen($settings['style']));
        $edit = NarratorAuthoring::command($this->body(NarratorAuthoring::DEFAULT_ID, NarratorAuthoring::VIRTUAL_REVISION, null));
        self::assertSame(NarratorAuthoring::DEFAULT_ID, $edit['narrator_id']);
        self::assertSame(NarratorAuthoring::VIRTUAL_REVISION, $edit['expected_revision']);
    }

    /**
     * A playthrough list offers the shipped narrator until a stored row or another known name already owns it.
     */
    public function testShippedNarratorJoinsTheListWithoutDuplicatingAKnownName(): void
    {
        $ada = $this->item(self::ORDINARY, 'Ada');
        $listed = NarratorAuthoring::withShippedDefault([$ada]);
        $full = [];
        for ($i = 0; $i < NarratorAuthoring::MAX_NARRATORS; $i++) {
            $full[] = $this->item(sprintf('10000000-0000-4000-8000-%012x', $i), 'Narrator ' . $i);
        }

        self::assertSame([self::ORDINARY, NarratorAuthoring::DEFAULT_ID], array_column($listed, 'id'));
        self::assertFalse($listed[0]['built_in']);
        self::assertTrue($listed[1]['built_in']);
        self::assertSame(1, $listed[1]['revision']);
        self::assertNull($listed[1]['observed_revision']);
        self::assertSame('created', $listed[1]['origin']);
        self::assertCount(NarratorAuthoring::MAX_NARRATORS, NarratorAuthoring::withShippedDefault($full));
        self::assertFalse(NarratorAuthoring::withShippedDefault($full)[0]['built_in']);
        self::assertSame(
            [self::ORDINARY],
            array_column(NarratorAuthoring::withShippedDefault([$this->item(self::ORDINARY, ' the narrator ')]), 'id')
        );
        self::assertSame(
            [self::ORDINARY],
            array_column(NarratorAuthoring::withShippedDefault([$ada], ['The Narrator']), 'id')
        );
        $renamed = $this->item(NarratorAuthoring::DEFAULT_ID, 'Ada');
        $kept = NarratorAuthoring::withShippedDefault([$renamed, $ada]);
        self::assertSame([NarratorAuthoring::DEFAULT_ID, self::ORDINARY], array_column($kept, 'id'));
        self::assertTrue($kept[0]['built_in']);
        self::assertFalse($kept[1]['built_in']);
    }

    /**
     * Only an empty parent selects the shipped narrator, and only while nothing is already selected.
     */
    public function testShippedNarratorIsSelectedOnlyOnAnEmptyParent(): void
    {
        $empty = ['selected' => null, 'narrators' => [NarratorAuthoring::DEFAULT_ID => ['definition' => self::DEFINITION, 'head' => null]]];
        $kept = $empty;
        self::assertTrue(NarratorAuthoring::selectShippedDefault(null, $empty));
        self::assertSame(NarratorAuthoring::DEFAULT_ID, $empty['selected']);
        self::assertFalse(NarratorAuthoring::selectShippedDefault(null, $empty));

        $parent = $kept;
        self::assertFalse(NarratorAuthoring::selectShippedDefault(self::REQUEST, $parent));
        self::assertNull($parent['selected']);

        $chosen = ['selected' => self::ORDINARY, 'narrators' => $kept['narrators']];
        self::assertFalse(NarratorAuthoring::selectShippedDefault(null, $chosen));
        self::assertSame(self::ORDINARY, $chosen['selected']);

        $missing = ['selected' => null, 'narrators' => []];
        self::assertFalse(NarratorAuthoring::selectShippedDefault(null, $missing));
        self::assertNull($missing['selected']);
    }

    /**
     * A create may carry a request id. An edit may not, and a missing id stays a legacy create.
     */
    public function testCreateRequestIdIsOptionalAndExact(): void
    {
        $created = NarratorAuthoring::command($this->body(null, null, self::REQUEST));
        $legacy = NarratorAuthoring::command($this->body(null, null, null));
        $omitted = json_decode($this->body(null, null, null), true, 8, JSON_THROW_ON_ERROR);
        unset($omitted['request_id']);

        self::assertSame(self::REQUEST, $created['request_id']);
        self::assertNull($legacy['request_id']);
        self::assertNull(NarratorAuthoring::command((string) json_encode($omitted))['request_id']);
        self::assertSame(
            NarratorAuthoredDAO::payloadDigest($created['settings']),
            NarratorAuthoredDAO::payloadDigest($legacy['settings'])
        );
        self::assertNotSame(
            NarratorAuthoredDAO::payloadDigest($created['settings']),
            NarratorAuthoredDAO::payloadDigest(NarratorAuthoring::command($this->body(null, null, self::REQUEST, 'changed'))['settings'])
        );
        $this->expectException(InvalidArgumentException::class);
        NarratorAuthoring::command($this->body(self::ORDINARY, 1, self::REQUEST));
    }

    /**
     * The per-narrator narrator actions switch is an optional boolean like the other switches.
     */
    public function testNarratorActionsSwitchIsABoolean(): void
    {
        self::assertSame(['narrator_actions_enabled' => false], NarratorAuthoring::extraSettings(['narrator_actions_enabled' => false]));
        $this->expectException(InvalidArgumentException::class);
        NarratorAuthoring::extraSettings(['narrator_actions_enabled' => 'off']);
    }

    /**
     * @return array{id: string, revision: int, origin: string, observed_revision: null, settings: array<string, mixed>}
     */
    private function item(string $id, string $name): array
    {
        return [
            'id' => $id,
            'revision' => 1,
            'origin' => 'created',
            'observed_revision' => null,
            'settings' => [
                'name' => $name,
                'personality' => '',
                'background' => '',
                'style' => '',
                'voice' => '',
                'profile_id' => null,
                'read_all_history' => false,
            ],
        ];
    }

    /**
     * @return non-empty-string
     */
    private function body(?string $narrator, ?int $revision, ?string $request, string $name = 'Ada'): string
    {
        $encoded = json_encode([
            'playthrough_id' => self::PLAY,
            'narrator_id' => $narrator,
            'expected_revision' => $revision,
            'request_id' => $request,
            'settings' => [
                'name' => $name,
                'personality' => '',
                'background' => '',
                'style' => '',
                'voice' => 'ada',
                'profile_id' => null,
                'read_all_history' => false,
            ],
        ], JSON_THROW_ON_ERROR);

        return $encoded;
    }
}
