<?php

/**
 * Tests the named narrator's Oghma lookup against PostgreSQL: tags only, no conditions, no model, NPC path unchanged.
 */
declare(strict_types=1);

namespace Chim\Tests\OghmaManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\OghmaCustom;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\OghmaManager\OghmaManager;
use Chim\Managers\OghmaManager\OghmaNarratorKnowledge;
use Chim\Managers\OghmaManager\OghmaTopicRouter;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OghmaNarratorKnowledgeTest extends TestCase
{
    private const ARTICLES = [
        ['topic' => 'dwemer', 'aliases' => 'dwarves', 'basic_text' => 'The Dwemer were an ancient race of elves.', 'basic_tags' => 'common',
            'advanced_text' => 'The Dwemer vanished at Red Mountain.', 'advanced_tags' => 'scholar'],
        ['topic' => 'whiterun', 'basic_text' => 'Whiterun stands at the heart of Skyrim.', 'basic_tags' => 'common'],
        ['topic' => 'aedra', 'basic_text' => 'The Aedra are the gods of creation.', 'basic_tags' => 'priest'],
    ];

    private ?PostgresTestSchema $schema = null;
    private DateTimeImmutable $now;
    private int $nord;

    /**
     * Creates fresh tables with a small catalog and one unrelated NPC, or skips without PostgreSQL.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        (new LoadOrderSynchronizer())->synchronize([['name' => 'Skyrim.esm', 'compile_index' => 0]], new DateTimeImmutable('2026-10-28 10:00:00'));
        $this->schema->importOghmaCatalog(self::ARTICLES);
        $this->nord = Npc::registerActor(0, 'Vilkas', 'skyrim.esm', '0001A692', 'NordRace', 'male', null, null, null)['character_id'];
        $this->now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * Without a positive tag a narrator knows all: the advanced and tagged levels an NPC without tags never gets.
     */
    public function testNoPositiveTagKnowsAll(): void
    {
        $line = 'Tell me of the dwarves and the Aedra.';
        foreach ([null, '', '  ', 'common', 'esoteric', '!scholar', 'common, !priest'] as $tags) {
            self::assertSame(['dwemer' => 'advanced', 'aedra' => 'basic', 'whiterun' => 'basic'],
                array_column(OghmaNarratorKnowledge::knowledgeFor($tags, null, 'Whiterun', $line), 'access', 'topic'), var_export($tags, true));
        }
        $line = 'Tell me of the dwarves.';
        self::assertSame(['dwemer', 'whiterun'], array_column((new OghmaManager())->knowledgeFor($this->nord, null, 'Whiterun', $line), 'topic'));
    }

    /**
     * Tags decide the level exactly as for an NPC; the line and place only choose topics.
     */
    public function testTagsDecideAccessOverTheRealRules(): void
    {
        $line = 'Tell me of the dwarves and the Aedra.';
        $known = static fn (string $tags): array => array_column(OghmaNarratorKnowledge::knowledgeFor($tags, null, 'Whiterun', $line), 'access', 'topic');

        self::assertSame(['dwemer' => 'advanced', 'whiterun' => 'basic'], $known('scholar'));
        self::assertSame(['dwemer' => 'basic', 'aedra' => 'basic', 'whiterun' => 'basic'], $known('priest'));
        // knowall opens the advanced level only; a !tag given as a narrator tag is not one of its tags.
        self::assertSame(['dwemer' => 'advanced', 'whiterun' => 'basic'], $known('knowall'));
        self::assertSame(['dwemer' => 'advanced', 'whiterun' => 'basic'], $known('knowall, !scholar'));
        self::assertSame([], OghmaNarratorKnowledge::knowledgeFor('scholar', null, null, 'Nothing known is named here.'));
    }

    /**
     * A narrator and an NPC use the same knowledge tags. Retired race, faction and always-include columns do not add or hide topics.
     */
    public function testNarratorAndNpcUseTheSameKnowledgeTags(): void
    {
        OghmaCustom::create(['topic' => 'dwemer', 'basic_text' => 'Only Nords say this.', 'known_by_races' => 'NordRace'], $this->now);
        OghmaCustom::create(['topic' => 'circle secret', 'basic_text' => 'The Circle shares the beast blood.', 'basic_tags' => 'companions',
            'known_by_factions' => 'companions'], $this->now);
        OghmaCustom::create(['topic' => 'guild creed', 'basic_text' => 'Honor the hall.', 'basic_tags' => 'companions',
            'known_by_factions' => 'companions', 'always_include' => true], $this->now);
        OghmaCustom::create(['topic' => 'hall rules', 'basic_text' => 'No blades drawn in the hall.', 'basic_tags' => 'companions',
            'always_include' => true], $this->now);
        $line = 'Speak of the dwarves and the Circle secret.';
        $expected = ['circle_secret' => 'custom', 'dwemer' => 'factory+custom'];

        self::assertSame($expected, array_column(OghmaNarratorKnowledge::knowledgeFor('companions', null, null, $line), 'source', 'topic'));
        self::assertSame($expected, array_column((new OghmaManager())->knowledgeFor($this->nord, 'companions', null, $line), 'source', 'topic'));
    }

    /**
     * A version key does not pull in another topic. The line's own names are kept, each by its tags.
     */
    public function testVersionColumnsDoNotPullOtherTopics(): void
    {
        OghmaCustom::create(['topic' => 'jarl rumour', 'basic_text' => 'The Jarl is said to be unwell.', 'basic_tags' => 'court',
            'version_key' => 'jarl_health', 'version_priority' => 10], $this->now);
        OghmaCustom::create(['topic' => 'jarl truth', 'basic_text' => 'A guild assassin poisoned the Jarl.', 'basic_tags' => 'court',
            'version_key' => 'jarl_health', 'version_priority' => 30, 'known_by_factions' => 'court'], $this->now);

        self::assertSame(
            ['jarl_truth' => 'A guild assassin poisoned the Jarl.'],
            array_column(OghmaNarratorKnowledge::knowledgeFor('court', null, null, 'I heard the jarl truth.'), 'content', 'topic')
        );
        self::assertSame(
            ['jarl_rumour' => 'The Jarl is said to be unwell.', 'jarl_truth' => 'A guild assassin poisoned the Jarl.'],
            array_column(OghmaNarratorKnowledge::knowledgeFor('court', null, null, 'The jarl truth and a jarl rumour.'), 'content', 'topic')
        );
    }

    /**
     * The narrator's profile decides the settings; without one the settings fallback profile does, then Global.
     */
    public function testSettingsComeFromTheNarratorProfile(): void
    {
        $db = $this->schema->connection;
        $db->insert('core_profiles', ['id' => 71, 'label' => 'Quiet narrator', 'metadata' => json_encode(['settings' => [
            ConfigManager::OGHMA_ENABLED => false,
        ]])]);
        $db->insert('core_profiles', ['id' => 72, 'label' => 'Brief narrator', 'metadata' => json_encode(['settings' => [
            ConfigManager::OGHMA_MAX_ARTICLES => 1,
        ]])]);
        $db->insert('core_profiles', ['id' => 73, 'label' => 'Stored location switch', 'metadata' => json_encode(['settings' => [
            'oghma.implicit_location' => false,
        ]])]);
        Database::getEntityManager()->clear();
        $line = 'Tell me of the dwarves.';
        $topics = static fn (?int $profile): array => array_column(OghmaNarratorKnowledge::knowledgeFor('scholar', $profile, 'Whiterun', $line), 'topic');

        self::assertSame(['dwemer', 'whiterun'], $topics(null));
        self::assertSame([], $topics(71));
        self::assertSame(['dwemer'], $topics(72));
        // A stored location switch is ignored: the current place is still considered while Oghma is on.
        self::assertSame(['dwemer', 'whiterun'], $topics(73));
        $stored = $db->fetchOne('SELECT metadata FROM core_profiles WHERE id = 73');
        $stored = is_string($stored) ? json_decode($stored, true) : $stored;
        self::assertFalse($stored['settings']['oghma.implicit_location']);
        // The article limit still cuts the result. A line naming both topics keeps both when the place is absent.
        $named = static fn (int $profile): int => count(OghmaNarratorKnowledge::knowledgeFor('scholar', $profile, null, 'Tell me of Whiterun and the dwarves.'));
        self::assertSame(1, $named(72));
        self::assertSame(2, $named(73));
        (new ConfigManager())->set(ConfigManager::OGHMA_ENABLED, false);
        self::assertSame([], $topics(null));
    }

    /**
     * A narrator without a profile reads the NPC defaults profile, then Global.
     */
    public function testAProfilelessNarratorReadsNpcDefaults(): void
    {
        $db = $this->schema->connection;
        $db->insert('core_profiles', ['id' => 74, 'label' => 'NPC defaults', 'metadata' => json_encode(['settings' => [
            ConfigManager::OGHMA_MAX_ARTICLES => 1,
        ]]), 'settings_role' => ConfigManager::NPC_DEFAULTS_ROLE]);
        $db->insert('core_profiles', ['id' => 75, 'label' => 'Wide narrator', 'metadata' => json_encode(['settings' => [
            ConfigManager::OGHMA_MAX_ARTICLES => 5,
        ]])]);
        Database::getEntityManager()->clear();
        $topics = static fn (?int $profile): array => array_column(OghmaNarratorKnowledge::knowledgeFor('scholar', $profile, 'Whiterun', 'Tell me of the dwarves.'), 'topic');

        self::assertSame(['dwemer'], $topics(null));
        // The narrator's own profile still wins over the defaults; Global decides what the defaults leave open.
        self::assertSame(['dwemer', 'whiterun'], $topics(75));
        (new ConfigManager())->set(ConfigManager::OGHMA_ENABLED, false);
        self::assertSame([], $topics(null));
    }

    /**
     * No model is asked for a narrator, even for an explicit lore question with a connector assigned.
     */
    public function testNoRoutingModelIsAsked(): void
    {
        $config = new ConfigManager();
        $this->schema->connection->executeStatement(
            "INSERT INTO core_llm_connector (id, label, url, model) VALUES (9001, 'Decision stub', 'https://openrouter.ai/api/v1/chat/completions', '" . DecisionModelDriver::ROUTER_MODEL . "')"
        );
        $config->set(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID, 9001);

        self::assertSame([], OghmaNarratorKnowledge::knowledgeFor('scholar', null, null, 'Tell me about the vanished people.'));
        // The NPC path asks only for an eligible unmatched explicit lore question. Another line does not.
        $routed = false;
        $manager = new OghmaManager(static function () use (&$routed): OghmaTopicRouter {
            $routed = true;
            throw new LogicException('routing reached');
        });
        self::assertSame([], $manager->knowledgeFor($this->nord, 'scholar', null, 'Erzähl mir von den Zwergen.', true));
        self::assertFalse($routed);
        try {
            $manager->knowledgeFor($this->nord, 'scholar', null, 'Tell me about the vanished people.', true);
        } catch (LogicException) {
        }
        self::assertTrue($routed);
    }

    /**
     * With retrieval enabled and no imported catalog the lookup fails explicitly, as the NPC path does.
     */
    public function testAMissingCatalogFailsExplicitly(): void
    {
        $this->schema->connection->executeStatement('DELETE FROM core_oghma_catalog_state');
        Database::getEntityManager()->clear();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/^oghma_catalog_not_imported/');
        OghmaNarratorKnowledge::knowledgeFor('scholar', null, null, 'Tell me of the dwarves.');
    }
}
