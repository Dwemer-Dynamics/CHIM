<?php

declare(strict_types=1);

namespace Chim\Tests\ConfigManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractNpc;
use Chim\Core\Entities\Base\AbstractProfile;
use Chim\Core\Entities\System\NpcDynamicBiography;
use Chim\Lib\PronunciationDictionary;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ListenerManager\ReplyChunker;
use Chim\Managers\ListenerManager\ReplyLineLimits;
use Chim\Managers\MemoryManager\MiniMe\MiniMeClient;
use Chim\Managers\QuestEngine\QuestCommentSpeaker;
use Chim\Tests\Support\SettingsDatabase;
use Chim\Tests\Workers\Support\WorkerDatabase;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigManagerTest extends TestCase
{
    protected function setUp(): void
    {
        SettingsDatabase::boot();
    }

    /** The task switches keep today's behavior by default, and the task connectors are global, optional connector references. */
    public function testTaskSwitchesAndConnectorsKeepCurrentDefaults(): void
    {
        $manager = new ConfigManager();
        self::assertTrue($manager->get(ConfigManager::BGL_LLM_ENABLED));
        self::assertFalse($manager->get(ConfigManager::BIOGRAPHY_DYNAMIC_ENABLED));
        self::assertFalse($manager->get(ConfigManager::BIOGRAPHY_DYNAMIC_NPC_DEFAULT));
        self::assertTrue($manager->get(ConfigManager::BIOGRAPHY_AUTOFILL_ENABLED));
        self::assertNull($manager->get(ConfigManager::BIOGRAPHY_GENERATION_CONNECTOR_ID));
        $connectors = ConfigManager::connectorSettings();
        $definitions = array_column($manager->definitions(), null, 'key');
        foreach ([ConfigManager::BIOGRAPHY_GENERATION_CONNECTOR_ID] as $key) {
            self::assertSame('llm', $connectors[$key], $key);
            foreach ([0, -1, '5', true] as $invalid) {
                try {
                    $manager->set($key, $invalid);
                    self::fail('An invalid connector ID must be rejected.');
                } catch (InvalidArgumentException) {
                    self::assertNull($manager->get($key));
                }
            }
        }
        self::assertArrayNotHasKey(ConfigManager::BGL_LLM_ENABLED, $connectors);
        foreach ([ConfigManager::BGL_LLM_ENABLED, ConfigManager::BIOGRAPHY_GENERATION_CONNECTOR_ID] as $key) {
            self::assertSame([ConfigManager::SCOPE_GLOBAL], $definitions[$key]['scopes'], $key);
        }

        // Pausing changes neither the connector nor the roster switch, which stays an NPC setting.
        self::assertFalse($manager->set(ConfigManager::BGL_LLM_ENABLED, false));
        self::assertNull($manager->get(ConfigManager::BGL_LLM_CONNECTOR_ID));
        self::assertSame([ConfigManager::SCOPE_NPC], $definitions[ConfigManager::BGL_ENABLED]['scopes']);
        foreach (['false', 0, null] as $invalid) {
            try {
                $manager->set(ConfigManager::BGL_LLM_ENABLED, $invalid);
                self::fail('An invalid switch must be rejected.');
            } catch (InvalidArgumentException) {
                self::assertFalse($manager->get(ConfigManager::BGL_LLM_ENABLED));
            }
        }
    }

    /** Covers the profile override contract and the storage validation boundary. */
    public function testSharedRoleplayGuidanceReplacesGlobalTextAndValidatesUnicode(): void
    {
        $manager = new ConfigManager();
        $key = ConfigManager::DIALOGUE_ROLEPLAY_GUIDANCE;
        $npcKey = ConfigManager::DIALOGUE_NPC_ROLEPLAY_GUIDANCE;
        $definitions = array_column($manager->definitions(), null, 'key');
        self::assertSame([ConfigManager::SCOPE_GLOBAL, ConfigManager::SCOPE_PROFILE], $definitions[$key]['scopes']);
        self::assertSame([ConfigManager::SCOPE_NPC], $definitions[$npcKey]['scopes']);
        self::assertSame('multiline_text', $definitions[$npcKey]['type']);
        self::assertSame('', $definitions[$npcKey]['default']);
        self::assertSame(['type' => 'string', 'maxLength' => 4000], $definitions[$npcKey]['json_schema']);
        self::assertSame('', $manager->get($key));
        self::assertSame('', $manager->get($npcKey));
        self::assertSame("First\nSecond", $manager->set($key, "First\r\nSecond"));
        // With no character, the NPC key is the shared global text. It cannot be stored as a global row.
        self::assertSame(['key' => $npcKey, 'value' => "First\nSecond", 'source' => 'global', 'profile_id' => null], $manager->explain($npcKey));
        try {
            $manager->set($npcKey, 'NPC text');
            self::fail('NPC guidance was stored as a global setting.');
        } catch (InvalidArgumentException) {
            self::assertSame("First\nSecond", $manager->get($key));
        }
        self::assertSame("First\nSecond", $manager->getForProfile($key, ['settings' => []]));
        self::assertSame('Profile', $manager->getForProfile($key, ['settings' => [$key => 'Profile']]));
        self::assertSame('', $manager->getForProfile($key, ['settings' => [$key => '']]));
        $saved = $manager->validateMetadata(ConfigManager::SCOPE_NPC, ['settings' => [$npcKey => "NPC\r\ntext"]], null);
        self::assertSame("NPC\ntext", $saved['settings'][$npcKey]);
        self::assertSame('', $manager->validateMetadata(ConfigManager::SCOPE_NPC, ['settings' => [$npcKey => '']], null)['settings'][$npcKey]);
        foreach ([ConfigManager::SCOPE_PROFILE, ConfigManager::SCOPE_GLOBAL] as $scope) {
            try {
                $manager->validateMetadata($scope, ['settings' => [$npcKey => 'NPC text']], null);
                self::fail('NPC guidance was accepted at ' . $scope . ' scope.');
            } catch (InvalidArgumentException) {
                self::assertSame("First\nSecond", $manager->get($key));
            }
        }

        $max = str_repeat("\u{1F409}", 4000);
        self::assertSame($max, $manager->set($key, $max));
        foreach ([$max . 'x', "bad\xFF", "bad\0", "bad\u{0085}", "bad\r", null] as $invalid) {
            try {
                $manager->set($key, $invalid);
                self::fail('Invalid guidance was accepted.');
            } catch (InvalidArgumentException) {
                self::assertSame($max, $manager->get($key));
            }
            try {
                $manager->validateMetadata(ConfigManager::SCOPE_NPC, ['settings' => [$npcKey => $invalid]], null);
                self::fail('Invalid NPC guidance was accepted.');
            } catch (InvalidArgumentException) {
                self::assertSame($max, $manager->explain($npcKey)['value']);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $manager->validateMetadata(ConfigManager::SCOPE_NPC, ['settings' => [$key => 'NPC text']], null);
    }

    public function testPlayerTtsDefaultsToDisabledAndCanBeUpdated(): void
    {
        $manager = new ConfigManager();

        self::assertFalse($manager->get(ConfigManager::PLAYER_TTS));
        self::assertSame(true, $manager->set(ConfigManager::PLAYER_TTS, true));
        self::assertTrue($manager->get(ConfigManager::PLAYER_TTS));
    }

    /** Malformed saved values cannot opt an NPC in to private thoughts. */
    public function testPrivateThoughtsGlobalAndProfileValuesRequireJsonBooleans(): void
    {
        $manager = new ConfigManager();
        $key = ConfigManager::DIALOGUE_PRIVATE_THOUGHTS_ENABLED;
        self::assertFalse($manager->get($key));
        $connection = Database::getEntityManager()->getConnection();
        $connection->insert('core_config_setting', [
            'config_key' => $key,
            'config_value' => '"true"',
            'updated_at' => '2026-11-28 00:00:00',
        ]);
        self::assertFalse($manager->get($key));
        self::assertFalse($manager->getMany($key)[$key]);
        self::assertSame('default', $manager->explain($key)['source']);
        self::assertSame(['global'], $manager->explain($key)['ignored']);

        $manager->set($key, true);
        self::assertTrue($manager->getForProfile($key, ['settings' => [$key => 'false']]));
        self::assertFalse($manager->getForProfile($key, ['settings' => [$key => false]]));
        self::assertTrue($manager->all()[$key]);
    }

    /** The retired reply-timing switch is ignored. Capture no longer reads it. */
    public function testReplyTraceEnabledIsRetired(): void
    {
        $manager = new ConfigManager();

        self::assertContains('diagnostics.reply_trace.enabled', ConfigManager::RETIRED_SETTING_KEYS);
        self::assertNotContains('diagnostics.reply_trace.enabled', array_column($manager->definitions(), 'key'));
        self::assertSame([], $manager->metadataWarnings(ConfigManager::SCOPE_GLOBAL, [
            'settings' => ['diagnostics.reply_trace.enabled' => false],
        ]));
        $this->expectException(InvalidArgumentException::class);
        $manager->get('diagnostics.reply_trace.enabled');
    }

    /** Ambiguous push-to-talk has no on/off setting. A stored speech.target_enabled row is ignored. */
    public function testSpeechTargetEnabledIsRetired(): void
    {
        $manager = new ConfigManager();

        self::assertContains('speech.target_enabled', ConfigManager::RETIRED_SETTING_KEYS);
        self::assertNotContains('speech.target_enabled', array_column($manager->definitions(), 'key'));
        self::assertSame([], $manager->metadataWarnings(ConfigManager::SCOPE_GLOBAL, [
            'settings' => ['speech.target_enabled' => false],
        ]));
        $this->expectException(InvalidArgumentException::class);
        $manager->get('speech.target_enabled');
    }

    /** The Rechat decision choice and end-conversation cooldown are retired settings, not connector or dialogue controls. */
    public function testRechatDecisionAndCooldownSettingsAreRetired(): void
    {
        $manager = new ConfigManager();
        $definitions = array_column($manager->definitions(), 'key');
        foreach ([...ConfigManager::OLD_DECISION_SETTING_KEYS, 'dialogue.rechat.end_conversation_cooldown'] as $key) {
            self::assertContains($key, ConfigManager::RETIRED_SETTING_KEYS);
            self::assertNotContains($key, $definitions);
            try {
                $manager->get($key);
                self::fail('A retired Rechat key was still readable.');
            } catch (InvalidArgumentException) {
                self::assertArrayNotHasKey($key, ConfigManager::connectorSettings());
            }
        }
    }

    /** Oghma routing has no connector until one is set globally; the connector is a checked LLM reference. */
    public function testOghmaRoutingIsOffWithoutAConnectorAndGlobalOnly(): void
    {
        $manager = new ConfigManager();
        self::assertNull($manager->get(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID));
        self::assertSame('llm', ConfigManager::connectorSettings()[ConfigManager::OGHMA_ROUTING_CONNECTOR_ID]);
        $definitions = array_column($manager->definitions(), null, 'key');
        self::assertSame([ConfigManager::SCOPE_GLOBAL], $definitions[ConfigManager::OGHMA_ROUTING_CONNECTOR_ID]['scopes']);
        self::assertSame('oghma', $definitions[ConfigManager::OGHMA_ROUTING_CONNECTOR_ID]['group']);
        // Checked before any connector lookup, so no connector table is needed here.
        foreach ([-1, '5', true] as $invalid) {
            try {
                $manager->set(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID, $invalid);
                self::fail('An invalid connector ID must be rejected.');
            } catch (InvalidArgumentException) {
                self::assertNull($manager->get(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID));
            }
        }
        // It may not be set for an NPC or a profile, so routing is decided once for every NPC.
        foreach ([ConfigManager::SCOPE_NPC, ConfigManager::SCOPE_PROFILE] as $scope) {
            try {
                $manager->validateMetadata($scope, ['settings' => [ConfigManager::OGHMA_ROUTING_CONNECTOR_ID => 5]], null);
                self::fail('A routing override must be rejected.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    /**
     * Forced location and race may be layered and are off by default. The removed Oghma controls are not settings;
     * an unchanged stored value is kept and is not read.
     */
    public function testOghmaParitySettingsDefaultToTheShippedBehavior(): void
    {
        $manager = new ConfigManager();
        $definitions = array_column($manager->definitions(), null, 'key');
        $definitionKeys = array_column($manager->definitions(), 'key');
        $expected = [
            ConfigManager::OGHMA_FORCE_LOCATION => ['bool', false, [ConfigManager::SCOPE_GLOBAL, ConfigManager::SCOPE_PROFILE, ConfigManager::SCOPE_NPC], ['type' => 'boolean']],
            ConfigManager::OGHMA_FORCE_RACE => ['bool', false, [ConfigManager::SCOPE_GLOBAL, ConfigManager::SCOPE_PROFILE, ConfigManager::SCOPE_NPC], ['type' => 'boolean']],
        ];
        foreach ($expected as $key => [$type, $default, $scopes, $schema]) {
            $definition = $definitions[$key];
            self::assertSame([$type, $default, $scopes, $schema, 'oghma'], [
                $definition['type'], $definition['default'], $definition['scopes'], $definition['json_schema'], $definition['group'],
            ], $key);
            self::assertSame($default, $manager->get($key), $key);
        }
        foreach ([
            'oghma.implicit_location',
            'oghma.topic_count',
            'oghma.multilingual_routing',
            'oghma.extractor_fallback',
            'oghma.extractor_timeout_ms',
        ] as $key) {
            self::assertContains($key, ConfigManager::RETIRED_SETTING_KEYS);
            self::assertNotContains($key, $definitionKeys);
            self::assertArrayNotHasKey($key, ConfigManager::connectorSettings());
            try {
                $manager->get($key);
                self::fail('A retired Oghma key was still readable.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
            try {
                $manager->set($key, true);
                self::fail('A retired Oghma key was still writable.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame([], $manager->metadataWarnings(ConfigManager::SCOPE_NPC, ['settings' => [
            'oghma.implicit_location' => false,
            'oghma.topic_count' => 1,
        ]]));
        // An unchanged stored count stays in the metadata. A changed copy is not a setting.
        self::assertSame(
            ['oghma.topic_count' => 2, ConfigManager::OGHMA_FORCE_LOCATION => true],
            $manager->validateMetadata(ConfigManager::SCOPE_NPC, ['settings' => [
                'oghma.topic_count' => 2,
                ConfigManager::OGHMA_FORCE_LOCATION => true,
            ]], ['settings' => [
                'oghma.topic_count' => 2,
                ConfigManager::OGHMA_FORCE_LOCATION => false,
            ]])['settings']
        );

        foreach (['true', 1, null] as $value) {
            try {
                $manager->set(ConfigManager::OGHMA_FORCE_RACE, $value);
                self::fail('oghma.force_race must refuse ' . var_export($value, true));
            } catch (InvalidArgumentException) {
                self::assertFalse($manager->get(ConfigManager::OGHMA_FORCE_RACE));
            }
        }

        foreach ([ConfigManager::SCOPE_NPC, ConfigManager::SCOPE_PROFILE] as $scope) {
            $layered = [ConfigManager::OGHMA_FORCE_LOCATION => true, ConfigManager::OGHMA_FORCE_RACE => true];
            self::assertSame($layered, $manager->validateMetadata($scope, ['settings' => $layered], null)['settings']);
        }
    }

    public function testContextLimitsHaveDefaultsAndRejectInvalidValues(): void
    {
        $manager = new ConfigManager();

        self::assertSame(80, ConfigManager::getContextMaxEvents());
        self::assertSame(10000, ConfigManager::getContextMaxTokens());
        self::assertSame(50, $manager->set(ConfigManager::CONTEXT_MAX_EVENTS, 50));
        self::assertSame(50, ConfigManager::getContextMaxEvents());
        foreach ([0, -1, 201, '30', true] as $value) {
            try {
                $manager->set(ConfigManager::CONTEXT_MAX_EVENTS, $value);
                self::fail('An invalid limit must be rejected.');
            } catch (\InvalidArgumentException) {
                self::assertSame(50, ConfigManager::getContextMaxEvents());
            }
        }
    }

    public function testPlayerVoiceDefaultsToProviderDefaultAndIsNormalized(): void
    {
        $manager = new ConfigManager();

        self::assertSame('', ConfigManager::getPlayerVoiceId());
        self::assertSame('MaleNord', $manager->set(ConfigManager::PLAYER_VOICE_ID, ' MaleNord '));
        self::assertSame('MaleNord', ConfigManager::getPlayerVoiceId());
    }

    public function testPlayerVoiceRejectsNonTextAndOverlongValues(): void
    {
        $manager = new ConfigManager();
        foreach ([true, 12, str_repeat('a', 129), "male\nnord"] as $value) {
            try {
                $manager->set(ConfigManager::PLAYER_VOICE_ID, $value);
                self::fail('Value ' . var_export($value, true) . ' should have been refused.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUnknownKeysAndWrongTypesAreRejected(): void
    {
        $manager = new ConfigManager();

        $this->expectException(InvalidArgumentException::class);
        $manager->set(ConfigManager::PLAYER_TTS, 'true');
    }

    public function testMiniMeIsOnByDefaultAndOffWithoutAUrl(): void
    {
        $manager = new ConfigManager();

        self::assertSame('http://127.0.0.1:8092', ConfigManager::getMiniMeUrl(), 'MiniMe v2 is on by default at its local port.');
        $manager->set(ConfigManager::MINIME_URL, '');
        self::assertNull(ConfigManager::getMiniMeUrl(), 'Enabled without a URL is off.');
        self::assertSame('http://127.0.0.1:8000', $manager->set(ConfigManager::MINIME_URL, ' http://127.0.0.1:8000/ '));
        self::assertSame('http://127.0.0.1:8000', ConfigManager::getMiniMeUrl());
        $manager->set(ConfigManager::MINIME_ENABLED, false);
        self::assertNull(ConfigManager::getMiniMeUrl());
        self::assertNull(MiniMeClient::fromConfig());
        self::assertNull(MiniMeClient::fromConfig(10000), 'A background timeout does not call MiniMe while it is off.');
    }

    /**
     * Family action lines are a global switch, off until benchmarked.
     */
    public function testFamilyActionLinesAreAGlobalSwitchOffByDefault(): void
    {
        $manager = new ConfigManager();
        self::assertFalse($manager->get(ConfigManager::DIALOGUE_ACTIONS_FAMILY_LINES));
        $definition = array_column($manager->definitions(), null, 'key')[ConfigManager::DIALOGUE_ACTIONS_FAMILY_LINES];
        self::assertSame([ConfigManager::SCOPE_GLOBAL], $definition['scopes']);
        $manager->set(ConfigManager::DIALOGUE_ACTIONS_FAMILY_LINES, true);
        self::assertTrue($manager->isOn(ConfigManager::DIALOGUE_ACTIONS_FAMILY_LINES));
    }

    /**
     * minime.timeout_ms and minime.action_trigger are retired. Stored rows stay and are ignored.
     * Dialogue calls use a 400 ms budget unless the caller passes another limit.
     */
    public function testMiniMeTimeoutAndActionTriggerAreRetired(): void
    {
        $manager = new ConfigManager();
        $manager->set(ConfigManager::MINIME_ENABLED, true);
        $manager->set(ConfigManager::MINIME_URL, 'http://127.0.0.1:8000');
        self::assertSame(400, MiniMeClient::DIALOGUE_BUDGET_MS);
        self::assertSame(400, MiniMeClient::fromConfig()?->budgetMs());
        self::assertSame(120, MiniMeClient::fromConfig(120)?->budgetMs());
        self::assertNull(MiniMeClient::fromConfig(0));
        self::assertSame(10000, MiniMeClient::fromConfig(10000)?->budgetMs());

        self::assertContains('minime.timeout_ms', ConfigManager::RETIRED_SETTING_KEYS);
        self::assertNotContains('minime.timeout_ms', array_column($manager->definitions(), 'key'));
        try {
            $manager->get('minime.timeout_ms');
            self::fail('minime.timeout_ms was still readable.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $manager->metadataWarnings(ConfigManager::SCOPE_GLOBAL, ['settings' => ['minime.timeout_ms' => 50]]));
        }
        self::assertContains('minime.action_trigger', ConfigManager::RETIRED_SETTING_KEYS);
        self::assertNotContains('minime.action_trigger', array_column($manager->definitions(), 'key'));
        self::assertSame([], $manager->metadataWarnings(ConfigManager::SCOPE_NPC, ['settings' => ['minime.action_trigger' => false]]));
        $cooldown = ConfigManager::DIARY_COOLDOWN_SECONDS;
        $stored = ['settings' => ['minime.timeout_ms' => 80, $cooldown => 30]];
        $kept = $manager->validateMetadata(ConfigManager::SCOPE_NPC, [
            'settings' => ['minime.timeout_ms' => 80, $cooldown => 40],
        ], $stored);
        self::assertSame(40, $kept['settings'][$cooldown]);
        self::assertSame(80, $kept['settings']['minime.timeout_ms']);
        try {
            $manager->validateMetadata(ConfigManager::SCOPE_GLOBAL, ['settings' => ['minime.timeout_ms' => 80]], ['settings' => []]);
            self::fail('A new retired MiniMe value was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('minime.timeout_ms', $exception->getMessage());
        }
    }

    public function testMiniMeUrlMustBeHttp(): void
    {
        $manager = new ConfigManager();
        foreach (['ftp://host', 'localhost:8000', 12, 'http://a b'] as $value) {
            try {
                $manager->set(ConfigManager::MINIME_URL, $value);
                self::fail('Value ' . var_export($value, true) . ' should have been refused.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame('', $manager->set(ConfigManager::MINIME_URL, ''));
    }

    /**
     * Recall cutoffs, bonus weights, the recency half-life and time labels are fixed.
     * Stored overrides of those keys are ignored. The recall limit and switch stay settings.
     */
    public function testRecallTuningIsFixedAndTheLimitRemains(): void
    {
        $manager = new ConfigManager();
        $definitions = array_column($manager->definitions(), 'key');
        $retired = [
            'memory.recall.threshold',
            'memory.recall.post_threshold',
            'memory.recall.trigger_floor',
            'memory.fts.threshold',
            'memory.recall.weight.recency',
            'memory.recall.weight.people',
            'memory.recall.weight.place',
            'memory.recall.weight.emotion',
            'memory.recall.weight.importance',
            'memory.recall.recency_half_life_days',
            'memory.recall.time_labels',
            'MEMORY_RECALL_THRESHOLD',
            'MEMORY_POST_RECALL_THRESHOLD',
            'MEMORY_FTS_THRESHOLD',
        ];
        foreach ($retired as $key) {
            self::assertContains($key, ConfigManager::RETIRED_SETTING_KEYS, $key);
            self::assertNotContains($key, $definitions, $key);
        }
        self::assertSame([], $manager->metadataWarnings(ConfigManager::SCOPE_GLOBAL, ['settings' => [
            'memory.recall.threshold' => 0.1,
            'memory.recall.time_labels' => false,
            'MEMORY_FTS_THRESHOLD' => 0.2,
        ]]));
        self::assertSame(
            ['Unknown stored setting memory.recall.thresholds is ignored.'],
            $manager->metadataWarnings(ConfigManager::SCOPE_GLOBAL, ['settings' => ['memory.recall.thresholds' => 0.1]])
        );

        $connection = Database::getEntityManager()->getConnection();
        foreach ([
            'memory.recall.threshold' => 0.1,
            'memory.fts.threshold' => 0.99,
            'memory.recall.weight.recency' => 1,
            'memory.recall.recency_half_life_days' => 1,
            'memory.recall.time_labels' => false,
        ] as $key => $value) {
            $connection->insert('core_config_setting', [
                'config_key' => $key,
                'config_value' => json_encode($value),
                'updated_at' => '2026-11-26 00:00:00.000000',
            ]);
        }
        self::assertArrayNotHasKey('memory.recall.threshold', $manager->all());
        self::assertTrue($manager->get(ConfigManager::MEMORY_RECALL_ENABLED));
        self::assertSame(3, ConfigManager::getMemoryRecallLimit());
        self::assertSame(7, $manager->set(ConfigManager::MEMORY_RECALL_LIMIT, 7));
        self::assertSame(7, ConfigManager::getMemoryRecallLimit());
        self::assertContains(ConfigManager::MEMORY_RECALL_LIMIT, $definitions);
        self::assertContains(ConfigManager::MEMORY_RECALL_ENABLED, $definitions);
    }

    /** Saved embedding size and switch rows are ignored. MiniMe's own settings stay. */
    public function testEmbeddingSettingsAreRetired(): void
    {
        $manager = new ConfigManager();
        $definitions = array_column($manager->definitions(), 'key');
        foreach (['memory.embedding.dimensions', 'memory.embedding.enabled'] as $key) {
            self::assertContains($key, ConfigManager::RETIRED_SETTING_KEYS);
            self::assertNotContains($key, $definitions);
            try {
                $manager->get($key);
                self::fail('A retired embedding key was still readable.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
            try {
                $manager->get(strtoupper(str_replace('.', '_', $key)));
                self::fail('A retired embedding alias was still readable.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame([], $manager->metadataWarnings(ConfigManager::SCOPE_GLOBAL, [
            'settings' => ['memory.embedding.dimensions' => 768, 'memory.embedding.enabled' => false, 'MEMORY_EMBEDDING_DIMENSIONS' => 768],
        ]));
        self::assertContains(ConfigManager::MINIME_ENABLED, $definitions);
        self::assertContains(ConfigManager::MINIME_URL, $definitions);
        // MiniMe v2 is on by default at its local port.
        self::assertTrue($manager->get(ConfigManager::MINIME_ENABLED));
        self::assertSame('http://127.0.0.1:8092', $manager->get(ConfigManager::MINIME_URL));
    }

    public function testUnknownKeyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ConfigManager())->get('UNKNOWN');
    }

    /**
     * A profile's "settings" object overrides the global value; words count as booleans and invalid values are skipped.
     */
    public function testProfileSettingsFollowTheProfileThenTheGlobalValue(): void
    {
        $manager = new ConfigManager();
        $key = ConfigManager::CONTEXT_INCLUDE_BOOK_READ;
        $profile = static fn (mixed $value): array => ['settings' => [$key => $value]];

        self::assertTrue($manager->getForProfile($key, null));
        self::assertFalse($manager->getForProfile($key, $profile(false)));
        self::assertFalse($manager->getForProfile($key, $profile('off')));
        self::assertFalse($manager->getForProfile($key, $profile(0)));
        self::assertTrue($manager->getForProfile($key, $profile('maybe')));
        // Only the settings object holds overrides.
        self::assertTrue($manager->getForProfile($key, [$key => false]));

        $manager->set($key, false);
        self::assertFalse($manager->getForProfile($key, []));
        self::assertTrue($manager->getForProfile($key, $profile('1')));
    }

    /**
     * The four ordinary group settings have one Global value a named profile may override. With no Global row stored
     * they read exactly as before; a stored Global value applies where a profile sets nothing, and a profile's own
     * value (0 and an empty list included) still wins. Latest diary context stays profile only.
     * Private thoughts allow Global, Profile and NPC overrides.
     */
    public function testOrdinaryGroupSettingsHaveAGlobalValueProfilesOverride(): void
    {
        $manager = new ConfigManager();
        $definitions = array_column($manager->definitions(), null, 'key');
        self::assertSame([ConfigManager::SCOPE_GLOBAL], $definitions['conversations.max_turns']['scopes']);
        self::assertArrayNotHasKey('dialogue.rechat.follow_up_limit', $definitions);
        self::assertArrayNotHasKey('dialogue.rechat.follow_up_chance', $definitions);
        $keys = [ConfigManager::BORED_EVENT_CHANCE, ConfigManager::BIOGRAPHY_DYNAMIC_FIELDS];
        foreach ($keys as $key) {
            self::assertSame([ConfigManager::SCOPE_GLOBAL, ConfigManager::SCOPE_PROFILE], $definitions[$key]['scopes'], $key);
        }
        self::assertSame([ConfigManager::SCOPE_GLOBAL, ConfigManager::SCOPE_PROFILE, ConfigManager::SCOPE_NPC],
            $definitions[ConfigManager::DIALOGUE_PRIVATE_THOUGHTS_ENABLED]['scopes']);
        self::assertSame([ConfigManager::SCOPE_PROFILE], $definitions[ConfigManager::DIARY_LATEST_CONTEXT_ENABLED]['scopes']);

        // Unset everywhere: the built-in defaults, as before the Global scope existed.
        self::assertSame(0, $manager->getForProfile(ConfigManager::BORED_EVENT_CHANCE, []));
        self::assertSame(NpcDynamicBiography::DEFAULT_FIELDS, $manager->getForProfile(ConfigManager::BIOGRAPHY_DYNAMIC_FIELDS, []));

        $manager->set(ConfigManager::BORED_EVENT_CHANCE, 40);
        $manager->set(ConfigManager::BIOGRAPHY_DYNAMIC_FIELDS, ['personality']);
        self::assertSame(40, $manager->getForProfile(ConfigManager::BORED_EVENT_CHANCE, ['settings' => []]));
        self::assertSame(['personality'], $manager->getForProfile(ConfigManager::BIOGRAPHY_DYNAMIC_FIELDS, null));
        // A profile's exact 0 and empty list are its own differences and still win over Global.
        self::assertSame(0, $manager->getForProfile(ConfigManager::BORED_EVENT_CHANCE, ['settings' => [ConfigManager::BORED_EVENT_CHANCE => 0]]));
        self::assertSame([], $manager->getForProfile(ConfigManager::BIOGRAPHY_DYNAMIC_FIELDS, ['settings' => [ConfigManager::BIOGRAPHY_DYNAMIC_FIELDS => []]]));
        // An invalid profile value is skipped, so Global decides.
        self::assertSame(40, $manager->getForProfile(ConfigManager::BORED_EVENT_CHANCE, ['settings' => [ConfigManager::BORED_EVENT_CHANCE => 5000]]));

        // The dynamic profile resolver reads Global last, only when one is stored and valid, then the default fields.
        $none = static fn (): mixed => null;
        self::assertSame(['fields' => NpcDynamicBiography::DEFAULT_FIELDS, 'source' => 'default'], NpcDynamicBiography::resolveFields(false, null, $none, $none));
        self::assertSame(['fields' => NpcDynamicBiography::DEFAULT_FIELDS, 'source' => 'default'], NpcDynamicBiography::resolveFields(false, null, $none, $none, $none));
        self::assertSame(['fields' => ['goals'], 'source' => 'global'],
            NpcDynamicBiography::resolveFields(false, null, $none, $none, static fn (): mixed => ['goals']));
        self::assertSame(['fields' => [], 'source' => 'npc_defaults'],
            NpcDynamicBiography::resolveFields(false, null, $none, static fn (): mixed => [], static fn (): mixed => ['goals']));
        self::assertSame(['fields' => [], 'source' => 'profile'],
            NpcDynamicBiography::resolveFields(false, null, static fn (): mixed => [], $none, static fn (): mixed => ['goals']));
        self::assertSame(['fields' => NpcDynamicBiography::DEFAULT_FIELDS, 'source' => 'default'],
            NpcDynamicBiography::resolveFields(false, null, $none, $none, static fn (): mixed => ['bio']));
    }

    /**
     * Only settings with the profile scope read the profile; the definitions say which ones have it, and their group.
     */
    public function testOnlyProfileSettingsReadTheProfile(): void
    {
        $manager = new ConfigManager();

        self::assertSame(5, $manager->getForProfile(ConfigManager::CONTEXT_MAX_EVENTS, ['settings' => [ConfigManager::CONTEXT_MAX_EVENTS => 5]]));
        $definitions = array_column($manager->definitions(), null, 'key');
        self::assertSame(['global', 'profile', 'npc'], $definitions[ConfigManager::CONTEXT_INCLUDE_BOOK_READ]['scopes']);
        self::assertSame(['global', 'profile', 'npc'], $definitions[ConfigManager::CONTEXT_MAX_EVENTS]['scopes']);
        self::assertSame(['global', 'profile', 'npc'], $definitions[ConfigManager::CONTEXT_MAX_TOKENS]['scopes']);
        self::assertSame('context', $definitions[ConfigManager::CONTEXT_MAX_EVENTS]['group']);
        self::assertSame('memory', $definitions[ConfigManager::MIDDLE_TERM_ENABLED]['group']);

        // The STT connector choice is global only, off (0) by default, and ignores profile overrides.
        self::assertSame(['global'], $definitions[ConfigManager::STT_CONNECTOR_ID]['scopes']);
        self::assertSame('stt', $definitions[ConfigManager::STT_CONNECTOR_ID]['group']);
        self::assertSame(0, $definitions[ConfigManager::STT_CONNECTOR_ID]['default']);
        self::assertSame(0, $manager->getForProfile(ConfigManager::STT_CONNECTOR_ID, ['settings' => [ConfigManager::STT_CONNECTOR_ID => 3]]));
    }

    /**
     * Spoken-line lengths are ReplyChunker's built-in constants. The old dialogue.lines keys are not settings.
     */
    public function testSpokenLineLengthsStayTheChunkerDefaults(): void
    {
        $limits = new ReplyLineLimits();
        self::assertSame(ReplyChunker::FIRST_LINE_MIN_CHARACTERS, $limits->firstLineMin);
        self::assertSame(ReplyChunker::LATER_LINE_MIN_CHARACTERS, $limits->laterLineMin);
        self::assertSame(ReplyChunker::MAX_SENTENCE_CHARACTERS, $limits->max);
        self::assertSame(ReplyChunker::MIN_CUT_CHARACTERS, $limits->minCut);
        self::assertSame([15, 120, 200, 30], [
            ReplyChunker::FIRST_LINE_MIN_CHARACTERS,
            ReplyChunker::LATER_LINE_MIN_CHARACTERS,
            ReplyChunker::MAX_SENTENCE_CHARACTERS,
            ReplyChunker::MIN_CUT_CHARACTERS,
        ]);
        $manager = new ConfigManager();
        $definitions = array_column($manager->definitions(), 'key');
        foreach ([
            'dialogue.lines.first_min_characters',
            'dialogue.lines.later_min_characters',
            'dialogue.lines.max_characters',
            'dialogue.lines.min_cut_characters',
        ] as $key) {
            self::assertContains($key, ConfigManager::RETIRED_SETTING_KEYS);
            self::assertNotContains($key, $definitions);
        }
        self::assertSame([], $manager->metadataWarnings(ConfigManager::SCOPE_PROFILE, ['settings' => [
            'dialogue.lines.max_characters' => 80,
        ]]));
        self::assertSame(
            ['Unknown stored setting dialogue.lines.max_character is ignored.'],
            $manager->metadataWarnings(ConfigManager::SCOPE_NPC, ['settings' => ['dialogue.lines.max_character' => 80]])
        );
    }

    /**
     * Keys are dotted; the old UPPER_SNAKE names still reach the same setting.
     */
    public function testOldKeysStillReachTheirSetting(): void
    {
        $manager = new ConfigManager();

        self::assertSame('context.max_events', ConfigManager::CONTEXT_MAX_EVENTS);
        $manager->set('CONTEXT_MAX_EVENTS', 12);
        self::assertSame(12, $manager->get('context.max_events'));
        self::assertSame(12, $manager->get(' Context.Max_Events '));
        self::assertSame(ConfigManager::MINIME_URL, ConfigManager::normalizeKey('minime_url'));
    }

    /**
     * Without an NPC, explain() reports whether the global value is stored or the default.
     */
    public function testExplainTellsWhereTheGlobalValueComesFrom(): void
    {
        $manager = new ConfigManager();
        $key = ConfigManager::CONTEXT_INCLUDE_LOCATION;

        self::assertSame(['key' => $key, 'value' => true, 'source' => 'default', 'profile_id' => null], $manager->explain($key));
        $manager->set($key, false);
        self::assertSame(['key' => $key, 'value' => false, 'source' => 'global', 'profile_id' => null], $manager->explain($key));
        self::assertFalse($manager->isOn($key));
    }

    /**
     * The built-in spellings replace whole words in any case and script, the longest rule first, in one pass.
     */
    #[DataProvider('spokenLines')]
    public function testPronunciationDefaultsReplaceWholeWords(string $written, string $spoken): void
    {
        self::assertSame($spoken, PronunciationDictionary::fromRules([], true)->apply($written));
    }

    /**
     * Lists written lines and the text the built-in spellings make of them.
     *
     * @return array<string, array{string, string}>
     */
    public static function spokenLines(): array
    {
        return [
            'case and possessive' => ["The JARL said: Jarl's men.", "The Yarl said: Yarl's men."],
            'inside a word' => ['Jarlsberg, jarl_x, 1Jarl, Jarl1', 'Jarlsberg, jarl_x, 1Jarl, Jarl1'],
            'combining mark' => ["Jarl\u{0301}", "Jarl\u{0301}"],
            'other scripts' => ['語Jarl 語 Jarl «Jarl»', '語Jarl 語 Yarl «Yarl»'],
            'longest first' => ['Mehrunes Dagon, then Dagon.', 'Mehroons Daygon, then Dagon.'],
            'spaces and apostrophes' => ["Fus  Ro\u{00A0}Dah! The Thu\u{2019}um.", 'Foos Roh Dah! The Thoom.'],
            'punctuation between words' => ['Molag, Bal and Dwemer-made', 'Molag, Bal and Dwemmer-made'],
            'invalid UTF-8' => ["Jarl \xFF", "Jarl \xFF"],
        ];
    }

    /**
     * Configured rules beat the defaults, a disabled one keeps its word, numeric words work, and replacements are literal and never read again.
     */
    public function testPronunciationRulesDecideEachWordOnce(): void
    {
        $dictionary = PronunciationDictionary::fromRules([
            ['source' => 'jarl', 'spoken' => 'Jaarl'],
            ['source' => 'Dwemer', 'spoken' => 'unused', 'enabled' => false],
            ['source' => 'Ulfric', 'spoken' => 'Oolfrick'],
            ['source' => 'Oolfrick', 'spoken' => 'cascaded'],
            ['source' => 'gold', 'spoken' => '$1 \\1 ${0}'],
            ['source' => '42', 'spoken' => 'forty-two'],
            ['source' => '42 Septims', 'spoken' => 'forty-two Septims'],
            ['source' => 'Dagon', 'spoken' => 'Daygon'],
        ], true);

        self::assertSame(
            'Jaarl Dwemer Kahjeet Oolfrick $1 \\1 ${0} forty-two forty-two Septims',
            $dictionary->apply('Jarl Dwemer Khajiit Ulfric gold 42 42 Septims')
        );
        self::assertSame('Jarl', PronunciationDictionary::fromRules([], false)->apply('Jarl'));
        self::assertSame('Mehrunes Daygon', $dictionary->apply('Mehrunes Dagon'));
        // Replacements that would grow a line past the limit leave it as written.
        $long = str_repeat('gold ', 10000);
        self::assertSame($long, $dictionary->apply($long));
    }

    /**
     * The settings refuse rule lists the dictionary cannot use, and store valid ones trimmed with "enabled" set.
     */
    public function testPronunciationRulesAreCheckedBeforeTheyAreStored(): void
    {
        $manager = new ConfigManager();
        $key = ConfigManager::TTS_PRONUNCIATION_RULES;
        $invalid = [
            'not a list' => ['source' => 'Jarl', 'spoken' => 'Yarl'],
            'unknown key' => [['source' => 'Jarl', 'spoken' => 'Yarl', 'race' => 'Nord']],
            'enabled null' => [['source' => 'Jarl', 'spoken' => 'Yarl', 'enabled' => null]],
            'empty spoken' => [['source' => 'Jarl', 'spoken' => ' ']],
            'starts with punctuation' => [['source' => "'em", 'spoken' => 'them']],
            'control character' => [['source' => "Ja\nrl", 'spoken' => 'Yarl']],
            'invisible character' => [['source' => "Ja\u{200B}rl", 'spoken' => 'Yarl']],
            'too long' => [['source' => str_repeat('a', 121), 'spoken' => 'Yarl']],
            'duplicate' => [['source' => 'Jarl', 'spoken' => 'Yarl'], ['source' => 'JARL', 'spoken' => 'Yarl']],
            'too many' => array_map(static fn (int $i): array => ['source' => "w{$i}", 'spoken' => 'x'], range(1, 257)),
        ];
        foreach ($invalid as $case => $rules) {
            try {
                $manager->set($key, $rules);
                self::fail("The rules ({$case}) should have been refused.");
            } catch (InvalidArgumentException) {
                self::assertSame([], $manager->get($key), $case);
            }
        }

        $stored = $manager->set($key, [['source' => '  Fus   Ro Dah ', 'spoken' => ' Fus '], ['source' => '7', 'spoken' => 'seven']]);
        self::assertSame([
            ['source' => 'Fus Ro Dah', 'spoken' => 'Fus', 'enabled' => true],
            ['source' => '7', 'spoken' => 'seven', 'enabled' => true],
        ], $stored);
        self::assertSame($stored, (new ConfigManager())->get($key));
        self::assertTrue($manager->isOn(ConfigManager::TTS_PRONUNCIATION_DEFAULTS));

        $scoped = $manager->set($key, [[
            'source' => 'Jorrvaskr',
            'spoken' => 'Companions Hall',
            'npc_names' => 'Aela, Aela',
            'races' => ['NordRace'],
            'oghma_tags' => 'Companions, whiterun',
        ]]);
        self::assertSame([[
            'source' => 'Jorrvaskr',
            'spoken' => 'Companions Hall',
            'enabled' => true,
            'npc_names' => ['Aela'],
            'races' => ['NordRace'],
            'oghma_tags' => ['companions', 'whiterun'],
        ]], $scoped);
        $manager->set($key, $stored);
    }

    /**
     * Quest comments have a 10% chance by default and 0 is off; a saved profile and per-NPC overrides decide one NPC with a single draw.
     */
    public function testQuestCommentSpeakerReadsProfileAndNpcOverridesWithOneDraw(): void
    {
        $manager = new ConfigManager();
        $definitions = array_column($manager->definitions(), null, 'key');
        self::assertSame(10, $manager->get(ConfigManager::QUEST_NPC_COMMENTS_CHANCE));
        self::assertSame([ConfigManager::SCOPE_GLOBAL, ConfigManager::SCOPE_PROFILE, ConfigManager::SCOPE_NPC],
            $definitions[ConfigManager::QUEST_NPC_COMMENTS_CHANCE]['scopes']);
        self::assertArrayNotHasKey('quest.npc_comments.enabled', $definitions);

        $entityManager = Database::getEntityManager();
        (new SchemaTool($entityManager))->createSchema([
            $entityManager->getClassMetadata(AbstractProfile::class),
            $entityManager->getClassMetadata(AbstractNpc::class),
        ]);
        $db = $entityManager->getConnection();
        // Global turns comments off; the profile sets 40%, Lydia raises her own chance, Faendal turns them off, Ralof keeps Global.
        $manager->set(ConfigManager::QUEST_NPC_COMMENTS_CHANCE, 0);
        $db->insert('core_profiles', ['id' => 3, 'label' => 'Talkative', 'metadata' => json_encode(['settings' => [
            ConfigManager::QUEST_NPC_COMMENTS_CHANCE => 40,
        ]])]);
        $npc = static fn (int $id, string $name, ?int $profile, array $settings): int => $db->insert('core_npc', [
            'character_id' => $id, 'canonical_name' => $name, 'profile_id' => $profile, 'npc_favorite' => 0, 'lock_profile' => 0,
            'metadata' => json_encode(['settings' => (object) $settings]),
        ]);
        $npc(42, 'Lydia', 3, [ConfigManager::QUEST_NPC_COMMENTS_CHANCE => 90]);
        $npc(43, 'Faendal', 3, [ConfigManager::QUEST_NPC_COMMENTS_CHANCE => 0]);
        $npc(44, 'Camilla', 3, []);
        $npc(45, 'Ralof', null, []);

        $draws = [];
        $speaker = static function (int ...$results) use (&$draws): QuestCommentSpeaker {
            return new QuestCommentSpeaker(new ConfigManager(), static function (int $min, int $max) use (&$draws, &$results): int {
                $draws[] = [$min, $max];
                return array_shift($results);
            });
        };
        $fallback = static fn (string $reason): array => ['speaker' => QuestCommentSpeaker::NARRATOR, 'character_id' => null, 'reason' => $reason];
        $chosen = static fn (int $id): array => ['speaker' => QuestCommentSpeaker::NPC, 'character_id' => $id, 'reason' => QuestCommentSpeaker::CHOSEN];

        // Nobody enabled: only narrator fallback eligibility, and nothing is drawn.
        self::assertSame($fallback(QuestCommentSpeaker::NO_ENABLED_NPC), $speaker()->choose([43, 45, 43]));
        self::assertSame([], $draws);

        // Lydia (90%) and Camilla (40%) are enabled, each counted once: one draw from 1 to 200, the first hundred is Lydia's.
        self::assertSame($chosen(42), $speaker(90)->choose([42, 43, 44, 42, 45]));
        self::assertSame($fallback(QuestCommentSpeaker::CHANCE_MISSED), $speaker(91)->choose([42, 43, 44, 42, 45]));
        self::assertSame($chosen(44), $speaker(140)->choose([42, 44]));
        self::assertSame($fallback(QuestCommentSpeaker::CHANCE_MISSED), $speaker(141)->choose([42, 44]));
        self::assertSame([[1, 200], [1, 200], [1, 200], [1, 200]], $draws);

        // The protected NPC defaults profile raises a profile-less NPC's chance to 100, and an NPC's own 0 still wins.
        $db->insert('core_profiles', ['id' => 9, 'label' => 'NPC defaults', 'settings_role' => ConfigManager::NPC_DEFAULTS_ROLE,
            'metadata' => json_encode(['settings' => [ConfigManager::QUEST_NPC_COMMENTS_CHANCE => 100]])]);
        $npc(46, 'Hadvar', null, [ConfigManager::QUEST_NPC_COMMENTS_CHANCE => 0]);
        $draws = [];
        self::assertSame($fallback(QuestCommentSpeaker::NO_ENABLED_NPC), $speaker()->choose([43]));
        self::assertSame($chosen(45), $speaker(100)->choose([45]));
        self::assertSame($fallback(QuestCommentSpeaker::NO_ENABLED_NPC), $speaker()->choose([46]));
        self::assertSame([[1, 100]], $draws);

        // Non-positive or non-integer IDs, and more than the cap, are refused before anything is drawn; exactly the cap is accepted.
        $draws = [];
        foreach ([[0], [-4], ['42'], array_fill(0, QuestCommentSpeaker::MAX_CANDIDATES + 1, 42)] as $ids) {
            try {
                $speaker(1)->choose($ids);
                self::fail('Refused IDs were accepted: ' . json_encode($ids));
            } catch (InvalidArgumentException) {
            }
        }
        self::assertSame([], $draws);
        self::assertSame($chosen(42), $speaker(1)->choose(array_fill(0, QuestCommentSpeaker::MAX_CANDIDATES, 42)));
    }

    /** Retired global keys are no longer readable. */
    public function testRetiredGlobalKeysAreNotReadable(): void
    {
        $manager = new ConfigManager();

        self::assertSame(4, $manager->get(ConfigManager::PLAYER_TTS_CONNECTOR_ID));
        try {
            $manager->get('tts.npc_compatibility');
            self::fail('A retired key was still readable.');
        } catch (InvalidArgumentException) {
            self::assertNotContains('tts.npc_compatibility', array_column($manager->definitions(), 'key'));
        }
    }

    /** Speech tags stay off until a stored boolean turns them on, at every scope. */
    public function testSpeechTagsStayOffUntilSetOn(): void
    {
        $manager = new ConfigManager();
        $definition = array_column($manager->definitions(), null, 'key')[ConfigManager::CONTEXT_INCLUDE_SPEECH_TAGS];

        self::assertSame('bool', $definition['type']);
        self::assertFalse($definition['default']);
        self::assertSame(
            [ConfigManager::SCOPE_GLOBAL, ConfigManager::SCOPE_PROFILE, ConfigManager::SCOPE_NPC],
            $definition['scopes']
        );
        self::assertFalse($manager->get(ConfigManager::CONTEXT_INCLUDE_SPEECH_TAGS));
        self::assertFalse($manager->isOn(ConfigManager::CONTEXT_INCLUDE_SPEECH_TAGS));
        $manager->set(ConfigManager::CONTEXT_INCLUDE_SPEECH_TAGS, true);
        self::assertTrue($manager->isOn(ConfigManager::CONTEXT_INCLUDE_SPEECH_TAGS));
    }

    /**
     * The follower profile replaces the assigned profile only while the newest recent game event has the NPC in the
     * party; the NPC's own override still wins, leaving the party restores the assigned profile, and nothing is written.
     */
    public function testFollowerProfileAppliesOnlyWhileTheNpcIsInTheParty(): void
    {
        $db = WorkerDatabase::create();
        try {
            $connection = $db->connection;
            $key = ConfigManager::CONTEXT_MAX_EVENTS;
            $connection->insert('core_profiles', ['id' => 21, 'label' => 'Housecarls', 'metadata' => json_encode(['settings' => [$key => 11]])]);
            $connection->insert('core_profiles', ['id' => 22, 'label' => 'Followers', 'metadata' => json_encode(['settings' => [
                $key => 22, ConfigManager::RECHAT_ALLOW_ACTIONS => true,
            ]])]);
            $lydia = $db->addNpc('Lydia', 21);
            $faendal = $db->addNpc('Faendal', 21);
            $connection->executeStatement('UPDATE core_npc SET metadata = :metadata WHERE character_id = :id',
                ['metadata' => json_encode(['settings' => [$key => 5]]), 'id' => $faendal]);
            $gamets = 100;
            $party = static function (array $members, string $type = 'location', array $payload = []) use ($connection, &$gamets): void {
                $connection->insert('core_context_event', [
                    'playthrough_id' => WorkerDatabase::PLAYTHROUGH, 'event_type' => $type, 'gamets' => $gamets++, 'gametm' => 0,
                    'recorded_at' => gmdate('Y-m-d H:i:s+00'), 'updated_at' => gmdate('Y-m-d H:i:s+00'),
                    'characters_present' => '[]', 'payload' => json_encode((object) $payload), 'context_metadata' => '{}',
                    'party' => json_encode(array_map(static fn (int $id): array => ['character_id' => $id, 'rid' => sprintf('%08X', $id)], $members)),
                ]);
            };
            $resolved = static fn (int $id): array => array_intersect_key((new ConfigManager())->explain($key, $id), ['value' => 0, 'source' => 0]);
            $party([$lydia, $faendal]);

            // Not set: the assigned profile, and Faendal's own value.
            self::assertSame(['value' => 11, 'source' => 'profile'], $resolved($lydia));
            self::assertSame(['value' => 5, 'source' => 'npc'], $resolved($faendal));
            $manager = new ConfigManager();
            foreach ([999, $manager->npcDefaultsProfileId()] as $invalid) {
                if ($invalid === null) {
                    continue;
                }
                try {
                    $manager->set(ConfigManager::FOLLOWER_PROFILE_ID, $invalid);
                    self::fail('Only an existing named profile can be the follower profile.');
                } catch (InvalidArgumentException) {
                    self::assertNull($manager->get(ConfigManager::FOLLOWER_PROFILE_ID));
                }
            }

            // Set and in the party: the follower profile, for explain() and the live readers; an NPC's own value still wins.
            $manager->set(ConfigManager::FOLLOWER_PROFILE_ID, 22);
            $before = $connection->fetchAllAssociative('SELECT character_id, profile_id, metadata::text FROM core_npc ORDER BY character_id');
            self::assertSame(['value' => 22, 'source' => 'follower_profile'], $resolved($lydia));
            self::assertSame(['value' => 5, 'source' => 'npc'], $resolved($faendal));
            self::assertSame([$key => 22], (new ConfigManager())->valuesForCharacterNow($lydia, $key));
            self::assertTrue((new ConfigManager())->rechatActionsEnabled($lydia));

            // Lydia leaves the party, told by the plugin's party_changed event: her assigned profile again.
            $party([$faendal], 'player.action', ['action' => 'party_changed', 'description' => "Lydia left the player's party."]);
            self::assertSame(['value' => 11, 'source' => 'profile'], $resolved($lydia));
            self::assertSame([$key => 11], (new ConfigManager())->valuesForCharacterNow($lydia, $key));
            self::assertFalse((new ConfigManager())->rechatActionsEnabled($lydia));

            // A party seen more than an hour ago no longer counts.
            $party([$lydia]);
            self::assertSame(['value' => 22, 'source' => 'follower_profile'], $resolved($lydia));
            $connection->executeStatement("UPDATE core_context_event SET recorded_at = now() - interval '2 hours'");
            self::assertSame(['value' => 11, 'source' => 'profile'], $resolved($lydia));
            self::assertSame($before, $connection->fetchAllAssociative('SELECT character_id, profile_id, metadata::text FROM core_npc ORDER BY character_id'));
        } finally {
            $db->drop();
        }
    }
}
