<?php

/**
 * Checks addressed NPC history notes: who they name, which playthrough they
 * belong to, how removal works, and which readers see them.
 */
declare(strict_types=1);

namespace Chim\Tests\Edit;

use Chim\Core\DbManager\Dao\PlayerDiaryDAO;
use Chim\Core\DbManager\Dao\RequestedDiaryDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\DialogueContextRequest;
use Chim\Managers\ContextManager\NpcHistoryEvent;
use Chim\Managers\ContextManager\NpcRecentHistory;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NpcHistoryEventTest extends TestCase
{
    private const ACTIVE = '0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b';
    private const OTHER = '1a2b3c4d-5e6f-4a1b-8c2d-3e4f5a6b7c8d';
    private const MISSING = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
    private const NOTE = 'Lydia remembers the quiet road to Whiterun.';
    private const ACTION = 'The player sheathed a weapon.';

    /**
     * The events tail, the body and the game input stay on the public shape.
     */
    public function testRouteBodyAndGameInputWithoutDatabase(): void
    {
        self::assertSame(['owner_id' => 12, 'event_id' => null], NpcHistoryEvent::parseTail('12/events'));
        self::assertSame(['owner_id' => 12, 'event_id' => 44], NpcHistoryEvent::parseTail('12/events/44'));
        self::assertNull(NpcHistoryEvent::parseTail('12'));
        self::assertNull(NpcHistoryEvent::parseTail('12/events/'));
        self::assertNull(NpcHistoryEvent::parseTail('12/events/44/extra'));
        self::assertNull(NpcHistoryEvent::parseTail('12/events/0'));
        self::assertNull(NpcHistoryEvent::parseTail('0/events'));

        self::assertSame(
            ['text' => '  (' . self::NOTE . ')  ', 'recipient_ids' => [4, 9]],
            NpcHistoryEvent::readRequest(['text' => '  (' . self::NOTE . ')  ', 'recipient_ids' => [4, 9, 4]])
        );
        self::assertSame([], NpcHistoryEvent::readRequest(['recipient_ids' => [], 'text' => 'Alone.'])['recipient_ids']);
        foreach ([
            ['text' => 'Hi.'],
            ['text' => 'Hi.', 'recipient_ids' => [], 'note' => 'no'],
            ['text' => '   ', 'recipient_ids' => []],
            ['text' => '(   )', 'recipient_ids' => []],
            ['text' => "a\0b", 'recipient_ids' => []],
            ['text' => str_repeat('a', 4001), 'recipient_ids' => []],
            ['text' => 'Hi.', 'recipient_ids' => ['4']],
            ['text' => 'Hi.', 'recipient_ids' => range(1, 13)],
        ] as $body) {
            try {
                NpcHistoryEvent::readRequest($body);
                self::fail('A malformed note must be refused.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }

        self::assertFalse(SameOriginRequest::check([], NpcHistoryEvent::MARKER));
        try {
            ContextEventInput::fromGameRequest([
                'type' => ContextEventInput::GAME_REQUEST_TYPE,
                'event_type' => ContextEventType::EditorEvent->value,
                'playthrough_id' => self::ACTIVE,
                'gamets' => 1,
                'gametm' => 0,
                'payload' => ['text' => self::NOTE],
            ]);
            self::fail('The game input must not accept an editor note.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('editor.event events are recorded by the NPC history editor.', $exception->getMessage());
        }
    }

    /**
     * A note stays on its playthrough and its named NPCs, leaves the prompt of
     * everyone else, and is removed one NPC at a time unless something still points at it.
     */
    public function testPlaythroughParticipantsRemovalAndReaders(): void
    {
        $schema = PostgresTestSchema::create();
        if ($schema === null) {
            self::markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        try {
            $db = $schema->connection;
            foreach ([self::ACTIVE => true, self::OTHER => false] as $id => $active) {
                $db->executeStatement(
                    'INSERT INTO core_playthrough (playthrough_id, active, created_at, updated_at) VALUES (:id, :active, NOW(), NOW())',
                    ['id' => $id, 'active' => $active],
                    ['active' => ParameterType::BOOLEAN]
                );
            }
            $npc = static fn (string $name): int => (int) $db->fetchOne(
                'INSERT INTO core_npc (canonical_name) VALUES (:name) RETURNING character_id',
                ['name' => $name]
            );
            $lydia = $npc('Lydia');
            $faendal = $npc('Faendal');
            $sven = $npc('Sven');
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $revision = (int) $db->fetchOne('SELECT control_revision FROM core_timeline_control WHERE control_id = 1');
            ContextEvent::record(self::ACTIVE, 'location', 4000, 0, null, [], null, [], ['text' => 'Riverwood.'], [], null, null, $now);
            $action = ContextEvent::record(
                self::ACTIVE,
                'player.action',
                5000,
                2,
                null,
                [['character_id' => $lydia, 'role' => 'witness']],
                null,
                [],
                ['text' => self::ACTION, 'action' => 'sheathe_weapon'],
                [],
                null,
                null,
                $now
            );

            $quiet = NpcHistoryEvent::create(self::OTHER, $lydia, self::NOTE, []);
            self::assertSame(409, $quiet['status']);
            self::assertSame('no_game_time', $quiet['body']['error']);
            self::assertSame(404, NpcHistoryEvent::create(self::MISSING, $lydia, self::NOTE, [])['status']);
            self::assertSame(404, NpcHistoryEvent::create(self::ACTIVE, $lydia, self::NOTE, [999999])['status']);
            self::assertSame(0, $this->editorCount($db));
            self::assertSame($revision, (int) $db->fetchOne('SELECT control_revision FROM core_timeline_control WHERE control_id = 1'));

            $created = NpcHistoryEvent::create(self::ACTIVE, $lydia, '  (' . self::NOTE . ')  ', [$faendal, $lydia]);
            self::assertSame(201, $created['status']);
            $eventId = $created['body']['item']['id'];
            self::assertSame(ContextEventType::EditorEvent->value, $created['body']['item']['event_type']);
            self::assertSame(self::NOTE, $created['body']['item']['text']);
            self::assertSame(2, $created['body']['item']['recipient_count']);
            self::assertSame(5000, $created['body']['item']['gamets']);
            self::assertSame(2, $created['body']['item']['gametm']);
            self::assertSame([
                ['character_id' => $lydia, 'name' => 'Lydia'],
                ['character_id' => $faendal, 'name' => 'Faendal'],
            ], $created['body']['recipients']);
            self::assertSame($revision, (int) $db->fetchOne('SELECT control_revision FROM core_timeline_control WHERE control_id = 1'));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM core_plugin_events'));

            $stored = $db->fetchAssociative('SELECT * FROM core_context_event WHERE id = :id', ['id' => $eventId]);
            self::assertIsArray($stored);
            self::assertSame(self::ACTIVE, $stored['playthrough_id']);
            self::assertSame(['text' => self::NOTE], $this->json($stored['payload']));
            self::assertSame(['source' => 'npc_editor'], $this->json($stored['context_metadata']));
            self::assertSame([], $this->json($stored['party']));
            self::assertNull($stored['location_id']);
            self::assertNull($stored['dialogue_status']);
            self::assertSame([
                ['character_id' => $lydia, 'role' => 'recipient'],
                ['character_id' => $faendal, 'role' => 'recipient'],
            ], array_map(static fn (array $actor): array => [
                'character_id' => $actor['character_id'], 'role' => $actor['role'],
            ], $this->json($stored['characters_present'])));

            $lydiaPage = NpcRecentHistory::page(self::ACTIVE, $lydia, 25, 0);
            $faendalPage = NpcRecentHistory::page(self::ACTIVE, $faendal, 25, 0);
            $svenPage = NpcRecentHistory::page(self::ACTIVE, $sven, 25, 0);
            $otherPage = NpcRecentHistory::page(self::OTHER, $lydia, 25, 0);
            self::assertSame([self::NOTE, self::ACTION], array_column($lydiaPage['items'], 'text'));
            self::assertSame(['id', 'event_type', 'gamets', 'gametm', 'recorded_at', 'text'], array_keys($lydiaPage['items'][1]));
            self::assertSame(2, $lydiaPage['items'][0]['recipient_count']);
            self::assertSame([self::NOTE], array_column($faendalPage['items'], 'text'));
            self::assertSame([], $svenPage['items']);
            self::assertSame([], $otherPage['items']);

            $manager = new ContextManager(RuntimeReferenceResolver::createDefault(), ContextManager::defaultNormalizers());
            $lines = static fn (?int $npc, bool $lasting = false): array => array_column($manager->recentHistory(
                new DialogueContextRequest(self::ACTIVE, 5000, 2, npcCharacterId: $npc, party: [$sven]),
                $lasting
            ), 'text');
            self::assertContains(self::NOTE, $lines($lydia));
            self::assertContains(self::ACTION, $lines($lydia));
            self::assertContains(self::NOTE, $lines($faendal));
            self::assertNotContains(self::NOTE, $lines($sven));
            self::assertNotContains(self::NOTE, $lines(null));
            self::assertNotContains(self::NOTE, $lines($lydia, true));
            self::assertContains(self::ACTION, $lines($lydia, true));
            (new ConfigManager())->set(ConfigManager::CONTEXT_INCLUDE_EDITOR_EVENT, false);
            self::assertNotContains(self::NOTE, $lines($lydia));
            (new ConfigManager())->set(ConfigManager::CONTEXT_INCLUDE_EDITOR_EVENT, true);

            $summarized = $db->fetchFirstColumn(
                'SELECT id FROM core_context_event WHERE playthrough_id = :playthrough AND event_type NOT IN (:types)',
                [
                    'playthrough' => self::ACTIVE,
                    'types' => array_map(static fn (ContextEventType $type): string => $type->value, ContextEventType::NEVER_SUMMARIZED),
                ],
                ['types' => ArrayParameterType::STRING]
            );
            self::assertNotContains($eventId, array_map('intval', $summarized));
            $diaryIds = array_column(RequestedDiaryDAO::readSources(self::ACTIVE, $lydia), 'event_id');
            $playerDiaryIds = array_column(PlayerDiaryDAO::readSources(self::ACTIVE), 'event_id');
            self::assertNotContains($eventId, $diaryIds);
            self::assertNotContains($eventId, $playerDiaryIds);

            try {
                $manager->record(ContextEventInput::fromArray([
                    'playthrough_id' => self::ACTIVE,
                    'event_type' => ContextEventType::EditorEvent->value,
                    'gamets' => 5000,
                    'gametm' => 2,
                    'payload' => ['text' => 'From the game.'],
                    'characters_present' => [['character_id' => $lydia, 'role' => 'recipient']],
                ]));
                self::fail('The ordinary recorder must not store an editor note.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Events of type editor.event are not supported.', $exception->getMessage());
            }
            self::assertSame(1, $this->editorCount($db));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM core_plugin_events'));

            self::assertSame(404, NpcHistoryEvent::remove(self::ACTIVE, $lydia, (int) $action->getId())['status']);
            self::assertNotNull(ContextEvent::find((int) $action->getId()));
            self::assertSame(404, NpcHistoryEvent::remove(self::OTHER, $lydia, $eventId)['status']);
            self::assertSame(404, NpcHistoryEvent::remove(self::ACTIVE, $sven, $eventId)['status']);

            $first = NpcHistoryEvent::remove(self::ACTIVE, $lydia, $eventId);
            self::assertSame(['removed' => 'recipient', 'remaining' => 1], $first['body']);
            $afterLydia = array_column(NpcRecentHistory::page(self::ACTIVE, $lydia, 25, 0)['items'], 'text');
            self::assertSame([self::ACTION], $afterLydia);
            self::assertNotContains(self::NOTE, $lines($lydia));
            $faendalAfter = NpcRecentHistory::page(self::ACTIVE, $faendal, 25, 0)['items'];
            self::assertSame(self::NOTE, $faendalAfter[0]['text']);
            self::assertSame(1, $faendalAfter[0]['recipient_count']);
            self::assertContains(self::NOTE, $lines($faendal));

            $db->executeStatement(
                'INSERT INTO core_memory (playthrough_id, gamets, gametm, from_gamets, source_type, source_key, '
                . 'source_id_from, episode, character_ids, text, tags, emotion, importance, memory_type, created_at) '
                . 'VALUES (:playthrough, 5000, 2, 5000, :source, :key, :event, 1, CAST(:characters AS jsonb), '
                . ':text, \'\', \'\', 0.5, \'experience\', NOW())',
                [
                    'playthrough' => self::ACTIVE,
                    'source' => 'context',
                    'key' => 'editor-guard',
                    'event' => $eventId,
                    'characters' => '[]',
                    'text' => 'A memory must not be orphaned.',
                ],
                ['event' => ParameterType::INTEGER]
            );
            $guarded = NpcHistoryEvent::remove(self::ACTIVE, $faendal, $eventId);
            self::assertSame(409, $guarded['status']);
            self::assertSame('referenced', $guarded['body']['error']);
            self::assertSame(self::NOTE, NpcRecentHistory::page(self::ACTIVE, $faendal, 25, 0)['items'][0]['text']);
            $db->executeStatement('DELETE FROM core_memory WHERE source_key = :key', ['key' => 'editor-guard']);

            $last = NpcHistoryEvent::remove(self::ACTIVE, $faendal, $eventId);
            self::assertSame(['removed' => 'event', 'remaining' => 0], $last['body']);
            self::assertSame([], array_column(NpcRecentHistory::page(self::ACTIVE, $faendal, 25, 0)['items'], 'text'));
            self::assertNull(ContextEvent::find($eventId));
            self::assertNotNull(ContextEvent::find((int) $action->getId()));
            self::assertSame(404, NpcHistoryEvent::remove(self::ACTIVE, $faendal, $eventId)['status']);
        } finally {
            $schema->drop();
        }
    }

    /**
     * Counts editor notes, so a refused write can be seen to have stored nothing.
     */
    private function editorCount(Connection $connection): int
    {
        return (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM core_context_event WHERE event_type = :type',
            ['type' => ContextEventType::EditorEvent->value]
        );
    }

    /**
     * Returns a JSON column as an array.
     *
     * @return array<mixed>
     */
    private function json(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return is_array($value) ? $value : [];
    }
}
