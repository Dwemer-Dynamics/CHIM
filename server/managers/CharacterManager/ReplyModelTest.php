<?php

/** Tests the global NPC reply routes without choosing an NPC or advancing a conversation. */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\Entities\System\LlmConnector;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\Exception\DriverRequestException;
use Chim\Drivers\Llm\Exception\DriverTimeoutException;
use Chim\Drivers\Llm\Http\CurlConnection;
use Chim\Drivers\Llm\Http\HttpConnectionInterface;
use Chim\Drivers\Llm\Http\HttpRequest;
use Chim\Drivers\Llm\Http\HttpTransportInterface;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\ModelSlot;
use Chim\Drivers\Llm\Logging\NullLlmRequestRecorder;
use Chim\Lib\Logger;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\DecisionManager\SceneClassifier;
use Fiber;
use Throwable;

final class ReplyModelTest implements HttpTransportInterface
{
    private const SECONDS = 8;
    private const BYTES = 65536;

    /** Group shared assignments before sending. Keep a wrong-kind assignment separate from a valid one. */
    private static function routes(): array
    {
        $config = new ConfigManager();
        $routes = [];
        $add = static function (string $role, ?int $id, bool $decision = false, ?string $skip = null) use (&$routes): void {
            $key = $skip !== null || !$id ? $role : ($decision ? 'decision' : 'chat') . $id;
            $routes[$key] ??= ['roles' => [], 'id' => $id, 'decision' => $decision, 'skip' => $skip];
            $routes[$key]['roles'][] = $role;
        };

        $mode = NpcDialogueModel::storedMode();
        $rotate = $mode === NpcDialogueModel::ROTATE;
        $primary = NpcDialogueModel::connectorFor(null, $rotate ? NpcDialogueModel::STANDARD : $mode);
        $add('Dialogue', $primary['connector_id']);
        if ($rotate) {
            $enabled = $config->isOn(ConfigManager::DIALOGUE_CONNECTOR_ROTATE);
            foreach (NpcDialogueModel::modes() as $key => $slot) {
                if ($key !== NpcDialogueModel::STANDARD) {
                    $add('Rotate · ' . $slot['name'], $slot['connector_id'], false,
                        $enabled && $slot['in_rotation'] ? null : 'Outside the active rotation.');
                }
            }
        }
        $backup = ConfigManager::connectorIdOf($config->get(ConfigManager::DIALOGUE_FALLBACK_CONNECTOR_ID));
        $add('Backup', $backup, false, !$rotate && $backup && $backup === $primary['connector_id']
            ? 'Same as Dialogue. Choose a different backup.' : null);
        if (!$config->isOn(ConfigManager::DECISIONS_ENABLED)) {
            $add('Decisions', null, true, 'Decisions are off, including actions, scenes, turns and lore.');
            return $routes;
        }

        // An inherited Small assignment uses the chat protocol, including for per-role probes.
        $small = $config->decisionChatId();
        $decision = static function (string $role, ?int $id, ?string $skip = null) use ($add, $small): void {
            $add($role, $id, $id !== $small, $skip);
        };
        $decision('Decisions', $config->decisionConnectorId());
        [$action, $chat] = ActionResolver::decisionConnectors($config);
        if ($action !== null) {
            $add('Actions', $action, true);
        }
        $add($action === null ? 'Actions' : 'Action backup', $chat);
        $decision('Scene', SceneClassifier::laneFor($config)['connector_id'] ?? null,
            $config->isOn(ConfigManager::SCENE_CLASSIFIER_ENABLED) ? null : 'Scene classification is off.');
        $turns = $config->isOn('conversations.enabled') && ConfigManager::isDecisionTurnPolicy($config->get('conversations.next_speaker'));
        $decision('Next speaker', $config->decisionConnectorId(ConfigManager::TURN_CONNECTOR),
            $turns ? null : 'Decision speaker selection is off.');
        $decision('Lore', $config->decisionConnectorId(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID),
            $config->isOn(ConfigManager::OGHMA_ENABLED) ? null : 'Oghma is off.');

        return $routes;
    }

