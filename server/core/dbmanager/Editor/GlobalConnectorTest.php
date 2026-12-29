<?php

/**
 * Lists the global connector routes a user may test, reports whether one saved LLM
 * connector can be tested, and runs one bounded live test of a chosen route or connector.
 *
 * The listing reuses the editor's connector previews (EntityEditor::globalConnectors() and
 * EntityEditor::llmRouting()) and adds a fixed route ID, a live-test capability and a revision
 * for each route. Chat routes send one short, non-streamed request with the saved connector,
 * no request log, no payload logging, no redirects and, on OpenRouter, no fallback to another
 * upstream provider. Default vision sends the checked-in sample image through the saved
 * IttConnector and SceneDescription::describe(); its success includes only that short
 * description. Decisions use a typed question, speech uses a fixed WAV and voices generate
 * a short preview without playback. Nothing here changes settings or connectors. A route test
 * returns no chat reply. A dedicated connector test also returns diagnostic.request (the synthetic
 * messages, model and safe test options) and diagnostic.response (bounded completion text and safe
 * usage, timing and finish). Vision text is not logged.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Editor;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ConfigSetting;
use Chim\Core\Entities\System\IttConnector;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Core\Entities\System\SttConnector;
use Chim\Core\Entities\System\TtsConnector;
use Chim\Drivers\Itt\SceneDescription;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\Exception\DriverException;
use Chim\Drivers\Llm\Exception\DriverRequestException;
use Chim\Drivers\Llm\Exception\DriverTimeoutException;
use Chim\Drivers\Llm\ConnectorHealth;
use Chim\Drivers\Llm\Http\HttpTransportInterface;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMResponse;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Logging\DatabaseLlmRequestRecorder;
use Chim\Drivers\Llm\Logging\NullLlmRequestRecorder;
use Chim\Drivers\Llm\Logging\PrivateReplyAudit;
use Chim\Drivers\Stt\Exception\STTConfigurationException;
use Chim\Drivers\Stt\Exception\STTException;
use Chim\Drivers\Stt\STTWrapper;
use Chim\Lib\Logger;
use Chim\Managers\CharacterManager\NpcDialogueModel;
use Chim\Managers\CharacterManager\VoicePreview;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\TypedChoice;
use DomainException;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

final class GlobalConnectorTest
{
    /**
     * Every route this service knows, by stable ID. Nothing outside this list can be listed or tested.
     *
     * "note" describes the runtime resolver. "off" and "ready" override the default messages.
     */
    private const ROUTES = [
        'dialogue.active' => ['label' => 'Default dialogue model (active mode)', 'type' => 'llm'],
        'background.default' => ['label' => 'Default background model', 'type' => 'llm',
            'setting' => ConfigManager::LLM_DEFAULT],
        // Its consumers differ when it is empty, so only the explicit assignment is shown and tested.
        'background.characters' => ['label' => 'Characters & World (explicit assignment)', 'type' => 'llm',
            'setting' => ConfigManager::LLM_CHARACTER,
            'note' => 'Tests only the saved Characters & World assignment. Biography generation and dynamic biographies '
                . 'use it when they have no connector and no large tasks model; player respeech uses it when it has no '
                . 'assignment and no small tasks model; reply insights use the default background model when it is empty.',
            'off' => 'Characters & World has no assignment of its own. Test the large or small tasks model for the tasks that fall back '
                . 'to it.'],
        // Mirrors ConfigManager::playerRespeechRoute(): its own assignment, then Small, then Characters & World, then the default.
        'background.player_respeech' => ['label' => 'Player respeech', 'type' => 'llm',
            'setting' => ConfigManager::LLM_PLAYER_RESPEECH,
            'note' => 'Runs only while Player respeech and Player voice are both on. Uses its own assignment, else the small tasks '
                . 'model, else Characters & World, else the default background model.',
            'off' => 'Player respeech runs only while Player respeech and Player voice are both on, and needs a connector.'],
        // Mirrors BiographyGenerator: its own connector, then its fallbacks.
        'background.biography' => ['label' => 'Biography generation', 'type' => 'llm',
            'setting' => ConfigManager::BIOGRAPHY_GENERATION_CONNECTOR_ID,
            'note' => 'Runs only when an author asks for a biography while Biography generation is on. Uses its own connector, '
                . 'else the large tasks model, else Characters & World; never the default background model.',
            'off' => 'Biography generation is off or has no connector.'],
        'background.decisions' => ['label' => 'Decisions', 'type' => 'llm', 'decision' => true, 'setting' => ConfigManager::LLM_DECISIONS,
            'ready' => 'Asks the selected model a two-option question.'],
        'speech.input' => ['label' => 'Speech input', 'type' => 'stt', 'summary' => 'Speech input',
            'ready' => 'Transcribes a short sample recording.'],
        'voice.player' => ['label' => 'Player voice', 'type' => 'tts', 'summary' => 'Player voice',
            'ready' => 'Generates a short sample with the saved player voice.'],
        'voice.npc_default' => ['label' => 'Default NPC voice', 'type' => 'tts', 'summary' => 'Default NPC voice',
            'ready' => 'Generates a short sample with the default NPC voice.'],
        'vision.default' => ['label' => 'Default vision', 'type' => 'itt', 'summary' => 'Default vision',
            'ready' => 'Sends one small test image to the saved vision connector.'],
    ];

    // These optional assignments may point to a model that none of the main routes uses.
    private const EXTRA_MODELS = [
        ConfigManager::LLM_BACKGROUND_SMALL => 'Small Background',
        ConfigManager::LLM_BACKGROUND_LARGE => 'Large Background',
        ConfigManager::LLM_DIRECTOR => 'Director',
        ConfigManager::LLM_PLAYER_AUTO_CHAT => 'Auto Chat',
        ConfigManager::DIALOGUE_FALLBACK_CONNECTOR_ID => 'Dialogue Fallback',
        ConfigManager::ACTION_RESOLUTION_CHAT_CONNECTOR_ID => 'Action Fallback',
        ConfigManager::DIARY_CONNECTOR_ID => 'Diaries',
        ConfigManager::MEMORY_SUMMARY_LLM_CONNECTOR_ID => 'Memory Summaries',
        ConfigManager::MIDDLE_TERM_LLM_CONNECTOR_ID => 'Memory Consolidation',
        ConfigManager::BGL_LLM_CONNECTOR_ID => 'Background Life',
        ConfigManager::QUEST_CREATION_CONNECTOR_ID => 'Quest Creation',
        ConfigManager::SPEECH_TARGET_CONNECTOR_ID => 'Speech Target',
        ConfigManager::OGHMA_ROUTING_CONNECTOR_ID => 'Oghma',
        ConfigManager::SCENE_CLASSIFIER_CONNECTOR_ID => 'Scene Classification',
        ConfigManager::TURN_CONNECTOR => 'Conversation Turns',
        ConfigManager::QUEST_ENGINE_CONNECTOR_ID => 'Quest Progress',
        ConfigManager::SENTIMENTS_CONNECTOR_ID => 'Sentiments',
    ];

    /**
     * ROUTES with one route per chat mode, "dialogue.<mode key>", right after the active-mode route.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function routes(): array
    {
        $modes = [];
        foreach (NpcDialogueModel::modes() as $key => $mode) {
            $modes['dialogue.' . $key] = ['label' => 'Chat mode: ' . $mode['name'], 'type' => 'llm', 'mode' => $key];
        }

        $routes = array_slice(self::ROUTES, 0, 1, true) + $modes + self::ROUTES;
        foreach (self::EXTRA_MODELS as $key => $label) {
            $routes['saved.' . $key] = ['label' => $label, 'type' => 'llm', 'saved' => $key,
                'decision' => ConfigManager::isDecisionConnectorKey($key)];
        }

        return $routes;
    }

    // Limits of the one test request: short, small and never longer than this.
    private const CONNECT_SECONDS = 5.0;
    private const READ_SECONDS = 15.0;
    private const TOTAL_SECONDS = 20.0;
    private const MAX_RESPONSE_BYTES = 65536;
    private const MAX_TOKENS = 512;
    // Reasoning models spend tokens before any text; they get more room, still bounded.
    private const MAX_REASONING_TOKENS = 2048;
    // Completion text returned to the connector test UI. Longer valid text is cut on a UTF-8 boundary.
    private const DIAGNOSTIC_TEXT_BYTES = 4096;
    // A saved model or provider name longer than this is left out rather than cut, so it stays exact.
    private const DIAGNOSTIC_LABEL_BYTES = 512;
    // Shorter secrets cannot be stripped with an exact replacement without eating ordinary words.

    private const REVISION_PATTERN = '/\A[0-9a-f]{64}\z/';
    private const CONNECTOR_ID_MAX = 2147483647;
    public const UNKNOWN_CONNECTOR = 'Unknown LLM connector.';
    public const STALE_CONNECTOR = 'This connector changed after it was shown. Reload it and try again.';
    public const CONNECTOR_REVISION = 'Supply the revision shown for this connector.';
    public const CONNECTOR_ID = 'Supply connector_id as one positive integer.';
    // ConnectorReadiness messages are fixed. Anything else is replaced so a future detail cannot leave this service.
    private const READINESS_MESSAGES = [
        'Disabled.',
        'The selected connector is missing.',
        'The selected connector is a decision router.',
        'The selected connector is not a decision router.',
        'The linked global key is unavailable for this connector. Check it in DwemerDistro or choose another key.',
        'The selected shared API key is empty or missing. Choose an existing populated key record.',
        'Use a full HTTP or HTTPS endpoint without embedded credentials or a fragment.',
        'Check the driver, endpoint, model, options and required shared API key.',
        'Configuration valid; provider not tested.',
    ];
    // Which saved setting PlayerRespeech::capture() takes its connector from.
    private const RESPEECH_SOURCES = [
        ConfigManager::LLM_PLAYER_RESPEECH => 'player_respeech',
        ConfigManager::LLM_BACKGROUND_SMALL => 'small_background',
        ConfigManager::LLM_CHARACTER => 'characters',
        ConfigManager::LLM_DEFAULT => 'default_background',
    ];

    /**
     * Uses the editor's previews. Test requests use the wrapper's cURL transport unless a test passes another.
     */
    public function __construct(
        private readonly EntityEditor $editor,
        private readonly ?HttpTransportInterface $transport = null,
    ) {
    }

    /**
     * Creates the service with the application database and the real network transport.
     */
    public static function createDefault(): self
    {
        return new self(EntityEditor::createDefault());
    }

    /**
     * Shows each route's saved assignment, configuration status and revision; no provider is contacted.
     *
     * @return list<array<string, mixed>>
     */
    public function status(): array
    {
        $entries = array_values(array_map(
            static fn (array $route): array => $route['entry'],
            $this->inspectQuietly()
        ));
        // Health comes from the request log (ConnectorHealth); it is not part of the revision, so a test stays valid.
        $llmIds = [];
        foreach ($entries as $entry) {
            if ($entry['type'] === 'llm' && is_int($entry['connector_id'])) {
                $llmIds[] = $entry['connector_id'];
            }
        }
        $health = ConnectorHealth::summaries($llmIds);

        return array_map(static function (array $entry) use ($health): array {
            $id = $entry['type'] === 'llm' && is_int($entry['connector_id']) ? $entry['connector_id'] : null;
            $entry['health'] = $id === null ? null : ($health[$id] ?? null);

            return $entry;
        }, $entries);
    }

    /**
     * Runs one live test of a listed route and reports a fixed outcome; settings are never changed.
     *
     * The revision must be the one status() showed for this route, so a test never silently checks a
     * connector the user did not see. Outcomes: success, rejected, timeout, failure, not_ready and
     * unsupported. Messages are fixed text. A chat test returns no provider reply, model or error
     * detail. A vision success also returns the description as text, at most
     * SceneDescription::MAX_TEXT_BYTES, and nothing else the provider sent. Only the one preview
     * this route needs is read.
     *
     * @throws EditError For an unknown route (404), a malformed revision (400), a changed assignment (409)
     *                   or a vision lock that cannot be used (503).
     */
    public function test(string $routeId, string $revision): array
    {
        if (!array_key_exists($routeId, self::routes())) {
            throw EditError::notFound('Unknown connector test route.');
        }
        if (preg_match(self::REVISION_PATTERN, $revision) !== 1) {
            throw EditError::invalid('Supply the revision shown with the route.');
        }
        $route = $this->inspectQuietly($routeId)[$routeId];
        ['entry' => $entry, 'connector' => $connector] = $route;
        if (!hash_equals($entry['revision'], $revision)) {
            throw EditError::conflict('This assignment changed after it was shown. Reload the routes and try again.');
        }

        $result = ['route' => $routeId, 'connector_id' => $entry['connector_id'], 'provider_tested' => false,
            'http_status' => null, 'elapsed_ms' => 0];
        if (!$entry['live']['available'] || $connector === null) {
            $unsupported = $entry['live']['reason'] === 'decision_router';
            return ['outcome' => $unsupported ? 'unsupported' : 'not_ready', 'message' => $entry['live']['message']] + $result;
        }
        if ($connector instanceof IttConnector) {
            if (!is_int($entry['connector_id'])) {
                return ['outcome' => 'not_ready', 'message' => 'The assigned connector no longer exists.'] + $result;
            }
            return $this->runVisionTest($routeId, $connector, $entry['connector_id']) + $result;
        }

        if ($connector instanceof SttConnector || $connector instanceof TtsConnector) {
            return $this->runSpeechTest($connector, $route['voice']) + $result;
        }
        if ($entry['decision']) {
            return $this->runDecisionTest($connector, $entry['source'] !== 'category') + $result;
        }

        return $this->runChatTest($routeId, $connector) + $result;
    }

    /**
     * Shows whether one saved LLM connector can take a chat test, and the revision of that saved state.
     *
     * No provider is contacted. The id must already be a positive integer up to 2147483647.
     * A missing row is not found. Drivers outside the chat catalog are not available; a row that
     * fails the editor's configuration check (the decision check for a decision connector) is not
     * available either.
     *
     * @return array<string, mixed>
     * @throws EditError For an id outside the saved range (400) or a missing connector (404).
     */
    public function connectorAvailability(int $connectorId): array
    {
        $this->assertConnectorId($connectorId);
        $described = $this->describeSavedConnector($connectorId);
        if ($described === null) {
            throw EditError::notFound(self::UNKNOWN_CONNECTOR);
        }

        return $described['entry'] + ['health' => ConnectorHealth::summaries([$connectorId])[$connectorId] ?? null];
    }

    /**
     * Runs one live chat test of a saved LLM connector, or refuses it without contacting a provider.
     *
     * The revision must be the one connectorAvailability() showed, so a test never runs against
     * settings the caller did not see. A missing row, a stale revision, a driver outside the chat
     * catalog, and a row the configuration check rejects are all refused before a request. A
     * decision connector gets one decision question (runDecisionTest()) and no diagnostic. A chat
     * test that does run is the same single bounded request as a route test.
     * Its outcome is unchanged. It also returns diagnostic.request and diagnostic.response:
     * the synthetic messages, model and safe options, and bounded completion text with safe
     * usage, timing and finish. Auth, URLs, headers, raw errors, raw provider JSON, reasoning
     * text, metadata and request IDs are not returned. A route test still returns none of this.
     *
     * @return array<string, mixed>
     * @throws EditError For a bad id (400), a malformed revision (400), a missing connector (404)
     *                   or a changed connector (409).
     */
    public function testConnector(int $connectorId, string $revision): array
    {
        $this->assertConnectorId($connectorId);
        if (preg_match(self::REVISION_PATTERN, $revision) !== 1) {
            throw EditError::invalid(self::CONNECTOR_REVISION);
        }
        $described = $this->describeSavedConnector($connectorId);
        if ($described === null) {
            throw EditError::notFound(self::UNKNOWN_CONNECTOR);
        }
        if (!hash_equals($described['entry']['revision'], $revision)) {
            throw EditError::conflict(self::STALE_CONNECTOR);
        }

        $entry = $described['entry'];
        $result = ['connector_id' => $connectorId, 'provider_tested' => false, 'http_status' => null, 'elapsed_ms' => 0];
        if (!$entry['live']['available'] || $described['connector'] === null) {
            $unsupported = $entry['live']['reason'] === 'unsupported_driver';

            return ['outcome' => $unsupported ? 'unsupported' : 'not_ready', 'message' => $entry['live']['message']] + $result;
        }

        if ($described['decision']) {
            return $this->runDecisionTest($described['connector']) + $result;
        }

        return $this->runChatTest('connector.' . $connectorId, $described['connector'], true) + $result;
    }

    /** Check actual transcription or synthesized audio. Never send the transcript or audio to the dialog. */
    private function runSpeechTest(SttConnector|TtsConnector $connector, string $voice): array
    {
        $started = hrtime(true);
        try {
            $result = Logger::withoutLogging(static function () use ($connector, $voice): array {
                if ($connector instanceof SttConnector) {
                    $text = STTWrapper::fromConnector($connector)->transcribeTestSample();
                    if ($text === null) {
                        return ['outcome' => 'not_ready', 'message' => 'Speech input is busy. Try again.'];
                    }
                    if ($text === '') {
                        return ['outcome' => 'failure', 'message' => 'No speech was recognized.', 'provider_tested' => true];
                    }
                } else {
                    $preview = new VoicePreview(timeouts: [self::CONNECT_SECONDS, self::READ_SECONDS, self::TOTAL_SECONDS]);
                    $preview->auditionConfigured($connector, $voice, 'Hello, traveler.');
                }

                return ['outcome' => 'success', 'message' => 'Sample processed.', 'provider_tested' => true];
            });
        } catch (STTConfigurationException) {
            $result = ['outcome' => 'not_ready', 'message' => 'Check the speech input settings.'];
        } catch (STTException) {
            $result = ['outcome' => 'failure', 'message' => 'Transcription failed.', 'provider_tested' => true];
        } catch (DomainException $error) {
            $code = $error->getMessage();
            $result = match ($code) {
                'fixture_unavailable' => ['outcome' => 'not_ready', 'message' => 'Speech sample unavailable.'],
                'provider_failed', 'provider_timeout' => [
                    'outcome' => $code === 'provider_timeout' ? 'timeout' : 'failure',
                    'message' => VoicePreview::CONNECTOR_TEST_ERRORS[$code][1], 'provider_tested' => true,
                ],
                default => ['outcome' => 'not_ready', 'message' => VoicePreview::CONNECTOR_TEST_ERRORS[$code][1] ?? 'Speech test unavailable.'],
            };
        } catch (Throwable) {
            $result = ['outcome' => 'failure', 'message' => 'Speech test unavailable.'];
        }
        $result['elapsed_ms'] = intdiv(hrtime(true) - $started, 1000000);

        return $result;
    }

    /** Probe only the selected decision route. A local fallback after a bad reply cannot pass the test. */
    private function runDecisionTest(LlmConnector $connector, bool $chatFallback = false): array
    {
        $started = hrtime(true);
        $httpStatus = null;
        try {
            $answered = Logger::withoutLogging(function () use ($connector, $chatFallback): bool {
                $instruction = 'This is a connection test. Choose option a.';
                $options = ['a' => 'The connection works.', 'b' => 'The connection does not work.'];
                if (!$chatFallback) {
                    LLMWrapper::forDecisionConnector($connector, $this->transport)->choose(
                        '{"test":"connection"}', $instruction, $options, self::TOTAL_SECONDS, self::MAX_RESPONSE_BYTES, record: false,
                    );
                    return true;
                }

                $chat = LLMWrapper::fromConnector($connector, $this->transport, recorder: new NullLlmRequestRecorder());
                $choice = new TypedChoice(complete: static fn (LLMRequest $request): ?array => $chat->fastRequest($request)->data);
                return $choice->choose(new ChoiceQuestion(
                    purpose: 'connector_test', instruction: $instruction, context: ['test' => 'connection'],
                    options: [['id' => 'a', 'description' => $options['a']], ['id' => 'b', 'description' => $options['b']]],
                    fallback: 'b', timeoutMs: ChoiceQuestion::MAX_TIMEOUT_MS, confidenceFloor: 0.0,
                    meta: ['omit_payload_logs' => true],
                ))->isFromModel();
            });
            $result = $answered
                ? ['outcome' => 'success', 'message' => 'The decision service answered the test question.', 'provider_tested' => true]
                : ['outcome' => 'failure', 'message' => 'No valid decision received.', 'provider_tested' => true];
        } catch (DriverConfigurationException) {
            $result = ['outcome' => 'not_ready', 'message' => 'The connector could not be prepared. Check its decisions URL, model and API key.'];
        } catch (DriverTimeoutException) {
            $result = ['outcome' => 'timeout', 'message' => 'The decision service did not answer in time.', 'provider_tested' => true];
        } catch (DriverRequestException $exception) {
            $httpStatus = $exception->getHttpStatus();
            $result = ['outcome' => $httpStatus !== null && $httpStatus >= 400 && $httpStatus < 500 ? 'rejected' : 'failure',
                'message' => self::requestMessage($httpStatus), 'provider_tested' => true];
        } catch (DriverException) {
            $result = ['outcome' => 'failure', 'message' => 'The decision reply was not in the expected format.', 'provider_tested' => true];
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'GlobalConnectorTest', ['route' => 'decision.' . $connector->getId(), 'error' => $exception::class]);
            $result = ['outcome' => 'failure', 'message' => 'The test could not be completed.'];
        }
        $result['http_status'] = $httpStatus;
        $result['elapsed_ms'] = intdiv(hrtime(true) - $started, 1000000);
        Logger::log(Logger::INFO, 'GlobalConnectorTest', ['route' => 'decision.' . $connector->getId(), 'connector_id' => $connector->getId(),
            'outcome' => $result['outcome'], 'http_status' => $httpStatus, 'elapsed_ms' => $result['elapsed_ms']]);

        return $result;
    }

    /**
     * Refuses a connector id that cannot be a saved core_llm_connector primary key.
     *
     * @throws EditError When the id is outside 1..2147483647.
     */
    private function assertConnectorId(int $connectorId): void
    {
        if ($connectorId < 1 || $connectorId > self::CONNECTOR_ID_MAX) {
            throw EditError::invalid(self::CONNECTOR_ID);
        }
    }

    /**
     * Builds one saved connector's public availability entry and keeps the row a chat test would use.
     *
     * Logging is off while the row and the configuration check are read: those constructors report
     * saved endpoints. The entry carries the id, revision and live-test availability only.
     *
     * @return array{entry: array<string, mixed>, connector: LlmConnector, decision: bool}|null Null when the row does not exist.
     */
    private function describeSavedConnector(int $connectorId): ?array
    {
        return Logger::withoutLogging(function () use ($connectorId): ?array {
            $connector = LlmConnector::findById($connectorId);
            if ($connector === null) {
                return null;
            }
            $parts = parse_url(trim((string) $connector->getUrl()));
            $decisionOnly = LLMWrapper::isDecisionOnly($connector->getModel(), is_array($parts) ? $parts : []);
            // A decision connector is checked, and tested, as a decision connector rather than refused as a chat one.
            $inspection = (new ConnectorReadiness(Database::getEntityManager()->getConnection()))
                ->inspect('llm', $connectorId, !$decisionOnly, $decisionOnly);
            if (($inspection['missing'] ?? false) === true) {
                return null;
            }
            $driver = strtolower(trim((string) $connector->getDriver()));
            $knownDriver = in_array($driver, LLMWrapper::driverNames(), true);
            $readiness = is_array($inspection['readiness'] ?? null) ? $inspection['readiness'] : [];
            $configured = ($readiness['status'] ?? '') === 'configured';
            $live = match (true) {
                !$knownDriver => ['reason' => 'unsupported_driver',
                    'message' => 'This connector uses a driver that cannot run a chat test.'],
                !$configured => ['reason' => 'incomplete', 'message' => self::readinessMessage($readiness)],
                $decisionOnly => ['reason' => 'ready', 'message' => 'Sends one short decision question to the service.'],
                default => ['reason' => 'ready', 'message' => 'Sends one short test request to the provider.'],
            };
            $live = ['supported' => $knownDriver, 'available' => $live['reason'] === 'ready'] + $live;
            $badge = is_array($inspection['badge'] ?? null) ? $inspection['badge'] : [];
            $entry = [
                'connector_id' => $connectorId,
                'available' => $live['available'],
                'live' => $live,
            ];
            $entry['revision'] = hash('sha256', json_encode([
                'connector_id' => $connectorId,
                'driver_known' => $knownDriver,
                'decision_only' => $decisionOnly,
                'readiness' => $readiness['status'] ?? null,
                'badge' => [
                    is_int($badge['id'] ?? null) ? $badge['id'] : null,
                    array_key_exists('configured', $badge) ? $badge['configured'] : null,
                    is_string($badge['source'] ?? null) ? $badge['source'] : null,
                ],
                'settings' => self::connectorSettings($connector),
            ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

            return ['entry' => $entry, 'connector' => $connector, 'decision' => $decisionOnly];
        });
    }

    /**
     * Returns a configuration message only when it is one of the editor's fixed sentences.
     *
     * @param array<mixed> $readiness
     */
    private static function readinessMessage(array $readiness): string
    {
        $message = $readiness['message'] ?? null;

        return is_string($message) && in_array($message, self::READINESS_MESSAGES, true)
            ? $message
            : 'Fix this connector before testing it.';
    }

    /**
     * Runs inspectRoutes() with logging off.
     *
     * The previews reuse the runtime constructors, which log configuration errors with the saved
     * endpoint (an API key in a query string, say) or voice metadata. This service writes only its
     * own fixed lines, so those are not written while it inspects.
     *
     * @param string|null $routeId A known route ID, or null for the full listing.
     * @return array<string, array{entry: array<string, mixed>, connector: LlmConnector|IttConnector|SttConnector|TtsConnector|null, voice: string}>
     */
    private function inspectQuietly(?string $routeId = null): array
    {
        return Logger::withoutLogging(fn (): array => $this->inspectRoutes($routeId));
    }

    /**
     * Builds the public entry of each given route and keeps the saved connector for the probe.
     *
     * Each preview is read at most once, and only when a given route needs it, so all routes describe
     * the same moment and a single test does not read the other preview. Both previews still compute
     * the readiness of their other routes internally; that is left to them rather than copied here.
     *
     * @param string|null $routeId A known route ID, or null for the full listing.
     * @return array<string, array{entry: array<string, mixed>, connector: LlmConnector|IttConnector|SttConnector|TtsConnector|null, voice: string}>
     */
    private function inspectRoutes(?string $routeId): array
    {
        $fromRouting = static fn (array $route): bool => isset($route['mode']) || isset($route['setting']);
        $routes = self::routes();
        if ($routeId !== null) {
            $routes = [$routeId => $routes[$routeId]];
        }
        // Default dialogue, speech, voice and vision come from globalConnectors(); modes and background routes from llmRouting().
        $globals = array_filter($routes, static fn (array $route): bool => !isset($route['saved']) && !$fromRouting($route)) === []
            ? [] : $this->editor->globalConnectors(true);
        $routing = array_filter($routes, $fromRouting) === [] ? [] : $this->editor->llmRouting();

        $keys = array_column($routes, 'saved');
        $saved = $keys === [] ? [] : ConfigSetting::readValues($keys);
        $inspected = [];
        foreach ($routes as $id => $route) {
            if (isset($route['saved'])) {
                $connectorId = $route['saved'] === ConfigManager::MEMORY_SUMMARY_LLM_CONNECTOR_ID
                    ? ConfigManager::storedMemorySummaryConnectorId() : ConfigManager::connectorIdOf($saved[$route['saved']] ?? null);
                if ($connectorId === null && $routeId === null) {
                    continue;
                }
                $summary = ['connector_id' => $connectorId, 'source' => 'category']
                    + (new ConnectorReadiness(Database::getEntityManager()->getConnection()))
                        ->inspect('llm', $connectorId, !$route['decision'], $route['decision']);
                $inspected[$id] = $this->describeRoute($id, $route, $summary, null, null);
                continue;
            }
            $summary = match (true) {
                $id === 'dialogue.active' => $globals['Default dialogue model'],
                isset($route['mode']) => $routing['conversation'][$route['mode']],
                isset($route['setting']) => $routing['background'][$route['setting']],
                default => $globals[$route['summary']],
            };
            $enabled = $summary['enabled'] ?? null;
            $resolvedFrom = $summary['resolved_from'] ?? null;
            if ($id === 'background.player_respeech') {
                // The dialogue request captures respeech only with Player voice on; capture() then needs Player respeech.
                $enabled = (new ConfigManager())->get(ConfigManager::PLAYER_RESPEECH) === true && ConfigManager::getPlayerTts();
                $resolvedFrom = $summary['source'] === 'standard' ? 'standard' : self::RESPEECH_SOURCES[ConfigManager::playerRespeechRoute(
                    ConfigSetting::readValues([...ConfigManager::LLM_ROUTING_KEYS, ConfigManager::LLM_BACKGROUND_SMALL])
                )];
            }
            if ($id === 'background.characters') {
                if ($summary['source'] === 'category') {
                    $resolvedFrom = 'characters';
                } else {
                    // The preview shows the default background model here; that is not what every consumer uses.
                    $summary = ['connector_id' => null, 'source' => 'unset', 'label' => null, 'model' => null, 'missing' => false,
                        'readiness' => ['status' => 'unset', 'message' => 'No explicit Characters & World assignment.', 'provider_tested' => false]];
                }
            }
            if ($id === 'background.decisions') {
                $enabled = (new ConfigManager())->isOn(ConfigManager::DECISIONS_ENABLED);
                $resolvedFrom = in_array($summary['source'], ['small_background', 'standard'], true) ? $summary['source'] : null;
            }
            $inspected[$id] = $this->describeRoute($id, $route, $summary, $enabled, $resolvedFrom);
        }
        return $inspected;
    }

    /**
     * Turns one preview into the public entry, with its state, live-test availability and revision.
     *
     * The revision covers the route, the selection and the saved connector settings (never a key),
     * so changing the assignment or editing the connector makes an older revision stale.
     * Vision uses the saved label and IttConnector::settings() (driver, endpoint, model and badge
     * id). Other metadata is left out: the vision request does not use it, and it can hold a secret.
     *
     * @return array{entry: array<string, mixed>, connector: LlmConnector|IttConnector|SttConnector|TtsConnector|null, voice: string}
     */
    private function describeRoute(string $id, array $route, array $summary, ?bool $enabled, ?string $resolvedFrom): array
    {
        $readiness = $summary['readiness'];
        $state = match (true) {
            $enabled === false, in_array($readiness['status'], ['disabled', 'unset'], true) => 'disabled',
            $readiness['status'] === 'configured' => 'configured',
            ($summary['missing'] ?? false) === true => 'missing',
            default => 'incomplete',
        };
        $connectorId = is_int($summary['connector_id'] ?? null) ? $summary['connector_id'] : null;

        $voice = $id === 'voice.player' && $connectorId !== null ? ConfigManager::getPlayerVoiceId() : '';
        $connector = null;
        $settings = null;
        if ($route['type'] === 'llm' && $connectorId !== null) {
            $connector = LlmConnector::findById($connectorId);
            $settings = $connector === null ? null : self::connectorSettings($connector);
        } elseif ($route['type'] === 'itt' && $connectorId !== null) {
            $connector = IttConnector::findById($connectorId);
            $settings = $connector === null ? null : self::ittConnectorSettings($connector, $summary['label'] ?? null);
        } elseif ($connectorId !== null && in_array($route['type'], ['stt', 'tts'], true)) {
            $connector = $route['type'] === 'stt' ? SttConnector::findById($connectorId) : TtsConnector::findById($connectorId);
            if ($connector !== null) {
                $settings = [$connector->getDriver(), $connector->getUrl(), $connector->getApiBadgeId(), $connector->getMetadata()];
                if ($connector instanceof TtsConnector) {
                    $settings[] = [$connector->getLabel(), $connector->getVoiceField(), $voice];
                }
            }
        }

        // A feature switch controls gameplay. An explicit test can still exercise its saved connector.
        $parts = $connector instanceof LlmConnector ? parse_url(trim((string) $connector->getUrl())) : false;
        $live = match (true) {
            !($route['decision'] ?? false) && $connector instanceof LlmConnector
                && LLMWrapper::isDecisionOnly($connector->getModel(), is_array($parts) ? $parts : [])
                => ['reason' => 'decision_router', 'message' => 'This connector only supports decisions.'],
            $connectorId === null && $state === 'disabled' => ['reason' => 'disabled', 'message' => $route['off'] ?? 'No connector assigned.'],
            $connectorId !== null && $connector === null => ['reason' => 'missing', 'message' => 'The assigned connector no longer exists.'],
            $readiness['status'] !== 'configured' => ['reason' => 'incomplete', 'message' => 'Fix this route before testing it.'],
            default => ['reason' => 'ready', 'message' => $route['ready'] ?? 'Sends one short test request to the provider.'],
        };
        $live = ['supported' => true, 'available' => $live['reason'] === 'ready'] + $live;

        $provider = $connector instanceof LlmConnector ? trim((string) $connector->getProvider()) : null;
        $entry = [
            'id' => $id,
            'label' => $route['label'],
            'type' => $route['type'],
            'decision' => $route['decision'] ?? false,
            'connector_id' => $connectorId,
            'connector_label' => $summary['label'] ?? null,
            'model' => $summary['model'] ?? null,
            'provider' => $provider === '' ? null : $provider,
            'source' => $summary['source'] ?? null,
            'resolved_from' => $resolvedFrom,
            'effective_mode' => $summary['effective_mode'] ?? null,
            'feature_enabled' => $enabled,
            'state' => $state,
            'readiness' => $readiness,
            'badge' => $summary['badge'] ?? null,
            'live' => $live,
            'note' => $route['note'] ?? null,
        ];
        if ($connector instanceof IttConnector) {
            $entry['connector_driver'] = $connector->settings()['driver'];
        }
        $entry['revision'] = hash('sha256', json_encode([
            'route' => $id,
            'connector_id' => $connectorId,
            'source' => $entry['source'],
            'resolved_from' => $resolvedFrom,
            'profile_id' => $summary['profile_id'] ?? null,
            'effective_mode' => $entry['effective_mode'],
            'requested_mode' => $summary['requested_mode'] ?? null,
            'state' => $state,
            'badge' => [$entry['badge']['id'] ?? null, $entry['badge']['source'] ?? null],
            'settings' => $settings,
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        return ['entry' => $entry, 'connector' => $connector, 'voice' => $voice];
    }

    /**
     * Lists the saved connector settings a test depends on; the badge is named by ID only, never by key.
     */
    private static function connectorSettings(LlmConnector $connector): array
    {
        return [
            $connector->getLabel(), $connector->getDriver(), $connector->getUrl(), $connector->getModel(),
            $connector->getProvider(), $connector->getService(), $connector->getApiBadgeId(), $connector->getMaxTokens(),
            $connector->getReasoningModel(), $connector->getEnforceJson(), $connector->getPrefillJson(), $connector->getJsonSchema(),
            $connector->getTemperature(), $connector->getTopP(), $connector->getTopK(), $connector->getMinP(), $connector->getTopA(),
            $connector->getPresencePenalty(), $connector->getFrequencyPenalty(), $connector->getRepetitionPenalty(),
            $connector->getMetadata(),
        ];
    }

    /**
     * Lists the saved vision settings a test depends on. The badge is an id, never a key.
     *
     * @return list<mixed>
     */
    private static function ittConnectorSettings(IttConnector $connector, mixed $label): array
    {
        $saved = $connector->settings();

        return [
            is_string($label) ? $label : null,
            $saved['driver'] ?? null,
            $saved['url'] ?? null,
            $saved['model'] ?? null,
            $saved['badgeId'] ?? null,
        ];
    }

    /**
     * Sends exactly one short chat request through the runtime wrapper and sorts the result into a fixed outcome.
     *
     * The wrapper resolves the key as runtime does and no option from the caller is passed on. Only
     * the token limit is capped and, on OpenRouter, upstream fallbacks are turned off (see
     * openRouterRouting()). The request is not recorded and nothing is logged while the wrapper is
     * built and the request runs. A reply with no text is a failure, unless the provider stopped at the
     * token limit after producing tokens: that passes with advice to raise the limit. A route test drops the reply
     * inside that closure, so it is neither returned nor logged. A dedicated connector test keeps
     * it only long enough to build diagnostic.request and diagnostic.response, which are not logged.
     */
    private function runChatTest(string $routeId, LlmConnector $connector, bool $withDiagnostic = false): array
    {
        $cap = $connector->getReasoningModel() === 1 ? self::MAX_REASONING_TOKENS : self::MAX_TOKENS;
        $saved = $connector->getMaxTokens();
        $request = new LLMRequest(
            messages: [
                ['role' => 'system', 'content' => 'This is a connection test. Reply with the single word OK.'],
                ['role' => 'user', 'content' => 'Connection test.'],
            ],
            stream: false,
            connectTimeout: self::CONNECT_SECONDS,
            readTimeout: self::READ_SECONDS,
            totalTimeout: self::TOTAL_SECONDS,
            maxResponseBytes: self::MAX_RESPONSE_BYTES,
            options: ['max_tokens' => $saved !== null && $saved > 0 ? min($saved, $cap) : $cap] + self::openRouterRouting($connector),
            meta: ['purpose' => 'connector_test', 'omit_payload_logs' => true],
        );

        $started = hrtime(true);
        $httpStatus = null;
        // Dedicated tests only. Holds the key list used for redaction and the parsed reply; never logged.
        $captured = null;
        try {
            // Logging is off for the wrapper and the request: their lines can hold the saved endpoint or provider text.
            // It is back on before any catch below, so only this method's fixed lines are written.
            $answered = Logger::withoutLogging(function () use ($connector, $request, $withDiagnostic, &$captured): string {
                $wrapper = LLMWrapper::fromConnector($connector, $this->transport, recorder: new DatabaseLlmRequestRecorder());
                if ($withDiagnostic) {
                    $captured = ['wrapper' => $wrapper];
                }
                $response = $wrapper->fastRequest($request);
                if ($withDiagnostic) {
                    $captured['response'] = $response;
                }

                if (trim($response->content) !== '') {
                    return 'answered';
                }
                // A reasoning model can spend the whole limit thinking: the provider still worked, but wrote no text.
                $completionTokens = $response->getUsage()['completion_tokens'] ?? null;

                return $response->getFinishReason() === 'length' && is_int($completionTokens) && $completionTokens > 0
                    ? 'limit_reached'
                    : 'empty';
            });
            $result = match ($answered) {
                'answered' => ['outcome' => 'success', 'message' => 'The provider answered the test request.', 'provider_tested' => true],
                'limit_reached' => ['outcome' => 'success', 'provider_tested' => true,
                    'message' => 'The provider answered, but the model used its whole token limit before writing a reply. '
                        . 'Turn on Reasoning Model Fix or raise Max Tokens.'],
                default => ['outcome' => 'failure', 'message' => 'The provider answered without any text.', 'provider_tested' => true],
            };
        } catch (DriverConfigurationException) {
            $result = ['outcome' => 'not_ready', 'message' => 'The connector could not be prepared. Check its shared API key and settings.'];
        } catch (DriverTimeoutException) {
            $result = ['outcome' => 'timeout', 'message' => 'The provider did not answer in time.', 'provider_tested' => true];
        } catch (DriverRequestException $exception) {
            $httpStatus = $exception->getHttpStatus();
            $outcome = match (true) {
                $httpStatus === 408, $httpStatus === 504 => 'timeout',
                $httpStatus !== null && $httpStatus >= 400 && $httpStatus < 500 => 'rejected',
                default => 'failure',
            };
            $result = ['outcome' => $outcome, 'message' => self::requestMessage($httpStatus), 'provider_tested' => true];
        } catch (DriverException) {
            $result = ['outcome' => 'failure', 'message' => 'The provider reply could not be read.', 'provider_tested' => true];
        } catch (Throwable $exception) {
            // Exception text can hold endpoints or provider replies; only its class is logged.
            Logger::log(Logger::ERROR, 'GlobalConnectorTest', ['route' => $routeId, 'error' => $exception::class]);
            $result = ['outcome' => 'failure', 'message' => 'The test could not be completed.'];
        }

        $result['http_status'] = $httpStatus;
        $result['elapsed_ms'] = intdiv(hrtime(true) - $started, 1000000);
        Logger::log(Logger::INFO, 'GlobalConnectorTest', ['route' => $routeId, 'connector_id' => $connector->getId(),
            'outcome' => $result['outcome'], 'http_status' => $httpStatus, 'elapsed_ms' => $result['elapsed_ms']]);
        if ($withDiagnostic) {
            $wrapper = $captured['wrapper'] ?? null;
            $response = is_array($captured) && ($captured['response'] ?? null) instanceof LLMResponse ? $captured['response'] : null;
            $result['diagnostic'] = [
                'request' => self::diagnosticRequest($connector, $request, $wrapper),
                'response' => self::diagnosticResponse($response, $wrapper, $result['elapsed_ms']),
            ];
            $captured = null;
        }

        return $result;
    }

    /**
     * Describes the synthetic chat test: its messages, model, stream flag, capped max tokens and routing.
     *
     * Messages are the request's own. The model and a routing name are returned only when they are
     * short valid UTF-8 and, when the outbound secrets are known, do not still contain one.
     * When those secrets cannot be proved, the model and routing names are left out. Timeouts,
     * the endpoint, headers and sampling metadata are not included.
     *
     * @return array<string, mixed>
     */
    private static function diagnosticRequest(LlmConnector $connector, LLMRequest $request, ?LLMWrapper $wrapper): array
    {
        $messages = [];
        foreach ($request->messages as $message) {
            $messages[] = ['role' => $message['role'], 'content' => $message['content']];
        }
        $diagnostic = [
            'messages' => $messages,
            'model' => null,
            'stream' => $request->stream,
            'max_tokens' => is_int($request->options['max_tokens'] ?? null) ? $request->options['max_tokens'] : self::MAX_TOKENS,
        ];
        if ($wrapper !== null) {
            $diagnostic['model'] = self::exactLabel(trim((string) $connector->getModel()), $wrapper);
            $routing = self::diagnosticRouting($request->options['provider'] ?? null, $wrapper);
            if ($routing !== null) {
                $diagnostic['provider'] = $routing;
            }
        }

        return $diagnostic;
    }

    /**
     * Copies OpenRouter test routing as an order of short names and the fallback flag, or null when it was not set.
     *
     * @return array<string, mixed>|null
     */
    private static function diagnosticRouting(mixed $provider, LLMWrapper $wrapper): ?array
    {
        if (!is_array($provider) || !array_key_exists('allow_fallbacks', $provider)) {
            return null;
        }
        $routing = ['allow_fallbacks' => $provider['allow_fallbacks'] === true];
        $order = [];
        foreach (is_array($provider['order'] ?? null) ? $provider['order'] : [] as $name) {
            if (!is_string($name)) {
                continue;
            }
            $label = self::exactLabel($name, $wrapper);
            if ($label !== null) {
                $order[] = $label;
            }
        }
        if ($order !== []) {
            $routing = ['order' => $order] + $routing;
        }

        return $routing;
    }

    /**
     * Returns bounded completion text and the safe finish, usage and elapsed time, with nothing else from the reply.
     *
     * Text is the parsed completion only. It is omitted when it is blank, not valid UTF-8, or an
     * outbound secret cannot be stripped from it. Finish is a known reason or "unknown", never
     * free text. Usage is the standard numeric counters and boolean flags. The envelope's id,
     * model, reasoning, metadata and raw body are not copied.
     *
     * @return array{text: string|null, finish: string|null, usage: array<string, mixed>|null, elapsed_ms: int, truncated: bool}
     */
    private static function diagnosticResponse(?LLMResponse $response, ?LLMWrapper $wrapper, int $elapsedMs): array
    {
        $text = null;
        $truncated = false;
        if ($response !== null && $wrapper !== null && trim($response->content) !== '') {
            $redacted = $wrapper->redactConnectorTestText($response->content);
            if (is_string($redacted) && preg_match('//u', $redacted) === 1) {
                if (strlen($redacted) > self::DIAGNOSTIC_TEXT_BYTES) {
                    $truncated = true;
                    $redacted = self::cutUtf8($redacted, self::DIAGNOSTIC_TEXT_BYTES);
                }
                if (is_string($redacted)) {
                    $text = $redacted;
                }
            }
        }

        return [
            'text' => $text,
            'finish' => $response === null ? null : self::diagnosticFinish($response),
            'usage' => $response === null ? null : self::diagnosticUsage($response),
            'elapsed_ms' => $elapsedMs,
            'truncated' => $truncated,
        ];
    }

    /**
     * Returns a known finish reason, "unknown" for any other text, or null when the reply has none.
     */
    private static function diagnosticFinish(LLMResponse $response): ?string
    {
        $envelope = $response->envelope;
        $reason = PrivateReplyAudit::finishReason($envelope['finish_reason'] ?? null);
        if ($reason === null && is_array($envelope['choices'][0] ?? null)) {
            $reason = PrivateReplyAudit::finishReason($envelope['choices'][0]['finish_reason'] ?? null);
        }

        return $reason;
    }

    /**
     * Returns standard usage counters only, or null when none remain or a value is not a scalar.
     *
     * @return array<string, mixed>|null
     */
    private static function diagnosticUsage(LLMResponse $response): ?array
    {
        $usage = $response->getUsage();
        $kept = PrivateReplyAudit::usage($usage === [] ? null : $usage);

        return self::scalarTree($kept);
    }

    /**
     * Keeps a tree of integers, finite floats and booleans, or null when a value is anything else.
     *
     * @param array<mixed>|null $values
     * @return array<string, mixed>|null
     */
    private static function scalarTree(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }
        $clean = [];
        foreach ($values as $key => $value) {
            if (!is_string($key)) {
                return null;
            }
            if (is_array($value)) {
                $nested = self::scalarTree($value);
                if ($nested === null) {
                    return null;
                }
                $clean[$key] = $nested;
                continue;
            }
            if (is_int($value) || is_bool($value) || (is_float($value) && is_finite($value))) {
                $clean[$key] = $value;
                continue;
            }

            return null;
        }

        return $clean === [] ? null : $clean;
    }

    /**
     * Returns a short valid UTF-8 label with outbound secrets removed, or null when it cannot be shown exactly.
     *
     */
    private static function exactLabel(string $label, LLMWrapper $wrapper): ?string
    {
        $label = trim($label);
        if ($label === '') {
            return null;
        }
        return strlen($label) <= self::DIAGNOSTIC_LABEL_BYTES && $wrapper->redactConnectorTestText($label) === $label
            ? $label
            : null;
    }

    /**
     * Returns a valid UTF-8 prefix of at most $maxBytes, or null when nothing valid remains.
     */
    private static function cutUtf8(string $text, int $maxBytes): ?string
    {
        if (preg_match('//u', $text) !== 1) {
            return null;
        }
        if (strlen($text) <= $maxBytes) {
            return $text;
        }
        $slice = substr($text, 0, $maxBytes);
        while ($slice !== '' && preg_match('//u', $slice) !== 1) {
            $slice = substr($slice, 0, -1);
        }

        return $slice === '' ? null : $slice;
    }

    /**
     * Keeps an OpenRouter test to one upstream attempt.
     *
     * The OpenRouter driver sends a saved provider as the provider order; that order is kept, and
     * without it OpenRouter still chooses the upstream provider itself. In both cases
     * allow_fallbacks is false, so a failing upstream is reported instead of hidden by another one.
     * A request option replaces the driver's own "provider" value, which is why the order is repeated
     * here. An OpenAI-compatible connector aimed at OpenRouter gets no order, as at runtime.
     *
     * @return array<string, mixed>
     */
    private static function openRouterRouting(LlmConnector $connector): array
    {
        $driver = strtolower(trim((string) $connector->getDriver()));
        $host = strtolower((string) parse_url(trim((string) $connector->getUrl()), PHP_URL_HOST));
        if ($driver !== 'openrouterjson' && $host !== 'openrouter.ai') {
            return [];
        }
        $provider = $driver === 'openrouterjson' ? trim((string) $connector->getProvider()) : '';

        return ['provider' => ($provider === '' ? [] : ['order' => [$provider]]) + ['allow_fallbacks' => false]];
    }

    /**
     * Gives a fixed explanation for a failed request, chosen only by its HTTP status.
     */
    private static function requestMessage(?int $httpStatus): string
    {
        return match (true) {
            $httpStatus === 401, $httpStatus === 403 => 'The provider refused the API key.',
            $httpStatus === 404 => 'The provider did not find this endpoint or model.',
            $httpStatus === 408, $httpStatus === 504 => 'The provider did not answer in time.',
            $httpStatus === 429 => 'The provider is rate limiting or out of credit.',
            $httpStatus !== null && $httpStatus >= 400 && $httpStatus < 500 => 'The provider rejected the test request.',
            $httpStatus !== null && $httpStatus >= 500 => 'The provider reported a server error.',
            default => 'The provider could not be reached or sent no usable reply.',
        };
    }

    /**
     * Describes the checked-in sample with the saved vision connector and returns a fixed outcome.
     *
     * The image is not chosen by the request. The call is SceneDescription::describe(), so the
     * runtime instruction, size, time and reply bounds stay there. Logging is off while it runs.
     * The description is returned only on success and is never logged. A held runtime vision lock
     * is not waited on; background vision keeps its own lock and is not taken here.
     *
     * @return array<string, mixed>
     */
    private function runVisionTest(string $routeId, IttConnector $connector, int $connectorId): array
    {
        $started = hrtime(true);
        try {
            $jpeg = $this->readVisionSample();
            $result = $jpeg === null
                ? ['outcome' => 'failure', 'message' => 'The vision test image is not available.']
                : $this->requestVisionDescription($connector, $jpeg);
        } catch (EditError $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // Exception text can hold endpoints or provider replies; only its class is logged.
            Logger::log(Logger::ERROR, 'GlobalConnectorTest', ['route' => $routeId, 'error' => $exception::class]);
            $result = ['outcome' => 'failure', 'message' => 'The test could not be completed.'];
        }

        $result['http_status'] = null;
        $result['elapsed_ms'] = intdiv(hrtime(true) - $started, 1000000);
        Logger::log(Logger::INFO, 'GlobalConnectorTest', ['route' => $routeId, 'connector_id' => $connectorId,
            'outcome' => $result['outcome'], 'http_status' => null, 'elapsed_ms' => $result['elapsed_ms']]);
        return $result;
    }

    /**
     * Reads the installation's vision sample, or null when it is missing or not a bounded JPEG.
     *
     * The path is fixed. A link is refused so the sample cannot be pointed at another file.
     */
    private function readVisionSample(): ?string
    {
        $path = dirname(__DIR__, 3) . '/ui/assets/itt-test-sample.jpg';
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $size = filesize($path);
        if (!is_int($size) || $size < 1 || $size > SceneDescription::MAX_IMAGE_BYTES) {
            return null;
        }
        $jpeg = @file_get_contents($path);
        if (!is_string($jpeg) || strlen($jpeg) !== $size) {
            return null;
        }
        try {
            SceneDescription::validateImage($jpeg);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $jpeg;
    }

    /**
     * Holds the key-press vision lock (cache/itt.lock) without waiting, then describes the sample.
     *
     * The same file and non-blocking exclusive lock as the runtime vision route. Busy means
     * no image is sent. A lock that cannot be opened or taken is unavailable. Provider
     * configuration and request failures stay fixed messages; their details are not returned.
     *
     * @return array<string, mixed>
     */
    private function requestVisionDescription(IttConnector $connector, string $jpeg): array
    {
        $lockFile = dirname(__DIR__, 3) . '/cache/itt.lock';
        $lock = @fopen($lockFile, 'c');
        if ($lock === false && is_file($lockFile)) {
            $lock = @fopen($lockFile, 'r');
        }
        if ($lock === false) {
            throw EditError::unavailable('The vision test lock could not be used.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB, $heldElsewhere)) {
                if ($heldElsewhere === 1) {
                    return ['outcome' => 'not_ready', 'message' => 'Vision is in use. Try again when it finishes.'];
                }
                throw EditError::unavailable('The vision test lock could not be used.');
            }
            try {
                // Logging is off for the request: configuration and the provider can reveal an endpoint or the reply.
                $description = Logger::withoutLogging(
                    static fn (): string => SceneDescription::describe($connector, $jpeg)
                );
            } catch (InvalidArgumentException) {
                return ['outcome' => 'not_ready', 'message' => 'The connector could not be prepared. Check its shared API key and settings.'];
            } catch (RuntimeException | JsonException) {
                return ['outcome' => 'failure', 'message' => 'The provider could not describe the test image.', 'provider_tested' => true];
            }
            $description = trim($description);
            if (!self::boundedVisionText($description)) {
                return ['outcome' => 'failure', 'message' => 'The provider could not describe the test image.', 'provider_tested' => true];
            }

            return ['outcome' => 'success', 'message' => 'The provider described the test image.',
                'text' => $description, 'provider_tested' => true];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Accepts only a short UTF-8 description within the vision runtime's text bound.
     */
    private static function boundedVisionText(string $description): bool
    {
        return $description !== ''
            && strlen($description) <= SceneDescription::MAX_TEXT_BYTES
            && preg_match('//u', $description) === 1;
    }
}
