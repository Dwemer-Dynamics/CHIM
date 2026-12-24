<?php

/**
 * Tests the validation of game events before they reach the ContextManager.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextEventType;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContextEventInputTest extends TestCase
{
    private const PLAYTHROUGH = '3F2B8C1E-6A4D-4F7E-9B1A-2C5D8E0F4A77';

    /**
     * A complete event keeps its values, with the playthrough lowercased and rids normalized.
     */
    public function testAcceptsCompleteEvent(): void
    {
        $input = ContextEventInput::fromArray($this->event([
            'characters_present' => [['rid' => '0x1A694', 'role' => 'speaker'], ['character_id' => 7, 'role' => 'listener']],
            'party' => [['rid' => '0001A694']],
            'location_id' => 12,
            'chain_id' => ' chain-1 ',
            'payload' => ['text' => 'Hello'],
        ]));

        $this->assertSame(strtolower(self::PLAYTHROUGH), $input->playthroughId);
        $this->assertSame(ContextEventType::Dialogue, $input->eventType);
        $this->assertSame([
            ['rid' => '0001A694', 'character_id' => null, 'role' => 'speaker'],
            ['rid' => null, 'character_id' => 7, 'role' => 'listener'],
        ], $input->characters);
        $this->assertSame([['rid' => '0001A694', 'character_id' => null]], $input->party);
        $this->assertSame('chain-1', $input->chainId);
        $this->assertSame(['text' => 'Hello'], $input->payload);
        $this->assertTrue($input->hasRole('listener'));
        $this->assertFalse($input->hasRole('actor'));
    }

    /**
     * Each malformed event is rejected before anything is stored.
     *
     * @param array<string, mixed> $changes
     */
    #[DataProvider('invalidEvents')]
    public function testRejectsInvalidEvent(array $changes, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        ContextEventInput::fromArray(array_filter($this->event($changes), static fn (mixed $value): bool => $value !== 'REMOVE'));
    }

    /**
     * Lists invalid events with part of the expected message.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidEvents(): array
    {
        return [
            'missing gamets' => [['gamets' => 'REMOVE'], 'gamets'],
            'missing gametm' => [['gametm' => 'REMOVE'], 'gametm'],
            'negative gamets' => [['gamets' => -1], 'gamets'],
            'text gametm' => [['gametm' => '15'], 'gametm'],
            'quest is not supported yet' => [['event_type' => 'quest'], 'event_type'],
            'unknown type' => [['event_type' => 'dialogue.pending'], 'event_type'],
            'bad playthrough' => [['playthrough_id' => 'save-1'], 'playthrough_id'],
            'character without rid or id' => [['characters_present' => [['role' => 'speaker']]], 'characters_present[0]'],
            'character without role' => [['characters_present' => [['rid' => '00000014']]], 'role'],
            'bad rid' => [['party' => [['rid' => 'Lydia']]], 'party[0]'],
            'zero location' => [['location_id' => 0], 'location_id'],
            'list payload' => [['payload' => ['a', 'b']], 'payload'],
        ];
    }

    /**
     * The DLL may send the events the game produces, but not dialogue lines, book reads or location IDs.
     */
    public function testGameRequestRules(): void
    {
        $accepted = ContextEventInput::fromGameRequest($this->event([
            'type' => 'context.event',
            'event_type' => 'location',
            'payload' => ['name' => 'Whiterun'],
        ]));
        $this->assertSame(ContextEventType::Location, $accepted->eventType);

        $rejected = [
            'missing type' => ['event_type' => 'location'],
            'dialogue' => ['type' => 'context.event'],
            'book.read' => ['type' => 'context.event', 'event_type' => 'book.read', 'payload' => ['book_id' => 1, 'title' => 'A book']],
            'location_id' => ['type' => 'context.event', 'event_type' => 'location', 'location_id' => 12],
            // Only QuestObjectiveIngress accepts it, before any plugin filter could have produced it.
            'quest.objective_displayed' => ['type' => 'context.event', 'event_type' => 'quest.objective_displayed', 'request_id' => '6c1f9d3e-2b4a-4c8d-9e0f-000000000001',
                'payload' => ['plugin' => 'skyrim.esm', 'baseid' => '0003372B', 'objective_index' => 10, 'instance_id' => 0]],
        ];
        foreach ($rejected as $case => $changes) {
            try {
                ContextEventInput::fromGameRequest($this->event($changes));
                $this->fail("The game request with {$case} was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Returns a valid dialogue event with the given fields replaced.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function event(array $changes): array
    {
        return array_merge([
            'playthrough_id' => self::PLAYTHROUGH,
            'event_type' => 'dialogue',
            'gamets' => 1000,
            'gametm' => 15,
        ], $changes);
    }
}
