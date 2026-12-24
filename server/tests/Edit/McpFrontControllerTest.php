<?php

/**
 * Tests that api/index.php answers /api/v1/mcp before any server plugin can see the request or its answer.
 *
 * Each case runs the real front controller in its own PHP process, on an
 * in-memory database, and reports whether the plugin host was built: it is
 * built for every other route before the request filter runs.
 */
declare(strict_types=1);

namespace Chim\Tests\Edit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class McpFrontControllerTest extends TestCase
{
    private const LOCAL = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/json', 'REQUEST_URI' => '/api/v1/mcp'];
    private const LIST_TOOLS = '{"jsonrpc":"2.0","id":1,"method":"tools/list"}';

    /**
     * Whatever the endpoint answers, the plugin host is never built for it.
     *
     * @param array<string, string> $server
     */
    #[DataProvider('requests')]
    public function testAnswersBeforePluginsRun(?string $mode, array $server, string $body, int $status, string $contains): void
    {
        $result = $this->runFrontController($mode, $server, $body);

        self::assertFalse($result['host_built'], 'The plugin host was built for the MCP route.');
        self::assertSame($status, $result['status'], $result['output']);
        self::assertStringContainsString($contains, $result['output']);
        if ($mode === 'read-only') {
            self::assertStringNotContainsString('"memory_update"', $result['output']);
        }
    }

    /**
     * @return array<string, array{0: ?string, 1: array<string, string>, 2: string, 3: int, 4: string}>
     */
    public static function requests(): array
    {
        return [
            'policy unavailable' => [null, self::LOCAL, self::LIST_TOOLS, 404, '"Route not found"'],
            'switched off' => ['off', self::LOCAL, self::LIST_TOOLS, 404, '"Route not found"'],
            'switched off, from the LAN' => ['off', ['REMOTE_ADDR' => '192.168.1.20'] + self::LOCAL, self::LIST_TOOLS, 404, '"Route not found"'],
            'oversized body' => ['read-only', self::LOCAL, str_repeat(' ', 70000), 413, '64 KiB'],
            'read-only tools' => ['read-only', self::LOCAL, self::LIST_TOOLS, 200, '"memory_list"'],
            'read-write tools' => ['read-write', self::LOCAL, self::LIST_TOOLS, 200, '"memory_update"'],
        ];
    }

    /**
     * Runs api/index.php in a new PHP process and returns its status, output and whether the plugin host exists.
     *
     * The child boots an in-memory database first, so the endpoint never reaches a configured server database.
     *
     * @param array<string, string> $server
     * @return array{status: int, output: string, host_built: bool}
     */
    private function runFrontController(?string $mode, array $server, string $body): array
    {
        $root = dirname(__DIR__, 2);
        $child = <<<'PHP'
            [$root, $server, $body, $mode] = json_decode(stream_get_contents(STDIN), true);
            require $root . '/vendor/autoload.php';
            \Chim\Core\DbManager\Database::registerTypes();
            $configuration = \Doctrine\ORM\ORMSetup::createAttributeMetadataConfiguration([$root . '/core/entities/base'], true);
            $configuration->enableNativeLazyObjects(true);
            $connection = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
            $entityManager = new \Doctrine\ORM\EntityManager($connection, $configuration);
            (new \Doctrine\ORM\Tools\SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
            \Chim\Core\DbManager\Database::bootWith($entityManager);
            if ($mode !== null) {
                $connection->executeStatement('CREATE TABLE mcp_access_policy (policy_id SMALLINT PRIMARY KEY, access_mode TEXT NOT NULL)');
                \Chim\Managers\McpAdapter\McpPolicy::from($mode)->save();
            }
            $_SERVER = $server;
            \Chim\Lib\RequestBody::replace($body);
            ob_start();
            require $root . '/api/index.php';
            $output = (string) ob_get_clean();
            $host = new \ReflectionProperty(\Chim\Managers\PluginManager\PluginHost::class, 'shared');
            echo json_encode(['status' => http_response_code(), 'output' => $output, 'host_built' => $host->getValue() !== null]);
            PHP;

        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $child], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode([$root, $server, $body, $mode], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $result = json_decode($stdout, true);
        self::assertIsArray($result, 'The child process failed: ' . $stdout . $stderr);

        return $result;
    }
}
