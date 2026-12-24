<?php

/**
 * Tests combat bark admission, cancellation and receipts against PostgreSQL: one stored time per playthrough, a fixed clock and the bark's own scope.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Core\Entities\System\CombatBark;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\CombatBarkAdmission;
use Chim\Managers\ContextManager\CombatBarkDialogue;
use Chim\Managers\MessageHandler\Message\MessageStateException;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Tests\MessageHandler\Support\FakeMessageNotifier;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class CombatBarkDialogueTest extends TestCase
{
    private const PLAYTHROUGH = '6a0f5b8e-2c4d-4e1f-9a3b-7d8c1e2f3a4b';
    private const SESSION = '1b2c3d4e-5f60-4718-8293-a4b5c6d7e8f9';
    private const OTHER_SESSION = '9f8e7d6c-5b4a-4392-8170-f6e5d4c3b2a1';
    private const LYDIA_RID = '000A2C94';
    private const AELA_RID = '0001A694';
    private const START = '2026-11-24 18:00:00.000000';

    private ?PostgresTestSchema $schema = null;
    private DateTimeImmutable $now;
    private MessageHandler $messages;
    private CombatBarkDialogue $barks;
    private int $lydia;
    private int $aela;

    /**
     * Creates fresh tables with one active playthrough in a known load, two registered NPCs and a conversation model, or skips without PostgreSQL.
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
        // The conversation model: the Standard chat mode's connector.
        $this->schema->connection->insert('core_profiles', ['id' => 1, 'label' => 'Default']);
        $this->schema->connection->update('core_chat_mode', ['connector_id' => 901], ['mode_key' => 'standard']);
        $this->lydia = $this->npc('Lydia', self::LYDIA_RID);
        $this->aela = $this->npc('Aela', self::AELA_RID);

        $this->now = new DateTimeImmutable(self::START, new DateTimeZone('UTC'));
        $clock = fn (): DateTimeImmutable => $this->now;
        $this->messages = new MessageHandler(new FakeMessageNotifier(), clock: $clock);
        $this->barks = new CombatBarkDialogue($this->messages, $clock);
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * Until the registry declares the period key every NPC uses the 30-second fallback; once it does, the NPC's own value applies, else Global.
     */
    public function testPeriodComesFromTheSettingOnlyOnceTheRegistryDeclaresIt(): void
    {
        $declared = in_array(CombatBarkDialogue::PERIOD_KEY, array_column((new ConfigManager())->definitions(), 'key'), true);
        if (!$declared) {
            $this->schema->connection->executeStatement(
                "UPDATE core_npc SET metadata = jsonb_build_object('settings', jsonb_build_object(CAST(? AS text), 45)) WHERE character_id = ?",
                [CombatBarkDialogue::PERIOD_KEY, $this->lydia]
            );
            $this->assertSame(['seconds' => 30, 'source' => CombatBarkDialogue::PERIOD_FALLBACK], $this->barks->period($this->lydia));
            $this->assertSame(['seconds' => 30, 'source' => CombatBarkDialogue::PERIOD_FALLBACK], $this->barks->period($this->aela));
            return;
        }

        (new ConfigManager())->set(CombatBarkDialogue::PERIOD_KEY, 20);
        $this->schema->connection->executeStatement(
            "UPDATE core_npc SET metadata = COALESCE(metadata, '{}'::jsonb) || jsonb_build_object('settings', jsonb_build_object(CAST(? AS text), 45)) "
            . 'WHERE character_id = ?',
            [CombatBarkDialogue::PERIOD_KEY, $this->lydia]
        );
        $this->assertSame(['seconds' => 45, 'source' => CombatBarkDialogue::PERIOD_FROM_SETTING], $this->barks->period($this->lydia));
        $this->assertSame(['seconds' => 20, 'source' => CombatBarkDialogue::PERIOD_FROM_SETTING], $this->barks->period($this->aela));

        // Aela barks; at +20 Lydia, with her own 45 seconds, is still silenced while Aela's 20 have passed.
        $first = $this->barks->accept($this->bark($this->aela, self::AELA_RID));
        $this->assertSame(CombatBarkDialogue::ACCEPTED, $first['outcome']);
        $this->messages->cancel($first['message_id']);
        $this->now = $this->at(20);
        $this->assertSame('cooling_down', $this->barks->accept($this->bark($this->lydia, self::LYDIA_RID))['reason']);
        $this->assertSame(CombatBarkDialogue::ACCEPTED, $this->barks->accept($this->bark($this->aela, self::AELA_RID))['outcome']);
    }

    /**
     * An admitted bark stores one time for the playthrough and is queued in its own scope for 15 seconds; another NPC is silenced until 30 seconds have passed.
     */
    public function testOneStoredTimeSilencesEveryNpcAndRefusalsDoNotMoveIt(): void
    {
        $first = $this->barks->accept($this->bark($this->lydia, self::LYDIA_RID));
        $this->assertSame(CombatBarkDialogue::ACCEPTED, $first['outcome']);
        // The registry declares the key, so the default of 30 seconds is read as a setting.
        $this->assertSame(['seconds' => 30, 'source' => CombatBarkDialogue::PERIOD_FROM_SETTING], $first['period']);
        $queued = QueuedMessage::findById($first['message_id']);
        $this->assertSame(CombatBarkDialogue::SCOPE, $queued->getRequestScope());
        $this->assertEquals($this->at(15), $queued->getExpiresAt());
        $this->assertEquals($this->at(0), $this->storedTime());
        $this->assertSame(1, $this->rows('core_combat_bark'));

        // The first bark is still live, so Aela waits as "busy"; once it is gone she is still inside the shared period.
        $this->now = $this->at(5);
        $this->assertSame('busy', $this->barks->accept($this->bark($this->aela, self::AELA_RID))['reason']);
        $this->messages->cancel($first['message_id']);
        $this->now = $this->at(20);
        $this->assertSame('cooling_down', $this->barks->accept($this->bark($this->aela, self::AELA_RID))['reason']);
        $this->now = $this->at(29);
        $this->assertSame('cooling_down', $this->barks->accept($this->bark($this->lydia, self::LYDIA_RID))['reason']);
        $this->assertEquals($this->at(0), $this->storedTime(), 'Refused barks leave the stored time alone.');

        $this->now = $this->at(30);
        $second = $this->barks->accept($this->bark($this->aela, self::AELA_RID));
        $this->assertSame(CombatBarkDialogue::ACCEPTED, $second['outcome']);
        $this->assertEquals($this->at(30), $this->storedTime());
        $this->assertSame(1, $this->rows('core_combat_bark'), 'Still one row for the whole playthrough.');
        // Every decision but the stale and duplicate ones is a stored request; refusals are cancelled.
        $this->assertSame(5, $this->rows('core_dialogue_request', "request_type = 'dialogue.combat_bark'"));
        $this->assertSame(3, $this->rows('core_dialogue_request', "request_type = 'dialogue.combat_bark' AND status = 'cancelled'"));
    }

    /**
     * A stale load, a replayed chain, an inactive playthrough, other live dialogue and an excluded or unresolved speaker are refused without moving the time.
     */
    public function testRefusalsStoreNoTime(): void
    {
        $stale = $this->bark($this->lydia, self::LYDIA_RID, session: self::OTHER_SESSION);
        $this->assertSame(['outcome' => CombatBarkDialogue::SKIPPED, 'reason' => 'stale_session'], $this->barks->accept($stale));
        $this->assertSame(0, $this->rows('core_dialogue_request'), 'A stale load stores no request.');

        $this->assertSame('unresolved_speaker', $this->barks->accept($this->bark($this->lydia, self::AELA_RID))['reason']);

        $player = $this->messages->createRequest('player', ['type' => 'dialogue.request']);
        $live = $this->messages->enqueue($player, 'dialogue');
        $this->assertSame('busy', $this->barks->accept($this->bark($this->lydia, self::LYDIA_RID))['reason']);
        $this->messages->cancel($live->id);

        $bark = $this->bark($this->lydia, self::LYDIA_RID);
        $this->assertSame(CombatBarkDialogue::ACCEPTED, $this->barks->accept($bark)['outcome']);
        $this->now = $this->at(60);
        $this->assertSame(['outcome' => CombatBarkDialogue::SKIPPED, 'reason' => 'duplicate_chain'], $this->barks->accept($bark));
        $this->assertEquals($this->at(0), $this->storedTime());

        $this->schema->connection->executeStatement('UPDATE core_playthrough SET active = false');
        $this->assertSame(['outcome' => CombatBarkDialogue::INACTIVE], $this->barks->accept($this->bark($this->lydia, self::LYDIA_RID)));
        $this->assertNull($this->barks->cancel(self::PLAYTHROUGH, $bark['chain_id'], self::SESSION));
    }

    /**
     * combat_bark_only cancels the named bark and nothing else: not another chain, not another session, not ordinary dialogue.
     */
    public function testCancelReachesOnlyTheNamedBark(): void
    {
        $bark = $this->bark($this->lydia, self::LYDIA_RID);
        $accepted = $this->barks->accept($bark);
        $player = $this->messages->enqueue($this->messages->createRequest('player', ['type' => 'dialogue.request']), 'dialogue');

        $this->assertSame(0, $this->barks->cancel(self::PLAYTHROUGH, $this->uuid(), self::SESSION));
        $this->assertSame(0, $this->barks->cancel(self::PLAYTHROUGH, $bark['chain_id'], self::OTHER_SESSION));
        $this->assertSame(1, $this->barks->cancel(self::PLAYTHROUGH, $bark['chain_id'], self::SESSION));
        $this->assertSame(MessageStatus::Cancelled, QueuedMessage::findById($accepted['message_id'])->getStatus());
        $this->assertSame(MessageStatus::Pending, QueuedMessage::findById($player->id)->getStatus());
        $this->assertSame('cancelled', $this->schema->connection->fetchOne(
            'SELECT status FROM core_dialogue_request WHERE request_id = ?',
            [$accepted['request']->requestId]
        ));
        $this->assertEquals($this->at(0), $this->storedTime(), 'A cancelled bark still used its turn.');

        $input = ['chain_id' => $bark['chain_id']];
        $this->assertSame(['chain_id' => $bark['chain_id'], 'session_id' => self::SESSION],
            CombatBarkDialogue::cancelTarget($input, ['session_id' => self::SESSION, CombatBarkDialogue::CANCEL_FLAG => true]));
        foreach ([[$input, []], [$input + ['request_id' => 'x'], ['session_id' => self::SESSION]],
            [$input, ['session_id' => self::SESSION, 'companion_comment_only' => true]]] as [$cancel, $body]) {
            try {
                CombatBarkDialogue::cancelTarget($cancel, $body);
                $this->fail('An incomplete or mixed bark cancel was accepted.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * The game's ordinary receipt, without a speaker, counts only for the delivered bark of the exact message, request, playthrough,
     * session and chain, whose stored result names the speaker RID and character it was queued for, while that load is current.
     */
    public function testReceiptMatchesOnlyTheExactDeliveredBark(): void
    {
        [$bark, $accepted, $receipt] = $this->barkAndReceipt($this->lydia, self::LYDIA_RID);
        $id = $accepted['message_id'];
        $this->assertFalse(CombatBarkDialogue::receiptMatches(QueuedMessage::findById($id), $receipt), 'Not delivered yet.');

        $this->deliver($accepted, $bark);
        $queued = QueuedMessage::findById($id);
        $this->assertTrue(CombatBarkDialogue::receiptMatches($queued, $receipt));
        foreach ([
            'request' => ['request_id' => 'other-request'] + $receipt,
            'no request' => ['request_id' => null] + $receipt,
            'chain' => ['chain_id' => $this->uuid()] + $receipt,
            'no chain' => ['chain_id' => null] + $receipt,
            'session' => ['session_id' => self::OTHER_SESSION] + $receipt,
            'no session' => ['session_id' => null] + $receipt,
            'playthrough' => ['playthrough_id' => '0b0f5b8e-2c4d-4e1f-9a3b-7d8c1e2f3a4b'] + $receipt,
            'message' => ['message_id' => $id + 1000] + $receipt,
        ] as $label => $wrong) {
            $this->assertFalse(CombatBarkDialogue::receiptMatches($queued, $wrong), "Wrong {$label}.");
        }

        // The stored result, not the report, carries the speaker: a result naming another speaker, character, kind or origin never matches.
        foreach ([
            'speaker RID' => [['speaker_rid' => self::AELA_RID], []],
            'character' => [['speaker_character_id' => $this->aela], []],
            'character as text' => [['speaker_character_id' => (string) $this->lydia], []],
            'kind' => [['kind' => 'companion_comment'], []],
            'origin request' => [[], ['origin_request_id' => 'other-request']],
            'result chain' => [[], ['chain_id' => $this->uuid()]],
            'result session' => [[], ['session_id' => self::OTHER_SESSION]],
        ] as $label => [$result, $envelope]) {
            $this->now = $this->now->modify('+30 seconds');
            [$otherBark, $other, $otherReceipt] = $this->barkAndReceipt($this->lydia, self::LYDIA_RID);
            $this->deliver($other, $otherBark, $result, $envelope);
            $this->assertFalse(CombatBarkDialogue::receiptMatches(QueuedMessage::findById($other['message_id']), $otherReceipt), "Stored {$label}.");
            // A receipt for one bark never settles another delivered bark either.
            $this->assertFalse(CombatBarkDialogue::receiptMatches($queued, ['message_id' => $id] + $otherReceipt), "Owner of {$label}.");
        }
        $this->assertTrue(CombatBarkDialogue::receiptMatches($queued, $receipt));

        // A new load of the same playthrough makes the old session's receipt stale, and so does another active playthrough.
        $this->schema->connection->executeStatement('UPDATE core_playthrough SET companion_comment_session = ?', [self::OTHER_SESSION]);
        $this->assertFalse(CombatBarkDialogue::receiptMatches($queued, $receipt));
        $this->schema->connection->executeStatement('UPDATE core_playthrough SET companion_comment_session = ?', [self::SESSION]);
        $this->assertTrue(CombatBarkDialogue::receiptMatches($queued, $receipt));
        $this->schema->connection->executeStatement('UPDATE core_playthrough SET active = false');
        $this->assertFalse(CombatBarkDialogue::receiptMatches($queued, $receipt));
    }

    /**
     * A cancel after the line was completed but before the game fetched it withdraws it for good; once delivered, a cancel
     * changes nothing and the delivered bark's receipt still counts. Neither ever touches another bark or ordinary dialogue.
     */
    public function testCancelRacesWithCompletionAndDelivery(): void
    {
        [$bark, $accepted, $receipt] = $this->barkAndReceipt($this->lydia, self::LYDIA_RID);
        $player = $this->messages->enqueue($this->messages->createRequest('player', ['type' => 'dialogue.request']), 'dialogue');
        $this->deliver($accepted, $bark, fetch: false);
        $this->assertSame(1, $this->barks->cancel(self::PLAYTHROUGH, $bark['chain_id'], self::SESSION));
        $this->assertSame(MessageStatus::Cancelled, QueuedMessage::findById($accepted['message_id'])->getStatus());
        try {
            $this->messages->getCompleted($accepted['message_id']);
            $this->fail('A cancelled bark was handed out.');
        } catch (MessageStateException) {
            $this->addToAssertionCount(1);
        }
        $this->assertFalse(CombatBarkDialogue::receiptMatches(QueuedMessage::findById($accepted['message_id']), $receipt));
        $this->assertSame(0, $this->barks->cancel(self::PLAYTHROUGH, $bark['chain_id'], self::SESSION), 'A second cancel finds nothing.');
        $this->assertSame(MessageStatus::Pending, QueuedMessage::findById($player->id)->getStatus());
        $this->messages->cancel($player->id);

        $this->now = $this->at(30);
        [$second, $delivered, $secondReceipt] = $this->barkAndReceipt($this->aela, self::AELA_RID);
        $this->deliver($delivered, $second);
        $this->assertSame(0, $this->barks->cancel(self::PLAYTHROUGH, $second['chain_id'], self::SESSION));
        $this->assertSame(MessageStatus::Delivered, QueuedMessage::findById($delivered['message_id'])->getStatus());
        $this->assertTrue(CombatBarkDialogue::receiptMatches(QueuedMessage::findById($delivered['message_id']), $secondReceipt));
        $this->assertSame('cancelled', $this->schema->connection->fetchOne(
            'SELECT status FROM core_dialogue_request WHERE request_id = ?',
            [$accepted['request']->requestId]
        ));
    }

    /**
     * Accepts a bark and returns it, what accept() returned, and the receipt the game would send for it, as the spoken route validates it.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function barkAndReceipt(int $characterId, string $rid): array
    {
        $bark = $this->bark($characterId, $rid);
        $accepted = $this->barks->accept($bark);
        $this->assertSame(CombatBarkDialogue::ACCEPTED, $accepted['outcome']);
        $receipt = ['playthrough_id' => self::PLAYTHROUGH, 'message_id' => $accepted['message_id'],
            'request_id' => $accepted['request']->requestId, 'chain_id' => $bark['chain_id'], 'session_id' => self::SESSION];

        return [$bark, $accepted, $receipt];
    }

    /**
     * Completes an accepted bark with the result generate() publishes, changed by the overrides, and delivers it to the game.
     *
     * @param array<string, mixed> $accepted
     * @param array<string, mixed> $bark
     * @param array<string, mixed> $result
     * @param array<string, mixed> $envelope
     */
    private function deliver(array $accepted, array $bark, array $result = [], array $envelope = [], bool $fetch = true): void
    {
        $this->messages->complete($accepted['message_id'], $envelope + [
            'type' => 'dialogue.result', 'session_id' => $bark['session_id'], 'origin_request_id' => $accepted['request']->requestId,
            'chain_id' => $bark['chain_id'],
            'result' => $result + ['kind' => CombatBarkDialogue::KIND, 'speaker_rid' => $bark['speaker_rid'],
                'speaker_character_id' => $bark['speaker_character_id'], 'requires_audio' => false,
                'speech' => ['text' => 'For Skyrim!', 'listener_rid' => '00000014', 'audio_file' => '']],
        ]);
        if ($fetch) {
            $this->messages->getCompleted($accepted['message_id']);
        }
    }

    /**
     * Returns a valid bark request for one NPC, in a fresh chain.
     *
     * @return array<string, mixed>
     */
    private function bark(int $characterId, string $rid, string $session = self::SESSION): array
    {
        return CombatBarkDialogue::validate([
            'type' => CombatBarkDialogue::TYPE, 'playthrough_id' => self::PLAYTHROUGH, 'session_id' => $session,
            'chain_id' => $this->uuid(), 'gamets' => 1000, 'gametm' => 2000, 'speaker_rid' => $rid, 'speaker_character_id' => $characterId,
        ]);
    }

    /**
     * Registers and activates an NPC with the Skyrim.esm reference of the RID, and returns its character ID.
     */
    private function npc(string $name, string $rid): int
    {
        $characterId = Npc::registerActor(0, $name, 'skyrim.esm', $rid, null, null, null, null, null)['character_id'];
        Npc::activate($characterId, 'policy');

        return $characterId;
    }

    /**
     * Returns the stored combat bark time of the playthrough, read in its own transaction.
     */
    private function storedTime(): ?DateTimeImmutable
    {
        return CombatBark::open(self::PLAYTHROUGH)->lastAdmitted();
    }

    /**
     * Counts rows of a table that match a condition.
     */
    private function rows(string $table, string $where = 'TRUE'): int
    {
        return (int) $this->schema->connection->fetchOne("SELECT COUNT(*) FROM {$table} WHERE {$where}");
    }

    /**
     * Returns the fixed test clock $seconds after the start, in UTC.
     */
    private function at(int $seconds): DateTimeImmutable
    {
        return (new DateTimeImmutable(self::START, new DateTimeZone('UTC')))->modify('+' . $seconds . ' seconds');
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
