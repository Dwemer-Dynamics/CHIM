<?php

/**
 * Checks previous NPC profile versions: when one is stored, what a restore may change, and what a refusal leaves behind.
 */
declare(strict_types=1);

namespace Chim\Tests\Edit;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityCatalog;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\Base\AbstractConfigSetting;
use Chim\Core\Entities\Base\AbstractNpcCustom;
use Chim\Core\Entities\Base\AbstractNpcProfileRevision;
use Chim\Core\Entities\System\NpcProfileRevision;
use Chim\Managers\CharacterManager\NpcHypnosis;
use Chim\Managers\CharacterManager\NpcHypnosisRefused;
use Chim\Managers\CharacterManager\NpcHypnosisRequest;
use Chim\Workers\TextCompletion;
use RuntimeException;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class NpcProfileRevisionTest extends TestCase
{
    private EntityEditor $editor;

    private Connection $connection;

    private ?PostgresTestSchema $schema = null;

    /**
     * Builds a fresh database holding the editor's tables and the profile version table.
     */
    protected function setUp(): void
    {
        $source = getenv('NPC_PARITY_SOURCE');
        if (is_string($source) && $source !== '') {
            $loaded = (new ReflectionClass(PostgresTestSchema::class))->getFileName();
            if (!is_string($loaded) || !str_starts_with(str_replace('\\', '/', $loaded), rtrim(str_replace('\\', '/', $source), '/') . '/')) {
                self::fail('Profile version tests loaded a database helper from outside the sandbox.');
            }
            $schema = PostgresTestSchema::create();
            if ($schema === null) {
                self::fail('PostgreSQL was not reachable for the profile version tests.');
            }
            $this->schema = $schema;
            $this->editor = new EntityEditor(Database::getEntityManager());
            $this->connection = $schema->connection;

            return;
        }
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
        $classes[] = $entityManager->getClassMetadata(AbstractNpcCustom::class);
        $classes[] = $entityManager->getClassMetadata(AbstractConfigSetting::class);
        $classes[] = $entityManager->getClassMetadata(AbstractNpcProfileRevision::class);
        (new SchemaTool($entityManager))->createSchema($classes);
        Database::bootWith($entityManager);
        $this->editor = new EntityEditor($entityManager);
        $this->connection = $entityManager->getConnection();
    }

    /**
     * Drops a sandbox schema. The SQLite database lives only in this process.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * A restore is refused unless it comes from a page of this server with the profile-restore marker.
     */
    public function testRestoreNeedsTheEditorPage(): void
    {
        $page = [
            'HTTP_HOST' => 'localhost:8081',
            'HTTP_X_CHIM_REQUEST' => EntityEditor::PROFILE_RESTORE_MARKER,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost:8081',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];

        self::assertNull(EntityEditor::profileRestoreRefusal($page));
        self::assertSame('invalid_origin', EntityEditor::profileRestoreRefusal([]));
        self::assertSame('invalid_origin', EntityEditor::profileRestoreRefusal(['HTTP_X_CHIM_REQUEST' => 'npc-manual-save'] + $page));
        self::assertSame('invalid_origin', EntityEditor::profileRestoreRefusal(['HTTP_ORIGIN' => 'http://evil.example'] + $page));
        self::assertSame(NpcProfileRevision::RETENTION, 30);
    }

    /**
     * Only a real change of allowlisted profile fields stores the previous profile. Other edits store nothing.
     */
    public function testOnlyAllowlistedChangesStoreAPreviousProfile(): void
    {
        $created = $this->editor->create('npc', [
            'canonical_name' => 'Lydia',
            'personality' => 'Loyal',
            'voicefilter' => 'deep',
            'metadata' => ['active' => true],
            'extended_data' => ['note' => 'keep'],
            'custom' => 'Calls the player my Thane',
        ]);
        $id = (int) $created['character_id'];
        $listed = $this->editor->listNpcProfileRevisions($id);
        self::assertSame(0, $this->versionCount($id));
        self::assertSame(0, $listed['revision']);
        self::assertSame(NpcProfileRevision::hash($this->editor->read('npc', [(string) $id])), $listed['profile_hash']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $listed['profile_hash']);
        self::assertSame('Loyal', $listed['current_profile']['personality']);
        self::assertSame(NpcProfileRevision::hash($listed['current_profile']), $listed['profile_hash']);
        self::assertArrayNotHasKey('sentiments', $listed['current_profile']);
        self::assertArrayNotHasKey('voicefilter', $listed['current_profile']);

        $this->editor->update('npc', [(string) $id], ['personality' => 'Loyal']);
        $this->editor->update('npc', [(string) $id], ['voicefilter' => 'warm']);
        $this->connection->update('core_npc', ['sentiments' => '{"format":"chim-sentiment-seed-1","targets":{"Balgruuf the Greater":{"kind":"npc","vector":{"Love":0,"Affection":0,"Desire":0,"Trust":0,"Respect":0,"Gratitude":0,"Loyalty":0,"Protectiveness":0,"Admiration":0,"Submission":0,"Rivalry":0,"Fear":0,"Distrust":0,"Resentment":0,"Hate":0,"Contempt":0,"Jealousy":0},"evidence":[],"note":"Housecarl of Whiterun"}}}'], ['character_id' => $id]);
        $this->editor->update('npc', [(string) $id], [
            'metadata' => ['active' => false],
            'expected_metadata' => $created['metadata_revision'],
        ]);
        $this->editor->update('npc', [(string) $id], ['custom' => 'Still my Thane']);
        self::assertSame(0, $this->versionCount($id));
        self::assertSame(0, $this->historyCount());
        self::assertStringContainsString('changed', $this->assertEditError(409, fn () => $this->editor->update('npc', [(string) $id], [
            'personality' => 'Wary',
            'metadata' => ['active' => true],
            'expected_metadata' => str_repeat('0', 64),
        ])));
        self::assertSame('Loyal', $this->editor->read('npc', [(string) $id])['personality']);
        self::assertSame(['active' => false], $this->editor->read('npc', [(string) $id])['metadata']);
        self::assertSame(0, $this->versionCount($id));

        $saved = $this->editor->update('npc', [(string) $id], ['occupation' => 'Housecarl', 'goals' => [
            ['id' => 'carry', 'text' => 'Carry the burdens.', 'status' => 'active'],
        ]]);
        self::assertSame('Housecarl', $saved['occupation']);
        self::assertSame(1, $this->versionCount($id));
        $listed = $this->editor->listNpcProfileRevisions($id);
        self::assertSame(1, $listed['revision']);
        self::assertSame(1, $listed['count']);
        self::assertSame([1], array_column($listed['versions'], 'revision_id'));
        self::assertNull($listed['versions'][0]['profile']['occupation']);
        self::assertSame('Loyal', $listed['versions'][0]['profile']['personality']);
        self::assertNull($listed['versions'][0]['profile']['goals']);
        self::assertArrayNotHasKey('voicefilter', $listed['versions'][0]['profile']);
        self::assertArrayNotHasKey('metadata', $listed['versions'][0]['profile']);
        self::assertArrayNotHasKey('custom', $listed['versions'][0]['profile']);
        self::assertArrayNotHasKey('sentiments', $listed['versions'][0]['profile']);
        self::assertSame('Housecarl of Whiterun', $this->editor->read('npc', [(string) $id])['sentiments']['targets']['Balgruuf the Greater']['note']);
        self::assertSame(0, $this->historyCount());
    }

    /**
     * Restore checks the NPC, the lock and the witness, then replaces only the allowlisted fields.
     */
    public function testRestoreReplacesOnlyTheAllowlistedProfile(): void
    {
        $profile = $this->editor->create('profile', ['label' => 'Whiterun']);
        $created = $this->editor->create('npc', [
            'canonical_name' => 'Lydia',
            'personality' => 'Loyal',
            'voicefilter' => 'deep',
            'profile_id' => $profile['id'],
            'metadata' => ['active' => true],
            'extended_data' => ['note' => 'keep'],
            'custom' => 'Calls the player my Thane',
            'npc_favorite' => 1,
        ]);
        $id = (int) $created['character_id'];
        $this->connection->update('core_npc', ['sentiments' => '{"format":"chim-sentiment-seed-1","targets":{"Balgruuf the Greater":{"kind":"npc","vector":{"Love":0,"Affection":0,"Desire":0,"Trust":0,"Respect":0,"Gratitude":0,"Loyalty":0,"Protectiveness":0,"Admiration":0,"Submission":0,"Rivalry":0,"Fear":0,"Distrust":0,"Resentment":0,"Hate":0,"Contempt":0,"Jealousy":0},"evidence":[],"note":"Knows the player"}}}'], ['character_id' => $id]);
        $other = (int) $this->editor->create('npc', ['canonical_name' => 'Aela', 'personality' => 'Fierce'])['character_id'];
        $this->connection->executeStatement(
            'UPDATE core_npc SET plugins_data = :data WHERE character_id = :id',
            ['data' => '{"sample":{"on":true}}', 'id' => $id]
        );
        $this->connection->insert('core_npc_history', [
            'character_id' => $id,
            'saved_gamets' => 10,
            'state_hash' => 'abc',
            'state' => '{"personality":"From the save"}',
        ]);
        $this->editor->update('npc', [(string) $id], ['personality' => 'Wary', 'occupation' => 'Housecarl']);
        $first = $this->editor->listNpcProfileRevisions($id);
        self::assertSame('Loyal', $first['versions'][0]['profile']['personality']);

        $this->editor->update('npc', [(string) $id], ['personality' => 'Stern']);
        $current = $this->editor->listNpcProfileRevisions($id);
        self::assertSame(2, $current['revision']);
        self::assertStringContainsString('changed', $this->assertEditError(409, fn () => $this->editor->restoreNpcProfile(
            $id,
            $first['versions'][0]['revision_id'],
            0,
            $current['profile_hash']
        )));
        self::assertSame('Stern', $this->editor->read('npc', [(string) $id])['personality']);
        self::assertSame(2, $this->versionCount($id));

        $otherListed = $this->editor->listNpcProfileRevisions($other);
        $this->assertEditError(404, fn () => $this->editor->restoreNpcProfile(
            $other,
            $first['versions'][0]['revision_id'],
            $otherListed['revision'],
            $otherListed['profile_hash']
        ));
        self::assertSame('Fierce', $this->editor->read('npc', [(string) $other])['personality']);
        self::assertSame(0, $this->versionCount($other));

        $this->connection->executeStatement('UPDATE core_npc SET lock_profile = 1 WHERE character_id = :id', ['id' => $id]);
        Database::getEntityManager()->clear();
        self::assertStringContainsString('locked', $this->assertEditError(409, fn () => $this->editor->restoreNpcProfile(
            $id,
            $first['versions'][0]['revision_id'],
            2,
            $current['profile_hash']
        )));
        self::assertSame(2, $this->versionCount($id));
        $this->connection->executeStatement('UPDATE core_npc SET lock_profile = 0 WHERE character_id = :id', ['id' => $id]);
        Database::getEntityManager()->clear();

        $restored = $this->editor->restoreNpcProfile($id, $first['versions'][0]['revision_id'], 2, $current['profile_hash']);
        self::assertTrue($restored['changed']);
        self::assertSame(3, $restored['revision']);
        self::assertSame('Loyal', $restored['item']['personality']);
        self::assertNull($restored['item']['occupation']);
        self::assertSame('deep', $restored['item']['voicefilter']);
        self::assertSame($profile['id'], $restored['item']['profile_id']);
        self::assertSame(['active' => true], $restored['item']['metadata']);
        self::assertSame(['note' => 'keep'], $restored['item']['extended_data']);
        self::assertSame('Calls the player my Thane', $restored['item']['custom']);
        self::assertSame('Lydia', $restored['item']['canonical_name']);
        self::assertSame(1, $restored['item']['npc_favorite']);
        self::assertSame(0, $restored['item']['lock_profile']);
        self::assertSame('Knows the player', $restored['item']['sentiments']['targets']['Balgruuf the Greater']['note']);
        self::assertArrayNotHasKey('sentiments', $this->editor->listNpcProfileRevisions($id)['versions'][0]['profile']);
        self::assertSame(['sample' => ['on' => true]], $this->jsonColumn($this->connection->fetchOne(
            'SELECT plugins_data FROM core_npc WHERE character_id = ?',
            [$id]
        )));
        self::assertSame(['personality' => 'From the save'], $this->jsonColumn($this->connection->fetchOne(
            'SELECT state FROM core_npc_history WHERE character_id = ?',
            [$id]
        )));
        self::assertSame(1, $this->historyCount());

        $again = $this->editor->restoreNpcProfile(
            $id,
            $first['versions'][0]['revision_id'],
            $restored['revision'],
            NpcProfileRevision::hash($restored['item'])
        );
        self::assertFalse($again['changed']);
        self::assertSame($restored['revision'], $again['revision']);
        self::assertSame(3, $this->versionCount($id));
        self::assertSame('Loyal', $again['item']['personality']);
    }

    /**
     * A direct profile write that stores no version still makes the old hash stale.
     */
    public function testUnversionedProfileChangeRefusesRestore(): void
    {
        $id = (int) $this->editor->create('npc', ['canonical_name' => 'Lydia', 'personality' => 'Loyal'])['character_id'];
        $this->editor->update('npc', [(string) $id], ['personality' => 'Wary']);
        $listed = $this->editor->listNpcProfileRevisions($id);
        self::assertSame(1, $listed['revision']);
        self::assertSame('Loyal', $listed['versions'][0]['profile']['personality']);

        $this->connection->executeStatement(
            'UPDATE core_npc SET personality = :personality WHERE character_id = :id',
            ['personality' => 'Changed outside the editor', 'id' => $id]
        );
        Database::getEntityManager()->clear();
        $this->assertEditError(409, fn () => $this->editor->update('npc', [(string) $id], [
            'personality' => 'Stale browser draft',
            'expected_profile_hash' => $listed['profile_hash'],
        ]));
        self::assertStringContainsString('changed', $this->assertEditError(409, fn () => $this->editor->restoreNpcProfile(
            $id,
            $listed['versions'][0]['revision_id'],
            $listed['revision'],
            $listed['profile_hash']
        )));
        self::assertSame('Changed outside the editor', $this->editor->read('npc', [(string) $id])['personality']);
        self::assertSame(1, $this->versionCount($id));

        $fresh = $this->editor->listNpcProfileRevisions($id);
        self::assertSame($listed['revision'], $fresh['revision']);
        self::assertNotSame($listed['profile_hash'], $fresh['profile_hash']);
        self::assertSame(NpcProfileRevision::hash($this->editor->read('npc', [(string) $id])), $fresh['profile_hash']);
        $restored = $this->editor->restoreNpcProfile(
            $id,
            $listed['versions'][0]['revision_id'],
            $fresh['revision'],
            $fresh['profile_hash']
        );
        self::assertTrue($restored['changed']);
        self::assertSame('Loyal', $restored['item']['personality']);
        self::assertSame(
            'Changed outside the editor',
            $this->editor->listNpcProfileRevisions($id)['versions'][0]['profile']['personality']
        );
        self::assertSame(2, $this->versionCount($id));
    }

    /**
     * A bad goals value and a rolled-back edit leave the stored versions and the NPC as they were.
     */
    public function testRefusalsAndRollbacksLeaveNoVersion(): void
    {
        $created = $this->editor->create('npc', ['canonical_name' => 'Lydia', 'personality' => 'Loyal']);
        $id = (int) $created['character_id'];
        $this->editor->update('npc', [(string) $id], ['goals' => [
            ['id' => 'carry', 'text' => 'Carry the burdens.', 'status' => 'active'],
        ]]);
        self::assertSame(1, $this->versionCount($id));
        $this->assertEditError(400, fn () => $this->editor->update('npc', [(string) $id], ['goals' => 'free text']));
        self::assertSame(1, $this->versionCount($id));
        self::assertSame('Loyal', $this->editor->read('npc', [(string) $id])['personality']);

        self::assertStringContainsString('changed', $this->assertEditError(409, fn () => $this->editor->update('npc', [(string) $id], [
            'personality' => 'Wary',
            'metadata' => ['active' => false],
            'expected_metadata' => str_repeat('0', 64),
        ])));
        self::assertSame(1, $this->versionCount($id));
        self::assertSame('Loyal', $this->editor->read('npc', [(string) $id])['personality']);

        $this->connection->beginTransaction();
        $this->editor->update('npc', [(string) $id], [
            'personality' => 'Wary',
            'metadata' => ['active' => false],
            'expected_metadata' => $created['metadata_revision'],
        ]);
        self::assertSame(2, $this->versionCount($id));
        $this->connection->rollBack();
        Database::getEntityManager()->clear();
        self::assertSame(1, $this->versionCount($id));
        self::assertSame('Loyal', $this->connection->fetchOne('SELECT personality FROM core_npc WHERE character_id = ?', [$id]));
        self::assertNull($this->editor->read('npc', [(string) $id])['metadata']);

        $listed = $this->editor->listNpcProfileRevisions($id);
        $profile = $listed['versions'][0]['profile'];
        $profile['goals'] = 'not goals';
        $this->connection->executeStatement(
            'UPDATE core_npc_profile_revision SET profile = :profile WHERE revision_id = :id',
            ['profile' => json_encode($profile, JSON_THROW_ON_ERROR), 'id' => $listed['versions'][0]['revision_id']]
        );
        Database::getEntityManager()->clear();
        $this->assertEditError(400, fn () => $this->editor->restoreNpcProfile(
            $id,
            $listed['versions'][0]['revision_id'],
            $listed['revision'],
            $listed['profile_hash']
        ));
        self::assertSame(1, $this->versionCount($id));
        self::assertSame(
            [['id' => 'carry', 'text' => 'Carry the burdens.', 'status' => 'active']],
            $this->editor->read('npc', [(string) $id])['goals']
        );
    }

    /**
     * The 31st previous profile drops the smallest revision id and keeps the newer ones in order.
     */
    public function testRetentionKeepsTheNewestRevisions(): void
    {
        $id = (int) $this->editor->create('npc', ['canonical_name' => 'Lydia'])['character_id'];
        for ($step = 1; $step <= NpcProfileRevision::RETENTION + 1; $step++) {
            $this->editor->update('npc', [(string) $id], ['occupation' => (string) $step]);
        }

        self::assertSame(NpcProfileRevision::RETENTION, $this->versionCount($id));
        self::assertSame((string) (NpcProfileRevision::RETENTION + 1), $this->editor->read('npc', [(string) $id])['occupation']);
        $listed = $this->editor->listNpcProfileRevisions($id);
        self::assertSame(NpcProfileRevision::RETENTION + 1, $listed['revision']);
        self::assertSame(NpcProfileRevision::RETENTION, $listed['count']);
        $occupations = array_map(static fn (array $version): ?string => $version['profile']['occupation'], $listed['versions']);
        self::assertSame((string) NpcProfileRevision::RETENTION, $occupations[0]);
        self::assertSame('1', $occupations[NpcProfileRevision::RETENTION - 1]);
        $ids = array_column($listed['versions'], 'revision_id');
        $sorted = $ids;
        rsort($sorted);
        self::assertSame($sorted, $ids);
        self::assertSame(0, $this->historyCount());
    }

    /**
     * Returns a JSON column whether the driver left it as text or decoded it.
     */
    private function jsonColumn(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Hypnosis keeps settled goals beside its new ones, and its Undo restores the revision before it only while nothing changed since.
     */
    public function testHypnosisGoalsAndUndo(): void
    {
        $parsed = NpcHypnosis::parse('{"short_description":"A guard.","background":"Raised in town.","occupation":"Guard","personality":"Devoted to the player.","speech_style":"Speaks softly of the player.","goals":["Serve the player",{"text":"Guard the hall"},"Serve the player"]}');
        ['personality' => $personality, 'speechstyle' => $speechStyle, 'goals' => $goals] = $parsed;
        self::assertSame('Devoted to the player.', $personality);
        self::assertSame('Speaks softly of the player.', $speechStyle);
        self::assertSame(['Serve the player', 'Guard the hall'], $goals);
        $merged = NpcHypnosis::mergedGoals([
            ['id' => 'hypnosis-1', 'text' => 'Old oath', 'status' => 'completed'],
            ['id' => 'duty', 'text' => 'Guard Jarl', 'status' => 'active'],
        ], $goals);
        self::assertSame([
            ['id' => 'hypnosis-1', 'text' => 'Old oath', 'status' => 'completed'],
            ['id' => 'hypnosis-2', 'text' => 'Serve the player', 'status' => 'active'],
            ['id' => 'hypnosis-3', 'text' => 'Guard the hall', 'status' => 'active'],
        ], $merged);
        self::assertSame([['id' => 'hypnosis-1', 'text' => 'Obey', 'status' => 'active']], NpcHypnosis::mergedGoals('Legacy free text', ['Obey']));
        $id = (int) $this->editor->create('npc', ['canonical_name' => 'Lydia', 'personality' => 'Loyal', 'occupation' => 'Housecarl'])['character_id'];
        $this->editor->update('npc', [(string) $id], ['personality' => $personality, 'speechstyle' => $speechStyle, 'goals' => $merged]);
        $listed = $this->editor->listNpcProfileRevisions($id);
        $hypnosis = new NpcHypnosis($this->editor);

        $this->editor->update('npc', [(string) $id], ['occupation' => 'Thane']);
        try {
            $hypnosis->undo($id, $listed['revision'], $listed['revision'], $listed['profile_hash']);
            self::fail('An Undo after another edit must be refused.');
        } catch (NpcHypnosisRefused $refusal) {
            self::assertSame(NpcHypnosisRefused::CHANGED_MEANWHILE, $refusal->reason);
        }
        try {
            $hypnosis->undo($id, 999999, $listed['revision'] + 1, NpcProfileRevision::hash($this->editor->read('npc', [(string) $id])));
            self::fail('An Undo of a revision that is gone must be refused.');
        } catch (NpcHypnosisRefused $refusal) {
            self::assertSame(NpcHypnosisRefused::NOTHING_TO_UNDO, $refusal->reason);
        }
        $relisted = $this->editor->listNpcProfileRevisions($id);
        self::assertSame(['character_id' => $id, 'restored' => true], $hypnosis->undo($id, $listed['revision'], $relisted['revision'], $relisted['profile_hash']));
        $restored = $this->editor->read('npc', [(string) $id]);
        self::assertSame('Loyal', $restored['personality']);
        self::assertNull($restored['goals']);
        self::assertNull($restored['speechstyle']);
        self::assertSame('Housecarl', $restored['occupation']);
    }

    /**
     * apply() saves all six fields as one revision, and the Undo token it returns restores the profile from before.
     */
    public function testHypnosisApplyReturnsAnUndoThatRestores(): void
    {
        $id = (int) $this->editor->create('npc', ['canonical_name' => 'Hypnotee', 'appearance' => 'Tall.'])['character_id'];
        $calls = 0;
        $result = $this->hypnosis($calls)->apply($id, 'Serve the player');
        self::assertSame(1, $calls);
        self::assertTrue($result['changed']);
        self::assertSame(['core', 'npc_static_bio', 'occupation', 'personality', 'speechstyle', 'goals'], $result['fields']);
        $stored = $this->editor->read('npc', [(string) $id]);
        self::assertSame('Devoted.', $stored['personality']);
        self::assertSame('Hushed.', $stored['speechstyle']);
        self::assertSame([['id' => 'hypnosis-1', 'text' => 'Obey', 'status' => 'active']], $stored['goals']);
        self::assertSame('Tall.', $stored['appearance']);
        self::assertSame('A healer.', $stored['core']);
        self::assertSame('Trained at the temple.', $stored['npc_static_bio']);
        self::assertSame('Healer', $stored['occupation']);
        self::assertSame(1, $this->versionCount($id));
        $listed = $this->editor->listNpcProfileRevisions($id);
        self::assertSame(['revision_id' => $listed['revision'], 'expected_revision' => $listed['revision'], 'expected_profile_hash' => $listed['profile_hash']], $result['undo']);

        $undo = $result['undo'];
        self::assertTrue((new NpcHypnosis($this->editor))->undo($id, $undo['revision_id'], $undo['expected_revision'], $undo['expected_profile_hash'])['restored']);
        $restored = $this->editor->read('npc', [(string) $id]);
        self::assertNull($restored['core']);
        self::assertNull($restored['npc_static_bio']);
        self::assertNull($restored['occupation']);
        self::assertNull($restored['personality']);
        self::assertNull($restored['speechstyle']);
        self::assertNull($restored['goals']);
    }

    /**
     * A locked profile is refused before the model is asked, and a lock set while the model answers is refused under the row lock.
     */
    public function testHypnosisRefusesALockedProfile(): void
    {
        $id = $this->hypnosisNpc();
        $this->connection->executeStatement('UPDATE core_npc SET lock_profile = 1 WHERE character_id = ?', [$id]);
        Database::getEntityManager()->clear();
        $calls = 0;
        $this->assertHypnosisRefused(NpcHypnosisRefused::LOCKED, fn () => $this->hypnosis($calls)->apply($id, 'Obey'));
        self::assertSame(0, $calls);

        $this->connection->executeStatement('UPDATE core_npc SET lock_profile = 0 WHERE character_id = ?', [$id]);
        Database::getEntityManager()->clear();
        $hypnosis = $this->hypnosis($calls, function () use ($id): void {
            $this->connection->executeStatement('UPDATE core_npc SET lock_profile = 1 WHERE character_id = ?', [$id]);
        });
        $this->assertHypnosisRefused(NpcHypnosisRefused::LOCKED, fn () => $hypnosis->apply($id, 'Obey'));
        self::assertSame(1, $calls);
        Database::getEntityManager()->clear();
        self::assertSame('Proud.', $this->editor->read('npc', [(string) $id])['personality']);
        self::assertSame(0, $this->versionCount($id));
    }

    /**
     * A second Hypnosis of the same NPC while one runs is refused without a model call; the lock is always released.
     */
    public function testHypnosisRefusesOneAlreadyInProgress(): void
    {
        $id = $this->hypnosisNpc();
        $calls = 0;
        $released = 0;
        $busy = new NpcHypnosis($this->editor, $this->completion($calls), static fn (): bool => false, static function () use (&$released): void {
            $released++;
        });
        $this->assertHypnosisRefused(NpcHypnosisRefused::IN_PROGRESS, fn () => $busy->apply($id, 'Obey'));
        self::assertSame(0, $calls);
        self::assertSame(0, $released);

        $free = new NpcHypnosis($this->editor, $this->completion($calls, static function (): void {
            throw new RuntimeException('provider down');
        }), static fn (): bool => true, static function () use (&$released): void {
            $released++;
        });
        try {
            $free->apply($id, 'Obey');
            self::fail('A failed model call must not store anything.');
        } catch (RuntimeException $failure) {
            self::assertSame('provider down', $failure->getMessage());
        }
        self::assertSame(1, $released);
        self::assertSame(0, $this->versionCount($id));
    }

    /**
     * An edit saved while the model answers wins: the Hypnosis is refused and the edit stays.
     */
    public function testHypnosisRefusesAnEditMadeWhileTheModelAnswers(): void
    {
        $id = $this->hypnosisNpc();
        $calls = 0;
        $hypnosis = $this->hypnosis($calls, function () use ($id): void {
            $this->editor->update('npc', [(string) $id], ['occupation' => 'Captain']);
        });
        $this->assertHypnosisRefused(NpcHypnosisRefused::CHANGED_MEANWHILE, fn () => $hypnosis->apply($id, 'Obey'));
        Database::getEntityManager()->clear();
        $stored = $this->editor->read('npc', [(string) $id]);
        self::assertSame('Captain', $stored['occupation']);
        self::assertSame('Proud.', $stored['personality']);
        self::assertSame(1, $this->versionCount($id));
    }

    /**
     * targets() accepts only the active game's session and the NPC its runtime ID resolves to.
     */
    public function testHypnosisTargetsOnlyTheNamedNpcOfTheActiveGame(): void
    {
        $id = $this->hypnosisNpc();
        $playthrough = 'aaaaaaaa-0000-4000-8000-00000000e001';
        $session = 'bbbbbbbb-0000-4000-8000-00000000e001';
        $this->connection->insert('core_playthrough', ['playthrough_id' => $playthrough, 'active' => 1, 'companion_comment_session' => $session,
            'player_background' => '', 'player_speech_style' => '', 'player_bio_known_by_all' => 0, 'player_appearance' => '',
            'background_revision' => 0, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
        $this->connection->insert('core_npc_actor', ['plugin' => '', 'refid' => 'FF0E0001', 'character_id' => $id, 'name' => 'Hypnotee']);

        self::assertTrue(NpcHypnosis::targets($playthrough, $session, 'FF0E0001', $id));
        self::assertFalse(NpcHypnosis::targets($playthrough, $session, 'FF0E0001', $id + 1));
        self::assertFalse(NpcHypnosis::targets($playthrough, $session, 'FF0E0002', $id));
        try {
            NpcHypnosis::targets($playthrough, 'cccccccc-0000-4000-8000-00000000e001', 'FF0E0001', $id);
            self::fail('Another session must be refused.');
        } catch (\DomainException) {
        }
        foreach ([['not-a-uuid', $session, 'FF0E0001', $id], [$playthrough, $session, '00000014', $id], [$playthrough, $session, 'FF0E0001', '1']] as $arguments) {
            try {
                NpcHypnosis::targets(...$arguments);
                self::fail('A malformed or player target must be refused.');
            } catch (\InvalidArgumentException) {
            }
        }
    }

    /**
     * The endpoint maps every outcome to its status and answer.
     */
    public function testHypnosisEndpointStatuses(): void
    {
        $id = $this->hypnosisNpc();
        $calls = 0;
        $target = '"playthrough_id":"p","session_id":"s","rid":"FF0E0001","character_id":' . $id;
        $handle = function (string $body, ?\Closure $targets = null, string $contentType = 'application/json', ?NpcHypnosis $hypnosis = null) use (&$calls): array {
            return NpcHypnosisRequest::handle(
                $contentType,
                $body,
                fn (): NpcHypnosis => $hypnosis ?? $this->hypnosis($calls),
                $targets ?? static fn (): bool => true,
                static fn (): array => ['personality']
            );
        };
        $apply = '{"type":"npc.hypnosis.apply",' . $target . ',"instruction":"Obey"}';

        self::assertSame(400, $handle($apply, null, 'text/plain')[0]);
        self::assertSame(400, $handle('{"type":"npc.hypnosis.apply"')[0]);
        self::assertSame(400, $handle('{"type":"npc.hypnosis.apply",' . $target . ',"instruction":"  "}')[0]);
        self::assertSame(400, $handle('{"type":"npc.hypnosis.undo",' . $target . ',"revision_id":2,"expected_revision":3,"expected_profile_hash":"' . str_repeat('a', 64) . '"}')[0]);
        self::assertSame([409, ['error' => 'The loaded game is no longer active.', 'reason' => 'inactive_game']], $handle($apply, static function (): bool {
            throw new \DomainException();
        }));
        self::assertSame(404, $handle($apply, static fn (): bool => false)[0]);
        self::assertSame(0, $calls);

        $valid = json_decode(self::HYPNOSIS_ANSWER, true);
        $invalidAnswers = ['not json', json_encode(['goals' => ['Obey', null]] + $valid)];
        foreach ($valid as $key => $value) {
            $invalidAnswers[] = json_encode([$key => is_array($value) ? [] : ' '] + $valid);
        }
        foreach ($invalidAnswers as $invalid) {
            $broken = new NpcHypnosis($this->editor, $this->completion($calls, null, $invalid), static fn (): bool => true, static function (): void {
            });
            self::assertSame([502, ['error' => 'Hypnosis could not be written. Nothing was stored.']], $handle($apply, null, 'application/json', $broken));
        }
        self::assertSame(0, $this->versionCount($id));

        [$status, $answer] = $handle($apply);
        self::assertSame(200, $status);
        self::assertSame('npc.hypnosis.result', $answer['type']);
        self::assertSame(['personality'], $answer['shadowed']);
        $undo = $answer['undo'];
        $undoBody = '{"type":"npc.hypnosis.undo",' . $target . ',"revision_id":' . $undo['revision_id'] . ',"expected_revision":'
            . $undo['expected_revision'] . ',"expected_profile_hash":"' . $undo['expected_profile_hash'] . '"}';
        self::assertSame([200, ['type' => 'npc.hypnosis.undone', 'character_id' => $id, 'restored' => true]], $handle($undoBody));
        [$status, $answer] = $handle($undoBody);
        self::assertSame(409, $status);
        self::assertSame(NpcHypnosisRefused::CHANGED_MEANWHILE, $answer['reason']);

        $this->connection->executeStatement('UPDATE core_npc SET lock_profile = 1 WHERE character_id = ?', [$id]);
        Database::getEntityManager()->clear();
        self::assertSame([409, ['error' => "This NPC's profile is locked.", 'reason' => NpcHypnosisRefused::LOCKED]], $handle($apply));
    }

    /**
     * Creates the NPC the Hypnosis tests change.
     */
    private function hypnosisNpc(): int
    {
        return (int) $this->editor->create('npc', [
            'canonical_name' => 'Hypnotee',
            'personality' => 'Proud.',
            'occupation' => 'Guard',
            'metadata' => ['active' => true],
        ])['character_id'];
    }

    /**
     * A Hypnosis with a model stand-in and a lock that is always free.
     */
    private function hypnosis(int &$calls, ?\Closure $during = null): NpcHypnosis
    {
        return new NpcHypnosis($this->editor, $this->completion($calls, $during), static fn (): bool => true, static function (): void {
        });
    }

    private const HYPNOSIS_ANSWER = '{"short_description":"A healer.","background":"Trained at the temple.","occupation":"Healer","personality":"Devoted.","speech_style":"Hushed.","goals":["Obey"]}';

    /**
     * A model stand-in that counts its calls, runs $during while it "answers", then returns $answer.
     */
    private function completion(int &$calls, ?\Closure $during = null, string $answer = self::HYPNOSIS_ANSWER): TextCompletion
    {
        return new class ($calls, $during, $answer) implements TextCompletion {
            public function __construct(private int &$calls, private readonly ?\Closure $during, private readonly string $answer)
            {
            }

            public function complete(array $messages, bool $json, array $meta): string
            {
                $this->calls++;
                if ($this->during !== null) {
                    ($this->during)();
                }

                return $this->answer;
            }
        };
    }

    /**
     * Runs $apply and checks it is refused with $reason.
     */
    private function assertHypnosisRefused(string $reason, callable $apply): void
    {
        try {
            $apply();
        } catch (NpcHypnosisRefused $refusal) {
            self::assertSame($reason, $refusal->reason);

            return;
        }
        self::fail("Hypnosis should have been refused with {$reason}.");
    }

    /**
     * Reports the edit error status and message.
     */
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

    /**
     * Counts stored previous profiles for one NPC.
     */
    private function versionCount(int $characterId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM core_npc_profile_revision WHERE character_id = ?',
            [$characterId]
        );
    }

    /**
     * Counts game-save history rows, which these edits must not write.
     */
    private function historyCount(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_npc_history');
    }
}
