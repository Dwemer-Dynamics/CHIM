<?php

/**
 * Builds an in-memory database with playthroughs, dialogue requests and logged replies for the reply review tests.
 */
declare(strict_types=1);

namespace Chim\Tests\Llm\Support;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EntityCatalog;
use Chim\Core\DbManager\Types\PreciseDateTimeType;
use Chim\Core\Entities\Base\AbstractApiBadge;
use Chim\Core\Entities\Base\AbstractConfigSetting;
use Chim\Core\Entities\Base\AbstractDialogueRequest;
use Chim\Core\Entities\System\LlmRequestLog;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Logging\DatabaseLlmRequestRecorder;
use Chim\Drivers\Llm\Logging\LlmRequestRecorder;
use Chim\Drivers\Llm\Response\DialogueResponseParser;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;

final class ReplyLogFixture
{
    public const PLAYTHROUGH = '11111111-1111-4111-8111-111111111111';
    public const OTHER_PLAYTHROUGH = '22222222-2222-4222-8222-222222222222';
    public const MESSAGES = [
        ['role' => 'system', 'content' => 'You are Xana.'],
        ['role' => 'user', 'content' => 'Hello.'],
    ];

    /** @var array<int, FakeTransport> Every scripted transport handed out, in order. */
    public array $transports = [];

    /** @var array<int, SpyLlmRequestRecorder> The recorder of every wrapper handed out, in order. */
    public array $recorders = [];

    // A fresh folder for the reply review lock files of this database.
    public readonly string $lockDirectory;

    private int $badgeId;
    private int $requests = 0;

    /**
     * Adds the two playthroughs and an API badge, first creating the tables of every edit API entity when asked.
     *
     * @param bool $createTables False when the database already has its tables, as PostgresTestSchema builds them.
     */
    public function __construct(public readonly EntityManagerInterface $entityManager, bool $createTables = true)
    {
        if ($createTables) {
            $classes = array_map(
                static fn (string $name) => $entityManager->getClassMetadata(EntityCatalog::get($name)['class']),
                EntityCatalog::names()
            );
            $classes[] = $entityManager->getClassMetadata(AbstractConfigSetting::class);
            (new SchemaTool($entityManager))->createSchema($classes);
            Database::bootWith($entityManager);
        }

        foreach ([self::PLAYTHROUGH, self::OTHER_PLAYTHROUGH] as $playthroughId) {
            $entityManager->getConnection()->insert('core_playthrough', [
                'playthrough_id' => $playthroughId,
                'active' => 0,
                'player_background' => '',
                'background_revision' => 0,
                'created_at' => '2026-11-01 00:00:00',
                'updated_at' => '2026-11-01 00:00:00',
            ]);
        }
        $badge = new AbstractApiBadge('openrouter', 'sk-or-v1-review-test-key');
        $entityManager->persist($badge);
        $entityManager->flush();
        $this->badgeId = (int) $badge->getId();
        $this->lockDirectory = sys_get_temp_dir() . '/chim-reply-review-' . bin2hex(random_bytes(6));
        mkdir($this->lockDirectory);
    }

