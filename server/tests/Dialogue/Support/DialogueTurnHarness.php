<?php

/**
 * Drives one whole player-to-NPC dialogue turn through the real API, with no network, game or provider.
 *
 * The turn runs api/index.php in its own PHP process (turn-runner.php) on a PostgreSQL test schema seeded with one
 * playthrough, one NPC and its connectors. Every service the turn calls (the dialogue model, decision model, the voice
 * provider, MiniMe, notify-server and the game's /rpc reads) is a local fake server (fake-world.php) that answers from
 * a scenario and logs each call with its timing. The real cURL code of the server makes those calls, so a change in
 * how they are made (in parallel, earlier, later) shows in the timings. run() returns what the turn did, in order:
 * the exact LLM request body, each call, and the queued messages. snapshot() keeps only what must not change when a
 * change is only meant to make the turn faster; record() writes it to CHIM_TURN_SNAPSHOT_DIR, so the same scenario
 * run on a base and a branch tree can be compared with diff.
 *
 * The turn needs a config/config.inc.php, which the harness writes for its run and removes afterwards; it refuses
 * to run in a tree that already has one (a real installation). See tests/README.md.
 */
declare(strict_types=1);

namespace Chim\Tests\Dialogue\Support;

use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use PHPUnit\Framework\Assert;
use RuntimeException;

final class DialogueTurnHarness
{
    public const PLAYTHROUGH = '6a0f5b8e-2c4d-4e1f-9a3b-7d8c1e2f3a4b';
    public const SESSION = '1b2c3d4e-5f60-4718-8293-a4b5c6d7e8f9';
    public const NPC_NAME = 'Lydia';
    public const NPC_RID = '000A2C94';
    public const VOICE = 'en_US-test-low';
    public const LLM_CONNECTOR = 901;
    public const DECISION_CONNECTOR = 902;
    public const TTS_CONNECTOR = 903;
    // Names the folder record() writes snapshots and timings to; unset, record() writes nothing.
    public const SNAPSHOT_VARIABLE = 'CHIM_TURN_SNAPSHOT_DIR';

    private const ROOT = __DIR__ . '/../../..';
    private const CONFIG = self::ROOT . '/config/config.inc.php';
    // No turn may run longer than this; the fake services answer in milliseconds.
    private const TURN_TIMEOUT_SECONDS = 60;

    /** @var resource */
    private $server;
    private readonly string $schemaName;
    private int $turns = 0;

    /**
     * Keeps the seeded schema and the running fake services; use start().
     *
     * @param resource $server
     */
    private function __construct(
        public readonly PostgresTestSchema $schema,
        $server,
        private readonly string $directory,
        private readonly string $baseUrl
    ) {
        $this->server = $server;
        $this->schemaName = (string) $schema->connection->fetchOne('SELECT current_schema()');
    }

