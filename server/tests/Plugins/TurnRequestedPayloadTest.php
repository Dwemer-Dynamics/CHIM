<?php

/**
 * Checks the plugin.turn.requested payload: the event name parts, speak() for both lengths, and skipping.
 */
declare(strict_types=1);

namespace Chim\Tests\Plugins;

use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\TurnCompletedEvent;
use Chim\Managers\PluginManager\Api\Payload\TurnRequestedPayload;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TurnRequestedPayloadTest extends TestCase
{
    private function payload(string $event = 'plugin.scene-watch.scene_changed'): TurnRequestedPayload
    {
        return new TurnRequestedPayload(
            'a0000000-0000-4000-8000-0000000000aa', '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77', $event, 7, 'Lydia', 1000, ['scene_id' => 'x']
        );
    }

    public function testTheHooksAreAnOwnerFilterAndADeferredEvent(): void
    {
        self::assertSame(Hooks::FILTER, Hooks::kindOf(Hooks::PLUGIN_TURN_REQUESTED));
        self::assertSame(Hooks::DEFERRED_EVENT, Hooks::kindOf(Hooks::PLUGIN_TURN_COMPLETED));
        self::assertNull(Hooks::kindOf('dialogue.plugin_comment'));
        self::assertNull(Hooks::kindOf('plugin.comment.completed'));
    }

    public function testTheEventNamesItsPlugin(): void
    {
        self::assertSame('scene-watch', $this->payload()->pluginId());
        self::assertSame('scene_changed', $this->payload()->name());
        self::assertNull($this->payload('dialogue')->pluginId());
        self::assertSame('', $this->payload('plugin.Bad.x')->name());
    }

    public function testSpeakMakesItReadyAndASkipUndoesIt(): void
    {
        $payload = $this->payload();
        self::assertFalse($payload->isReady());

        $short = $payload->speak('  React in character.  ', ['situation' => ' Lydia kisses you. ', 'max_words' => 40]);
        self::assertTrue($short->isReady());
        self::assertSame(['React in character.', 'short', 'Lydia kisses you.', 40], [$short->instruction, $short->length, $short->situation, $short->maxWords]);
        self::assertSame(['scene_id' => 'x'], $short->details);
        self::assertSame('a0000000-0000-4000-8000-0000000000aa', $short->turnId);

        $full = $payload->speak('Answer the guard.', ['length' => 'full', 'as_player' => ' Halt! ', 'rechat' => false]);
        self::assertSame(['full', 'Halt!', false], [$full->length, $full->asPlayer, $full->rechat]);

        $skipped = $short->skip('cooldown');
        self::assertFalse($skipped->isReady());
        self::assertSame('cooldown', $skipped->skipReason);
        self::assertTrue($skipped->speak('Again.')->isReady());
        $this->expectException(InvalidArgumentException::class);
        $short->skip('Not A Reason!');
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function badAnswers(): array
    {
        return [
            'empty instruction' => ['  ', []],
            'long instruction' => [str_repeat('a', TurnRequestedPayload::MAX_INSTRUCTION + 1), []],
            'long situation' => ['Speak.', ['situation' => str_repeat('a', TurnRequestedPayload::MAX_SITUATION + 1)]],
            'no words' => ['Speak.', ['max_words' => 0]],
            'too many words' => ['Speak.', ['max_words' => TurnRequestedPayload::MAX_WORDS + 1]],
            'unknown length' => ['Speak.', ['length' => 'medium']],
            'full turn with words' => ['Speak.', ['length' => 'full', 'max_words' => 20]],
            'short turn with rechat' => ['Speak.', ['rechat' => false]],
            'empty player line' => ['Speak.', ['length' => 'full', 'as_player' => ' ']],
        ];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('badAnswers')]
    public function testBadAnswersAreRefused(string $instruction, array $options): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->payload()->speak($instruction, $options);
    }

    public function testTheCompletedEventSurvivesTheQueue(): void
    {
        $event = new TurnCompletedEvent('p', 'a0000000-0000-4000-8000-0000000000aa', 'request', 'short', 7, 'plugin.x.y', 'skipped', 'busy', '2026-12-10T10:00:00+00:00');
        $stored = json_decode(json_encode($event->toArray(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        self::assertEquals($event, TurnCompletedEvent::fromArray($stored));
    }
}
