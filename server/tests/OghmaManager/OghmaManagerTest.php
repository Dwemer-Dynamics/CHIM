<?php

/**
 * Tests Oghma retrieval by knowledge tags, forced topics and routing, against PostgreSQL.
 */
declare(strict_types=1);

namespace Chim\Tests\OghmaManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\OghmaAudit;
use Chim\Core\Entities\System\OghmaCatalogState;
use Chim\Core\Entities\System\OghmaCustom;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\ChoiceResult;
use Chim\Managers\OghmaManager\OghmaImporter;
use Chim\Managers\OghmaManager\OghmaManager;
use Chim\Managers\OghmaManager\OghmaTopicRouter;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class OghmaManagerTest extends TestCase
{
    private const OGHMA_ARTICLES = [
        ['topic' => 'dragonsreach', 'basic_text' => 'Dragonsreach is the palace of the Jarl of Whiterun.', 'basic_tags' => 'common'],
        ['topic' => 'dwemer', 'aliases' => 'dwarves, Deep Elves', 'basic_text' => 'The Dwemer were an ancient race of elves.', 'basic_tags' => 'common'],
    ];
    // Extra supplied articles for the topic count and forced admissions; the shared catalog above stays as it was.
    private const PARITY_ARTICLES = [
        ['topic' => 'falmer', 'aliases' => 'Snow Ghosts', 'basic_text' => 'The Falmer dwell beneath Skyrim.', 'basic_tags' => 'common'],
        ['topic' => 'khajiit', 'basic_text' => 'Khajiit come from Elsweyr.', 'basic_tags' => 'common'],
        ['topic' => 'nord', 'basic_text' => 'Nords are the native people of Skyrim.', 'basic_tags' => 'common'],
        ['topic' => 'whiterun', 'basic_text' => 'Whiterun stands at the heart of Skyrim.', 'basic_tags' => 'common'],
        ['topic' => 'whiterun_stables', 'basic_text' => 'The stables lie outside the gate.', 'basic_tags' => 'stablehand'],
    ];

    private ?PostgresTestSchema $schema = null;
    private OghmaManager $manager;
    private DateTimeImmutable $now;
    private int $nord;
    private int $khajiit;
    /** @var list<string> Package directories writePackage() made, removed in tearDown(). */
    private array $packages = [];

    /**
     * Creates fresh tables with a small catalog and two NPCs of different races, or skips without PostgreSQL.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        (new LoadOrderSynchronizer())->synchronize(
            [['name' => 'Skyrim.esm', 'compile_index' => 0]],
            new DateTimeImmutable('2026-10-28 10:00:00')
        );
        $this->schema->importOghmaCatalog(self::OGHMA_ARTICLES);
        $this->nord = Npc::registerActor(0, 'Vilkas', 'skyrim.esm', '0001A692', 'NordRace', 'male', null, null, null)['character_id'];
        $this->khajiit = Npc::registerActor(0, 'Kharjo', 'skyrim.esm', '0001B1D2', 'KhajiitRace', 'male', null, null, null)['character_id'];
        $this->manager = new OghmaManager();
        $this->now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        foreach ($this->packages as $directory) {
            array_map('unlink', glob($directory . '/*.json') ?: []);
            rmdir($directory);
        }
        $this->schema?->drop();
    }

    /**
     * Ordinary additions give the supplied article with the authored text, and exports omit the inactive columns.
     */
    public function testExistingDataBehavesAsBefore(): void
    {
        OghmaCustom::create(['topic' => 'dwemer', 'basic_text' => 'They left no heirs.'], $this->now);
        $stored = OghmaCustom::find('dwemer')->exportRow();
        self::assertSame([], array_intersect_key($stored, OghmaCustom::RETIRED_RETRIEVAL_FIELDS));

        self::assertSame([
            ['topic' => 'dwemer', 'source' => 'factory+custom', 'access' => 'basic', 'content' => "The Dwemer were an ancient race of elves.\n\nThey left no heirs."],
            ['topic' => 'dragonsreach', 'source' => 'factory', 'access' => 'basic', 'content' => 'Dragonsreach is the palace of the Jarl of Whiterun.'],
        ], $this->manager->knowledgeFor($this->nord, null, 'Dragonsreach', 'Tell me of the dwarves.'));
        self::assertSame([], $this->manager->knowledgeFor($this->nord, null, null, 'Nothing known is named here.'));
    }

    /**
     * Race and faction columns do not change access. A topic is known when its basic or advanced tags allow it.
     */
    public function testAccessUsesKnowledgeTagsOnly(): void
    {
        OghmaCustom::create(['topic' => 'sovngarde song', 'basic_text' => 'Sovngarde awaits the worthy.', 'known_by_races' => 'nordrace'], $this->now);
        OghmaCustom::create(['topic' => 'circle secret', 'basic_text' => 'The Circle shares the beast blood.', 'basic_tags' => 'companions', 'known_by_factions' => 'Companions'], $this->now);
        OghmaCustom::create(['topic' => 'dwemer', 'basic_text' => 'Nords call them dwarves.', 'known_by_races' => 'NordRace'], $this->now);
        $line = 'Sing the Sovngarde song, tell the Circle secret, and speak of the dwarves.';
        $topics = fn (int $npc, ?string $tags): array => array_column($this->manager->knowledgeFor($npc, $tags, null, $line), 'source', 'topic');

        self::assertSame(['sovngarde_song' => 'custom', 'dwemer' => 'factory+custom'], $topics($this->nord, null));
        self::assertSame(['sovngarde_song' => 'custom', 'dwemer' => 'factory+custom'], $topics($this->khajiit, null));
        self::assertSame(
            ['sovngarde_song' => 'custom', 'circle_secret' => 'custom', 'dwemer' => 'factory+custom'],
            $topics($this->khajiit, 'companions')
        );
        self::assertSame(['race' => 'KhajiitRace'], Npc::knowledgeFacts($this->khajiit));
        self::assertSame(['race' => null], Npc::knowledgeFacts(999999));
    }

    /**
     * Always-include and version columns do not add topics or collapse the ones a line names.
     */
    public function testRetiredRetrievalColumnsDoNotChangeTopicChoice(): void
    {
        OghmaCustom::create([
            'topic' => 'nord honor', 'basic_text' => 'A Nord keeps their word.', 'known_by_races' => 'NordRace', 'always_include' => true, 'version_priority' => 5,
        ], $this->now);
        OghmaCustom::create(['topic' => 'house rules', 'basic_text' => 'No blades drawn in the hall.', 'basic_tags' => 'hall', 'always_include' => true], $this->now);
        OghmaCustom::create(['topic' => 'jarl rumour', 'basic_text' => 'The Jarl is said to be unwell.', 'version_key' => 'Jarl Health', 'version_priority' => 10], $this->now);
        OghmaCustom::create([
            'topic' => 'jarl truth', 'basic_text' => 'A guild assassin poisoned the Jarl.', 'version_key' => 'jarl_health', 'version_priority' => 30,
            'known_by_factions' => 'dark_brotherhood',
        ], $this->now);
        $topics = fn (int $npc, ?string $tags, ?string $place, ?string $line): array => array_column(
            $this->manager->knowledgeFor($npc, $tags, $place, $line),
            'topic'
        );

        self::assertSame([], $topics($this->nord, null, null, 'Good day.'));
        self::assertSame([], $topics($this->khajiit, 'hall', null, 'Good day.'));
        self::assertSame(['dwemer', 'dragonsreach'], $topics($this->nord, null, 'Dragonsreach', 'What of the dwarves?'));
        self::assertSame(['house_rules'], $topics($this->khajiit, 'hall', null, 'What are the house rules?'));
        self::assertSame([], $topics($this->nord, null, null, 'How is the Jarl health?'));
        self::assertSame(['jarl_rumour', 'jarl_truth'], $topics($this->khajiit, null, null, 'A jarl rumour and the jarl truth.'));
    }

    /**
     * A routed topic is used only for an eligible unmatched explicit lore question with a connector chosen, and is still
     * decided by tags, conditions and the limit. Another line is never sent.
     */
    public function testARoutedTopicIsUsedOnlyWhenEligibleAndStillDecided(): void
    {
        OghmaCustom::create(['topic' => 'nord honor', 'basic_text' => 'A Nord keeps their word.', 'known_by_races' => 'NordRace', 'always_include' => true], $this->now);
        // The inactive always-include flag does not put nord honor on the line.
        OghmaCustom::create(['topic' => 'tonal lore', 'basic_text' => 'Tonal architecture shaped stone.', 'basic_tags' => 'scholar'], $this->now);
        $calls = 0;
        $routed = 'dwemer';
        $connectors = [];
        $routing = new OghmaManager(function (int $connectorId, int $timeoutMs) use (&$calls, &$routed, &$connectors): OghmaTopicRouter {
            $connectors[] = [$connectorId, $timeoutMs];

            return new OghmaTopicRouter(function (ChoiceQuestion $question) use (&$calls, &$routed): ChoiceResult {
                $calls++;

                return new ChoiceResult(
                    [['id' => $routed, 'probability' => 1.0]],
                    $routed,
                    ChoiceResult::SOURCE_MODEL,
                    null,
                    1
                );
            }, $timeoutMs);
        });
        $line = 'Tell me about the elves in the tonal halls.';
        $topics = fn (OghmaManager $manager, int $npc, ?string $tags, ?string $place, bool $eligible, ?string $text = null): array => array_column(
            $manager->knowledgeFor($npc, $tags, $place, $text ?? $line, $eligible),
            'topic'
        );
        $native = ['dragonsreach'];
        $config = new ConfigManager();

        // No connector means no provider, including for an eligible lore question.
        self::assertNull($config->get(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID));
        self::assertSame($native, $topics($routing, $this->nord, null, 'Dragonsreach', true));
        $this->schema->connection->executeStatement(
            "INSERT INTO core_llm_connector (id, label, url, model) VALUES (9001, 'Decision stub', 'https://openrouter.ai/api/v1/chat/completions', '" . DecisionModelDriver::ROUTER_MODEL . "')"
        );
        $config->set(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID, 9001);
        // Not eligible, not a lore question, or the default flag: the connector is not read as a call.
        self::assertSame($native, $topics($routing, $this->nord, null, 'Dragonsreach', false));
        self::assertSame($native, array_column($routing->knowledgeFor($this->nord, null, 'Dragonsreach', $line), 'topic'));
        self::assertSame($native, $topics($routing, $this->nord, null, 'Dragonsreach', true, 'Good afternoon.'));
        self::assertSame($native, $topics($routing, $this->nord, null, 'Dragonsreach', true, 'Erzähl mir von den Zwergen.'));
        self::assertSame([0, []], [$calls, $connectors]);

        // An eligible unmatched lore question takes the named-topic place, before the location.
        self::assertSame(['dwemer', 'dragonsreach'], $topics($routing, $this->nord, null, 'Dragonsreach', true));
        self::assertSame([[9001, 2500]], $connectors);
        // With a configured limit of one article, the location is the one dropped.
        (new ConfigManager())->set(ConfigManager::OGHMA_MAX_ARTICLES, 1);
        self::assertSame(['dwemer'], $topics($routing, $this->nord, null, 'Dragonsreach', true));
        self::assertSame(['dwemer'], $topics($routing, $this->khajiit, null, null, true));
        // A routed topic the NPC may not know is left out like any other.
        $routed = 'tonal_lore';
        self::assertSame([], $topics($routing, $this->nord, null, null, true));
        self::assertSame(['tonal_lore'], $topics($routing, $this->nord, 'scholar', null, true));
        self::assertSame(5, $calls);

        // A line that names a topic is never routed, even when it asks for lore.
        self::assertSame(['dwemer'], array_column($routing->knowledgeFor($this->khajiit, null, null, 'Tell me of the dwarves.', true), 'topic'));
        self::assertSame(5, $calls);
    }

    /**
     * Every topic the line names is kept, including when an old topic count is still stored. The location
     * still follows, and the article limit still decides. An inactive always-include row is not added.
     */
    public function testEveryNamedTopicIsKeptUnderTheArticleCap(): void
    {
        $this->schema->importOghmaCatalog([...self::OGHMA_ARTICLES, ...self::PARITY_ARTICLES]);
        OghmaCustom::create(['topic' => 'house rules', 'basic_text' => 'No blades drawn in the hall.', 'always_include' => true], $this->now);
        (new ConfigManager())->set(ConfigManager::OGHMA_MAX_ARTICLES, 5);
        $line = 'Tell me of the Falmer, the dwarves and Whiterun.';
        $topics = fn (): array => array_column($this->manager->knowledgeFor($this->nord, null, 'Dragonsreach', $line), 'topic');

        self::assertSame(['whiterun', 'dwemer', 'falmer', 'dragonsreach'], $topics());
        // A stored count is left in place and does not cut the named topics.
        $this->schema->connection->executeStatement(
            "UPDATE core_npc SET metadata = '{\"settings\":{\"oghma.topic_count\":1}}' WHERE character_id = :id",
            ['id' => $this->nord]
        );
        Database::getEntityManager()->clear();
        self::assertSame(['whiterun', 'dwemer', 'falmer', 'dragonsreach'], $topics());
        $stored = $this->schema->connection->fetchOne(
            'SELECT metadata FROM core_npc WHERE character_id = :id',
            ['id' => $this->nord]
        );
        $stored = is_string($stored) ? json_decode($stored, true) : $stored;
        self::assertSame(1, $stored['settings']['oghma.topic_count']);
        // The article limit is separate from how many topics the line names.
        (new ConfigManager())->set(ConfigManager::OGHMA_MAX_ARTICLES, 2);
        self::assertSame(['whiterun', 'dwemer'], $topics());
    }

    /**
     * The forced location, hold and race follow the line's topics; each needs one exact
     * catalog name and still needs tag access. Off, the location is only the last candidate it always was.
     */
    public function testForcedLocationHoldAndRaceAreExactAndStillDecided(): void
    {
        $this->schema->importOghmaCatalog([...self::OGHMA_ARTICLES, ...self::PARITY_ARTICLES]);
        OghmaCustom::create(['topic' => 'house rules', 'basic_text' => 'No blades drawn in the hall.', 'always_include' => true], $this->now);
        $config = new ConfigManager();
        $config->set(ConfigManager::OGHMA_MAX_ARTICLES, 5);
        $topics = fn (int $npc, ?string $tags, ?string $place, ?string $line, ?string $hold): array => array_column(
            $this->manager->knowledgeFor($npc, $tags, $place, $line, false, $hold),
            'topic'
        );

        // Off by default: the hold and race are never read, and the location keeps its last place.
        self::assertSame(['dwemer', 'dragonsreach'], $topics($this->nord, null, 'Dragonsreach', 'The dwarves?', 'Whiterun Hold'));

        $config->set(ConfigManager::OGHMA_FORCE_LOCATION, true);
        self::assertSame(['dwemer', 'dragonsreach', 'whiterun'], $topics($this->nord, null, 'Dragonsreach', 'The dwarves?', 'Whiterun Hold'));
        // The hold also matches under its own exact name; a hold or place that names no single topic adds nothing.
        self::assertSame(['whiterun'], $topics($this->nord, null, 'Riverwood Trader', null, 'Whiterun'));
        OghmaCustom::create(['topic' => 'rift', 'basic_text' => 'The Rift is a hold in southeastern Skyrim.'], $this->now);
        self::assertSame(['rift'], $topics($this->nord, null, 'Riverwood Trader', null, 'The Rift'));
        self::assertSame([], $topics($this->nord, null, 'Riverwood Trader', null, 'Uncharted Hold'));
        self::assertSame([], $topics($this->nord, null, null, null, null));
        // The current location is always a candidate. No hold is guessed from the place.
        self::assertSame(['dragonsreach'], $topics($this->nord, null, 'Dragonsreach', null, null));
        // Tags still decide: a forced article the NPC may not know is left out. The inactive always-include row stays out.
        self::assertSame([], $topics($this->nord, null, 'Whiterun Stables', null, null));
        self::assertSame(['whiterun_stables'], $topics($this->nord, 'stablehand', 'Whiterun Stables', null, null));
        $config->set(ConfigManager::OGHMA_FORCE_LOCATION, false);
        self::assertSame(['dragonsreach'], $topics($this->nord, null, 'Dragonsreach', null, 'Whiterun Hold'));

        // The race is the NPC's own, stored at registration, never a nearby actor's or one guessed from a name.
        $config->set(ConfigManager::OGHMA_FORCE_RACE, true);
        self::assertSame(['dwemer', 'nord'], $topics($this->nord, null, null, 'The dwarves?', null));
        self::assertSame(['khajiit'], $topics($this->khajiit, null, null, null, null));
        $vampire = Npc::registerActor(0, 'Movarth', 'skyrim.esm', '0001B1D3', 'NordRaceVampire', 'male', null, null, null)['character_id'];
        $nameless = Npc::registerActor(0, 'Stranger', 'skyrim.esm', '0001B1D4', null, 'male', null, null, null)['character_id'];
        self::assertSame([], $topics($vampire, null, null, null, null));
        self::assertSame([], $topics($nameless, null, null, null, null));

        // Every admission keeps the final bounds and appears once; an NPC override switches a forced admission off for that NPC.
        $config->set(ConfigManager::OGHMA_FORCE_LOCATION, true);
        $config->set(ConfigManager::OGHMA_MAX_ARTICLES, 2);
        self::assertSame(['nord', 'whiterun'], $topics($this->nord, null, 'Nord', null, 'Whiterun Hold'));
        $this->schema->connection->executeStatement(
            "UPDATE core_npc SET metadata = '{\"settings\":{\"oghma.force_race\":false,\"oghma.force_location\":false}}' WHERE character_id = :id",
            ['id' => $this->khajiit]
        );
        Database::getEntityManager()->clear();
        self::assertSame(['dragonsreach'], $topics($this->khajiit, null, 'Dragonsreach', null, 'Whiterun Hold'));
    }

    /**
     * An eligible unmatched explicit lore question uses only the assigned connector, once, for a fixed 2500 ms.
     * Any other line, and a missing connector, calls no provider and keeps native matching.
     */
    public function testAnEligibleLoreQuestionUsesOnlyTheAssignedConnector(): void
    {
        $sent = [];
        $made = [];
        $routing = new OghmaManager(function (int $connectorId, int $timeoutMs) use (&$sent, &$made): OghmaTopicRouter {
            $made[] = [$connectorId, $timeoutMs];

            return new OghmaTopicRouter(function (ChoiceQuestion $question) use (&$sent): ChoiceResult {
                $sent[] = $question;

                return new ChoiceResult(
                    [['id' => 'dwemer', 'probability' => 1.0]],
                    'dwemer',
                    ChoiceResult::SOURCE_MODEL,
                    null,
                    1
                );
            }, $timeoutMs);
        });
        $line = 'Tell me about the elves in the tonal halls.';
        $translated = 'Was weißt du über die Zwerge?';
        $topics = fn (bool $eligible, ?string $text = null): array => array_column($routing->knowledgeFor($this->nord, null, null, $text ?? $line, $eligible), 'topic');
        $config = new ConfigManager();
        $this->schema->connection->executeStatement(
            "INSERT INTO core_llm_connector (id, label, url, model) VALUES (9003, 'Decision stub', 'https://openrouter.ai/api/v1/chat/completions', '" . DecisionModelDriver::ROUTER_MODEL . "')"
        );

        // The connector alone is not enough until it is assigned, and no other model stands in.
        self::assertSame([], $topics(true));
        $config->set(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID, null, null, false);
        self::assertSame([], $topics(true));
        self::assertSame([], $made);

        $config->set(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID, 9003);
        // Not eligible, not an explicit lore question, or a line that names a topic: nothing is sent.
        self::assertSame([], $topics(false));
        self::assertSame([], $topics(true, 'Good afternoon.'));
        self::assertSame([], $topics(true, 'Don\'t tell me about ancient mysteries.'));
        self::assertSame([], $topics(true, $translated));
        self::assertSame(['dwemer'], $topics(true, 'Tell me of the dwarves.'));
        self::assertSame([], $made);
        // Eligible, unmatched and an explicit lore question: one call, fixed at 2500 ms.
        self::assertSame(['dwemer'], $topics(true));
        self::assertSame([[9003, 2500]], $made);
        self::assertCount(1, $sent);
        self::assertSame(['line' => $line], $sent[0]->context);
        self::assertSame('oghma.topic', $sent[0]->purpose);
        self::assertSame(2500, $sent[0]->timeoutMs);
        self::assertSame(['purpose' => 'oghma_topic_route', 'omit_payload_logs' => true], $sent[0]->meta);
        self::assertContains('dwemer', array_column($sent[0]->options, 'id'));

        // A stored time limit does not change the question, and a line that is not an explicit lore question is still not sent.
        $this->schema->connection->executeStatement(
            "INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('oghma.extractor_timeout_ms', '400'::jsonb, NOW())"
        );
        self::assertSame(['dwemer'], $topics(true));
        self::assertSame(2500, $sent[1]->timeoutMs);
        self::assertSame([], $topics(true, $translated));
        self::assertCount(2, $sent);
        self::assertSame('400', $this->schema->connection->fetchOne(
            "SELECT config_value::text FROM core_config_setting WHERE config_key = 'oghma.extractor_timeout_ms'"
        ));
    }

    /**
     * With the real router, a chosen connector with no supported driver, or one that no longer exists, keeps the native
     * topics and never throws.
     */
    public function testAnUnsupportedOrMissingChosenConnectorKeepsTheNativeTopics(): void
    {
        $line = 'Tell me about the elves beneath the city, please.';
        $native = array_column($this->manager->knowledgeFor($this->nord, null, 'Dragonsreach', $line), 'topic');
        self::assertSame(['dragonsreach'], $native);
        // A decision row with no API badge fails inside the decision call; the native topics stay.
        $this->schema->connection->executeStatement(
            "INSERT INTO core_llm_connector (id, label, url, model) VALUES (9002, 'Decision stub', 'https://openrouter.ai/api/v1/chat/completions', '" . DecisionModelDriver::ROUTER_MODEL . "')"
        );
        $config = new ConfigManager();
        $config->set(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID, 9002);
        self::assertSame($native, array_column($this->manager->knowledgeFor($this->nord, null, 'Dragonsreach', $line, true), 'topic'));

        // A connector removed after it was chosen is not replaced, and the stored ID is not rewritten.
        $this->schema->connection->executeStatement('DELETE FROM core_llm_connector WHERE id = 9002');
        self::assertSame(9002, $config->get(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID));
        self::assertSame($native, array_column($this->manager->knowledgeFor($this->nord, null, 'Dragonsreach', $line, true), 'topic'));

        // A chat ID already stored is refused on the next write, left in place, and never asked.
        $this->schema->connection->executeStatement(
            "INSERT INTO core_llm_connector (id, label, url, model) VALUES (9004, 'Chat stub', 'https://openrouter.ai/api/v1/chat/completions', 'google/gemma-4-26b-a4b-it')"
        );
        $this->schema->connection->executeStatement(
            "UPDATE core_config_setting SET config_value = '9004'::jsonb WHERE config_key = :key",
            ['key' => ConfigManager::OGHMA_ROUTING_CONNECTOR_ID]
        );
        Database::getEntityManager()->clear();
        $stored = new ConfigManager();
        self::assertSame(9004, $stored->get(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID));
        self::assertSame($native, array_column($this->manager->knowledgeFor($this->nord, null, 'Dragonsreach', $line, true), 'topic'));
        try {
            $stored->set(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID, 9004);
            self::fail('A chat connector was stored for Oghma routing.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('decision connector', $exception->getMessage());
        }
        self::assertSame(9004, $stored->get(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID));
    }

    /**
     * Retired retrieval keys are ignored on write and import, and omitted from export.
     */
    public function testRetiredRetrievalFieldsStayInactive(): void
    {
        OghmaCustom::create(['topic' => 'dwemer', 'basic_text' => 'They left no heirs.', 'version_key' => 'dwarves'], $this->now);
        OghmaCustom::create([
            'topic' => 'circle secret', 'basic_text' => 'The Circle shares the beast blood.', 'known_by_factions' => 'companions',
            'always_include' => true, 'version_key' => 'circle', 'version_priority' => 7,
        ], $this->now);
        OghmaCustom::update('dwemer', ['version_key' => 'dwarves'], $this->now);
        OghmaCustom::create(['topic' => 'dragonsreach', 'basic_text' => 'The palace.', 'version_key' => 'halls'], $this->now);
        OghmaCustom::update('circle_secret', ['version_priority' => 1001, 'always_include' => 'yes', 'known_by_factions' => '!companions'], $this->now);

        $kept = OghmaCustom::update('circle_secret', ['basic_text' => 'Still the secret.', 'known_by_races' => ''], $this->now)->exportRow();
        self::assertSame('Still the secret.', $kept['basic_text']);
        self::assertSame([], array_intersect_key($kept, OghmaCustom::RETIRED_RETRIEVAL_FIELDS));

        $export = json_decode(json_encode(OghmaImporter::exportCustom($this->now), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        foreach ($export['rows'] as $row) {
            self::assertSame([], array_intersect_key($row, OghmaCustom::RETIRED_RETRIEVAL_FIELDS));
        }
        $encoded = json_encode($export, JSON_THROW_ON_ERROR);
        self::assertSame(['inserted' => 0, 'unchanged' => 3], OghmaImporter::importCustom($encoded, $this->now));

        $legacy = $export;
        foreach ($legacy['rows'] as &$row) {
            if ($row['topic'] === 'dwemer') {
                $row += ['known_by_races' => 'NordRace', 'known_by_factions' => 'companions', 'always_include' => true, 'version_key' => 'dwarves', 'version_priority' => 4];
            }
        }
        unset($row);
        self::assertSame(['inserted' => 0, 'unchanged' => 3], OghmaImporter::importCustom(json_encode($legacy, JSON_THROW_ON_ERROR), $this->now));
        OghmaCustom::remove('dragonsreach');
        self::assertSame(['inserted' => 1, 'unchanged' => 2], OghmaImporter::importCustom($encoded, $this->now));
        self::assertSame('The palace.', OghmaCustom::find('dragonsreach')->getBasicText());
    }

    /**
     * A package's subjects.json binds base records to topics; a bad file or an unknown topic imports nothing.
     */
    public function testPackageSubjectsBindBaseRecordsOrRefuseTheWholePackage(): void
    {
        $kodlak = ['topic' => 'kodlak_whitemane', 'aliases' => 'Kodlak', 'topic_desc_basic' => 'Kodlak Whitemane leads the Companions.', 'knowledge_class_basic' => 'common'];
        $directory = $this->writePackage([$kodlak], [
            ['plugin' => 'Skyrim.esm', 'formid' => '0001a68e', 'topic' => 'Kodlak Whitemane'],
            ['plugin' => 'skyrim.esm', 'formid' => '0009700E', 'topic' => 'kodlak_whitemane'],
            ['plugin' => 'skyrim.esm', 'formid' => '00013BB9', 'topic' => 'dwemer'],
        ]);
        $package = OghmaImporter::loadPackage($directory);
        self::assertSame([
            ['plugin' => 'skyrim.esm', 'formid' => '00013BB9', 'topic' => 'dwemer'],
            ['plugin' => 'skyrim.esm', 'formid' => '0001A68E', 'topic' => 'kodlak_whitemane'],
            ['plugin' => 'skyrim.esm', 'formid' => '0009700E', 'topic' => 'kodlak_whitemane'],
        ], $package['subjects']);

        $plan = OghmaImporter::importCatalog($directory, true, $this->now);
        self::assertTrue($plan['would_import']);
        self::assertSame(['inserted' => 3, 'updated' => 0, 'unchanged' => 0], $plan['subjects']);
        self::assertSame(['inserted' => 3, 'updated' => 0, 'unchanged' => 0], OghmaImporter::importCatalog($directory, false, $this->now)['subjects']);
        self::assertSame(['inserted' => 0, 'updated' => 0, 'unchanged' => 3], OghmaImporter::importCatalog($directory, false, $this->now)['subjects']);
        self::assertSame(3, OghmaCatalogState::status()['subject_bindings']);

        $unknown = $this->writePackage([$kodlak], [['plugin' => 'skyrim.esm', 'formid' => '0001A68E', 'topic' => 'nobody']]);
        self::assertSame(['nobody'], OghmaImporter::importCatalog($unknown, true, $this->now)['subject_unknown_topics']);
        try {
            OghmaImporter::importCatalog($unknown, false, $this->now);
            self::fail('An unknown subject topic must refuse the package.');
        } catch (DomainException $error) {
            self::assertStringStartsWith(OghmaCatalogState::SUBJECT_UNKNOWN_TOPIC, $error->getMessage());
        }
        self::assertSame('kodlak_whitemane', $this->schema->connection->fetchOne("SELECT topic FROM core_oghma_subject WHERE formid = '0001A68E'"));

        foreach ([
            [['plugin' => 'skyrim.esm', 'formid' => '0001A68E', 'topic' => 'dwemer'], ['plugin' => 'Skyrim.esm', 'formid' => '0001a68e', 'topic' => 'dwemer']],
            [['plugin' => 'skyrim', 'formid' => '0001A68E', 'topic' => 'dwemer']],
            [['plugin' => 'skyrim.esm', 'formid' => '1A68E', 'topic' => 'dwemer']],
            [['plugin' => 'skyrim.esm', 'formid' => '0001A68E', 'topic' => 'dwemer', 'note' => 'x']],
        ] as $bad) {
            try {
                OghmaImporter::loadPackage($this->writePackage([$kodlak], $bad));
                self::fail('A bad subjects.json must be refused.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    /**
     * The speaking NPC never gets the article about itself; another NPC does, and the audit names the reason.
     */
    public function testTheSpeakersOwnArticleIsLeftOut(): void
    {
        $kodlak = ['topic' => 'kodlak_whitemane', 'aliases' => 'Kodlak', 'topic_desc_basic' => 'Kodlak Whitemane leads the Companions.', 'knowledge_class_basic' => 'common'];
        OghmaImporter::importCatalog($this->writePackage([$kodlak], [['plugin' => 'skyrim.esm', 'formid' => '0001A68E', 'topic' => 'kodlak_whitemane']]), false, $this->now);
        $speaker = Npc::registerActor(0, 'Kodlak Whitemane', 'skyrim.esm', '0001A68F', 'NordRace', 'male', null, 'skyrim.esm', '0001A68E')['character_id'];
        $line = 'What does Kodlak think of the dwarves?';

        self::assertSame(['dwemer', 'kodlak_whitemane'], array_column($this->manager->knowledgeFor($this->nord, null, null, $line), 'topic'));
        $requestId = '00000000-0000-4000-8000-000000000001';
        self::assertSame(['dwemer'], array_column($this->manager->knowledgeFor($speaker, null, null, $line, false, null, $requestId), 'topic'));
        $audit = OghmaAudit::page(1, 0, null, $requestId)['items'][0]['topics'];
        self::assertSame(['dwemer' => 'included', 'kodlak_whitemane' => 'own_subject'], array_column($audit, 'decision', 'topic'));
    }

    /**
     * A supplement package is recorded under its name and owns its topics: neither it nor the primary catalog can
     * rewrite the other's articles, and its catalog version must carry its name.
     */
    public function testASupplementPackageKeepsItsOwnTopicsAndMarker(): void
    {
        $kodlak = ['topic' => 'kodlak_whitemane', 'topic_desc_basic' => 'Kodlak Whitemane leads the Companions.', 'knowledge_class_basic' => 'companions'];
        $supplement = $this->writePackage([$kodlak], [['plugin' => 'skyrim.esm', 'formid' => '0001A68E', 'topic' => 'kodlak_whitemane']], 'npcs-test-v1');
        self::assertSame(['inserted' => 1, 'updated' => 0, 'unchanged' => 0],
            array_intersect_key(OghmaImporter::importCatalog($supplement, false, $this->now, 'npcs'), array_flip(['inserted', 'updated', 'unchanged'])));
        $status = OghmaCatalogState::status();
        self::assertSame('test-catalog', $status['catalog_version']);
        self::assertSame(['npcs-test-v1', 1], [$status['supplements']['npcs']['catalog_version'], $status['supplements']['npcs']['row_count']]);
        self::assertSame(0, OghmaImporter::importCatalog($supplement, false, $this->now, 'npcs')['inserted']);

        $refusals = [
            // A supplement row naming a primary topic.
            [$this->writePackage([['topic' => 'dwemer', 'topic_desc_basic' => 'Rewritten.']], [], 'npcs-test-v2'), 'npcs', OghmaCatalogState::OWNED],
            // A primary package naming a supplement topic.
            [$this->writePackage([$kodlak + ['aliases' => 'Kodlak']], [], 'test-catalog-v2'), null, OghmaCatalogState::OWNED],
            // A supplement whose version does not carry its name.
            [$this->writePackage([$kodlak], [], 'other-v1'), 'npcs', OghmaCatalogState::OWNED],
        ];
        foreach ($refusals as [$directory, $name, $code]) {
            self::assertFalse(OghmaImporter::importCatalog($directory, true, $this->now, $name)['would_import'] ?? false);
            try {
                OghmaImporter::importCatalog($directory, false, $this->now, $name);
                self::fail('The package must be refused.');
            } catch (DomainException $error) {
                self::assertStringStartsWith($code, $error->getMessage());
            }
        }
        self::assertSame('The Dwemer were an ancient race of elves.', $this->manager->knowledgeFor($this->nord, null, null, 'The dwarves?')[0]['content']);
    }

    /**
     * An NPC with an article reads with its own name: Kodlak's article names Vilkas among the people who know him, so
     * Vilkas gets the advanced text with no stored tags, while an NPC without a binding does not. Reader tags (holds,
     * factions) join in, and bad reader tags are refused.
     */
    public function testReaderTagsOpenTheAdvancedLevelToPeopleWhoKnowThem(): void
    {
        $articles = [
            ['topic' => 'kodlak_whitemane', 'aliases' => 'Kodlak', 'topic_desc_basic' => 'Kodlak leads the Companions.', 'knowledge_class_basic' => 'whiterun',
                'topic_desc' => 'Kodlak leads the Companions. He raised the twins.', 'knowledge_class' => 'kodlak_whitemane, vilkas'],
            ['topic' => 'vilkas', 'topic_desc_basic' => 'Vilkas is a Companion.', 'knowledge_class_basic' => 'whiterun'],
        ];
        $subjects = [['plugin' => 'skyrim.esm', 'formid' => '0001A68E', 'topic' => 'kodlak_whitemane'], ['plugin' => 'skyrim.esm', 'formid' => '0001A692', 'topic' => 'vilkas']];
        $directory = $this->writePackage($articles, $subjects, 'test-npcs', ['vilkas' => ['whiterun', 'companions'], 'kodlak_whitemane' => ['whiterun']]);
        self::assertSame(['inserted' => 2, 'updated' => 0, 'unchanged' => 0], OghmaImporter::importCatalog($directory, false, $this->now)['reader_tags']);
        self::assertSame(2, OghmaCatalogState::status()['reader_tag_topics']);
        $vilkas = Npc::registerActor(0, 'Vilkas', 'skyrim.esm', '0001A693', 'NordRace', 'male', null, 'skyrim.esm', '0001A692')['character_id'];

        $line = 'What of Kodlak?';
        self::assertSame([['kodlak_whitemane', 'advanced']], array_map(fn (array $a): array => [$a['topic'], $a['access']], $this->manager->knowledgeFor($vilkas, null, null, $line)));
        self::assertSame([], $this->manager->knowledgeFor($this->nord, null, null, $line), 'no binding, no tags: neither level');
        self::assertSame([['kodlak_whitemane', 'basic']], array_map(fn (array $a): array => [$a['topic'], $a['access']], $this->manager->knowledgeFor($this->nord, 'whiterun', null, $line)));

        foreach ([['vilkas' => ['common']], ['vilkas' => ['!kodlak_whitemane']], ['vilkas' => ['Not A Tag']], ['nobody_here' => ['whiterun']]] as $bad) {
            try {
                OghmaImporter::importCatalog($this->writePackage($articles, $subjects, 'test-npcs', $bad), false, $this->now);
                self::fail('Bad reader tags must refuse the package.');
            } catch (InvalidArgumentException|DomainException) {
                self::assertTrue(true);
            }
        }
    }

    /**
     * Writes a catalog package of the given articles and subjects to a new temporary directory and returns it.
     *
     * @param list<array<string, string>> $articles Each with topic and any package text fields; the others stay empty.
     * @param list<array<string, mixed>> $subjects
     */
    private function writePackage(array $articles, array $subjects, string $version = 'test-npcs', ?array $readerTags = null): string
    {
        $fields = ['topic', 'aliases', 'retrieval_phrases', 'topic_desc', 'knowledge_class', 'topic_desc_basic', 'knowledge_class_basic', 'tags', 'category'];
        $rows = [];
        foreach ($articles as $article) {
            $ordered = [];
            foreach ($fields as $field) {
                $ordered[$field] = $article[$field] ?? '';
            }
            $rows[] = $ordered + ['row_sha256' => hash('sha256', json_encode($ordered, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))];
        }
        $directory = sys_get_temp_dir() . '/chim-oghma-package-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $this->packages[] = $directory;
        $articlesJson = json_encode($rows, JSON_THROW_ON_ERROR);
        $subjectsJson = json_encode($subjects, JSON_THROW_ON_ERROR);
        file_put_contents($directory . '/articles.json', $articlesJson);
        file_put_contents($directory . '/subjects.json', $subjectsJson);
        $readerJson = json_encode($readerTags ?? new \stdClass(), JSON_THROW_ON_ERROR);
        file_put_contents($directory . '/reader_tags.json', $readerJson);
        file_put_contents($directory . '/manifest.json', json_encode([
            'format' => OghmaImporter::PACKAGE_FORMAT, 'format_version' => 1, 'catalog_version' => $version,
            'articles_file' => 'articles.json', 'articles_sha256' => hash('sha256', $articlesJson), 'articles_bytes' => strlen($articlesJson),
            'row_count' => count($rows), 'row_fields' => $fields,
            'subjects_file' => 'subjects.json', 'subjects_sha256' => hash('sha256', $subjectsJson), 'subjects_bytes' => strlen($subjectsJson),
            'subject_count' => count($subjects),
        ] + ($readerTags === null ? [] : [
            'reader_tags_file' => 'reader_tags.json', 'reader_tags_sha256' => hash('sha256', $readerJson),
            'reader_tags_bytes' => strlen($readerJson), 'reader_topic_count' => count($readerTags),
        ]), JSON_THROW_ON_ERROR));

        return $directory;
    }
}