    /**
     * Starts a fresh in-memory database and returns its fixture.
     */
    public static function create(): self
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);

        return new self(new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration),
            $configuration
        ));
    }

    /**
     * Logs a completed dialogue reply of a playthrough, with its own dialogue request, and returns the log ID.
     *
     * @param DateTimeImmutable|null $createdAt When the reply was recorded; now by default.
     */
    public function addReply(
        string $playthroughId,
        string $reply,
        int $connectorId = 1,
        string $model = 'model-a',
        ?DateTimeImmutable $createdAt = null
    ): int {
        $requestId = 'req-' . ++$this->requests;
        $now = new DateTimeImmutable();
        $this->entityManager->persist(new AbstractDialogueRequest(
            $requestId,
            $now,
            'dialogue',
            1000,
            1000,
            'chain-' . $this->requests,
            'player',
            'npc',
            null,
            null,
            null,
            ['playthrough_id' => $playthroughId],
            $now,
        ));
        $this->entityManager->flush();

        $logId = $this->log($requestId, $connectorId, $model, null, self::MESSAGES);
        LlmRequestLog::finish($logId, 'completed', 800, 200, json_encode(['message' => $reply]), ['message' => $reply], null, 'stop', null, null, null);
        if ($createdAt !== null) {
            $this->entityManager->getConnection()->update(
                'core_llm_request_log',
                ['created_at' => $createdAt],
                ['id' => $logId],
                ['created_at' => PreciseDateTimeType::NAME]
            );
        }

        return $logId;
    }

    /**
     * Logs a replay of an earlier reply without sending anything, and returns its log ID.
     */
    public function addReplay(int $originalId, int $connectorId = 2): int
    {
        $original = LlmRequestLog::findById($originalId);
        $logId = $this->log((string) $original?->getCorrelationId(), $connectorId, 'model-replay', $originalId, self::MESSAGES);
        LlmRequestLog::finish($logId, 'completed', 500, 200, '{"message":"Again."}', ['message' => 'Again.'], null, 'stop', null, null, null);

        return $logId;
    }

    /**
     * Logs a reply whose prompt was not recorded, and returns its log ID.
     */
    public function addReplyWithoutPrompt(string $playthroughId): int
    {
        $logId = $this->addReply($playthroughId, 'No prompt.');
        $this->entityManager->getConnection()->update('core_llm_request_log', ['request' => '{}'], ['id' => $logId]);

        return $logId;
    }

    /**
     * Returns a function that builds a connector's wrapper over a scripted transport, as ReplyReview expects.
     *
     * The recorder it is given is wrapped in a spy, kept in $recorders.
     *
     * @param callable(): FakeTransport $transport Makes the transport of each wrapper.
     * @param \Closure(): void|null $afterFinished Runs after each request is recorded as ended.
     * @return \Closure(int, LlmRequestRecorder): LLMWrapper
     */
    public function wrappers(callable $transport, ?\Closure $afterFinished = null): \Closure
    {
        return function (int $connectorId, LlmRequestRecorder $recorder) use ($transport, $afterFinished): LLMWrapper {
            $this->transports[] = $made = $transport();
            $this->recorders[] = $spy = new SpyLlmRequestRecorder($recorder, $afterFinished);

            return LLMWrapper::fromConnector(
                new TestLlmConnector(['id' => $connectorId, 'model' => 'model-' . $connectorId, 'apiBadgeId' => $this->badgeId]),
                $made,
                $spy
            );
        };
    }

    /**
     * Holds the reply review lock of a playthrough, as another running replay would, and returns the open file.
     *
     * @return resource Close it to free the lock.
     */
    public function holdLock(string $playthroughId)
    {
        $lock = fopen($this->lockDirectory . '/reply-review-' . $playthroughId . '.lock', 'c');
        flock($lock, LOCK_EX);

        return $lock;
    }

    /**
     * Counts the rows of every table except the request log, to show what an action left untouched.
     *
     * @return array<string, int>
     */
    public function rowCountsOutsideTheLog(): array
    {
        $connection = $this->entityManager->getConnection();
        $counts = [];
        foreach ($connection->createSchemaManager()->listTableNames() as $table) {
            if ($table !== 'core_llm_request_log') {
                $counts[$table] = (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . $connection->quoteIdentifier($table));
            }
        }
        ksort($counts);

        return $counts;
    }

    /**
     * Stores a running log entry for a dialogue request and returns its ID.
     *
     * @param array<int, array{role: string, content: string}> $messages
     */
    private function log(string $requestId, int $connectorId, string $model, ?int $replayOfId, array $messages): int
    {
        return (int) LlmRequestLog::start(
            'openrouterjson',
            $model,
            $connectorId,
            ['label' => 'Connector ' . $connectorId],
            DatabaseLlmRequestRecorder::describeRequest(LLMRequest::forDialogue($messages, new DialogueResponseParser())),
            ['messages' => $messages],
            'dialogue',
            $requestId,
            $replayOfId
        )->getId();
    }
}
