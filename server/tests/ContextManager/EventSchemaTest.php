<?php

/**
 * Tests the event type registry, short-lived events and the event monitor's statuses, against PostgreSQL.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\DialogueContextRequest;
use Chim\Managers\ContextManager\EventMonitor;
use Chim\Managers\ContextManager\EventTypeDefinition;
use Chim\Managers\ContextManager\EventTypeRegistry;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EventSchemaTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const LYDIA_RID = '000A2C94';
    private const HOUR = 416667;
    private const OMEN = 'plugin.omens.omen_seen';

    private ?PostgresTestSchema $schema = null;
    private ContextManager $manager;
    private int $lydia;

    /**
     * Creates fresh tables with Skyrim.esm loaded and Lydia registered, or skips without PostgreSQL.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        (new LoadOrderSynchronizer())->synchronize(
            [['name' => 'Skyrim.esm', 'compile_index' => 0]],
            new DateTimeImmutable('2026-11-20 10:00:00')
        );
        $this->lydia = Npc::registerActor(0, 'Lydia', 'skyrim.esm', self::LYDIA_RID, null, null, null, null, null)['character_id'];
        $this->manager = new ContextManager(RuntimeReferenceResolver::createDefault(), ContextManager::defaultNormalizers(), eventTypes: $this->registry(true));
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * Every core type is described once, in the enum's order, from what its normalizer and the selection lists say.
     */
    public function testRegistryDescribesEveryCoreType(): void
    {
        $registry = new EventTypeRegistry(ContextManager::defaultNormalizers());
        $types = $registry->all();

        self::assertSame(array_map(static fn (ContextEventType $type): string => $type->value, ContextEventType::cases()), array_keys($types));
        self::assertSame($registry->toArray(), (new EventTypeRegistry(ContextManager::defaultNormalizers()))->toArray());
        self::assertSame(['text'], self::requiredFields($types['dialogue']));
        self::assertSame(['speaker'], $types['ambient_dialogue']->roles);
        self::assertSame(['action'], self::requiredFields($types['npc.action']));
        self::assertSame(['actor'], $types['npc.action']->roles);
        self::assertSame([], $types['player.action']->roles);
        self::assertSame([], self::requiredFields($types['location']));
        self::assertSame(['cause', 'hours'], self::requiredFields($types['time.skip']));
        self::assertSame(EventTypeDefinition::VISIBLE_PRESENT, $types['dialogue']->visibleTo);
        self::assertSame(EventTypeDefinition::VISIBLE_PRESENT_OR_PARTY, $types['book.read']->visibleTo);
        self::assertSame(EventTypeDefinition::VISIBLE_EVERYONE, $types['time.skip']->visibleTo);
        self::assertSame(EventTypeDefinition::VISIBLE_OWN_NPC, $types['bgl.thought']->visibleTo);
        self::assertSame(EventTypeDefinition::VISIBLE_NEVER, $types['memory.recall']->visibleTo);
        self::assertSame(EventTypeDefinition::VISIBLE_PRESENT_OR_PARTY, $types['quest.objective_displayed']->visibleTo);
        self::assertSame(EventTypeDefinition::VISIBLE_NEVER, $types['quest.journal']->visibleTo);
        self::assertSame(['plugin', 'baseid', 'objective_index', 'instance_id'], self::requiredFields($types['quest.objective_displayed']));
        self::assertSame(ConfigManager::CONTEXT_INCLUDE_AMBIENT_DIALOGUE, $types['ambient_dialogue']->includeSwitch);
        self::assertSame(ConfigManager::CONTEXT_INCLUDE_TIME_SKIP, $types['time.skip']->includeSwitch);
        self::assertNull($types['dialogue']->includeSwitch);
        foreach ($types as $type) {
            self::assertNotSame('', $type->description);
            self::assertNull($type->lifetimeHours);
        }
        self::assertSame(
            ['name', 'description', 'source', 'plugin_id', 'recorded_by', 'stored', 'fields', 'roles', 'visible_to', 'include_switch', 'included', 'lifetime_hours', 'text_template'],
            array_keys($registry->toArray()[0])
        );
    }

    /**
     * Every core type is accepted and refused exactly as before: the same events pass, with the same messages.
     */
    public function testCoreTypesValidateAsBefore(): void
    {
        $player = [['rid' => '00000014', 'role' => 'actor']];
        $lydia = [['rid' => self::LYDIA_RID, 'role' => 'speaker']];
        $accepted = [
            ['ambient_dialogue', ['characters_present' => $lydia, 'payload' => ['text' => 'Hm.']]],
            ['menu_dialogue', ['characters_present' => $lydia, 'payload' => ['text' => 'Yes, my Thane.']]],
            ['npc.action', ['characters_present' => [['rid' => self::LYDIA_RID, 'role' => 'actor']], 'payload' => ['action' => 'draw_weapon']]],
            ['player.action', ['payload' => ['action' => 'sneak']]],
            ['location', ['payload' => []]],
            ['time.skip', ['characters_present' => $player, 'payload' => ['cause' => 'wait', 'hours' => 2]]],
        ];
        foreach ($accepted as [$type, $fields]) {
            $event = $this->record($type, 1000, 0, $fields);
            self::assertSame($type, $event->getEventType());
            // Drawing a weapon is an idle action, which leaves prompts after one game hour (416,667 gamets).
            self::assertSame($type === 'npc.action' ? 1000 + 416667 : null, $event->getExpiresGamets());
        }

        $refused = [
            'A ambient_dialogue event needs payload.text as non-empty text.' => ['ambient_dialogue', ['characters_present' => $lydia]],
            'A menu_dialogue event needs a character with the role speaker.' => ['menu_dialogue', ['payload' => ['text' => 'Hi.']]],
            'A npc.action event needs payload.action as non-empty text.' => ['npc.action', ['characters_present' => $player]],
            'A npc.action event needs a character with the role actor.' => ['npc.action', ['payload' => ['action' => 'jump']]],
            'A player.action event needs payload.action as non-empty text.' => ['player.action', []],
            'A dialogue event needs a chain_id.' => ['dialogue', ['characters_present' => $lydia, 'payload' => ['text' => 'Hi.']]],
            'A time.skip event needs payload.cause as one of: wait, sleep.' => ['time.skip', ['payload' => ['hours' => 1]]],
            'Events of type memory.recall are not supported.' => ['memory.recall', ['payload' => ['text' => 'x']]],
            'The payload.name field must be a non-empty string.' => ['location', ['payload' => ['name' => '']]],
            'The payload.location_rid field must be a FormID.' => ['location', ['payload' => ['location_rid' => 'not-hex']]],
            'The payload.interior field must be true or false.' => ['location', ['payload' => ['interior' => 'yes']]],
            'The payload.weather field must be one of: clear, cloudy, rain, snow.' => ['location', ['payload' => ['weather' => 'fog']]],
            'The lifetime_hours field must be a number above 0 and at most 744.' => ['player.action', ['payload' => ['action' => 'sneak'], 'lifetime_hours' => -1]],
        ];
        foreach ($refused as $message => [$type, $fields]) {
            try {
                $this->record($type, 1000, 0, $fields);
                self::fail("The {$type} event should have been refused.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }

        // What only the game's endpoint refuses, with the same messages as before.
        $fromGame = [
            'dialogue events are recorded by the server; send ambient_dialogue for game-authored lines.' => ['event_type' => 'dialogue'],
            'book.read events are recorded by the server; send the book to books/read.' => ['event_type' => 'book.read'],
            'location_id is set by the server; send the location in the payload.' => ['event_type' => 'location', 'location_id' => 3],
            'The lifetime_hours field must be a number above 0 and at most 744.' => ['event_type' => 'player.action', 'payload' => ['action' => 'sneak'], 'lifetime_hours' => 745],
        ];
        foreach ($fromGame as $message => $fields) {
            try {
                ContextEventInput::fromGameRequest(array_merge([
                    'type' => ContextEventInput::GAME_REQUEST_TYPE,
                    'playthrough_id' => self::PLAYTHROUGH,
                    'gamets' => 1000,
                    'gametm' => 0,
                ], $fields), $this->registry(true));
                self::fail("The {$fields['event_type']} event should have been refused.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }
    }

    /**
     * A short-lived event leaves the history once its lifetime ends, comes back at an earlier game time, and never reaches memory.
     */
    public function testExpiredEventsAreNotSelected(): void
    {
        $start = 100 * self::HOUR;
        $short = $this->record('player.action', $start, 0, [
            'characters_present' => [['rid' => '00000014', 'role' => 'actor'], ['rid' => self::LYDIA_RID, 'role' => 'witness']],
            'payload' => ['action' => 'light_torch'],
            'lifetime_hours' => 2,
        ]);
        $lasting = $this->record('player.action', $start, 1, [
            'characters_present' => [['rid' => '00000014', 'role' => 'actor'], ['rid' => self::LYDIA_RID, 'role' => 'witness']],
            'payload' => ['action' => 'sneak'],
        ]);
        self::assertSame($start + 2 * self::HOUR, $short->getExpiresGamets());

        $history = fn (int $gamets): array => array_column($this->manager->recentHistory(
            new DialogueContextRequest(self::PLAYTHROUGH, $gamets, 0, npcCharacterId: $this->lydia)
        ), 'event_id');

        self::assertSame([$short->getId(), $lasting->getId()], $history($start + self::HOUR));
        self::assertSame([$lasting->getId()], $history($start + 2 * self::HOUR));
        self::assertSame([$lasting->getId()], $history($start + 50 * self::HOUR));
        // The memory worker reads only events that never expire.
        self::assertSame([$lasting->getId()], array_map(
            static fn (ContextEvent $event): ?int => $event->getId(),
            ContextEvent::findHappenedAfter(self::PLAYTHROUGH, 0, 0, 0, 10)
        ));
    }

    /**
     * Loading a save still deletes every later event, expired or not, and cleanup keeps expired events a load can still need.
     */
    public function testExpiryNeverChangesRollbackAndCleanupWaitsForSaves(): void
    {
        $witness = [
            'characters_present' => [['rid' => '00000014', 'role' => 'actor'], ['rid' => self::LYDIA_RID, 'role' => 'witness']],
            'payload' => ['action' => 'light_torch'],
            'lifetime_hours' => 1,
        ];
        $early = $this->record('player.action', 10 * self::HOUR, 0, $witness);

        // No save point yet: nothing can be known to be safe, so nothing is deleted.
        self::assertSame(0, ContextEvent::purgeExpired());

        // The only save point is before the early event expired: a load there could still need it.
        // A save discards what came after it, so the later event is recorded after the save.
        Playthrough::recordSave(self::PLAYTHROUGH, 10 * self::HOUR + 1, 5);
        $late = $this->record('player.action', 30 * self::HOUR, 0, $witness);
        self::assertSame(0, ContextEvent::purgeExpired());

        $result = Playthrough::restoreLoad(self::PLAYTHROUGH, 20 * self::HOUR);
        self::assertSame(1, $result['events_discarded']);
        self::assertNull(ContextEvent::find((int) $late->getId()));
        self::assertNotNull(ContextEvent::find((int) $early->getId()));

        // Even when every kept save point is past its expiry, the early event stays:
        // a load may name an earlier save the server never recorded.
        $this->schema->connection->executeStatement('DELETE FROM core_save_point');
        Playthrough::recordSave(self::PLAYTHROUGH, 12 * self::HOUR, 5);
        self::assertSame(0, ContextEvent::purgeExpired());
        self::assertNotNull(ContextEvent::find((int) $early->getId()));

        // Loading that unknown earlier save, before the expiry, shows the event live again.
        $result = Playthrough::restoreLoad(self::PLAYTHROUGH, 10 * self::HOUR + intdiv(self::HOUR, 2));
        self::assertFalse($result['known_point']);
        self::assertSame(0, $result['events_discarded']);
        self::assertSame([$early->getId()], array_column($this->manager->recentHistory(
            new DialogueContextRequest(self::PLAYTHROUGH, 10 * self::HOUR + intdiv(self::HOUR, 2), 0, npcCharacterId: $this->lydia)
        ), 'event_id'));
    }

    /**
     * A plugin event is stored with its type's lifetime, reaches the NPCs present, and leaves prompts when switched off.
     */
    public function testPluginEventsAreStoredAndSelected(): void
    {
        $event = $this->record(self::OMEN, 1000, 0, [
            'characters_present' => [['rid' => '00000014', 'role' => 'witness'], ['rid' => self::LYDIA_RID, 'role' => 'witness']],
            'payload' => ['text' => 'A comet crossed the sky.', 'omen' => 'comet'],
        ]);
        self::assertSame(self::OMEN, $event->getEventType());
        self::assertSame('A comet crossed the sky.', $event->getPayload()['text']);
        self::assertSame(1000 + 6 * self::HOUR, $event->getExpiresGamets());

        $history = fn (ContextManager $manager): array => array_column($manager->recentHistory(
            new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, npcCharacterId: $this->lydia)
        ), 'text');
        self::assertSame(['A comet crossed the sky.'], $history($this->manager));
        $off = new ContextManager(RuntimeReferenceResolver::createDefault(), ContextManager::defaultNormalizers(), eventTypes: $this->registry(false));
        self::assertSame([], $history($off));
    }

    /**
     * The monitor tells stored, filtered and expired events apart, with the reason.
     */
    public function testMonitorExplainsEachStatus(): void
    {
        $base = ['playthrough_id' => self::PLAYTHROUGH, 'dialogue_status' => null, 'expires_gamets' => null, 'context_metadata' => []];
        (new ConfigManager())->set(ConfigManager::CONTEXT_INCLUDE_LOCATION, false);
        $monitor = new EventMonitor($this->registry(true), new ConfigManager());
        $statuses = $monitor->statuses([
            $base + ['event_type' => 'npc.action'],
            ['event_type' => 'dialogue', 'dialogue_status' => 'cancelled'] + $base,
            ['event_type' => 'player.action', 'expires_gamets' => 500] + $base,
            ['event_type' => 'player.action', 'expires_gamets' => 5000] + $base,
            $base + ['event_type' => 'location'],
            $base + ['event_type' => 'memory.recall'],
            $base + ['event_type' => 'plugin.other.thing'],
        ], [self::PLAYTHROUGH => 1000]);

        self::assertSame(['stored', 'filtered', 'expired', 'stored', 'filtered', 'filtered', 'filtered'], array_column($statuses, 'state'));
        self::assertStringContainsString('took part and to the party', $statuses[0]['reason']);
        self::assertStringContainsString('cancelled', $statuses[1]['reason']);
        self::assertStringStartsWith('Its lifetime ended on ', $statuses[2]['reason']);
        self::assertStringContainsString('It expires on ', $statuses[3]['reason']);
        self::assertStringContainsString('context.include.location is off globally', $statuses[4]['reason']);
        self::assertStringContainsString('bookkeeping', $statuses[5]['reason']);
        self::assertStringContainsString('plugin is not enabled', $statuses[6]['reason']);
    }

    /**
     * Records an event of the given type at a game moment, through the same registry the manager uses.
     *
     * @param array<string, mixed> $fields
     */
    private function record(string $type, int $gamets, int $gametm, array $fields): ContextEvent
    {
        return $this->manager->record(ContextEventInput::fromArray(array_merge([
            'playthrough_id' => self::PLAYTHROUGH,
            'event_type' => $type,
            'gamets' => $gamets,
            'gametm' => $gametm,
        ], $fields), $this->registry(true)));
    }

    /**
     * Returns a registry with one enabled plugin that declares a short-lived omen type, switched on or off.
     */
    private function registry(bool $included): EventTypeRegistry
    {
        return new EventTypeRegistry(ContextManager::defaultNormalizers(), ['omens' => [
            'types' => ['omen_seen' => [
                'description' => 'An omen in the sky.',
                'fields' => ['omen' => ['type' => 'enum', 'options' => ['comet', 'eclipse'], 'required' => true]],
                'roles' => ['witness'],
                'visible_to_npcs' => true,
                'lifetime_hours' => 6,
            ]],
            'settings' => ['include_omen_seen' => $included],
        ]]);
    }

    /**
     * Returns the names of a definition's required payload fields.
     *
     * @return list<string>
     */
    private static function requiredFields(EventTypeDefinition $definition): array
    {
        return array_values(array_column(array_filter($definition->fields, static fn (array $field): bool => $field['required']), 'name'));
    }
}
