<?php

/**
 * Tests stored action metadata: first-write conflicts, sparse false and zero, reset, and an all-or-nothing batch.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionCatalog;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\ActionMetadataEditor;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\ConfirmedTrading;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\GroupOrders;
use Chim\Managers\ActionsManager\GroupWillingness;
use Chim\Managers\ActionsManager\NarratorActions;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\DecisionManager\TypedChoice;
use Chim\Managers\MemoryManager\DialogueIntent;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Tests\MessageHandler\Support\FakeMessageNotifier;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;

final class ActionMetadataPersistenceTest extends TestCase
{
    private ?PostgresTestSchema $schema = null;
    private Connection $connection;

    /**
     * Creates a temporary database, or skips when PostgreSQL is not reachable.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $this->connection = $this->schema->connection;
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /** Each companion keeps their own name and faction restrictions, including targeted follow. */
    public function testGroupOrderEligibility(): void {
        $members = [];
        foreach (['FF000001' => 'Lydia', 'FF000002' => 'Aela'] as $rid => $name) {
            $id = (int) $this->connection->fetchOne(
                "INSERT INTO core_npc (canonical_name, oghma_knowledge_tags, metadata) VALUES (?, ?, '{}') RETURNING character_id",
                [$name, $name === 'Aela' ? 'companions' : 'housecarls']
            );
            $this->connection->insert('core_npc_actor', ['character_id' => $id, 'plugin' => '', 'refid' => $rid]);
            $members[] = ['rid' => $rid, 'character_id' => $id, 'name' => $name, 'orders' => true, 'follow' => true];
        }
        $this->connection->executeStatement(
            "INSERT INTO core_action_custom (owner, action_id, revision, overrides, policy) VALUES "
            . "('core', 'wait_here', 1, '{}', '{\"deny_npcs\":[\"Lydia\"]}'), "
            . "('core', 'follow_actor', 1, '{}', '{\"deny_knowledge_tags\":[\"companions\"]}')"
        );
        $resolve = static fn (array $offer, array $present): array => GroupOrders::roster(
            ['members' => $offer], ['actors' => ['present' => $present], 'gamets' => 1000],
            '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222'
        );
        // Valid IDs alone must not let swapped labels redirect an order or hide a duplicate actor.
        $swapped = $members;
        [$swapped[0]['name'], $swapped[1]['name']] = [$members[1]['name'], $members[0]['name']];
        self::assertSame([], $resolve($swapped, $members));
        self::assertSame([], $resolve($members, [...$members, $members[0]]));
        self::assertSame([], $resolve($members, [...$members, ['rid' => '0xff000001', 'name' => 'Lydia']]));
        $roster = $resolve($members, array_reverse($members));
        self::assertNotContains('wait_here', $roster['n1']['actions']);
        self::assertContains('wait_here', $roster['n2']['actions']);
        self::assertContains('follow_actor', $roster['n1']['actions']);
        self::assertNotContains('follow_actor', $roster['n2']['actions']);
    }

    /** llm.action_fallback_always sends action choices to the chat connector; group decisions keep the decision model first. */
    public function testChatAlwaysAppliesToActionChoicesOnly(): void {
        $connector = fn (string $model): int => (int) $this->connection->fetchOne(
            "INSERT INTO core_llm_connector (label, driver, url, model, provider) VALUES (?, 'openai', 'http://127.0.0.1:9/v1', ?, 'openai') RETURNING id",
            [$model, $model]
        );
        $decision = $connector(\Chim\Drivers\Llm\Drivers\DecisionModelDriver::ROUTER_MODEL);
        $chat = $connector('stub-chat');
        $config = new ConfigManager();
        $config->set(ConfigManager::DECISIONS_ENABLED, true);
        $config->set(ConfigManager::LLM_DECISIONS, $decision);
        $config->set(ConfigManager::ACTION_RESOLUTION_CHAT_CONNECTOR_ID, $chat);
        $config->set(ConfigManager::ACTION_RESOLUTION_CHAT_ALWAYS, true);
        $config = new ConfigManager();
        self::assertSame([null, $chat], ActionResolver::decisionConnectors($config));
        self::assertSame([$decision, $chat], ActionResolver::decisionConnectors($config, false));

        $members = [];
        foreach (['FF000001' => 'Lydia', 'FF000002' => 'Aela'] as $rid => $name) {
            $id = (int) $this->connection->fetchOne(
                "INSERT INTO core_npc (canonical_name, metadata) VALUES (?, '{}') RETURNING character_id", [$name]
            );
            $this->connection->insert('core_npc_actor', ['character_id' => $id, 'plugin' => '', 'refid' => $rid]);
            $members[] = ['rid' => $rid, 'character_id' => $id, 'name' => $name, 'orders' => true];
        }
        $asked = null;
        GroupOrders::plan(
            ['members' => $members], ['actors' => ['present' => $members], 'gamets' => 1000, 'dialogue' => ['text' => 'Everyone wait here.']],
            '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222',
            static fn (): bool => false, static fn (): bool => true,
            static function (string $purpose, string $json, array $questions, array $connectors) use (&$asked): array {
                $asked = $connectors;
                return ['scope' => ['normal' => 100, 'all' => 0]];
            }
        );
        self::assertSame([$decision, $chat], $asked);
    }

    /** A failed decision leaves ordinary dialogue alone. Only a recognized group order needs clarification. */
    public function testGroupPlanRouting(): void {
        $members = [];
        foreach (['FF000001' => 'Lydia', 'FF000002' => 'Aela'] as $rid => $name) {
            $id = (int) $this->connection->fetchOne(
                "INSERT INTO core_npc (canonical_name, metadata) VALUES (?, '{}') RETURNING character_id", [$name]
            );
            $this->connection->insert('core_npc_actor', ['character_id' => $id, 'plugin' => '', 'refid' => $rid]);
            $members[] = ['rid' => $rid, 'character_id' => $id, 'name' => $name, 'orders' => true];
        }
        $plan = static fn (
            array $offer, array $present, \Closure $ask, string $line = 'Everyone wait here.'
        ): ?array => GroupOrders::plan(
            $offer, ['actors' => ['present' => $present], 'gamets' => 1000, 'dialogue' => ['text' => $line]],
            '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222',
            static fn (): bool => false, static fn (): bool => true, $ask
        )[0];
        $offer = ['members' => $members];
        $all = static fn (): array => [
            'scope' => ['normal' => 0, 'all' => 100],
            'n1' => ['wait_here' => 100, 'skip' => 0],
            'n2' => ['wait_here' => 100, 'skip' => 0],
        ];
        self::assertCount(2, $plan($offer, $members, $all));
        // Without a selected group the roster is only the followers: a companion the player picked (crosshair or Scene
        // drawer) is named, and the scope question says an unnamed order is that companion's. A selected group, a client
        // that does not say, or a listener the client chose only because it was nearest keeps the group reading.
        $states = [];
        $questions = [];
        $capture = static function (string $purpose, string $json, array $asked) use (&$states, &$questions): array {
            $states[] = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
            $questions[] = $asked['scope']['instructions'];
            return ['scope' => ['normal' => 100, 'all' => 0]];
        };
        $input = ['actors' => ['present' => $members], 'gamets' => 1000, 'dialogue' => ['text' => 'Come here!']];
        $routed = static fn (?string $reason): array => $reason === null ? $input : $input + ['routing' => ['reason' => $reason]];
        $cases = [
            [['selected' => false], 'crosshair'], [['selected' => false], 'chosen'], [['selected' => true], 'crosshair'],
            [[], 'crosshair'], [['selected' => false], 'nearest'], [['selected' => false], null],
        ];
        foreach ($cases as [$source, $reason]) {
            self::assertNull(GroupOrders::plan(
                $source + $offer, $routed($reason), '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222',
                static fn (): bool => false, static fn (): bool => true, $capture, 'FF000002'
            )[0]);
        }
        foreach ([0, 1] as $index) {
            self::assertSame('Aela', $states[$index]['addressed'] ?? null);
            self::assertStringContainsString('for that companion alone', $questions[$index]);
        }
        foreach ([2, 3, 4, 5] as $index) {
            self::assertArrayNotHasKey('addressed', $states[$index]);
            self::assertStringNotContainsString('for that companion alone', $questions[$index]);
        }
        // A selected group, or a line aimed at nobody, is said to everyone: the model is told an unnamed order is for all.
        foreach ([2, 4] as $index) {
            self::assertSame('all companions', $states[$index]['spoken_to'] ?? null);
            self::assertStringContainsString('speaking to all companions', $questions[$index]);
        }
        foreach ([0, 1, 3, 5] as $index) {
            self::assertArrayNotHasKey('spoken_to', $states[$index]);
            self::assertStringNotContainsString('speaking to all companions', $questions[$index]);
        }
        // A line that names a companion, even by part of the name, keeps the usual questions.
        foreach (['Aela, come here!', 'come here, aela', 'Lydia and Aela, come here!'] as $line) {
            $named = ['dialogue' => ['text' => $line], 'routing' => ['reason' => 'nearest']] + $input;
            GroupOrders::plan(
                ['selected' => false] + $offer, $named, '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222',
                static fn (): bool => false, static fn (): bool => true, $capture, 'FF000002'
            );
            self::assertArrayNotHasKey('spoken_to', end($states), $line);
        }
        $outage = static fn (): array => throw new \RuntimeException('Unavailable');
        self::assertNull($plan($offer, $members, $outage, 'How are you today?'));
        self::assertNull($plan($offer, $members, static fn (): array => []));
        // A failed or empty answer is reported as failed, so an unaimed line can withhold the listener's own orders.
        // A scope of normal is an answer, not a failure.
        $failed = static fn (\Closure $ask): bool => GroupOrders::plan(
            $offer, ['actors' => ['present' => $members], 'gamets' => 1000, 'dialogue' => ['text' => "Let's go."]],
            '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222',
            static fn (): bool => false, static fn (): bool => true, $ask
        )[2];
        self::assertTrue($failed($outage));
        self::assertTrue($failed(static fn (): array => []));
        self::assertFalse($failed(static fn (): array => ['scope' => ['normal' => 100, 'all' => 0]]));
        self::assertTrue(GroupOrders::unaimed(['selected' => false], ['routing' => ['reason' => 'nearest']]));
        self::assertTrue(GroupOrders::unaimed(['selected' => true], ['routing' => ['reason' => 'crosshair']]));
        self::assertFalse(GroupOrders::unaimed(['selected' => false], ['routing' => ['reason' => 'crosshair']]));
        self::assertFalse(GroupOrders::unaimed(['selected' => false], ['routing' => ['reason' => 'chosen']]));
        self::assertFalse(GroupOrders::unaimed([], []));
        self::assertSame([], $plan($offer, $members, static fn (): array => ['scope' => ['normal' => 0, 'all' => 100]]));

        // Match the offered and present labels so only the duplicate-name check can reject these two actors.
        $duplicate = $members;
        $duplicate[1]['name'] = ' LYDIA ';
        foreach ([
            [['members' => $duplicate], $duplicate],
            [$offer, [...$members, ['rid' => '0xff000001', 'name' => 'Lydia']]],
            [$offer + ['overflow' => true], $members],
        ] as [$group, $present]) {
            self::assertSame([], $plan($group, $present, $all));
            self::assertNull($plan($group, $present, static fn (): array => ['scope' => ['normal' => 100, 'all' => 0]]));
        }
    }

    /** Different private memories and personalities produce independent answers before the public reply. */
    public function testPrivateGroupDecisions(): void {
        $roster = [];
        foreach (['Lydia', 'Aela', 'Ria', 'Vilkas', 'Farkas'] as $index => $name) {
            $id = (int) $this->connection->fetchOne(
                "INSERT INTO core_npc (canonical_name, personality, extended_data, metadata) VALUES (?, ?, ?, '{}') RETURNING character_id",
                [$name, "Private $name", json_encode(['middle_term_memory' => [10 => "Memory $name"]])]
            );
            $roster['n' . ($index + 1)] = ['id' => $id, 'rid' => 'FF00000' . $index, 'name' => $name, 'actions' => ['wait_here']];
        }
        $weights = ['scope' => ['all' => 1, 'normal' => 0], 'n4' => ['unavailable' => 1, 'skip' => 0]];
        $weights += array_fill_keys(array_keys($roster), ['wait_here' => 1, 'skip' => 0]);
        $orders = GroupOrders::select($roster, $weights, 0.5);
        $input = ['playthrough_id' => '11111111-1111-4111-8111-111111111111', 'gamets' => 50, 'gametm' => 10,
            'dialogue' => ['text' => 'Everyone wait here.']];
        $input['location'] = ['name' => 'Whiterun', 'hold' => 'Whiterun Hold'];
        $config = new ConfigManager();
        $config->set(ConfigManager::CONTEXT_PROMPT_EXCLUDED_SECTIONS, ['world.location', 'world.hold']);
        $seen = [];
        $ask = static function (array $state) use (&$seen): array {
            $seen[] = $state;
            // Return out of order, with a tie for the companion after an unavailable recipient.
            return [
                'q5' => ['accept' => 50, 'refuse' => 50, 'clarify' => 0],
                'q2' => ['accept' => 0, 'refuse' => 100, 'clarify' => 0],
                'q1' => ['accept' => 100, 'refuse' => 0, 'clarify' => 0],
                'q3' => ['accept' => 0, 'refuse' => 0, 'clarify' => 100],
            ];
        };
        $active = static fn (): bool => true;
        [$accepted, $answers, $refusals] = GroupWillingness::decide(
            $orders, $roster, $input, new DialogueIntent(false), static fn (): bool => false, $active, $ask
        );
        self::assertSame(['Lydia'], array_column($accepted, 'name'));
        self::assertSame(['accept', 'refuse', 'clarify', 'unavailable', 'unknown'], array_column($answers, 'answer'));
        self::assertSame(['FF000001' => $roster['n2']['id']], $refusals);
        self::assertCount(1, $seen);
        self::assertSame($input['dialogue']['text'], $seen[0]['player_line']);
        self::assertSame(['q1', 'q2', 'q3', 'q5'], array_keys($seen[0]['companions']));
        foreach ($seen[0]['companions'] as $context) {
            $name = $context['companion'];
            self::assertArrayNotHasKey('location', $context);
            self::assertSame("Private $name", $context['personality']);
            self::assertSame(["Memory $name"], $context['memories']);
        }
        self::assertStringNotContainsString('Private', json_encode($answers));
        self::assertStringNotContainsString('Memory', json_encode($answers));

        // When planning spent the shared budget, willingness must not start another call.
        $seen = [];
        [$expired] = GroupWillingness::decide(
            $orders, $roster, $input, new DialogueIntent(false), static fn (): bool => false, $active, $ask, hrtime(true)
        );
        self::assertSame([], $expired);
        self::assertSame([], $seen);

        // A replaced load must not send any companion's private context.
        $seen = [];
        $inactive = static fn (): bool => false;
        self::assertSame([[], [], []], GroupWillingness::decide(
            $orders, $roster, $input, new DialogueIntent(false), $inactive, $inactive, $ask
        ));
        self::assertSame([], $seen);

        // Cancellation during the batch discards every acceptance.
        $cancel = static function () use (&$seen): bool {
            return $seen !== [];
        };
        self::assertSame([[], [], []], GroupWillingness::decide(
            $orders, $roster, $input, new DialogueIntent(false), $cancel, $active, $ask
        ));
        self::assertCount(1, $seen);
    }

    /**
     * The first writer of revision 0 stores false and zero. A second writer of revision 0 changes nothing.
     * The reset advances the revision and pre-reset clients stay stale. A stale batch writes nothing.
     */
    public function testRevisionChecksResetAndBatch(): void
    {
        $created = ActionMetadataEditor::answer(
            ['kind' => 'action', 'owner' => 'core', 'id' => 'offer_sale'],
            $this->edit(0, ['enabled' => false, 'max_price' => 0], [])
        );
        $this->assertSame(200, $created['status']);
        $this->assertTrue($created['body']['changed']);
        $this->assertFalse($created['body']['action']['fields']['enabled']['supplied']);
        $this->assertSame(0, $created['body']['action']['fields']['max_price']['supplied']);
        $this->assertSame(1, $created['body']['action']['revision']);
        $stored = json_decode((string) $this->connection->fetchOne(
            'SELECT overrides::text FROM core_action_custom WHERE owner = :owner AND action_id = :id',
            ['owner' => 'core', 'id' => 'offer_sale']
        ), true);
        $this->assertFalse($stored['enabled']);
        $this->assertSame(0, $stored['max_price']);

        $conflict = ActionMetadataEditor::answer(
            ['kind' => 'action', 'owner' => 'core', 'id' => 'offer_sale'],
            $this->edit(0, ['enabled' => true], [])
        );
        $this->assertSame(409, $conflict['status']);
        $this->assertSame('stale_revision', $conflict['body']['error']);
        $this->assertSame(1, $conflict['body']['revision']);
        $this->assertFalse($conflict['body']['action']['fields']['enabled']['effective']);
        $this->assertSame(0, $conflict['body']['action']['fields']['max_price']['effective']);

        $same = ActionMetadataEditor::answer(
            ['kind' => 'action', 'owner' => 'core', 'id' => 'offer_sale'],
            $this->edit(1, ['enabled' => false], [])
        );
        $this->assertSame(200, $same['status']);
        $this->assertFalse($same['body']['changed']);
        $this->assertSame(1, $same['body']['action']['revision']);

        $batch = ActionMetadataEditor::answer(['kind' => 'batch'], $this->edit(0, ['label' => 'Sale'], []));
        $this->assertSame(409, $batch['status']);
        $this->assertSame(0, $batch['body']['index']);
        $this->assertSame('stale_revision', $batch['body']['error']);
        $this->assertSame(1, (int) $this->connection->fetchOne('SELECT revision FROM core_action_custom'));
        $this->assertArrayNotHasKey('label', json_decode((string) $this->connection->fetchOne(
            'SELECT overrides::text FROM core_action_custom'
        ), true));

        $resetField = ActionMetadataEditor::answer(
            ['kind' => 'action', 'owner' => 'core', 'id' => 'offer_sale'],
            $this->edit(1, [], ['max_price'])
        );
        $this->assertTrue($resetField['body']['changed']);
        $this->assertSame(2, $resetField['body']['action']['revision']);
        $this->assertNull($resetField['body']['action']['fields']['max_price']['supplied']);
        $this->assertSame(ConfirmedTrading::MAX_PRICE, $resetField['body']['action']['fields']['max_price']['effective']);
        $this->assertFalse($resetField['body']['action']['fields']['enabled']['supplied']);

        $reset = ActionMetadataEditor::answer(
            ['kind' => 'reset', 'owner' => 'core', 'id' => 'offer_sale'],
            [[
                'owner' => 'core',
                'id' => 'offer_sale',
                'expected_revision' => 2,
                'reset_action' => true,
                'set' => [],
                'reset' => [],
            ]]
        );
        $this->assertTrue($reset['body']['changed']);
        $this->assertSame(3, $reset['body']['action']['revision']);
        $this->assertTrue($reset['body']['action']['fields']['enabled']['effective']);
        $this->assertSame('{}', $this->connection->fetchOne('SELECT overrides::text FROM core_action_custom'));

        $again = ActionMetadataEditor::answer(
            ['kind' => 'reset', 'owner' => 'core', 'id' => 'offer_sale'],
            [[
                'owner' => 'core',
                'id' => 'offer_sale',
                'expected_revision' => 3,
                'reset_action' => true,
                'set' => [],
                'reset' => [],
            ]]
        );
        $this->assertFalse($again['body']['changed']);
        $this->assertSame(3, $again['body']['action']['revision']);
    }

    /**
     * A row the declaration does not own is listed without its values. A bad stored price is not effective,
     * and an unrelated edit preserves the incompatible settings.
     */
    public function testUnownedAndIncompatibleRowsAreReported(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO core_action_custom (owner, action_id, revision, overrides) VALUES "
            . "('legacy', 'dance', 2, '{\"enabled\": false}'::jsonb), "
            . "('core', 'offer_sale', 4, '{\"enabled\": false, \"max_price\": -1, \"note\": \"kept\"}'::jsonb)"
        );
        $list = ActionMetadataEditor::answer(['kind' => 'list'], null);
        $this->assertSame('missing_owner', $list['body']['unowned'][0]['problems'][0]['code']);
        $this->assertSame(['owner', 'id', 'revision', 'problems'], array_keys($list['body']['unowned'][0]));
        $this->assertSame(2, $list['body']['unowned'][0]['revision']);
        $sale = $list['body']['actions'][0];
        $this->assertFalse($sale['fields']['enabled']['supplied']);
        $this->assertNull($sale['fields']['max_price']['supplied']);
        $this->assertSame(ConfirmedTrading::MAX_PRICE, $sale['fields']['max_price']['effective']);
        $this->assertSame(['max_price', 'note'], array_column($sale['problems'], 'field'));

        $edited = ActionMetadataEditor::answer(
            ['kind' => 'action', 'owner' => 'core', 'id' => 'offer_sale'],
            $this->edit(4, ['summary' => 'Sell one apple.'], [])
        );
        $this->assertSame(200, $edited['status']);
        $this->assertSame(5, $edited['body']['action']['revision']);
        $this->assertSame(['max_price', 'note'], array_column($edited['body']['action']['problems'], 'field'));
        $this->assertTrue($edited['body']['action']['has_overrides']);
        $this->assertTrue($edited['body']['action']['sale_blocked_by_invalid_override']);
        $this->assertSame(
            ['note' => 'kept', 'enabled' => false, 'summary' => 'Sell one apple.', 'max_price' => -1],
            json_decode((string) $this->connection->fetchOne(
                "SELECT overrides::text FROM core_action_custom WHERE action_id = 'offer_sale'"
            ), true)
        );

        $catalog = (new ActionCatalog())->read();
        $entry = array_values(array_filter(
            $catalog['builtins'],
            static fn (array $action): bool => $action['id'] === 'offer_sale'
        ))[0];
        $this->assertSame('Offer sale', $entry['label']);
        $this->assertFalse($entry['metadata']['fields']['enabled']['effective']);
        $this->assertSame('Sell one apple.', $entry['metadata']['fields']['summary']['supplied']);
    }

    /**
     * The Actions page names the setting an on action still waits for, and says when no action can be chosen.
     */
    public function testCatalogNamesOtherGatesAndAMissingChooser(): void
    {
        $byId = static fn (array $catalog): array => array_column($catalog['builtins'], null, 'id');
        $catalog = (new ActionCatalog())->read();
        $this->assertSame(['ready' => false, 'reason' => 'no_connector'], $catalog['choosing']);
        $actions = $byId($catalog);
        $this->assertFalse($actions['use_soulgaze']['needs'][0]['ready']);
        $this->assertStringContainsString('#setting-global-actions-use-soulgaze-authorized', $actions['use_soulgaze']['needs'][0]['href']);
        $this->assertFalse($actions['perform_song']['needs'][0]['ready']);
        $this->assertSame([], $actions['travel_to']['needs']);
        $this->assertNull($actions['return_back_home']['needs'][0]['ready']);
        $this->assertSame([], $actions['follow_player']['needs']);
        $this->assertSame('Companion orders', $actions['follow_player']['owner_label']);
        $this->assertSame('Narrator', $actions['narrator_spawn_item']['owner_label']);
        $this->assertSame('NPC Plans', $actions['create_schedule']['owner_label']);
        $this->assertSame('Core', $actions['inspect']['owner_label']);

        $config = new ConfigManager();
        $config->set(ConfigManager::USE_SOULGAZE_AUTHORIZED, true);
        $config->set(ConfigManager::DECISIONS_ENABLED, false);
        $this->assertTrue($byId((new ActionCatalog())->read())['use_soulgaze']['needs'][0]['ready']);
        // With no connector at all, the missing connector is the reason, not the switch.
        $this->assertSame('no_connector', ActionCatalog::choosing($config)['reason']);
    }

    /**
     * A batch of two declared actions that conflicts on the second writes neither change.
     */
    public function testBatchConflictAcrossTwoActionsWritesNothing(): void
    {
        $sale = ActionMetadataEditor::answer(
            ['kind' => 'action', 'owner' => 'core', 'id' => 'offer_sale'],
            [[
                'owner' => 'core',
                'id' => 'offer_sale',
                'expected_revision' => 0,
                'reset_action' => false,
                'set' => ['enabled' => false],
                'reset' => [],
            ]]
        );
        $this->assertSame(200, $sale['status']);

        $batch = ActionMetadataEditor::answer(['kind' => 'batch'], [
            [
                'owner' => 'core',
                'id' => CompanionOrders::ACTION,
                'expected_revision' => 0,
                'reset_action' => false,
                'set' => ['enabled' => false, 'summary' => 'Hold still.'],
                'reset' => [],
            ],
            [
                'owner' => 'core',
                'id' => 'offer_sale',
                'expected_revision' => 0,
                'reset_action' => false,
                'set' => ['label' => 'Changed sale'],
                'reset' => [],
            ],
        ]);
        $this->assertSame(409, $batch['status']);
        $this->assertSame('stale_revision', $batch['body']['error']);
        $this->assertSame(1, $batch['body']['index']);
        $this->assertSame('offer_sale', $batch['body']['id']);
        $this->assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM core_action_custom'));
        $this->assertSame(
            ['enabled' => false],
            json_decode((string) $this->connection->fetchOne(
                "SELECT overrides::text FROM core_action_custom WHERE action_id = 'offer_sale'"
            ), true)
        );
        $this->assertFalse($this->connection->fetchOne(
            "SELECT action_id FROM core_action_custom WHERE action_id = 'wait_here'"
        ));
    }

    /**
     * A missing wait_here row stays enabled. A stored false is the keyed read and the later dispatch read.
     * The sale row is left alone.
     */
    /**
     * The Actions page decides first, then the speaking narrator's own switch can only take narrator actions away:
     * a narrator without it follows the page, one with it off is never offered them, and the global switch off wins.
     */
    public function testNarratorSwitchFollowsTheActionsPage(): void
    {
        $offers = 0;
        $resolver = new ActionResolver(new TypedChoice(enabled: true, confidenceFloor: 0.5,
            decide: static function (string $state, string $instructions, array $criteria) use (&$offers): array {
                $offers++;
                $weights = [];
                foreach (array_keys($criteria) as $key) {
                    $weights[$key] = $key === 'none' ? 0.0 : 1.0;
                }

                return $weights;
            }));
        $messages = new MessageHandler(new FakeMessageNotifier());
        $input = ['action' => 'generate', 'playthrough_id' => '11111111-1111-4111-8111-111111111111',
            'session_id' => '22222222-2222-4222-8222-222222222222', 'operation_id' => '33333333-3333-4333-8333-333333333333',
            NarratorActions::CAPABILITY => [NarratorActions::GIVE_GOLD]];
        $answer = static fn (string $narrator): array => ['narrator_id' => $narrator, 'selected' => $narrator, 'reply' => 'Take it.',
            'history' => [['role' => 'player', 'body' => 'Give me 250 gold.'], ['role' => 'narrator', 'body' => 'Take it.']],
            'narrators' => (object) [
                'a' => ['settings' => ['name' => 'Ava']],
                'b' => ['settings' => ['name' => 'Bryn', NarratorActions::NARRATOR_SWITCH => false]],
                'c' => ['settings' => ['name' => 'Cal', NarratorActions::NARRATOR_SWITCH => true]],
            ]];
        $published = fn (): int => (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM core_message_queue WHERE message_type = ?', [NarratorActions::MESSAGE_TYPE]
        );
        $setEnabled = static function (bool $enabled, int $revision): int {
            $saved = ActionMetadataEditor::answer(
                ['kind' => 'action', 'owner' => 'core', 'id' => NarratorActions::GIVE_GOLD],
                [['owner' => 'core', 'id' => NarratorActions::GIVE_GOLD, 'expected_revision' => $revision,
                    'reset_action' => false, 'set' => ['enabled' => $enabled], 'reset' => []]]
            );

            return $saved['body']['action']['revision'];
        };

        // Off on the Actions page (the shipped default): no narrator is offered it, whatever its own switch says.
        NarratorActions::afterReply($input, $answer('c'), $messages, $resolver);
        self::assertSame([0, 0], [$offers, $published()]);

        $revision = $setEnabled(true, 0);
        NarratorActions::afterReply($input, $answer('a'), $messages, $resolver);
        self::assertSame([1, 1], [$offers, $published()]);
        NarratorActions::afterReply($input, $answer('b'), $messages, $resolver);
        self::assertSame([1, 1], [$offers, $published()]);
        NarratorActions::afterReply($input, $answer('c'), $messages, $resolver);
        self::assertSame([2, 2], [$offers, $published()]);

        // The execute check refuses the same way, and never covers an action outside the narrator scope.
        self::assertFalse(NarratorActions::narratorAllows($answer('b'), 'b', NarratorActions::GIVE_GOLD));
        self::assertTrue(NarratorActions::narratorAllows($answer('a'), 'a', NarratorActions::GIVE_GOLD));
        self::assertTrue(NarratorActions::narratorAllows($answer('b'), 'b', 'wait_here'));

        $setEnabled(false, $revision);
        NarratorActions::afterReply($input, $answer('a'), $messages, $resolver);
        self::assertSame([2, 2], [$offers, $published()]);
    }

    public function testWaitHereKeyedReadFollowsTheStoredEnabledFlag(): void
    {
        $open = CompanionOrders::readPolicy();
        $this->assertNotNull($open);
        $this->assertTrue($open['enabled']);
        $this->assertTrue(CompanionOrders::allowsDispatch());

        $saved = ActionMetadataEditor::answer(
            ['kind' => 'action', 'owner' => 'core', 'id' => 'wait_here'],
            [[
                'owner' => 'core',
                'id' => 'wait_here',
                'expected_revision' => 0,
                'reset_action' => false,
                'set' => ['enabled' => false],
                'reset' => [],
            ]]
        );
        $this->assertSame(200, $saved['status']);
        $closed = CompanionOrders::readPolicy();
        $this->assertNotNull($closed);
        $this->assertFalse($closed['enabled']);
        $this->assertFalse(CompanionOrders::allowsDispatch());
        $sale = ConfirmedTrading::readPolicy();
        $this->assertNotNull($sale);
        $this->assertTrue($sale['enabled']);
    }

    /**
     * A missing go_to_sleep row stays enabled. A stored false is the keyed read and the later dispatch read.
     * Wait and the sale stay enabled. The edited summary is the text both passes would show.
     */
    public function testGoToSleepKeyedReadFollowsTheStoredEnabledFlag(): void
    {
        $open = CompanionOrders::readSleepPolicy();
        $this->assertNotNull($open);
        $this->assertTrue($open['enabled']);
        $this->assertSame('Take a nap in a nearby bed.', $open['summary']);
        $this->assertTrue(CompanionOrders::allowsSleepDispatch());

        $saved = ActionMetadataEditor::answer(
            ['kind' => 'action', 'owner' => 'core', 'id' => 'go_to_sleep'],
            [[
                'owner' => 'core',
                'id' => 'go_to_sleep',
                'expected_revision' => 0,
                'reset_action' => false,
                'set' => ['enabled' => true, 'summary' => 'Rest in a nearby bed.', 'description' => 'Only when the player asks you to nap now.'],
                'reset' => [],
            ]]
        );
        $this->assertSame(200, $saved['status']);
        $edited = CompanionOrders::readSleepPolicy();
        $this->assertNotNull($edited);
        $this->assertTrue($edited['enabled']);
        $this->assertSame('Rest in a nearby bed.', $edited['summary']);
        $this->assertSame('Only when the player asks you to nap now.', $edited['description']);
        $rows = CompanionOrders::sleepRowsForOffer(CompanionOrders::actions(true, true), $edited);
        $sleep = array_column($rows, null, 'name')['go_to_sleep'];
        $this->assertSame('Rest in a nearby bed.', DialogueActions::summarized([$sleep])[0]['description']);
        $this->assertSame('Only when the player asks you to nap now.', DialogueActions::resolvable([$sleep])[0]['description']);

        $closed = ActionMetadataEditor::answer(
            ['kind' => 'action', 'owner' => 'core', 'id' => 'go_to_sleep'],
            [[
                'owner' => 'core',
                'id' => 'go_to_sleep',
                'expected_revision' => $saved['body']['action']['revision'],
                'reset_action' => false,
                'set' => ['enabled' => false],
                'reset' => [],
            ]]
        );
        $this->assertSame(200, $closed['status']);
        $disabled = CompanionOrders::readSleepPolicy();
        $this->assertNotNull($disabled);
        $this->assertFalse($disabled['enabled']);
        $this->assertFalse(CompanionOrders::allowsSleepDispatch());
        $this->assertTrue(CompanionOrders::allowsDispatch());
        $wait = CompanionOrders::readPolicy();
        $this->assertNotNull($wait);
        $this->assertTrue($wait['enabled']);
        $this->assertNotContains('go_to_sleep', array_column(CompanionOrders::sleepRowsForOffer($rows, $disabled), 'name'));
    }

    /**
     * @param array<string, mixed> $set
     * @param list<string> $reset
     * @return list<array{owner: string, id: string, expected_revision: int, reset_action: bool, set: array<string, mixed>, reset: list<string>}>
     */
    private function edit(int $revision, array $set, array $reset): array
    {
        return [[
            'owner' => 'core',
            'id' => 'offer_sale',
            'expected_revision' => $revision,
            'reset_action' => false,
            'set' => $set,
            'reset' => $reset,
        ]];
    }
}
