<?php

/** Checks named profile settings presets: capture, guarded apply, overwrite, export and import. */
declare(strict_types=1);

namespace Chim\Tests\Edit;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\Entities\Base\AbstractChatMode;
use Chim\Core\Entities\Base\AbstractConfigSetting;
use Chim\Core\Entities\Base\AbstractProfile;
use Chim\Core\Entities\Base\AbstractProfileSettingsPreset;
use Chim\Core\Entities\System\ProfileSettingsPreset;
use Chim\Managers\ConfigManager\ConfigManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ProfileSettingsPresetTest extends TestCase
{
    private Connection $connection;

    /** Builds a fresh in-memory store with profiles, global settings and presets. */
    protected function setUp(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration),
            $configuration
        );
        (new SchemaTool($entityManager))->createSchema(array_map($entityManager->getClassMetadata(...), [
            AbstractChatMode::class, AbstractProfile::class, AbstractConfigSetting::class, AbstractProfileSettingsPreset::class,
        ]));
        Database::bootWith($entityManager);
        $this->connection = $entityManager->getConnection();
    }

    /** Save as new keeps explicit false, zero and blank apart from inheritance, and leaves the profile unchanged. */
    public function testSaveNewCapturesExplicitValuesAndInheritance(): void
    {
        $source = $this->profile(1, 'Source', ['note' => 'kept', 'settings' => [
            ConfigManager::AUTO_GREETING_ENABLED => false,
            ConfigManager::DIALOGUE_REPLY_WORD_TARGET => 0,
            ConfigManager::DIALOGUE_ROLEPLAY_GUIDANCE => '',
            'UNKNOWN_LEGACY' => 'x',
        ]]);
        $saved = ProfileSettingsPreset::saveNew(['name' => '  My   Preset ', 'profile_id' => 1, 'expected' => $this->expected($source)]);
        self::assertSame('My Preset', $saved['preset']['name']);
        self::assertSame(1, $saved['preset']['revision']);
        self::assertFalse($saved['preset']['built_in']);
        self::assertSame($source, $this->metadata(1));

        $document = ProfileSettingsPreset::export((string) $saved['preset']['id'])['document'];
        self::assertSame(ProfileSettingsPreset::FORMAT, $document['format']);
        self::assertSame([
            ConfigManager::AUTO_GREETING_ENABLED => false,
            ConfigManager::DIALOGUE_REPLY_WORD_TARGET => 0,
            ConfigManager::DIALOGUE_ROLEPLAY_GUIDANCE => '',
        ], $document['settings']);
        $profileKeys = ProfileSettingsPreset::profileKeys(new ConfigManager());
        self::assertEqualsCanonicalizing(array_values(array_diff($profileKeys, array_keys($document['settings']))), $document['inherit']);
        self::assertNotContains(ConfigManager::MEMORY_RECALL_LIMIT, $profileKeys);

        $this->assertStatus(409, fn () => ProfileSettingsPreset::saveNew(['name' => 'my preset', 'profile_id' => 1, 'expected' => $this->expected($source)]));
        $this->assertInvalid(fn () => ProfileSettingsPreset::saveNew(['name' => str_repeat('a', 61), 'profile_id' => 1, 'expected' => $this->expected($source)]));
        $this->assertInvalid(fn () => ProfileSettingsPreset::saveNew(['name' => '   ', 'profile_id' => 1, 'expected' => $this->expected($source)]));
        $this->assertInvalid(fn () => ProfileSettingsPreset::saveNew(['name' => 'x', 'profile_id' => 1, 'expected' => $this->expected($source), 'metadata' => []]));
        self::assertSame(1, ProfileSettingsPreset::catalog([])['total']);
    }

    /** A capture from a stale page or from an invalid saved override writes nothing. */
    public function testCaptureRefusesStaleOrInvalidProfiles(): void
    {
        $read = $this->profile(1, 'Source', ['settings' => [ConfigManager::DIALOGUE_REPLY_WORD_TARGET => 40]]);
        $expected = $this->expected($read);
        $this->profile(1, 'Source', ['settings' => [ConfigManager::DIALOGUE_REPLY_WORD_TARGET => 41]], true);
        $this->assertStatus(409, fn () => ProfileSettingsPreset::saveNew(['name' => 'Stale', 'profile_id' => 1, 'expected' => $expected]));

        $partial = $this->expected($this->metadata(1));
        array_pop($partial);
        $this->assertStatus(409, fn () => ProfileSettingsPreset::saveNew(['name' => 'Partial', 'profile_id' => 1, 'expected' => $partial]));

        $invalid = $this->profile(2, 'Invalid', ['settings' => [ConfigManager::DIALOGUE_REPLY_WORD_TARGET => 999]]);
        $this->assertStatus(409, fn () => ProfileSettingsPreset::saveNew(['name' => 'Invalid', 'profile_id' => 2, 'expected' => $this->expected($invalid)]));
        $this->profile(3, 'Malformed', ['settings' => ['a', 'b']]);
        $this->assertStatus(409, fn () => ProfileSettingsPreset::saveNew(['name' => 'Malformed', 'profile_id' => 3, 'expected' => $this->expected(null)]));
        $this->assertStatus(404, fn () => ProfileSettingsPreset::saveNew(['name' => 'Missing', 'profile_id' => 9, 'expected' => $this->expected(null)]));
        self::assertSame(0, ProfileSettingsPreset::catalog([])['total']);
    }

    /** Apply replaces only the preset's settings, removing their aliases, and keeps everything else. */
    public function testApplyReplacesOnlyPresetSettings(): void
    {
        $source = $this->profile(1, 'Source', ['settings' => [
            ConfigManager::AUTO_GREETING_ENABLED => false,
            ConfigManager::DIALOGUE_REPLY_WORD_TARGET => 0,
        ]]);
        $preset = ProfileSettingsPreset::saveNew(['name' => 'Quiet', 'profile_id' => 1, 'expected' => $this->expected($source)])['preset'];
        $target = $this->profile(2, 'Target', ['note' => ['nested' => 1], 'settings' => [
            ConfigManager::AUTO_GREETING_ENABLED => true,
            'CONTEXT_MAX_EVENTS' => 80,
            'UNKNOWN_LEGACY' => 'x',
        ]]);
        $this->connection->executeStatement('UPDATE core_profiles SET prompt = ?, llm_primary_id = ? WHERE id = 2', ['Prompt', 7]);

        $result = ProfileSettingsPreset::apply((string) $preset['id'], ['profile_id' => 2, 'expected' => $this->expected($target), 'expected_revision' => 1]);
        self::assertTrue($result['changed']);
        self::assertSame('Quiet', $result['preset_name']);
        self::assertSame('Target', $result['profile_name']);
        self::assertSame([], $result['kept']);
        self::assertSame(['note' => ['nested' => 1], 'settings' => [
            'UNKNOWN_LEGACY' => 'x',
            ConfigManager::AUTO_GREETING_ENABLED => false,
            ConfigManager::DIALOGUE_REPLY_WORD_TARGET => 0,
        ]], $this->metadata(2));
        self::assertSame(['Prompt', 7], array_values($this->connection->fetchNumeric('SELECT prompt, llm_primary_id FROM core_profiles WHERE id = 2')));

        // A second apply from the old page is refused; the same apply from a fresh read changes nothing.
        $this->assertStatus(409, fn () => ProfileSettingsPreset::apply((string) $preset['id'], ['profile_id' => 2, 'expected' => $this->expected($target), 'expected_revision' => 1]));
        $again = ProfileSettingsPreset::apply((string) $preset['id'], ['profile_id' => 2, 'expected' => $this->expected($this->metadata(2)), 'expected_revision' => 1]);
        self::assertFalse($again['changed']);

        // JSONB stores object keys in its own order; the same values in another order are still unchanged.
        $reordered = ['settings' => array_reverse($this->metadata(2)['settings'], true), 'note' => ['nested' => 1]];
        $this->profile(2, 'Target', $reordered, true);
        $stored = $this->connection->fetchOne('SELECT metadata FROM core_profiles WHERE id = 2');
        $same = ProfileSettingsPreset::apply((string) $preset['id'], ['profile_id' => 2, 'expected' => $this->expected($reordered), 'expected_revision' => 1]);
        self::assertFalse($same['changed']);
        self::assertSame($stored, $this->connection->fetchOne('SELECT metadata FROM core_profiles WHERE id = 2'));
    }

    /** A changed apply rewrites only the preset's entries: other JSON keeps empty and numeric-key objects and exact numbers. */
    public function testApplyKeepsUnrelatedJsonExactly(): void
    {
        $source = $this->profile(1, 'Source', ['settings' => [ConfigManager::DIALOGUE_REPLY_WORD_TARGET => 0]]);
        $preset = ProfileSettingsPreset::saveNew(['name' => 'Words', 'profile_id' => 1, 'expected' => $this->expected($source)])['preset'];
        $this->connection->insert('core_profiles', ['id' => 2, 'label' => 'Target', 'metadata' => '{"third_party":{},"indexed":{"0":"keep"},'
            . '"big":123456789012345678901234567890,"fraction":1.50,"settings":{"external.group":{},"external.list":[],'
            . '"external.indexed":{"1":2},"DIALOGUE.REPLY_WORD_TARGET ":25}}']);

        $result = ProfileSettingsPreset::apply((string) $preset['id'], ['profile_id' => 2, 'expected' => $this->expected($this->metadata(2)), 'expected_revision' => 1]);
        self::assertTrue($result['changed']);
        $stored = $this->connection->fetchOne('SELECT metadata FROM core_profiles WHERE id = 2');
        self::assertStringContainsString('"big":123456789012345678901234567890', $stored);
        self::assertStringContainsString('"fraction":1.50', $stored);
        $shape = json_decode($stored, false, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        self::assertSame('{"third_party":{},"indexed":{"0":"keep"},"settings":{"external.group":{},"external.list":[],"external.indexed":{"1":2},'
            . '"dialogue.reply_word_target":0}}', json_encode(['third_party' => $shape->third_party, 'indexed' => $shape->indexed, 'settings' => $shape->settings]));

        $again = ProfileSettingsPreset::apply((string) $preset['id'], ['profile_id' => 2, 'expected' => $this->expected($this->metadata(2)), 'expected_revision' => 1]);
        self::assertFalse($again['changed']);
        self::assertSame($stored, $this->connection->fetchOne('SELECT metadata FROM core_profiles WHERE id = 2'));
    }

    /** The comparison ignores object key order only: list order and scalar types still count. */
    public function testCanonicalJsonKeepsListOrderAndScalarTypes(): void
    {
        self::assertSame(ProfileSettingsPreset::canonicalJson(['b' => 1, 'a' => ['y' => true, 'x' => null]]),
            ProfileSettingsPreset::canonicalJson(['a' => ['x' => null, 'y' => true], 'b' => 1]));
        self::assertNotSame(ProfileSettingsPreset::canonicalJson(['a' => [1, 2]]), ProfileSettingsPreset::canonicalJson(['a' => [2, 1]]));
        self::assertNotSame(ProfileSettingsPreset::canonicalJson(['a' => 1]), ProfileSettingsPreset::canonicalJson(['a' => 1.0]));
        self::assertNotSame(ProfileSettingsPreset::canonicalJson(['a' => 1]), ProfileSettingsPreset::canonicalJson(['a' => '1']));
        self::assertNotSame(ProfileSettingsPreset::canonicalJson(['a' => 0]), ProfileSettingsPreset::canonicalJson(['a' => false]));
    }

    /** Apply names the action it refused; a lowercased name always fits the stored key. */
    public function testApplyWordingAndNameKeyLength(): void
    {
        $source = $this->profile(1, 'Source', ['settings' => [ConfigManager::DIALOGUE_REPLY_WORD_TARGET => 10]]);
        $preset = ProfileSettingsPreset::saveNew(['name' => str_repeat("\u{130}", 60), 'profile_id' => 1, 'expected' => $this->expected($source)])['preset'];
        $key = $this->connection->fetchOne('SELECT name_key FROM core_profile_settings_preset WHERE id = ?', [$preset['id']]);
        self::assertSame(120, mb_strlen($key));
        self::assertLessThanOrEqual(ProfileSettingsPreset::MAX_NAME_KEY_LENGTH, mb_strlen($key));

        $invalid = $this->profile(2, 'Invalid', ['settings' => [ConfigManager::DIALOGUE_REPLY_WORD_TARGET => 999]]);
        try {
            ProfileSettingsPreset::apply((string) $preset['id'], ['profile_id' => 2, 'expected' => $this->expected($invalid), 'expected_revision' => 1]);
            self::fail('An invalid saved override was overwritten by Apply.');
        } catch (EditError $error) {
            self::assertSame(409, $error->getStatus());
            self::assertStringContainsString('before applying a preset', $error->getMessage());
        }
        self::assertSame($invalid, $this->metadata(2));
    }

    /** Overwrite bumps the revision, so an apply or overwrite from the earlier selection is refused. */
    public function testOverwriteGuardsThePresetRevision(): void
    {
        $first = $this->profile(1, 'First', ['settings' => [ConfigManager::DIALOGUE_REPLY_WORD_TARGET => 10]]);
        $preset = ProfileSettingsPreset::saveNew(['name' => 'Words', 'profile_id' => 1, 'expected' => $this->expected($first)])['preset'];
        $second = $this->profile(2, 'Second', ['settings' => [ConfigManager::DIALOGUE_REPLY_WORD_TARGET => 20]]);
        $overwritten = ProfileSettingsPreset::overwrite((string) $preset['id'], ['profile_id' => 2, 'expected' => $this->expected($second), 'expected_revision' => 1]);
        self::assertSame(2, $overwritten['preset']['revision']);
        self::assertSame('Words', $overwritten['preset']['name']);
        self::assertSame(20, ProfileSettingsPreset::export((string) $preset['id'])['document']['settings'][ConfigManager::DIALOGUE_REPLY_WORD_TARGET]);

        $this->assertStatus(409, fn () => ProfileSettingsPreset::overwrite((string) $preset['id'], ['profile_id' => 1, 'expected' => $this->expected($first), 'expected_revision' => 1]));
        $this->assertStatus(409, fn () => ProfileSettingsPreset::apply((string) $preset['id'], ['profile_id' => 1, 'expected' => $this->expected($first), 'expected_revision' => 1]));
        self::assertSame($first, $this->metadata(1));
        $this->assertStatus(404, fn () => ProfileSettingsPreset::apply('99', ['profile_id' => 1, 'expected' => $this->expected($first), 'expected_revision' => 1]));
        $this->assertStatus(400, fn () => ProfileSettingsPreset::export('custom:1'));
    }

    /** Import stores an exported file under a free "(Imported)" name and refuses files it cannot apply exactly. */
    public function testImportRoundTripAndRefusals(): void
    {
        $source = $this->profile(1, 'Source', ['settings' => [ConfigManager::AUTO_GREETING_ENABLED => false]]);
        $preset = ProfileSettingsPreset::saveNew(['name' => 'Follower Tune', 'profile_id' => 1, 'expected' => $this->expected($source)])['preset'];
        $export = ProfileSettingsPreset::export((string) $preset['id']);
        self::assertSame('follower_tune_profile_preset.json', $export['filename']);
        $document = json_decode(json_encode($export['document'], JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);

        $imported = ProfileSettingsPreset::import(['document' => $document])['preset'];
        self::assertSame('Follower Tune (Imported)', $imported['name']);
        self::assertSame('Follower Tune (Imported 2)', ProfileSettingsPreset::import(['document' => ['name' => 'Follower Tune (Imported)'] + $document])['preset']['name']);
        $roundTrip = ProfileSettingsPreset::export((string) $imported['id'])['document'];
        self::assertSame($export['document']['settings'], $roundTrip['settings']);
        self::assertSame($export['document']['inherit'], $roundTrip['inherit']);

        $donor = ['format' => ProfileSettingsPreset::DONOR_FORMAT, 'version' => 1, 'name' => 'Old', 'snapshot' => [
            'version' => 1, 'profile_values' => ['CONTEXT_HISTORY' => 50], 'profile_overrides' => ['RECHAT_H' => 2],
        ]];
        try {
            ProfileSettingsPreset::import(['document' => $donor]);
            self::fail('An original CHIM preset was imported.');
        } catch (InvalidArgumentException $refusal) {
            self::assertStringContainsString('CONTEXT_HISTORY, RECHAT_H', $refusal->getMessage());
        }
        $this->assertInvalid(fn () => ProfileSettingsPreset::import(['document' => ['settings' => ['memory.recall.limit' => 3]] + $document]));
        $this->assertInvalid(fn () => ProfileSettingsPreset::import(['document' => ['settings' => ['companion.typo' => 3]] + $document]));
        $this->assertInvalid(fn () => ProfileSettingsPreset::import(['document' => ['inherit' => [...$document['inherit'], ConfigManager::AUTO_GREETING_ENABLED]] + $document]));
        $this->assertInvalid(fn () => ProfileSettingsPreset::import(['document' => ['settings' => [ConfigManager::DIALOGUE_REPLY_WORD_TARGET => 500]] + $document]));
        $this->assertInvalid(fn () => ProfileSettingsPreset::import(['document' => ['extra' => true] + $document]));
        $this->assertInvalid(fn () => ProfileSettingsPreset::import(['document' => ['name' => str_repeat('x', 300000)] + $document]));
        self::assertSame(3, ProfileSettingsPreset::catalog([])['total']);
    }

    /**
     * An old profile preset may name the exact retired line-length keys beside live settings.
     * A stored snapshot of only retired keys changes nothing. Import requires a supported key.
     * A fresh capture refuses them. Stored profile values and the preset row stay as they were.
     */
    public function testRetiredLineLimitsAreDroppedFromStoredProfilePresetsOnly(): void
    {
        $manager = new ConfigManager();
        $words = ConfigManager::DIALOGUE_REPLY_WORD_TARGET;
        [$oldSwitch, $oldConnector] = ConfigManager::OLD_DECISION_SETTING_KEYS;
        $mixed = ProfileSettingsPreset::normalizeSnapshot([
            'settings' => ['dialogue.lines.first_min_characters' => 10, 'minime.action_trigger' => false, 'decisions.timeout_ms' => 4000, $words => 40],
            'inherit' => ['dialogue.lines.later_min_characters', 'minime.action_trigger', 'decisions.timeout_ms', ConfigManager::AUTO_GREETING_ENABLED],
        ], $manager);
        self::assertSame([$words => 40], $mixed['settings']);
        self::assertSame([ConfigManager::AUTO_GREETING_ENABLED], $mixed['inherit']);
        self::assertSame(['settings' => [], 'inherit' => []], ProfileSettingsPreset::normalizeSnapshot([
            'settings' => [
                'dialogue.lines.max_characters' => 90,
                'dialogue.lines.min_cut_characters' => 5,
                $oldSwitch => true,
                $oldConnector => 7,
                'dialogue.rechat.end_conversation_cooldown' => 30,
                'minime.action_trigger' => false,
            ],
            'inherit' => ['dialogue.lines.first_min_characters', 'dialogue.lines.later_min_characters',
                $oldConnector, 'minime.action_trigger'],
        ], $manager));

        try {
            ProfileSettingsPreset::normalizeSnapshot([
                'settings' => ['dialogue.lines.max_character' => 90, $words => 40],
                'inherit' => [],
            ], $manager);
            self::fail('A misspelled retired key was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('dialogue.lines.max_character', $exception->getMessage());
        }
        try {
            ProfileSettingsPreset::normalizeSnapshot([
                'settings' => ['dialogue.lines.max_characters' => 90, $words => 40],
                'inherit' => [],
            ], $manager, true);
            self::fail('A fresh profile capture accepted a retired key.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('dialogue.lines.max_characters', $exception->getMessage());
        }
        try {
            ProfileSettingsPreset::normalizeSnapshot([
                'settings' => ['minime.action_trigger' => false, $words => 40],
                'inherit' => [],
            ], $manager, true);
            self::fail('A fresh profile capture accepted a retired MiniMe key.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('minime.action_trigger', $exception->getMessage());
        }

        $imported = ProfileSettingsPreset::import(['document' => [
            'format' => ProfileSettingsPreset::FORMAT, 'version' => ProfileSettingsPreset::VERSION, 'name' => 'Old lines',
            'settings' => ['dialogue.lines.first_min_characters' => 12, $words => 15],
            'inherit' => ['dialogue.lines.max_characters'],
        ]])['preset'];
        $exported = ProfileSettingsPreset::export((string) $imported['id'])['document'];
        self::assertSame([$words => 15], $exported['settings']);
        self::assertSame([], $exported['inherit']);
        foreach ([
            ['settings' => [], 'inherit' => []],
            ['settings' => ['dialogue.lines.max_characters' => 90], 'inherit' => ['dialogue.lines.min_cut_characters']],
        ] as $empty) {
            $this->assertInvalid(fn () => ProfileSettingsPreset::import(['document' => [
                'format' => ProfileSettingsPreset::FORMAT, 'version' => ProfileSettingsPreset::VERSION, 'name' => 'Only lines',
            ] + $empty]));
        }

        $metadata = ['note' => 'keep', 'settings' => [
            'dialogue.lines.first_min_characters' => 8, $words => 25, 'UNKNOWN_LEGACY' => 'x',
        ]];
        $profile = $this->profile(1, 'Lydia', $metadata);
        $storedMetadata = $this->connection->fetchOne('SELECT metadata FROM core_profiles WHERE id = 1');
        $now = '2026-11-25 00:00:00.000000';
        $this->connection->insert('core_profile_settings_preset', [
            'name' => 'Retired only', 'name_key' => 'retired only', 'revision' => 1,
            'snapshot' => json_encode(['settings' => ['dialogue.lines.max_characters' => 80], 'inherit' => ['dialogue.lines.min_cut_characters']]),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $retiredId = (string) $this->connection->fetchOne('SELECT id FROM core_profile_settings_preset WHERE name_key = ?', ['retired only']);
        $retiredSnapshot = $this->connection->fetchOne('SELECT snapshot FROM core_profile_settings_preset WHERE id = ?', [$retiredId]);
        $untouched = ProfileSettingsPreset::apply($retiredId, ['profile_id' => 1, 'expected' => $this->expected($profile), 'expected_revision' => 1]);
        self::assertFalse($untouched['changed']);
        self::assertSame(0, $untouched['settings_updated']);
        self::assertSame($storedMetadata, $this->connection->fetchOne('SELECT metadata FROM core_profiles WHERE id = 1'));
        self::assertSame($retiredSnapshot, $this->connection->fetchOne('SELECT snapshot FROM core_profile_settings_preset WHERE id = ?', [$retiredId]));

        $this->connection->insert('core_profile_settings_preset', [
            'name' => 'Mixed lines', 'name_key' => 'mixed lines', 'revision' => 1,
            'snapshot' => json_encode([
                'settings' => ['dialogue.lines.first_min_characters' => 4, $words => 40],
                'inherit' => ['dialogue.lines.later_min_characters', ConfigManager::AUTO_GREETING_ENABLED],
            ]),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $mixedId = (string) $this->connection->fetchOne('SELECT id FROM core_profile_settings_preset WHERE name_key = ?', ['mixed lines']);
        $mixedSnapshot = $this->connection->fetchOne('SELECT snapshot FROM core_profile_settings_preset WHERE id = ?', [$mixedId]);
        $applied = ProfileSettingsPreset::apply($mixedId, ['profile_id' => 1, 'expected' => $this->expected($this->metadata(1)), 'expected_revision' => 1]);
        self::assertTrue($applied['changed']);
        self::assertSame(2, $applied['settings_updated']);
        $after = $this->metadata(1);
        self::assertSame('keep', $after['note']);
        self::assertEqualsCanonicalizing([
            'dialogue.lines.first_min_characters' => 8, 'UNKNOWN_LEGACY' => 'x', $words => 40,
        ], $after['settings']);
        self::assertSame($mixedSnapshot, $this->connection->fetchOne('SELECT snapshot FROM core_profile_settings_preset WHERE id = ?', [$mixedId]));

        $saved = ProfileSettingsPreset::saveNew(['name' => 'Current', 'profile_id' => 1, 'expected' => $this->expected($after)])['preset'];
        $captured = ProfileSettingsPreset::export((string) $saved['id'])['document'];
        self::assertArrayNotHasKey('dialogue.lines.first_min_characters', $captured['settings']);
        self::assertNotContains('dialogue.lines.first_min_characters', $captured['inherit']);
        self::assertSame(40, $captured['settings'][$words]);
        self::assertSame(8, $this->metadata(1)['settings']['dialogue.lines.first_min_characters']);
    }

    /** Writes a profile row and returns the metadata as stored. */
    private function profile(int $id, string $label, ?array $metadata, bool $update = false): ?array
    {
        $encoded = $metadata === null ? null : json_encode($metadata, JSON_THROW_ON_ERROR);
        if ($update) {
            $this->connection->executeStatement('UPDATE core_profiles SET metadata = ? WHERE id = ?', [$encoded, $id]);
        } else {
            $this->connection->insert('core_profiles', ['id' => $id, 'label' => $label, 'metadata' => $encoded]);
        }
        return $this->metadata($id);
    }

    /** Reads a profile's stored metadata. */
    private function metadata(int $id): ?array
    {
        $stored = $this->connection->fetchOne('SELECT metadata FROM core_profiles WHERE id = ?', [$id]);
        return $stored === null ? null : json_decode($stored, true, 64, JSON_THROW_ON_ERROR);
    }

    /** Returns the override revisions an editor reading this metadata would send. */
    private function expected(?array $metadata): array
    {
        $manager = new ConfigManager();
        $expected = [];
        foreach (ProfileSettingsPreset::profileKeys($manager) as $key) {
            $expected[$key] = $manager->overrideStatus($key, is_array($metadata['settings'] ?? null) && !array_is_list($metadata['settings']) ? $metadata : null)['revision'];
        }
        return $expected;
    }

    /** Expects an edit API status. */
    private function assertStatus(int $status, callable $call): void
    {
        try {
            $call();
            self::fail('Expected status ' . $status . '.');
        } catch (EditError $error) {
            self::assertSame($status, $error->getStatus(), $error->getMessage());
        }
    }

    /** Expects a refused request body. */
    private function assertInvalid(callable $call): void
    {
        try {
            $call();
            self::fail('Expected a refused request.');
        } catch (InvalidArgumentException $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }
}
