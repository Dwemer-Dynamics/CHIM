<?php

/**
 * Tests how a dialogue request becomes the context events of its player line and NPC reply.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\DialogueEventRecorder;
use Chim\Managers\ContextManager\NearbyCreatures;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DialogueEventRecorderTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';

    /**
     * The player speaks to the listener; other present actors are kept once each, invalid ones skipped.
     */
    public function testPlayerLineInput(): void
    {
        $input = DialogueEventRecorder::playerLineInput(self::PLAYTHROUGH, $this->request(), 'request-1', '00000014', 'ff000014');

        $this->assertSame(ContextEventType::Dialogue, $input->eventType);
        $this->assertSame([1681783040, 2967478298665300], [$input->gamets, $input->gametm]);
        $this->assertSame([
            ['rid' => '00000014', 'character_id' => null, 'role' => 'speaker'],
            ['rid' => 'FF000014', 'character_id' => null, 'role' => 'listener'],
            ['rid' => '0001A694', 'character_id' => null, 'role' => 'present'],
        ], $input->characters);
        $this->assertSame([['rid' => 'FF000014', 'character_id' => null]], $input->party);
        $this->assertSame(
            ['text' => 'Look at this', 'speaker_name' => 'Varek', 'listener_name' => 'Tonhir', 'input_mode' => 'standard'],
            $input->payload
        );
        $this->assertSame(['request-1', 'chain-1'], [$input->requestId, $input->chainId]);
    }

    /**
     * Creatures and enemies from actors.nearby go into the player line's payload, nearest first; never into the reply.
     */
    public function testPlayerLineKeepsNearbyCreatures(): void
    {
        $request = $this->request();
        $request['actors']['nearby'] = [
            ['rid' => '0003b547', 'name' => 'Giant', 'distance' => 3120.456, 'is_creature' => true, 'hostile' => true, 'in_combat' => false, 'dead' => false, 'far' => true],
            ['rid' => '00086386', 'name' => ' Wolf ', 'distance' => 410, 'is_creature' => true, 'dead' => true],
            ['rid' => '00000014', 'name' => 'Varek'],
            ['rid' => 'not-a-rid', 'name' => 'Ghost'],
            ['rid' => '0003B547', 'name' => 'Giant again'],
            ['rid' => '000A1B2C', 'name' => ''],
        ];

        $line = DialogueEventRecorder::playerLineInput(self::PLAYTHROUGH, $request, 'request-1', '00000014', 'ff000014');
        $this->assertSame([
            ['rid' => '00086386', 'name' => 'Wolf', 'distance' => 410.0, 'is_creature' => true, 'hostile' => false, 'in_combat' => false, 'dead' => true, 'far' => false],
            ['rid' => '0003B547', 'name' => 'Giant', 'distance' => 3120.46, 'is_creature' => true, 'hostile' => true, 'in_combat' => false, 'dead' => false, 'far' => true],
        ], $line->payload['nearby']);
        $this->assertCount(3, $line->characters);

        $reply = DialogueEventRecorder::npcReplyInput(self::PLAYTHROUGH, $request, 'request-1', '00000014', 'FF000014', ['text' => 'Run!']);
        $this->assertArrayNotHasKey('nearby', $reply->payload);
    }

    /**
     * At most NearbyCreatures::MAX_ENTRIES are kept, the nearest ones.
     */
    public function testNearbyCreaturesAreCapped(): void
    {
        $request = $this->request();
        $request['actors']['nearby'] = array_map(
            static fn (int $index): array => ['rid' => sprintf('%08X', 0x1000 + $index), 'name' => "Mudcrab {$index}", 'distance' => 1000 - $index],
            range(1, NearbyCreatures::MAX_ENTRIES + 5)
        );

        $nearby = NearbyCreatures::fromRequest($request);
        $this->assertCount(NearbyCreatures::MAX_ENTRIES, $nearby);
        $this->assertSame('Mudcrab ' . (NearbyCreatures::MAX_ENTRIES + 5), $nearby[0]['name']);
    }

    /**
     * The NPC reply swaps the roles and carries the generated speech; empty values are left out.
     */
    public function testNpcReplyInput(): void
    {
        $input = DialogueEventRecorder::npcReplyInput(self::PLAYTHROUGH, $this->request(), 'request-1', '00000014', 'FF000014', [
            'text' => 'Fine wares.',
            'mood' => 'happy',
            'gesture' => '',
        ]);

        $this->assertSame(['FF000014', 'speaker'], [$input->characters[0]['rid'], $input->characters[0]['role']]);
        $this->assertSame(['00000014', 'listener'], [$input->characters[1]['rid'], $input->characters[1]['role']]);
        $this->assertSame(
            ['text' => 'Fine wares.', 'speaker_name' => 'Tonhir', 'listener_name' => 'Varek', 'mood' => 'happy'],
            $input->payload
        );
    }

    /** A legacy translation on the speech object is ignored when recording a new reply. */
    public function testNpcReplyRecordsOnlySourceText(): void
    {
        $input = DialogueEventRecorder::npcReplyInput(self::PLAYTHROUGH, $this->request(), 'request-1', '00000014', 'FF000014', [
            'text' => 'Fine wares.',
            'translation' => ['text' => 'Feine Waren.'],
        ]);

        $this->assertSame('Fine wares.', $input->payload['text']);
        $this->assertArrayNotHasKey('translation', $input->payload);
    }

    /**
     * Without a routing listener there is nobody to reply.
     */
    public function testNpcReplyNeedsListener(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DialogueEventRecorder::npcReplyInput(self::PLAYTHROUGH, $this->request(), 'request-1', '00000014', null, ['text' => 'Hi']);
    }

    /**
     * Both lines keep a valid conversation_id in their event metadata; a missing or malformed one is not stored.
     */
    public function testConversationIdIsKeptOnlyWhenValid(): void
    {
        $request = $this->request();
        $this->assertSame([], DialogueEventRecorder::conversationMetadata($request));

        $request['conversation_id'] = '7c1e2a3b-4d5f-4a6b-8c7d-9e0f1a2b3c4d';
        $this->assertSame(['conversation_id' => '7c1e2a3b-4d5f-4a6b-8c7d-9e0f1a2b3c4d'], DialogueEventRecorder::conversationMetadata($request));

        foreach (['7C1E2A3B-4D5F-4A6B-8C7D-9E0F1A2B3C4D', 'conversation-1', 42, null] as $invalid) {
            $request['conversation_id'] = $invalid;
            $this->assertSame([], DialogueEventRecorder::conversationMetadata($request));
        }
    }

    /**
     * Returns a dialogue.request input like the DLL sends.
     *
     * @return array<string, mixed>
     */
    private function request(): array
    {
        return [
            'type' => 'dialogue.request',
            'gamets' => 1681783040,
            'gametm' => 2967478298665300,
            'chain_id' => 'chain-1',
            'actors' => [
                'present' => [['rid' => 'FF000014'], ['rid' => '00000014'], ['rid' => '0001a694'], ['rid' => 'not-a-rid'], ['name' => 'x']],
                'companions' => [['rid' => 'FF000014'], ['rid' => 'FF000014']],
            ],
            'dialogue' => ['speaker_rid' => '00000014', 'speaker_name' => 'Varek', 'text' => 'Look at this', 'input_mode' => 'standard', 'emotion' => null],
            'routing' => ['listener_rid' => 'FF000014', 'listener_name' => 'Tonhir'],
        ];
    }
}
