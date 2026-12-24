<?php

/**
 * Returns the current application or database health status. The base route also names the
 * running server build and its plugin protocol (lib/ServerBuild.php).
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\ReleaseDatabase;
use Chim\Drivers\Llm\Exception\DriverException;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Managers\CharacterManager\NpcDialogueModel;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Logging\DatabaseLlmRequestRecorder;
use Chim\Drivers\Llm\ResponseParser;
use Chim\Core\Entities\System\Npc;
use Chim\Lib\DiagnosticEvents;
use Chim\Lib\ServerBuild;
use Chim\Managers\PluginManager\Api\PluginApi;
use Chim\Managers\PluginManager\PluginManager;
use Chim\Managers\PluginManager\PluginRegistry;
use Chim\Managers\PluginManager\PluginSchemas;

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$requestPath = is_string($requestPath) ? $requestPath : '/';
$isDatabaseHealthCheck = str_ends_with(rtrim($requestPath, '/'), '/api/v1/health/db');
$isInternalHealthCheck = str_ends_with(rtrim($requestPath, '/'), '/api/v1/health/internal');
$isApiKeysHealthCheck = str_ends_with(rtrim($requestPath, '/'), '/api/v1/health/api-keys-configured');
$isNpcsHealthCheck = str_ends_with(rtrim($requestPath, '/'), '/api/v1/health/npcs-available');
$isLlmHealthCheck = str_ends_with(rtrim($requestPath, '/'), '/api/v1/health/llm');

if (
    !$isDatabaseHealthCheck
    && !$isInternalHealthCheck
    && !$isApiKeysHealthCheck
    && !$isNpcsHealthCheck
    && !$isLlmHealthCheck
) {
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    // The plugin reads the build and protocol fields; "status" stays first for older readers.
    // Every known plugin, from the compiled registry, so health still opens no database.
    $knownPlugins = PluginRegistry::load(PluginManager::createDefault()->registryFile())->known();
    $health = ['status' => 'ok'] + ServerBuild::healthFields() + ['plugins' => (object) $knownPlugins]
        // The plugin API the game half can rely on.
        + ['plugin_api' => ['version' => PluginApi::VERSION, 'capabilities' => PluginApi::CAPABILITIES]];
    DiagnosticEvents::startup(DiagnosticEvents::ROLE_HTTP);
    echo json_encode($health, JSON_THROW_ON_ERROR);
    return;
}

if ($isInternalHealthCheck) {
    try {
        $applicationConfig = require __DIR__ . '/../../config/config.inc.php';
        $internalApiUrl = $applicationConfig['internal_api'] ?? '';
        if (!is_string($internalApiUrl)) {
            throw new InvalidArgumentException('Internal API URL must be a string.');
        }

        $internalApi = parse_url(rtrim($internalApiUrl, '/'));
        if (
            !is_array($internalApi)
            || ($internalApi['scheme'] ?? '') !== 'http'
            || !isset($internalApi['host'])
        ) {
            throw new InvalidArgumentException('Internal API URL must be an HTTP URL with a host.');
        }

        $host = $internalApi['host'];
        $port = $internalApi['port'] ?? 80;
        $errorNumber = 0;
        $errorMessage = '';
        $socket = stream_socket_client(
            "tcp://{$host}:{$port}",
            $errorNumber,
            $errorMessage,
            2,
            STREAM_CLIENT_CONNECT
        );
        if (!is_resource($socket)) {
            throw new RuntimeException(
                "Unable to connect to the internal API: {$errorMessage} ({$errorNumber})"
            );
        }

        stream_set_timeout($socket, 2);
        $request = "GET /health HTTP/1.1\r\n"
            . "Host: {$host}\r\n"
            . "Connection: close\r\n\r\n";
        if (fwrite($socket, $request) === false) {
            fclose($socket);
            throw new RuntimeException('Unable to send the internal health request.');
        }
        $response = stream_get_contents($socket);
        fclose($socket);

        $statusLine = strtok($response, "\r\n");
        if (!is_string($statusLine) || preg_match('/^HTTP\/1\.[01] 200(?:\s|$)/', $statusLine) !== 1) {
            throw new RuntimeException('The internal API returned an unsuccessful response.');
        }

        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status' => 'ok', 'internal' => 'ok'], JSON_THROW_ON_ERROR);
    } catch (InvalidArgumentException|RuntimeException $exception) {
        \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'HealthApi', 'Internal API health check failed: ' . $exception->getMessage());
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            ['status' => 'error', 'internal' => 'unavailable'],
            JSON_THROW_ON_ERROR
        );
    }

    return;
}

if ($isLlmHealthCheck) {
    $selection = [];
    try {
        require_once __DIR__ . '/../../vendor/autoload.php';

        Database::boot();

        $responseParser = new class extends ResponseParser {
            public function getFieldDefinitions(): array
            {
                return [
                    'answer' => \Chim\Drivers\Llm\Response\FieldDefinition::requiredString(
                        'Answer to the health-check question.'
                    ),
                    'confidance' => new \Chim\Drivers\Llm\Response\FieldDefinition(
                        'number',
                        true,
                        'Confidence in the answer, from 0 to 1.'
                    ),
                ];
            }

            public function getSchemaName(): string
            {
                return 'llm_health_response';
            }
        };

        $request = new LLMRequest(
            messages: [
                [
                    'role' => 'system',
                    'content' => 'Answer only with the requested JSON object. '
                        . 'The confidence must be a number between 0 and 1.',
                ],
                [
                    'role' => 'user',
                    'content' => 'Who is the Jarl of Whiterun at the beginning of Skyrim? '
                        . 'Return answer and confidance.',
                ],
            ],
            stream: false,
            jsonMode: true,
            jsonSchema: $responseParser->getJsonSchema(),
            responseParser: $responseParser,
        );

        // Report the saved mode. Probe the concrete mode, so Rotate calls Standard.
        $storedMode = NpcDialogueModel::storedMode();
        $concreteMode = $storedMode === NpcDialogueModel::ROTATE ? NpcDialogueModel::STANDARD : $storedMode;
        $selection = ['mode' => $storedMode] + NpcDialogueModel::connectorFor(null, $concreteMode);
        // LLMWrapper journals this connector's recovery or failure itself, keyed by connector.
        $response = LLMWrapper::forDialogue($selection['connector_id'], new DatabaseLlmRequestRecorder())->fastRequest($request);

        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            [
                'status' => 'ok',
                'llm' => 'ok',
                'connector_id' => $selection['connector_id'],
                'source' => $selection['source'],
                'mode' => $storedMode,
                'effective_mode' => $selection['effective_mode'],
                'answer' => $response->getField('answer'),
                'confidance' => $response->getField('confidance'),
            ],
            JSON_THROW_ON_ERROR
        );
    } catch (PDOException|InvalidArgumentException|LogicException|RuntimeException $exception) {
        \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'HealthApi', 'LLM health check failed: ' . $exception->getMessage());
        // A driver failure was already journaled by LLMWrapper with its connector; only failures before it are recorded here.
        if (!$exception instanceof DriverException) {
            DiagnosticEvents::failure(match (true) {
                $exception instanceof PDOException => DiagnosticEvents::DB_UNAVAILABLE,
                $exception instanceof InvalidArgumentException,
                $exception instanceof LogicException => DiagnosticEvents::LLM_CONFIG,
                default => DiagnosticEvents::LLM_PROVIDER,
            });
        }
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            ['status' => 'error', 'llm' => 'unavailable'] + $selection,
            JSON_THROW_ON_ERROR
        );
    }

    return;
}

if ($isNpcsHealthCheck) {
    try {
        require_once __DIR__ . '/../../vendor/autoload.php';

        Database::boot();
        $count = Npc::countAvailable();

        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            ['status' => 'ok', 'npcs_available' => $count],
            JSON_THROW_ON_ERROR
        );
    } catch (PDOException|InvalidArgumentException|LogicException|RuntimeException $exception) {
        \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'HealthApi', 'NPC health check failed: ' . $exception->getMessage());
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            ['status' => 'error', 'npcs_available' => null],
            JSON_THROW_ON_ERROR
        );
    }

    return;
}

if ($isApiKeysHealthCheck) {
    try {
        require_once __DIR__ . '/../../vendor/autoload.php';

        Database::boot();
        $count = \Chim\Core\Entities\System\ApiBadge::countApiKeys();

        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            ['status' => 'ok', 'api_keys_configured' => $count],
            JSON_THROW_ON_ERROR
        );
    } catch (PDOException|InvalidArgumentException|LogicException|RuntimeException $exception) {
        \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'HealthApi', 'API key health check failed: ' . $exception->getMessage());
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            ['status' => 'error', 'api_keys_configured' => null],
            JSON_THROW_ON_ERROR
        );
    }

    return;
}

try {
    require_once __DIR__ . '/../../vendor/autoload.php';
    Database::boot();
    ReleaseDatabase::verify(Database::getEntityManager()->getConnection());
    DiagnosticEvents::recover(DiagnosticEvents::DB_RECOVERED);

    $health = ['status' => 'ok', 'database' => 'ok'];
    try {
        // Whether plugin SQL runs as the limited chim_plugins role; a failed check leaves the field out.
        $health['plugin_database_guard'] = PluginSchemas::status();
        // Set when the configured game is not served and chim runs as Skyrim instead.
        $gameProblem = \Chim\Lib\GameProfile::problem();
        if ($gameProblem !== null) {
            $health['game_problem'] = $gameProblem;
        }
    } catch (Throwable $exception) {
        \Chim\Lib\Logger::log(\Chim\Lib\Logger::WARN, 'HealthApi', 'Plugin database guard check failed: ' . $exception->getMessage());
    }

    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($health, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'HealthApi', 'Database health check failed: ' . $exception->getMessage());
    DiagnosticEvents::failure(DiagnosticEvents::DB_UNAVAILABLE);
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(
        ['status' => 'error', 'database' => 'unavailable'],
        JSON_THROW_ON_ERROR
    );
}