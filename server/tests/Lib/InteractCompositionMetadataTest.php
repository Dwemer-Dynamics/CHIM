<?php

/**
 * Locks the chim recipe projection: stock defaults, published revisions, and fail-closed rows.
 */
declare(strict_types=1);

namespace Chim\Tests\Lib;

use Chim\Core\DbManager\Dao\InteractCompositionDAO;
use Chim\Managers\InteractManager\InteractCompositions;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class InteractCompositionMetadataTest extends TestCase
{
    /**
     * No stored row publishes the shipped recipes at their code revisions.
     */
    public function testNoStoredRowKeepsTheShippedRecipes(): void
    {
        $revisions = InteractCompositions::codeRevisions();
        $this->assertSame(['chim:mend' => 1, 'chim:revive_focus' => 1], $revisions);
        $this->assertGreaterThanOrEqual(1, $revisions['chim:mend']);
        $this->assertGreaterThanOrEqual(1, $revisions['chim:revive_focus']);

        $catalog = InteractCompositions::projectRows([])['catalog'];
        $this->assertSame('interact.compositions', $catalog['type']);
        $this->assertSame([
            [
                'id' => 'chim:mend',
                'rev' => 1,
                'label' => 'Mend',
                'target' => 'living',
                'steps' => [
                    ['effect' => 'heal', 'value' => 25],
                    ['effect' => 'restore_stamina', 'value' => 25],
                ],
            ],
            [
                'id' => 'chim:revive_focus',
                'rev' => 1,
                'label' => 'Revive focus',
                'target' => 'living',
                'steps' => [
                    ['effect' => 'restore_magicka', 'value' => 30],
                    ['effect' => 'restore_stamina', 'value' => 30],
                ],
            ],
        ], $catalog['compositions']);
        $this->assertSame($this->revSet($catalog['compositions']), $catalog['rev_set']);
    }

    /**
     * Edited revisions sit above every code revision and do not wrap the signed 32-bit range.
     */
    public function testPublishedRevisionsStayDisjointAndInsideTheNativeRange(): void
    {
        $this->assertSame(1, InteractCompositions::publishedRevision(1, null));
        $this->assertSame(65537, InteractCompositions::publishedRevision(1, 1));
        $this->assertSame(131071, InteractCompositions::publishedRevision(1, 65535));
        $this->assertSame(2147483647, InteractCompositions::publishedRevision(32767, 65535));
        $this->assertNull(InteractCompositions::publishedRevision(32768, null));
        $this->assertNull(InteractCompositions::publishedRevision(1, 0));
        $this->assertNull(InteractCompositions::publishedRevision(1, 65536));
        $this->assertLessThan(
            InteractCompositions::publishedRevision(1, 1),
            InteractCompositions::MAX_CODE_REV
        );
    }

    /**
     * One projection supplies both the list and rev_set. A disabled recipe is in neither.
     * A fractional magnitude stays a float. Id and target stay the code values.
     */
    public function testOneProjectionValidatesEditsAndDropsClosedRows(): void
    {
        $mend = InteractCompositions::definition('chim:mend');
        $this->assertIsArray($mend);
        $projected = InteractCompositions::projectRows([
            [
                'id' => 'chim:mend',
                'revision' => 4,
                'based_on_code_rev' => 1,
                'overrides' => ['label' => 'Field mend', 'steps' => [$this->heal(15.25)]],
            ],
            [
                'id' => 'chim:revive_focus',
                'revision' => 2,
                'based_on_code_rev' => 1,
                'overrides' => ['enabled' => false],
            ],
        ]);
        $catalog = $projected['catalog'];
        $this->assertSame('chim:mend', $catalog['compositions'][0]['id']);
        $this->assertSame('living', $catalog['compositions'][0]['target']);
        $this->assertSame('Field mend', $catalog['compositions'][0]['label']);
        $this->assertSame(15.25, $catalog['compositions'][0]['steps'][0]['value']);
        $this->assertIsFloat($catalog['compositions'][0]['steps'][0]['value']);
        $this->assertSame(InteractCompositions::publishedRevision(1, 4), $catalog['compositions'][0]['rev']);
        $this->assertSame(['chim:mend'], array_column($catalog['compositions'], 'id'));
        $this->assertSame($this->revSet($catalog['compositions']), $catalog['rev_set']);
        $this->assertNotSame(1, $catalog['compositions'][0]['rev']);

        $revive = $projected['projections'][1];
        $this->assertSame(['disabled'], $revive['problems']);
        $this->assertFalse($revive['included']);
        $this->assertSame('Revive focus', $revive['effective']['label']);
        $this->assertSame(['id', 'target', 'owner'], $revive['immutable']);
        $this->assertSame('chim', $revive['owner']);
    }

    /**
     * A stale base and an unknown field are left out of the list together.
     * An unregistered step removes only the recipe that stored it.
     */
    public function testStaleAndInvalidRowsAreLeftOut(): void
    {
        $projected = InteractCompositions::projectRows([
            [
                'id' => 'chim:mend',
                'revision' => 3,
                'based_on_code_rev' => 2,
                'overrides' => ['label' => 'Stale mend'],
            ],
            [
                'id' => 'chim:revive_focus',
                'revision' => 1,
                'based_on_code_rev' => 1,
                'overrides' => ['target' => 'dead'],
            ],
        ]);
        $this->assertSame([], $projected['catalog']['compositions']);
        $this->assertSame($this->revSet([]), $projected['catalog']['rev_set']);
        $this->assertContains('stale_base', $projected['projections'][0]['problems']);
        $this->assertNull($projected['projections'][0]['effective']);
        $this->assertContains('invalid_override', $projected['projections'][1]['problems']);
        $this->assertNull($projected['projections'][1]['effective']);

        $unregistered = InteractCompositions::projectRows([[
            'id' => 'chim:mend',
            'revision' => 1,
            'based_on_code_rev' => 1,
            'overrides' => ['steps' => [[
                'effect' => 'frost',
                'value' => 1,
                'requires' => [],
                'narration' => 'The air hardens.',
                'failure_narration' => 'The air stays still.',
            ]]],
        ]]);
        $this->assertSame(['chim:revive_focus'], array_column($unregistered['catalog']['compositions'], 'id'));
        $this->assertSame(1, $unregistered['catalog']['compositions'][0]['rev']);
        $this->assertContains('effect_unregistered', $unregistered['projections'][0]['problems']);
    }

    /**
     * A reset keeps a row revision, so the published revision does not fall back to the code revision.
     * The counter stops at 65535 instead of wrapping.
     */
    public function testResetAndExhaustionDoNotReuseAPublishedRevision(): void
    {
        $mend = InteractCompositions::definition('chim:mend');
        $this->assertIsArray($mend);
        $reset = InteractCompositions::projectRows([[
            'id' => 'chim:mend',
            'revision' => 2,
            'based_on_code_rev' => 1,
            'overrides' => null,
        ]]);
        $this->assertSame('Mend', $reset['catalog']['compositions'][0]['label']);
        $this->assertSame(25, $reset['catalog']['compositions'][0]['steps'][0]['value']);
        $this->assertSame(InteractCompositions::publishedRevision(1, 2), $reset['catalog']['compositions'][0]['rev']);

        $row = ['revision' => 1, 'based_on_code_rev' => 1, 'overrides' => ['enabled' => false]];
        $advance = InteractCompositions::planEdit($mend, $row, true, [], []);
        $this->assertSame('increment', $advance['kind']);
        $this->assertNull($advance['overrides']);
        $again = InteractCompositions::planEdit(
            $mend,
            ['revision' => 2, 'based_on_code_rev' => 1, 'overrides' => null],
            true,
            [],
            []
        );
        $this->assertSame('same', $again['kind']);
        $ceiling = InteractCompositions::planEdit(
            $mend,
            ['revision' => 65535, 'based_on_code_rev' => 1, 'overrides' => ['enabled' => false]],
            true,
            [],
            []
        );
        $this->assertSame('exhausted', $ceiling['kind']);
        $this->assertSame(65535, $ceiling['revision']);
    }

    /**
     * A NULL reset keeps the new stock recipe after the code revision rises.
     * Its wire revision moves with the new code revision and does not fall back to that number.
     * A non-null override from the older revision stays out.
     */
    public function testNullResetPublishesTheNewStockRecipeAfterTheCodeRevisionRises(): void
    {
        $mend = InteractCompositions::definition('chim:mend');
        $this->assertIsArray($mend);
        $bumped = $mend;
        $bumped['rev'] = 2;
        $bumped['label'] = 'Mend twice';
        $rowRevision = 2;
        $oldWire = InteractCompositions::publishedRevision(1, $rowRevision);
        $published = InteractCompositions::projectStored($bumped, [
            'revision' => $rowRevision,
            'based_on_code_rev' => 1,
            'overrides' => null,
        ]);
        $wire = InteractCompositions::publishedRevision(2, $rowRevision);

        $this->assertTrue($published['included']);
        $this->assertSame([], $published['problems']);
        $this->assertNull($published['supplied']);
        $this->assertSame(2, $published['revision']);
        $this->assertSame(1, $published['based_on_code_rev']);
        $this->assertSame('Mend twice', $published['effective']['label']);
        $this->assertSame(25, $published['effective']['steps'][0]['value']);
        $this->assertSame($wire, $published['effective_rev']);
        $this->assertSame($wire, $published['effective']['rev']);
        $this->assertNotSame($oldWire, $published['effective_rev']);
        $this->assertNotSame(2, $published['effective_rev']);

        $stale = InteractCompositions::projectStored($bumped, [
            'revision' => $rowRevision,
            'based_on_code_rev' => 1,
            'overrides' => ['label' => 'Old mend'],
        ]);
        $this->assertFalse($stale['included']);
        $this->assertContains('stale_base', $stale['problems']);
        $this->assertNull($stale['effective']);
    }

    /**
     * Id, target and a second copy of one recipe are rejected before a database call.
     */
    public function testFixedFieldsAndDuplicateRecipesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        InteractCompositions::checkEdit(false, ['target' => 'dead'], []);
    }

    /**
     * A batch cannot name one recipe twice, and that check does not need a database.
     */
    public function testABatchNamesEachRecipeOnce(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Each composition can change once in a batch.');
        InteractCompositionDAO::apply([
            $this->change('chim:mend', 0, ['enabled' => false]),
            $this->change('chim:mend', 0, ['label' => 'Mended']),
        ]);
    }

    /**
     * @param list<array{id: string, rev: int}> $compositions
     */
    private function revSet(array $compositions): string
    {
        $lines = [];
        foreach ($compositions as $composition) {
            $lines[] = $composition['id'] . ' ' . $composition['rev'];
        }
        sort($lines, SORT_STRING);

        return hash('sha256', implode("\n", $lines));
    }

    /**
     * @return array{effect: string, value: float, requires: list<int>, narration: string, failure_narration: string}
     */
    private function heal(float $value): array
    {
        return [
            'effect' => 'heal',
            'value' => $value,
            'requires' => [],
            'narration' => 'The wound closes and color returns to the face.',
            'failure_narration' => 'The wound does not close.',
        ];
    }

    /**
     * @param array<string, mixed> $set
     * @return array{id: string, expected_revision: int, reset_composition: bool, set: array<string, mixed>, clear: list<string>}
     */
    private function change(string $id, int $expected, array $set): array
    {
        return [
            'id' => $id,
            'expected_revision' => $expected,
            'reset_composition' => false,
            'set' => $set,
            'clear' => [],
        ];
    }
}
