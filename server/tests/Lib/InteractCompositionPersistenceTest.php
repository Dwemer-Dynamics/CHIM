<?php

/**
 * Checks the composition override table: repeatable migration, refused rollback, and one atomic batch.
 */
declare(strict_types=1);

namespace Chim\Tests\Lib;

use Chim\Core\DbManager\Dao\InteractCompositionDAO;
use Chim\Managers\InteractManager\InteractCompositionEditor;
use Chim\Managers\InteractManager\InteractCompositions;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Throwable;

final class InteractCompositionPersistenceTest extends TestCase
{
    private ?PostgresTestSchema $schema = null;

    private Connection $connection;

    /**
     * Creates a temporary database, or skips when PostgreSQL is not reachable.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $this->connection = $this->schema->connection;
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * A stale member cancels the batch. Reset and a later edit keep moving forward, including through 15.25.
     */
    public function testBatchResetAndFractionalStepsDoNotReuseRevisions(): void
    {
        $edited = InteractCompositionDAO::apply([$this->change('chim:mend', 0, ['label' => 'Mended'])]);
        $this->assertTrue($edited['changed']);
        $this->assertSame(1, $edited['compositions'][0]['revision']);
        $this->assertSame(65537, $edited['compositions'][0]['effective_rev']);

        $batch = InteractCompositionDAO::apply([
            $this->change('chim:revive_focus', 0, ['enabled' => false]),
            $this->change('chim:mend', 0, ['label' => 'Other mend']),
        ]);
        $this->assertSame(InteractCompositionDAO::REJECTED, $batch['outcome']);
        $this->assertSame('stale_revision', $batch['reason']);
        $this->assertSame(1, $batch['index']);
        $this->assertSame(0, (int) $this->connection->fetchOne(
            "SELECT count(*) FROM core_interact_composition WHERE composition_id = 'chim:revive_focus'"
        ));
        $this->assertSame('Mended', json_decode((string) $this->connection->fetchOne(
            'SELECT overrides::text FROM core_interact_composition'
        ), true)['label']);

        $same = InteractCompositionDAO::apply([$this->change('chim:mend', 1, ['label' => 'Mended'])]);
        $this->assertFalse($same['changed']);
        $this->assertSame(1, (int) $this->connection->fetchOne('SELECT revision FROM core_interact_composition'));

        $reset = InteractCompositionDAO::apply([[
            'id' => 'chim:mend',
            'expected_revision' => 1,
            'reset_composition' => true,
            'set' => [],
            'clear' => [],
        ]]);
        $this->assertTrue($reset['changed']);
        $this->assertSame(2, $reset['compositions'][0]['revision']);
        $this->assertNull($this->connection->fetchOne(
            'SELECT overrides::text FROM core_interact_composition WHERE composition_id = :id',
            ['id' => 'chim:mend']
        ));
        $this->assertSame(65538, InteractCompositions::catalog()['compositions'][0]['rev']);
        $this->assertSame('Mend', InteractCompositions::catalog()['compositions'][0]['label']);

        $restored = InteractCompositionDAO::apply([$this->change('chim:mend', 2, ['label' => 'Mended'])]);
        $this->assertSame(3, $restored['compositions'][0]['revision']);
        $this->assertSame(65539, $restored['compositions'][0]['effective_rev']);
        $this->assertNotSame(65537, $restored['compositions'][0]['effective_rev']);

        $fraction = InteractCompositionDAO::apply([$this->change('chim:revive_focus', 0, ['steps' => [$this->heal(15.25)]])]);
        $this->assertSame(InteractCompositionDAO::ACCEPTED, $fraction['outcome']);
        $stored = json_decode((string) $this->connection->fetchOne(
            "SELECT overrides::text FROM core_interact_composition WHERE composition_id = 'chim:revive_focus'"
        ), true);
        $this->assertSame(15.25, $stored['steps'][0]['value']);
        $this->assertIsFloat($stored['steps'][0]['value']);
        $catalog = InteractCompositions::catalog();
        $revive = $catalog['compositions'][1];
        $this->assertSame(15.25, $revive['steps'][0]['value']);
        $this->assertSame($this->revSet($catalog['compositions']), $catalog['rev_set']);

        $disabled = InteractCompositionDAO::apply([$this->change('chim:revive_focus', 1, ['enabled' => false])]);
        $this->assertTrue($disabled['changed']);
        $afterDisable = InteractCompositions::catalog();
        $this->assertSame(['chim:mend'], array_column($afterDisable['compositions'], 'id'));
        $this->assertSame($this->revSet($afterDisable['compositions']), $afterDisable['rev_set']);

        $this->connection->executeStatement(
            'UPDATE core_interact_composition SET revision = 65535 WHERE composition_id = :id',
            ['id' => 'chim:revive_focus']
        );
        $exhausted = InteractCompositionDAO::apply([$this->change('chim:revive_focus', 65535, ['label' => 'Still focus'])]);
        $this->assertSame('revision_exhausted', $exhausted['reason']);
        $this->assertSame(65535, (int) $this->connection->fetchOne(
            'SELECT revision FROM core_interact_composition WHERE composition_id = :id',
            ['id' => 'chim:revive_focus']
        ));
    }

