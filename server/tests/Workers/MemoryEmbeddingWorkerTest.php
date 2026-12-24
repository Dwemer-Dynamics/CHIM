<?php

/**
 * Tests giving long-term memories their embedding with a fake MiniMe, against PostgreSQL with pgvector.
 */
declare(strict_types=1);

namespace Chim\Tests\Workers;

use Chim\Core\Entities\System\Memory;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Tests\Workers\Support\FakeMiniMe;
use Chim\Tests\Workers\Support\WorkerDatabase;
use Chim\Workers\MemoryEmbedding\MemoryEmbeddingWorker;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use LogicException;
use PHPUnit\Framework\TestCase;

final class MemoryEmbeddingWorkerTest extends TestCase
{
    private ?WorkerDatabase $database = null;

    /**
     * Creates the tables with two memories, or skips without PostgreSQL or pgvector.
     */
    protected function setUp(): void
    {
        $this->database = WorkerDatabase::create();
        if ($this->database === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }

        $lydia = $this->database->addNpc('Lydia');
        $this->database->addMemory(1000, 'Lydia and the player fought a dragon', [$lydia]);
        $this->database->addMemory(2000, 'The player bought a sweetroll', [$lydia]);
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    /**
     * Every memory gets a 384-dimension vector and the model name, newest first, and nothing is left pending.
     */
    public function testEmbedsEveryMemory(): void
    {
        $this->enableMiniMe();
        // A memory with tags is embedded with them; one without is embedded as its text alone.
        $this->database->connection->executeStatement("UPDATE core_memory SET tags = 'Lydia, dragon' WHERE text = 'Lydia and the player fought a dragon'");
        $miniMe = new FakeMiniMe();
        $worker = new MemoryEmbeddingWorker($miniMe);
        $this->assertSame(1, $worker->pendingUnits());

        $report = $worker->run(new WorkerLimits(5));

        $this->assertSame(1, $report->unitsDone);
        $this->assertSame(0, $worker->pendingUnits());
        $this->assertSame(['The player bought a sweetroll', "Lydia and the player fought a dragon\nTags: Lydia, dragon"], $miniMe->embedded);
        $this->assertSame(2, $this->database->count('core_memory', "embedding_384 IS NOT NULL AND embedding_model = 'minime-384'"));
    }

    /**
     * Saved embedding settings and another model's vectors do not change what is embedded or rewritten.
     */
    public function testSavedOverridesAndOtherModelsAreLeftAlone(): void
    {
        $this->enableMiniMe();
        $this->database->connection->executeStatement(
            "INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES "
            . "('memory.embedding.dimensions', '768'::jsonb, NOW()), ('memory.embedding.enabled', 'false'::jsonb, NOW())"
        );
        $sweetroll = (int) $this->database->connection->fetchOne(
            'SELECT id FROM core_memory WHERE text = :text',
            ['text' => 'The player bought a sweetroll']
        );
        $foreign = '[' . implode(',', array_fill(0, 384, '0.1')) . ']';
        $this->database->connection->executeStatement(
            "UPDATE core_memory SET embedding_384 = CAST(:vector AS vector), embedding_model = 'other-384' WHERE id = :id",
            ['vector' => $foreign, 'id' => $sweetroll]
        );
        $kept = $this->database->addMemory(3000, 'A letter about a different model', [1]);
        $this->database->connection->executeStatement(
            "UPDATE core_memory SET embedding_model = 'minime-768' WHERE id = :id",
            ['id' => $kept]
        );

        $miniMe = new FakeMiniMe();
        (new MemoryEmbeddingWorker($miniMe))->run(new WorkerLimits(5));

        $this->assertSame(['Lydia and the player fought a dragon'], $miniMe->embedded);
        $this->assertSame('other-384', $this->database->connection->fetchOne(
            'SELECT embedding_model FROM core_memory WHERE id = :id',
            ['id' => $sweetroll]
        ));
        $this->assertSame('minime-768', $this->database->connection->fetchOne(
            'SELECT embedding_model FROM core_memory WHERE id = :id',
            ['id' => $kept]
        ));
        $this->assertNull($this->database->connection->fetchOne('SELECT embedding_384 FROM core_memory WHERE id = :id', ['id' => $kept]));
        $this->assertSame(1, $this->database->count('core_memory', "embedding_384 IS NOT NULL AND embedding_model = 'minime-384'"));
        $this->assertSame(2, $this->database->count(
            'core_config_setting',
            "config_key IN ('memory.embedding.dimensions', 'memory.embedding.enabled')"
        ));
        try {
            Memory::saveEmbedding($kept, 768, array_fill(0, 768, 0.0), 'minime-768');
            $this->fail('A 768-dimension embedding was stored.');
        } catch (LogicException) {
            $this->assertSame('minime-768', $this->database->connection->fetchOne(
                'SELECT embedding_model FROM core_memory WHERE id = :id',
                ['id' => $kept]
            ));
        }
    }

    /**
     * Turning MiniMe off during a run stops before the next MiniMe call.
     */
    public function testTurningMiniMeOffDuringARunMakesNoFurtherCalls(): void
    {
        $this->enableMiniMe();
        $miniMe = new FakeMiniMe();
        $miniMe->afterEmbed = function (): void {
            (new ConfigManager())->set(ConfigManager::MINIME_ENABLED, false);
        };

        (new MemoryEmbeddingWorker($miniMe))->run(new WorkerLimits(5));

        $this->assertSame(['The player bought a sweetroll'], $miniMe->embedded);
        $this->assertSame(1, $this->database->count('core_memory', "embedding_model = 'minime-384'"));
        $this->assertSame(0, (new MemoryEmbeddingWorker($miniMe))->pendingUnits());
    }

    /**
     * When MiniMe gives no vector the run stops, records the failure, and that memory waits while the others go on.
     */
    public function testFailureStopsTheRunAndTheMemoryWaits(): void
    {
        $this->enableMiniMe();
        $report = (new MemoryEmbeddingWorker(new FakeMiniMe(available: false)))->run(new WorkerLimits(5));

        $this->assertSame(1, $report->unitsFailed);
        $this->assertSame(0, $this->database->count('core_memory', 'embedding_384 IS NOT NULL'));

        $miniMe = new FakeMiniMe();
        (new MemoryEmbeddingWorker($miniMe))->run(new WorkerLimits(5));
        $this->assertSame(['Lydia and the player fought a dragon'], $miniMe->embedded, 'The failed memory waits before its retry.');
    }

    /**
     * Without MiniMe configured the worker is idle, even when a saved embedding switch says on.
     */
    public function testIdleWithoutMiniMe(): void
    {
        // MiniMe is on by default; this worker run has it switched off.
        (new ConfigManager())->set(ConfigManager::MINIME_ENABLED, false);
        $this->database->connection->executeStatement(
            "INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('memory.embedding.enabled', 'true'::jsonb, NOW())"
        );
        $miniMe = new FakeMiniMe();
        $report = (new MemoryEmbeddingWorker($miniMe))->run(new WorkerLimits(5));

        $this->assertSame(WorkerReport::IDLE, $report->status());
        $this->assertSame([], $miniMe->embedded);
        $this->assertSame(0, $this->database->count('core_memory', 'embedding_384 IS NOT NULL'));
    }

    /**
     * Turns the MiniMe master switch on without pointing the worker at a running service.
     */
    private function enableMiniMe(): void
    {
        $config = new ConfigManager();
        $config->set(ConfigManager::MINIME_URL, 'http://127.0.0.1:9');
        $config->set(ConfigManager::MINIME_ENABLED, true);
    }
}
