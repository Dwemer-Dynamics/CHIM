<?php

/**
 * Tests the live-mode schema on PostgreSQL: the seeded allow rules, the new rule shapes and the
 * hourly run count the run cap reads.
 */
declare(strict_types=1);

namespace Chim\Tests\QuestEngine;

use Chim\Core\DbManager\Dao\VanillaQuestDecisionDAO;
use Chim\Core\DbManager\ReleaseDatabase;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\QuestEngine\VanillaQuestRules;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\TestCase;

final class VanillaQuestRunsTest extends TestCase
{
    private const PLAYTHROUGH = '6c1d2e3f-4a5b-4c6d-8e7f-0a1b2c3d4e5f';
    private const OTHER_PLAYTHROUGH = '7d2e3f4a-5b6c-4d7e-8f0a-1b2c3d4e5f6a';
    private const SESSION = '8e3f4a5b-6c7d-4e8f-9a0b-2c3d4e5f6a7b';
    private const ACTION = '9f4a5b6c-7d8e-5f9a-8b1c-3d4e5f6a7b8c';

    private ?PostgresTestSchema $schema = null;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::createEmpty();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $this->connection = $this->schema->connection;
        // Keep the installed quest rules. The standard fixture clears them after migration.
        $this->connection->transactional(ReleaseDatabase::migrateSchema(...));
        Playthrough::restoreLoad(self::OTHER_PLAYTHROUGH, 10, null, self::SESSION);
        Playthrough::restoreLoad(self::PLAYTHROUGH, 1000, null, self::SESSION);
    }

    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * A fresh install allows side and misc quests and still blocks the story lines; the allowlist scope reads them.
     */
    public function testSeededRulesAllowSideAndMiscOnly(): void
    {
        $rules = VanillaQuestDecisionDAO::rules();
        $allowed = array_column(array_filter($rules, static fn (array $rule): bool => $rule['rule_kind'] === 'allow_quest_type'), 'quest_type');
        sort($allowed);
        self::assertSame(['misc', 'side'], $allowed);
        $check = new VanillaQuestRules($rules, VanillaQuestRules::SCOPE_ALLOWLIST);
        $option = static fn (string $type): array => ['quest' => ['plugin' => 'Skyrim.esm', 'form_id' => '000001', 'editor_id' => 'Q', 'type' => $type, 'stage' => 0], 'sets_stages' => []];
        self::assertNull($check->refusal($option('side')));
        self::assertSame(VanillaQuestRules::NOT_ALLOWED, $check->refusal($option('other')));
        self::assertSame(VanillaQuestRules::BLOCKED_QUEST_TYPE, $check->refusal($option('main')));
    }

    /**
     * The new kinds take their shapes; a misshapen allow rule is refused by the table.
     */
    public function testAllowRuleShapes(): void
    {
        $this->connection->executeStatement("INSERT INTO core_vanilla_quest_rule (note, rule_kind, quest_plugin, quest_editor_id) VALUES ('Rule shape test', 'allow_quest', 'Mod.esp', 'ModQuest')");
        $this->connection->executeStatement("INSERT INTO core_vanilla_quest_rule (note, rule_kind, quest_plugin) VALUES ('Rule shape test', 'allow_plugin', 'Mod.esp')");
        $this->expectException(DriverException::class);
        $this->connection->executeStatement("INSERT INTO core_vanilla_quest_rule (note, rule_kind, quest_plugin, quest_type) VALUES ('Rule shape test', 'allow_plugin', 'Mod.esp', 'side')");
    }

    /**
     * Only this playthrough's runs the game reported inside the window count; a run decision never reported does not.
     */
    public function testRunsSinceCountsRecentRunsOfThePlaythrough(): void
    {
        $this->decision(self::PLAYTHROUGH, 1, 'run', '10 minutes');
        $this->decision(self::PLAYTHROUGH, 2, 'run', '30 minutes');
        $this->decision(self::PLAYTHROUGH, 3, 'run', '2 hours');
        $this->decision(self::PLAYTHROUGH, 4, 'shadow', '1 minute');
        $this->decision(self::OTHER_PLAYTHROUGH, 5, 'run', '1 minute');
        $this->decision(self::PLAYTHROUGH, 6, 'run', '1 minute', false);
        self::assertSame(2, VanillaQuestDecisionDAO::runsSince(self::PLAYTHROUGH, 3600));
        self::assertSame(1, VanillaQuestDecisionDAO::runsSince(self::PLAYTHROUGH, 900));
        self::assertSame(0, VanillaQuestDecisionDAO::runsSince('00000000-0000-4000-8000-000000000000', 3600));

        // The report must name the decision's action ID, and it marks the run once.
        self::assertFalse(VanillaQuestDecisionDAO::markRan(self::PLAYTHROUGH, self::SESSION, 6, self::OTHER_PLAYTHROUGH)['marked']);
        self::assertTrue(VanillaQuestDecisionDAO::markRan(self::PLAYTHROUGH, self::SESSION, 6, self::ACTION)['marked']);
        self::assertFalse(VanillaQuestDecisionDAO::markRan(self::PLAYTHROUGH, self::SESSION, 6, self::ACTION)['marked']);
        self::assertSame(3, VanillaQuestDecisionDAO::runsSince(self::PLAYTHROUGH, 3600));
    }

    /**
     * A decision without a result (every outcome but shadow and run) is stored; the table takes only a JSON object.
     */
    public function testRecordStoresADecisionWithoutResult(): void
    {
        $stored = VanillaQuestDecisionDAO::record(self::PLAYTHROUGH, self::SESSION, 7, [
            'request_id' => 'req', 'mode' => 'shadow', 'outcome' => 'none', 'reason' => 'model_none', 'options_count' => 1,
            'chosen_info' => null, 'chosen_quest' => null, 'probability' => null, 'result' => [],
        ]);
        self::assertSame(VanillaQuestDecisionDAO::ACCEPTED, $stored['outcome']);
        self::assertSame([], $stored['decision']['result']);
    }

    /**
     * Stores one decision row decided the given interval ago; a run the game reported has ran_at then too.
     */
    private function decision(string $playthrough, int $message, string $outcome, string $ago, bool $ran = true): void
    {
        $this->connection->executeStatement(
            'INSERT INTO core_vanilla_quest_decision (playthrough_id, session_id, message_id, request_id, mode, outcome, options_count, result, decided_at, ran_at) '
            . "VALUES (:playthrough, :session, :message, 'req', :mode, :outcome, 1, CAST(:result AS JSONB), CURRENT_TIMESTAMP - CAST(:ago AS INTERVAL), "
            . 'CASE WHEN :ran THEN CURRENT_TIMESTAMP - CAST(:ago AS INTERVAL) END)',
            ['playthrough' => $playthrough, 'session' => self::SESSION, 'message' => $message, 'mode' => $outcome === 'shadow' ? 'shadow' : 'live',
                'outcome' => $outcome, 'ago' => $ago, 'ran' => $ran && $outcome === 'run' ? 'true' : 'false',
                'result' => json_encode($outcome === 'run' ? ['action_id' => self::ACTION] : (object) [])]
        );
    }
}
