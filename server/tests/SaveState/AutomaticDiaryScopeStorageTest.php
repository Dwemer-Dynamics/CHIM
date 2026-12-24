<?php

/**
 * Checks scoped automatic-diary consent and sleep provenance on a disposable PostgreSQL schema.
 *
 * The legacy wait-diary migration is applied first and given a party grant. The new migration
 * then runs in that schema only. The application's own tables are not migrated.
 */
declare(strict_types=1);

namespace Chim\Tests\SaveState;

use Chim\Core\Entities\System\RequestedDiary;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class AutomaticDiaryScopeStorageTest extends TestCase
{
    private const PLAYTHROUGH = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1';
    private const SESSION = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb1';
    private const PARTY_CONSENT = 'cccccccc-cccc-4ccc-8ccc-ccccccccccc1';
    private const PARTY_DIGEST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private ?PostgresTestSchema $schema = null;

    private int $characterId = 0;

    private int $connectorId = 0;

    private int $profileId = 0;

    /**
     * Builds the legacy consent table, stores one party grant, then applies the scope migration.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            self::markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $db = $this->schema->connection;
        $db->executeStatement(
            'INSERT INTO core_playthrough (playthrough_id, active, companion_comment_session, created_at, updated_at) '
            . 'VALUES (?, TRUE, ?, NOW(), NOW())',
            [self::PLAYTHROUGH, self::SESSION]
        );
        $this->connectorId = (int) $db->fetchOne(
            "INSERT INTO core_llm_connector (label, driver, url, model, provider) "
            . "VALUES ('Diary', 'openai', 'http://127.0.0.1:9/v1', 'stub', 'openai') RETURNING id"
        );
        $this->profileId = (int) $db->fetchOne(
            'INSERT INTO core_profiles (label, diary_connector_id) VALUES (?, ?) RETURNING id',
            ['Lydia', $this->connectorId]
        );
        $this->characterId = (int) $db->fetchOne(
            "INSERT INTO core_npc (canonical_name, metadata) VALUES ('Lydia', '{\"active\": true}'::jsonb) RETURNING character_id"
        );
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * A sleep entry stores after_sleep, the wait list still returns only after_wait, and one skip has one entry.
     */
    public function testProvenanceIsRecordedWithoutASecondEntryForTheSameSkip(): void
    {
        $waitEvent = $this->insertEvent('time.skip');
        $sleepEvent = $this->insertEvent('time.skip');
        $source = $this->insertEvent('dialogue');
        $waitId = 'ffffffff-ffff-4fff-8fff-fffffffffff1';
        $sleepId = 'ffffffff-ffff-4fff-8fff-fffffffffff2';

        $wait = $this->claim($waitEvent, $source, $waitId, str_repeat('c', 64), RequestedDiary::PROVENANCE_AFTER_WAIT);
        self::assertTrue($wait['claimed']);
        $this->connection()->transactional(function () use ($wait): void {
            self::assertTrue(RequestedDiary::publishWaitDiary((int) $wait['id'], 'After waiting.'));
        });
        $repeat = $this->claim($waitEvent, $source, $waitId, str_repeat('d', 64), RequestedDiary::PROVENANCE_AFTER_SLEEP);
        self::assertSame(['claimed' => false, 'id' => null, 'reason' => 'repeat'], $repeat);

        $sleep = $this->claim($sleepEvent, $source, $sleepId, str_repeat('e', 64), RequestedDiary::PROVENANCE_AFTER_SLEEP);
        self::assertTrue($sleep['claimed']);
        $this->connection()->transactional(function () use ($sleep): void {
            self::assertTrue(RequestedDiary::publishWaitDiary((int) $sleep['id'], 'After sleeping.'));
        });
        self::assertSame('after_wait', $this->provenanceOf($waitId));
        self::assertSame('after_sleep', $this->provenanceOf($sleepId));

        $waits = RequestedDiary::readWaitEntries(self::PLAYTHROUGH, self::SESSION, $this->characterId, 20);
        $sleeps = RequestedDiary::readWaitEntries(
            self::PLAYTHROUGH, self::SESSION, $this->characterId, 20, RequestedDiary::PROVENANCE_AFTER_SLEEP
        );
        self::assertSame(['After waiting.'], array_column($waits, 'text'));
        self::assertSame(['After sleeping.'], array_column($sleeps, 'text'));

        $this->expectException(InvalidArgumentException::class);
        RequestedDiary::readWaitEntries(self::PLAYTHROUGH, self::SESSION, $this->characterId, 20, 'after_party');
    }

    /**
     * Returns the temporary connection.
     */
    private function connection(): Connection
    {
        if ($this->schema === null) {
            throw new LogicException('The test schema was not created.');
        }

        return $this->schema->connection;
    }

    /**
     * Inserts one event the diary row can point at and returns its id.
     */
    private function insertEvent(string $eventType): int
    {
        return (int) $this->connection()->fetchOne(
            'INSERT INTO core_context_event (playthrough_id, event_type, gamets, gametm, recorded_at, characters_present, party, '
            . 'payload, context_metadata, updated_at) VALUES (?, ?, 10, 1, NOW(), \'[]\'::jsonb, \'[]\'::jsonb, '
            . '\'{}\'::jsonb, \'{}\'::jsonb, NOW()) RETURNING id',
            [self::PLAYTHROUGH, $eventType]
        );
    }

    /**
     * Claims one diary inside a transaction and returns the claim result.
     *
     * @return array{claimed: bool, id: ?int, reason: ?string}
     */
    private function claim(int $eventId, int $sourceId, string $waitId, string $sourceDigest, string $provenance): array
    {
        return $this->connection()->transactional(fn (): array => RequestedDiary::claimWaitDiary([
            'playthrough_id' => self::PLAYTHROUGH,
            'character_id' => $this->characterId,
            'wait_id' => $waitId,
            'wait_event_id' => $eventId,
            'session_id' => self::SESSION,
            'consent_id' => self::PARTY_CONSENT,
            'destination_digest' => self::PARTY_DIGEST,
            'connector_id' => $this->connectorId,
            'source_digest' => $sourceDigest,
            'cooldown_seconds' => 0,
            'provenance' => $provenance,
        ], [['event_id' => $sourceId, 'gamets' => 10, 'gametm' => 1, 'text' => 'A line.']]));
    }

    /**
     * Returns the provenance stored for one skip.
     */
    private function provenanceOf(string $waitId): string
    {
        return (string) $this->connection()->fetchOne(
            'SELECT source FROM core_npc_diary WHERE playthrough_id = ? AND character_id = ? AND wait_id = ?',
            [self::PLAYTHROUGH, $this->characterId, $waitId]
        );
    }
}
