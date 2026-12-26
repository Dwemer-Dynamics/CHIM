<?php

/**
 * Tests SceneClassifier: which lane the settings let run, the bounded dialogue it reads from a loaded
 * context, the typed question it asks and the fixed cue an answer becomes. No provider is called.
 */
declare(strict_types=1);

namespace Chim\Tests\DecisionManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractChatMode;
use Chim\Core\Entities\Base\AbstractConfigSetting;
use Chim\Core\Entities\Base\AbstractContextEvent;
use Chim\Core\Entities\Base\AbstractLlmConnector;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\DialogueContext;
use Chim\Managers\ContextManager\DialogueContextRequest;
use Chim\Managers\DecisionManager\SceneClassifier;
use Chim\Managers\DecisionManager\TypedChoice;
use Chim\Managers\QuestEngine\QuestProgression;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class SceneClassifierTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const CONVERSATION = '7c1e2a3b-4d5f-4a6b-8c7d-9e0f1a2b3c4d';
    private const OTHER_CONVERSATION = '1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d';

    private EntityManager $entityManager;

    /**
     * Stores settings and connectors in an in-memory SQLite database, empty for every test.
     */
    protected function setUp(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $this->entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration),
            $configuration
        );
        (new SchemaTool($this->entityManager))->createSchema([
            $this->entityManager->getClassMetadata(AbstractChatMode::class),
            $this->entityManager->getClassMetadata(AbstractConfigSetting::class),
            $this->entityManager->getClassMetadata(AbstractLlmConnector::class),
        ]);
        Database::bootWith($this->entityManager);
    }

    /**
     * The scene switch and connector are global, on and inherited by default, and the connector is a connector reference.
     */
    public function testSceneDefaultsOnWithoutAnAssignedConnector(): void
    {
        $config = new ConfigManager();
        $definitions = array_column($config->definitions(), null, 'key');
        $this->assertTrue($config->get(ConfigManager::SCENE_CLASSIFIER_ENABLED));
        $this->assertNull($config->get(ConfigManager::SCENE_CLASSIFIER_CONNECTOR_ID));
        $this->assertSame('llm', ConfigManager::connectorSettings()[ConfigManager::SCENE_CLASSIFIER_CONNECTOR_ID]);
        foreach ([ConfigManager::SCENE_CLASSIFIER_ENABLED, ConfigManager::SCENE_CLASSIFIER_CONNECTOR_ID] as $key) {
            $this->assertSame([ConfigManager::SCOPE_GLOBAL], $definitions[$key]['scopes'], $key);
            $this->assertSame('scene', $definitions[$key]['group'], $key);
        }
        foreach (ConfigManager::RETIRED_SETTING_KEYS as $key) {
            $this->assertArrayNotHasKey($key, $definitions, $key);
            try {
                $config->set($key, true);
                $this->fail($key . ' is no longer a setting.');
            } catch (InvalidArgumentException) {
                $this->assertArrayNotHasKey($key, $definitions);
            }
        }
        $this->assertNull(SceneClassifier::laneFor($config));
    }

    /**
     * Interrupt and overlap are global and on by default. Each one switched off is not offered, and both off asks no timing question.
     */
    public function testTimingSwitchesDropTheirChoice(): void
    {
        $config = new ConfigManager();
        $definitions = array_column($config->definitions(), null, 'key');
        foreach ([ConfigManager::CONVERSATIONS_INTERRUPT, ConfigManager::CONVERSATIONS_OVERLAP_ENABLED] as $key) {
            $this->assertTrue($config->get($key), $key);
            $this->assertSame([ConfigManager::SCOPE_GLOBAL], $definitions[$key]['scopes'], $key);
        }
        $this->assertSame(['interrupt', 'overlap', 'wait'], array_keys(SceneClassifier::timingQuestion($config)['criteria']));

        $config->set(ConfigManager::CONVERSATIONS_INTERRUPT, false);
        $question = SceneClassifier::timingQuestion($config);
        $this->assertSame(['overlap', 'wait'], array_keys($question['criteria']));
        $this->assertStringNotContainsString('Interrupt', $question['instructions']);

        $config->set(ConfigManager::CONVERSATIONS_INTERRUPT, true);
        $config->set(ConfigManager::CONVERSATIONS_OVERLAP_ENABLED, false);
        $question = SceneClassifier::timingQuestion($config);
        $this->assertSame(['interrupt', 'wait'], array_keys($question['criteria']));
        $this->assertStringNotContainsString('Overlap', $question['instructions']);

        $config->set(ConfigManager::CONVERSATIONS_INTERRUPT, false);
        $this->assertNull(SceneClassifier::timingQuestion($config));
    }

    /**
     * A cue needs both Decisions and the scene switch, plus a connector. Decisions off does not open another lane.
     */
    public function testSceneLaneRequiresBothGatesAndDoesNotReadRetiredKeys(): void
    {
        $config = new ConfigManager();
        $this->storeConnectors([7, 8]);
        $now = new DateTimeImmutable('2026-11-25 00:00:00');
        $this->entityManager->persist(new AbstractConfigSetting('scene.classifier.legacy_enabled', true, $now));
        $this->entityManager->persist(new AbstractConfigSetting('scene.classifier.legacy_connector_id', 8, $now));
        $this->entityManager->flush();
        $this->entityManager->clear();

        // A saved Off must win over the new default and retired settings.
        $config->set(ConfigManager::SCENE_CLASSIFIER_ENABLED, false);
        $this->assertNull(SceneClassifier::laneFor(new ConfigManager()));
        $config->set(ConfigManager::SCENE_CLASSIFIER_ENABLED, true);
        // On but no connector chosen: still nothing.
        $this->assertNull(SceneClassifier::laneFor($config));
        $config->set(ConfigManager::SCENE_CLASSIFIER_CONNECTOR_ID, 7);
        $this->assertSame(['lane' => SceneClassifier::LANE_SCENE, 'connector_id' => 7], SceneClassifier::laneFor($config));
        // Empty override uses the Decisions connector. A saved chat ID is not that override and is not rewritten.
        $config->set(ConfigManager::SCENE_CLASSIFIER_CONNECTOR_ID, null, null, false);
        $config->set(ConfigManager::LLM_DECISIONS, 7);
        foreach ([ConfigManager::SPEECH_TARGET_CONNECTOR_ID, ConfigManager::OGHMA_ROUTING_CONNECTOR_ID] as $key) {
            $this->assertSame(7, $config->decisionConnectorId($key));
            $config->set($key, 8);
            $this->assertSame(8, $config->decisionConnectorId($key));
            $config->set($key, 0);
            $this->assertNull($config->decisionConnectorId($key));
            $config->set($key, null, null, false);
            $this->assertSame(7, $config->decisionConnectorId($key));
        }
        $this->assertSame(['lane' => SceneClassifier::LANE_SCENE, 'connector_id' => 7], SceneClassifier::laneFor($config));
        $this->entityManager->getConnection()->update('core_llm_connector', [
            'model' => 'google/gemma-4-26b-a4b-it',
        ], ['id' => 8]);
        $now = new DateTimeImmutable('2026-11-25 00:00:01');
        $this->entityManager->persist(new AbstractConfigSetting(ConfigManager::SCENE_CLASSIFIER_CONNECTOR_ID, 8, $now));
        $this->entityManager->flush();
        $this->entityManager->clear();
        $kept = new ConfigManager();
        $this->assertSame(8, $kept->get(ConfigManager::SCENE_CLASSIFIER_CONNECTOR_ID));
        $this->assertSame(['lane' => SceneClassifier::LANE_SCENE, 'connector_id' => 7], SceneClassifier::laneFor($kept));

        // Decisions off: the saved chat ID is kept and not used.
        $kept->set(ConfigManager::DECISIONS_ENABLED, false);
        $this->assertNull($kept->decisionConnectorId(ConfigManager::SPEECH_TARGET_CONNECTOR_ID));
        $this->assertNull($kept->decisionConnectorId(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID));
        $this->assertNull(SceneClassifier::laneFor($kept));
        $this->assertSame(8, $kept->get(ConfigManager::SCENE_CLASSIFIER_CONNECTOR_ID));
        $this->assertTrue($kept->get(ConfigManager::SCENE_CLASSIFIER_ENABLED));
    }

    /** Every inherited role can use Small. Explicit Off and the global switch still win. */
    public function testSmallBackgroundCoversAllDecisionRoles(): void {
        $config = new ConfigManager();
        $this->storeConnectors([7, 8]);
        $this->entityManager->getConnection()->update('core_llm_connector', ['model' => 'local-chat'], ['id' => 8]);
        $config->set(ConfigManager::LLM_BACKGROUND_SMALL, 8);
        foreach (ConfigManager::DECISION_CONNECTOR_KEYS as $key) {
            self::assertSame(8, $config->decisionConnectorId($key), $key);
        }
        self::assertSame(8, SceneClassifier::laneFor($config)['connector_id']);
        self::assertSame(8, QuestProgression::settingsFrom($config)['connector_id']);
        $config->set(ConfigManager::QUEST_ENGINE_CONNECTOR_ID, 0);
        self::assertSame(0, QuestProgression::settingsFrom($config)['connector_id']);
        $config->set(ConfigManager::SPEECH_TARGET_CONNECTOR_ID, 0);
        self::assertNull($config->decisionConnectorId(ConfigManager::SPEECH_TARGET_CONNECTOR_ID));
        $config->set(ConfigManager::LLM_DECISIONS, 7);
        self::assertSame(7, $config->decisionConnectorId());
        $config->set(ConfigManager::ACTION_RESOLUTION_CHAT_ALWAYS, true);
        self::assertSame([null, 8], ActionResolver::decisionConnectors($config));
        $config->set(ConfigManager::QUEST_ENGINE_CONNECTOR_ID, 7);
        $capture = QuestProgression::settingsFrom($config);
        $config->set(ConfigManager::LLM_BACKGROUND_SMALL, null, null, false);
        self::assertNotSame($capture, QuestProgression::settingsFrom($config));
        self::assertSame([7, null], ActionResolver::decisionConnectors($config));
        $config->set(ConfigManager::LLM_BACKGROUND_SMALL, 8);
        $config->set(ConfigManager::DECISIONS_ENABLED, false);
        self::assertNull($config->decisionConnectorId());
        self::assertNull(SceneClassifier::laneFor($config));
    }

    /**
     * A missing quest connector inherits Decisions. Stored 0 is off. A saved chat ID is inert and is not rewritten.
     */
    public function testQuestConnectorAbsenceInheritsAndStoredZeroIsOff(): void
    {
        $config = new ConfigManager();
        $this->storeConnectors([7, 8]);
        $this->entityManager->getConnection()->update('core_llm_connector', [
            'model' => 'google/gemma-4-26b-a4b-it',
        ], ['id' => 8]);
        $this->assertSame(0, QuestProgression::settingsFrom($config)['connector_id']);
        $config->set(ConfigManager::LLM_DECISIONS, 7);
        $this->assertSame(7, QuestProgression::settingsFrom($config)['connector_id']);
        $config->set(ConfigManager::DECISIONS_ENABLED, false);
        $this->assertSame(0, QuestProgression::settingsFrom($config)['connector_id']);
        $config->set(ConfigManager::DECISIONS_ENABLED, true);
        $this->assertSame(7, QuestProgression::settingsFrom($config)['connector_id']);
        $config->set(ConfigManager::QUEST_ENGINE_CONNECTOR_ID, 0);
        $this->assertSame(0, QuestProgression::settingsFrom($config)['connector_id']);
        $config->set(ConfigManager::QUEST_ENGINE_CONNECTOR_ID, 7);
        $this->assertSame(7, QuestProgression::settingsFrom($config)['connector_id']);
        try {
            $config->set(ConfigManager::QUEST_ENGINE_CONNECTOR_ID, 8);
            $this->fail('A chat connector was stored for the Quest Engine.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('decision connector', $exception->getMessage());
        }
        $this->assertSame(7, $config->get(ConfigManager::QUEST_ENGINE_CONNECTOR_ID));
        $config->set(ConfigManager::QUEST_ENGINE_CONNECTOR_ID, null, null, false);
        $this->entityManager->persist(new AbstractConfigSetting(
            ConfigManager::QUEST_ENGINE_CONNECTOR_ID,
            8,
            new DateTimeImmutable('2026-11-25 00:00:02')
        ));
        $this->entityManager->flush();
        $this->entityManager->clear();
        $stored = new ConfigManager();
        $this->assertSame(8, $stored->get(ConfigManager::QUEST_ENGINE_CONNECTOR_ID));
        $this->assertSame(0, QuestProgression::settingsFrom($stored)['connector_id']);
    }

    /**
     * Only delivered dialogue lines of the same conversation that the loaded history shows are read, the newest ten; the scene tone reads every conversation.
     */
    public function testDialogueLinesComeFromTheLoadedDeliveredConversationOnly(): void
    {
        $events = [];
        $history = [];
        $id = 0;
        $add = function (string $speaker, string $text, array $overrides = []) use (&$events, &$history, &$id): void {
            $id++;
            $event = new ContextEvent(
                self::PLAYTHROUGH,
                $overrides['type'] ?? 'dialogue',
                100 + $id,
                0,
                array_key_exists('status', $overrides) ? $overrides['status'] : 'spoken',
                [],
                null,
                [],
                ['text' => $text] + ($overrides['payload'] ?? []),
                array_key_exists('conversation', $overrides)
                    ? ($overrides['conversation'] === null ? [] : ['conversation_id' => $overrides['conversation']])
                    : ['conversation_id' => self::CONVERSATION],
                $overrides['request'] ?? "req-{$id}",
                'chain-1',
                new DateTimeImmutable('2026-11-23 10:00:00'),
            );
            (new ReflectionProperty(AbstractContextEvent::class, 'id'))->setValue($event, $id);
            // A pending line is in the history but never among the events that happened.
            if (($overrides['status'] ?? 'spoken') === 'spoken' && !($overrides['hidden'] ?? false)) {
                $events[] = $event;
            }
            if (!($overrides['excluded'] ?? false)) {
                $history[] = ['event_id' => $id, 'event_type' => $overrides['type'] ?? 'dialogue', 'speaker' => $speaker,
                    'listener' => 'Lydia', 'text' => $text, 'request_id' => $overrides['request'] ?? "req-{$id}"];
            }
        };
        for ($line = 1; $line <= 11; $line++) {
            $add('Player', "Line {$line}");
        }
        $add('Lydia', 'Another conversation', ['conversation' => self::OTHER_CONVERSATION]);
        $add('Lydia', 'No conversation', ['conversation' => null]);
        $add('Lydia', 'Still pending', ['status' => 'pending']);
        $add('Lydia', 'A companion remark', ['payload' => ['source' => 'companion_comment']]);
        $add('Lydia', 'Left out by the NPC history exclusions', ['excluded' => true]);
        $add('Player', 'The line being answered', ['request' => 'req-now']);
        $add('Narrator', 'A book was read', ['type' => 'book.read']);
        $context = new DialogueContext(new DialogueContextRequest(self::PLAYTHROUGH, 200, 0), $events, [], 0, ['history' => $history]);

        $lines = SceneClassifier::dialogueLines($context, self::CONVERSATION, 'req-now');

        $this->assertSame(['Player: Line 2', 'Player: Line 3', 'Player: Line 4', 'Player: Line 5', 'Player: Line 6',
            'Player: Line 7', 'Player: Line 8', 'Player: Line 9', 'Player: Line 10', 'Player: Line 11'], $lines);
        $this->assertSame([], SceneClassifier::dialogueLines($context, null, 'req-now'));
        // The scene tone reads the newest delivered lines of every conversation; the other filters still apply.
        $this->assertSame(['Player: Line 4', 'Player: Line 5', 'Player: Line 6', 'Player: Line 7', 'Player: Line 8',
            'Player: Line 9', 'Player: Line 10', 'Player: Line 11', 'Lydia: Another conversation', 'Lydia: No conversation'],
            SceneClassifier::toneLines($context, 'req-now'));
    }

    /**
     * Every line is cut to 300 characters and all lines together, the player's included, stay within 4 KB.
     */
    public function testDialogueIsBoundedPerLineAndInTotal(): void
    {
        $events = [];
        $history = [];
        for ($id = 1; $id <= 8; $id++) {
            $event = new ContextEvent(self::PLAYTHROUGH, 'dialogue', $id, 0, 'spoken', [], null, [], ['text' => 'x'],
                ['conversation_id' => self::CONVERSATION], "req-{$id}", null, new DateTimeImmutable());
            (new ReflectionProperty(AbstractContextEvent::class, 'id'))->setValue($event, $id);
            $events[] = $event;
            $history[] = ['event_id' => $id, 'speaker' => 'Lydia', 'text' => str_repeat('é', 400)];
        }
        $context = new DialogueContext(new DialogueContextRequest(self::PLAYTHROUGH, 200, 0), $events, [], 0, ['history' => $history]);

        $lines = SceneClassifier::dialogueLines($context, self::CONVERSATION, 'req-now');
        foreach ($lines as $line) {
            $this->assertSame(SceneClassifier::MAX_LINE_CHARS, mb_strlen($line));
        }
        $this->assertLessThanOrEqual(SceneClassifier::MAX_DIALOGUE_BYTES, array_sum(array_map('strlen', $lines)));

        $sent = null;
        SceneClassifier::cue($this->lane(), str_repeat('ü', 400), $lines, 'req-now', null, $this->answering(['o7' => 90, 'none' => 10], $sent));
        $context = json_decode($sent->messages[1]['content'], true);
        $this->assertSame(SceneClassifier::MAX_LINE_CHARS, mb_strlen($context['player_line']));
        $this->assertLessThanOrEqual(
            SceneClassifier::MAX_DIALOGUE_BYTES,
            strlen($context['player_line']) + array_sum(array_map('strlen', $context['recent_dialogue']))
        );
        // The oldest lines give way to the player's line.
        $this->assertLessThan(count($lines), count($context['recent_dialogue']));
    }

    /**
     * A sure model answer becomes the genre's fixed cue. The call uses the 1000 ms cap, not a stored shorter limit, and keeps payloads out of logs.
     */
    public function testModelGenreBecomesTheFixedCue(): void
    {
        $this->entityManager->persist(new AbstractConfigSetting('decisions.timeout_ms', 400, new DateTimeImmutable()));
        $this->entityManager->flush();
        $sent = null;
        $cue = SceneClassifier::cue($this->lane(), 'Run, the dragon is here!', ['Lydia: To arms!'], 'req-9', null,
            $this->answering(['o2' => 95, 'none' => 5], $sent));

        $this->assertSame('The mood is urgent and physical: keep the reply brief, alert and decisive.', $cue);
        $this->assertSame(1.0, $sent->totalTimeout);
        $this->assertSame(['purpose' => 'decision.scene.classifier', 'request_id' => 'req-9', 'omit_payload_logs' => true], $sent->meta);
        $this->assertSame(['player_line' => 'Run, the dragon is here!', 'recent_dialogue' => ['Lydia: To arms!']],
            json_decode($sent->messages[1]['content'], true));
        $this->assertStringContainsString('- o1: The dialogue is primarily frightening', $sent->messages[0]['content']);
        $this->assertStringContainsString('- none:', $sent->messages[0]['content']);
        $this->assertSame(['horror', 'action', 'thriller', 'mystery', 'romance', 'comedy', 'chill', 'drama', 'nsfw'], SceneClassifier::genres());
        $this->assertSame(['role' => 'user', 'content' => 'Scene tone for this reply, a hint and not story data: ' . $cue],
            SceneClassifier::promptMessage($cue));
    }

    /**
     * "None", an unsure answer, a failed call or nothing to classify all leave the cue out.
     */
    public function testNoSureGenreMeansNoCue(): void
    {
        $sent = null;
        $this->assertNull(SceneClassifier::cue($this->lane(), 'Hello.', [], 'r', null, $this->answering(['none' => 90, 'o1' => 10], $sent)));
        $this->assertNull(SceneClassifier::cue($this->lane(), 'Hello.', [], 'r', null, $this->answering(['o1' => 40, 'o2' => 30, 'none' => 30], $sent)));
        $failing = new TypedChoice(static fn (LLMRequest $request): ?array => throw new RuntimeException('down'));
        $this->assertNull(SceneClassifier::cue($this->lane(), 'Hello.', [], 'r', null, $failing));

        $sent = null;
        $this->assertNull(SceneClassifier::cue($this->lane(), null, [], 'r', null, $this->answering(['o1' => 100], $sent)));
        $this->assertNull(SceneClassifier::cue($this->lane(), " \n ", [], 'r', null, $this->answering(['o1' => 100], $sent)));
        $this->assertNull($sent, 'Nothing to classify makes no call.');

        // A cancelled turn makes no call either.
        $this->assertNull(SceneClassifier::cue($this->lane(), 'Hello.', [], 'r', static fn (): bool => true, $this->answering(['o1' => 100], $sent)));
        $this->assertNull($sent);
    }

    /**
     * After a reply the model also reads that reply. A sure genre or "none" is returned to be kept; a failed call is not.
     */
    public function testGenreAfterReplyIsKeptOnlyWhenTheModelAnswered(): void
    {
        $sent = null;
        $ask = function (array $weights) use (&$sent): ?string {
            return SceneClassifier::genreAfterReply(
                $this->lane(), 'Run!', ['Lydia: To arms!'], 'Lydia: Behind me!', 'r', null, $this->answering($weights, $sent)
            );
        };
        $this->assertSame('action', $ask(['o2' => 95, 'none' => 5]));
        $this->assertSame(['Lydia: To arms!', 'Lydia: Behind me!'], json_decode($sent->messages[1]['content'], true)['recent_dialogue']);
        $this->assertSame('none', $ask(['none' => 90, 'o1' => 10]));
        $this->assertSame('none', $ask(['o1' => 40, 'o2' => 30, 'none' => 30]));
        $failing = new TypedChoice(static fn (LLMRequest $request): ?array => throw new RuntimeException('down'));
        $this->assertNull(SceneClassifier::genreAfterReply($this->lane(), 'Run!', [], 'Lydia: Yes.', 'r', null, $failing));
    }

    /**
     * A Rechat follow-up has no player line and is classified from its delivered lines alone.
     */
    public function testRechatIsClassifiedFromDeliveredLines(): void
    {
        $sent = null;
        $cue = SceneClassifier::cue($this->lane(), null, ['Lydia: Ha! Look at his face.'], 'r', null, $this->answering(['o6' => 80, 'none' => 20], $sent));

        $this->assertSame('The mood is light and playful: humor fits where it suits the character.', $cue);
        $this->assertSame(['recent_dialogue' => ['Lydia: Ha! Look at his face.']], json_decode($sent->messages[1]['content'], true));
    }

    /**
     * A stored mood holds for any NPC while the player stays in its place and until it expires; the user's instructions follow the cue.
     */
    public function testStoredMoodHoldsInThePlaceUntilItExpires(): void
    {
        $config = new ConfigManager();
        $hour = \Chim\Managers\WorldManager\WorldManager::GAMETS_PER_HOUR;
        $this->assertSame(2 * $hour, SceneClassifier::expiryGamets($config));
        $chill = ['genre' => 'chill', 'location_id' => 7, 'gamets' => 10 * $hour];
        $cue = SceneClassifier::storedCue($chill, 7, 11 * $hour, $config);
        $this->assertStringStartsWith('The mood is relaxed and easygoing', (string) $cue);
        $this->assertStringContainsString("\nInstructions for this scene: " . ConfigManager::SCENE_MOOD_CHILL_DEFAULT, (string) $cue);
        // Another place, an expired mood, a later save's mood, nothing stored and "none" give no cue.
        $this->assertNull(SceneClassifier::storedCue($chill, 8, 11 * $hour, $config));
        $this->assertNull(SceneClassifier::storedCue($chill, null, 11 * $hour, $config));
        $this->assertNull(SceneClassifier::storedCue($chill, 7, 12 * $hour + 1, $config));
        $this->assertNull(SceneClassifier::storedCue($chill, 7, 9 * $hour, $config));
        $this->assertNull(SceneClassifier::storedCue(null, 7, 11 * $hour, $config));
        $this->assertNull(SceneClassifier::storedCue(['genre' => 'none'] + $chill, 7, 11 * $hour, $config));
        // The genre itself, for actions pinned to a mood, follows the same place and expiry rules.
        $this->assertSame('chill', SceneClassifier::storedGenre($chill, 7, 11 * $hour, $config));
        $this->assertNull(SceneClassifier::storedGenre($chill, 8, 11 * $hour, $config));
        $this->assertNull(SceneClassifier::storedGenre($chill, 7, 12 * $hour + 1, $config));
        $this->assertNull(SceneClassifier::storedGenre(['genre' => 'none'] + $chill, 7, 11 * $hour, $config));
        // The scene classifier switch is off by default, so no stored mood pins an action.
        $this->assertNull(\Chim\Managers\ActionsManager\SceneMoodActions::currentMood(self::PLAYTHROUGH, 7, 11 * $hour, $config));

        // A genre without instructions keeps its fixed cue; blank instructions add nothing.
        $this->assertSame('The mood is urgent and physical: keep the reply brief, alert and decisive.', SceneClassifier::cueFor('action', $config));
        $this->entityManager->persist(new AbstractConfigSetting('scene.mood.instructions.chill', '  ', new DateTimeImmutable()));
        $this->entityManager->persist(new AbstractConfigSetting('scene.mood.expiry_minutes', 30, new DateTimeImmutable()));
        $this->entityManager->flush();
        $config = new ConfigManager();
        $this->assertSame('The mood is relaxed and easygoing: speak at an unhurried pace, comfortable and at ease, open to small talk.',
            SceneClassifier::cueFor('chill', $config));
        $this->assertNull(SceneClassifier::storedCue($chill, 7, 11 * $hour, $config));
    }

    /**
     * The seeded decision alias is a scene connector. A chat connector is refused on write, and a missing decision connector adds no cue.
     */
    public function testSceneUsesTheSeededDecisionAliasAndRefusesChat(): void
    {
        $config = new ConfigManager();
        $this->storeConnectors([5, 6]);
        $connection = $this->entityManager->getConnection();
        $connection->update('core_llm_connector', [
            'url' => 'https://openrouter.ai/api/v1/chat/completions',
            'model' => DecisionModelDriver::ROUTER_MODEL,
        ], ['id' => 5]);
        $connection->update('core_llm_connector', [
            'url' => 'https://openrouter.ai/api/v1/chat/completions',
            'model' => 'google/gemma-4-26b-a4b-it',
        ], ['id' => 6]);
        $config->set(ConfigManager::DECISIONS_ENABLED, true);
        $config->set(ConfigManager::SCENE_CLASSIFIER_ENABLED, true);
        $config->set(ConfigManager::SCENE_CLASSIFIER_CONNECTOR_ID, 5);
        $this->assertSame(['lane' => SceneClassifier::LANE_SCENE, 'connector_id' => 5], SceneClassifier::laneFor($config));
        $this->assertNull(SceneClassifier::cue(['lane' => SceneClassifier::LANE_SCENE, 'connector_id' => 5], 'Hello.', [], 'r'));
        $this->assertNull(SceneClassifier::cue(['lane' => 'legacy', 'connector_id' => 5], 'Hello.', [], 'r'));
        try {
            $config->set(ConfigManager::SCENE_CLASSIFIER_CONNECTOR_ID, 6);
            $this->fail('A chat connector was stored for scene classification.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('decision connector', $exception->getMessage());
        }
        $this->assertSame(5, $config->get(ConfigManager::SCENE_CLASSIFIER_CONNECTOR_ID));
    }

    /**
     * Returns a scene lane; the tests pass the service themselves, so its connector is never read.
     *
     * @return array{lane: string, connector_id: int}
     */
    private function lane(): array
    {
        return ['lane' => SceneClassifier::LANE_SCENE, 'connector_id' => 1];
    }

    /**
     * Returns a service whose chat call records the request and answers $weights, with 0 for every key left out.
     *
     * @param array<string, int> $weights
     */
    private function answering(array $weights, ?LLMRequest &$sent): TypedChoice
    {
        $keys = [...array_map(static fn (int $index): string => 'o' . $index, range(1, count(SceneClassifier::genres()))), 'none'];

        return new TypedChoice(static function (LLMRequest $request) use ($weights, $keys, &$sent): array {
            $sent = $request;

            return array_merge(array_fill_keys($keys, 0), $weights);
        });
    }

    /**
     * Stores bare connector rows so connector settings may reference them.
     *
     * @param list<int> $ids
     */
    private function storeConnectors(array $ids): void
    {
        foreach ($ids as $id) {
            $this->entityManager->getConnection()->insert('core_llm_connector', [
                'id' => $id,
                'label' => 'Decision ' . $id,
                'url' => 'https://openrouter.ai/api/v1/chat/completions',
                'model' => DecisionModelDriver::ROUTER_MODEL,
                'driver' => 'openrouterjson',
                'enforce_json' => 1,
                'prefill_json' => 0,
            ]);
        }
    }
}