    /**
     * The authoring answer uses the shared projection. A stale batch writes nothing.
     * Reset keeps the code text at a new published revision. Admitted runs stay empty.
     */
    public function testEditorReportsRevisionProvenanceAndLeavesAdmittedRunsUntouched(): void
    {
        $runsBefore = $this->runCount();
        $created = InteractCompositionEditor::answer(
            ['kind' => 'composition', 'id' => 'chim:mend'],
            [$this->change('chim:mend', 0, ['label' => 'Mended'])]
        );
        $this->assertSame(200, $created['status']);
        $this->assertTrue($created['body']['changed']);
        $composition = $created['body']['composition'];
        $this->assertSame('Mend', $composition['default']['label']);
        $this->assertSame('Mended', $composition['supplied']['label']);
        $this->assertSame('Mended', $composition['effective']['label']);
        $this->assertSame(1, $composition['revision']);
        $this->assertSame(65537, $composition['effective_rev']);
        $this->assertSame([], $composition['problems']);

        $conflict = InteractCompositionEditor::answer(
            ['kind' => 'composition', 'id' => 'chim:mend'],
            [$this->change('chim:mend', 0, ['label' => 'Other mend'])]
        );
        $this->assertSame(409, $conflict['status']);
        $this->assertSame('stale_revision', $conflict['body']['error']);
        $this->assertSame(1, $conflict['body']['revision']);
        $this->assertSame('Mended', $conflict['body']['composition']['effective']['label']);

        $same = InteractCompositionEditor::answer(
            ['kind' => 'composition', 'id' => 'chim:mend'],
            [$this->change('chim:mend', 1, ['label' => 'Mended'])]
        );
        $this->assertSame(200, $same['status']);
        $this->assertFalse($same['body']['changed']);

        $batch = InteractCompositionEditor::answer(['kind' => 'batch'], [
            $this->change('chim:revive_focus', 0, ['enabled' => false]),
            $this->change('chim:mend', 0, ['label' => 'Other mend']),
        ]);
        $this->assertSame(409, $batch['status']);
        $this->assertSame(1, $batch['body']['index']);
        $this->assertSame('stale_revision', $batch['body']['error']);
        $this->assertSame(0, (int) $this->connection->fetchOne(
            "SELECT count(*) FROM core_interact_composition WHERE composition_id = 'chim:revive_focus'"
        ));

        $reset = InteractCompositionEditor::answer(
            ['kind' => 'reset', 'id' => 'chim:mend'],
            [[
                'id' => 'chim:mend',
                'expected_revision' => 1,
                'reset_composition' => true,
                'set' => [],
                'clear' => [],
            ]]
        );
        $this->assertSame(200, $reset['status']);
        $this->assertTrue($reset['body']['changed']);
        $this->assertSame(2, $reset['body']['composition']['revision']);
        $this->assertNull($reset['body']['composition']['supplied']);
        $this->assertSame('Mend', $reset['body']['composition']['effective']['label']);
        $this->assertSame('Mend', $reset['body']['composition']['default']['label']);
        $this->assertSame(65538, InteractCompositions::catalog()['compositions'][0]['rev']);

        $fraction = InteractCompositionEditor::answer(
            ['kind' => 'composition', 'id' => 'chim:revive_focus'],
            [$this->change('chim:revive_focus', 0, ['steps' => [$this->heal(15.25)]])]
        );
        $this->assertSame(200, $fraction['status']);
        $this->assertSame(15.25, $fraction['body']['composition']['supplied']['steps'][0]['value']);
        $this->assertIsFloat($fraction['body']['composition']['supplied']['steps'][0]['value']);
        $this->assertSame(15.25, InteractCompositions::catalog()['compositions'][1]['steps'][0]['value']);

        $closed = InteractCompositionEditor::answer(
            ['kind' => 'composition', 'id' => 'chim:mend'],
            [$this->change('chim:mend', 2, [
                'steps' => [[
                    'effect' => 'frost',
                    'value' => 1,
                    'requires' => [],
                    'narration' => 'The air hardens.',
                    'failure_narration' => 'The air stays still.',
                ]],
            ])]
        );
        $this->assertSame(409, $closed['status']);
        $this->assertSame('invalid_override', $closed['body']['error']);
        $this->assertSame('effect_unregistered', $closed['body']['detail']);
        $this->assertSame(2, $closed['body']['revision']);
        $this->assertNull($this->connection->fetchOne(
            'SELECT overrides::text FROM core_interact_composition WHERE composition_id = :id',
            ['id' => 'chim:mend']
        ));

        $list = InteractCompositionEditor::answer(['kind' => 'list'], null);
        $this->assertSame(200, $list['status']);
        $this->assertSame(['chim:mend', 'chim:revive_focus'], array_column($list['body']['compositions'], 'id'));
        $this->assertSame('Mend', $list['body']['compositions'][0]['default']['label']);
        $this->assertNull($list['body']['compositions'][0]['supplied']);
        $this->assertSame($runsBefore, $this->runCount());
    }