    /**
     * Creates and seeds the test schema, writes the run's config and starts the fake services.
     *
     * Skips the running test without a test database (PostgresTestSchema) or when this tree has its own config.
     */
    public static function start(): self
    {
        if (is_file(self::CONFIG)) {
            Assert::markTestSkipped('config/config.inc.php exists here. The dialogue turn harness writes its own; run it in a test copy of the tree (tests/README.md).');
        }
        $schema = PostgresTestSchema::create();
        $directory = sys_get_temp_dir() . '/chim-turn-' . bin2hex(random_bytes(4));
        mkdir($directory, 0700);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($probe, false);
        fclose($probe);
        // Several workers, so calls a turn makes at the same time are also answered at the same time.
        $server = proc_open(
            [PHP_BINARY, '-d', 'output_buffering=0', '-S', $address, __DIR__ . '/fake-world.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $directory . '/server.err', 'w']],
            $pipes,
            null,
            self::environment($directory, (string) $schema->connection->fetchOne('SELECT current_schema()'))
                + ['PHP_CLI_SERVER_WORKERS' => '8']
        );
        $harness = new self($schema, $server, $directory, "http://{$address}");
        $harness->waitForServer($address);
        file_put_contents(self::CONFIG, self::configFile("http://{$address}"));
        $harness->seed();

        return $harness;
    }

    /**
     * Changes one setting before the next turn, as the UI would.
     */
    public function setting(string $key, mixed $value): void
    {
        (new ConfigManager())->set($key, $value);
    }

    /**
     * Runs one turn of the scenario and returns what it did.
     *
     * The scenario gives the model's reply pieces ("llm": list of {text, delay_ms?, sql?}; sql runs on the test
     * schema once its piece is sent) and may set "tts_status", "tts_delay_ms",
     * "minime_delay_ms", "rpc" (game read results by method), "rpc_delay_ms" and "decision" (choices by question key). $request is merged into the game's body.
     *
     * @param array<string, mixed> $scenario
     * @param array<string, mixed> $request
     * @return array{answer: string, request_id: string, llm_bodies: list<string>, calls: list<array<string, mixed>>, messages: list<array<string, mixed>>, log: string}
     */
    public function run(array $scenario, array $request = []): array
    {
        $this->turns++;
        file_put_contents($this->directory . '/scenario.json', json_encode($scenario, JSON_THROW_ON_ERROR));
        @unlink($this->directory . '/calls.jsonl');
        $body = array_replace_recursive($this->requestBody(), $request);
        $lastMessage = (int) $this->schema->connection->fetchOne('SELECT COALESCE(MAX(id), 0) FROM core_message_queue');
        $epochWall = microtime(true);
        file_put_contents($this->directory . '/epoch', (string) hrtime(true));

        $turn = proc_open(
            ['timeout', (string) self::TURN_TIMEOUT_SECONDS, PHP_BINARY, __DIR__ . '/turn-runner.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            self::ROOT,
            self::environment($this->directory, $this->schemaName) + ['CHIM_TURN_BODY' => json_encode($body, JSON_THROW_ON_ERROR)]
        );
        $answer = (string) stream_get_contents($pipes[1]);
        $log = (string) stream_get_contents($pipes[2]);
        $exit = proc_close($turn);
        if ($exit !== 0) {
            throw new RuntimeException("The turn process ended with {$exit}: {$log}");
        }

        $calls = $this->calls();
        $messages = $this->messages($lastMessage, $epochWall);
        // A later scenario with the same line must call the voice provider again, not find it cached.
        foreach ($messages as $message) {
            if (is_string($message['audio_file']) && preg_match('/\A[0-9a-f]{64}\.wav\z/', $message['audio_file']) === 1) {
                @unlink(AudioCache::getDefaultDirectory() . '/' . $message['audio_file']);
            }
        }

        return [
            'answer' => $answer,
            'request_id' => $body['request_id'],
            'llm_bodies' => array_values(array_map(
                static fn (array $call): string => $call['body'],
                array_filter($calls, static fn (array $call): bool => str_starts_with($call['path'], '/llm'))
            )),
            'calls' => $calls,
            'messages' => $messages,
            'log' => $log,
        ];
    }

    /**
     * Returns the parts of a turn that a change made only for speed must leave as they are.
     *
     * Kept: each LLM request body exactly as sent; which services were called (not when, nor in which order); what
     * the voice provider was asked to say (text and voice, sorted); and each queued message's type, status, kind,
     * text, speaker, listener, line position, whether it has audio, and an action's payload. Dropped: ids, times and
     * the published audio file names, which differ on every run.
     *
     * @param array<string, mixed> $turn A result of run().
     * @return array<string, mixed>
     */
    public static function snapshot(array $turn): array
    {
        $paths = array_values(array_unique(array_map(static fn (array $call): string => $call['path'], $turn['calls'])));
        sort($paths);
        $voiced = array_values(array_map(
            static fn (array $call): string => $call['body'],
            array_filter($turn['calls'], static fn (array $call): bool => str_starts_with($call['path'], '/tts'))
        ));
        sort($voiced);

        return [
            'llm_bodies' => $turn['llm_bodies'],
            'services' => $paths,
            'voiced' => $voiced,
            'messages' => array_map(static function (array $message): array {
                $message['audio_file'] = is_string($message['audio_file']) ? $message['audio_file'] !== '' : null;
                unset($message['completed_ms']);

                return $message;
            }, $turn['messages']),
        ];
    }

    /**
     * Returns when each call ran and when each message was ready, in ms from the turn's start, to measure a change.
     *
     * @param array<string, mixed> $turn A result of run().
     * @return array{calls: list<array{path: string, start_ms: float, end_ms: float}>, messages: list<array{kind: mixed, text: mixed, completed_ms: mixed}>}
     */
    public static function timings(array $turn): array
    {
        return [
            'calls' => array_map(
                static fn (array $call): array => ['path' => $call['path'], 'start_ms' => $call['start_ms'], 'end_ms' => $call['end_ms']],
                $turn['calls']
            ),
            'messages' => array_map(
                static fn (array $message): array => ['kind' => $message['kind'], 'text' => $message['text'], 'completed_ms' => $message['completed_ms']],
                $turn['messages']
            ),
        ];
    }

    /**
     * Writes the turn's snapshot to <name>.json and its timings to <name>.timings.json in CHIM_TURN_SNAPSHOT_DIR.
     *
     * Runs of the same scenarios on two trees can then be compared with diff on the .json files.
     *
     * @param array<string, mixed> $turn A result of run().
     */
    public static function record(string $name, array $turn): void
    {
        $directory = getenv(self::SNAPSHOT_VARIABLE);
        if (!is_string($directory) || $directory === '') {
            return;
        }
        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        $flags = JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        file_put_contents("{$directory}/{$name}.json", json_encode(self::snapshot($turn), $flags) . "\n");
        file_put_contents("{$directory}/{$name}.timings.json", json_encode(self::timings($turn), $flags) . "\n");
    }

    /**
     * Stops the fake services, removes the run's config and files, and drops the schema.
     */
    public function close(): void
    {
        @unlink(self::CONFIG);
        proc_terminate($this->server);
        proc_close($this->server);
        foreach (glob($this->directory . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($this->directory);
        $this->schema->drop();
    }

    /**
     * Seeds the active playthrough, the NPC and its voice, the connectors, and the settings every turn uses.
     *
     * Decision answers the scene classifier, the Oghma topic router and the two-step action resolver, so each of those
     * calls is made when its turn qualifies. Player speech stays off until a test turns it on.
     */
    private function seed(): void
    {
        $connection = $this->schema->connection;
        $this->schema->importOghmaCatalog();
        (new LoadOrderSynchronizer())->synchronize([['name' => 'Skyrim.esm', 'compile_index' => 0]], new DateTimeImmutable('2026-11-24 18:00:00'));
        Playthrough::recordSave(self::PLAYTHROUGH, 0, 50, self::SESSION);
        $connection->insert('core_llm_connector', [
            'id' => self::LLM_CONNECTOR, 'label' => 'Test dialogue', 'driver' => 'openaijson', 'url' => $this->baseUrl . '/llm/chat/completions',
            'model' => 'test/dialogue', 'max_tokens' => 250, 'enforce_json' => 1, 'prefill_json' => 0, 'json_schema' => 1,
        ]);
        // The decision driver refuses to run without a key; the fake services ignore it.
        $connection->insert('core_api_badge', ['id' => 1, 'label' => 'Test decisions key', 'api_key' => 'test-key']);
        $connection->insert('core_llm_connector', [
            'id' => self::DECISION_CONNECTOR, 'label' => 'Test decisions', 'driver' => 'openaijson', 'url' => $this->baseUrl . '/decision/api/alpha/decisions',
            'model' => DecisionModelDriver::MODEL, 'enforce_json' => 0, 'prefill_json' => 0, 'api_badge_id' => 1,
        ]);
        $connection->insert('core_tts_connector', [
            'id' => self::TTS_CONNECTOR, 'label' => 'Test voice', 'driver' => 'pockettts', 'url' => $this->baseUrl . '/tts',
        ]);
        $connection->insert('core_profiles', ['id' => 1, 'label' => 'Default', 'tts_connector_id' => self::TTS_CONNECTOR]);
        $connection->update('core_chat_mode', ['connector_id' => self::LLM_CONNECTOR], ['mode_key' => 'standard']);
        $this->setting(ConfigManager::NPC_TTS_CONNECTOR_ID, self::TTS_CONNECTOR);
        $this->setting(ConfigManager::PLAYER_TTS_CONNECTOR_ID, self::TTS_CONNECTOR);
        $this->setting(ConfigManager::PLAYER_VOICE_ID, self::VOICE);
        $this->setting(ConfigManager::MINIME_ENABLED, true);
        $this->setting(ConfigManager::MINIME_URL, $this->baseUrl . '/minime');
        $this->setting(ConfigManager::LLM_DECISIONS, self::DECISION_CONNECTOR);
        $this->setting(ConfigManager::SCENE_CLASSIFIER_ENABLED, true);
        $this->setting(ConfigManager::SCENE_CLASSIFIER_CONNECTOR_ID, self::DECISION_CONNECTOR);
        $this->setting(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID, self::DECISION_CONNECTOR);

        $characterId = Npc::registerActor(0, self::NPC_NAME, 'skyrim.esm', self::NPC_RID, null, null, null, null, null)['character_id'];
        Npc::activate($characterId, 'policy');
        $connection->update('core_npc', ['voiceid' => self::VOICE], ['character_id' => $characterId]);
    }

    /**
     * Returns an ordinary typed player line to the NPC, as the game sends it.
     *
     * @return array<string, mixed>
     */
    private function requestBody(): array
    {
        return [
            'type' => 'dialogue.request',
            'request_id' => sprintf('turn-%d', $this->turns),
            'chain_id' => 'chain-' . $this->turns,
            'conversation_id' => '3c9d2f1e-8a4b-4c6d-9e2f-1a2b3c4d5e6f',
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'gamets' => 1000 + $this->turns,
            'gametm' => 2000 + $this->turns,
            'routing' => ['listener_rid' => self::NPC_RID],
            'dialogue' => [
                'speaker_rid' => RuntimeId::PLAYER,
                'text' => 'Lydia, what do you think of Whiterun?',
                'input_mode' => 'standard',
            ],
        ];
    }

    /**
     * Returns the fake services' calls of the last turn, in the order they started.
     *
     * @return list<array{path: string, body: string, status: int, start_ms: float, end_ms: float}>
     */
    private function calls(): array
    {
        $lines = is_file($this->directory . '/calls.jsonl') ? file($this->directory . '/calls.jsonl', FILE_IGNORE_NEW_LINES) : [];
        $calls = array_map(static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $lines ?: []);
        usort($calls, static fn (array $first, array $second): int => $first['start_ms'] <=> $second['start_ms']);

        return $calls;
    }

    /**
     * Returns the messages the turn queued (after message $afterId) in queue order, each reduced to what the game reads.
     *
     * A dialogue.result keeps its line fields; any other message keeps its whole payload without the echoed ids.
     *
     * @return list<array<string, mixed>>
     */
    private function messages(int $afterId, float $epochWall): array
    {
        $rows = $this->schema->connection->fetchAllAssociative(
            'SELECT message_type, status, payload, completed_at FROM core_message_queue WHERE id > ? ORDER BY id',
            [$afterId]
        );

        return array_map(static function (array $row) use ($epochWall): array {
            $payload = json_decode((string) $row['payload'], true) ?? [];
            $result = $payload['result'] ?? [];
            $completed = $row['completed_at'] === null ? null : (float) (new DateTimeImmutable((string) $row['completed_at']))->format('U.u');
            $message = ['type' => $row['message_type'], 'status' => $row['status']];
            if (($payload['type'] ?? null) === 'dialogue.result') {
                $message += [
                    'kind' => $result['kind'] ?? null,
                    'text' => $result['speech']['text'] ?? null,
                    'speaker_rid' => $result['speaker_rid'] ?? null,
                    'listener_rid' => $result['speech']['listener_rid'] ?? null,
                    'segment' => $result['segment'] ?? null,
                    'audio_file' => $result['speech']['audio_file'] ?? null,
                ];
            } else {
                unset($payload['origin_request_id'], $payload['request_id'], $payload['session_id'], $payload['chain_id']);
                $message += ['kind' => $payload['type'] ?? null, 'text' => null, 'audio_file' => null, 'payload' => $payload];
            }

            return $message + ['completed_ms' => $completed === null ? null : round(($completed - $epochWall) * 1000, 1)];
        }, $rows);
    }

    /**
     * Waits until the fake services accept connections.
     */
    private function waitForServer(string $address): void
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $socket = @stream_socket_client("tcp://{$address}", $errorCode, $errorMessage, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(20000);
        }

        throw new RuntimeException("The fake services did not start on {$address}.");
    }

    /**
     * Returns the environment the fake services and the turn share: the test database and schema, and the run files.
     *
     * @return array<string, string>
     */
    private static function environment(string $directory, string $schemaName): array
    {
        return [
            'PATH' => (string) getenv('PATH'),
            PostgresTestSchema::URL_VARIABLE => (string) getenv(PostgresTestSchema::URL_VARIABLE),
            'CHIM_TURN_SCHEMA' => $schemaName,
            'CHIM_TURN_DIR' => $directory,
            'CHIM_TURN_SCENARIO' => $directory . '/scenario.json',
            'CHIM_TURN_LOG' => $directory . '/calls.jsonl',
            'CHIM_TURN_EPOCH_FILE' => $directory . '/epoch',
        ];
    }

    /**
     * Returns the run's config: notify-server is the fake services, and the database settings name no real server.
     */
    private static function configFile(string $baseUrl): string
    {
        return "<?php\n// Written by the dialogue turn harness for one test run; removed afterwards.\nreturn "
            . var_export([
                'host' => '127.0.0.1',
                'port' => 1,
                'database' => 'chim_turn_harness_unused',
                'username' => 'unused',
                'password' => 'unused',
                'internal_api' => $baseUrl,
                'message_lifetime_seconds' => 600,
                'player_name' => '',
                'log_level' => 'error',
            ], true) . ";\n";
    }
}
