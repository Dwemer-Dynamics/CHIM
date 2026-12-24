<?php

/**
 * Proves NPC auto-greeting admission, the cooldown anchor, the lease, and playback against PostgreSQL.
 *
 * The line text comes from a stand-in. No provider is called.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Core\DbManager\Dao\NpcGreetingDAO;
use Chim\Lib\ServerBuild;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\NpcGreetingDialogue;
use Chim\Managers\ContextManager\SpeechConfirmation;
use Chim\Managers\MessageHandler\Message\MessageRequest;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Tests\MessageHandler\Support\FakeMessageNotifier;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NpcGreetingDialogueTest extends TestCase
{
    private const PLAYTHROUGH = '6a0f5b8e-2c4d-4e1f-9a3b-7d8c1e2f3a4b';
    private const SESSION = '1b2c3d4e-5f60-4718-8293-a4b5c6d7e8f9';
    private const OTHER_SESSION = '9f8e7d6c-5b4a-4392-8170-f6e5d4c3b2a1';
    private const FARENGAR_RID = '00013BBD';
    private const OTHER_RID = '0001A696';
    private const GAP = NpcGreetingDialogue::GAP_TICKS;
    private const START = '2026-11-28 00:00:00.000000';

    private ?PostgresTestSchema $schema = null;
    private DateTimeImmutable $now;
    private MessageHandler $messages;
    private NpcGreetingDialogue $greetings;
    private ?string $scripted = null;
    private int $farengar;
    private int $other;

    /**
     * Creates a disposable schema, one active load, and two registered NPCs.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        (new LoadOrderSynchronizer())->synchronize([['name' => 'Skyrim.esm', 'compile_index' => 0]], new DateTimeImmutable(self::START));
        Playthrough::recordSave(self::PLAYTHROUGH, 0, 50, self::SESSION);
        $this->schema->connection->insert('core_llm_connector', ['id' => 901, 'enforce_json' => 1, 'prefill_json' => 0]);
        $this->schema->connection->insert('core_profiles', ['id' => 1, 'label' => 'Default']);
        $this->schema->connection->insert('core_profiles', ['id' => 2, 'label' => 'Court wizard']);
        $this->schema->connection->update('core_chat_mode', ['connector_id' => 901], ['mode_key' => 'standard']);
        $this->farengar = $this->npc('Farengar', self::FARENGAR_RID);
        $this->other = $this->npc('Aela', self::OTHER_RID);
        $this->now = new DateTimeImmutable(self::START, new DateTimeZone('UTC'));
        $this->messages = new MessageHandler(new FakeMessageNotifier(), clock: fn (): DateTimeImmutable => $this->now);
        $this->greetings = new NpcGreetingDialogue(
            $this->messages,
            fn (): DateTimeImmutable => $this->now,
            function (array $input, MessageRequest $request, Npc $npc, string $name, int $llmId, DateTimeImmutable $expires): ?string {
                unset($input, $request, $npc, $name, $llmId, $expires);

                return $this->scripted;
            }
        );
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * The setting is off until a profile turns it on, and an NPC Off replaces that profile.
     */
    public function testDefaultOffAndExplicitOffOverrideTheProfile(): void
    {
        $this->assertSkip($this->greet(self::GAP), NpcGreetingDialogue::DISABLED);
        $this->assertSame(0, $this->rows());

        $this->enable();
        $this->assertSame(NpcGreetingDialogue::ACCEPTED, $this->greet(self::GAP)['outcome']);

        $this->schema?->connection->executeStatement('DELETE FROM core_npc_greeting');
        $this->schema?->connection->executeStatement('DELETE FROM core_message_queue');
        $this->enable(npcOff: true);
        $this->assertSkip($this->greet(self::GAP + 1), NpcGreetingDialogue::DISABLED);
        $this->assertSame(0, $this->rows());
    }

    /**
     * First contact uses the zero anchor. One tick below two game days is too soon; the boundary is admitted.
     */
    public function testFirstContactUsesTheZeroSentinelAtTheDonorBoundary(): void
    {
        $this->enable();
        $this->assertSkip($this->greet(self::GAP - 1), NpcGreetingDialogue::TOO_SOON);
        $admitted = $this->greet(self::GAP);
        $this->assertSame(NpcGreetingDialogue::ACCEPTED, $admitted['outcome']);
        $this->assertSame(NpcGreetingDialogue::SENTINEL_ANCHOR, $admitted['anchor_key']);
        $this->assertSame('leased', NpcGreetingDAO::statusForRequest($admitted['request']->requestId));
        $this->assertSkip($this->greet(self::GAP), NpcGreetingDialogue::BUSY);
        $this->assertSame(1, $this->rows("status = 'leased'"));
    }

    /**
     * A confirmed player/NPC pair resets the interval. Ambient, overheard, pending, quest-sourced and greeting lines do not.
     */
    public function testOnlyAConfirmedDirectExchangeResetsTheInterval(): void
    {
        $this->enable();
        $pair = $this->uuid();
        $this->say('dialogue', 5_000, 1, RuntimeId::PLAYER, self::FARENGAR_RID, $pair, $pair);
        $this->say('dialogue', 5_000, 2, self::FARENGAR_RID, RuntimeId::PLAYER, $pair, $pair);
        $pending = $this->uuid();
        $this->say('dialogue', 90_000_000, 1, RuntimeId::PLAYER, self::FARENGAR_RID, $pending, $pending);
        $this->say('dialogue', 90_000_000, 2, self::FARENGAR_RID, RuntimeId::PLAYER, $pending, $pending, spoken: false);
        $overheard = $this->uuid();
        $this->say('dialogue', 90_000_000, 3, self::FARENGAR_RID, self::OTHER_RID, $overheard, $overheard);
        $this->say('dialogue', 90_000_000, 4, self::OTHER_RID, self::FARENGAR_RID, $overheard, $overheard);
        $automatic = $this->uuid();
        $this->say('dialogue', 90_000_000, 5, RuntimeId::PLAYER, self::FARENGAR_RID, $automatic, $automatic, 'companion_comment');
        $this->say('dialogue', 90_000_000, 6, self::FARENGAR_RID, RuntimeId::PLAYER, $automatic, $automatic, 'companion_comment');
        $greeting = $this->uuid();
        $this->say('dialogue', 90_000_000, 7, RuntimeId::PLAYER, self::FARENGAR_RID, $greeting, $greeting, NpcGreetingDialogue::SOURCE);
        $this->say('dialogue', 90_000_000, 8, self::FARENGAR_RID, RuntimeId::PLAYER, $greeting, $greeting, NpcGreetingDialogue::SOURCE);
        $this->say('ambient_dialogue', 90_000_000, 9, self::FARENGAR_RID, RuntimeId::PLAYER, null, null);

        $this->assertSkip($this->greet(5_000 + self::GAP - 1), NpcGreetingDialogue::TOO_SOON);
        $this->assertSame(NpcGreetingDialogue::ACCEPTED, $this->greet(5_000 + self::GAP)['outcome']);
    }

    /**
     * A vanilla menu exchange resets the interval, including one that merely carries a quest id.
     */
    public function testMenuExchangeResetsTheInterval(): void
    {
        $this->enable();
        $chain = $this->uuid();
        $this->say('menu_dialogue', 8_000, 1, RuntimeId::PLAYER, self::FARENGAR_RID, null, $chain, extra: ['quest_rid' => '00012345']);
        $this->say('menu_dialogue', 8_000, 2, self::FARENGAR_RID, RuntimeId::PLAYER, null, $chain, extra: ['quest_rid' => '00012345']);
        $this->assertSkip($this->greet(8_000 + self::GAP - 1), NpcGreetingDialogue::TOO_SOON);
        $this->assertSame(NpcGreetingDialogue::ACCEPTED, $this->greet(8_000 + self::GAP)['outcome']);
    }

    /**
     * A kept greeting for the current anchor is final even when the game-day gap has elapsed.
     */
    public function testAlreadyPlayedAnchorIsFinal(): void
    {
        $this->enable();
        $pair = $this->uuid();
        $this->say('dialogue', 30_000_000, 1, RuntimeId::PLAYER, self::FARENGAR_RID, $pair, $pair);
        $this->say('dialogue', 30_000_000, 2, self::FARENGAR_RID, RuntimeId::PLAYER, $pair, $pair);
        $this->schema?->connection->insert('core_npc_greeting', [
            'playthrough_id' => self::PLAYTHROUGH,
            'character_id' => $this->farengar,
            'speaker_rid' => self::FARENGAR_RID,
            'anchor_key' => 'request:' . $pair,
            'anchor_gamets' => 30_000_000,
            'gamets' => 1,
            'gametm' => 0,
            'request_id' => $this->uuid(),
            'session_id' => self::SESSION,
            'chain_id' => $this->uuid(),
            'status' => 'played',
            'leased_until' => self::START . '+00',
        ]);
        $this->assertSkip($this->greet(30_000_000 + self::GAP), NpcGreetingDialogue::ALREADY_PLAYED);
    }

    /**
     * The wrong load or the wrong actor is stale. An actor without a usable model is unsupported. Another speaker's work is busy.
     */
    public function testStaleIdentityBusySlotAndUnsupportedActor(): void
    {
        $this->enable();
        $this->assertSkip($this->greet(self::GAP, self::OTHER_SESSION), NpcGreetingDialogue::STALE);
        $this->assertSkip($this->greet(self::GAP, character: $this->farengar, rid: self::OTHER_RID), NpcGreetingDialogue::STALE);
        // Aela's profile greets, but the Standard chat mode names no model.
        $this->schema?->connection->insert('core_profiles', ['id' => 3, 'label' => 'Hunter']);
        $this->schema?->connection->executeStatement(
            "UPDATE core_profiles SET metadata = jsonb_build_object('settings', jsonb_build_object(CAST(? AS text), true)) WHERE id = 3",
            [ConfigManager::AUTO_GREETING_ENABLED]
        );
        $this->schema?->connection->executeStatement("UPDATE core_chat_mode SET connector_id = NULL WHERE mode_key = 'standard'");
        $this->schema?->connection->executeStatement('UPDATE core_npc SET profile_id = 3 WHERE character_id = ?', [$this->other]);
        Database::getEntityManager()->clear();
        $this->assertSkip($this->greet(self::GAP, character: $this->other, rid: self::OTHER_RID), NpcGreetingDialogue::UNSUPPORTED);

        $player = $this->messages->createRequest('player', ['type' => 'dialogue.request']);
        $this->messages->enqueue($player, 'dialogue', $this->now->modify('+60 seconds'));
        $this->assertSkip($this->greet(self::GAP), NpcGreetingDialogue::BUSY);
        $this->assertSame(0, $this->rows());
    }

    /**
     * A failed line releases the lease. The shared spacing makes the next try busy until thirty seconds have passed.
     */
    public function testGenerationFailureReleasesAndSpacingStaysBusy(): void
    {
        $this->enable();
        $this->scripted = null;
        $admitted = $this->greet(self::GAP);
        $this->assertSame(NpcGreetingDialogue::ACCEPTED, $admitted['outcome']);
        $this->greetings->generate($this->wire(self::GAP), $admitted);
        $this->assertSame('released', NpcGreetingDAO::statusForRequest($admitted['request']->requestId));
        $this->assertSkip($this->greet(self::GAP), NpcGreetingDialogue::BUSY);
        $this->now = $this->now->modify('+31 seconds');
        $this->assertSame(NpcGreetingDialogue::ACCEPTED, $this->greet(self::GAP)['outcome']);
    }

    /**
     * An admitted line stays in the companion-comment scope. Its result kind and source are npc_greeting.
     * Heard playback keeps it; a skip releases it. A later greeting cancel cannot change a heard row.
     */
    public function testSinglePartReplyKeepsHeardPlaybackAndReleasesASkip(): void
    {
        $this->enable();
        $this->scripted = 'Welcome back to Dragonsreach.';
        $admitted = $this->greet(self::GAP);
        $wire = $this->wire(self::GAP);
        $wire['chain_id'] = $this->chainOf($admitted);
        $this->greetings->generate($wire, $admitted);
        $queued = QueuedMessage::findById($admitted['message_id']);
        $payload = $queued->getPayload();
        $this->assertSame(NpcGreetingDialogue::SCOPE, $queued->getRequestScope());
        $this->assertSame('dialogue.result', $payload['type']);
        $this->assertSame($wire['session_id'], $payload['session_id']);
        $this->assertSame($wire['chain_id'], $payload['chain_id']);
        $this->assertSame($admitted['request']->requestId, $payload['origin_request_id']);
        $this->assertSame(NpcGreetingDialogue::KIND, $payload['result']['kind']);
        $this->assertSame('npc_greeting', $payload['result']['kind']);
        $resultKeys = array_keys($payload['result']);
        sort($resultKeys);
        $this->assertSame([
            'kind',
            'requires_audio',
            'speaker_character_id',
            'speaker_rid',
            'speech',
        ], $resultKeys);
        $this->assertSame($wire['speaker_rid'], $payload['result']['speaker_rid']);
        $this->assertSame($wire['speaker_character_id'], $payload['result']['speaker_character_id']);
        $this->assertFalse($payload['result']['requires_audio']);
        $this->assertArrayNotHasKey('presentation_parts', $payload['result']);
        $speechKeys = array_keys($payload['result']['speech']);
        sort($speechKeys);
        $this->assertSame(['audio_file', 'listener_rid', 'text'], $speechKeys);
        $this->assertSame(RuntimeId::PLAYER, $payload['result']['speech']['listener_rid']);
        $this->assertSame($this->scripted, $payload['result']['speech']['text']);
        $this->assertSame(
            NpcGreetingDialogue::SOURCE,
            $this->schema?->connection->fetchOne(
                "SELECT payload->>'source' FROM core_context_event WHERE request_id = ?",
                [$admitted['request']->requestId]
            )
        );

        $this->messages->getCompleted($admitted['message_id']);
        NpcGreetingDialogue::applyReceipt($admitted['request']->requestId, self::PLAYTHROUGH, self::SESSION, 'spoken');
        $this->assertSame('played', NpcGreetingDAO::statusForRequest($admitted['request']->requestId));
        $this->assertSame(0, $this->greetings->cancel(self::PLAYTHROUGH, $wire['chain_id'], self::SESSION));
        $this->assertSame('played', NpcGreetingDAO::statusForRequest($admitted['request']->requestId));
        $this->now = $this->now->modify('+31 seconds');
        $this->assertSkip($this->greet(self::GAP), NpcGreetingDialogue::TOO_SOON);

        $this->scripted = 'You have returned.';
        $next = $this->greet(self::GAP + self::GAP);
        $this->assertSame(NpcGreetingDialogue::ACCEPTED, $next['outcome']);
        $nextWire = $this->wire(self::GAP + self::GAP);
        $nextWire['chain_id'] = $this->chainOf($next);
        $this->greetings->generate($nextWire, $next);
        $this->messages->getCompleted($next['message_id']);
        NpcGreetingDialogue::applyReceipt($next['request']->requestId, self::PLAYTHROUGH, self::SESSION, 'skipped');
        $this->assertSame('released', NpcGreetingDAO::statusForRequest($next['request']->requestId));
        $this->now = $this->now->modify('+31 seconds');
        $this->assertSame(NpcGreetingDialogue::ACCEPTED, $this->greet(self::GAP + self::GAP)['outcome']);
    }

    /**
     * An interrupted greeting is the next cooldown anchor. A late receipt cannot revive a released lease.
     */
    public function testInterruptedGreetingHoldsTheAnchorAndALateReceiptDoesNot(): void
    {
        $this->enable();
        $this->scripted = 'It has been too long.';
        $admitted = $this->greet(self::GAP);
        $wire = $this->wire(self::GAP);
        $wire['chain_id'] = $this->chainOf($admitted);
        $this->greetings->generate($wire, $admitted);
        NpcGreetingDialogue::applyReceipt($admitted['request']->requestId, self::PLAYTHROUGH, self::SESSION, 'interrupted');
        $this->assertSame('interrupted', NpcGreetingDAO::statusForRequest($admitted['request']->requestId));
        $this->assertSame(0, $this->greetings->cancel(self::PLAYTHROUGH, $wire['chain_id'], self::SESSION));
        $this->assertSame('interrupted', NpcGreetingDAO::statusForRequest($admitted['request']->requestId));
        $this->now = $this->now->modify('+31 seconds');
        $this->assertSkip($this->greet(self::GAP + self::GAP - 1), NpcGreetingDialogue::TOO_SOON);

        NpcGreetingDAO::releaseRequest($admitted['request']->requestId);
        NpcGreetingDialogue::applyReceipt($admitted['request']->requestId, self::PLAYTHROUGH, self::SESSION, 'spoken');
        $this->assertSame('interrupted', NpcGreetingDAO::statusForRequest($admitted['request']->requestId));
        $this->assertSame(0, $this->rows("status = 'played'"));
    }

    /**
     * npc_greeting_only releases the matching undelivered lease and leaves other dialogue queued.
     * An expired lease can be replaced. A wrong chain or session does not.
     */
    public function testCancellationAndLeaseExpiryReleaseTheAttempt(): void
    {
        $this->enable();
        $admitted = $this->greet(self::GAP);
        $chain = $this->chainOf($admitted);
        $player = $this->messages->enqueue(
            $this->messages->createRequest('player', ['type' => 'dialogue.request', 'playthrough_id' => self::PLAYTHROUGH]),
            'dialogue',
            $this->now->modify('+60 seconds')
        );
        $companion = $this->messages->enqueue(
            $this->messages->createRequest(NpcGreetingDialogue::SCOPE, [
                'type' => 'dialogue.companion_comment',
                'playthrough_id' => self::PLAYTHROUGH,
                'session_id' => self::SESSION,
                'chain_id' => $this->uuid(),
            ]),
            'dialogue',
            $this->now->modify('+60 seconds')
        );
        $this->assertSame(0, $this->greetings->cancel(self::PLAYTHROUGH, $this->uuid(), self::SESSION));
        $this->assertSame(0, $this->greetings->cancel(self::PLAYTHROUGH, $chain, self::OTHER_SESSION));
        $this->assertSame('leased', NpcGreetingDAO::statusForRequest($admitted['request']->requestId));
        $this->assertSame(1, $this->greetings->cancel(self::PLAYTHROUGH, $chain, self::SESSION));
        $this->assertSame('released', NpcGreetingDAO::statusForRequest($admitted['request']->requestId));
        $this->assertSame(MessageStatus::Cancelled, QueuedMessage::findById($admitted['message_id'])->getStatus());
        $this->assertSame(MessageStatus::Pending, QueuedMessage::findById($player->id)->getStatus());
        $this->assertSame(MessageStatus::Pending, QueuedMessage::findById($companion->id)->getStatus());
        $this->assertSame('cancelled', $this->schema?->connection->fetchOne(
            'SELECT status FROM core_dialogue_request WHERE request_id = ?',
            [$admitted['request']->requestId]
        ));
        NpcGreetingDialogue::applyReceipt($admitted['request']->requestId, self::PLAYTHROUGH, self::SESSION, 'spoken');
        $this->assertSame('released', NpcGreetingDAO::statusForRequest($admitted['request']->requestId));
        $this->messages->cancel($player->id);
        $this->messages->cancel($companion->id);
        $this->now = $this->now->modify('+31 seconds');
        $this->assertSame(NpcGreetingDialogue::ACCEPTED, $this->greet(self::GAP)['outcome']);

        $this->now = $this->now->modify('+91 seconds');
        $replaced = $this->greet(self::GAP);
        $this->assertSame(NpcGreetingDialogue::ACCEPTED, $replaced['outcome']);
        $this->assertSame('released', NpcGreetingDAO::statusForRequest($admitted['request']->requestId));
        $this->assertSame('leased', NpcGreetingDAO::statusForRequest($replaced['request']->requestId));
    }

    /**
     * A save cuts a future claim. A load drops a lease that has not been heard and restores an earlier save's eligibility.
     */
    public function testSaveAndLoadKeepOnlyRetainedAudibleGreetings(): void
    {
        $this->enable();
        $this->scripted = 'Welcome back.';
        $heard = $this->greet(self::GAP);
        $wire = $this->wire(self::GAP);
        $wire['chain_id'] = $this->chainOf($heard);
        $this->greetings->generate($wire, $heard);
        NpcGreetingDialogue::applyReceipt($heard['request']->requestId, self::PLAYTHROUGH, self::SESSION, 'spoken');
        Playthrough::recordSave(self::PLAYTHROUGH, self::GAP, 50, self::SESSION);
        $this->assertSame('played', NpcGreetingDAO::statusForRequest($heard['request']->requestId));

        $this->now = $this->now->modify('+31 seconds');
        $future = $this->greet(self::GAP + self::GAP);
        $this->assertSame(NpcGreetingDialogue::ACCEPTED, $future['outcome']);
        Playthrough::recordSave(self::PLAYTHROUGH, self::GAP, 50, self::SESSION);
        $this->assertNull(NpcGreetingDAO::statusForRequest($future['request']->requestId));
        $this->assertSame('played', NpcGreetingDAO::statusForRequest($heard['request']->requestId));

        Playthrough::restoreLoad(self::PLAYTHROUGH, self::GAP, null, self::OTHER_SESSION);
        $this->assertSame('played', NpcGreetingDAO::statusForRequest($heard['request']->requestId));
        $this->assertSkip($this->greet(self::GAP + self::GAP, self::SESSION), NpcGreetingDialogue::STALE);
        $this->now = $this->now->modify('+31 seconds');
        $this->assertSkip($this->greet(self::GAP + self::GAP - 1, self::OTHER_SESSION), NpcGreetingDialogue::TOO_SOON);
        $this->assertSame(NpcGreetingDialogue::ACCEPTED, $this->greet(self::GAP + self::GAP, self::OTHER_SESSION)['outcome']);
    }

    /**
     * Loading the save from before a lease removes that lease. The shared speech spacing still applies to the cancelled line.
     */
    public function testLoadDropsAnUnheardLease(): void
    {
        $this->enable();
        $admitted = $this->greet(self::GAP);
        Playthrough::restoreLoad(self::PLAYTHROUGH, self::GAP, function (): int {
            return count($this->messages->cancelInScopes([NpcGreetingDialogue::SCOPE]));
        }, self::OTHER_SESSION);
        $this->assertNull(NpcGreetingDAO::statusForRequest($admitted['request']->requestId));
        $this->assertSkip($this->greet(self::GAP, self::OTHER_SESSION), NpcGreetingDialogue::BUSY);
        $this->now = $this->now->modify('+31 seconds');
        $this->assertSame(NpcGreetingDialogue::ACCEPTED, $this->greet(self::GAP, self::OTHER_SESSION)['outcome']);
    }

    /**
     * A greeting cancel must name npc_greeting_only true, one chain and the session. Mixed flags are refused.
     */
    public function testGreetingCancelRejectsAMixedOrUnscopedBody(): void
    {
        $chain = $this->uuid();
        $cancel = [
            'playthrough_id' => self::PLAYTHROUGH,
            'chain_id' => $chain,
            'request_id' => null,
            'gamets' => 1,
            'gametm' => 1,
            'reason' => 'client',
        ];
        $this->assertSame(
            ['chain_id' => $chain, 'session_id' => self::SESSION],
            NpcGreetingDialogue::cancelTarget($cancel, [
                'session_id' => self::SESSION,
                NpcGreetingDialogue::CANCEL_FLAG => true,
            ])
        );
        foreach ([
            [$cancel, ['session_id' => self::SESSION]],
            [$cancel, ['session_id' => self::SESSION, NpcGreetingDialogue::CANCEL_FLAG => false]],
            [$cancel, ['session_id' => self::SESSION, NpcGreetingDialogue::CANCEL_FLAG => 'true']],
            [$cancel, ['session_id' => 'not-a-uuid', NpcGreetingDialogue::CANCEL_FLAG => true]],
            [['request_id' => $this->uuid()] + $cancel, ['session_id' => self::SESSION, NpcGreetingDialogue::CANCEL_FLAG => true]],
            [$cancel, ['session_id' => self::SESSION, NpcGreetingDialogue::CANCEL_FLAG => true, 'companion_comment_only' => true]],
            [$cancel, ['session_id' => self::SESSION, NpcGreetingDialogue::CANCEL_FLAG => true, 'rechat_only' => true]],
            [$cancel, ['session_id' => self::SESSION, NpcGreetingDialogue::CANCEL_FLAG => true, 'combat_bark_only' => true]],
        ] as [$body, $input]) {
            try {
                NpcGreetingDialogue::cancelTarget($body, $input);
                $this->fail('A greeting cancel with the wrong scope was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * The published greeting names the same capability, request, result and cancel as the native policy.
     */
    public function testWireMatchesTheNativeGreetingContract(): void
    {
        $this->assertSame('npc_auto_greeting', NpcGreetingDialogue::CAPABILITY);
        $this->assertSame('dialogue.npc_greeting', NpcGreetingDialogue::TYPE);
        $this->assertSame('npc_greeting', NpcGreetingDialogue::KIND);
        $this->assertSame('npc_greeting', NpcGreetingDialogue::SOURCE);
        $this->assertSame('npc_greeting_only', NpcGreetingDialogue::CANCEL_FLAG);
        $this->assertSame('companion_comment', NpcGreetingDialogue::SCOPE);
        $this->assertSame(true, ServerBuild::healthFields()['server']['capabilities'][NpcGreetingDialogue::CAPABILITY]);
    }

    /**
     * Retired load fields are refused before admission.
     */
    public function testRetiredLoadFieldsAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        NpcGreetingDialogue::validate([
            'type' => NpcGreetingDialogue::TYPE,
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'chain_id' => $this->uuid(),
            'gamets' => self::GAP,
            'gametm' => 1,
            'speaker_rid' => self::FARENGAR_RID,
            'speaker_character_id' => 1,
            'load_generation' => 1,
        ]);
    }

    /**
     * @param array<string, mixed> $decision
     */
    private function assertSkip(array $decision, string $reason): void
    {
        $this->assertSame(NpcGreetingDialogue::SKIPPED, $decision['outcome']);
        $this->assertContains($decision['reason'], NpcGreetingDialogue::REASONS);
        $this->assertSame($reason, $decision['reason']);
        $this->assertSame($reason === NpcGreetingDialogue::BUSY, in_array($reason, NpcGreetingDialogue::RETRYABLE, true));
    }

    /**
     * Turns the assigned profile on, and optionally pins the NPC to Off.
     */
    private function enable(bool $npcOff = false): void
    {
        $this->schema?->connection->executeStatement(
            "UPDATE core_profiles SET metadata = jsonb_build_object('settings', jsonb_build_object(CAST(? AS text), true)) WHERE id = 2",
            [ConfigManager::AUTO_GREETING_ENABLED]
        );
        $this->schema?->connection->executeStatement('UPDATE core_npc SET profile_id = 2 WHERE character_id = ?', [$this->farengar]);
        if ($npcOff) {
            $this->schema?->connection->executeStatement(
                "UPDATE core_npc SET metadata = COALESCE(metadata, '{}'::jsonb) || jsonb_build_object('settings', jsonb_build_object(CAST(? AS text), false)) WHERE character_id = ?",
                [ConfigManager::AUTO_GREETING_ENABLED, $this->farengar]
            );
        }
        Database::getEntityManager()->clear();
    }

    /**
     * @return array<string, mixed>
     */
    private function greet(int $gamets, string $session = self::SESSION, ?int $character = null, ?string $rid = null): array
    {
        return $this->greetings->accept($this->wire($gamets, $session, $character, $rid));
    }

    /**
     * @return array<string, mixed>
     */
    private function wire(int $gamets, string $session = self::SESSION, ?int $character = null, ?string $rid = null): array
    {
        return NpcGreetingDialogue::validate([
            'type' => NpcGreetingDialogue::TYPE,
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => $session,
            'chain_id' => $this->uuid(),
            'gamets' => $gamets,
            'gametm' => 1,
            'speaker_rid' => $rid ?? self::FARENGAR_RID,
            'speaker_character_id' => $character ?? $this->farengar,
        ]);
    }

    /**
     * @param array{request: MessageRequest} $admitted
     */
    private function chainOf(array $admitted): string
    {
        $payload = $admitted['request']->payload ?? null;
        $chain = is_array($payload) ? ($payload['chain_id'] ?? null) : null;
        $this->assertIsString($chain);

        return $chain;
    }

    /**
     * Stores one spoken line, unless $spoken is false.
     *
     * @param array<string, string> $extra
     */
    private function say(
        string $type,
        int $gamets,
        int $gametm,
        string $speaker,
        string $listener,
        ?string $requestId,
        ?string $chainId,
        ?string $source = null,
        bool $spoken = true,
        array $extra = []
    ): void {
        $event = ContextManager::createDefault()->record(ContextEventInput::fromArray([
            'playthrough_id' => self::PLAYTHROUGH,
            'event_type' => $type,
            'gamets' => $gamets,
            'gametm' => $gametm,
            'characters_present' => [
                ['rid' => $speaker, 'role' => 'speaker'],
                ['rid' => $listener, 'role' => 'listener'],
            ],
            'payload' => $extra + ['text' => 'A line.', ...($source === null ? [] : ['source' => $source])],
            'request_id' => $requestId,
            'chain_id' => $chainId,
        ]));
        if ($spoken && $event->getDialogueStatus() === 'pending') {
            ContextManager::createDefault()->markDialogueSpoken((int) $event->getId(), SpeechConfirmation::Confirmed, 'played');
        }
    }

    /**
     * Registers and activates an NPC and returns its character id.
     */
    private function npc(string $name, string $rid): int
    {
        $characterId = Npc::registerActor(0, $name, 'skyrim.esm', $rid, null, null, null, null, null)['character_id'];
        Npc::activate($characterId, 'policy');

        return $characterId;
    }

    /**
     * Counts greeting rows.
     */
    private function rows(string $where = 'TRUE'): int
    {
        return (int) $this->schema?->connection->fetchOne("SELECT COUNT(*) FROM core_npc_greeting WHERE {$where}");
    }

    /**
     * Returns a random version 4 UUID.
     */
    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