    /**
     * Compact JSON under the limit is still refused when jsonb text, with its escapes and spaces, is over it.
     * The refusal is the stable validation result and writes neither recipe in the batch.
     */
    public function testJsonbTextOverTheLimitIsAStableRefusal(): void
    {
        $set = $this->overrideBetweenCompactAndJsonbLimits();
        $answer = InteractCompositionEditor::answer(['kind' => 'batch'], [
            $this->change('chim:revive_focus', 0, ['enabled' => false]),
            $this->change('chim:mend', 0, $set),
        ]);

        $this->assertSame(409, $answer['status']);
        $this->assertSame('invalid_override', $answer['body']['error']);
        $this->assertSame('invalid_override', $answer['body']['detail']);
        $this->assertSame(1, $answer['body']['index']);
        $this->assertSame('chim:mend', $answer['body']['id']);
        $this->assertSame(0, $answer['body']['revision']);
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM core_interact_composition'));
        $catalog = InteractCompositions::catalog();
        $this->assertSame([1, 1], array_column($catalog['compositions'], 'rev'));
    }

    /**
     * Builds an otherwise accepted recipe whose compact JSON is within the limit and whose stored jsonb text is not.
     *
     * Each control character is a six-byte escape. Replacing one with a letter shrinks the compact
     * document by five bytes, which lands inside the space jsonb inserts after colons and commas.
     *
     * @return array<string, mixed>
     */
    private function overrideBetweenCompactAndJsonbLimits(): array
    {
        $narration = str_repeat("\u{0001}", 160);
        $set = [
            'failure_narration' => str_repeat("\u{0001}", 500),
            'steps' => array_fill(0, 5, [
                'effect' => 'heal',
                'value' => 1,
                'requires' => [],
                'narration' => $narration,
                'failure_narration' => $narration,
            ]),
        ];
        $compact = InteractCompositions::encodeOverrides($set);
        while (is_string($compact) && strlen($compact) > InteractCompositions::MAX_OVERRIDE_BYTES) {
            $loosened = $this->loosenOneControl($set);
            $this->assertIsArray($loosened);
            $set = $loosened;
            $compact = InteractCompositions::encodeOverrides($set);
        }
        $this->assertIsString($compact);
        $this->assertLessThanOrEqual(InteractCompositions::MAX_OVERRIDE_BYTES, strlen($compact));
        $stored = (int) $this->connection->fetchOne(
            'SELECT octet_length(CAST(:json AS jsonb)::text)',
            ['json' => $compact]
        );
        $this->assertGreaterThan(InteractCompositions::MAX_OVERRIDE_BYTES, $stored);

        return $set;
    }