    /** Yield during network waits so both synchronous drivers can use their normal validation and parsers. */
    public function open(HttpRequest $request): HttpConnectionInterface
    {
        $connection = CurlConnection::start(new HttpRequest(
            $request->url, $request->getHeaders(), $request->body, min(3, $request->connectTimeout),
            $request->totalTimeout, $request->maxResponseBytes, sendBeforeReturning: false,
        ));
        while (!$connection->poll()) {
            Fiber::suspend();
        }

        return $connection;
    }

    /** Advance each probe once per round. Only fixed diagnostics leave the driver layer. */
    public static function run(): array
    {
        $routes = self::routes();
        $connectors = LlmConnector::findByIds(array_column($routes, 'id'));
        $results = $pending = $started = [];
        foreach ($routes as $key => $route) {
            $id = $route['id'];
            $connector = $connectors[$id] ?? null;
            $results[$key] = [
                'roles' => $route['roles'],
                'name' => $connector?->getLabel() ?: ($id ? "Connector #{$id}" : ''),
                'model' => $connector?->getModel() ?? '',
            ];
            if ($route['skip'] !== null || !$connector) {
                $results[$key] += ['status' => 'skip', 'message' => $route['skip']
                    ?? ($id ? 'Connector missing. Choose another.' : 'No usable connector assigned.')];
                continue;
            }
            $pending[$key] = new Fiber(static function () use ($connector, $id, $route): void {
                $transport = new self();
                if ($route['decision']) {
                    LLMWrapper::forDecisionConnector($connector, $transport)->choose(
                        '{}', 'Choose yes.', ['yes' => 'Yes', 'no' => 'No'], self::SECONDS, self::BYTES, record: false
                    );
                    return;
                }
                $limit = $connector->getReasoningModel() ? 64 : 8;
                $saved = $connector->getMaxTokens();
                $answer = LLMWrapper::forDialogue($id, new NullLlmRequestRecorder(), $transport)->fastRequest(new LLMRequest(
                    messages: [['role' => 'user', 'content' => 'Reply OK.']],
                    stream: false, totalTimeout: self::SECONDS, maxResponseBytes: self::BYTES,
                    options: ['max_tokens' => $saved > 0 ? min($saved, $limit) : $limit],
                    meta: ['purpose' => 'connector_test', 'omit_payload_logs' => true],
                ));
                if (trim($answer->content) === '') {
                    throw new DriverRequestException('Empty reply.');
                }
            });
        }

        while ($pending) {
            foreach ($pending as $key => $probe) {
                // Probe each saved connector, but let a sibling using its model finish first.
                if (!$probe->isStarted() && ModelSlot::inUseHere($connectors[$routes[$key]['id']])) {
                    continue;
                }
                $started[$key] ??= hrtime(true);
                try {
                    Logger::withoutLogging(static fn () => $probe->isStarted() ? $probe->resume() : $probe->start());
                    if (!$probe->isTerminated()) {
                        continue;
                    }
                    $results[$key]['status'] = 'pass';
                } catch (Throwable $error) {
                    $http = $error instanceof DriverRequestException ? $error->getHttpStatus() : null;
                    Logger::log(Logger::ERROR, 'ReplyModelTest', [
                        'connector_id' => $routes[$key]['id'], 'error' => $error::class, 'http' => $http,
                    ]);
                    $invalid = $error instanceof DriverConfigurationException;
                    $results[$key]['status'] = $invalid ? 'skip' : 'fail';
                    $results[$key]['message'] = match (true) {
                        $invalid && preg_match('/API (key|badge)|global key/i', $error->getMessage()) =>
                            'Missing or unusable API key. Check the assigned key.',
                        $invalid => 'Invalid setup. Check the driver, model and URL.',
                        $error instanceof DriverTimeoutException => 'Timed out. Check provider availability.',
                        $http === 401, $http === 403 => 'Access denied. Check the API key.',
                        $http === 402, $http === 429 => 'Check credits or retry after the rate limit resets.',
                        $http === 404 => 'Not found. Check the model and URL.',
                        default => 'No usable reply. Check the model and provider status.',
                    };
                }
                if ($results[$key]['status'] !== 'skip') {
                    $results[$key]['ms'] = (int) round((hrtime(true) - $started[$key]) / 1e6);
                }
                unset($pending[$key]);
            }
            if ($pending) {
                usleep(5000);
            }
        }

        return [
            'results' => array_values($results),
            'dialogue_ready' => reset($results)['status'] === 'pass',
        ];
    }
}
