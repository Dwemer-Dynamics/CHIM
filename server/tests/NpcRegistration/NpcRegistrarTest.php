<?php

/**
 * Tests registering NPCs from the game and pushing the result to the DLL.
 */
declare(strict_types=1);

namespace Chim\Tests\NpcRegistration;

use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcActor;
use Chim\Managers\NpcRegistration\NpcManagementPolicy;
use Chim\Managers\NpcRegistration\NpcRegistrar;
use Chim\Managers\NpcRegistration\NpcRegistrationRequest;
use Chim\Managers\NpcRegistration\NpcRegistrationResult;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Tests\MessageHandler\Support\FakeMessageNotifier;
use Chim\Tests\ReferenceResolver\Support\ReferenceDatabase;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NpcRegistrarTest extends TestCase
{
    private const SESSION = '5b0c3e2a-7d41-4f6e-9a2b-1c3d5e7f9a0b';
    private const REQUEST = 'c1d2e3f4-a5b6-4c7d-8e9f-0a1b2c3d4e5f';

    private Connection $connection;
    private FakeMessageNotifier $notifier;
    private NpcRegistrar $registrar;

    /**
     * Stores a load order with base game, mod, and light plugins, and a registrar with a fake notify-server.
     */
    protected function setUp(): void
    {
        $this->connection = ReferenceDatabase::boot();
        (new LoadOrderSynchronizer())->synchronize([
            ['name' => 'Skyrim.esm', 'compile_index' => 0],
            ['name' => 'MyMod.esp', 'compile_index' => 7],
            ['name' => 'Light.esl', 'small_file_compile_index' => 1],
        ], new DateTimeImmutable('2026-10-28 10:00:00'));
        $this->notifier = new FakeMessageNotifier();
        $this->registrar = new NpcRegistrar(
            RuntimeReferenceResolver::createDefault(),
            new NpcManagementPolicy(),
            $this->notifier
        );
    }

    /**
     * A new actor creates one NPC and one actor link, and the full result is pushed once.
     */
    public function testRegistersNewActor(): void
    {
        $result = $this->register(['base_rid' => '000A2C8E', 'race' => 'NordRace', 'gender' => 'female', 'class' => 'Housecarl']);

        $this->assertSame(NpcRegistrationResult::MANAGED, $result->status);
        $this->assertTrue($result->created);
        $this->assertSame(1, $this->countRows('core_npc'));
        $this->assertSame(1, $this->countRows('core_npc_actor'));
        $this->assertSame('Lydia', Npc::findByCharacterId($result->characterId)->getCanonicalName());
        $this->assertSame(1000, Npc::findByCharacterId($result->characterId)->getCreatedGamets());
        $this->assertSame([[
            'type' => 'npc.add.result',
            'session_id' => self::SESSION,
            'request_id' => self::REQUEST,
            'status' => 'managed',
            'reason' => null,
            'npc' => [
                'reference_type' => 'actor',
                'rid' => '0001A694',
                'base_rid' => '000A2C8E',
                'received_plugin' => 'Skyrim.esm',
                'plugin' => 'skyrim.esm',
                'reported_plugin' => 'Skyrim.esm',
                'refid' => '0001A694',
                'template_plugin' => null,
                'template_formid' => null,
                'base_plugin' => 'skyrim.esm',
                'base_formid' => '000A2C8E',
                'character_id' => $result->characterId,
                'created' => true,
                'managed_by' => 'plugin',
                'activation' => 'auto',
                'active' => true,
                'activation_reason' => 'policy',
                'portrait_image_id' => null,
            ],
        ]], $this->notifier->pushed);
        $actor = NpcActor::find('skyrim.esm', '0001A694');
        $this->assertSame('Housecarl', $actor->getActorClass());
        $this->assertSame('000A2C8E', $actor->getBaseFormid());
    }

    /**
     * Character IDs come from the database and differ per actor reference, even with a shared base.
     */
    public function testEachReferenceGetsItsOwnCharacterId(): void
    {
        $first = $this->register(['rid' => '00012345', 'name' => 'Bandit', 'base_rid' => '00039CFC']);
        $second = $this->register(['rid' => '00012346', 'name' => 'Bandit', 'base_rid' => '00039CFC']);

        $this->assertNotSame($first->characterId, $second->characterId);
        $this->assertSame(2, $this->countRows('core_npc'));
    }

    /**
     * Registering the same actor again keeps its NPC and its other stored values, and only fills empty ones.
     */
    public function testRepeatedRegistrationKeepsValuesAndFillsEmptyOnes(): void
    {
        $first = $this->register(['race' => 'NordRace']);
        $second = $this->register(['race' => 'ImperialRace', 'gender' => 'female', 'base_rid' => '000A2C8E']);

        $this->assertFalse($second->created);
        $this->assertSame($first->characterId, $second->characterId);
        $this->assertSame(1, $this->countRows('core_npc'));
        $this->assertSame('Lydia', Npc::findByCharacterId($first->characterId)->getCanonicalName());
        $actor = NpcActor::find('skyrim.esm', '0001A694');
        $this->assertSame('Lydia', $actor->getName());
        $this->assertSame('NordRace', $actor->getRace());
        $this->assertSame('female', $actor->getGender());
        $this->assertSame('000A2C8E', $actor->getBaseFormid());
    }

    /**
     * A new NPC stores the stable voice name without the runtime FormID.
     */
    public function testStoresVoiceOfNewActor(): void
    {
        $result = $this->register(['voice_id' => 'FemaleEvenToned', 'voice_type_rid' => '00013AE6']);

        $npc = Npc::findByCharacterId($result->characterId);
        $this->assertSame('femaleeventoned', $npc->getVoiceId());
        $this->assertSame(['active' => true, 'activation_reason' => 'policy'], $npc->getMetadata());
        $this->assertSame('femaleeventoned', Npc::findVoiceId($result->characterId));
    }

    /**
     * A repeated registration fills a missing voice but never replaces a stored one or clears it.
     */
    public function testRepeatedRegistrationFillsVoiceOnlyWhenEmpty(): void
    {
        $first = $this->register([]);
        $this->assertNull(Npc::findVoiceId($first->characterId));

        $this->register(['voice_id' => 'femaleeventoned', 'voice_type_rid' => '00013AE6']);
        $this->register(['voice_id' => 'malenord', 'voice_type_rid' => '00013AD3']);
        $this->register([]);

        $this->assertSame(1, $this->countRows('core_npc'));
        $this->assertSame('femaleeventoned', Npc::findVoiceId($first->characterId));
        $this->assertSame(
            ['active' => true, 'activation_reason' => 'policy'],
            $this->storedMetadata($first->characterId)
        );
    }

    /**
     * Receiving only the voice type keeps the other metadata keys already stored.
     */
    public function testVoiceTypeKeepsOtherMetadata(): void
    {
        $first = $this->register([]);
        $this->connection->update('core_npc', ['metadata' => '{"source":"import"}'], ['character_id' => $first->characterId]);

        $this->register(['voice_type_rid' => '00013AE6']);

        $this->assertSame(
            ['source' => 'import', 'active' => true, 'activation_reason' => 'policy'],
            $this->storedMetadata($first->characterId)
        );
    }

    /**
     * When another request linked the actor first, registration returns that NPC and leaves no extra NPC behind.
     */
    public function testConcurrentRegistrationKeepsOneNpc(): void
    {
        $winner = Npc::registerActor(1000, 'Lydia', 'skyrim.esm', '0001A694', null, null, null, null, null);
        $loser = Npc::registerActor(1000, 'Lydia', 'skyrim.esm', '0001A694', 'NordRace', null, null, null, null);

        $this->assertTrue($winner['created']);
        $this->assertSame(['character_id' => $winner['character_id'], 'created' => false], $loser);
        $this->assertSame(1, $this->countRows('core_npc'));
    }

    /**
     * Actors from mod and light plugins are stored under their own plugin; the base may be in another plugin.
     */
    public function testRegistersActorsFromModAndLightPlugins(): void
    {
        $mod = $this->register(['rid' => '07001234', 'plugin' => 'MyMod.esp', 'base_rid' => '00013BA3']);
        $light = $this->register(['rid' => 'FE001801', 'plugin' => 'Light.esl']);

        $this->assertSame(['mymod.esp', '00001234'], [$mod->actor->plugin, $mod->actor->baseId]);
        $this->assertSame(['skyrim.esm', '00013BA3'], [$mod->base->plugin, $mod->base->baseId]);
        $this->assertSame(['light.esl', '00000801'], [$light->actor->plugin, $light->actor->baseId]);
        $this->assertNotNull(NpcActor::find('light.esl', '00000801'));
    }

    /**
     * A base record created at run time (FF) has no stable identity; it is left empty without rejecting.
     */
    public function testRuntimeBaseIsStoredAsEmpty(): void
    {
        $result = $this->register(['base_rid' => 'FF001234']);

        $this->assertSame(NpcRegistrationResult::MANAGED, $result->status);
        $this->assertNull($result->base);
        $this->assertNull(NpcActor::find('skyrim.esm', '0001A694')->getBasePlugin());
        $this->assertSame('FF001234', $this->notifier->pushed[0]['npc']['base_rid']);
    }

    /**
     * Plugin references that cannot be tied to a loaded plugin, or to the plugin the DLL named, are rejected.
     */
    public function testRejectsReferencesWithoutStableIdentity(): void
    {
        $unknownPrefix = $this->register(['rid' => '05001234']);
        $mismatch = $this->register(['plugin' => 'MyMod.esp']);

        $this->assertSame(['rejected', 'unknown_plugin_prefix'], [$unknownPrefix->status, $unknownPrefix->reason]);
        $this->assertSame(['rejected', 'plugin_mismatch'], [$mismatch->status, $mismatch->reason]);
        $this->assertSame(0, $this->countRows('core_npc'));
        $this->assertCount(2, $this->notifier->pushed);
        $this->assertSame('05001234', $this->notifier->pushed[0]['npc']['rid']);
        $this->assertSame(
            ['MyMod.esp', 'skyrim.esm', 'Skyrim.esm'],
            [
                $this->notifier->pushed[1]['npc']['received_plugin'],
                $this->notifier->pushed[1]['npc']['plugin'],
                $this->notifier->pushed[1]['npc']['reported_plugin'],
            ]
        );
    }

    /**
     * The player is never registered as an NPC, whatever plugin is sent.
     */
    public function testRejectsPlayer(): void
    {
        $result = $this->register(['rid' => '0x14', 'name' => 'Prisoner']);

        $this->assertSame(['rejected', 'player_reference'], [$result->status, $result->reason]);
        $this->assertSame('00000014', $this->notifier->pushed[0]['npc']['rid']);
        $this->assertSame(0, $this->countRows('core_npc'));
    }

    /**
     * The policy's decision reaches the pushed result.
     */
    public function testPolicyDecidesManager(): void
    {
        $policy = new class () extends NpcManagementPolicy {
            public function managerFor($actor, $request): string
            {
                return 'server';
            }
        };
        $registrar = new NpcRegistrar(RuntimeReferenceResolver::createDefault(), $policy, $this->notifier);

        $registrar->register($this->request([]));

        $this->assertSame('server', $this->notifier->pushed[0]['npc']['managed_by']);
    }

    /**
     * An NPC the policy does not activate stays inactive with the policy's reason, and nothing is stored.
     */
    public function testPolicyCanLeaveNpcInactive(): void
    {
        $registrar = new NpcRegistrar(RuntimeReferenceResolver::createDefault(), $this->creaturePolicy(), $this->notifier);

        $result = $registrar->register($this->request([]));

        $this->assertSame(NpcRegistrationResult::MANAGED, $result->status);
        $this->assertSame([false, 'creature'], [$this->notifier->pushed[0]['npc']['active'], $this->notifier->pushed[0]['npc']['activation_reason']]);
        $this->assertNull($this->storedMetadata($result->characterId));
        $this->assertSame(['active' => false, 'reason' => null], Npc::findActivation($result->characterId));
    }

    /**
     * The activation key activates an NPC the policy left inactive, and a later "auto" request never deactivates it.
     */
    public function testManualActivationOverridesPolicyAndSticks(): void
    {
        $registrar = new NpcRegistrar(RuntimeReferenceResolver::createDefault(), $this->creaturePolicy(), $this->notifier);
        $first = $registrar->register($this->request([]));

        $manual = $registrar->register($this->request(['activation' => 'manual']));
        $auto = $registrar->register($this->request(['activation' => 'auto']));

        $this->assertFalse($first->active);
        $this->assertSame($first->characterId, $manual->characterId);
        $this->assertSame([true, 'manual'], [$manual->active, $manual->activationReason]);
        $this->assertSame([true, 'manual'], [$auto->active, $auto->activationReason]);
        $this->assertSame('manual', $this->notifier->pushed[1]['npc']['activation']);
        $this->assertSame(['active' => true, 'activation_reason' => 'manual'], $this->storedMetadata($first->characterId));
    }

    // The key overrides both discovery modes, including repeated registration.
    public function testDiscoveryAndKeyToggle(): void {
        foreach ([
            ['auto', true, 'policy'],
            ['inactive', false, 'inactive'],
            ['manual', true, 'manual'],
            ['inactive', true, 'manual'],
            ['manual_off', false, 'manual_off'],
            ['auto', false, 'manual_off'],
            ['manual', true, 'manual'],
        ] as [$mode, $active, $reason]) {
            $result = $this->register(['activation' => $mode]);
            $this->assertSame([$active, $reason], [$result->active, $result->activationReason]);
            $this->assertSame(['active' => $active, 'activation_reason' => $reason], $this->storedMetadata($result->characterId));
        }
    }

    /**
     * A new NPC registered with the activation key is active by hand; an NPC already active keeps its reason.
     */
    public function testManualActivationOfNewAndActiveNpcs(): void
    {
        $new = $this->register(['activation' => 'manual']);
        $active = $this->register(['rid' => '00012345', 'name' => 'Bandit']);
        $again = $this->register(['rid' => '00012345', 'name' => 'Bandit', 'activation' => 'manual']);

        $this->assertSame([true, 'manual'], [$new->active, $new->activationReason]);
        $this->assertSame([true, 'policy'], [$active->active, $active->activationReason]);
        $this->assertSame([true, 'policy'], [$again->active, $again->activationReason]);
    }

    /**
     * A rejected reference is never activated, even with the activation key; the rejection reason says why.
     */
    public function testRejectedReferenceIsNeverActivated(): void
    {
        $result = $this->register(['rid' => '0x14', 'name' => 'Prisoner', 'activation' => 'manual']);

        $this->assertSame([false, 'player_reference'], [$result->active, $result->activationReason]);
        $this->assertSame(
            ['activation' => 'manual', 'active' => false, 'activation_reason' => 'player_reference'],
            array_intersect_key($this->notifier->pushed[0]['npc'], ['activation' => 0, 'active' => 0, 'activation_reason' => 0])
        );
    }

    /**
     * A notify-server outage loses only the confirmation; a later npc.add, a new attempt with its own request_id, finds the NPC.
     */
    public function testLostConfirmationIsRecoveredByRepeatingTheRequest(): void
    {
        $this->notifier->failing = true;
        $first = $this->register([]);
        $this->notifier->failing = false;
        $retry = 'd4c3b2a1-0f9e-4d8c-b7a6-5e4d3c2b1a09';
        $second = $this->registrar->register($this->request([], $retry));

        $this->assertTrue($first->created);
        $this->assertFalse($second->created);
        $this->assertSame($first->characterId, $second->characterId);
        $this->assertCount(1, $this->notifier->pushed);
        $this->assertSame([self::SESSION, $retry], [$this->notifier->pushed[0]['session_id'], $this->notifier->pushed[0]['request_id']]);
    }

    /**
     * Managed, rejected and failed results all echo the request's session_id and request_id at the top level.
     */
    public function testEveryOutcomeEchoesSessionAndRequestIds(): void
    {
        $this->register([]);
        $this->register(['rid' => '0x14', 'name' => 'Prisoner']);
        $failing = new NpcRegistrar(RuntimeReferenceResolver::createDefault(), new class () extends NpcManagementPolicy {
            public function managerFor($actor, $request): string
            {
                throw new \RuntimeException('Forced registration failure.');
            }
        }, $this->notifier);
        $failing->register($this->request(['rid' => '0001A695']));

        $this->assertSame(
            [['managed', self::SESSION, self::REQUEST], ['rejected', self::SESSION, self::REQUEST], ['failed', self::SESSION, self::REQUEST]],
            array_map(static fn (array $payload): array => [$payload['status'], $payload['session_id'], $payload['request_id']], $this->notifier->pushed)
        );
    }

    /**
     * Returns a policy that leaves every NPC inactive as a creature.
     */
    private function creaturePolicy(): NpcManagementPolicy
    {
        return new class () extends NpcManagementPolicy {
            public function inactiveReasonFor($actor, $request): ?string
            {
                return 'creature';
            }
        };
    }

    /**
     * A new runtime (FF) actor gets an NPC linked under the empty plugin; the same rid and name again is the same NPC.
     */
    public function testRegistersRuntimeActor(): void
    {
        $first = $this->registerRuntime([
            'base_rid' => 'FF000A01',
            'template_rid' => '0001B0F2',
            'template_plugin' => 'Skyrim.esm',
            'race' => 'NordRace',
            'gender' => 'male',
            'class' => 'Warrior',
            'playthrough_id' => 'ignored',
        ]);
        $again = $this->registerRuntime([]);

        $this->assertSame([NpcRegistrationResult::MANAGED, true, true], [$first->status, $first->created, $first->active]);
        $this->assertSame([NpcRegistrationResult::MANAGED, false], [$again->status, $again->created]);
        $this->assertSame($first->characterId, $again->characterId);
        $this->assertSame(1, $this->countRows('core_npc'));
        $this->assertSame(1000, Npc::findByCharacterId($first->characterId)->getCreatedGamets());
        $link = NpcActor::find(NpcActor::RUNTIME_PLUGIN, 'FF000D21');
        $this->assertSame(
            ['Warrior', 'skyrim.esm', '0001B0F2', null, null],
            [$link->getActorClass(), $link->getTemplatePlugin(), $link->getTemplateFormid(), $link->getBaseFormid(), $link->getReplacedCharacterId()]
        );
        $npc = $this->notifier->pushed[0]['npc'];
        $this->assertSame('FF000D21', $npc['rid']);
        $this->assertArrayNotHasKey('playthrough_id', $npc);
        $this->assertSame([null, null, null], [$npc['received_plugin'], $npc['plugin'], $npc['refid']]);
        $this->assertSame(['skyrim.esm', '0001B0F2'], [$npc['template_plugin'], $npc['template_formid']]);
        $this->assertSame($first->characterId, $npc['character_id']);
    }

    /**
     * The game reused the rid for another actor: a new NPC takes the link and remembers the previous one.
     */
    public function testRuntimeRidReusedUnderAnotherNameCreatesNewNpc(): void
    {
        $bandit = $this->registerRuntime(['race' => 'NordRace']);
        $hunter = $this->registerRuntime(['name' => 'Jon Snow [Hunter]', 'race' => 'ImperialRace'], 2000);
        $repeated = $this->registerRuntime(['name' => 'Jon Snow [Hunter]'], 2100);

        $this->assertTrue($hunter->created);
        $this->assertNotSame($bandit->characterId, $hunter->characterId);
        $this->assertSame([false, $hunter->characterId], [$repeated->created, $repeated->characterId]);
        $this->assertSame(2, $this->countRows('core_npc'));
        $this->assertSame(1, $this->countRows('core_npc_actor'));
        $link = NpcActor::find(NpcActor::RUNTIME_PLUGIN, 'FF000D21');
        $this->assertSame(
            [$hunter->characterId, 'Jon Snow [Hunter]', 'ImperialRace', $bandit->characterId, 'Buck Rogers [Bandit]'],
            [$link->getCharacterId(), $link->getName(), $link->getRace(), $link->getReplacedCharacterId(), $link->getReplacedName()]
        );
        $this->assertSame(2000, Npc::findByCharacterId($hunter->characterId)->getCreatedGamets());
        $this->assertNotNull(Npc::findByCharacterId($bandit->characterId));
    }

    /**
     * previous_name renames a registered NPC: the name is overwritten, other fields are only filled.
     */
    public function testPreviousNameRenamesRegisteredNpc(): void
    {
        $first = $this->register(['rid' => '0008FC15', 'name' => 'Bandit', 'race' => 'NordRace', 'activation' => 'auto']);
        $renamed = $this->register([
            'rid' => '0008FC15',
            'name' => 'Nistacey',
            'previous_name' => 'Bandit',
            'race' => 'ImperialRace',
            'class' => 'Bandit',
        ]);

        $this->assertSame(NpcRegistrationResult::MANAGED, $renamed->status);
        $this->assertFalse($renamed->created);
        $this->assertSame($first->characterId, $renamed->characterId);
        $this->assertSame(1, $this->countRows('core_npc'));
        $this->assertSame('Nistacey', $this->storedName($first->characterId));
        $actor = $this->connection->fetchAssociative(
            "SELECT name, race, actor_class FROM core_npc_actor WHERE plugin = 'skyrim.esm' AND refid = '0008FC15'"
        );
        $this->assertSame(['name' => 'Nistacey', 'race' => 'NordRace', 'actor_class' => 'Bandit'], $actor);
        $this->assertFalse($this->notifier->pushed[1]['npc']['created']);
    }

    /**
     * A stored name that is not previous_name is still replaced, since the game shows the new one.
     */
    public function testPreviousNameMismatchStillRenames(): void
    {
        $first = $this->register(['name' => 'Lydia']);
        $renamed = $this->register(['name' => 'Lydia the Brave', 'previous_name' => 'Someone Else']);

        $this->assertSame($first->characterId, $renamed->characterId);
        $this->assertFalse($renamed->created);
        $this->assertSame('Lydia the Brave', $this->storedName($first->characterId));
    }

    /**
     * A name mod can rename a plugin NPC between loads: the new name is applied without previous_name, on the same NPC.
     */
    public function testRepeatRegistrationUnderAnotherNameRenames(): void
    {
        $first = $this->register(['name' => 'Holsgar']);
        $second = $this->register(['name' => 'Jeggord']);

        $this->assertFalse($second->created);
        $this->assertSame($first->characterId, $second->characterId);
        $this->assertSame('Jeggord', $this->storedName($first->characterId));
        $this->assertSame('Jeggord', NpcActor::find('skyrim.esm', '0001A694')->getName());
    }

    /**
     * previous_name for a rid not registered yet is a normal registration under name.
     */
    public function testPreviousNameForUnknownRidRegistersNormally(): void
    {
        $result = $this->register(['name' => 'Nistacey', 'previous_name' => 'Bandit']);

        $this->assertTrue($result->created);
        $this->assertSame('Nistacey', $this->storedName($result->characterId));
        $this->assertSame(1, $this->countRows('core_npc'));
    }

    /**
     * previous_name is validated like name: text of up to 255 characters, empty meaning not sent.
     */
    public function testPreviousNameIsValidated(): void
    {
        $this->assertNull($this->request(['previous_name' => '  '])->previousName);
        $this->assertSame('Bandit', $this->request(['previous_name' => ' Bandit '])->previousName);

        $this->expectException(InvalidArgumentException::class);
        $this->request(['previous_name' => str_repeat('a', 256)]);
    }

    /**
     * Runtime (FF) rids ignore previous_name: another name still means the game reused the rid.
     */
    public function testPreviousNameIsIgnoredForRuntimeActors(): void
    {
        $first = $this->registerRuntime([]);
        $second = $this->registerRuntime(['name' => 'Nistacey', 'previous_name' => 'Buck Rogers [Bandit]']);

        $this->assertTrue($second->created);
        $this->assertNotSame($first->characterId, $second->characterId);
        $this->assertSame('Buck Rogers [Bandit]', $this->storedName($first->characterId));
    }

    /**
     * plugin stays required for plugin actors.
     */
    public function testPluginIsRequiredForPluginActors(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->request(['plugin' => null]);
    }

    /**
     * A template from another plugin than the one sent is a plugin_mismatch; an unknown template is not stored.
     */
    public function testRuntimeTemplateIsCrossChecked(): void
    {
        $mismatch = $this->registerRuntime(['template_rid' => '0001B0F2', 'template_plugin' => 'MyMod.esp']);
        $unknown = $this->registerRuntime(['template_rid' => '05001234', 'template_plugin' => 'Gone.esp']);

        $this->assertSame(['rejected', 'plugin_mismatch'], [$mismatch->status, $mismatch->reason]);
        $this->assertSame(NpcRegistrationResult::MANAGED, $unknown->status);
        $this->assertNull($unknown->template);
    }

    /**
     * Registers the runtime bandit FF000D21 with the given fields replaced.
     *
     * @param array<string, mixed> $fields
     */
    private function registerRuntime(array $fields, int $gamets = 1000): NpcRegistrationResult
    {
        return $this->registrar->register(NpcRegistrationRequest::fromArray($fields + [
            'rid' => 'FF000D21',
            'name' => 'Buck Rogers [Bandit]',
        ], $gamets, self::SESSION, self::REQUEST));
    }

    /**
     * Registers an NPC built from Lydia's defaults with the given fields replaced.
     *
     * @param array<string, mixed> $fields
     */
    private function register(array $fields): NpcRegistrationResult
    {
        return $this->registrar->register($this->request($fields));
    }

    /**
     * Builds a validated request from Lydia's defaults with the given fields replaced, in the test session.
     *
     * @param array<string, mixed> $fields
     */
    private function request(array $fields, string $requestId = self::REQUEST): NpcRegistrationRequest
    {
        return NpcRegistrationRequest::fromArray($fields + ['rid' => '0001A694', 'plugin' => 'Skyrim.esm', 'name' => 'Lydia'], 1000, self::SESSION, $requestId);
    }

    /**
     * Reads an NPC's metadata column straight from the table, bypassing the entity cache.
     *
     * @return array<string, mixed>|null
     */
    private function storedMetadata(int $characterId): ?array
    {
        $stored = $this->connection->fetchOne('SELECT metadata FROM core_npc WHERE character_id = ?', [$characterId]);

        return is_string($stored) ? json_decode($stored, true) : null;
    }

    /**
     * Reads an NPC's name straight from the table, bypassing the entity cache.
     */
    private function storedName(int $characterId): string
    {
        return (string) $this->connection->fetchOne('SELECT canonical_name FROM core_npc WHERE character_id = ?', [$characterId]);
    }

    /**
     * Returns the number of rows in a table.
     */
    private function countRows(string $table): int
    {
        return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$table}");
    }
}
