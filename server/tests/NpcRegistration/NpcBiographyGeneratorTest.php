<?php

/**
 * Tests writing a first biography for an NPC that has none, against PostgreSQL with a scripted LLM.
 */
declare(strict_types=1);

namespace Chim\Tests\NpcRegistration;

use Chim\Core\Entities\System\ConfigSetting;
use Chim\Core\Entities\System\NpcBiographyTemplate;
use Chim\Managers\CharacterManager\BiographyGenerationRefused;
use Chim\Managers\CharacterManager\BiographyGenerator;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Chim\Tests\Workers\Support\FakeTextCompletion;
use Chim\Tests\Workers\Support\WorkerDatabase;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class NpcBiographyGeneratorTest extends TestCase
{
    private const ANSWER = [
        'short_description' => 'A quiet miller from Riverwood.',
        'background' => 'Born by the White River, she took over the mill.',
        'personality' => 'Patient and stubborn.',
        'occupation' => 'Miller',
        'speech_style' => 'Short sentences, few words.',
    ];

    private ?WorkerDatabase $database = null;
    private int $gerdur;

    /**
     * Creates the tables and registers Gerdur with game data and no biography.
     */
    protected function setUp(): void
    {
        $this->database = WorkerDatabase::create();
        if ($this->database === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $this->gerdur = $this->database->addNpc('Gerdur');
        $this->database->connection->executeStatement(
            "UPDATE core_npc_actor SET race = 'NordRace', gender = 'female', actor_class = 'Citizen' WHERE character_id = :id",
            ['id' => $this->gerdur]
        );
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    /**
     * An NPC without a biography gets the five texts, written from its name and game data in one JSON call.
     */
    public function testFillsAnNpcWithoutABiography(): void
    {
        ConfigSetting::saveValue('biography.generation.enabled', false);
        $completion = $this->answering(self::ANSWER);

        $item = (new BiographyGenerator(new ConfigManager(), $completion))->generate($this->gerdur);

        $expected = [
            'core' => 'A quiet miller from Riverwood.',
            'npc_static_bio' => 'Born by the White River, she took over the mill.',
            'personality' => 'Patient and stubborn.',
            'occupation' => 'Miller',
            'speechstyle' => 'Short sentences, few words.',
        ];
        $this->assertSame(['character_id' => $this->gerdur] + $expected, $item);
        $this->assertSame($expected + ['appearance' => null, 'goals' => null], $this->fields($this->gerdur));
        $this->assertCount(1, $completion->calls);
        $this->assertTrue($completion->calls[0]['json']);
        $this->assertSame(BiographyGenerator::PURPOSE, $completion->calls[0]['meta']['purpose']);
        $this->assertStringContainsString("Name: Gerdur\nRace: NordRace\nGender: female\nClass: Citizen", $completion->promptText(0));
    }

    /**
     * Each reason an NPC may not get a biography refuses before the model is asked, and stores nothing.
     */
    public function testRefusalsNeverAskTheModel(): void
    {
        $connection = $this->database->connection;
        $config = new ConfigManager();
        $completion = $this->answering(self::ANSWER);
        $generator = new BiographyGenerator($config, $completion);
        $actor = $connection->fetchAssociative('SELECT plugin, refid FROM core_npc_actor WHERE character_id = :id', ['id' => $this->gerdur]);
        $cases = [
            BiographyGenerationRefused::LOCKED => ['UPDATE core_npc SET lock_profile = 1 WHERE character_id = :id', 'UPDATE core_npc SET lock_profile = 0 WHERE character_id = :id'],
            BiographyGenerationRefused::HAS_BIOGRAPHY => ["UPDATE core_npc SET appearance = 'Tall' WHERE character_id = :id", 'UPDATE core_npc SET appearance = NULL WHERE character_id = :id'],
        ];
        foreach ($cases as $reason => [$arrange, $undo]) {
            $connection->executeStatement($arrange, ['id' => $this->gerdur]);
            $this->assertSame($reason, $this->refusal($generator, $this->gerdur));
            $connection->executeStatement($undo, ['id' => $this->gerdur]);
        }

        $connection->insert('core_npc_biography_template', [
            'id' => '11111111-1111-4111-8111-111111111111', 'name' => 'Gerdur', 'name_key' => 'gerdur', 'revision' => 1, 'enabled' => 1, 'deleted' => 0,
            'target_key' => NpcBiographyTemplate::targetKey(['kind' => 'actor', 'plugin' => $actor['plugin'], 'formid' => $actor['refid']]),
            'document' => '{}',
        ]);
        $this->assertSame(BiographyGenerationRefused::TEMPLATE_AVAILABLE, $this->refusal($generator, $this->gerdur));
        $connection->executeStatement('DELETE FROM core_npc_biography_template');

        $connection->executeStatement('DELETE FROM core_npc_actor WHERE character_id = :id', ['id' => $this->gerdur]);
        $this->assertSame(BiographyGenerationRefused::NO_ACTOR, $this->refusal($generator, $this->gerdur));
        $this->assertSame(BiographyGenerationRefused::NOT_FOUND, $this->refusal($generator, 999999));
        $this->assertSame(BiographyGenerationRefused::NO_CONNECTOR, $this->refusal(new BiographyGenerator($config), $this->gerdur));

        $this->assertSame([], $completion->calls);
        $this->assertSame(array_fill_keys(['core', 'npc_static_bio', 'personality', 'occupation', 'speechstyle', 'appearance', 'goals'], null), $this->fields($this->gerdur));
        // The NPC is checked while the generation lock is held, so every refusal must have released it.
        $this->assertSame(0, (int) $connection->fetchOne(
            "SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND objid = :unit AND objsubid = 2",
            ['unit' => $this->gerdur]
        ));
    }

    /**
     * Text an author saved, or a lock set, while the model was answering is kept: the answer is dropped whole.
     */
    public function testNeverOverwritesTextWrittenMeanwhile(): void
    {
        $connection = $this->database->connection;
        $gerdur = $this->gerdur;
        $changes = ["personality = 'Written by the author'", 'personality = NULL, lock_profile = 1'];
        $completion = new FakeTextCompletion(static function (int $call) use ($connection, $gerdur, $changes): string {
            $connection->executeStatement('UPDATE core_npc SET ' . $changes[$call - 1] . ' WHERE character_id = :id', ['id' => $gerdur]);

            return json_encode(self::ANSWER, JSON_THROW_ON_ERROR);
        });
        $generator = new BiographyGenerator(new ConfigManager(), $completion);

        $this->assertSame(BiographyGenerationRefused::CHANGED_MEANWHILE, $this->refusal($generator, $this->gerdur));
        $this->assertSame('Written by the author', $this->fields($this->gerdur)['personality']);
        $this->assertNull($this->fields($this->gerdur)['core']);

        $connection->executeStatement('UPDATE core_npc SET personality = NULL WHERE character_id = :id', ['id' => $this->gerdur]);
        $this->assertSame(BiographyGenerationRefused::CHANGED_MEANWHILE, $this->refusal($generator, $this->gerdur));
        $this->assertNull($this->fields($this->gerdur)['core']);
    }

    /**
     * While another request holds this NPC's generation, a second one is refused without a model call, and the lock is released afterwards.
     */
    public function testAConcurrentRequestIsRefusedWithoutACall(): void
    {
        $other = DriverManager::getConnection(PostgresTestSchema::connectionParameters());
        $other->fetchOne('SELECT pg_advisory_lock(hashtext(:name), :unit)', ['name' => BiographyGenerator::PURPOSE, 'unit' => $this->gerdur]);
        $completion = $this->answering(self::ANSWER);
        $generator = new BiographyGenerator(new ConfigManager(), $completion);
        try {
            $this->assertSame(BiographyGenerationRefused::IN_PROGRESS, $this->refusal($generator, $this->gerdur));
            $this->assertSame([], $completion->calls);
        } finally {
            $other->close();
        }

        $generator->generate($this->gerdur);
        $this->assertSame('Miller', $this->fields($this->gerdur)['occupation']);
        $this->assertTrue((bool) $this->database->connection->fetchOne(
            'SELECT pg_try_advisory_lock(hashtext(:name), :unit)', ['name' => BiographyGenerator::PURPOSE, 'unit' => $this->gerdur]
        ));
    }

    /**
     * A huge stored name or base description is shortened before it reaches the model.
     */
    public function testLongGameDataIsShortened(): void
    {
        $this->database->connection->executeStatement(
            'UPDATE core_npc SET canonical_name = :name, base = :base WHERE character_id = :id',
            ['name' => str_repeat('N', 5000), 'base' => str_repeat('B', 5000), 'id' => $this->gerdur]
        );
        $completion = $this->answering(self::ANSWER);

        (new BiographyGenerator(new ConfigManager(), $completion))->generate($this->gerdur);

        $prompt = $completion->promptText(0);
        $this->assertStringContainsString('Name: ' . str_repeat('N', BiographyGenerator::MAX_INPUT_CHARACTERS) . "\n", $prompt);
        $this->assertStringContainsString('Description: ' . str_repeat('B', BiographyGenerator::MAX_INPUT_CHARACTERS) . "\n", $prompt);
    }

    /**
     * An answer with a missing, blank or oversized field stores nothing.
     */
    public function testAnUnusableAnswerStoresNothing(): void
    {
        $answers = [
            'not json',
            json_encode(['occupation' => ' '] + self::ANSWER, JSON_THROW_ON_ERROR),
            json_encode(['occupation' => str_repeat('a', 301)] + self::ANSWER, JSON_THROW_ON_ERROR),
            json_encode(array_diff_key(self::ANSWER, ['background' => true]), JSON_THROW_ON_ERROR),
        ];
        foreach ($answers as $answer) {
            try {
                (new BiographyGenerator(new ConfigManager(), FakeTextCompletion::always($answer)))->generate($this->gerdur);
                $this->fail('An unusable answer was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertNotInstanceOf(BiographyGenerationRefused::class, $exception);
            }
        }

        $this->assertNull($this->fields($this->gerdur)['core']);
    }

    /**
     * Returns a completion that answers with these fields as JSON.
     *
     * @param array<string, string> $fields
     */
    private function answering(array $fields): FakeTextCompletion
    {
        return FakeTextCompletion::always(json_encode($fields, JSON_THROW_ON_ERROR));
    }

    /**
     * Returns the reason a generation was refused with; fails when it was not refused.
     */
    private function refusal(BiographyGenerator $generator, int $characterId): string
    {
        try {
            $generator->generate($characterId);
        } catch (BiographyGenerationRefused $refusal) {
            return $refusal->reason;
        }
        $this->fail('The generation was not refused.');
    }

    /**
     * Returns the authored biography columns of an NPC as stored.
     *
     * @return array<string, mixed>
     */
    private function fields(int $characterId): array
    {
        return $this->database->connection->fetchAssociative(
            'SELECT core, npc_static_bio, personality, occupation, speechstyle, appearance, goals FROM core_npc WHERE character_id = :id',
            ['id' => $characterId]
        );
    }
}
