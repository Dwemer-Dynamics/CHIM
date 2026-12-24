<?php

/**
 * Checks the generic entity editor behind /api/v1/edit on an in-memory database.
 */
declare(strict_types=1);

namespace Chim\Tests\Edit;

use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityCatalog;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\DbManager\Editor\NpcProfileRuleLadder;
use Chim\Core\DbManager\Editor\ProfileStarters;
use Chim\Core\Entities\Base\AbstractNpcCustom;
use Chim\Core\Entities\Base\AbstractNpcProfileRevision;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcProfileValues;
use Chim\Core\Entities\System\OghmaValues;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Managers\CharacterManager\NpcDialogueModel;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EntityEditorTest extends TestCase
{
    private EntityEditor $editor;

    /**
     * Adds a chat mode and returns its record. Standard is stored as the migration seeds it; others go through the editor.
     *
     * @return array<string, mixed>
     */
    private function chatMode(string $key, string $name, ?int $connectorId, bool $inRotation = true): array
    {
        $position = count(NpcDialogueModel::modes());
        if ($key !== NpcDialogueModel::STANDARD) {
            return $this->editor->create('chat-mode', ['mode_key' => $key, 'name' => $name, 'connector_id' => $connectorId,
                'position' => $position, 'in_rotation' => $inRotation]);
        }
        Database::getEntityManager()->getConnection()->insert('core_chat_mode', ['mode_key' => $key, 'name' => $name,
            'connector_id' => $connectorId, 'position' => $position, 'icon' => 'chat', 'color' => '', 'in_rotation' => (int) $inRotation, 'is_standard' => 1]);
        $id = (int) Database::getEntityManager()->getConnection()->fetchOne('SELECT id FROM core_chat_mode WHERE mode_key = ?', [$key]);

        return $this->editor->read('chat-mode', [(string) $id]);
    }

    /**
     * Builds a fresh database holding the tables of every exposed entity.
     */
    protected function setUp(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration(
            [__DIR__ . '/../../core/entities/base'],
            true
        );
        $configuration->enableNativeLazyObjects(true);
        $entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration),
            $configuration
        );
        $classes = array_map(
            static fn (string $name) => $entityManager->getClassMetadata(EntityCatalog::get($name)['class']),
            EntityCatalog::names()
        );
        // NPC Custom text is stored beside core_npc, in a table that is not an entity of its own.
        $classes[] = $entityManager->getClassMetadata(AbstractNpcCustom::class);
        $classes[] = $entityManager->getClassMetadata(AbstractNpcProfileRevision::class);
        $classes[] = $entityManager->getClassMetadata(\Chim\Core\Entities\Base\AbstractConfigSetting::class);
        (new SchemaTool($entityManager))->createSchema($classes);
        $entityManager->getConnection()->executeStatement(
            'CREATE TABLE core_profile_chat_mode (profile_id INTEGER, mode_key TEXT, connector_id INTEGER, PRIMARY KEY (profile_id, mode_key))'
        );
        Database::bootWith($entityManager);
        $this->editor = new EntityEditor($entityManager);
    }

    /**
     * Every entity is described with its key, fields and a schema a client can validate against.
     */
    public function testDescribesEveryEntity(): void
    {
        $descriptions = $this->editor->describeAll();
        self::assertSame(EntityCatalog::names(), array_column($descriptions, 'name'));

        $npc = $this->editor->describe('npc');
        self::assertSame(['character_id'], $npc['key']);
        self::assertContains('update', $npc['operations']);
        self::assertSame(['canonical_name'], $npc['json_schema']['required']);
        self::assertSame(['string', 'null'], $npc['json_schema']['properties']['personality']['type']);
        self::assertTrue($npc['json_schema']['properties']['character_id']['readOnly']);
        self::assertSame('profile', $npc['json_schema']['properties']['profile_id']['x-references']);

        self::assertSame(['refid', 'plugin'], $this->editor->describe('npc-actor')['key']);
        self::assertSame(['list', 'read'], $this->editor->describe('llm-request-log')['operations']);
        self::assertTrue($this->editor->describe('api-badge')['json_schema']['properties']['api_key']['writeOnly']);

        $sttConnector = $this->editor->describe('stt-connector');
        self::assertContains('create', $sttConnector['operations']);
        self::assertSame('api-badge', $sttConnector['json_schema']['properties']['api_badge_id']['x-references']);

        self::assertSame(['list', 'read'], $this->editor->describe('oghma-article')['operations']);
        self::assertNotContains('oghma-catalog-state', EntityCatalog::names());
        $custom = $this->editor->describe('oghma-custom');
        self::assertSame(['topic'], $custom['key']);
        self::assertSame(['topic'], $custom['json_schema']['required']);
        $fields = array_column($custom['fields'], null, 'name');
        self::assertTrue($fields['topic']['writable_on_create']);
        self::assertFalse($fields['topic']['writable_on_update']);
        foreach (['kind', 'source', 'provenance', 'created_at', 'updated_at'] as $column) {
            self::assertFalse($fields[$column]['writable_on_create'], $column);
            self::assertFalse($fields[$column]['writable_on_update'], $column);
            self::assertTrue($custom['json_schema']['properties'][$column]['readOnly'], $column);
        }
        self::assertTrue($fields['basic_text']['writable_on_update']);
        self::assertSame('text', $fields['basic_text']['db_type']);

        // The player background has its own route; the playthrough itself stays read-only.
        $playthrough = $this->editor->describe('playthrough');
        self::assertSame(['list', 'read'], $playthrough['operations']);
        self::assertSame(PlaythroughDAO::BACKGROUND_MAX_LENGTH, $playthrough['background']['max_length']);
        self::assertSame('background', $playthrough['background']['path']);
        self::assertSame('sentiments', $playthrough['sentiments']['path']);
        self::assertSame('player', $playthrough['sentiments']['player_sentiments']['path']);
        self::assertArrayNotHasKey('fields', $playthrough['sentiments']);
        self::assertArrayNotHasKey('background', $this->editor->describe('oghma-custom'));
        self::assertFalse($this->editor->hasPlayerBackground('npc-actor'));
    }

    /**
     * Supplied Oghma articles cannot be written through the editor.
     */
    public function testOghmaArticlesAreReadOnly(): void
    {
        $this->assertEditError(405, fn () => $this->editor->create('oghma-article', ['topic' => 'whiterun']));
        $this->assertEditError(405, fn () => $this->editor->update('oghma-article', ['whiterun'], ['basic_text' => 'Changed.']));
        $this->assertEditError(405, fn () => $this->editor->delete('oghma-article', ['whiterun']));
    }

    /**
     * Oghma additions are written through their own rules: server-set columns, validation, PATCH and delete.
     *
     * Their writes use PostgreSQL SQL, so this runs on a temporary PostgreSQL schema.
     */
    public function testOghmaAdditionsKeepTheirRulesOnPostgres(): void
    {
        $schema = PostgresTestSchema::create();
        if ($schema === null) {
            self::markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        try {
            $editor = new EntityEditor(Database::getEntityManager());
            $original = 'Whiterun is a city of the plains.';

            // Before a catalog is imported, kind cannot be decided.
            $schema->connection->executeStatement('INSERT INTO core_oghma_catalog_state (id) VALUES (1)');
            $this->assertEditError(409, fn () => $editor->create('oghma-custom', ['topic' => 'whiterun', 'basic_text' => 'Early.']));
            $schema->importOghmaCatalog([['topic' => 'whiterun', 'basic_text' => $original, 'basic_tags' => 'common']]);

            $addition = $editor->create('oghma-custom', ['topic' => '  Whiterun ', 'basic_text' => 'Lydia lives here.', 'basic_tags' => 'Housecarl']);
            self::assertSame(
                ['whiterun', 'addition', 'manual', 'housecarl'],
                [$addition['topic'], $addition['kind'], $addition['source'], $addition['basic_tags']]
            );
            $own = $editor->create('oghma-custom', ['topic' => 'my cave', 'advanced_text' => 'A cave only I know.']);
            self::assertSame(['my_cave', 'custom_only'], [$own['topic'], $own['kind']]);
            self::assertSame('common', $own['advanced_tags']);
            self::assertSame('common', $editor->update('oghma-custom', ['my_cave'], ['advanced_tags' => null])['advanced_tags']);

            // Refusals carry a clear status and never database text.
            $refusals = [
                400 => [
                    fn () => $editor->create('oghma-custom', ['topic' => 'riverwood', 'basic_text' => 'x', 'kind' => 'custom_only']),
                    fn () => $editor->create('oghma-custom', ['topic' => 'riverwood', 'basic_tags' => 'not a tag!']),
                    fn () => $editor->create('oghma-custom', ['topic' => '!!', 'basic_text' => 'x']),
                    fn () => $editor->update('oghma-custom', ['whiterun'], ['advanced_text' => 'x', 'advanced_tags' => 'common']),
                    fn () => $editor->create('oghma-custom', ['topic' => 'riverwood', 'basic_text' => str_repeat('a', OghmaValues::MAX_TEXT_LENGTH + 1)]),
                    fn () => $editor->create('oghma-custom', ['topic' => 'empty_topic']),
                    fn () => $editor->update('oghma-custom', ['whiterun'], ['source' => 'legacy']),
                    fn () => $editor->update('oghma-custom', ['whiterun'], ['basic_text' => 42]),
                    fn () => $editor->update('oghma-custom', ['my_cave'], ['advanced_text' => null]),
                    fn () => $editor->update('oghma-custom', ['whiterun', 'extra'], ['basic_text' => 'x']),
                ],
                404 => [
                    fn () => $editor->update('oghma-custom', ['Whiterun'], ['basic_text' => 'x']),
                    fn () => $editor->delete('oghma-custom', ['nowhere']),
                ],
                409 => [fn () => $editor->create('oghma-custom', ['topic' => 'whiterun', 'basic_text' => 'Again.'])],
            ];
            foreach ($refusals as $status => $edits) {
                foreach ($edits as $edit) {
                    $message = $this->assertEditError($status, $edit);
                    self::assertDoesNotMatchRegularExpression('/SQLSTATE|SELECT |INSERT |UPDATE |core_oghma/i', $message);
                }
            }

            // PATCH changes only what is given; read-back values may be sent unchanged and the times are ignored.
            $read = $editor->read('oghma-custom', ['whiterun']);
            $updated = $editor->update('oghma-custom', ['whiterun'], ['basic_tags' => null, 'kind' => 'addition', 'created_at' => 'ignored']);
            self::assertNull($updated['basic_tags']);
            self::assertSame('Lydia lives here.', $updated['basic_text']);
            self::assertSame($read['created_at'], $updated['created_at']);
            self::assertNull($editor->list('oghma-custom', ['filter' => ['topic' => 'whiterun']])['items'][0]['basic_tags']);
            self::assertSame($original, $editor->read('oghma-article', ['whiterun'])['basic_text']);

            // Retired retrieval columns are absent from reads and do not change a text save.
            foreach (['known_by_races', 'known_by_factions', 'always_include', 'version_key', 'version_priority'] as $retired) {
                self::assertArrayNotHasKey($retired, $read);
            }
            $limited = $editor->update('oghma-custom', ['whiterun'], [
                'basic_text' => 'Lydia still lives here.',
                'known_by_races' => ' NordRace, nordrace ',
                'known_by_factions' => 'The Companions',
                'always_include' => 'yes',
            ]);
            self::assertSame('Lydia still lives here.', $limited['basic_text']);
            self::assertArrayNotHasKey('known_by_races', $limited);
            $version = $editor->update('oghma-custom', ['my_cave'], ['version_key' => '!!', 'version_priority' => 1001, 'advanced_text' => 'Still mine.']);
            self::assertSame('Still mine.', $version['advanced_text']);
            self::assertArrayNotHasKey('version_key', $version);
            $created = $editor->create('oghma-custom', ['topic' => 'riverwood', 'basic_text' => 'x', 'known_by_races' => str_repeat('a', 80)]);
            self::assertSame(['riverwood', 'x'], [$created['topic'], $created['basic_text']]);
            self::assertArrayNotHasKey('always_include', $created);

            // Deleting a custom-only topic removes it, even right after it was read.
            $editor->read('oghma-custom', ['my_cave']);
            $editor->delete('oghma-custom', ['my_cave']);
            $this->assertEditError(404, fn () => $editor->read('oghma-custom', ['my_cave']));
            $editor->delete('oghma-custom', ['whiterun']);
            $editor->delete('oghma-custom', ['riverwood']);
            self::assertSame(0, $editor->list('oghma-custom', [])['total']);
            self::assertSame($original, $editor->read('oghma-article', ['whiterun'])['basic_text']);
        } finally {
            $schema->drop();
        }
    }

    /**
     * The player background of exactly one playthrough is read and replaced with its revision check, on PostgreSQL.
     */
    public function testPlayerBackgroundIsRevisionCheckedOnPostgres(): void
    {
        $schema = PostgresTestSchema::create();
        if ($schema === null) {
            self::markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        try {
            $editor = new EntityEditor(Database::getEntityManager());
            $active = '0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b';
            $other = '1a2b3c4d-5e6f-4a1b-8c2d-3e4f5a6b7c8d';
            foreach ([$active => 'true', $other => 'false'] as $id => $flag) {
                $schema->connection->executeStatement(
                    "INSERT INTO core_playthrough (playthrough_id, active, created_at, updated_at) VALUES (:id, {$flag}, NOW(), NOW())",
                    ['id' => $id]
                );
            }

            $text = "\nA Nord from Riverwood.\r\n  ";
            $saved = $editor->updatePlayerBackground('playthrough', [$other], ['background' => $text, 'expected_revision' => 0]);
            self::assertTrue($saved['changed']);
            self::assertSame($text, $saved['item']['background']);
            self::assertSame(1, $saved['item']['revision']);
            self::assertSame($text, $editor->readPlayerBackground('playthrough', [$other])['background']);
            self::assertSame('', $editor->readPlayerBackground('playthrough', [$active])['background']);
            self::assertFalse($editor->updatePlayerBackground('playthrough', [$other], ['background' => $text, 'expected_revision' => 1])['changed']);

            $refusals = [
                400 => [
                    fn () => $editor->readPlayerBackground('playthrough', [strtoupper($other)]),
                    fn () => $editor->updatePlayerBackground('playthrough', [$other], ['background' => 'x']),
                    fn () => $editor->updatePlayerBackground('playthrough', [$other], ['background' => 'x', 'expected_revision' => 1, 'active' => true]),
                    fn () => $editor->updatePlayerBackground('playthrough', [$other], ['background' => 'x', 'expected_revision' => 1.0]),
                    fn () => $editor->updatePlayerBackground('playthrough', [$other], ['background' => "a\0b", 'expected_revision' => 1]),
                    fn () => $editor->updatePlayerBackground('playthrough', [$other], ['background' => str_repeat('é', EntityEditor::BACKGROUND_MAX_LENGTH + 1), 'expected_revision' => 1]),
                ],
                404 => [fn () => $editor->readPlayerBackground('playthrough', ['2b3c4d5e-6f70-4b1c-9d2e-3f4a5b6c7d8e'])],
                409 => [fn () => $editor->updatePlayerBackground('playthrough', [$other], ['background' => $text, 'expected_revision' => 0])],
            ];
            foreach ($refusals as $status => $edits) {
                foreach ($edits as $edit) {
                    self::assertDoesNotMatchRegularExpression('/SQLSTATE|SELECT |UPDATE |core_playthrough/i', $this->assertEditError($status, $edit));
                }
            }
            $this->assertEditError(405, fn () => $editor->update('playthrough', [$other], ['player_background' => 'x']));
            self::assertSame(1, $editor->readPlayerBackground('playthrough', [$other])['revision']);
        } finally {
            $schema->drop();
        }
    }

    /**
     * A record can be created, read, changed and deleted, and the change is visible to the system classes.
     */
    public function testCreatesReadsUpdatesAndDeletesAnNpc(): void
    {
        $created = $this->editor->create('npc', ['canonical_name' => 'Lydia', 'personality' => 'Loyal']);
        $id = $created['character_id'];
        self::assertIsInt($id);
        self::assertSame(0, $created['npc_favorite']);
        self::assertNull($created['occupation']);

        $updated = $this->editor->update('npc', [(string) $id], [
            'character_id' => $id,
            'occupation' => 'Housecarl',
            'metadata' => ['active' => true],
            'expected_metadata' => $created['metadata_revision'],
        ]);
        self::assertSame('Housecarl', $updated['occupation']);
        self::assertSame('Loyal', $updated['personality']);
        self::assertSame(['active' => true], $this->editor->read('npc', [(string) $id])['metadata']);
        self::assertSame('Lydia', Npc::findByCharacterId($id)?->getCanonicalName());

        $this->editor->delete('npc', [(string) $id]);
        $this->assertEditError(404, fn () => $this->editor->read('npc', [(string) $id]));
    }

    /**
     * An NPC's voice filter is saved only in its voicefilter column, from a catalogue ID; legacy metadata is inert.
     */
    public function testSavesAnNpcVoiceFilterInItsColumn(): void
    {
        $id = (string) $this->editor->create('npc', [
            'canonical_name' => 'Lydia',
            'metadata' => ['active' => true, 'tts_filter_preset' => 'haunted'],
        ])['character_id'];
        $voiceFilter = $this->editor->describe('npc')['voice_filter'];
        self::assertSame(['voicefilter', 'voice_filter_preset', 'none'], [$voiceFilter['field'], $voiceFilter['alias'], $voiceFilter['default']]);
        self::assertSame('none', $voiceFilter['options'][0]['id']);
        self::assertContains('warm', array_column($voiceFilter['options'], 'id'));
        self::assertArrayNotHasKey('filters', $voiceFilter['options'][0]);
        // A legacy metadata value is never a fallback.
        self::assertNull($this->editor->read('npc', [$id])['voicefilter']);
        self::assertSame('none', Npc::findVoiceFilter((int) $id));

        // The older name writes the same column and leaves metadata alone.
        $saved = $this->editor->update('npc', [$id], ['voice_filter_preset' => 'warm', 'occupation' => 'Housecarl']);
        self::assertSame(['warm', ['active' => true, 'tts_filter_preset' => 'haunted'], 'Housecarl'], [$saved['voicefilter'], $saved['metadata'], $saved['occupation']]);
        self::assertArrayNotHasKey('voice_filter_preset', $saved);
        self::assertSame('warm', Npc::findVoiceFilter((int) $id));
        self::assertSame('deep', $this->editor->update('npc', [$id], ['voicefilter' => 'deep'])['voicefilter']);
        self::assertSame('radio', $this->editor->update('npc', [$id], ['voicefilter' => 'radio', 'voice_filter_preset' => 'radio'])['voicefilter']);

        // Only exact catalogue IDs are accepted under either name, the two must agree, and a refusal changes nothing.
        foreach (['WARM', ' warm', 'book_reading', 'highpass=f=70', '', 42, ['warm']] as $invalid) {
            $this->assertEditError(400, fn () => $this->editor->update('npc', [$id], ['voice_filter_preset' => $invalid]));
            $this->assertEditError(400, fn () => $this->editor->update('npc', [$id], ['voicefilter' => $invalid]));
        }
        $this->assertEditError(400, fn () => $this->editor->update('npc', [$id], ['voice_filter_preset' => null]));
        $this->assertEditError(400, fn () => $this->editor->update('npc', [$id], ['voicefilter' => 'warm', 'voice_filter_preset' => 'deep']));
        $this->assertEditError(404, fn () => $this->editor->update('npc', ['999999'], ['voice_filter_preset' => 'warm']));
        $this->assertEditError(400, fn () => $this->editor->create('npc', ['canonical_name' => 'Aela', 'voice_filter_preset' => 'warm']));
        $this->assertEditError(400, fn () => $this->editor->create('npc', ['canonical_name' => 'Aela', 'voicefilter' => 'Warm']));
        self::assertSame('radio', $this->editor->read('npc', [$id])['voicefilter']);

        // Metadata is written as given and never changes the filter, even from an older copy of the record.
        $stale = $this->editor->update('npc', [$id], [
            'metadata' => ['active' => false, 'tts_filter_preset' => 'warm'],
            'expected_metadata' => $saved['metadata_revision'],
            'character_id' => $saved['character_id'],
        ]);
        self::assertSame([['active' => false, 'tts_filter_preset' => 'warm'], 'radio'], [$stale['metadata'], $stale['voicefilter']]);
        $this->assertEditError(400, fn () => $this->editor->update('npc', [$id], ['metadata' => 'text', 'voicefilter' => 'deep']));
        self::assertSame('radio', $this->editor->read('npc', [$id])['voicefilter']);
        self::assertNull($this->editor->update('npc', [$id], [
            'metadata' => null, 'expected_metadata' => $stale['metadata_revision'],
        ])['metadata']);

        // A clear is stored as "none", never NULL; a null voicefilter, as sent back from a NULL read, is a clear too.
        self::assertSame('none', $this->editor->update('npc', [$id], ['voice_filter_preset' => 'none'])['voicefilter']);
        self::assertSame('none', Npc::findVoiceFilter((int) $id));
        $this->editor->update('npc', [$id], ['voicefilter' => 'warm']);
        self::assertSame('none', $this->editor->update('npc', [$id], ['voicefilter' => null])['voicefilter']);
        $created = $this->editor->create('npc', ['canonical_name' => 'Aela', 'voicefilter' => 'deep']);
        self::assertSame('deep', Npc::findVoiceFilter((int) $created['character_id']));

        // Stored values that are not catalogue IDs are normalized when read, unknown ones to "none",
        // and survive a whole record sent back unchanged; a different unknown one is still refused.
        $entityManager = Database::getEntityManager();
        $connection = $entityManager->getConnection();
        foreach ([' Warm ' => 'warm', '' => 'none', 'book_reading' => 'none'] as $stored => $expected) {
            $connection->executeStatement('UPDATE core_npc SET voicefilter = :filter WHERE character_id = :id', ['filter' => $stored, 'id' => $id]);
            $entityManager->clear();
            self::assertSame($expected, Npc::findVoiceFilter((int) $id));
            $record = $this->editor->read('npc', [$id]);
            self::assertSame((string) $stored, $this->editor->update('npc', [$id], $record)['voicefilter']);
            $this->assertEditError(400, fn () => $this->editor->update('npc', [$id], ['voicefilter' => 'book_reading2']));
            $this->assertEditError(400, fn () => $this->editor->update('npc', [$id], ['voice_filter_preset' => (string) $stored]));
            $this->assertEditError(400, fn () => $this->editor->update('npc', [$id], ['voicefilter' => (string) $stored, 'voice_filter_preset' => 'warm']));
            self::assertSame((string) $stored, $this->editor->read('npc', [$id])['voicefilter']);
        }
        self::assertSame('none', Npc::findVoiceFilter(999999));
    }

    /**
     * Long-term memories are readable with their references, but only the Memories page edits them (MemoryEditor).
     */
    public function testMemoriesAreReadOnlyInTheGenericEditor(): void
    {
        Database::getEntityManager()->getConnection()->insert('core_memory', [
            'playthrough_id' => '00000000-0000-0000-0000-000000000001', 'gamets' => 100, 'gametm' => 101, 'from_gamets' => 90,
            'source_type' => 'context', 'source_key' => '10-20', 'episode' => 1, 'character_ids' => '[]',
            'text' => 'The group reached the old tower.', 'tags' => 'tower,journey', 'emotion' => '', 'importance' => 0.5,
            'memory_type' => 'experience', 'status' => 'active', 'revision' => 0, 'created_at' => '2026-12-03 00:00:00.000000+00:00',
        ]);
        $id = (string) Database::getEntityManager()->getConnection()->lastInsertId();
        self::assertSame('The group reached the old tower.', $this->editor->read('memory', [$id])['text']);
        $playthroughField = array_values(array_filter(
            $this->editor->describe('memory')['fields'],
            static fn (array $field): bool => $field['name'] === 'playthrough_id'
        ));
        self::assertSame('playthrough', $playthroughField[0]['references']);

        $this->assertEditError(405, fn () => $this->editor->update('memory', [$id], ['text' => 'The group reached the ruined tower.']));
        $this->assertEditError(405, fn () => $this->editor->create('memory', [
            'playthrough_id' => '00000000-0000-0000-0000-000000000001', 'gamets' => 1, 'gametm' => 1, 'from_gamets' => 1,
            'source_type' => 'context', 'source_key' => '30-40', 'text' => 'New.',
        ]));
        $this->assertEditError(405, fn () => $this->editor->delete('memory', [$id]));
        self::assertSame('The group reached the old tower.', $this->editor->read('memory', [$id])['text']);
    }

    /**
     * Books are available to the generic editor with their required text fields.
     */
    public function testCreatesReadsUpdatesAndDeletesABook(): void
    {
        $book = $this->editor->create('book', [
            'source' => 'dynamic',
            'source_key' => 'test-book',
            'kind' => 'book',
            'title' => 'A Test Book',
            'content' => 'The first edition.',
            'metadata' => ['topic' => 'testing'],
        ]);
        $id = $book['id'];
        self::assertIsInt($id);
        self::assertSame(['topic' => 'testing'], $book['metadata']);

        $updated = $this->editor->update('book', [(string) $id], ['content' => 'The revised edition.']);
        self::assertSame('The revised edition.', $updated['content']);

        $this->editor->delete('book', [(string) $id]);
        $this->assertEditError(404, fn () => $this->editor->read('book', [(string) $id]));
    }

    /**
     * Lists support paging, exact filters, text search and ordering.
     */
    public function testListsWithFiltersSearchAndOrder(): void
    {
        foreach (['Lydia', 'Aela', 'Serana'] as $index => $name) {
            $this->editor->create('npc', ['canonical_name' => $name, 'npc_favorite' => $index % 2]);
        }

        $page = $this->editor->list('npc', ['order' => '-canonical_name', 'limit' => '2']);
        self::assertSame(3, $page['total']);
        self::assertSame(['Serana', 'Lydia'], array_column($page['items'], 'canonical_name'));

        $favorites = $this->editor->list('npc', ['filter' => ['npc_favorite' => '1']]);
        self::assertSame(['Aela'], array_column($favorites['items'], 'canonical_name'));

        $search = $this->editor->list('npc', ['q' => 'ER']);
        self::assertSame(['Serana'], array_column($search['items'], 'canonical_name'));
    }

    /**
     * NPC card lists add one nullable portrait race from the actors already on the page.
     *
     * Ordinary lists and a single NPC read stay without that field. Totals and card order stay as they were.
     */
    public function testNpcCardListAddsAgreedPortraitRace(): void
    {
        $this->editor->create('game-file', ['canonical_name' => 'fixture.esm', 'reported_name' => 'Fixture.esm']);
        $names = [
            'Aela' => ['Nord', 'Imperial'],
            'Balgruuf' => [' Nord-Race ', 'nord race', 'nordracechild', 'nordracevampire'],
            'Cicero' => ['Imperial'],
            'Lydia' => [],
            'Serana' => [null, '   ', '---'],
        ];
        $ref = 1;
        foreach ($names as $name => $races) {
            $npc = $this->editor->create('npc', ['canonical_name' => $name]);
            foreach ($races as $race) {
                $this->editor->create('npc-actor', [
                    'character_id' => $npc['character_id'],
                    'refid' => sprintf('%08X', $ref++),
                    'plugin' => 'fixture.esm',
                    'race' => $race,
                ]);
            }
        }

        $cards = $this->editor->list('npc', ['npc_order' => 'cards']);
        self::assertSame(5, $cards['total']);
        self::assertSame(['Aela', 'Balgruuf', 'Cicero', 'Lydia', 'Serana'], array_column($cards['items'], 'canonical_name'));
        $portraits = array_column($cards['items'], 'portrait_race', 'canonical_name');
        self::assertSame([
            'Aela' => null,
            'Balgruuf' => 'Nord-Race',
            'Cicero' => 'Imperial',
            'Lydia' => null,
            'Serana' => null,
        ], $portraits);
        self::assertArrayHasKey('character_id', $cards['items'][0]);
        self::assertArrayHasKey('custom', $cards['items'][0]);

        $page = $this->editor->list('npc', ['npc_order' => 'cards', 'limit' => '1', 'offset' => '1']);
        self::assertSame(5, $page['total']);
        self::assertSame('Balgruuf', $page['items'][0]['canonical_name']);
        self::assertSame('Nord-Race', $page['items'][0]['portrait_race']);

        $plain = $this->editor->list('npc', ['order' => 'canonical_name', 'limit' => '1']);
        self::assertSame('Aela', $plain['items'][0]['canonical_name']);
        self::assertArrayNotHasKey('portrait_race', $plain['items'][0]);
        self::assertSame(5, $plain['total']);
        $read = $this->editor->read('npc', [(string) $cards['items'][2]['character_id']]);
        self::assertSame('Cicero', $read['canonical_name']);
        self::assertArrayNotHasKey('portrait_race', $read);
        self::assertArrayNotHasKey('portrait_race', array_column($this->editor->describe('npc')['fields'], null, 'name'));
    }

    /**
     * Records with a composite key are addressed by one key value per key column.
     */
    public function testHandlesCompositeKeysAndTimestamps(): void
    {
        $plugin = $this->editor->create('game-file', ['canonical_name' => 'skyrim.esm', 'reported_name' => 'Skyrim.esm']);
        self::assertNotEmpty($plugin['updated_at']);
        $npc = $this->editor->create('npc', ['canonical_name' => 'Lydia']);

        $this->editor->create('npc-actor', [
            'character_id' => $npc['character_id'],
            'refid' => '000A2C94',
            'plugin' => 'skyrim.esm',
        ]);
        $actor = $this->editor->update('npc-actor', ['000A2C94', 'skyrim.esm'], ['race' => 'Nord']);
        self::assertSame('Nord', $actor['race']);

        $this->assertEditError(400, fn () => $this->editor->read('npc-actor', ['000A2C94']));
        $this->assertEditError(400, fn () => $this->editor->update('npc-actor', ['000A2C94', 'skyrim.esm'], ['refid' => 'X']));
    }

    /**
     * Wrong values, unknown columns and read-only entities are refused with a clear status.
     */
    public function testRejectsInvalidChanges(): void
    {
        $this->assertEditError(400, fn () => $this->editor->create('npc', ['personality' => 'No name']));
        $this->assertEditError(400, fn () => $this->editor->create('npc', ['canonical_name' => 'A', 'npc_favorite' => '1']));
        $this->assertEditError(400, fn () => $this->editor->create('npc', ['canonical_name' => 'A', 'nickname' => 'B']));
        $this->assertEditError(400, fn () => $this->editor->create('npc', ['canonical_name' => null]));
        $this->assertEditError(405, fn () => $this->editor->create('server', ['version' => '1', 'release_name' => 'x']));
        $this->assertEditError(404, fn () => $this->editor->list('dragon', []));
        $this->assertEditError(400, fn () => $this->editor->list('npc', ['limit' => '9999']));
    }

    /**
     * API keys can be stored and changed but never come back in a response.
     */
    public function testNeverReturnsApiKeys(): void
    {
        $badge = $this->editor->create('api-badge', ['label' => 'openrouter', 'api_key' => 'secret']);
        self::assertArrayNotHasKey('api_key', $badge);
        self::assertArrayNotHasKey('api_key', $this->editor->list('api-badge', [])['items'][0]);
        $this->assertEditError(400, fn () => $this->editor->list('api-badge', ['filter' => ['api_key' => 'secret']]));

        $connector = $this->editor->create('llm-connector', [
            'label' => 'Main',
            'api_badge_id' => $badge['id'],
            'temperature' => 0.7,
        ]);
        self::assertSame($badge['id'], $connector['api_badge_id']);
        self::assertEqualsWithDelta(0.7, (float) $connector['temperature'], 0.0001);
    }

    /** Readiness uses the selected shared key without exposing its value or changing records. */
    public function testConnectorReadinessUsesSharedKeysAndRejectsEmptySelections(): void
    {
        $key = 'UNIQUE-credential-body-TAIL';
        $empty = $this->editor->create('api-badge', ['label' => 'Empty', 'api_key' => " \t\n"]);
        $shared = $this->editor->create('api-badge', ['label' => 'Shared', 'api_key' => $key]);
        $connector = $this->editor->create('llm-connector', [
            'label' => 'Dialogue', 'driver' => 'openrouterjson', 'url' => 'https://openrouter.ai',
            'model' => 'example/model', 'api_badge_id' => $empty['id'],
        ]);
        $id = [(string) $connector['id']];
        $status = $this->editor->connectorSetup('llm-connector', $id);
        self::assertSame('incomplete', $status['connector']['readiness']['status']);
        self::assertSame($empty['id'], $status['connector']['badge']['id']);
        self::assertFalse($status['badges'][0]['configured']);
        self::assertTrue($status['badges'][1]['configured']);
        // Changing the reference reuses the existing key, without copying it into the connector.
        $this->editor->update('llm-connector', $id, ['api_badge_id' => $shared['id']]);
        \Chim\Lib\Logger::setLevel(\Chim\Lib\Logger::DEBUG);
        try {
            $status = $this->editor->connectorSetup('llm-connector', $id);
        } finally {
            \Chim\Lib\Logger::setLevel(\Chim\Lib\Logger::INFO);
        }
        self::assertSame('configured', $status['connector']['readiness']['status']);
        self::assertFalse($status['connector']['readiness']['provider_tested']);
        self::assertSame($shared['id'], $status['connector']['badge']['id']);
        $output = json_encode($status) . implode('', array_map('file_get_contents', glob(__DIR__ . '/../../log/*.log')));
        foreach ([$key, 'UNIQ', 'TAIL'] as $secret) {
            self::assertStringNotContainsString($secret, $output);
        }
        self::assertCount(2, $this->editor->list('api-badge', [])['items']);
        self::assertSame($shared['id'], $this->editor->read('llm-connector', $id)['api_badge_id']);
    }

    /** All connector families use their runtime validators, including optional local authentication. */
    public function testConnectorReadinessChecksAllFamiliesWithoutProviderRequests(): void
    {
        foreach ([
            ['llm', ['driver' => 'openaijson', 'url' => 'http://127.0.0.1:9/v1/chat/completions', 'model' => 'local'], 'configured'],
            ['llm', ['driver' => 'openaijson', 'url' => 'http:missing-host', 'model' => 'local'], 'incomplete'],
            ['tts', ['driver' => 'pockettts', 'url' => 'http://127.0.0.1:9'], 'configured'],
            ['stt', ['driver' => 'openai', 'url' => 'http://127.0.0.1:9/v1/audio/transcriptions', 'metadata' => ['model' => 'parakeet']], 'configured'],
            ['itt', ['driver' => 'local', 'url' => 'http://127.0.0.1:9/v1/chat/completions', 'metadata' => ['model' => 'vision']], 'configured'],
            ['itt', ['driver' => 'openrouter', 'url' => 'https://openrouter.ai/api/v1/chat/completions', 'metadata' => ['model' => 'vision']], 'incomplete'],
            ['stt', ['driver' => 'openai', 'url' => 'http://127.0.0.1:9'], 'incomplete'],
            ['tts', ['driver' => 'deepgram', 'url' => 'http://127.0.0.1:9'], 'incomplete'],
            ['itt', ['driver' => 'local', 'url' => 'http://127.0.0.1:9', 'metadata' => ['model' => 'vision']], 'incomplete'],
        ] as [$type, $values, $expected]) {
            $record = $this->editor->create($type . '-connector', ['label' => 'Fixture'] + $values);
            $status = $this->editor->connectorSetup($type . '-connector', [(string) $record['id']])['connector'];
            self::assertSame($expected, $status['readiness']['status'], $type);
            self::assertFalse($status['readiness']['provider_tested']);
        }
        $readiness = new \Chim\Core\DbManager\Editor\ConnectorReadiness(Database::getEntityManager()->getConnection());
        self::assertSame('disabled', $readiness->inspect('itt', null)['readiness']['status']);
        self::assertTrue($readiness->inspect('llm', 9999)['missing']);
        $this->assertEditError(404, fn () => $this->editor->connectorSetup('api-badge'));
    }

    /**
     * STT metadata reads and writes omit timeout_seconds and keep every other key.
     * A value already stored is hidden. The same key on another connector stays.
     */
    public function testSttMetadataOmitsOnlyTheRetiredTimeout(): void
    {
        $created = $this->editor->create('stt-connector', [
            'label' => 'Speech',
            'driver' => 'openai',
            'url' => 'http://127.0.0.1:9/v1/audio/transcriptions',
            'metadata' => [
                'model' => 'whisper-1',
                'language' => 'en',
                'timeout_seconds' => 20,
                'vocabulary' => ['Dragonborn'],
                'note' => 'keep',
            ],
        ]);
        self::assertSame([
            'model' => 'whisper-1',
            'language' => 'en',
            'vocabulary' => ['Dragonborn'],
            'note' => 'keep',
        ], $created['metadata']);

        $updated = $this->editor->update('stt-connector', [(string) $created['id']], [
            'metadata' => [
                'model' => 'whisper-1',
                'timeout_seconds' => 9,
                'vocabulary' => ['Whiterun'],
                'note' => 'still',
            ],
        ]);
        self::assertSame([
            'model' => 'whisper-1',
            'vocabulary' => ['Whiterun'],
            'note' => 'still',
        ], $updated['metadata']);

        $onlyTimeout = $this->editor->create('stt-connector', [
            'label' => 'Local',
            'driver' => 'localwhisper',
            'url' => 'http://127.0.0.1:9876/api/v0/transcribe',
            'metadata' => ['timeout_seconds' => 15],
        ]);
        self::assertNull($onlyTimeout['metadata']);

        $entityManager = Database::getEntityManager();
        $entityManager->getConnection()->update('core_stt_connector', [
            'metadata' => json_encode(['model' => 'whisper-1', 'timeout_seconds' => 4, 'language' => 'en', 'extra' => true]),
        ], ['id' => $created['id']]);
        $entityManager->clear();
        $stored = $this->editor->read('stt-connector', [(string) $created['id']]);
        self::assertSame(['model' => 'whisper-1', 'language' => 'en', 'extra' => true], $stored['metadata']);

        $vision = $this->editor->create('itt-connector', [
            'label' => 'Vision',
            'driver' => 'local',
            'url' => 'http://127.0.0.1:9/v1/chat/completions',
            'metadata' => ['model' => 'vision', 'timeout_seconds' => 3],
        ]);
        self::assertSame(['model' => 'vision', 'timeout_seconds' => 3], $vision['metadata']);
    }


    /** Rotation is opt-in and picks among modes in rotation with a chat connector, each connector once. */
    public function testRotateDialogueRoleUsesOptInAndModesInRotation(): void
    {
        $makeConnector = fn (string $model): int => $this->editor->create('llm-connector', [
            'driver' => 'openaijson', 'url' => 'http://127.0.0.1:9', 'model' => $model,
        ])['id'];
        $standard = $makeConnector('default');
        $quick = $makeConnector('quick');
        $this->chatMode('standard', 'Standard', $standard);
        $this->chatMode('quick', 'Quick', $quick);
        // Same connector as Quick, out of rotation, and a decision-only connector: none adds a candidate.
        $this->chatMode('quick_again', 'Quick again', $quick);
        $this->chatMode('resting', 'Resting', $makeConnector('resting'), false);
        $this->chatMode('router', 'Router', $makeConnector(DecisionModelDriver::ROUTER_MODEL));
        // Any known decision model, or a chat model on an HTTPS decisions URL, is a decision connector too.
        $this->chatMode('decider', 'Decider', $makeConnector('liquid/d1'));
        $this->chatMode('decisions_url', 'Decisions URL', $this->editor->create('llm-connector', [
            'driver' => 'openaijson', 'url' => 'https://api.example.net/v1/decisions', 'model' => 'acme/chat',
        ])['id']);
        $npc = $this->editor->create('npc', ['canonical_name' => 'Registered NPC']);
        $id = $npc['character_id'];
        $manager = new ConfigManager();

        self::assertSame(['standard', 'quick'], NpcDialogueModel::eligibleRotationRoles($id));
        $manager->set(ConfigManager::CONVERSATION_MODE, 'rotate');
        // Rotation is on by default; an NPC that opted out stays on Standard.
        $manager->set(ConfigManager::DIALOGUE_CONNECTOR_ROTATE, false);
        self::assertSame('standard', NpcDialogueModel::exchangeMode($id));
        $manager->set(ConfigManager::DIALOGUE_CONNECTOR_ROTATE, true);
        self::assertSame('standard', NpcDialogueModel::exchangeMode(null));
        self::assertContains(NpcDialogueModel::exchangeMode($id), ['standard', 'quick']);
        $selection = $this->editor->globalConnectors()['Default dialogue model'];
        self::assertSame('rotate', $selection['requested_mode']);
        self::assertSame('standard', $selection['effective_mode']);

        foreach (array_keys(NpcDialogueModel::modes()) as $mode) {
            $manager->set(ConfigManager::CONVERSATION_MODE, $mode);
            self::assertSame($mode, NpcDialogueModel::exchangeMode($id));
        }
    }

    /** Malformed stored settings must not look enabled or select a silently coerced connector. */
    public function testEffectiveConnectorsPreserveRuntimeTypesAndInheritance(): void
    {
        $llm = $this->editor->create('llm-connector', ['driver' => 'openaijson', 'url' => 'http://127.0.0.1:9', 'model' => 'local']);
        $standardMode = $this->chatMode('standard', 'Standard', $llm['id']);
        $profile = $this->editor->create('profile', ['label' => 'Default fixture']);
        $npc = $this->editor->create('npc', ['canonical_name' => 'Fixture', 'profile_id' => $profile['id']]);
        $selection = $this->editor->readSettings('npc', [(string) $npc['character_id']]);
        self::assertSame('global', $selection['connectors']['Dialogue model']['source']);
        self::assertSame('configured', $selection['connectors']['Dialogue model']['readiness']['status']);
        self::assertFalse($selection['connectors']['Player voice']['enabled']);

        $em = Database::getEntityManager();
        foreach (['player.tts' => 'false', 'player.tts_connector_id' => '4'] as $key => $value) {
            $em->persist(new \Chim\Core\Entities\Base\AbstractConfigSetting($key, $value, new \DateTimeImmutable()));
        }
        $em->flush();
        $summary = $this->editor->globalConnectors();
        self::assertSame('incomplete', $summary['Player voice']['readiness']['status']);
        self::assertNull($summary['Player voice']['connector_id']);
        $stored = $em->find(\Chim\Core\Entities\Base\AbstractConfigSetting::class, 'player.tts_connector_id');
        $stored->setValue(4, new \DateTimeImmutable());
        $em->flush();
        self::assertFalse($this->editor->globalConnectors()['Player voice']['enabled']);

        $global = $this->editor->create('llm-connector', ['driver' => 'openaijson', 'url' => 'http://127.0.0.1:9', 'model' => 'global']);
        $manager = new \Chim\Managers\ConfigManager\ConfigManager();
        $manager->set('llm.background.default_connector_id', $global['id']);
        $selection = fn () => $this->editor->globalConnectors()['Default dialogue model'];
        self::assertSame('global', $selection()['source']);
        self::assertSame($llm['id'], $selection()['connector_id']);

        // A mode with no connector uses Standard's; once it names one, that one.
        $deep = $this->chatMode('deep', 'Deep', null);
        $manager->set('llm.conversation_mode', 'deep');
        self::assertSame([$llm['id'], 'standard'], [$selection()['connector_id'], $selection()['effective_mode']]);
        $this->editor->update('chat-mode', [(string) $deep['id']], ['connector_id' => $global['id']]);
        self::assertSame([$global['id'], 'deep'], [$selection()['connector_id'], $selection()['effective_mode']]);
        // The retired profile chat slots can no longer be written.
        $this->assertEditError(400, fn () => $this->editor->update('profile', [(string) $profile['id']], ['llm_primary_id' => $global['id']]));

        // A deleted mode reads as Standard, and an empty Standard chooses nothing.
        $this->editor->delete('chat-mode', [(string) $deep['id']]);
        self::assertSame('standard', NpcDialogueModel::storedMode());
        $this->editor->update('chat-mode', [(string) $standardMode['id']], ['connector_id' => null]);
        self::assertSame('unset', $selection()['source']);
        self::assertNull($selection()['connector_id']);
        $eventSummaries = fn (): array => $this->editor->llmRouting()['memory']['Event summaries'];
        $summary = $this->editor->create('llm-connector', ['driver' => 'openaijson', 'url' => 'http://127.0.0.1:9', 'model' => 'summary']);
        $em->persist(new \Chim\Core\Entities\Base\AbstractConfigSetting(
            ConfigManager::MEMORY_SUMMARY_LLM_CONNECTOR_ID, (string) $summary['id'], new \DateTimeImmutable()
        ));
        $em->flush();
        self::assertSame($summary['id'], $eventSummaries()['connector_id']);
        $this->assertEditError(409, fn () => $this->editor->delete('llm-connector', [(string) $summary['id']]));
        $manager->set(ConfigManager::MEMORY_SUMMARY_ENABLED, false);
        self::assertSame($summary['id'], $eventSummaries()['connector_id']);
        self::assertSame('disabled', $eventSummaries()['source']);
        $this->editor->delete('llm-connector', [(string) $summary['id']]);
        self::assertNull(ConfigManager::storedMemorySummaryConnectorId());
        $this->assertEditError(409, fn () => $this->editor->delete('llm-connector', [(string) $global['id']]));
        self::assertSame('disabled', $this->editor->llmRouting()['memory']['Event summaries']['source']);
    }

    /**
     * Biography generation shows its own connector or the fallback its runtime uses,
     * and the Background Life switch shows a pause without dropping its connector.
     */
    public function testTaskConnectorPreviewsFollowTheirRuntimeFallbacks(): void
    {
        $create = fn (string $model): int => $this->editor->create('llm-connector', ['driver' => 'openaijson', 'url' => 'http://127.0.0.1:9', 'model' => $model])['id'];
        [$default, $characters, $own] = [$create('default'), $create('characters'), $create('own')];
        $manager = new ConfigManager();
        $route = fn (string $key): array => $this->editor->llmRouting()['background'][$key];
        $view = static fn (array $summary): array => [$summary['connector_id'], $summary['source'], $summary['resolved_from'], $summary['enabled']];
        $biography = ConfigManager::BIOGRAPHY_GENERATION_CONNECTOR_ID;

        self::assertSame([null, 'unset', null, true], $view($route($biography)));
        $manager->set(ConfigManager::LLM_DEFAULT, $default);
        // Biography generation never used the default background model, and still does not.
        self::assertSame([null, 'unset', null, true], $view($route($biography)));
        $manager->set(ConfigManager::LLM_CHARACTER, $characters);
        self::assertSame([$characters, 'characters', 'characters', true], $view($route($biography)));
        $manager->set($biography, $own);
        self::assertSame([$own, 'category', null, true], $view($route($biography)));
        // A connector a task names cannot be deleted from under it.
        $this->assertEditError(409, fn () => $this->editor->delete('llm-connector', [(string) $own]));

        $manager->set(ConfigManager::BGL_LLM_CONNECTOR_ID, $own);
        self::assertSame('global', $this->editor->llmRouting()['memory']['Background Life']['source']);
        $manager->set(ConfigManager::BGL_LLM_ENABLED, false);
        $life = $this->editor->llmRouting()['memory']['Background Life'];
        self::assertSame([$own, 'disabled', 'disabled'], [$life['connector_id'], $life['source'], $life['readiness']['status']]);
        self::assertSame($own, $manager->get(ConfigManager::BGL_LLM_CONNECTOR_ID));
    }

    /**
     * Chat modes keep their key form and key, Standard stays, at most 8 exist, and a connector a mode uses is not deleted.
     */
    public function testChatModeEditorRules(): void
    {
        $connector = $this->editor->create('llm-connector', ['driver' => 'openaijson', 'url' => 'http://127.0.0.1:9', 'model' => 'm']);
        $standard = $this->chatMode('standard', 'Standard', null);
        $mode = $this->editor->create('chat-mode', ['mode_key' => 'tavern', 'name' => '  Tavern  ', 'connector_id' => $connector['id'], 'position' => 1]);
        self::assertSame(['tavern', 'Tavern', 'chat', '', true, false], [$mode['mode_key'], $mode['name'], $mode['icon'], $mode['color'], $mode['in_rotation'], $mode['is_standard']]);
        foreach ([['mode_key' => 'rotate'], ['mode_key' => 'Bad Key'], ['mode_key' => '9lives']] as $bad) {
            $this->assertEditError(400, fn () => $this->editor->create('chat-mode', $bad + ['name' => 'Bad']));
        }
        $this->assertEditError(400, fn () => $this->editor->create('chat-mode', ['mode_key' => 'blank', 'name' => '   ']));
        $this->assertEditError(400, fn () => $this->editor->create('chat-mode', ['mode_key' => 'odd', 'name' => 'Odd', 'color' => 'red']));
        $this->assertEditError(400, fn () => $this->editor->create('chat-mode', ['mode_key' => 'odd', 'name' => 'Odd', 'icon' => 'Bad Icon']));
        $this->assertEditError(400, fn () => $this->editor->create('chat-mode', ['mode_key' => 'odd', 'name' => 'Odd', 'is_standard' => true]));
        $key = [(string) $mode['id']];
        $this->assertEditError(400, fn () => $this->editor->update('chat-mode', $key, ['mode_key' => 'inn']));
        $renamed = $this->editor->update('chat-mode', $key, ['name' => 'Inn', 'color' => '#3a7bd5', 'icon' => 'star', 'in_rotation' => false]);
        self::assertSame(['tavern', 'Inn', '#3a7bd5', 'star', false], [$renamed['mode_key'], $renamed['name'], $renamed['color'], $renamed['icon'], $renamed['in_rotation']]);

        // The connector a mode names is in use.
        $this->assertEditError(409, fn () => $this->editor->delete('llm-connector', [(string) $connector['id']]));
        $this->assertEditError(409, fn () => $this->editor->delete('chat-mode', [(string) $standard['id']]));
        for ($i = 2; $i < 8; $i++) {
            $this->editor->create('chat-mode', ['mode_key' => "mode_{$i}", 'name' => "Mode {$i}", 'position' => $i]);
        }
        $this->assertEditError(409, fn () => $this->editor->create('chat-mode', ['mode_key' => 'ninth', 'name' => 'Ninth']));
        self::assertSame(['standard', 'tavern'], array_slice(array_keys(NpcDialogueModel::modes()), 0, 2));
        self::assertSame(['key' => 'tavern', 'name' => 'Inn', 'icon' => 'star', 'color' => '#3a7bd5'], NpcDialogueModel::modeList()[1]);

        // llm.conversation_mode takes a mode key or rotate, and lists them in its schema.
        $manager = new ConfigManager();
        $manager->set(ConfigManager::CONVERSATION_MODE, 'tavern');
        $manager->set(ConfigManager::CONVERSATION_MODE, 'rotate');
        try {
            $manager->set(ConfigManager::CONVERSATION_MODE, 'fast');
            self::fail('A mode that does not exist was accepted.');
        } catch (InvalidArgumentException) {
            self::assertSame('rotate', NpcDialogueModel::storedMode());
        }
        $schema = array_column($manager->definitions(), 'json_schema', 'key')[ConfigManager::CONVERSATION_MODE];
        self::assertSame(['standard', 'tavern', 'mode_2', 'mode_3', 'mode_4', 'mode_5', 'mode_6', 'mode_7', 'rotate'], $schema['enum']);
        self::assertSame(['Standard', 'Inn'], array_slice($schema['enumNames'], 0, 2));
        self::assertSame('Rotate', $schema['enumNames'][8]);
    }

    /** Chat and task routes read the Global connector choices. */
    public function testFreshGlobalOnlyUsesGlobalChatConnectors(): void
    {
        $global = $this->editor->create('llm-connector', ['driver' => 'openaijson', 'url' => 'http://127.0.0.1:9', 'model' => 'global']);
        $small = $this->editor->create('llm-connector', ['driver' => 'openaijson', 'url' => 'http://127.0.0.1:9', 'model' => 'small']);
        $manager = new ConfigManager();
        $this->chatMode('standard', 'Standard', $global['id']);
        $manager->set(ConfigManager::SINGLE_MODEL_MODE, true);
        $roles = $this->editor->llmRouting()['background'];
        self::assertSame($global['id'], $manager->decisionConnectorId());
        self::assertSame('standard', $roles[ConfigManager::LLM_DECISIONS]['source']);
        self::assertSame($global['id'], $roles[ConfigManager::LLM_BACKGROUND_LARGE]['connector_id']);
        self::assertSame('standard', $roles[ConfigManager::LLM_DIRECTOR]['source']);
        self::assertSame($global['id'], $manager->directorConnectorId());
        self::assertSame($global['id'], ConfigManager::diaryConnectorId());
        self::assertNull($manager->get(ConfigManager::LLM_BACKGROUND_LARGE));
        $manager->set(ConfigManager::SPEECH_TARGET_CONNECTOR_ID, 0);
        self::assertNull($manager->decisionConnectorId(ConfigManager::SPEECH_TARGET_CONNECTOR_ID));
        $manager->set(ConfigManager::SINGLE_MODEL_MODE, false);
        self::assertNull($manager->decisionConnectorId());
        self::assertNull($manager->directorConnectorId());
        self::assertNull(ConfigManager::diaryConnectorId());

        $manager->set(ConfigManager::LLM_BACKGROUND_SMALL, $small['id']);
        $routing = $this->editor->llmRouting();
        self::assertSame($global['id'], $routing['conversation']['standard']['connector_id']);
        self::assertSame(['global', 'Standard'], [$routing['conversation']['standard']['source'], $routing['conversation']['standard']['mode_name']]);
        self::assertSame($small['id'], $routing['background'][ConfigManager::LLM_BACKGROUND_SMALL]['connector_id']);
        self::assertNull($routing['background'][ConfigManager::LLM_BACKGROUND_LARGE]['connector_id']);
        self::assertSame('unset', $routing['background'][ConfigManager::LLM_BACKGROUND_LARGE]['source']);
        self::assertSame($small['id'], $routing['background'][ConfigManager::LLM_PLAYER_RESPEECH]['connector_id']);
    }

    /** The same unassigned NPC follows Global edits and clears without a fallback profile. */
    public function testUnassignedNpcUsesGlobalConnectors(): void
    {
        $standard = $this->editor->create('llm-connector', ['driver' => 'openaijson', 'url' => 'http://127.0.0.1:9', 'model' => 'standard']);
        $fast = $this->editor->create('llm-connector', ['driver' => 'openaijson', 'url' => 'http://127.0.0.1:9', 'model' => 'fast']);
        $profile = $this->editor->create('profile', ['label' => 'Default fixture']);
        $standardMode = $this->chatMode('standard', 'Standard', $standard['id']);
        $fastMode = $this->chatMode('quick', 'Quick', $fast['id']);
        $this->chatMode('deep', 'Deep', null);
        $npc = $this->editor->create('npc', ['canonical_name' => 'Unassigned']);
        self::assertNull($npc['profile_id']);
        $read = fn (): array => [$this->editor->readSettings('npc', [(string) $npc['character_id']])['connectors'], $this->editor->globalConnectors()];
        [$connectors, $global] = $read();
        self::assertSame([$standard['id'], 'global'], [$connectors['Dialogue model']['connector_id'], $connectors['Dialogue model']['source']]);
        $ids = static fn (array $summaries): array => array_map(static fn (array $s): array => [$s['connector_id'] ?? null, $s['effective_mode'] ?? null], $summaries);
        $before = [$ids($connectors), $ids($global)];
        // Nothing chosen: nothing is made up.
        $this->editor->update('chat-mode', [(string) $standardMode['id']], ['connector_id' => null]);
        $this->editor->update('chat-mode', [(string) $fastMode['id']], ['connector_id' => null]);
        [$connectors, $global] = $read();
        foreach (['Dialogue model', 'standard', 'quick', 'deep', 'NPC voice'] as $label) {
            self::assertSame([null, 'unset', 'unset'], [$connectors[$label]['connector_id'], $connectors[$label]['source'], $connectors[$label]['readiness']['status']], $label);
        }
        self::assertSame([null, 'disabled'], [$connectors['Vision']['connector_id'], $connectors['Vision']['source']]);
        self::assertSame([null, 'unset'], [$global['Default dialogue model']['connector_id'], $global['Default dialogue model']['source']]);

        // Restoring the chat modes gives the same routes.
        $config = new ConfigManager();
        $this->editor->update('chat-mode', [(string) $standardMode['id']], ['connector_id' => $standard['id']]);
        $this->editor->update('chat-mode', [(string) $fastMode['id']], ['connector_id' => $fast['id']]);
        [$connectors, $global] = $read();
        self::assertSame($before, [$ids($connectors), $ids($global)]);
        self::assertSame([$fast['id'], 'quick', 'global', 'Quick'], [$connectors['quick']['connector_id'],
            $connectors['quick']['effective_mode'], $connectors['quick']['source'], $connectors['quick']['mode_name']]);
        // A mode with no connector falls back to Standard's.
        self::assertSame([$standard['id'], 'standard', 'global'], [$connectors['deep']['connector_id'],
            $connectors['deep']['effective_mode'], $connectors['deep']['source']]);
        self::assertSame('global', $global['Default dialogue model']['source']);
        self::assertSame([null, 'unset'], [$connectors['NPC voice']['connector_id'], $connectors['NPC voice']['source']]);
        // A profile's preview shows the same Global chat modes.
        $preview = $this->editor->readSettings('profile', [(string) $profile['id']])['connectors'];
        self::assertSame([null, 'unset'], [$preview['NPC voice']['connector_id'], $preview['NPC voice']['source']]);
        self::assertSame([$fast['id'], 'global'], [$preview['quick']['connector_id'], $preview['quick']['source']]);
        // The Global connector settings are ordinary editable settings.
        self::assertContains(ConfigManager::NPC_TTS_CONNECTOR_ID, array_column($config->definitions(), 'key'));

        $this->editor->delete('profile', [(string) $profile['id']]);
    }

    /**
     * An NPC's diary connector is only the one stored on its assigned ordinary profile.
     *
     * The default profile, a chat mode, NPC Defaults
     * and a diary id left in profile metadata do not fill it in.
     */
    public function testNpcSettingsDiaryConnectorFollowsTheAssignedProfileOnly(): void
    {
        $dialogue = $this->editor->create('llm-connector', ['driver' => 'openaijson', 'url' => 'http://127.0.0.1:9', 'model' => 'dialogue']);
        $diary = $this->editor->create('llm-connector', ['driver' => 'openaijson', 'url' => 'http://127.0.0.1:9', 'model' => 'diary']);
        $other = $this->editor->create('llm-connector', ['driver' => 'openaijson', 'url' => 'http://127.0.0.1:9', 'model' => 'other-diary']);
        $router = $this->editor->create('llm-connector', ['driver' => 'openaijson', 'url' => 'http://127.0.0.1:9', 'model' => DecisionModelDriver::ROUTER_MODEL]);
        $legacy = $this->editor->create('profile', [
            'label' => 'Legacy default', 'diary_connector_id' => $other['id'],
        ]);
        $assigned = $this->editor->create('profile', [
            'label' => 'Assigned', 'diary_connector_id' => $diary['id'],
        ]);
        $defaults = $this->editor->create('profile', ['label' => 'Hollow defaults', 'diary_connector_id' => $other['id']]);
        $connection = Database::getEntityManager()->getConnection();
        $connection->executeStatement(
            "UPDATE core_profiles SET settings_role = 'npc_defaults', metadata = :metadata WHERE id = :id",
            ['metadata' => json_encode(['diary_connector_id' => $other['id']], JSON_THROW_ON_ERROR), 'id' => $defaults['id']]
        );
        $connection->executeStatement(
            'UPDATE core_profiles SET metadata = :metadata WHERE id = :id',
            ['metadata' => json_encode(['diary_connector_id' => $other['id']], JSON_THROW_ON_ERROR), 'id' => $assigned['id']]
        );
        Database::getEntityManager()->clear();
        $this->chatMode('standard', 'Standard', $dialogue['id']);
        $npc = $this->editor->create('npc', ['canonical_name' => 'Diary', 'profile_id' => $assigned['id']]);
        $bare = $this->editor->create('npc', ['canonical_name' => 'Bare']);

        $connectors = $this->editor->readSettings('npc', [(string) $npc['character_id']])['connectors'];
        $summary = $connectors['diary_connector_id'];
        self::assertSame([
            $diary['id'], 'npc_profile', $assigned['id'], 'llm', 'configured', false,
        ], [
            $summary['connector_id'], $summary['source'], $summary['profile_id'], $summary['type'],
            $summary['readiness']['status'], $summary['readiness']['provider_tested'],
        ]);
        self::assertSame($dialogue['id'], $connectors['standard']['connector_id']);
        foreach (['url', 'api_key', 'prompt', 'driver', 'requested_mode'] as $hidden) {
            self::assertArrayNotHasKey($hidden, $summary);
        }

        $none = $this->editor->readSettings('npc', [(string) $bare['character_id']])['connectors']['diary_connector_id'];
        self::assertSame([null, 'unset', null, 'unset'], [
            $none['connector_id'], $none['source'], $none['profile_id'], $none['readiness']['status'],
        ]);

        $this->editor->update('profile', [(string) $assigned['id']], ['diary_connector_id' => null]);
        $cleared = $this->editor->readSettings('npc', [(string) $npc['character_id']])['connectors'];
        self::assertSame([null, 'unset', 'unset'], [
            $cleared['diary_connector_id']['connector_id'], $cleared['diary_connector_id']['source'],
            $cleared['diary_connector_id']['readiness']['status'],
        ]);
        self::assertSame($dialogue['id'], $cleared['Dialogue model']['connector_id']);
        // Without one on the profile, the global diary model is used.
        (new \Chim\Managers\ConfigManager\ConfigManager())->set(\Chim\Managers\ConfigManager\ConfigManager::DIARY_CONNECTOR_ID, $other['id']);
        $global = $this->editor->readSettings('npc', [(string) $npc['character_id']])['connectors']['diary_connector_id'];
        self::assertSame([$other['id'], 'global'], [$global['connector_id'], $global['source']]);
        (new \Chim\Managers\ConfigManager\ConfigManager())->set(\Chim\Managers\ConfigManager\ConfigManager::DIARY_CONNECTOR_ID, null, present: false);

        $this->editor->update('profile', [(string) $assigned['id']], ['diary_connector_id' => $router['id']]);
        $decision = $this->editor->readSettings('npc', [(string) $npc['character_id']])['connectors']['diary_connector_id'];
        self::assertSame([$router['id'], 'incomplete'], [$decision['connector_id'], $decision['readiness']['status']]);

        self::assertArrayNotHasKey('diary_connector_id', $this->editor->readSettings('profile', [(string) $assigned['id']])['connectors']);
        self::assertArrayNotHasKey('diary_connector_id', $this->editor->globalConnectors());
    }

    /**
     * The retired skills column is kept in the table but never described, returned, searched, ordered on or written.
     */
    public function testRetiredSkillsColumnIsInvisibleAndUnwritable(): void
    {
        $npc = $this->editor->describe('npc');
        self::assertNotContains('skills', array_column($npc['fields'], 'name'));
        self::assertArrayNotHasKey('skills', $npc['json_schema']['properties']);

        $created = $this->editor->create('npc', ['canonical_name' => 'Lydia']);
        $id = $created['character_id'];
        self::assertArrayNotHasKey('skills', $created);
        $connection = Database::getEntityManager()->getConnection();
        $connection->executeStatement("UPDATE core_npc SET skills = 'Legacy archery' WHERE character_id = :id", ['id' => $id]);
        Database::getEntityManager()->clear();
        self::assertArrayNotHasKey('skills', $this->editor->read('npc', [(string) $id]));
        self::assertArrayNotHasKey('skills', $this->editor->list('npc', [])['items'][0]);
        self::assertSame(0, $this->editor->list('npc', ['q' => 'archery'])['total']);

        $this->assertEditError(400, fn () => $this->editor->create('npc', ['canonical_name' => 'B', 'skills' => 'x']));
        $this->assertEditError(400, fn () => $this->editor->update('npc', [(string) $id], ['skills' => null]));
        $this->assertEditError(400, fn () => $this->editor->list('npc', ['filter' => ['skills' => 'x']]));
        $this->assertEditError(400, fn () => $this->editor->list('npc', ['order' => 'skills']));

        // Saving the whole record as read keeps the legacy text, which the prompt shows after the background.
        $this->editor->update('npc', [(string) $id], ['personality' => 'Loyal'] + $this->editor->read('npc', [(string) $id]));
        self::assertSame('Legacy archery', $connection->fetchOne('SELECT skills FROM core_npc WHERE character_id = :id', ['id' => $id]));
        Database::getEntityManager()->clear();
        self::assertSame("Expertise:\nLegacy archery", Npc::findByCharacterId($id)?->getProfileTexts()['bio']);
    }

    /**
     * Background Life goals are their own text column. Dialogue goals, metadata and extended_data stay as saved beside them.
     */
    public function testBackgroundLifeGoalsStayApartFromDialogueGoalsAndRawMetadata(): void
    {
        $npc = $this->editor->describe('npc');
        $field = array_column($npc['fields'], null, 'name')['background_life_goals'];
        self::assertSame([
            'string', true, true, true, NpcProfileValues::MAX_BACKGROUND_LIFE_GOALS_LENGTH,
        ], [
            $field['type'], $field['nullable'], $field['writable_on_create'], $field['writable_on_update'], $field['max_length'],
        ]);
        self::assertSame(
            ['type' => ['string', 'null'], 'maxLength' => NpcProfileValues::MAX_BACKGROUND_LIFE_GOALS_LENGTH],
            $npc['json_schema']['properties']['background_life_goals']
        );

        $goals = [['id' => 'brother', 'text' => 'Find my brother.', 'status' => 'active']];
        $created = $this->editor->create('npc', [
            'canonical_name' => 'Lydia',
            'goals' => $goals,
            'personality' => 'Loyal',
            'background_life_goals' => 'Mind the forge.',
            'metadata' => ['active' => true, 'voice_type_rid' => 'Skyrim.esm:123', 'background_life_goals' => 'From metadata'],
            'extended_data' => ['state' => ['activity' => 'Idle'], 'kept' => 1, 'background_life_goals' => 'From extended data'],
        ]);
        $id = (string) $created['character_id'];
        self::assertSame('Mind the forge.', $created['background_life_goals']);
        self::assertSame($goals, $created['goals']);
        self::assertSame(['active' => true, 'voice_type_rid' => 'Skyrim.esm:123'], $created['metadata']);
        self::assertSame(['state' => ['activity' => 'Idle'], 'kept' => 1], $created['extended_data']);
        self::assertArrayNotHasKey('background_life_goals', Npc::findByCharacterId((int) $id)?->getProfileTexts() ?? []);
        self::assertSame('- Find my brother.', Npc::findByCharacterId((int) $id)?->getProfileTexts()['goals']);
        self::assertSame('Mind the forge.', Npc::findByCharacterId((int) $id)?->getBackgroundLifeGoals());

        $cleared = $this->editor->update('npc', [$id], ['background_life_goals' => '   ']);
        self::assertNull($cleared['background_life_goals']);
        self::assertSame($goals, $cleared['goals']);
        self::assertSame(['active' => true, 'voice_type_rid' => 'Skyrim.esm:123'], $cleared['metadata']);
        self::assertSame(['state' => ['activity' => 'Idle'], 'kept' => 1], $cleared['extended_data']);
        self::assertNull($this->editor->update('npc', [$id], ['background_life_goals' => null])['background_life_goals']);

        $saved = $this->editor->update('npc', [$id], ['background_life_goals' => 'Sell the hides.']);
        $stale = $this->editor->update('npc', [$id], [
            'metadata' => ['active' => false, 'background_life_goals' => 'Stale metadata'],
            'expected_metadata' => $saved['metadata_revision'],
            'extended_data' => ['state' => ['activity' => 'Idle'], 'kept' => 1, 'background_life_goals' => 'Stale document'],
            'goals' => $goals,
        ]);
        self::assertSame('Sell the hides.', $stale['background_life_goals']);
        self::assertSame(['active' => false], $stale['metadata']);
        self::assertSame(['state' => ['activity' => 'Idle'], 'kept' => 1], $stale['extended_data']);
        self::assertSame($goals, $stale['goals']);

        $replaced = $this->editor->update('npc', [$id], [
            'background_life_goals' => 'New plan',
            'metadata' => ['active' => false, 'background_life_goals' => 'Still stale'],
            'expected_metadata' => $stale['metadata_revision'],
        ]);
        self::assertSame(['New plan', ['active' => false], 'Loyal'], [$replaced['background_life_goals'], $replaced['metadata'], $replaced['personality']]);

        $long = str_repeat('é', NpcProfileValues::MAX_BACKGROUND_LIFE_GOALS_LENGTH);
        self::assertSame($long, $this->editor->update('npc', [$id], ['background_life_goals' => $long])['background_life_goals']);
        $storedLong = $long . 'é';
        Database::getEntityManager()->getConnection()->executeStatement(
            'UPDATE core_npc SET background_life_goals = :goals WHERE character_id = :id',
            ['goals' => $storedLong, 'id' => (int) $id]
        );
        Database::getEntityManager()->clear();
        $roundTrip = $this->editor->read('npc', [$id]);
        self::assertSame($storedLong, $this->editor->update('npc', [$id], $roundTrip)['background_life_goals']);
        self::assertSame($goals, $this->editor->read('npc', [$id])['goals']);

        foreach ([$long . 'extra', 12, ['Mind the forge.'], true] as $invalid) {
            $this->assertEditError(400, fn () => $this->editor->update('npc', [$id], ['background_life_goals' => $invalid]));
        }
        $this->assertEditError(400, fn () => $this->editor->update('npc', [$id], ['background_life_goals' => "Mind\0the forge."]));
        $unchanged = $this->editor->read('npc', [$id]);
        self::assertSame($storedLong, $unchanged['background_life_goals']);
        self::assertSame($goals, $unchanged['goals']);
        self::assertSame(['active' => false], $unchanged['metadata']);
        self::assertArrayNotHasKey('background_life_goals', $unchanged['metadata']);
        self::assertArrayNotHasKey('background_life_goals', $unchanged['extended_data']);
    }

    /**
     * Goals are a validated list of {id, text, status}; legacy free text can only be kept unchanged.
     */
    public function testGoalsAreStructuredAndValidated(): void
    {
        $schema = $this->editor->describe('npc')['json_schema']['properties']['goals'];
        self::assertSame('array', $schema['oneOf'][1]['type']);
        self::assertSame(['active', 'completed', 'abandoned'], $schema['oneOf'][1]['items']['properties']['status']['enum']);

        $goals = [['id' => 'find-brother', 'text' => 'Find my brother.', 'status' => 'active']];
        $created = $this->editor->create('npc', ['canonical_name' => 'Lydia', 'goals' => $goals]);
        $id = (string) $created['character_id'];
        self::assertSame($goals, $created['goals']);
        self::assertSame("- Find my brother.", Npc::findByCharacterId((int) $id)?->getProfileTexts()['goals']);

        $done = [['status' => 'completed', 'text' => 'Find my brother.', 'id' => 'find-brother']];
        self::assertSame(
            [['id' => 'find-brother', 'text' => 'Find my brother.', 'status' => 'completed']],
            $this->editor->update('npc', [$id], ['goals' => $done])['goals']
        );
        // Only active goals reach the prompt; the others stay stored and editable.
        self::assertNull(Npc::findByCharacterId((int) $id)?->getProfileTexts()['goals']);
        foreach ([
            'free text' => 'Find my brother',
            'object' => ['id' => 'a', 'text' => 'b', 'status' => 'active'],
            'missing status' => [['id' => 'a', 'text' => 'b']],
            'extra key' => [['id' => 'a', 'text' => 'b', 'status' => 'active', 'note' => 'x']],
            'bad id' => [['id' => 'Bad Id', 'text' => 'b', 'status' => 'active']],
            'duplicate id' => [['id' => 'a', 'text' => 'b', 'status' => 'active'], ['id' => 'a', 'text' => 'c', 'status' => 'active']],
            'blank text' => [['id' => 'a', 'text' => '  ', 'status' => 'active']],
            'long text' => [['id' => 'a', 'text' => str_repeat('x', 501), 'status' => 'active']],
            'unknown status' => [['id' => 'a', 'text' => 'b', 'status' => 'done']],
            'too many' => array_map(static fn (int $n): array => ['id' => "g{$n}", 'text' => 't', 'status' => 'active'], range(1, 21)),
        ] as $case => $value) {
            $message = $this->assertEditError(400, fn () => $this->editor->update('npc', [$id], ['goals' => $value]));
            self::assertStringContainsString("Column 'goals'", $message, $case);
        }
        $this->assertEditError(400, fn () => $this->editor->create('npc', ['canonical_name' => 'B', 'goals' => 'free text']));
        self::assertNull($this->editor->update('npc', [$id], ['goals' => null])['goals']);

        // Free text from before the upgrade is read back as a string, saved unchanged, and never changed into other text.
        Database::getEntityManager()->getConnection()->executeStatement(
            'UPDATE core_npc SET goals = :goals WHERE character_id = :id',
            ['goals' => json_encode("Legacy\nfree text"), 'id' => $id]
        );
        Database::getEntityManager()->clear();
        $record = $this->editor->read('npc', [$id]);
        self::assertSame("Legacy\nfree text", $record['goals']);
        self::assertSame("Legacy\nfree text", $this->editor->update('npc', [$id], $record)['goals']);
        self::assertSame("Legacy\nfree text", Npc::findByCharacterId((int) $id)?->getProfileTexts()['goals']);
        $this->assertEditError(400, fn () => $this->editor->update('npc', [$id], ['goals' => 'Legacy free text, edited']));
    }

    /**
     * Custom is a described, nullable text field of an NPC: omitted it is kept, null or blank clears it, bad text writes nothing.
     */
    public function testNpcCustomIsAVirtualFieldKeptUnlessGiven(): void
    {
        $npc = $this->editor->describe('npc');
        $field = array_values(array_filter($npc['fields'], static fn (array $field): bool => $field['name'] === 'custom'))[0];
        self::assertSame(['text', true, true, true, 4000], [$field['db_type'], $field['nullable'], $field['writable_on_create'], $field['writable_on_update'], $field['max_length']]);
        self::assertSame(['type' => ['string', 'null'], 'maxLength' => 4000], $npc['json_schema']['properties']['custom']);

        $id = (string) $this->editor->create('npc', ['canonical_name' => 'Lydia', 'custom' => 'Calls the player "my Thane".'])['character_id'];
        $other = (string) $this->editor->create('npc', ['canonical_name' => 'Lydia'])['character_id'];
        self::assertNull($this->editor->read('npc', [$other])['custom']);
        self::assertSame('Calls the player "my Thane".', $this->editor->read('npc', [$id])['custom']);
        self::assertSame('Calls the player "my Thane".', $this->editor->update('npc', [$id], ['personality' => 'Loyal'])['custom']);
        // A whole record read back saves unchanged, as the UI form sends it.
        self::assertSame('Calls the player "my Thane".', $this->editor->update('npc', [$id], $this->editor->read('npc', [$id]))['custom']);
        // Two NPCs of the same name each list their own Custom text.
        self::assertSame(
            [(int) $id => 'Calls the player "my Thane".', (int) $other => null],
            array_column($this->editor->list('npc', ['order' => 'character_id'])['items'], 'custom', 'character_id')
        );
        self::assertSame(0, $this->editor->list('npc', ['q' => 'Thane'])['total']);
        $this->assertEditError(400, fn () => $this->editor->list('npc', ['filter' => ['custom' => 'x']]));
        $this->assertEditError(400, fn () => $this->editor->list('npc', ['order' => 'custom']));

        foreach (['too long' => str_repeat('é', 4001), 'NUL' => "a\0b", 'not UTF-8' => "\xC3\x28", 'not text' => ['x']] as $case => $value) {
            $message = $this->assertEditError(400, fn () => $this->editor->update('npc', [$id], ['personality' => 'Changed', 'custom' => $value]));
            self::assertStringContainsString("Column 'custom'", $message, $case);
        }
        self::assertSame('Loyal', $this->editor->read('npc', [$id])['personality']);
        self::assertSame(str_repeat('é', 4000), $this->editor->update('npc', [$id], ['custom' => str_repeat('é', 4000)])['custom']);

        self::assertNull($this->editor->update('npc', [$id], ['custom' => " \n "])['custom']);
        $this->editor->update('npc', [$id], ['custom' => 'Again']);
        self::assertNull($this->editor->update('npc', [$id], ['custom' => null])['custom']);
        self::assertNull(Npc::findByCharacterId((int) $id)?->getProfileTexts()['custom']);
    }

    /**
     * The individual memory bank is a typed NPC boolean. True stores 1, false removes the key, and leaving it out keeps the key.
     */
    public function testIndividualMemoryEnabledIsTypedOnTheNpcSave(): void
    {
        $npc = $this->editor->describe('npc');
        $field = array_column($npc['fields'], null, 'name')['individual_memory_enabled'];
        self::assertSame(
            ['boolean', false, false, true, true, false],
            [$field['type'], $field['nullable'], $field['required_on_create'], $field['writable_on_create'], $field['writable_on_update'], $field['default']]
        );
        self::assertSame(['type' => 'boolean', 'default' => false], $npc['json_schema']['properties']['individual_memory_enabled']);

        $profile = $this->editor->create('profile', [
            'label' => 'House',
            'metadata' => ['individual_memory_enabled' => 1],
        ]);
        $created = $this->editor->create('npc', [
            'canonical_name' => 'Lydia',
            'profile_id' => $profile['id'],
            'extended_data' => ['individual_memory_enabled' => 1, 'note' => 'keep'],
        ]);
        $id = (string) $created['character_id'];
        self::assertFalse($created['individual_memory_enabled']);
        self::assertSame(['note' => 'keep'], $created['extended_data']);

        $enabled = $this->editor->create('npc', [
            'canonical_name' => 'Aela',
            'individual_memory_enabled' => true,
            'extended_data' => ['individual_memory_enabled' => false, 'note' => 'keep', 'dynamic_biography' => ['text' => 'Current']],
        ]);
        self::assertTrue($enabled['individual_memory_enabled']);
        self::assertSame(1, $enabled['extended_data']['individual_memory_enabled']);
        self::assertSame('keep', $enabled['extended_data']['note']);
        self::assertSame(['text' => 'Current'], $enabled['extended_data']['dynamic_biography']);

        $connection = Database::getEntityManager()->getConnection();
        $stored = static function (int $characterId) use ($connection): ?object {
            $raw = $connection->fetchOne('SELECT extended_data FROM core_npc WHERE character_id = :id', ['id' => $characterId]);
            if (!is_string($raw)) {
                return null;
            }
            $document = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);

            return is_object($document) ? $document : null;
        };
        $worker = (object) [
            'note' => 'Stay',
            'middle_term_memory' => (object) ['0' => 'Kept', '1' => 'Latest'],
            'dynamic_biography' => (object) ['text' => 'Current'],
            'individual_memory_enabled' => true,
        ];
        $connection->executeStatement(
            'UPDATE core_npc SET extended_data = :document WHERE character_id = :id',
            ['document' => json_encode($worker, JSON_THROW_ON_ERROR), 'id' => (int) $id]
        );
        Database::getEntityManager()->clear();
        $legacy = $this->editor->read('npc', [$id]);
        self::assertFalse($legacy['individual_memory_enabled']);
        self::assertTrue($legacy['extended_data']['individual_memory_enabled']);

        // A biography save, the same route reset and import use, does not touch the key.
        $biography = $this->editor->update('npc', [$id], [
            'personality' => 'Loyal',
            'npc_static_bio' => 'Sworn to carry burdens.',
            'goals' => [['id' => 'watch', 'text' => 'Watch the door.', 'status' => 'active']],
        ]);
        self::assertFalse($biography['individual_memory_enabled']);
        self::assertSame('Loyal', $biography['personality']);
        self::assertTrue($stored((int) $id)->individual_memory_enabled);
        self::assertSame('Kept', $stored((int) $id)->middle_term_memory->{'0'});

        // An older editor can post the whole raw document. Its copy of the switch is ignored.
        // Worker documents already locked on the row stay, including one the posted document omits.
        $turnedOn = $this->editor->update('npc', [$id], ['individual_memory_enabled' => true]);
        self::assertTrue($turnedOn['individual_memory_enabled']);
        self::assertSame(1, $stored((int) $id)->individual_memory_enabled);
        self::assertSame('Latest', $stored((int) $id)->middle_term_memory->{'1'});
        self::assertSame('Current', $stored((int) $id)->dynamic_biography->text);
        $draft = $this->editor->read('npc', [$id])['extended_data'];
        $connection->executeStatement(
            'UPDATE core_npc SET extended_data = :document WHERE character_id = :id',
            ['document' => json_encode([
                'note' => 'Stay',
                'middle_term_memory' => (object) ['0' => 'Kept', '1' => 'Edited meanwhile'],
                'dynamic_biography' => (object) ['text' => 'Newer'],
                'individual_memory_enabled' => 1,
            ], JSON_THROW_ON_ERROR), 'id' => (int) $id]
        );
        Database::getEntityManager()->clear();
        $draft['note'] = 'Copied';
        $draft['individual_memory_enabled'] = false;
        unset($draft['dynamic_biography']);
        $copied = $this->editor->update('npc', [$id], ['extended_data' => $draft]);
        self::assertTrue($copied['individual_memory_enabled']);
        self::assertSame(1, $copied['extended_data']['individual_memory_enabled']);
        self::assertSame('Copied', $copied['extended_data']['note']);
        self::assertSame('Edited meanwhile', $stored((int) $id)->middle_term_memory->{'1'});
        self::assertSame('Newer', $stored((int) $id)->dynamic_biography->text);

        $cleared = $this->editor->update('npc', [$id], [
            'individual_memory_enabled' => false,
            'extended_data' => ['individual_memory_enabled' => 1, 'note' => 'After'],
        ]);
        self::assertFalse($cleared['individual_memory_enabled']);
        self::assertSame('After', $cleared['extended_data']['note']);
        self::assertArrayNotHasKey('individual_memory_enabled', $cleared['extended_data']);
        self::assertSame('Edited meanwhile', $stored((int) $id)->middle_term_memory->{'1'});
        self::assertSame('After', $stored((int) $id)->note);

        self::assertTrue($this->editor->update('npc', [$id], ['individual_memory_enabled' => true])['individual_memory_enabled']);
        $roundTrip = $this->editor->read('npc', [$id]);
        self::assertSame(1, $this->editor->update('npc', [$id], $roundTrip)['extended_data']['individual_memory_enabled']);
        self::assertSame(
            [(int) $id => true, (int) $enabled['character_id'] => true],
            array_column($this->editor->list('npc', ['order' => 'character_id'])['items'], 'individual_memory_enabled', 'character_id')
        );
        $this->assertEditError(400, fn () => $this->editor->list('npc', ['filter' => ['individual_memory_enabled' => '1']]));
        $this->assertEditError(400, fn () => $this->editor->list('npc', ['order' => 'individual_memory_enabled']));

        foreach (['number' => 1, 'null' => null, 'text' => 'true'] as $case => $value) {
            $message = $this->assertEditError(400, fn () => $this->editor->update('npc', [$id], [
                'personality' => 'Changed',
                'individual_memory_enabled' => $value,
            ]));
            self::assertStringContainsString("Column 'individual_memory_enabled'", $message, $case);
        }
        self::assertSame('Loyal', $this->editor->read('npc', [$id])['personality']);
        self::assertTrue($this->editor->read('npc', [$id])['individual_memory_enabled']);
        $this->assertEditError(400, fn () => $this->editor->update('npc', [$id], [
            'individual_memory_enabled' => true,
            'goals' => 'free text',
        ]));
        self::assertSame('Watch the door.', $this->editor->read('npc', [$id])['goals'][0]['text']);
        $this->assertEditError(400, fn () => $this->editor->create('npc', [
            'canonical_name' => 'Balgruuf',
            'individual_memory_enabled' => true,
            'extended_data' => ['a list'],
        ]));
        self::assertSame(0, $this->editor->list('npc', ['q' => 'Balgruuf'])['total']);
    }

    /**
     * Runs an edit that must fail, checks the status it reports, and returns its message.
     */
    /**
     * Assignment rule tools: a preview names the rule above that takes some NPCs, a stale reorder is refused,
     * and apply changes only NPCs still as listed and unlocked, then undo puts them back once.
     */
    public function testAssignmentRuleToolsOnPostgres(): void
    {
        $schema = PostgresTestSchema::create();
        if ($schema === null) {
            self::markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        try {
            $connection = $schema->connection;
            $editor = new EntityEditor(Database::getEntityManager());
            $ladder = new NpcProfileRuleLadder($connection);
            $profile = static fn (string $label): int => (int) $connection->fetchOne('INSERT INTO core_profiles (label) VALUES (?) RETURNING id', [$label]);
            $guard = $profile('Guard');
            $companion = $profile('Companion');
            $faction = (int) $connection->fetchOne(
                "INSERT INTO core_faction (plugin, local_formid, game_name) VALUES ('skyrim.esm', '0002BE3B', 'GuardDialogueFaction') RETURNING id"
            );
            $npc = static function (string $name, string $race, bool $isGuard, int $lock = 0) use ($connection, $faction): int {
                $id = (int) $connection->fetchOne(
                    "INSERT INTO core_npc (canonical_name, metadata, lock_profile) VALUES (?, '{}', ?) RETURNING character_id",
                    [$name, $lock]
                );
                $connection->insert('core_npc_actor', ['character_id' => $id, 'plugin' => '', 'refid' => sprintf('FF%06X', $id), 'name' => $name, 'race' => $race]);
                if ($isGuard) {
                    $connection->insert('core_npc_faction', ['character_id' => $id, 'faction_id' => $faction]);
                }

                return $id;
            };
            $hadvar = $npc('Hadvar', 'NordRace', true);
            $ralof = $npc('Ralof', 'NordRace', false);
            $locked = $npc('Locked Guard', 'ImperialRace', true, 1);
            $guards = $editor->create('npc-profile-rule', ['label' => 'Guards', 'priority' => 10, 'profile_id' => $guard, 'faction' => 'GuardDialogueFaction']);
            $nords = $editor->create('npc-profile-rule', ['label' => 'Nords', 'priority' => 20, 'profile_id' => $companion, 'race' => 'NordRace']);

            $preview = $ladder->preview(['draft' => ['id' => $guards['id'], 'faction' => 'skyrim.esm|0002be3b', 'profile_id' => $guard, 'priority' => 10]]);
            self::assertSame(3, $preview['known']);
            self::assertSame([2, 1], [$preview['draft']['matches'], $preview['draft']['decides']]);
            self::assertSame([['id' => $nords['id'], 'label' => 'Nords', 'count' => 1]], $preview['draft']['taken_by']);

            $this->assertEditError(409, fn () => $ladder->order(['rules' => [['id' => $guards['id'], 'priority' => 99], ['id' => $nords['id'], 'priority' => 20]]]));
            self::assertSame(
                [['id' => $guards['id'], 'priority' => 20], ['id' => $nords['id'], 'priority' => 10]],
                $ladder->order(['rules' => [['id' => $guards['id'], 'priority' => 10], ['id' => $nords['id'], 'priority' => 20]]])['rules']
            );

            $plan = $ladder->applyPreview(['include_assigned' => false]);
            self::assertSame([$hadvar, $ralof], array_column($plan['items'], 'character_id'));
            self::assertSame([$locked], array_column($plan['locked'], 'character_id'));
            // Ralof's profile is picked by hand after the list was read, so apply leaves him alone.
            $connection->executeStatement('UPDATE core_npc SET profile_id = ? WHERE character_id = ?', [$guard, $ralof]);
            $rows = array_map(static fn (array $item): array => [
                'character_id' => $item['character_id'], 'expected_profile_id' => $item['profile_id'], 'profile_id' => $item['new_profile_id'],
            ], $plan['items']);
            $rows[] = ['character_id' => $locked, 'expected_profile_id' => null, 'profile_id' => $guard];
            $result = $editor->applyProfileRules(['rows' => $rows]);
            self::assertSame([$hadvar], array_column($result['changed'], 'character_id'));
            self::assertSame(['changed', 'locked'], array_column($result['skipped'], 'reason'));
            self::assertSame($guard, (int) $connection->fetchOne('SELECT profile_id FROM core_npc WHERE character_id = ?', [$hadvar]));

            $undo = ['undo' => true, 'rows' => [['character_id' => $hadvar, 'expected_profile_id' => $guard, 'profile_id' => null]]];
            self::assertSame([$hadvar], array_column($editor->applyProfileRules($undo)['changed'], 'character_id'));
            self::assertNull($connection->fetchOne('SELECT profile_id FROM core_npc WHERE character_id = ?', [$hadvar]));
            self::assertSame('changed', $editor->applyProfileRules($undo)['skipped'][0]['reason']);
            $this->assertEditError(400, fn () => $editor->applyProfileRules(['rows' => array_fill(0, NpcProfileRuleLadder::APPLY_MAX + 1, $rows[0])]));
        } finally {
            $schema->drop();
        }
    }

    /**
     * Starter profiles: Create makes the Followers starter and its rule once, renames it beside a user's own
     * "Followers", sets the follower profile only when empty, refuses a stale preview, never touches an edited starter,
     * and Remove keeps a starter NPCs still use. No visible default profile is created and Global stays the fallback.
     */
    public function testProfileStartersOnPostgres(): void
    {
        $schema = PostgresTestSchema::create();
        if ($schema === null) {
            self::markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        try {
            $connection = $schema->connection;
            $starters = new ProfileStarters($connection);
            $config = new ConfigManager();
            $named = static fn (): int => (int) $connection->fetchOne('SELECT COUNT(*) FROM core_profiles WHERE settings_role IS NULL');
            $before = $named();
            $roles = $connection->fetchAllAssociative('SELECT id, settings_role FROM core_profiles WHERE settings_role IS NOT NULL ORDER BY id');
            $mine = (int) $connection->fetchOne("INSERT INTO core_profiles (label) VALUES ('followers') RETURNING id");
            $other = (int) $connection->fetchOne("INSERT INTO core_profiles (label) VALUES ('Lydia') RETURNING id");
            $faction = (int) $connection->fetchOne(
                "INSERT INTO core_faction (plugin, local_formid, game_name) VALUES ('Skyrim.esm', '0005C84D', 'PotentialFollowerFaction') RETURNING id"
            );
            $npc = static function (string $name, bool $follower) use ($connection, $faction): int {
                $id = (int) $connection->fetchOne("INSERT INTO core_npc (canonical_name, metadata) VALUES (?, '{}') RETURNING character_id", [$name]);
                $connection->insert('core_npc_actor', ['character_id' => $id, 'plugin' => '', 'refid' => sprintf('FF%06X', $id), 'name' => $name, 'race' => 'NordRace']);
                if ($follower) {
                    $connection->insert('core_npc_faction', ['character_id' => $id, 'faction_id' => $faction]);
                }

                return $id;
            };
            $lydia = $npc('Lydia', true);
            $npc('Belethor', false);

            $preview = $starters->preview([]);
            self::assertSame(['companion'], array_column($preview['profiles'], 'key'));
            self::assertSame(['missing', 'Followers (starter)'], [$preview['profiles'][0]['status'], $preview['profiles'][0]['label']]);
            self::assertSame([['missing', 1]], array_map(static fn (array $rule): array => [$rule['status'], $rule['matches']], $preview['rules']));
            self::assertSame([2, 'empty'], [$preview['known'], $preview['follower']['status']]);
            $this->assertEditError(400, fn () => $starters->create(['expected_revision' => 'nope']));
            $this->assertEditError(400, fn () => $starters->preview(['extra' => true]));

            // A profile renamed after the preview makes the preview stale.
            $connection->executeStatement("UPDATE core_profiles SET label = 'Followers (starter)' WHERE id = ?", [$other]);
            $this->assertEditError(409, fn () => $starters->create(['expected_revision' => $preview['revision']]));
            $connection->executeStatement("UPDATE core_profiles SET label = 'Lydia' WHERE id = ?", [$other]);

            $done = $starters->create(['expected_revision' => $starters->preview([])['revision']]);
            self::assertCount(1, $done['created']);
            $companion = $done['created'][0]['id'];
            self::assertSame('Followers (starter)', $done['created'][0]['label']);
            self::assertSame(['Possible followers'], array_column($done['rules_created'], 'label'));
            self::assertSame($companion, $done['follower_profile_id']);
            self::assertSame($companion, $config->get(ConfigManager::FOLLOWER_PROFILE_ID));
            self::assertSame($before + 3, $named());
            self::assertSame('followers', (string) $connection->fetchOne('SELECT label FROM core_profiles WHERE id = ?', [$mine]));
            $metadata = json_decode((string) $connection->fetchOne('SELECT metadata FROM core_profiles WHERE id = ?', [$companion]), true);
            self::assertSame(['key' => 'companion', 'version' => 4], $metadata['starter']);
            self::assertEqualsCanonicalizing(ProfileStarters::PROFILES['companion']['settings'], $metadata['settings']);
            self::assertTrue($metadata['settings']['dialogue.private_thoughts.enabled']);
            self::assertTrue($metadata['settings']['diary.auto.enabled']);
            self::assertSame(
                ['skyrim.esm|0005C84D', 100, $companion],
                array_values(array_map(static fn (mixed $value): mixed => is_numeric($value) ? (int) $value : $value,
                    $connection->fetchAssociative('SELECT faction, priority, profile_id FROM core_npc_profile_rule')))
            );
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM core_npc WHERE profile_id IS NOT NULL'));
            self::assertSame($roles, $connection->fetchAllAssociative('SELECT id, settings_role FROM core_profiles WHERE settings_role IS NOT NULL ORDER BY id'));

            // Running it again changes nothing.
            $again = $starters->create(['expected_revision' => $done['preview']['revision']]);
            self::assertSame([[], [], [], null], [$again['created'], $again['updated'], $again['rules_created'], $again['follower_profile_id']]);
            self::assertSame($before + 3, $named());
            self::assertSame('ready', $again['preview']['profiles'][0]['status']);

            // A deleted rule comes back; the follower profile the user picked meanwhile stays.
            $connection->executeStatement('DELETE FROM core_npc_profile_rule');
            $config->set(ConfigManager::FOLLOWER_PROFILE_ID, $other);
            // An edited starter is never overwritten.
            $metadata['settings']['context.max_events'] = 55;
            $connection->executeStatement('UPDATE core_profiles SET metadata = CAST(? AS jsonb) WHERE id = ?', [json_encode($metadata), $companion]);
            $preview = $starters->preview([]);
            self::assertSame(['edited', 'other'], [$preview['profiles'][0]['status'], $preview['follower']['status']]);
            $again = $starters->create(['expected_revision' => $preview['revision']]);
            self::assertSame([[], 1, null], [$again['updated'], count($again['rules_created']), $again['follower_profile_id']]);
            self::assertSame($other, $config->get(ConfigManager::FOLLOWER_PROFILE_ID));
            self::assertStringContainsString('55', (string) $connection->fetchOne('SELECT metadata FROM core_profiles WHERE id = ?', [$companion]));

            // Remove keeps the starter Lydia uses, then deletes it once she has another profile.
            $config->set(ConfigManager::FOLLOWER_PROFILE_ID, $companion);
            $connection->executeStatement('UPDATE core_npc SET profile_id = ? WHERE character_id = ?', [$companion, $lydia]);
            $removed = $starters->remove(['expected_revision' => $starters->preview([])['revision']]);
            self::assertSame([1, [], false], [$removed['rules_removed'], $removed['removed'], $removed['follower_cleared']]);
            self::assertSame([['npcs', 1]], array_map(static fn (array $kept): array => [$kept['reason'], $kept['npcs']], $removed['kept']));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM core_npc_profile_rule'));
            $connection->executeStatement('UPDATE core_npc SET profile_id = NULL WHERE character_id = ?', [$lydia]);
            $removed = $starters->remove(['expected_revision' => $removed['preview']['revision']]);
            self::assertSame([[$companion], true], [array_column($removed['removed'], 'id'), $removed['follower_cleared']]);
            self::assertNull($config->get(ConfigManager::FOLLOWER_PROFILE_ID));
            self::assertSame($before + 2, $named());
            self::assertSame('missing', $removed['preview']['profiles'][0]['status']);
        } finally {
            $schema->drop();
        }
    }

    /**
     * Quickstart's prompt size, Turbo and local model setup: guarded preset writes, the Keep rule, connector reuse
     * by Turbo, and LM Studio's context and strict JSON reads from local fakes.
     */
    public function testQuickstartPresetsTurboAndLocalSetupOnPostgres(): void
    {
        $schema = PostgresTestSchema::create();
        if ($schema === null) {
            self::markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        require_once __DIR__ . '/../../api/v1/editing/quickstart.php';
        // Two fake LM Studios: a current one, and an older one with only the v0 list that refuses json_schema.
        $router = tempnam(sys_get_temp_dir(), 'qs-lmstudio') . '.php';
        file_put_contents($router, <<<'PHP'
            <?php
            $old = getenv('FAKE_LMSTUDIO') === 'old';
            $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            $body = json_decode((string) file_get_contents('php://input'), true);
            header('Content-Type: application/json');
            $reply = match (true) {
                $path === '/v1/models' => ['data' => [['id' => 'local-chat-16k'], ['id' => 'local-chat-4k']]],
                $path === '/api/v1/models' && !$old => ['models' => [['key' => 'local-chat-16k', 'max_context_length' => 32768,
                    'capabilities' => ['reasoning' => ['allowed_options' => ['off', 'on'], 'default' => 'on']],
                    'loaded_instances' => [['id' => 'local-chat-16k', 'config' => ['context_length' => 16384]]]]]],
                $path === '/api/v0/models' => ['data' => [['id' => 'local-chat-4k', 'state' => 'loaded', 'loaded_context_length' => 4096]]],
                $path === '/v1/chat/completions' && isset($body['response_format']) && !$old => ['choices' => [['message' => ['content' => json_encode(
                    ['character' => 'Lydia', 'listener' => 'Player', 'emotion' => 'calm', 'emotion_intensity' => 'mild', 'gesture' => '', 'message' => 'Well met.'])]]]],
                $path === '/v1/chat/completions' && !isset($body['response_format']) => ['choices' => [['message' => ['content' => '{"message":"Well met."}']]]],
                default => null,
            };
            http_response_code($reply === null ? 400 : 200);
            echo json_encode($reply ?? ['error' => 'unsupported']);
            PHP);
        $servers = [];
        $start = static function (string $mode) use ($router, &$servers): string {
            $probe = stream_socket_server('tcp://127.0.0.1:0');
            $address = stream_socket_get_name($probe, false);
            fclose($probe);
            $servers[] = proc_open([PHP_BINARY, '-S', $address, $router], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'],
                2 => ['file', '/dev/null', 'w']], $pipes, null, ['FAKE_LMSTUDIO' => $mode]);
            for ($attempt = 0; $attempt < 100 && !($socket = @stream_socket_client("tcp://{$address}", $code, $message, 0.1)); $attempt++) {
                usleep(20000);
            }
            return "http://{$address}";
        };
        $base = new \ReflectionProperty(\Quickstart::class, 'localBase');
        $original = $base->getValue();
        try {
            $db = $schema->connection;
            $editor = new EntityEditor(Database::getEntityManager());
            $run = static fn (array $body): array => \Quickstart::run($editor, $body);
            $stored = static fn (string $key): mixed => ($row = $db->fetchOne('SELECT config_value FROM core_config_setting WHERE config_key = ?', [$key])) === false
                ? 'absent' : json_decode($row, true);
            $connector = static fn (string $model, int $turbo = 0): array => $db->fetchAssociative(
                'SELECT * FROM core_llm_connector WHERE model = ? AND turbo = ? ORDER BY id DESC LIMIT 1', [$model, $turbo]) ?: [];

            // A user's own Global value, a kept NPC exception and a named profile override of preset keys.
            (new ConfigManager())->set(ConfigManager::CONTEXT_MAX_EVENTS, 35);
            (new ConfigManager())->set(ConfigManager::MEMORY_RECALL_LIMIT, 2);
            $pin = '{"settings":{"oghma.enabled":true}}';
            $npcDefaults = (int) ($db->fetchOne("SELECT id FROM core_profiles WHERE settings_role = 'npc_defaults'")
                ?: $db->fetchOne("INSERT INTO core_profiles (label, settings_role) VALUES ('Global', 'npc_defaults') RETURNING id"));
            $db->executeStatement('UPDATE core_profiles SET metadata = ? WHERE id = ?', [$pin, $npcDefaults]);
            $db->insert('core_profiles', ['label' => 'Bards', 'metadata' => '{"settings":{"context.max_tokens":900,"memory.recall.limit":4}}']);

            $base->setValue(null, $start('current'));
            $models = $run(['action' => 'models', 'provider' => 'local']);
            self::assertSame(['context' => 16384, 'max' => 32768, 'reasoning' => true], $models['loaded']['local-chat-16k']);
            self::assertTrue($run(['action' => 'test', 'provider' => 'local', 'model' => 'local-chat-16k'])['strict_json']);

            $plan = $run(['action' => 'plan', 'provider' => 'local', 'size' => 'simple']);
            // 35 events is the user's own; 2 recalled memories is a Reduced value, so it follows the preset silently.
            self::assertSame('custom', $plan['current']);
            self::assertSame([['group' => 'history', 'label' => 'Recent events',
                'changes' => [['key' => ConfigManager::CONTEXT_MAX_EVENTS, 'yours' => 35, 'preset' => 25]]]], $plan['conflicts']);
            self::assertSame([ConfigManager::OGHMA_ENABLED], array_column($plan['pins'], 'key'));
            self::assertSame(['profiles' => 1, 'npcs' => 0], $plan['overrides']);

            $apply = ['action' => 'apply', 'provider' => 'local', 'model' => 'local-chat-16k', 'source' => 'local', 'size' => 'simple',
                'context' => '16k', 'revision' => $plan['revision'], 'keep' => ['history'], 'strict_json' => true];
            self::assertStringContainsString('at least 8K', $this->assertEditError(400, fn () => $run(['context' => 'under8k'] + $apply)));
            $this->assertEditError(400, fn () => $run(['context' => '8k', 'size' => 'reduced'] + $apply));
            $this->assertEditError(400, fn () => $run(['context' => '16k', 'size' => 'recommended'] + $apply));
            $this->assertEditError(409, fn () => $run(['revision' => 'stale'] + $apply));
            $result = $run($apply);
            self::assertSame(['simple', 'custom', ['Recent events']], [$result['size'], $result['prompt_size'], $result['kept']]);
            self::assertContains('Background Life', $result['paused']);
            self::assertFalse($result['turbo']);
            // Kept group untouched; the rest written exactly; Simple leaves its two unset keys alone.
            self::assertSame([35, 'absent', false, false, 0, 1, 'absent', 'absent', 'custom'], array_map($stored, [
                ConfigManager::CONTEXT_MAX_EVENTS, ConfigManager::CONTEXT_MAX_TOKENS, ConfigManager::OGHMA_ENABLED,
                ConfigManager::MEMORY_COMPACT_SCENE_HISTORY, ConfigManager::MEMORY_GAP_MEMORIES_LIMIT, ConfigManager::MEMORY_RECALL_LIMIT,
                ConfigManager::OGHMA_MAX_ARTICLES, ConfigManager::MEMORY_COMPACT_SCENE_HISTORY_LIMIT, ConfigManager::QUICKSTART_PROMPT_SIZE]));
            self::assertCount(15, $stored(ConfigManager::CONTEXT_PROMPT_EXCLUDED_SECTIONS));
            self::assertSame([1, false, false, false, false, 20, 25, 2, 5, 45], array_map($stored, [
                'conversations.generations', ConfigManager::BGL_LLM_ENABLED, ConfigManager::BGL_AUTO_ENROLL_ENABLED,
                ConfigManager::SENTIMENTS_ENABLED, ConfigManager::OGHMA_GAMEPLAY_RUMORS_SCANNER_ENABLED, ConfigManager::MIDDLE_TERM_MIN_MEMORIES,
                ConfigManager::EVENT_COMMENTS_CHANCE, ConfigManager::UNPROMPTED_MAX_PER_10_MINUTES, ConfigManager::INTERJECTIONS_CHANCE,
                ConfigManager::DIALOGUE_FIRST_TEXT_SECONDS]));
            self::assertSame(['absent', 'absent'], array_map($stored, ['memory.middle_term.enabled', ConfigManager::CONTEXT_HISTORY_MODE]));
            $local = $connector('local-chat-16k');
            self::assertSame([300, 1, 0, 0, 0], array_map('intval', [$local['max_tokens'], $local['json_schema'], $local['enforce_json'], $local['prefill_json'], $local['turbo']]));
            // The kept NPC exception is reported, never changed.
            self::assertStringContainsString('"oghma.enabled": true', (string) $db->fetchOne('SELECT metadata FROM core_profiles WHERE id = ?', [$npcDefaults]));

            // Recommended removes every preset row, the user's kept one included when it is not kept again.
            $plan = $run(['action' => 'plan', 'provider' => 'local', 'size' => 'recommended']);
            $run(['size' => 'recommended', 'context' => '32k', 'keep' => [], 'revision' => $plan['revision']] + $apply);
            foreach ([ConfigManager::CONTEXT_MAX_EVENTS, ConfigManager::OGHMA_ENABLED, ConfigManager::MEMORY_RECALL_LIMIT,
                ConfigManager::CONTEXT_PROMPT_EXCLUDED_SECTIONS, ConfigManager::MEMORY_GAP_MEMORIES_LIMIT, ConfigManager::QUICKSTART_PROMPT_SIZE] as $key) {
                self::assertSame('absent', $stored($key), $key);
            }
            self::assertSame('recommended', $run(['action' => 'plan', 'provider' => 'openrouter', 'size' => 'recommended'])['current']);

            // The older LM Studio: context from the v0 list, and a refused schema leaves json_schema off.
            $base->setValue(null, $start('old'));
            self::assertSame(4096, $run(['action' => 'models', 'provider' => 'local'])['loaded']['local-chat-4k']['context']);
            self::assertFalse($run(['action' => 'test', 'provider' => 'local', 'model' => 'local-chat-4k'])['strict_json']);
            $plan = $run(['action' => 'plan', 'provider' => 'local', 'size' => 'simple']);
            $run(['model' => 'local-chat-4k', 'context' => '8k', 'strict_json' => false, 'keep' => [], 'revision' => $plan['revision']] + $apply);
            self::assertSame(0, (int) $connector('local-chat-4k')['json_schema']);

            // NanoGPT with Turbo: Standard and Powerful race, Small, Large and decisions never do.
            $db->insert('core_api_badge', ['label' => 'Quickstart nanogpt', 'api_key' => 'test-key', 'revision' => 0]);
            $badge = (int) $db->lastInsertId();
            $nano = 'https://api.nano-gpt.com/api/v1/chat/completions';
            $db->insert('core_llm_connector', ['label' => 'seed', 'driver' => 'openaijson', 'url' => $nano, 'model' => 'seed', 'api_badge_id' => $badge, 'turbo' => 0, 'enforce_json' => 0]);
            $turbo = static function (bool $on) use ($run): array {
                $plan = $run(['action' => 'plan', 'provider' => 'nanogpt', 'size' => 'reduced']);
                return $run(['action' => 'apply', 'provider' => 'nanogpt', 'source' => 'saved', 'size' => 'reduced', 'turbo' => $on, 'keep' => [], 'revision' => $plan['revision']]);
            };
            self::assertTrue($turbo(true)['turbo']);
            self::assertSame([1, 400], array_map('intval', [($c = $connector('deepseek/deepseek-v4.1-flash', 1))['turbo'], $c['max_tokens']]));
            self::assertNotSame([], $connector('minimax/minimax-m3', 1));
            foreach (['google/gemma-4-31b-it', 'xiaomi/mimo-v2.6-pro', DecisionModelDriver::MODEL] as $model) {
                self::assertSame(0, (int) $db->fetchOne('SELECT count(*) FROM core_llm_connector WHERE model = ? AND turbo = 1', [$model]), $model);
            }
            self::assertSame((int) $connector('google/gemma-4-31b-it')['id'], $stored(ConfigManager::DIALOGUE_FALLBACK_CONNECTOR_ID));
            // Toggling adds one Turbo-off row, then reuses each row instead of piling up copies.
            self::assertFalse($turbo(false)['turbo']);
            $turbo(true);
            $turbo(false);
            self::assertSame(2, (int) $db->fetchOne("SELECT count(*) FROM core_llm_connector WHERE model = 'deepseek/deepseek-v4.1-flash'"));
            self::assertSame((int) $connector('deepseek/deepseek-v4.1-flash')['id'], (int) $db->fetchOne(
                "SELECT connector_id FROM core_chat_mode WHERE mode_key = 'standard'"));

            // OpenRouter copies the shipped row's sampling choices but not its Turbo.
            $db->insert('core_api_badge', ['label' => 'Quickstart openrouter', 'api_key' => 'test-key', 'revision' => 0]);
            $routerBadge = (int) $db->lastInsertId();
            $openrouter = 'https://openrouter.ai/api/v1/chat/completions';
            foreach (['deepseek/deepseek-v4.1-flash', 'minimax/minimax-m3', 'google/gemma-4-31b-it', 'xiaomi/mimo-v2.6-pro'] as $model) {
                $db->insert('core_llm_connector', ['label' => $model, 'driver' => 'openrouterjson', 'url' => $openrouter, 'model' => $model,
                    'provider' => 'deepinfra', 'turbo' => 1, 'enforce_json' => 1, 'max_tokens' => 800]);
            }
            $db->insert('core_llm_connector', ['label' => 'Decisions', 'driver' => 'openrouterjson', 'url' => DecisionModelDriver::DEFAULT_ENDPOINT,
                'model' => DecisionModelDriver::MODEL, 'turbo' => 1, 'enforce_json' => 0]);
            $db->insert('core_llm_connector', ['label' => 'seed', 'driver' => 'openrouterjson', 'url' => $openrouter, 'model' => 'seed',
                'api_badge_id' => $routerBadge, 'turbo' => 0, 'enforce_json' => 0]);
            $plan = $run(['action' => 'plan', 'provider' => 'openrouter', 'size' => 'simple']);
            $result = $run(['action' => 'apply', 'provider' => 'openrouter', 'source' => 'saved', 'size' => 'simple', 'turbo' => false, 'keep' => [], 'revision' => $plan['revision']]);
            self::assertSame('google/gemma-4-31b-it', $result['models']['small']);
            $standard = $db->fetchAssociative('SELECT * FROM core_llm_connector WHERE id = (SELECT connector_id FROM core_chat_mode WHERE mode_key = ?)', ['standard']);
            self::assertSame(['deepinfra', 0, 1, 300], [$standard['provider'], (int) $standard['turbo'], (int) $standard['enforce_json'], (int) $standard['max_tokens']]);
            self::assertSame(0, (int) $db->fetchOne('SELECT turbo FROM core_llm_connector WHERE id = ?', [$stored(ConfigManager::LLM_DECISIONS)]));

            // Ploofy fills decisions, vision and the reply backup from OpenRouter on the OpenRouter key alone, only when chosen.
            $db->insert('core_api_badge', ['label' => 'Quickstart ploofy', 'api_key' => 'ploofy-key', 'revision' => 0]);
            $ploofyBadge = (int) $db->lastInsertId();
            $db->insert('core_llm_connector', ['label' => 'seed', 'driver' => 'openaijson', 'url' => 'https://ploofy.ai/llm/v1/chat/completions',
                'model' => 'seed', 'api_badge_id' => $ploofyBadge, 'turbo' => 0, 'enforce_json' => 0]);
            self::assertSame(['source' => 'saved', 'router' => 'saved'], $run(['action' => 'status', 'provider' => 'ploofy']));
            self::assertNull($run(['action' => 'status', 'provider' => 'openrouter'])['router']);
            $fallback = static function (array $body) use ($run): array {
                $plan = $run(['action' => 'plan', 'provider' => $body['provider'], 'size' => 'recommended']);
                return $run($body + ['action' => 'apply', 'source' => 'saved', 'routerSource' => 'saved', 'size' => 'recommended',
                    'keep' => [], 'revision' => $plan['revision']]);
            };
            $off = $fallback(['provider' => 'ploofy']);
            self::assertSame([[], ['vision', 'backup'], true], [$off['openrouter'], $off['off'], $off['decisions']]);
            self::assertSame(['absent', 'absent', 'absent', true], array_map($stored, [ConfigManager::LLM_DECISIONS,
                ConfigManager::VISION_CONNECTOR_ID, ConfigManager::DIALOGUE_FALLBACK_CONNECTOR_ID, ConfigManager::DECISIONS_ENABLED]));
            $this->assertEditError(409, fn () => $fallback(['provider' => 'ploofy', 'routerSource' => 'missing', 'routerUse' => true]));
            $this->assertEditError(409, fn () => $fallback(['provider' => 'ploofy', 'routerUse' => true, 'routerSecret' => 'other-key']));
            $on = $fallback(['provider' => 'ploofy', 'routerUse' => true]);
            self::assertSame([['decisions', 'vision', 'backup'], [], true], [$on['openrouter'], $on['off'], $on['decisions']]);
            $decisions = $db->fetchAssociative('SELECT * FROM core_llm_connector WHERE id = ?', [$stored(ConfigManager::LLM_DECISIONS)]);
            self::assertSame([DecisionModelDriver::DEFAULT_ENDPOINT, 'openrouterjson', $routerBadge, 0],
                [$decisions['url'], $decisions['driver'], (int) $decisions['api_badge_id'], (int) $decisions['turbo']]);
            $backup = $db->fetchAssociative('SELECT * FROM core_llm_connector WHERE id = ?', [$stored(ConfigManager::DIALOGUE_FALLBACK_CONNECTOR_ID)]);
            self::assertSame(['google/gemma-4-31b-it', $openrouter, $routerBadge, 0],
                [$backup['model'], $backup['url'], (int) $backup['api_badge_id'], (int) $backup['turbo']]);
            $vision = $db->fetchAssociative('SELECT * FROM core_itt_connector WHERE id = ?', [$stored(ConfigManager::VISION_CONNECTOR_ID)]);
            self::assertSame(['openrouter', $openrouter, $routerBadge], [$vision['driver'], $vision['url'], (int) $vision['api_badge_id']]);
            self::assertTrue($stored(ConfigManager::DECISIONS_ENABLED));
            // Each key stays on its own host: Ploofy chat rows keep the Ploofy key, OpenRouter rows the OpenRouter key.
            self::assertSame($ploofyBadge, (int) $db->fetchOne('SELECT api_badge_id FROM core_llm_connector WHERE id = (SELECT connector_id FROM core_chat_mode WHERE mode_key = ?)', ['standard']));
            self::assertSame(0, (int) $db->fetchOne("SELECT count(*) FROM core_llm_connector WHERE api_badge_id = ? AND url NOT LIKE 'https://openrouter.ai/%'", [$routerBadge]));
            self::assertSame(0, (int) $db->fetchOne("SELECT count(*) FROM core_llm_connector WHERE api_badge_id = ? AND url NOT LIKE 'https://ploofy.ai/%'", [$ploofyBadge]));

            // One custom NanoGPT model with Turbo: the chat rows race, the OpenRouter rows never do.
            $result = $fallback(['provider' => 'nanogpt', 'model' => 'nano-custom', 'turbo' => true, 'routerUse' => true]);
            self::assertSame([true, ['decisions', 'vision', 'backup']], [$result['turbo'], $result['openrouter']]);
            self::assertSame([1, 0, 0], array_map('intval', [$connector('nano-custom', 1)['turbo'],
                $db->fetchOne('SELECT turbo FROM core_llm_connector WHERE id = ?', [$stored(ConfigManager::LLM_DECISIONS)]),
                $db->fetchOne('SELECT turbo FROM core_llm_connector WHERE id = ?', [$stored(ConfigManager::DIALOGUE_FALLBACK_CONNECTOR_ID)])]));

            // A local model reaches OpenRouter only when the user opts in; a key entered here gets its own badge.
            $db->executeStatement("UPDATE core_api_badge SET api_key = '' WHERE id = ?", [$routerBadge]);
            self::assertSame('missing', $run(['action' => 'status', 'provider' => 'local'])['router']);
            $local = ['provider' => 'local', 'model' => 'local-chat-4k', 'source' => 'local', 'routerSource' => 'missing', 'context' => '8k', 'size' => 'simple'];
            $result = $fallback($local);
            self::assertSame([[], ['vision', 'backup']], [$result['openrouter'], $result['off']]);
            self::assertSame('absent', $stored(ConfigManager::LLM_DECISIONS));
            self::assertFalse($result['dedicated_decisions']);
            self::assertSame($stored(ConfigManager::LLM_BACKGROUND_SMALL), (new ConfigManager())->decisionConnectorId());
            $this->assertEditError(400, fn () => $fallback($local + ['routerUse' => true]));
            $result = $fallback($local + ['routerUse' => true, 'routerSecret' => 'router-key-2']);
            self::assertSame(['decisions', 'vision', 'backup'], $result['openrouter']);
            $entered = (int) $db->fetchOne("SELECT id FROM core_api_badge WHERE label = 'Quickstart openrouter 2'");
            self::assertSame($entered, (int) $db->fetchOne('SELECT api_badge_id FROM core_llm_connector WHERE id = ?', [$stored(ConfigManager::LLM_DECISIONS)]));
            self::assertSame(0, (int) $db->fetchOne("SELECT count(*) FROM core_llm_connector WHERE api_badge_id = ? AND url NOT LIKE 'https://openrouter.ai/%'", [$entered]));
            self::assertNull($db->fetchOne('SELECT api_badge_id FROM core_llm_connector WHERE id = (SELECT connector_id FROM core_chat_mode WHERE mode_key = ?)', ['standard']));
            self::assertSame('saved', $run(['action' => 'status', 'provider' => 'local'])['router']);

            // Single Model Mode leaves an unset feature at its default and respects an explicit Off.
            (new ConfigManager())->set(ConfigManager::BGL_LLM_ENABLED, null, present: false);
            (new ConfigManager())->set(ConfigManager::BGL_AUTO_ENROLL_ENABLED, null, present: false);
            $single = ['single_model' => true, 'routerSource' => 'saved'] + $local;
            $plan = $run(['action' => 'plan'] + $single);
            $result = $run(['action' => 'apply', 'revision' => $plan['revision']] + $single);
            self::assertTrue($result['single_model']);
            self::assertTrue($stored(ConfigManager::SINGLE_MODEL_MODE));
            self::assertTrue((new ConfigManager())->get(ConfigManager::BGL_AUTO_ENROLL_ENABLED));
            self::assertTrue((new ConfigManager())->get(ConfigManager::BGL_LLM_ENABLED));
            self::assertFalse($stored(ConfigManager::SENTIMENTS_ENABLED));
            $this->assertEditError(409, fn () => $run(['action' => 'apply', 'revision' => $plan['revision']] + $single));
        } finally {
            $base->setValue(null, $original);
            foreach ($servers as $server) {
                proc_terminate($server);
                proc_close($server);
            }
            @unlink($router);
            $schema->drop();
        }
    }

    private function assertEditError(int $status, callable $edit): string
    {
        try {
            $edit();
        } catch (EditError $error) {
            self::assertSame($status, $error->getStatus(), $error->getMessage());

            return $error->getMessage();
        }
        self::fail("The edit should have failed with status {$status}.");
    }
}
