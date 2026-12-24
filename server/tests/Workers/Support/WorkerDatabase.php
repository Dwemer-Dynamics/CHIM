<?php

/**
 * Prepares a temporary PostgreSQL schema with a playthrough, NPCs and context events for worker tests.
 */
declare(strict_types=1);

namespace Chim\Tests\Workers\Support;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

final class WorkerDatabase
{
    public const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';

    public readonly Connection $connection;

    /**
     * Wraps a created schema; use create().
     */
    private function __construct(private readonly PostgresTestSchema $schema)
    {
        $this->connection = $schema->connection;
    }

    /**
     * Creates the schema with an active playthrough, or skips the running test without a test database.
     */
    public static function create(): self
    {
        $database = new self(PostgresTestSchema::create());
        Playthrough::recordSave(self::PLAYTHROUGH, 0, 50);

        return $database;
    }

    /**
     * Drops the temporary schema.
     */
    public function drop(): void
    {
        $this->schema->drop();
    }

    /**
     * Imports an empty Oghma catalog, which a full dialogue context needs (see PostgresTestSchema::importOghmaCatalog()).
     */
    public function importOghmaCatalog(): void
    {
        $this->schema->importOghmaCatalog();
    }

    /**
     * Registers an active NPC that exists since the start of the timeline and returns its character_id.
     */
    public function addNpc(string $name, ?int $profileId = null): int
    {
        $characterId = Npc::registerActor(0, $name, 'skyrim.esm', strtoupper(substr(md5($name), 0, 8)), null, null, null, null, null)['character_id'];
        Npc::activate($characterId, 'policy');
        $this->connection->executeStatement(
            'UPDATE core_npc SET created_gamets = NULL, profile_id = :profile WHERE character_id = :id',
            ['profile' => $profileId, 'id' => $characterId]
        );

        return $characterId;
    }

    /**
     * Creates a profile whose metadata may enable middle-term memory, and returns its ID.
     */
    public function addProfile(int $id, ?bool $middleTermEnabled): int
    {
        $metadata = $middleTermEnabled === null ? [] : ['settings' => ['memory.middle_term.enabled' => $middleTermEnabled ? '1' : '0']];
        $this->connection->insert('core_profiles', ['id' => $id, 'label' => "Profile {$id}", 'metadata' => json_encode($metadata)]);

        return $id;
    }

    /**
     * Sets or removes an NPC's own middle-term setting.
     */
    public function setNpcMiddleTerm(int $characterId, ?bool $enabled): void
    {
        $this->connection->executeStatement(
            $enabled === null
                ? "UPDATE core_npc SET metadata = metadata #- '{settings,memory.middle_term.enabled}' WHERE character_id = :id"
                : "UPDATE core_npc SET metadata = jsonb_set(metadata || jsonb_build_object('settings', COALESCE(metadata->'settings', '{}'::jsonb)), "
                    . "'{settings,memory.middle_term.enabled}', to_jsonb(CAST(:enabled AS boolean))) WHERE character_id = :id",
            $enabled === null ? ['id' => $characterId] : ['id' => $characterId, 'enabled' => $enabled ? 'true' : 'false']
        );
    }

    /**
     * Sets one setting (a boolean, number or text) in an NPC's own settings.
     */
    public function setNpcSetting(int $characterId, string $key, bool|int|float|string $value): void
    {
        $this->connection->executeStatement(
            "UPDATE core_npc SET metadata = jsonb_set(metadata || jsonb_build_object('settings', COALESCE(metadata->'settings', '{}'::jsonb)), "
                . "ARRAY['settings', CAST(:key AS text)], CAST(:value AS jsonb)) WHERE character_id = :id",
            ['id' => $characterId, 'key' => $key, 'value' => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)]
        );
    }

    /**
     * Records a spoken line of $speaker heard by the other characters, and returns its event ID.
     *
     * @param array<int, int> $others
     */
    public function addLine(int $gamets, int $speaker, string $text, array $others = [], string $status = 'spoken'): int
    {
        $present = [['character_id' => $speaker, 'role' => 'speaker']];
        foreach ($others as $other) {
            $present[] = ['character_id' => $other, 'role' => 'present'];
        }

        return (int) ContextEvent::record(
            self::PLAYTHROUGH, 'dialogue', $gamets, 0, $status, $present, null, [], ['text' => $text], [], null, null,
            new DateTimeImmutable()
        )->getId();
    }

    /**
     * Records an action of $actor seen by the other characters, with nothing said, and returns its event ID.
     *
     * @param array<int, int> $others
     */
    public function addAction(int $gamets, int $actor, string $text, array $others = []): int
    {
        $present = [['character_id' => $actor, 'role' => 'actor']];
        foreach ($others as $other) {
            $present[] = ['character_id' => $other, 'role' => 'present'];
        }

        return (int) ContextEvent::record(
            self::PLAYTHROUGH, 'npc.action', $gamets, 0, null, $present, null, [], ['text' => $text], [], null, null,
            new DateTimeImmutable()
        )->getId();
    }

    /**
     * Records a location change and returns its event ID.
     */
    public function addLocation(int $gamets, string $name): int
    {
        return (int) ContextEvent::record(
            self::PLAYTHROUGH, 'location', $gamets, 0, null, [], null, [], ['name' => $name], [], null, null,
            new DateTimeImmutable()
        )->getId();
    }

    /**
     * Stores a long-term memory directly, as a source copy, and returns its ID.
     *
     * @param array<int, int> $characterIds
     * @param array<string, mixed> $fields Other columns to set, such as location_id, emotion, importance or memory_type;
     *     without them the memory gets the column defaults, like one stored before those columns existed.
     */
    public function addMemory(int $gamets, string $text, array $characterIds, ?int $owner = null, string $key = '', array $fields = []): int
    {
        static $counter = 0;
        $counter++;
        $this->connection->insert('core_memory', [
            'playthrough_id' => self::PLAYTHROUGH,
            'gamets' => $gamets,
            'gametm' => 0,
            'from_gamets' => $gamets,
            'source_type' => 'test',
            'source_key' => $key !== '' ? $key : "m{$counter}",
            'episode' => 1,
            'owner_character_id' => $owner,
            'character_ids' => json_encode($characterIds),
            'text' => $text,
            'tags' => '',
            'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s.uP'),
        ] + $fields);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Records a save of the test playthrough.
     */
    public function save(int $gamets): void
    {
        Playthrough::recordSave(self::PLAYTHROUGH, $gamets, 50);
    }

    /**
     * Records a load of the test playthrough.
     */
    public function load(int $gamets): void
    {
        Playthrough::restoreLoad(self::PLAYTHROUGH, $gamets);
    }

    /**
     * Returns the number of rows matching a condition.
     *
     * @param array<string, mixed> $parameters
     */
    public function count(string $table, string $where = 'TRUE', array $parameters = []): int
    {
        return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$table} WHERE {$where}", $parameters);
    }
}