    /**
     * Replaces one control character with a letter so the encoded override shrinks by five bytes.
     *
     * @param array<string, mixed> $set
     * @return array<string, mixed>|null
     */
    private function loosenOneControl(array $set): ?array
    {
        $failure = $set['failure_narration'] ?? null;
        if (is_string($failure) && str_contains($failure, "\u{0001}")) {
            $replaced = preg_replace("/\u{0001}/", 'a', $failure, 1);
            if (!is_string($replaced) || $replaced === $failure) {
                return null;
            }
            $set['failure_narration'] = $replaced;

            return $set;
        }
        $steps = $set['steps'] ?? null;
        if (!is_array($steps)) {
            return null;
        }
        foreach ($steps as $index => $step) {
            if (!is_array($step)) {
                continue;
            }
            foreach (['narration', 'failure_narration'] as $field) {
                $text = $step[$field] ?? null;
                if (!is_string($text) || !str_contains($text, "\u{0001}")) {
                    continue;
                }
                $replaced = preg_replace("/\u{0001}/", 'a', $text, 1);
                if (!is_string($replaced) || $replaced === $text) {
                    return null;
                }
                $steps[$index][$field] = $replaced;
                $set['steps'] = $steps;

                return $set;
            }
        }

        return null;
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
     * Reads the public override table by name, so the temporary schema cannot hide it.
     *
     * Null means public has no such table. Otherwise the mark is the row count and a digest of the stored rows.
     */
    private function publicCompositionMark(): ?string
    {
        $present = $this->connection->fetchOne("SELECT to_regclass('public.core_interact_composition')");
        if ($present === null || $present === false) {
            return null;
        }
        $mark = $this->connection->fetchOne(
            "SELECT count(*)::text || ':' || coalesce(md5(string_agg("
            . "composition_id || chr(31) || revision::text || chr(31) || based_on_code_rev::text || chr(31) "
            . "|| coalesce(overrides::text, '') || chr(31) || updated_at::text, chr(30) ORDER BY composition_id)), '') "
            . 'FROM public.core_interact_composition'
        );

        return is_string($mark) ? $mark : null;
    }

    /**
     * Counts admitted runs in this temporary schema. The authoring route must leave that table alone.
     */
    private function runCount(): int
    {
        $present = $this->connection->fetchOne(
            "SELECT to_regclass(format('%I.%I', current_schema(), 'core_interact_run'))"
        );
        $this->assertIsString($present);

        return (int) $this->connection->fetchOne('SELECT count(*) FROM core_interact_run');
    }

    /**
     * Counts the override table in the temporary schema.
     */
    private function tableCount(): int
    {
        return (int) $this->connection->fetchOne(
            "SELECT count(*) FROM pg_tables WHERE tablename = 'core_interact_composition' AND schemaname = current_schema()"
        );
    }
}
