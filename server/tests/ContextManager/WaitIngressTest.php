<?php

/**
 * Tests the identified time-skip diary list against a disposable PostgreSQL schema.
 *
 * The schema is the one PostgresTestSchema creates and drops. The wait-diary job
 * table is created here because that helper does not run its migration; no author
 * table is created, and these tests never call a provider.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\SmartWaitScene;
use Chim\Managers\Diary\WaitIngress;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class WaitIngressTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const SESSION = '0a1b2c3d-1111-4222-8333-444455556666';
    private const PLAYER_RID = '00000014';
    private const LYDIA_RID = '000A2C94';
    private const FAENDAL_RID = '0001A694';
    private const CAMILLA_RID = '00013BAB';
    private const REQUEST = '6c1f9d3e-2b4a-4c8d-9e0f-000000000001';
    private const OTHER_REQUEST = '6c1f9d3e-2b4a-4c8d-9e0f-000000000002';

    private ?PostgresTestSchema $schema = null;
    private ContextManager $manager;

    /**
     * The released schema includes the wait-diary job table.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        Playthrough::recordSave(self::PLAYTHROUGH, 1000, 5, self::SESSION);
        $this->manager = ContextManager::createDefault();
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * A skip without diary_nearby still replays by the old digest, and an explicit empty list is a different delivery.
     */
    public function testAbsentNearbyListKeepsTheLegacyDigestAndReplays(): void
    {
        $ingress = new WaitIngress($this->manager);
        $event = $this->skip(self::REQUEST);

        $first = $ingress->record($event, true);
        $this->assertInstanceOf(ContextEvent::class, $first);
        $this->assertSame($this->legacyDigest('wait'), $first->getContextMetadata()['wait_delivery_digest']);
        $this->assertArrayNotHasKey(WaitIngress::DIARY_NEARBY_METADATA, $first->getContextMetadata());
        $this->assertSame(1, $this->jobCount((int) $first->getId()));

        $replay = $ingress->record($event, true);
        $this->assertInstanceOf(ContextEvent::class, $replay);
        $this->assertSame($first->getId(), $replay->getId());
        $this->assertSame(1, $this->skipCount());
        $this->assertSame(1, $this->jobCount((int) $first->getId()));

        $this->assertSame(WaitIngress::REQUEST_ID_CONFLICT, $ingress->record($this->skip(self::REQUEST, ['diary_nearby' => []]), true));
        $empty = $ingress->record($this->skip(self::OTHER_REQUEST, ['diary_nearby' => []]), true);
        $this->assertInstanceOf(ContextEvent::class, $empty);
        $this->assertSame([], $empty->getContextMetadata()[WaitIngress::DIARY_NEARBY_METADATA]);
        $this->assertSame($this->nearbyDigest('wait', '[]'), $empty->getContextMetadata()['wait_delivery_digest']);
        $this->assertNotSame($first->getContextMetadata()['wait_delivery_digest'], $empty->getContextMetadata()['wait_delivery_digest']);
        $this->assertSame(0, $this->authorTableCount());
    }

    /**
     * The same nearby list replays, including on a finished sleep; a different list for that request id is refused.
     */
    public function testNearbyListReplaysAndAChangedListConflicts(): void
    {
        $ingress = new WaitIngress($this->manager);
        $nearby = [['rid' => '0x1A694'], ['rid' => self::CAMILLA_RID]];
        $event = $this->skip(self::REQUEST, ['diary_nearby' => $nearby], ['cause' => 'sleep', 'hours' => 2, 'interrupted' => false]);
        $canonical = [['rid' => self::FAENDAL_RID], ['rid' => self::CAMILLA_RID]];

        $first = $ingress->record($event, true);
        $this->assertInstanceOf(ContextEvent::class, $first);
        $this->assertSame($canonical, $first->getContextMetadata()[WaitIngress::DIARY_NEARBY_METADATA]);
        $this->assertSame($this->nearbyDigest('sleep', '[{"rid":"0001A694"},{"rid":"00013BAB"}]'), $first->getContextMetadata()['wait_delivery_digest']);
        $this->assertSame(1, $this->jobCount((int) $first->getId()));

        $replay = $ingress->record($event, true);
        $this->assertInstanceOf(ContextEvent::class, $replay);
        $this->assertSame($first->getId(), $replay->getId());
        $this->assertSame(WaitIngress::REQUEST_ID_CONFLICT, $ingress->record(
            $this->skip(self::REQUEST, ['diary_nearby' => [['rid' => self::FAENDAL_RID]]], ['cause' => 'sleep', 'hours' => 2, 'interrupted' => false]),
            true
        ));
        $this->assertSame(1, $this->skipCount());
        $this->assertSame($canonical, ContextEvent::find((int) $first->getId())->getContextMetadata()[WaitIngress::DIARY_NEARBY_METADATA]);

        $hidden = $ingress->record($this->skip(self::OTHER_REQUEST, ['diary_nearby' => $nearby], ['cause' => 'sleep', 'hours' => 2, 'interrupted' => false]), false);
        $this->assertInstanceOf(ContextEvent::class, $hidden);
        $this->assertArrayNotHasKey(WaitIngress::DIARY_NEARBY_METADATA, $hidden->getContextMetadata());
        $this->assertSame($first->getContextMetadata()['wait_delivery_digest'], $hidden->getContextMetadata()['wait_delivery_digest']);
        $this->assertSame(0, $this->jobCount((int) $hidden->getId()));
        $again = $ingress->record($this->skip(self::OTHER_REQUEST, ['diary_nearby' => $nearby], ['cause' => 'sleep', 'hours' => 2, 'interrupted' => false]), true);
        $this->assertInstanceOf(ContextEvent::class, $again);
        $this->assertSame($hidden->getId(), $again->getId());
        $this->assertArrayNotHasKey(WaitIngress::DIARY_NEARBY_METADATA, $again->getContextMetadata());
        $this->assertSame(0, $this->authorTableCount());
    }

    /**
     * People named only in diary_nearby stay out of the audience and the party.
     */
    public function testNearbyObserversAreNotAddedToTheAudience(): void
    {
        $ingress = new WaitIngress($this->manager);
        $plain = $ingress->record($this->skip(self::REQUEST), true);
        $withNearby = $ingress->record($this->skip(self::OTHER_REQUEST, [
            'diary_nearby' => [['rid' => self::FAENDAL_RID], ['rid' => 'ff0000c1']],
        ]), true);
        $this->assertInstanceOf(ContextEvent::class, $plain);
        $this->assertInstanceOf(ContextEvent::class, $withNearby);

        $this->assertSame($plain->getCharactersPresent(), $withNearby->getCharactersPresent());
        $this->assertSame($plain->getParty(), $withNearby->getParty());
        $this->assertSame($plain->getPayload(), $withNearby->getPayload());
        $stored = json_encode([
            $withNearby->getCharactersPresent(),
            $withNearby->getParty(),
            $withNearby->getPayload(),
            $withNearby->getContextMetadata()['unresolved_references'] ?? [],
        ], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::FAENDAL_RID, $stored);
        $this->assertStringNotContainsString('FF0000C1', $stored);
        $this->assertSame(
            [['rid' => self::FAENDAL_RID], ['rid' => 'FF0000C1']],
            $withNearby->getContextMetadata()[WaitIngress::DIARY_NEARBY_METADATA]
        );
    }

    /**
     * A malformed nearby list, or a list on a skip that did not finish, is stored nowhere.
     */
    public function testMalformedAndUnfinishedNearbyListsAreRefused(): void
    {
        $ingress = new WaitIngress($this->manager);
        $one = [['rid' => self::FAENDAL_RID]];
        $refused = [
            'not a list' => ['diary_nearby' => ['rid' => self::FAENDAL_RID]],
            'null' => ['diary_nearby' => null],
            'bare rid' => ['diary_nearby' => [self::FAENDAL_RID]],
            'extra key' => ['diary_nearby' => [['rid' => self::FAENDAL_RID, 'role' => 'witness']]],
            'missing rid' => ['diary_nearby' => [[]]],
            'bad rid' => ['diary_nearby' => [['rid' => 'not-an-id']]],
            'duplicate' => ['diary_nearby' => [['rid' => '0x14'], ['rid' => self::PLAYER_RID]]],
            'too many' => ['diary_nearby' => array_map(static fn (int $index): array => ['rid' => sprintf('%08X', $index)], range(1, 25))],
            'other field' => ['note' => 'nearby'],
        ];
        foreach ($refused as $case => $extra) {
            try {
                $ingress->record($this->skip(self::REQUEST, $extra), true);
                $this->fail("The time skip with {$case} was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $unfinished = [
            'interrupted' => ['cause' => 'wait', 'hours' => 2, 'interrupted' => true],
            'no time' => ['cause' => 'sleep', 'hours' => 0, 'interrupted' => false],
            'not marked finished' => ['cause' => 'wait', 'hours' => 2],
        ];
        foreach ($unfinished as $case => $payload) {
            try {
                $ingress->record($this->skip(self::REQUEST, ['diary_nearby' => []], $payload), true);
                $this->fail("The unfinished time skip with {$case} was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, $this->skipCount());
        $this->assertSame(0, $this->jobCount(null));

        $withoutList = $ingress->record($this->skip(self::REQUEST, [], ['cause' => 'wait', 'hours' => 0, 'interrupted' => false]), true);
        $this->assertInstanceOf(ContextEvent::class, $withoutList);
        $this->assertArrayNotHasKey(WaitIngress::DIARY_NEARBY_METADATA, $withoutList->getContextMetadata());
        $this->assertSame(0, $this->jobCount((int) $withoutList->getId()));

        $full = [];
        for ($index = 1; $index <= 24; ++$index) {
            $full[] = ['rid' => sprintf('%08X', $index)];
        }
        $accepted = $ingress->record($this->skip(self::OTHER_REQUEST, ['diary_nearby' => $full]), true);
        $this->assertInstanceOf(ContextEvent::class, $accepted);
        $this->assertCount(24, $accepted->getContextMetadata()[WaitIngress::DIARY_NEARBY_METADATA]);
        try {
            $ingress->record($this->skip('6c1f9d3e-2b4a-4c8d-9e0f-000000000003', [
                'diary_nearby' => array_merge($full, [['rid' => '00000019']]),
            ]), true);
            $this->fail('A list of 25 runtime IDs was accepted.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(2, $this->skipCount());
    }

    /**
     * A Smart Wait scene is kept with its finished wait for any caller and binds the delivery; anywhere else, or malformed,
     * it is dropped and the skip is still recorded with its nearby list.
     */
    public function testSmartWaitSceneIsKeptOnlyWithAFinishedWait(): void
    {
        $ingress = new WaitIngress($this->manager);
        $scene = ['smart_wait' => ['text' => "  Lydia sharpens her sword\n by the fire.  "]];

        $first = $ingress->record($this->skip(self::REQUEST, $scene), true);
        $this->assertInstanceOf(ContextEvent::class, $first);
        $this->assertSame('Lydia sharpens her sword by the fire.', $first->getContextMetadata()[SmartWaitScene::METADATA]);
        $this->assertNotSame($this->legacyDigest('wait'), $first->getContextMetadata()['wait_delivery_digest']);
        $this->assertSame($first->getId(), $ingress->record($this->skip(self::REQUEST, $scene), true)->getId());
        $this->assertSame(WaitIngress::REQUEST_ID_CONFLICT, $ingress->record($this->skip(self::REQUEST), true));
        $this->assertSame(WaitIngress::REQUEST_ID_CONFLICT,
            $ingress->record($this->skip(self::REQUEST, ['smart_wait' => ['text' => 'Something else.']]), true));

        // A remote-hosted server keeps it too, so the narrator can tell of it; diary_nearby stays local-only.
        $remote = $ingress->record($this->skip(self::OTHER_REQUEST, $scene), false);
        $this->assertInstanceOf(ContextEvent::class, $remote);
        $this->assertSame('Lydia sharpens her sword by the fire.', $remote->getContextMetadata()[SmartWaitScene::METADATA]);

        $dropped = [
            'sleep' => [$scene, ['cause' => 'sleep', 'hours' => 8, 'interrupted' => false]],
            'empty text' => [['smart_wait' => ['text' => '   ']], null],
            'not text' => [['smart_wait' => ['text' => 5]], null],
            'extra key' => [['smart_wait' => ['text' => 'A scene.', 'hours' => 2]], null],
            'bare text' => [['smart_wait' => 'A scene.'], null],
            'too long' => [['smart_wait' => ['text' => str_repeat('a', SmartWaitScene::MAX_TEXT_BYTES + 1)]], null],
            'C1 control' => [['smart_wait' => ['text' => "A scene\u{0081}here."]], null],
        ];
        $index = 16;
        foreach ($dropped as $case => [$extra, $payload]) {
            $request = sprintf('6c1f9d3e-2b4a-4c8d-9e0f-0000000000%02x', $index++);
            $stored = $ingress->record($this->skip($request, $extra + ['diary_nearby' => [['rid' => self::FAENDAL_RID]]], $payload), true);
            $this->assertInstanceOf(ContextEvent::class, $stored, "The skip with a Smart Wait {$case} was refused.");
            $this->assertArrayNotHasKey(SmartWaitScene::METADATA, $stored->getContextMetadata(), "The Smart Wait {$case} was kept.");
            $this->assertSame([['rid' => self::FAENDAL_RID]], $stored->getContextMetadata()[WaitIngress::DIARY_NEARBY_METADATA]);
        }
        // An interrupted or zero-length wait is recorded too; its scene, like its nearby list, has no finished wait to go with.
        foreach ([['cause' => 'wait', 'hours' => 2, 'interrupted' => true], ['cause' => 'wait', 'hours' => 0, 'interrupted' => false]] as $payload) {
            $request = sprintf('6c1f9d3e-2b4a-4c8d-9e0f-0000000000%02x', $index++);
            $stored = $ingress->record($this->skip($request, $scene, $payload), true);
            $this->assertInstanceOf(ContextEvent::class, $stored);
            $this->assertArrayNotHasKey(SmartWaitScene::METADATA, $stored->getContextMetadata());
        }
        $this->assertSame(2 + count($dropped) + 2, $this->skipCount());
    }

    /**
     * The narrator reads a Smart Wait only from the stored, finished wait of this load: its hours, its kept description and the party.
     */
    public function testSmartWaitIsAdmittedOnlyFromTheStoredWaitOfThisLoad(): void
    {
        // Lydia is a known NPC of the loaded Skyrim.esm, so the party the wait stores names her.
        (new LoadOrderSynchronizer())->synchronize([['name' => 'Skyrim.esm', 'compile_index' => 0]], new DateTimeImmutable('2026-12-01T00:00:00Z'));
        Npc::registerActor(0, 'Lydia', 'skyrim.esm', self::LYDIA_RID, null, null, null, null, null);
        $ingress = new WaitIngress($this->manager);
        $wait = $ingress->record($this->skip(self::REQUEST, ['smart_wait' => ['text' => 'Lydia sharpens her sword.']]), true);
        $plain = $ingress->record($this->skip(self::OTHER_REQUEST), true);
        $this->assertInstanceOf(ContextEvent::class, $wait);
        $this->assertInstanceOf(ContextEvent::class, $plain);
        // The description stays out of the payload, so no history line or NPC prompt shows it.
        $this->assertStringNotContainsString('sharpens', json_encode($wait->getPayload(), JSON_THROW_ON_ERROR));

        $this->assertSame(
            ['duration' => '2 hours', 'player_description' => 'Lydia sharpens her sword.', 'people_nearby' => ['Lydia']],
            SmartWaitScene::admit(self::PLAYTHROUGH, self::SESSION, self::REQUEST)
        );
        $refused = [
            'another load' => ['0a1b2c3d-1111-4222-8333-444455556667', self::REQUEST],
            'no description' => [self::SESSION, self::OTHER_REQUEST],
            'unknown wait' => [self::SESSION, '6c1f9d3e-2b4a-4c8d-9e0f-00000000000f'],
        ];
        foreach ($refused as $case => [$session, $request]) {
            try {
                SmartWaitScene::admit(self::PLAYTHROUGH, $session, $request);
                $this->fail("The Smart Wait with {$case} was admitted.");
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(self::REQUEST, SmartWaitScene::narratorRequest(['request_id' => self::REQUEST]));
        foreach ([null, 'x', ['request_id' => strtoupper(self::REQUEST)], ['request_id' => self::REQUEST, 'text' => 'x'], [self::REQUEST]] as $field) {
            try {
                SmartWaitScene::narratorRequest($field);
                $this->fail('A malformed smart_wait narrator request was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Builds one identified skip. The payload replaces the finished wait when another ending is under test.
     *
     * @param array<string, mixed> $extra
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function skip(string $requestId, array $extra = [], ?array $payload = null): array
    {
        $event = [
            'type' => 'context.event',
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'event_type' => 'time.skip',
            'gamets' => 2000,
            'gametm' => 1,
            'request_id' => $requestId,
            'payload' => $payload ?? ['cause' => 'wait', 'hours' => 2, 'interrupted' => false],
            'characters_present' => [['rid' => self::PLAYER_RID, 'role' => 'actor']],
            'party' => [['rid' => self::LYDIA_RID]],
        ];

        return $extra + $event;
    }

    /**
     * Returns the digest of this skip as it was hashed before diary_nearby existed.
     */
    private function legacyDigest(string $cause): string
    {
        return hash('sha256', $this->legacyJson($cause));
    }

    /**
     * Returns the digest of this skip with the canonical nearby list bound on as the seventh value.
     */
    private function nearbyDigest(string $cause, string $listJson): string
    {
        return hash('sha256', substr($this->legacyJson($cause), 0, -1) . ',' . $listJson . ']');
    }

    /**
     * Returns the exact JSON hashed for a finished skip that has no diary_nearby field.
     */
    private function legacyJson(string $cause): string
    {
        return '["' . self::SESSION . '",2000,1,[{"rid":"00000014","character_id":null,"role":"actor"}],'
            . '[{"rid":"000A2C94","character_id":null}],{"cause":"' . $cause . '","hours":2,"interrupted":false}]';
    }

    /**
     * Counts stored time skips.
     */
    private function skipCount(): int
    {
        return (int) $this->schema->connection->fetchOne("SELECT COUNT(*) FROM core_context_event WHERE event_type = 'time.skip'");
    }

    /**
     * Counts queued wait-diary jobs, or those of one wait.
     */
    private function jobCount(?int $eventId): int
    {
        return (int) $this->schema->connection->fetchOne(
            'SELECT COUNT(*) FROM core_wait_diary_job' . ($eventId === null ? '' : ' WHERE wait_event_id = ' . $eventId)
        );
    }

    /**
     * Counts the NPC diary rows in this temporary schema; ingestion only queues a job and must not write one.
     */
    private function authorTableCount(): int
    {
        return (int) $this->schema->connection->fetchOne('SELECT COUNT(*) FROM core_npc_diary');
    }
}
