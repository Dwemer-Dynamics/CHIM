<?php

/**
 * Server actions: an action runs execute(), bad arguments do not, and a failed registration drops its names.
 */
declare(strict_types=1);

namespace Chim\Tests\Plugins;

use Chim\Managers\ActionsManager\ActionMetadata;
use Chim\Managers\ActionsManager\ActionMetadataEditor;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\TurnActionSet;
use Chim\Managers\PluginManager\Api\ActionArgument;
use Chim\Managers\PluginManager\Api\ActionCall;
use Chim\Managers\PluginManager\Api\ActionContract;
use Chim\Managers\PluginManager\Api\ActionMetadataOptIn;
use Chim\Managers\PluginManager\Api\ActionMetadataValue;
use Chim\Managers\PluginManager\Api\ActionOutcome;
use Chim\Managers\PluginManager\Api\ActionProvider;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\DialogueReplyPayload;
use Chim\Managers\PluginManager\PluginFailures;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\PluginManager\PluginRegistry;
use Chim\Managers\PluginManager\HostContext;
use Chim\Managers\PluginManager\HostRegistrar;
use Chim\Managers\PluginManager\ManifestReader;
use Chim\Tests\Plugins\Support\FixtureLog;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class VersionedActionTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/Fixtures/plugins';

    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';

    // A manifest "actions" entry with every default: offered to NPCs and followers, no cooldown, no game script.
    private const OFFERED = [
        'cooldown_seconds' => 0, 'cooldown_scope' => 'actor', 'available_to' => ['npc', 'follower'], 'confirmation' => 'none', 'script' => null,
    ];

    private string $registryFile;

    /** @var list<array{string, string}> */
    private array $failures = [];

    private ?PostgresTestSchema $schema = null;

    protected function setUp(): void
    {
        FixtureLog::reset();
        $this->failures = [];
        $this->registryFile = sys_get_temp_dir() . '/chim-registry-' . bin2hex(random_bytes(4)) . '.php';
    }

    protected function tearDown(): void
    {
        ActionMetadata::clearRegisteredCatalog();
        TurnActionSet::beginOffers();
        TurnActionSet::authoritative([]);
        $this->schema?->drop();
        $this->schema = null;
        @unlink($this->registryFile);
    }

    /**
     * An action without arguments offers its description with no arguments and runs execute().
     */
    public function testActionWithoutArgumentsRunsExecute(): void
    {
        $host = $this->host(['watcher']);
        TurnActionSet::beginOffers();
        $payload = $host->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, $this->context(7, [
            ['name' => 'Follow', 'description' => 'Follow the player.'],
        ]));
        $rows = TurnActionSet::authoritative([['name' => 'Follow', 'description' => 'Follow the player.']]);
        $reply = new DialogueReplyPayload('r', ['message' => 'Listen.', 'action' => 'ShareRumor', 'action_target' => 12]);

        $contract = $host->registeredAction('ShareRumor');
        self::assertNotNull($contract);
        self::assertNull($contract->metadata);
        self::assertSame('watcher/ShareRumor', $contract->scopedId());
        self::assertSame('owner/ShareRumor', $contract->withOwner('owner')->scopedId());
        self::assertSame(ActionContract::VERSION, $contract->version);
        self::assertSame($rows, $payload->sections['actions']);
        self::assertSame([], $rows[1]['arguments']);
        self::assertSame('Listen. *whispers*', $host->invokeOfferedAction($reply)->message());
        self::assertSame([], $this->failures);
    }

    /**
     * A value the declaration does not allow clears the action and does not run the handler.
     */
    public function testInvalidArgumentsDoNotRunTheHandler(): void
    {
        $host = $this->host(['alpha']);
        $registrar = new HostRegistrar(
            $host,
            new HostContext('probe', '1.0.0', []),
            [Hooks::DIALOGUE_CONTEXT_SECTIONS],
            ['Probe' => self::OFFERED],
        );
        $registrar->action(new class implements ActionProvider {
            public function name(): string
            {
                return 'Probe';
            }

            public function description(ContextSectionsPayload $context): ?string
            {
                return 'Look once.';
            }

            public function declaration(): ActionContract
            {
                return ActionContract::server('Probe', [
                    ActionArgument::enum('target', true, 'Who you tell.', ['Lydia', 'Balgruuf']),
                    new ActionArgument('amount', 'date', false, 'How many.'),
                    ActionArgument::string('Mode', false, 'How you say it.'),
                ], [ActionContract::CAPABILITY_CLIENT_RPC]);
            }

            public function execute(ActionCall $call): ActionOutcome
            {
                FixtureLog::$events[] = 'probe';

                return ActionOutcome::accepted($call->reply->message());
            }
        });

        TurnActionSet::beginOffers();
        $payload = $host->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, $this->context(7, []));
        $rows = TurnActionSet::authoritative([]);
        $row = $rows[0];
        $contract = $host->registeredAction('Probe');
        self::assertNotNull($contract);
        self::assertSame($rows, $payload->sections['actions']);
        self::assertSame(['target' => 'Who you tell. One of: Lydia, Balgruuf.'], $row['arguments']);
        self::assertSame('Look once.', $row['description']);
        self::assertSame(
            ' Reply fields: action_target: Who you tell. One of: Lydia, Balgruuf.',
            ActionContract::singleStepArguments($row['arguments'])
        );
        self::assertStringNotContainsString('client_rpc', $row['description']);
        self::assertStringNotContainsString('amount', $row['description']);
        $unsupported = implode("\n", $contract->unsupported());
        self::assertStringContainsString('does not call the game', $unsupported);
        self::assertStringContainsString("type 'date'", $unsupported);
        self::assertStringContainsString("Argument 'Mode' is not offered.", $unsupported);
        self::assertArrayNotHasKey('action_args', $row);

        foreach ([null, '', 'Ulfric', str_repeat('a', 201)] as $target) {
            $data = ['message' => 'Listen.', 'action' => 'Probe'];
            if ($target !== null) {
                $data['action_target'] = $target;
            }
            $reply = $host->invokeOfferedAction(new DialogueReplyPayload('r', $data));
            self::assertSame('', $reply->data['action']);
            self::assertSame('Listen.', $reply->message());
        }
        $numeric = $host->invokeOfferedAction(new DialogueReplyPayload('r', [
            'message' => 'Listen.',
            'action' => 'Probe',
            'action_target' => 3,
        ]));
        self::assertSame('', $numeric->data['action']);
        self::assertSame([], FixtureLog::$events);
        self::assertSame([], $this->failures);
    }

    /**
     * Typed arguments are listed on the action's line, checked from action_args, and handed to execute() typed.
     */
    public function testTypedArgumentsAreCheckedBeforeTheHandler(): void
    {
        $host = $this->host(['alpha']);
        $registrar = new HostRegistrar(
            $host,
            new HostContext('dancer', '1.0.0', []),
            [Hooks::DIALOGUE_CONTEXT_SECTIONS],
            ['Dance' => self::OFFERED],
        );
        $registrar->action(new class implements ActionProvider {
            public function name(): string
            {
                return 'Dance';
            }

            public function description(ContextSectionsPayload $context): ?string
            {
                return 'Dance for the listener.';
            }

            public function declaration(): ActionContract
            {
                return ActionContract::server('Dance', [
                    ActionArgument::integer('speed', true, 'How fast.', 1, 3),
                    ActionArgument::enum('style', false, 'Which dance.', ['slow', 'fast'], 'slow'),
                    ActionArgument::boolean('loud', false, 'Sing along.'),
                ]);
            }

            public function execute(ActionCall $call): ActionOutcome
            {
                FixtureLog::$events[] = json_encode($call->arguments);

                return ActionOutcome::accepted();
            }
        });

        TurnActionSet::beginOffers();
        $host->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, $this->context(7, []));
        $row = TurnActionSet::authoritative([])[0];
        self::assertSame([], $row['arguments']);
        self::assertSame(
            ' action_args: speed (whole number from 1 to 3, required): How fast.; style (one of slow, fast, default slow): Which dance.; '
                . 'loud (true or false): Sing along.',
            ActionContract::typedArguments($row['action_args'])
        );

        foreach (['speed=2; style=FAST; loud=yes', '{"speed": 3}', 'speed=9', 'style=fast', 'speed=2; style=waltz', 'speed'] as $args) {
            $host->invokeOfferedAction(new DialogueReplyPayload('r', ['message' => 'Watch.', 'action' => 'Dance', 'action_args' => $args]));
        }
        self::assertSame(['{"speed":2,"style":"fast","loud":true}', '{"speed":3,"style":"slow"}'], FixtureLog::$events);
        self::assertSame([], $this->failures);
    }

    /**
     * invokeOfferedAction checks the named target, runs the server handler, and leaves outcome data off the reply.
     */
    public function testExplicitInvokeBindsTheOfferedTarget(): void
    {
        $host = $this->host(['share-rumor']);
        TurnActionSet::beginOffers();
        $payload = $host->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, $this->context(7, []));
        $rows = TurnActionSet::authoritative([]);
        $contract = $host->registeredAction('PassRumor');

        self::assertNotNull($contract);
        self::assertSame('share-rumor/PassRumor', $contract->scopedId());
        self::assertSame(ActionContract::VERSION, $contract->version);
        self::assertSame(ActionContract::EXECUTION_SERVER, $contract->execution);
        self::assertNull($contract->metadata);
        self::assertNull(ActionMetadata::definition('share-rumor', 'PassRumor'));
        self::assertSame($rows, $payload->sections['actions']);
        self::assertSame(['target' => 'The name of the person you tell.'], $rows[0]['arguments']);
        self::assertSame(
            ['action' => 'PassRumor', 'action_target' => 'Lydia'],
            ActionResolver::fieldsFor(
                ['action' => 'PassRumor', 'target' => 'Lydia', 'item' => 'dragons', 'amount' => 4],
                ['PassRumor' => $rows[0]],
                [],
                []
            )
        );

        $reply = $host->invokeOfferedAction(new DialogueReplyPayload('r', [
            'message' => 'Listen.',
            'action' => 'PassRumor',
            'action_target' => ' Lydia ',
        ]));
        self::assertSame('Listen. (Lydia)', $reply->message());
        self::assertSame('PassRumor', $reply->data['action']);
        self::assertArrayNotHasKey('told', $reply->data);
        self::assertSame([], $this->failures);

        try {
            ActionOutcome::accepted('Hi', ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9]);
            self::fail('Nine data entries are outside the outcome bound.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    /**
     * A second registration of the same wire name is refused, and a refused declaration does not keep the names it claimed.
     */
    public function testBlankActionOutcomeCannotReplaceTheSpokenLine(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ActionOutcome::accepted(" \t\r\n");
    }

    public function testDuplicateNamesAreRejectedAndAFailedRegistrationReleasesThem(): void
    {
        $host = $this->host(['share-rumor', 'bad-action']);
        TurnActionSet::beginOffers();
        $host->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, $this->context(7, []));
        $registrar = new HostRegistrar(
            $host,
            new HostContext('other', '1.0.0', []),
            [Hooks::DIALOGUE_CONTEXT_SECTIONS],
            ['PassRumor' => self::OFFERED, 'BreakWire' => self::OFFERED, 'Counted' => self::OFFERED],
        );
        $registrar->action(new class implements ActionProvider {
            public function name(): string
            {
                return 'PassRumor';
            }

            public function description(ContextSectionsPayload $context): ?string
            {
                return 'A second copy.';
            }

            public function declaration(): ActionContract
            {
                return ActionContract::server('PassRumor');
            }

            public function execute(ActionCall $call): ActionOutcome
            {
                return ActionOutcome::accepted('second');
            }
        });

        $reply = $host->invokeOfferedAction(new DialogueReplyPayload('r', [
            'message' => 'Listen.',
            'action' => 'PassRumor',
            'action_target' => 'Lydia',
        ]));
        self::assertSame('Listen. (Lydia)', $reply->message());
        self::assertSame('share-rumor/PassRumor', $host->registeredAction('PassRumor')?->scopedId());
        self::assertFalse($host->claimActionName('other', 'PassRumor'));

        try {
            $registrar->action(new class implements ActionProvider {
                public function name(): string
                {
                    return 'BreakWire';
                }

                public function description(ContextSectionsPayload $context): ?string
                {
                    return 'Mismatched.';
                }

                public function declaration(): ActionContract
                {
                    return ActionContract::server('OtherName');
                }

                public function execute(ActionCall $call): ActionOutcome
                {
                    return ActionOutcome::accepted();
                }
            });
            self::fail('A wire name that does not match name() is refused.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('OtherName', $exception->getMessage());
        }
        self::assertTrue($host->claimActionName('later', 'BreakWire'));

        try {
            $registrar->action(new class implements ActionProvider {
                public function name(): string
                {
                    return 'Counted';
                }

                public function description(ContextSectionsPayload $context): ?string
                {
                    return 'Needs a count.';
                }

                public function declaration(): ActionContract
                {
                    return ActionContract::server('Counted', [
                        new ActionArgument('amount', 'date', true, 'How many.'),
                    ]);
                }

                public function execute(ActionCall $call): ActionOutcome
                {
                    return ActionOutcome::accepted();
                }
            });
            self::fail('A required argument the server cannot check is refused.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('cannot check', $exception->getMessage());
        }
        self::assertTrue($host->claimActionName('later', 'Counted'));

        self::assertNull($host->registeredAction('KeepMe'));
        self::assertNull($host->registeredAction('BreakMe'));
        self::assertTrue($host->claimActionName('later', 'KeepMe'));
        self::assertTrue($host->claimActionName('later', 'BreakMe'));
        self::assertSame('Listen.', $host->invokeOfferedAction(new DialogueReplyPayload('r', [
            'message' => 'Listen.',
            'action' => 'KeepMe',
        ]))->message());
        self::assertStringContainsString("Execution 'client' is not offered", $this->failures[0][1]);
        self::assertSame('bad-action', $this->failures[0][0]);
    }

    /**
     * Two wire names that differ only by case stay two actions, and a value the handler cannot receive is not registered.
     */
    public function testOptInKeepsDistinctIdsAndRefusesValuesTheHandlerCannotReceive(): void
    {
        $host = $this->host(['alpha']);
        $registrar = new HostRegistrar(
            $host,
            new HostContext('rumor-desk', '1.0.0', []),
            [Hooks::DIALOGUE_CONTEXT_SECTIONS],
            ['TellSecret' => self::OFFERED, 'tellsecret' => self::OFFERED, 'CountedHint' => self::OFFERED, 'EnabledHint' => self::OFFERED],
        );
        $registrar->action($this->optedProvider('TellSecret', 'Tell a secret.'));
        $registrar->action($this->optedProvider('tellsecret', 'tell a secret.'));

        $secret = ActionMetadata::definition('rumor-desk', 'TellSecret');
        $lower = ActionMetadata::definition('rumor-desk', 'tellsecret');
        self::assertNotNull($secret);
        self::assertNotNull($lower);
        self::assertSame('TellSecret', $secret['id']);
        self::assertSame('TellSecret', $secret['protocol_name']);
        self::assertSame('tellsecret', $lower['id']);
        self::assertNull(ActionMetadata::definition('rumor_desk', 'TellSecret'));
        self::assertNotNull($host->registeredAction('TellSecret')?->metadata);
        self::assertNotSame($secret['id'], $lower['id']);

        try {
            $registrar->action($this->refusedProvider('CountedHint', new ActionMetadataValue('count', 'float', 1)));
            self::fail('A typed value the handler is not given is refused.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('float', $exception->getMessage());
        }
        self::assertTrue($host->claimActionName('later', 'CountedHint'));
        self::assertNull(ActionMetadata::definition('rumor-desk', 'CountedHint'));

        try {
            $registrar->action($this->refusedProvider('EnabledHint', ActionMetadataValue::boolean('enabled', false)));
            self::fail('A typed value cannot replace enabled.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('enabled', $exception->getMessage());
        }
        self::assertTrue($host->claimActionName('later', 'EnabledHint'));
    }

    /**
     * A stored description and typed value change the live offer, and a disabled or rejected value does not run.
     */
    public function testStoredOwnerMetadataChangesTheOfferAndBlocksAStaleChoice(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $connection = $this->schema->connection;
        $connection->executeStatement(
            "INSERT INTO core_action_custom (owner, action_id, revision, overrides) "
            . "VALUES ('rumor-desk', 'tellsecret', 1, '{}'::jsonb)"
        );

        $host = $this->host(['alpha']);
        $registrar = new HostRegistrar(
            $host,
            new HostContext('rumor-desk', '1.0.0', []),
            [Hooks::DIALOGUE_CONTEXT_SECTIONS],
            ['TellSecret' => self::OFFERED],
        );
        $registrar->action($this->optedProvider('TellSecret', 'Tell a secret.'));
        self::assertNull(ActionMetadataEditor::readPath(['rumor-desk', 'tellsecret']));
        $path = ActionMetadataEditor::readPath(['rumor-desk', 'TellSecret']);
        self::assertSame(['kind' => 'action', 'owner' => 'rumor-desk', 'id' => 'TellSecret'], $path);

        $list = ActionMetadataEditor::answer(['kind' => 'list'], null);
        self::assertContains('TellSecret', array_column($list['body']['actions'], 'id'));
        self::assertNotContains('tellsecret', array_column($list['body']['actions'], 'id'));
        self::assertSame('tellsecret', $list['body']['unowned'][0]['id']);
        self::assertSame('rumor-desk', $list['body']['unowned'][0]['owner']);

        $changes = ActionMetadataEditor::readBody((string) json_encode([
            'expected_revision' => 0,
            'set' => ['description' => 'Whisper it.', 'repeats' => 2],
            'reset' => [],
        ]), $path);
        $written = ActionMetadataEditor::answer($path, $changes);
        self::assertSame(200, $written['status']);
        self::assertSame('Whisper it.', $written['body']['action']['fields']['description']['effective']);
        self::assertSame(2, $written['body']['action']['fields']['repeats']['effective']);
        self::assertSame('TellSecret', $connection->fetchOne(
            "SELECT action_id FROM core_action_custom WHERE owner = :owner AND action_id = :id",
            ['owner' => 'rumor-desk', 'id' => 'TellSecret']
        ));

        $stale = ActionMetadataEditor::answer($path, [[
            'owner' => 'rumor-desk',
            'id' => 'TellSecret',
            'expected_revision' => 0,
            'reset_action' => false,
            'set' => ['description' => 'Too late.'],
            'reset' => [],
        ]]);
        self::assertSame(409, $stale['status']);
        self::assertSame('Whisper it.', $stale['body']['action']['fields']['description']['effective']);

        TurnActionSet::beginOffers();
        $host->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, $this->context(7, []));
        $offered = TurnActionSet::authoritative([]);
        $byName = [];
        foreach ($offered as $row) {
            $byName[$row['name']] = $row['description'];
        }
        self::assertSame('Whisper it.', $byName['TellSecret'] ?? null);
        self::assertArrayNotHasKey('tellsecret', $byName);
        foreach ($offered as $row) {
            self::assertArrayNotHasKey('owner', $row);
            self::assertArrayNotHasKey('revision', $row);
        }
        $admitted = $this->admitted('TellSecret');
        self::assertIsArray($admitted);
        self::assertSame('rumor-desk', $admitted['owner']);
        self::assertIsInt($admitted['revision']);
        FixtureLog::reset();
        $reply = $this->invokeAdmitted($host, [
            'message' => 'Listen.',
            'action' => 'TellSecret',
            'action_target' => 'Lydia',
        ], $admitted);
        self::assertSame('Listen. (Lydia!!)', $reply->message());
        self::assertSame(['TellSecret'], FixtureLog::$events);

        $disabled = ActionMetadataEditor::answer($path, [[
            'owner' => 'rumor-desk',
            'id' => 'TellSecret',
            'expected_revision' => 1,
            'reset_action' => false,
            'set' => ['enabled' => false],
            'reset' => [],
        ]]);
        self::assertSame(200, $disabled['status']);
        TurnActionSet::beginOffers();
        $host->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, $this->context(7, []));
        self::assertNotContains('TellSecret', array_column(TurnActionSet::authoritative([]), 'name'));
        FixtureLog::reset();
        $blocked = $this->invokeAdmitted($host, [
            'message' => 'Listen.',
            'action' => 'TellSecret',
            'action_target' => 'Lydia',
        ], $admitted);
        self::assertSame('', $blocked->data['action']);
        self::assertSame('Listen.', $blocked->message());
        self::assertSame([], FixtureLog::$events);

        $connection->executeStatement(
            "UPDATE core_action_custom SET overrides = '{\"repeats\": 9}'::jsonb "
            . "WHERE owner = 'rumor-desk' AND action_id = 'TellSecret'"
        );
        TurnActionSet::beginOffers();
        $host->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, $this->context(7, []));
        self::assertNotContains('TellSecret', array_column(TurnActionSet::authoritative([]), 'name'));
        FixtureLog::reset();
        $staleChoice = $this->invokeAdmitted($host, [
            'message' => 'Listen.',
            'action' => 'TellSecret',
            'action_target' => 'Lydia',
        ], $admitted);
        self::assertSame('', $staleChoice->data['action']);
        self::assertSame('Listen.', $staleChoice->message());
        self::assertSame([], FixtureLog::$events);

        $reset = ActionMetadataEditor::answer(['kind' => 'reset', 'owner' => 'rumor-desk', 'id' => 'TellSecret'], [[
            'owner' => 'rumor-desk',
            'id' => 'TellSecret',
            'expected_revision' => 2,
            'reset_action' => true,
            'set' => [],
            'reset' => [],
        ]]);
        self::assertSame(200, $reset['status']);
        self::assertSame('Tell a secret.', $reset['body']['action']['fields']['description']['effective']);
        self::assertSame(0, $reset['body']['action']['fields']['repeats']['effective']);
        TurnActionSet::beginOffers();
        $host->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, $this->context(7, []));
        $restored = TurnActionSet::authoritative([]);
        $restoredByName = [];
        foreach ($restored as $row) {
            $restoredByName[$row['name']] = $row['description'];
        }
        self::assertSame('Tell a secret.', $restoredByName['TellSecret'] ?? null);
        $restoredAdmission = $this->admitted('TellSecret');
        self::assertIsArray($restoredAdmission);
        self::assertSame('rumor-desk', $restoredAdmission['owner']);
        self::assertIsInt($restoredAdmission['revision']);
        self::assertNotSame($admitted['revision'], $restoredAdmission['revision']);
        TurnActionSet::beginOffers();
        $host->filter(
            Hooks::DIALOGUE_CONTEXT_SECTIONS,
            new ContextSectionsPayload(self::PLAYTHROUGH, null, 0, null, ['actions' => [['name' => 'TellSecret', 'description' => 'Already listed.']]])
        );
        self::assertNotContains('TellSecret', array_column(TurnActionSet::authoritative([]), 'name'));
        FixtureLog::reset();
        $again = $this->invokeAdmitted($host, [
            'message' => 'Listen.',
            'action' => 'TellSecret',
            'action_target' => 'Lydia',
        ], $restoredAdmission);
        self::assertSame('Listen. (Lydia)', $again->message());
        self::assertSame(['TellSecret'], FixtureLog::$events);
    }

    /**
     * An offer admits the policy it showed. A later edit of that policy clears the old choice,
     * and the next offer runs the new one.
     */
    public function testStaleProviderRevisionClearsTheOfferedAction(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $host = $this->host(['alpha']);
        $registrar = new HostRegistrar(
            $host,
            new HostContext('fixture-owner', '1.0.0', []),
            [Hooks::DIALOGUE_CONTEXT_SECTIONS],
            ['FixtureAction' => self::OFFERED],
        );
        $provider = new class implements ActionProvider {
            /** @var list<array{0: string, 1: int}> */
            public array $seen = [];

            public function name(): string
            {
                return 'FixtureAction';
            }

            public function description(ContextSectionsPayload $context): ?string
            {
                return 'Allowed.';
            }

            public function declaration(): ActionContract
            {
                return ActionContract::server($this->name(), metadata: new ActionMetadataOptIn(
                    'Default summary',
                    'Default description',
                    values: [ActionMetadataValue::integer('limit', 2, 1, 5)],
                ));
            }

            public function execute(ActionCall $call): ActionOutcome
            {
                $limit = $call->settings['limit'] ?? 0;
                $this->seen[] = [$call->id, is_int($limit) ? $limit : 0];

                return ActionOutcome::accepted('executed');
            }
        };
        $registrar->action($provider);
        $path = ActionMetadataEditor::readPath(['fixture-owner', 'FixtureAction']);
        self::assertNotNull($path);
        $reply = ['message' => 'Reply', 'action' => 'FixtureAction'];
        $offer = function () use ($host): array {
            TurnActionSet::beginOffers();
            $payload = $host->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, $this->context(7, []));
            $rows = TurnActionSet::authoritative([]);

            return [
                'rows' => $rows,
                'same_as_hook' => $payload->sections['actions'] === $rows,
                'admitted' => TurnActionSet::admittedFor($rows),
            ];
        };

        $defaults = $offer();
        self::assertSame('Default description', $defaults['rows'][0]['description']);
        self::assertSame(200, ActionMetadataEditor::answer($path, ActionMetadataEditor::readBody((string) json_encode([
            'expected_revision' => 0,
            'set' => ['description' => 'Edited action', 'limit' => 4],
            'reset' => [],
        ]), $path))['status']);
        $offered = $offer();
        self::assertTrue($offered['same_as_hook']);
        self::assertSame(['name', 'description', 'arguments'], array_keys($offered['rows'][0]));
        self::assertSame('Edited action', $offered['rows'][0]['description']);
        $atFour = $offered['admitted']['FixtureAction'] ?? null;
        self::assertIsArray($atFour);
        self::assertSame('fixture-owner', $atFour['owner']);
        self::assertIsInt($atFour['revision']);
        $ran = $this->invokeAdmitted($host, $reply, $atFour);
        self::assertSame('FixtureAction', $ran->data['action']);
        self::assertSame([['fixture-owner/FixtureAction', 4]], $provider->seen);
        self::assertSame('Edited action', $offer()['rows'][0]['description']);
        self::assertSame(200, ActionMetadataEditor::answer($path, ActionMetadataEditor::readBody((string) json_encode([
            'expected_revision' => 1,
            'set' => ['limit' => 5],
            'reset' => [],
        ]), $path))['status']);
        $stale = $this->invokeAdmitted($host, $reply, $atFour);
        self::assertSame('', $stale->data['action']);
        self::assertSame('Reply', $stale->message());
        self::assertCount(1, $provider->seen);
        $fresh = $offer();
        $atFive = $fresh['admitted']['FixtureAction'] ?? null;
        self::assertIsArray($atFive);
        self::assertSame('fixture-owner', $atFive['owner']);
        self::assertIsInt($atFive['revision']);
        self::assertNotSame($atFour['revision'], $atFive['revision']);
        $again = $this->invokeAdmitted($host, $reply, $atFive);
        self::assertSame('FixtureAction', $again->data['action']);
        self::assertSame([
            ['fixture-owner/FixtureAction', 4],
            ['fixture-owner/FixtureAction', 5],
        ], $provider->seen);
        $replaced = $this->invokeAdmitted($host, $reply, ['owner' => 'other-owner', 'revision' => $atFive['revision']]);
        self::assertSame('', $replaced->data['action']);
        self::assertSame('Reply', $replaced->message());
        $missing = $this->invokeAdmitted($host, $reply, null);
        self::assertSame('', $missing->data['action']);
        self::assertSame('Reply', $missing->message());
        self::assertCount(2, $provider->seen);
        self::assertSame(200, ActionMetadataEditor::answer($path, ActionMetadataEditor::readBody((string) json_encode([
            'expected_revision' => 2,
            'set' => ['enabled' => false],
            'reset' => [],
        ]), $path))['status']);
        $disabled = $this->invokeAdmitted($host, $reply, $atFive);
        self::assertSame('', $disabled->data['action']);
        self::assertSame('Reply', $disabled->message());
        self::assertCount(2, $provider->seen);
        self::assertSame([], $offer()['rows']);
    }

    /**
     * Builds one opted-in action whose description default is $line and whose repeats value starts at 0.
     */
    private function optedProvider(string $name, string $description): ActionProvider
    {
        return new class($name, $description) implements ActionProvider {
            public function __construct(private readonly string $action, private readonly string $line)
            {
            }

            public function name(): string
            {
                return $this->action;
            }

            public function description(ContextSectionsPayload $context): ?string
            {
                return $context->npcCharacterId === null ? null : 'from-provider';
            }

            public function declaration(): ActionContract
            {
                return ActionContract::server($this->action, [
                    ActionArgument::string('target', false, 'Who hears it.'),
                ], [], new ActionMetadataOptIn(
                    'One short secret.',
                    $this->line,
                    true,
                    [ActionMetadataValue::integer('repeats', 0, 0, 3)],
                ));
            }

            public function execute(ActionCall $call): ActionOutcome
            {
                $repeats = $call->settings['repeats'] ?? 0;
                FixtureLog::$events[] = $this->action;
                $marks = is_int($repeats) && $repeats > 0 ? str_repeat('!', $repeats) : '';
                $target = $call->arguments['target'] ?? '';

                return ActionOutcome::accepted($call->reply->message() . ' (' . $target . $marks . ')');
            }
        };
    }

    /**
     * Builds an action whose opt-in value is not one the handler can receive.
     */
    private function refusedProvider(string $name, ActionMetadataValue $value): ActionProvider
    {
        return new class($name, $value) implements ActionProvider {
            public function __construct(private readonly string $action, private readonly ActionMetadataValue $value)
            {
            }

            public function name(): string
            {
                return $this->action;
            }

            public function description(ContextSectionsPayload $context): ?string
            {
                return 'Hint.';
            }

            public function declaration(): ActionContract
            {
                return ActionContract::server($this->action, [], [], new ActionMetadataOptIn(
                    'A hint.',
                    'Give a hint.',
                    true,
                    [$this->value],
                ));
            }

            public function execute(ActionCall $call): ActionOutcome
            {
                return ActionOutcome::accepted($call->reply->message());
            }
        };
    }

    /**
     * Builds a host for the given fixtures.
     *
     * @param list<string> $ids
     */
    private function host(array $ids): PluginHost
    {
        $reader = new ManifestReader();
        $manifests = array_map(static fn (string $id) => $reader->read(self::FIXTURES . '/' . $id), $ids);
        PluginRegistry::build($manifests, [], self::FIXTURES)->writeTo($this->registryFile);

        return new PluginHost(PluginRegistry::load($this->registryFile), self::FIXTURES, $this->failureCounter());
    }

    /**
     * Returns the owner and revision the last authoritative offer admitted for one wire name.
     *
     * @return array{owner: string, revision: int}|null
     */
    private function admitted(string $name): ?array
    {
        $binding = TurnActionSet::admittedFor([['name' => $name]])[$name] ?? null;

        return is_array($binding) ? $binding : null;
    }

    /**
     * Invokes with the admission copied from the offer, the same arguments the dialogue request passes.
     *
     * @param array<string, mixed> $data
     * @param array{owner: string, revision: int}|null $admitted
     */
    private function invokeAdmitted(PluginHost $host, array $data, ?array $admitted): DialogueReplyPayload
    {
        return $host->invokeOfferedAction(
            new DialogueReplyPayload('r', $data),
            is_array($admitted) ? $admitted['owner'] : null,
            is_array($admitted) ? $admitted['revision'] : null,
        );
    }

    /**
     * Returns the context payload one offer is decided from.
     *
     * @param list<array<string, mixed>> $actions
     */
    private function context(int $npcId, array $actions): ContextSectionsPayload
    {
        return new ContextSectionsPayload(self::PLAYTHROUGH, $npcId, 0, null, ['actions' => $actions]);
    }

    /**
     * Returns a failure counter that remembers the plugin and the message.
     */
    private function failureCounter(): PluginFailures
    {
        return new class ($this) implements PluginFailures {
            public function __construct(private readonly VersionedActionTest $test)
            {
            }

            public function record(string $id, string $error): bool
            {
                return $this->test->countFailure($id, $error);
            }
        };
    }

    /**
     * Records a failure for the fake counter. The plugin is not switched off.
     */
    public function countFailure(string $id, string $error): bool
    {
        $this->failures[] = [$id, $error];

        return false;
    }
}
