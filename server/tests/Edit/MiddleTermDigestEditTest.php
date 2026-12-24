<?php

/**
 * Tests creating the initial middle-term summary, replacing only the latest one, and clearing that latest key.
 */
declare(strict_types=1);

namespace Chim\Tests\Edit;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\System\MemoryRecords;
use Chim\Tests\Workers\Support\WorkerDatabase;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MiddleTermDigestEditTest extends TestCase
{
    private ?WorkerDatabase $database = null;

    /**
     * Drops the temporary schema when a write test created one.
     */
    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    /**
     * A page of this server with the digest marker is accepted; another site is not.
     */
    public function testEditMarkerIsSameOriginOnly(): void
    {
        $page = [
            'HTTP_HOST' => 'localhost',
            'HTTP_X_CHIM_REQUEST' => MemoryRecords::EDIT_MARKER,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'HTTP_ORIGIN' => 'http://localhost',
        ];

        $this->assertNull(MemoryRecords::editOriginRefusal($page));
        $page['HTTP_X_CHIM_REQUEST'] = 'npc-manual-save';
        $this->assertSame('invalid_origin', MemoryRecords::editOriginRefusal($page));
    }

    /**
     * The body is the three strings only, and the text is bounded before any row is read.
     */
    public function testEditBodyIsBounded(): void
    {
        foreach ([
            [],
            ['expected_gamets' => '1', 'expected_text' => 'A', 'text' => 'B', 'extra' => 'C'],
            ['expected_gamets' => '1', 'expected_text' => 'A'],
            ['expected_gamets' => '01 ', 'expected_text' => 'A', 'text' => 'B'],
            ['expected_gamets' => '9223372036854775808', 'expected_text' => 'A', 'text' => 'B'],
            ['expected_gamets' => '1', 'expected_text' => "A\0", 'text' => 'B'],
            ['expected_gamets' => '1', 'expected_text' => 'A', 'text' => 2],
        ] as $body) {
            try {
                MemoryRecords::replaceLatestDigest('3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77', '1', $body);
                self::fail('Accepted ' . json_encode($body));
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    /**
     * The latest text changes in place. Older summaries, other values and other columns stay.
     */
    public function testLatestSummaryIsReplacedInPlace(): void
    {
        $database = $this->database();
        $lydia = $database->addNpc('Lydia');
        $this->store($database, $lydia, [
            'kept' => true,
            'middle_term_memory' => ['1000' => 'Older', '2000' => 'Latest', 'note' => 1],
        ]);
        $database->connection->executeStatement(
            "UPDATE core_npc SET personality = 'Loyal' WHERE character_id = :id",
            ['id' => $lydia]
        );

        $edited = MemoryRecords::replaceLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, [
            'expected_gamets' => '2000',
            'expected_text' => 'Latest',
            'text' => 'Corrected',
        ]);

        $stored = $this->document($database, $lydia);
        $this->assertSame([
            'playthrough_id' => WorkerDatabase::PLAYTHROUGH,
            'character_id' => (string) $lydia,
            'digests' => [
                ['gamets' => '1000', 'text' => 'Older'],
                ['gamets' => '2000', 'text' => 'Corrected'],
            ],
        ], $edited);
        $this->assertTrue($stored['kept']);
        $this->assertSame([1000 => 'Older', 2000 => 'Corrected', 'note' => 1], $stored['middle_term_memory']);
        $this->assertSame('Loyal', $database->connection->fetchOne(
            'SELECT personality FROM core_npc WHERE character_id = :id',
            ['id' => $lydia]
        ));
    }

    /**
     * The same text is accepted and does not rewrite the stored document.
     */
    public function testSameTextDoesNotWrite(): void
    {
        $database = $this->database();
        $lydia = $database->addNpc('Lydia');
        $this->store($database, $lydia, ['middle_term_memory' => ['2000' => ' Latest ']]);
        $before = $database->connection->fetchOne('SELECT extended_data::text FROM core_npc WHERE character_id = :id', ['id' => $lydia]);

        $edited = MemoryRecords::replaceLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, [
            'expected_gamets' => '2000',
            'expected_text' => ' Latest ',
            'text' => ' Latest ',
        ]);

        $this->assertSame(' Latest ', $edited['digests'][0]['text']);
        $this->assertSame($before, $database->connection->fetchOne(
            'SELECT extended_data::text FROM core_npc WHERE character_id = :id',
            ['id' => $lydia]
        ));
        try {
            MemoryRecords::replaceLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, [
                'expected_gamets' => '2000',
                'expected_text' => 'Latest',
                'text' => 'Latest',
            ]);
            self::fail('Trimmed text matched the stored summary.');
        } catch (EditError $error) {
            $this->assertSame(409, $error->getStatus());
        }
    }

    /**
     * A stale key or text, a missing summary, and an inactive or unknown timeline do not create or change one.
     */
    public function testStaleOrMissingSummariesAreRefused(): void
    {
        $database = $this->database();
        $lydia = $database->addNpc('Lydia');
        $this->store($database, $lydia, [
            'kept' => true,
            'middle_term_memory' => ['1000' => 'Older', '2000' => 'Latest'],
        ]);

        foreach ([
            ['expected_gamets' => '1000', 'expected_text' => 'Older', 'text' => 'Nope'],
            ['expected_gamets' => '2000', 'expected_text' => 'Someone else', 'text' => 'Nope'],
        ] as $body) {
            try {
                MemoryRecords::replaceLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, $body);
                self::fail('Wrote ' . $body['expected_gamets']);
            } catch (EditError $error) {
                $this->assertSame(409, $error->getStatus());
            }
        }
        $this->assertSame('Latest', $this->document($database, $lydia)['middle_term_memory']['2000']);

        $this->store($database, $lydia, ['kept' => true]);
        try {
            MemoryRecords::replaceLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, [
                'expected_gamets' => '0',
                'expected_text' => '',
                'text' => 'Invented',
            ]);
            self::fail('Created a summary that was not stored.');
        } catch (EditError $error) {
            $this->assertSame(404, $error->getStatus());
        }
        $this->assertSame(['kept' => true], $this->document($database, $lydia));

        try {
            MemoryRecords::replaceLatestDigest(WorkerDatabase::PLAYTHROUGH, '2147483647', [
                'expected_gamets' => '1',
                'expected_text' => 'A',
                'text' => 'B',
            ]);
            self::fail('Edited a missing character.');
        } catch (EditError $error) {
            $this->assertSame(404, $error->getStatus());
        }

        $database->connection->executeStatement('UPDATE core_playthrough SET active = FALSE');
        $this->store($database, $lydia, ['middle_term_memory' => ['2000' => 'Latest']]);
        try {
            MemoryRecords::replaceLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, [
                'expected_gamets' => '2000',
                'expected_text' => 'Latest',
                'text' => 'After switch',
            ]);
            self::fail('Edited an inactive playthrough.');
        } catch (EditError $error) {
            $this->assertSame(404, $error->getStatus());
        }
        $this->assertSame('Latest', $this->document($database, $lydia)['middle_term_memory']['2000']);
        $this->assertNull(MemoryRecords::replaceLatestDigest('0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b', (string) $lydia, [
            'expected_gamets' => '2000',
            'expected_text' => 'Latest',
            'text' => 'Other timeline',
        ]));
    }

    /**
     * Clearing the words keeps the latest key, so the older summary does not become the latest.
     */
    public function testEmptyTextKeepsTheLatestKey(): void
    {
        $database = $this->database();
        $lydia = $database->addNpc('Lydia');
        $this->store($database, $lydia, ['middle_term_memory' => ['1000' => 'Older', '2000' => 'Latest']]);

        $edited = MemoryRecords::replaceLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, [
            'expected_gamets' => '2000',
            'expected_text' => 'Latest',
            'text' => '',
        ]);

        $this->assertSame([
            ['gamets' => '1000', 'text' => 'Older'],
            ['gamets' => '2000', 'text' => ''],
        ], $edited['digests']);
    }

    /** The latest key and exact text from the reader also work for the writer. */
    public function testLatestLegacyKeyAcceptsRawLineEndingsAndBlankText(): void
    {
        $database = $this->database();
        $lydia = $database->addNpc('Lydia');
        $scope = WorkerDatabase::PLAYTHROUGH;
        $raw = "First line\r\nSecond line\rThird line";
        $this->store($database, $lydia, [
            'middle_term_memory' => ['4019060' => 'Older', '04019060' => $raw],
        ]);
        $this->assertSame([
            ['gamets' => '4019060', 'text' => 'Older'],
            ['gamets' => '04019060', 'text' => $raw],
        ], MemoryRecords::digests($scope, (string) $lydia)['digests']);
        try {
            MemoryRecords::replaceLatestDigest($scope, (string) $lydia, [
                'expected_gamets' => '04019060',
                'expected_text' => str_replace(["\r\n", "\r"], "\n", $raw),
                'text' => 'Rejected',
            ]);
            self::fail('Accepted a normalized witness.');
        } catch (EditError $exception) {
            self::assertSame(409, $exception->getStatus());
        }
        MemoryRecords::replaceLatestDigest($scope, (string) $lydia, [
            'expected_gamets' => '04019060', 'expected_text' => $raw, 'text' => '  ',
        ]);
        MemoryRecords::replaceLatestDigest($scope, (string) $lydia, [
            'expected_gamets' => '04019060', 'expected_text' => '  ', 'text' => 'Revised',
        ]);
        self::assertSame([
            ['gamets' => '4019060', 'text' => 'Older'],
            ['gamets' => '04019060', 'text' => 'Revised'],
        ], MemoryRecords::digests($scope, (string) $lydia)['digests']);
    }

    /** An ordinary NPC save can edit other keys but cannot replace the managed digest. */
    public function testNpcEditorKeepsTheCurrentDigestAcrossAStaleExtendedDataSave(): void
    {
        $database = $this->database();
        $lydia = $database->addNpc('Lydia');
        $this->store($database, $lydia, [
            'note' => 'Before',
            'middle_term_memory' => (object) ['0' => 'Earlier', '1' => 'Latest'],
        ]);
        $editor = new EntityEditor(Database::getEntityManager());
        $draft = $editor->read('npc', [(string) $lydia])['extended_data'];

        MemoryRecords::replaceLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, [
            'expected_gamets' => '1', 'expected_text' => 'Latest', 'text' => 'Edited separately',
        ]);
        $draft['note'] = 'After';
        $editor->update('npc', [(string) $lydia], ['extended_data' => $draft]);
        self::assertSame('After', $this->document($database, $lydia)['note']);
        self::assertSame('object', $database->connection->fetchOne(
            "SELECT jsonb_typeof(extended_data->'middle_term_memory') FROM core_npc WHERE character_id = :id",
            ['id' => $lydia]
        ));
        self::assertSame(['Earlier', 'Edited separately'], $this->document($database, $lydia)['middle_term_memory']);

        $editor->update('npc', [(string) $lydia], ['extended_data' => null]);
        self::assertSame(['middle_term_memory' => ['Earlier', 'Edited separately']], $this->document($database, $lydia));
    }

    /**
     * The create body is only text. The clear body is only the latest key and its exact text.
     */
    public function testCreateAndClearBodiesAreBounded(): void
    {
        $scope = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
        foreach ([
            [],
            ['text' => 'A', 'expected_gamets' => '0'],
            ['text' => "A\0"],
            ['text' => 1],
            ['note' => 'A'],
        ] as $body) {
            try {
                MemoryRecords::createInitialDigest($scope, '1', $body);
                self::fail('Accepted create ' . json_encode($body));
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
        foreach ([
            [],
            ['expected_gamets' => '1', 'expected_text' => 'A', 'text' => ''],
            ['expected_gamets' => '1'],
            ['expected_gamets' => '01 ', 'expected_text' => 'A'],
            ['expected_gamets' => '9223372036854775808', 'expected_text' => 'A'],
            ['expected_gamets' => '1', 'expected_text' => "A\0"],
        ] as $body) {
            try {
                MemoryRecords::clearLatestDigest($scope, '1', $body);
                self::fail('Accepted clear ' . json_encode($body));
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    /**
     * A summary that fills the detail budget, or that grows when JSON-escaped, cannot be cleared later.
     */
    public function testInitialSummaryMustFitInAClearRequest(): void
    {
        $scope = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
        $message = 'The first version of recollections must fit in one clear request.';
        foreach ([
            str_repeat('a', MemoryRecords::MAX_DETAIL_BYTES),
            str_repeat('\\', intdiv(MemoryRecords::MAX_BODY_BYTES, 2)),
        ] as $text) {
            try {
                MemoryRecords::createInitialDigest($scope, '1', ['text' => $text]);
                self::fail('Accepted a summary whose clear witness exceeds the body cap.');
            } catch (InvalidArgumentException $error) {
                $this->assertSame($message, $error->getMessage());
            }
        }
    }

    /**
     * Key 0 is added beside other stored values, and a second create does not replace it.
     */
    public function testInitialSummaryIsStoredAtKeyZero(): void
    {
        $database = $this->database();
        $lydia = $database->addNpc('Lydia');
        $this->store($database, $lydia, [
            'kept' => true,
            'middle_term_memory' => ['note' => 1],
        ]);
        $database->connection->executeStatement(
            "UPDATE core_npc SET personality = 'Loyal' WHERE character_id = :id",
            ['id' => $lydia]
        );

        $created = MemoryRecords::createInitialDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, ['text' => 'First']);

        $stored = $this->document($database, $lydia);
        $this->assertSame([
            'playthrough_id' => WorkerDatabase::PLAYTHROUGH,
            'character_id' => (string) $lydia,
            'digests' => [['gamets' => '0', 'text' => 'First']],
        ], $created);
        $this->assertTrue($stored['kept']);
        $this->assertSame('First', $stored['middle_term_memory'][0]);
        $this->assertSame(1, $stored['middle_term_memory']['note']);
        $this->assertCount(2, $stored['middle_term_memory']);
        $this->assertSame('Loyal', $database->connection->fetchOne(
            'SELECT personality FROM core_npc WHERE character_id = :id',
            ['id' => $lydia]
        ));

        $edited = MemoryRecords::replaceLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, [
            'expected_gamets' => '0',
            'expected_text' => 'First',
            'text' => 'Corrected',
        ]);
        $this->assertSame([['gamets' => '0', 'text' => 'Corrected']], $edited['digests']);
        $this->assertSame(1, $this->document($database, $lydia)['middle_term_memory']['note']);

        try {
            MemoryRecords::createInitialDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, ['text' => 'Again']);
            self::fail('Created a second initial summary.');
        } catch (EditError $error) {
            $this->assertSame(409, $error->getStatus());
        }
        $this->assertSame('Corrected', $this->document($database, $lydia)['middle_term_memory'][0]);
    }

    /**
     * A missing document can receive key 0. An existing numeric text summary cannot.
     */
    public function testCreateFillsNullStorageAndRefusesAnExistingDigest(): void
    {
        $database = $this->database();
        $lydia = $database->addNpc('Lydia');
        $database->connection->executeStatement(
            'UPDATE core_npc SET extended_data = NULL WHERE character_id = :id',
            ['id' => $lydia]
        );

        $created = MemoryRecords::createInitialDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, ['text' => '']);

        $this->assertSame([['gamets' => '0', 'text' => '']], $created['digests']);
        $this->assertSame(['middle_term_memory' => [0 => '']], $this->document($database, $lydia));

        $this->store($database, $lydia, [
            'kept' => true,
            'middle_term_memory' => ['2000' => 'Latest', 'note' => 1],
        ]);
        $before = $this->rawDocument($database, $lydia);
        try {
            MemoryRecords::createInitialDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, ['text' => 'First']);
            self::fail('Created key 0 beside a stored summary.');
        } catch (EditError $error) {
            $this->assertSame(409, $error->getStatus());
        }
        $this->assertSame($before, $this->rawDocument($database, $lydia));
    }

    /**
     * A non-text 0, or a middle-term value that is not an object, is left unchanged.
     */
    public function testCreateRefusesAMalformedOccupiedZero(): void
    {
        $database = $this->database();
        $lydia = $database->addNpc('Lydia');
        $documents = [
            ['kept' => true, 'middle_term_memory' => ['0' => 1, 'note' => 'stay']],
            ['kept' => true, 'middle_term_memory' => ['0' => ['bad' => true]]],
            ['kept' => true, 'middle_term_memory' => ['0' => null, 'note' => 'stay']],
            ['kept' => true, 'middle_term_memory' => ['sealed']],
            ['kept' => true, 'middle_term_memory' => 'sealed'],
        ];
        foreach ($documents as $document) {
            $this->store($database, $lydia, $document);
            $before = $this->rawDocument($database, $lydia);
            try {
                MemoryRecords::createInitialDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, ['text' => 'First']);
                self::fail('Wrote over ' . json_encode($document));
            } catch (EditError $error) {
                $this->assertSame(409, $error->getStatus());
            }
            $this->assertSame($before, $this->rawDocument($database, $lydia));
        }

        $database->connection->executeStatement(
            "UPDATE core_npc SET extended_data = '[7]'::jsonb WHERE character_id = :id",
            ['id' => $lydia]
        );
        try {
            MemoryRecords::createInitialDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, ['text' => 'First']);
            self::fail('Replaced a non-object extended_data.');
        } catch (EditError $error) {
            $this->assertSame(409, $error->getStatus());
        }
        $this->assertSame('[7]', $this->rawDocument($database, $lydia));

        $database->connection->executeStatement(
            "UPDATE core_npc SET extended_data = '[]'::jsonb WHERE character_id = :id",
            ['id' => $lydia]
        );
        $created = MemoryRecords::createInitialDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, ['text' => 'First']);
        self::assertSame([['gamets' => '0', 'text' => 'First']], $created['digests']);
    }

    /**
     * Clearing removes only the witnessed latest key. The same witness cannot remove the one it exposes.
     */
    public function testRepeatedStaleClearDoesNotRemoveTheNextDigest(): void
    {
        $database = $this->database();
        $lydia = $database->addNpc('Lydia');
        $this->store($database, $lydia, [
            'kept' => true,
            'middle_term_memory' => ['1000' => 'Older', '2000' => 'Latest', 'note' => 1],
        ]);

        $cleared = MemoryRecords::clearLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, [
            'expected_gamets' => '2000',
            'expected_text' => 'Latest',
        ]);

        $this->assertSame([
            'playthrough_id' => WorkerDatabase::PLAYTHROUGH,
            'character_id' => (string) $lydia,
            'digests' => [['gamets' => '1000', 'text' => 'Older']],
        ], $cleared);
        $stored = $this->document($database, $lydia);
        $this->assertTrue($stored['kept']);
        $this->assertSame(['1000' => 'Older', 'note' => 1], $stored['middle_term_memory']);

        try {
            MemoryRecords::clearLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, [
                'expected_gamets' => '2000',
                'expected_text' => 'Latest',
            ]);
            self::fail('A repeated clear removed another summary.');
        } catch (EditError $error) {
            $this->assertSame(409, $error->getStatus());
        }
        $this->assertSame('Older', $this->document($database, $lydia)['middle_term_memory']['1000']);

        try {
            MemoryRecords::clearLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, [
                'expected_gamets' => '1000',
                'expected_text' => 'Latest',
            ]);
            self::fail('A mismatched witness removed the exposed summary.');
        } catch (EditError $error) {
            $this->assertSame(409, $error->getStatus());
        }

        $emptied = MemoryRecords::clearLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, [
            'expected_gamets' => '1000',
            'expected_text' => 'Older',
        ]);
        $this->assertSame([], $emptied['digests']);
        $this->assertSame(['note' => 1], $this->document($database, $lydia)['middle_term_memory']);
        $this->assertTrue($this->document($database, $lydia)['kept']);

        try {
            MemoryRecords::clearLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, [
                'expected_gamets' => '1000',
                'expected_text' => 'Older',
            ]);
            self::fail('Cleared a summary that was already gone.');
        } catch (EditError $error) {
            $this->assertSame(404, $error->getStatus());
        }
        $this->assertSame(['note' => 1], $this->document($database, $lydia)['middle_term_memory']);
    }

    /**
     * Create and clear follow the active playthrough and do not invent a character.
     */
    public function testCreateAndClearStayOnTheActiveCharacter(): void
    {
        $database = $this->database();
        $lydia = $database->addNpc('Lydia');
        $this->store($database, $lydia, ['kept' => true, 'middle_term_memory' => ['2000' => 'Latest']]);

        try {
            MemoryRecords::createInitialDigest(WorkerDatabase::PLAYTHROUGH, '2147483647', ['text' => 'First']);
            self::fail('Created a summary for a missing character.');
        } catch (EditError $error) {
            $this->assertSame(404, $error->getStatus());
        }
        try {
            MemoryRecords::clearLatestDigest(WorkerDatabase::PLAYTHROUGH, '2147483647', [
                'expected_gamets' => '2000',
                'expected_text' => 'Latest',
            ]);
            self::fail('Cleared a summary for a missing character.');
        } catch (EditError $error) {
            $this->assertSame(404, $error->getStatus());
        }

        $database->connection->executeStatement('UPDATE core_playthrough SET active = FALSE');
        try {
            MemoryRecords::clearLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, [
                'expected_gamets' => '2000',
                'expected_text' => 'Latest',
            ]);
            self::fail('Cleared an inactive playthrough.');
        } catch (EditError $error) {
            $this->assertSame(404, $error->getStatus());
        }
        $this->assertSame('Latest', $this->document($database, $lydia)['middle_term_memory']['2000']);
        $this->store($database, $lydia, ['kept' => true]);
        try {
            MemoryRecords::createInitialDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, ['text' => 'After switch']);
            self::fail('Created a summary in an inactive playthrough.');
        } catch (EditError $error) {
            $this->assertSame(404, $error->getStatus());
        }
        $this->assertSame(['kept' => true], $this->document($database, $lydia));
        $this->assertNull(MemoryRecords::createInitialDigest('0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b', (string) $lydia, ['text' => 'Other']));
        $this->assertNull(MemoryRecords::clearLatestDigest('0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b', (string) $lydia, [
            'expected_gamets' => '2000',
            'expected_text' => 'Latest',
        ]));
    }

    /**
     * A legacy array is normalized only by an accepted replace or clear.
     */
    public function testLegacyArrayBecomesAnObjectOnlyOnAnAcceptedWrite(): void
    {
        $database = $this->database();
        $lydia = $database->addNpc('Lydia');
        $this->assertLegacyArrayContract(
            (string) $lydia,
            function (array $document) use ($database, $lydia): void {
                $this->store($database, $lydia, $document);
            },
            fn (): ?string => $this->rawDocument($database, $lydia),
            fn (): array => $this->document($database, $lydia),
            fn (): string => (string) $database->connection->fetchOne(
                "SELECT jsonb_typeof(extended_data->'middle_term_memory') FROM core_npc WHERE character_id = :id",
                ['id' => $lydia]
            )
        );
        $database->connection->executeStatement(
            'UPDATE core_npc SET extended_data = CAST(:document AS jsonb) WHERE character_id = :id',
            ['document' => '{"middle_term_memory":[922337203685477580812345,"Patrol"]}', 'id' => $lydia]
        );
        MemoryRecords::clearLatestDigest(WorkerDatabase::PLAYTHROUGH, (string) $lydia, ['expected_gamets' => '1', 'expected_text' => 'Patrol']);
        self::assertStringContainsString('922337203685477580812345', $this->rawDocument($database, $lydia));
    }

    /**
     * SQLite uses the same array contract, including its own JSON update functions.
     */
    public function testLegacyArrayEditsUseTheSameContractOnSqlite(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration),
            $configuration
        );
        Database::bootWith($entityManager);
        $connection = $entityManager->getConnection();
        $connection->executeStatement('CREATE TABLE core_playthrough (playthrough_id TEXT PRIMARY KEY, active INTEGER NOT NULL)');
        $connection->executeStatement('CREATE TABLE core_npc (character_id INTEGER PRIMARY KEY, extended_data TEXT)');
        $connection->insert('core_playthrough', ['playthrough_id' => WorkerDatabase::PLAYTHROUGH, 'active' => 1]);
        $connection->insert('core_npc', ['character_id' => 7, 'extended_data' => null]);
        $characterId = '7';

        $this->assertLegacyArrayContract(
            $characterId,
            function (array $document) use ($connection): void {
                $connection->executeStatement(
                    'UPDATE core_npc SET extended_data = :document WHERE character_id = :id',
                    ['document' => json_encode($document, JSON_THROW_ON_ERROR), 'id' => 7]
                );
            },
            fn (): ?string => $connection->fetchOne('SELECT extended_data FROM core_npc WHERE character_id = 7') ?: null,
            function () use ($connection): array {
                $decoded = json_decode((string) $connection->fetchOne('SELECT extended_data FROM core_npc WHERE character_id = 7'), true);

                return is_array($decoded) ? $decoded : [];
            },
            fn (): string => (string) $connection->fetchOne(
                "SELECT json_type(extended_data, '$.middle_term_memory') FROM core_npc WHERE character_id = 7"
            )
        );
        $connection->executeStatement(
            'UPDATE core_npc SET extended_data = ? WHERE character_id = 7',
            ['{"middle_term_memory":[922337203685477580812345,"Patrol"]}']
        );
        MemoryRecords::clearLatestDigest(WorkerDatabase::PLAYTHROUGH, $characterId, ['expected_gamets' => '1', 'expected_text' => 'Patrol']);
        self::assertSame('922337203685477580812345', $connection->fetchOne(
            "SELECT extended_data -> '$.middle_term_memory.0' FROM core_npc WHERE character_id = 7"
        ));
        $connection->executeStatement("UPDATE core_npc SET extended_data = '[]' WHERE character_id = 7");
        $created = MemoryRecords::createInitialDigest(WorkerDatabase::PLAYTHROUGH, $characterId, ['text' => 'First']);
        self::assertSame([['gamets' => '0', 'text' => 'First']], $created['digests']);
    }

    /**
     * Runs the legacy-array checks against whichever database the callbacks use.
     *
     * @param callable(array<string, mixed>): void $store
     * @param callable(): ?string $raw
     * @param callable(): array<string, mixed> $document
     * @param callable(): string $shape
     */
    private function assertLegacyArrayContract(string $characterId, callable $store, callable $raw, callable $document, callable $shape): void
    {
        $scope = WorkerDatabase::PLAYTHROUGH;
        $store([
            'kept' => true,
            'middle_term_memory' => ['Older', ['keep' => true], 'Say "yo"'],
        ]);
        $this->assertSame([
            ['gamets' => '0', 'text' => 'Older'],
            ['gamets' => '2', 'text' => 'Say "yo"'],
        ], MemoryRecords::digests($scope, $characterId)['digests']);
        $this->assertSame('array', $shape());
        $before = $raw();

        $same = MemoryRecords::replaceLatestDigest($scope, $characterId, [
            'expected_gamets' => '2',
            'expected_text' => 'Say "yo"',
            'text' => 'Say "yo"',
        ]);
        $this->assertSame('Say "yo"', $same['digests'][1]['text']);
        $this->assertSame($before, $raw());
        $this->assertSame('array', $shape());
        foreach ([
            static fn () => MemoryRecords::replaceLatestDigest($scope, $characterId, [
                'expected_gamets' => '2', 'expected_text' => 'Someone else', 'text' => 'Nope',
            ]),
            static fn () => MemoryRecords::clearLatestDigest($scope, $characterId, [
                'expected_gamets' => '2', 'expected_text' => 'Someone else',
            ]),
        ] as $refused) {
            try {
                $refused();
                self::fail('A stale witness rewrote the legacy array.');
            } catch (EditError $error) {
                $this->assertSame(409, $error->getStatus());
            }
        }
        $this->assertSame($before, $raw());
        $this->assertSame('array', $shape());

        $edited = MemoryRecords::replaceLatestDigest($scope, $characterId, [
            'expected_gamets' => '2',
            'expected_text' => 'Say "yo"',
            'text' => 'Say "ok"',
        ]);
        $this->assertSame([
            ['gamets' => '0', 'text' => 'Older'],
            ['gamets' => '2', 'text' => 'Say "ok"'],
        ], $edited['digests']);
        $stored = $document();
        $this->assertTrue($stored['kept']);
        $this->assertSame([0 => 'Older', 1 => ['keep' => true], 2 => 'Say "ok"'], $stored['middle_term_memory']);
        $this->assertSame('object', $shape());

        $store(['kept' => true, 'middle_term_memory' => ['Older', 'Latest', 7]]);
        $before = $raw();
        try {
            MemoryRecords::clearLatestDigest($scope, $characterId, [
                'expected_gamets' => '1',
                'expected_text' => 'Older',
            ]);
            self::fail('A mismatched clear rewrote the legacy array.');
        } catch (EditError $error) {
            $this->assertSame(409, $error->getStatus());
        }
        $this->assertSame($before, $raw());
        $cleared = MemoryRecords::clearLatestDigest($scope, $characterId, [
            'expected_gamets' => '1',
            'expected_text' => 'Latest',
        ]);
        $this->assertSame([['gamets' => '0', 'text' => 'Older']], $cleared['digests']);
        $stored = $document();
        $this->assertTrue($stored['kept']);
        $this->assertSame([0 => 'Older', 2 => 7], $stored['middle_term_memory']);
        $this->assertSame('object', $shape());

        $store(['kept' => true, 'middle_term_memory' => ['only']]);
        $removed = MemoryRecords::clearLatestDigest($scope, $characterId, [
            'expected_gamets' => '0',
            'expected_text' => 'only',
        ]);
        $this->assertSame([], $removed['digests']);
        $stored = $document();
        $this->assertTrue($stored['kept']);
        $this->assertSame([], $stored['middle_term_memory']);
        $this->assertSame('object', $shape());

        $store(['kept' => true, 'note' => ['stay' => 1], 'middle_term_memory' => []]);
        $created = MemoryRecords::createInitialDigest($scope, $characterId, ['text' => 'First']);
        $this->assertSame([['gamets' => '0', 'text' => 'First']], $created['digests']);
        $stored = $document();
        $this->assertTrue($stored['kept']);
        $this->assertSame(['stay' => 1], $stored['note']);
        $this->assertSame([0 => 'First'], $stored['middle_term_memory']);
        $this->assertSame('object', $shape());

        $store(['kept' => true, 'middle_term_memory' => [true]]);
        $before = $raw();
        try {
            MemoryRecords::createInitialDigest($scope, $characterId, ['text' => 'First']);
            self::fail('Created a summary inside a non-empty array.');
        } catch (EditError $error) {
            $this->assertSame(409, $error->getStatus());
        }
        $this->assertSame($before, $raw());
        $this->assertSame('array', $shape());
    }

    /**
     * Opens the PostgreSQL schema shared with the worker tests.
     */
    private function database(): WorkerDatabase
    {
        if ($this->database === null) {
            $created = WorkerDatabase::create();
            if ($created === null) {
                self::markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
            }
            $this->database = $created;
        }

        return $this->database;
    }

    /**
     * Stores one NPC document.
     *
     * @param array<string, mixed> $document
     */
    private function store(WorkerDatabase $database, int $characterId, array $document): void
    {
        $database->connection->executeStatement(
            'UPDATE core_npc SET extended_data = CAST(:document AS jsonb) WHERE character_id = :id',
            ['document' => json_encode($document, JSON_THROW_ON_ERROR), 'id' => $characterId]
        );
    }

    /**
     * Returns the NPC document as stored.
     *
     * @return array<string, mixed>
     */
    private function document(WorkerDatabase $database, int $characterId): array
    {
        $decoded = json_decode((string) $database->connection->fetchOne(
            'SELECT extended_data::text FROM core_npc WHERE character_id = :id',
            ['id' => $characterId]
        ), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Returns the NPC document text exactly as stored, or null when the column is null.
     */
    private function rawDocument(WorkerDatabase $database, int $characterId): ?string
    {
        $raw = $database->connection->fetchOne(
            'SELECT extended_data::text FROM core_npc WHERE character_id = :id',
            ['id' => $characterId]
        );

        return is_string($raw) ? $raw : null;
    }
}
