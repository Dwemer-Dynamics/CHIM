<?php

/**
 * Fixture coverage for the dedicated LLM connector test diagnostic.
 *
 * Replies come from a scripted transport. No provider is contacted.
 */
declare(strict_types=1);

namespace Chim\Tests\Edit;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityCatalog;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\DbManager\Editor\GlobalConnectorTest;
use Chim\Core\Entities\Base\AbstractNpcCustom;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Tests\Llm\Support\FakeTransport;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class GlobalConnectorTestDiagnosticTest extends TestCase
{
    private const KEY = 'sk-test/outbound+key9f3a';

    private const MESSAGES = [
        ['role' => 'system', 'content' => 'This is a connection test. Reply with the single word OK.'],
        ['role' => 'user', 'content' => 'Connection test.'],
    ];

    private EntityEditor $editor;

    protected function setUp(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration),
            $configuration
        );
        $classes = array_map(
            static fn (string $name) => $entityManager->getClassMetadata(EntityCatalog::get($name)['class']),
            EntityCatalog::names()
        );
        $classes[] = $entityManager->getClassMetadata(AbstractNpcCustom::class);
        $classes[] = $entityManager->getClassMetadata(\Chim\Core\Entities\Base\AbstractConfigSetting::class);
        (new SchemaTool($entityManager))->createSchema($classes);
        Database::bootWith($entityManager);
        $this->editor = new EntityEditor($entityManager);
    }

    public function testDedicatedSuccessReturnsBoundedDiagnosticAndStripsReflectedSecrets(): void
    {
        $transport = new FakeTransport([$this->reply(
            'OK ' . self::KEY . ' ' . rawurlencode(self::KEY),
            'stop'
        )]);
        $id = $this->connector([
            'driver' => 'openrouterjson',
            'url' => 'https://openrouter.ai/api/v1/chat/completions',
            'model' => 'google/gemini-2.5-flash',
            'provider' => 'google',
            'max_tokens' => 250,
            'temperature' => 0.4,
            'api_badge_id' => $this->badge(self::KEY),
        ]);

        $result = $this->runSaved($transport, $id);

        self::assertSame('success', $result['outcome']);
        self::assertSame('The provider answered the test request.', $result['message']);
        self::assertTrue($result['provider_tested']);
        self::assertNull($result['http_status']);
        self::assertSame($id, $result['connector_id']);
        self::assertIsInt($result['elapsed_ms']);
        self::assertSame(self::MESSAGES, $result['diagnostic']['request']['messages']);
        self::assertSame('google/gemini-2.5-flash', $result['diagnostic']['request']['model']);
        self::assertFalse($result['diagnostic']['request']['stream']);
        self::assertSame(250, $result['diagnostic']['request']['max_tokens']);
        self::assertSame(['order' => ['google'], 'allow_fallbacks' => false], $result['diagnostic']['request']['provider']);
        self::assertSame(
            ['messages', 'model', 'stream', 'max_tokens', 'provider'],
            array_keys($result['diagnostic']['request'])
        );
        self::assertSame('OK [redacted] [redacted]', $result['diagnostic']['response']['text']);
        self::assertSame('stop', $result['diagnostic']['response']['finish']);
        self::assertSame([
            'prompt_tokens' => 11,
            'completion_tokens' => 2,
            'total_tokens' => 13,
            'cost' => 0.25,
            'prompt_tokens_details' => ['cached_tokens' => 4],
            'completion_tokens_details' => ['reasoning_tokens' => 7],
            'is_byok' => false,
        ], $result['diagnostic']['response']['usage']);
        self::assertSame($result['elapsed_ms'], $result['diagnostic']['response']['elapsed_ms']);
        self::assertFalse($result['diagnostic']['response']['truncated']);
        self::assertSame(['text', 'finish', 'usage', 'elapsed_ms', 'truncated'], array_keys($result['diagnostic']['response']));
        self::assertFalse($transport->lastBody()['stream']);
        self::assertSame(250, $transport->lastBody()['max_tokens']);
        self::assertSame(self::MESSAGES, $transport->lastBody()['messages']);
        self::assertSame(['order' => ['google'], 'allow_fallbacks' => false], $transport->lastBody()['provider']);
        $this->assertHidden($result, [
            self::KEY,
            rawurlencode(self::KEY),
            'HIDDEN-REASONING-SENTINEL',
            'chatcmpl-SHOULD-NOT-LEAK',
            'provider-model-should-not-replace-saved',
            'USAGE-NOTE-SENTINEL',
            'fp-SHOULD-NOT-LEAK',
            'openrouter.ai',
            'Authorization',
            'temperature',
            'internal_thought',
        ]);
    }

    public function testUnknownFinishAndEmptyTextKeepTheFixedOutcome(): void
    {
        $transport = new FakeTransport([
            $this->reply('   ', 'provider-secret-finish'),
        ]);
        $id = $this->connector([
            'driver' => 'openaijson',
            'url' => 'http://127.0.0.1:9/v1/chat/completions',
            'model' => 'local-small',
            'max_tokens' => 10,
        ]);

        $result = $this->runSaved($transport, $id);

        self::assertSame('failure', $result['outcome']);
        self::assertSame('The provider answered without any text.', $result['message']);
        self::assertTrue($result['provider_tested']);
        self::assertSame('local-small', $result['diagnostic']['request']['model']);
        self::assertSame(10, $result['diagnostic']['request']['max_tokens']);
        self::assertArrayNotHasKey('provider', $result['diagnostic']['request']);
        self::assertNull($result['diagnostic']['response']['text']);
        self::assertSame('unknown', $result['diagnostic']['response']['finish']);
        $this->assertHidden($result, ['provider-secret-finish', '127.0.0.1']);
    }

    public function testRejectedReplyOmitsRawErrorAndStillDescribesTheRequest(): void
    {
        $transport = new FakeTransport([
            json_encode([
                'error' => [
                    'message' => 'Invalid key ' . self::KEY,
                    'metadata' => ['raw' => 'upstream-body-SENTINEL', 'provider_name' => 'Hidden'],
                ],
            ], JSON_THROW_ON_ERROR),
        ], 401);
        $id = $this->connector([
            'driver' => 'openrouterjson',
            'url' => 'https://openrouter.ai/api/v1/chat/completions',
            'model' => 'example/model',
            'provider' => 'google',
            'api_badge_id' => $this->badge(self::KEY),
        ]);

        $result = $this->runSaved($transport, $id);

        self::assertSame('rejected', $result['outcome']);
        self::assertSame('The provider refused the API key.', $result['message']);
        self::assertSame(401, $result['http_status']);
        self::assertTrue($result['provider_tested']);
        self::assertSame(self::MESSAGES, $result['diagnostic']['request']['messages']);
        self::assertSame(512, $result['diagnostic']['request']['max_tokens']);
        self::assertNull($result['diagnostic']['response']['text']);
        self::assertNull($result['diagnostic']['response']['finish']);
        self::assertNull($result['diagnostic']['response']['usage']);
        $this->assertHidden($result, [self::KEY, 'upstream-body-SENTINEL', 'Invalid key', 'openrouter.ai']);
    }

    public function testLongCompletionIsCutToValidUtf8(): void
    {
        $transport = new FakeTransport([$this->reply(str_repeat('é', 3000), 'length')]);
        $id = $this->connector([
            'driver' => 'openaijson',
            'url' => 'http://127.0.0.1:9/v1/chat/completions',
            'model' => 'local-long',
            'reasoning_model' => 1,
            'max_tokens' => 5000,
        ]);

        $result = $this->runSaved($transport, $id);

        self::assertSame('success', $result['outcome']);
        self::assertSame(2048, $result['diagnostic']['request']['max_tokens']);
        self::assertSame(2048, $transport->lastBody()['max_tokens']);
        $text = $result['diagnostic']['response']['text'];
        self::assertIsString($text);
        self::assertLessThanOrEqual(4096, strlen($text));
        self::assertSame(1, preg_match('//u', $text));
        self::assertTrue($result['diagnostic']['response']['truncated']);
        self::assertSame('length', $result['diagnostic']['response']['finish']);
        self::assertArrayNotHasKey('reasoning', $result['diagnostic']['request']);
        $this->assertHidden($result, ['HIDDEN-REASONING-SENTINEL']);
    }

    public function testShortOrQuerySecretsAreNotReturnedWhenTheyCannotBeStripped(): void
    {
        $short = new FakeTransport([$this->reply('OK tinykey', 'stop')]);
        $shortId = $this->connector([
            'driver' => 'openaijson',
            'url' => 'http://127.0.0.1:9/v1/chat/completions',
            'model' => 'local-short',
            'api_badge_id' => $this->badge('tinykey'),
        ]);
        $shortResult = $this->runSaved($short, $shortId);
        self::assertSame('success', $shortResult['outcome']);
        self::assertNull($shortResult['diagnostic']['request']['model']);
        self::assertNull($shortResult['diagnostic']['response']['text']);
        $this->assertHidden($shortResult, ['tinykey', '127.0.0.1']);

        $query = new FakeTransport([$this->reply('OK QUERYSECRETVALUE', 'stop')]);
        $queryId = $this->connector([
            'driver' => 'openaijson',
            'url' => 'http://127.0.0.1:9/v1/chat/completions?token=QUERYSECRETVALUE',
            'model' => 'local-query',
        ]);
        $queryResult = $this->runSaved($query, $queryId);
        self::assertNull($queryResult['diagnostic']['response']['text']);
        self::assertNull($queryResult['diagnostic']['request']['model']);
        $this->assertHidden($queryResult, ['QUERYSECRETVALUE', '127.0.0.1', 'token=']);

        $unsafeQuery = new FakeTransport([$this->reply('OK zz', 'stop')]);
        $unsafeId = $this->connector([
            'driver' => 'openaijson',
            'url' => 'http://127.0.0.1:9/v1/chat/completions?token=zz',
            'model' => 'local-unsafe-query',
        ]);
        $unsafeResult = $this->runSaved($unsafeQuery, $unsafeId);
        self::assertSame('success', $unsafeResult['outcome']);
        self::assertNull($unsafeResult['diagnostic']['request']['model']);
        self::assertNull($unsafeResult['diagnostic']['response']['text']);
        $this->assertHidden($unsafeResult, ['zz', '127.0.0.1']);
    }

    public function testRefusalsBeforeARequestOmitTheDiagnosticAndDoNotCallOut(): void
    {
        // A decision connector gets one decision question through the decision driver, never a chat request.
        $decision = new FakeTransport(['{"model":"echoed/alias","answers":{"q1":{"type":"choice","choice":"a","probabilities":{"a":0.9,"b":0.1}}}}']);
        $router = $this->connector([
            'driver' => 'openaijson',
            'url' => 'https://openrouter.ai/api/v1/chat/completions',
            'model' => DecisionModelDriver::ROUTER_MODEL,
            'api_badge_id' => $this->badge(self::KEY),
        ]);
        $routerResult = $this->runSaved($decision, $router);
        self::assertSame('success', $routerResult['outcome']);
        self::assertTrue($routerResult['provider_tested']);
        self::assertArrayNotHasKey('diagnostic', $routerResult);
        self::assertCount(1, $decision->requests);
        self::assertSame(DecisionModelDriver::DEFAULT_ENDPOINT, $decision->requests[0]->url);
        self::assertSame(DecisionModelDriver::MODEL, json_decode($decision->requests[0]->body, true)['model']);

        $transport = new FakeTransport([$this->reply('OK', 'stop')]);

        $incomplete = $this->connector([
            'driver' => 'openaijson',
            'url' => 'http://user:password@127.0.0.1/v1/chat/completions',
            'model' => 'local',
        ]);
        $incompleteResult = $this->runSaved($transport, $incomplete);
        self::assertSame('not_ready', $incompleteResult['outcome']);
        self::assertFalse($incompleteResult['provider_tested']);
        self::assertArrayNotHasKey('diagnostic', $incompleteResult);
        $this->assertHidden($incompleteResult, ['password', '127.0.0.1']);
        self::assertSame([], $transport->requests);

        $ready = $this->connector([
            'driver' => 'openaijson',
            'url' => 'http://127.0.0.1:9/v1/chat/completions',
            'model' => 'local-stale',
            'label' => 'Before',
        ]);
        $revision = (new GlobalConnectorTest($this->editor, $transport))->connectorAvailability($ready)['revision'];
        $this->editor->update('llm-connector', [(string) $ready], ['label' => 'After']);
        try {
            (new GlobalConnectorTest($this->editor, $transport))->testConnector($ready, $revision);
            self::fail('A changed connector should have been refused.');
        } catch (EditError $error) {
            self::assertSame(409, $error->getStatus());
            self::assertSame(GlobalConnectorTest::STALE_CONNECTOR, $error->getMessage());
        }
        self::assertSame([], $transport->requests);
    }

    public function testRouteSuccessKeepsTheFixedOutcomeWithoutADiagnostic(): void
    {
        $transport = new FakeTransport([$this->reply('OK from the route', 'stop')]);
        $id = $this->connector([
            'driver' => 'openaijson',
            'url' => 'http://127.0.0.1:9/v1/chat/completions',
            'model' => 'route-model',
            'max_tokens' => 20,
        ]);
        Database::getEntityManager()->getConnection()->insert('core_chat_mode', ['mode_key' => 'standard', 'name' => 'Standard',
            'connector_id' => $id, 'position' => 0, 'icon' => 'chat', 'color' => '', 'in_rotation' => 1, 'is_standard' => 1]);
        $config = dirname(__DIR__, 2) . '/config/config.inc.php';
        $createdConfig = false;
        if (!is_file($config)) {
            file_put_contents($config, "<?php\nreturn [];\n");
            $createdConfig = true;
        }
        try {
            $service = new GlobalConnectorTest($this->editor, $transport);
            $route = null;
            foreach ($service->status() as $entry) {
                if ($entry['id'] === 'dialogue.active') {
                    $route = $entry;
                }
            }
            self::assertIsArray($route);
            self::assertTrue($route['live']['available'], (string) json_encode($route['live']));

            $result = $service->test('dialogue.active', $route['revision']);
        } finally {
            if ($createdConfig) {
                unlink($config);
            }
        }

        self::assertSame('success', $result['outcome']);
        self::assertSame('The provider answered the test request.', $result['message']);
        self::assertTrue($result['provider_tested']);
        self::assertSame($id, $result['connector_id']);
        self::assertSame('dialogue.active', $result['route']);
        self::assertSame(
            ['outcome', 'message', 'provider_tested', 'http_status', 'elapsed_ms', 'route', 'connector_id'],
            array_keys($result)
        );
        self::assertArrayNotHasKey('diagnostic', $result);
        self::assertSame(self::MESSAGES, $transport->lastBody()['messages']);
        self::assertSame(20, $transport->lastBody()['max_tokens']);
        $this->assertHidden($result, ['OK from the route', 'route-model', '127.0.0.1']);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function connector(array $values): int
    {
        return $this->editor->create('llm-connector', ['label' => 'Fixture'] + $values)['id'];
    }

    private function badge(string $key): int
    {
        return $this->editor->create('api-badge', ['label' => 'Fixture ' . $key, 'api_key' => $key])['id'];
    }

    private function runSaved(FakeTransport $transport, int $id): array
    {
        $service = new GlobalConnectorTest($this->editor, $transport);
        $availability = $service->connectorAvailability($id);
        self::assertArrayNotHasKey('diagnostic', $availability);

        return $service->testConnector($id, $availability['revision']);
    }

    private function reply(string $content, string $finish): string
    {
        return json_encode([
            'id' => 'chatcmpl-SHOULD-NOT-LEAK',
            'model' => 'provider-model-should-not-replace-saved',
            'choices' => [[
                'finish_reason' => $finish,
                'message' => [
                    'role' => 'assistant',
                    'content' => $content,
                    'reasoning' => 'HIDDEN-REASONING-SENTINEL',
                    'internal_thought' => 'gameplay thought',
                ],
            ]],
            'usage' => [
                'prompt_tokens' => 11,
                'completion_tokens' => 2,
                'total_tokens' => 13,
                'cost' => 0.25,
                'is_byok' => false,
                'prompt_tokens_details' => ['cached_tokens' => 4, 'leaked' => 'USAGE-NOTE-SENTINEL'],
                'completion_tokens_details' => ['reasoning_tokens' => 7],
            ],
            'system_fingerprint' => 'fp-SHOULD-NOT-LEAK',
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $result
     * @param list<string> $hidden
     */
    private function assertHidden(array $result, array $hidden): void
    {
        $shown = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        foreach ($hidden as $secret) {
            self::assertStringNotContainsString($secret, $shown);
        }
    }
}
