<?php

declare(strict_types=1);

namespace Chim\Tests\Plugins;

use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\DialogueReplyPayload;
use Chim\Managers\PluginManager\Api\Payload\PromptMessagesPayload;
use Chim\Managers\PluginManager\Api\Payload\ReplyCheckedPayload;
use Chim\Managers\PluginManager\Api\Payload\ResponseSchemaPayload;
use Chim\Managers\PluginManager\Api\Payload\SpeechTranscriptPayload;
use Chim\Managers\PluginManager\Api\Payload\TtsTextPayload;
use Chim\Managers\PluginManager\Api\Payload\TtsVoicePayload;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Checks that hook values refuse changes that would break chim.
 */
final class PayloadTest extends TestCase
{
    public function testPluginSectionsAreCheckedAndReplacedByName(): void
    {
        $payload = new ContextSectionsPayload('p', 1, 10, null, ['world' => []]);
        $payload = $payload->withPluginSection('notes', ['one'])->withPluginSection('notes', ['two'], 'world');

        self::assertSame([['name' => 'notes', 'after' => 'world', 'lines' => ['two']]], $payload->pluginSections());
        self::assertSame([], $payload->withPluginSection('notes', [])->pluginSections());
        self::assertSame('inventory', $payload->withPluginSection('notes', ['x'], 'inventory')->pluginSections()[0]['after']);
        $this->assertRefused(static fn () => $payload->withPluginSection('world', ['x']));
        $this->assertRefused(static fn () => $payload->withPluginSection('Bad Name', ['x']));
        $this->assertRefused(static fn () => $payload->withPluginSection('notes', ['x'], 'history'));
        $this->assertRefused(static fn () => $payload->withPluginSection('notes', array_fill(0, 51, 'x')));
        $this->assertRefused(static fn () => $payload->withSection('plugins', []));
    }

    public function testForcedReplyFieldsAreCheckedAndTheLastCallWins(): void
    {
        // A new emotion without an intensity drops the earlier intensity; the listener is a character id.
        $payload = (new ContextSectionsPayload('p', 1, 10, null, []))
            ->withForcedEmotion('sexy', 'strong')
            ->withForcedListener(12)
            ->withForcedEmotion('drunk');

        self::assertSame(['emotion' => 'drunk', 'listener_character_id' => 12], $payload->forcedReplyFields());
        self::assertSame($payload->forcedReplyFields(), $payload->withSection('world', [])->forcedReplyFields(), 'other changes keep them');
        self::assertSame(['listener_character_id' => ContextSectionsPayload::PLAYER],
            (new ContextSectionsPayload('p', 1, 10, null, []))->withForcedListener(ContextSectionsPayload::PLAYER)->forcedReplyFields());
        $this->assertRefused(static fn () => $payload->withForcedEmotion('Very Happy'));
        $this->assertRefused(static fn () => $payload->withForcedEmotion('happy', 'STRONG'));
        $this->assertRefused(static fn () => $payload->withForcedListener(-1));
    }

    public function testOtherValuesRefuseBrokenChanges(): void
    {
        $this->assertRefused(static fn () => (new ResponseSchemaPayload())->withField('message', 'mine'));
        $this->assertRefused(static fn () => (new ResponseSchemaPayload())->withField('note', ''));
        $this->assertRefused(static fn () => (new DialogueReplyPayload('r', ['message' => 'Hi']))->withMessage(' '));
        $this->assertRefused(static fn () => (new PromptMessagesPayload('r', []))->withMessages([['role' => 'tool', 'content' => 'x']]));
        $this->assertRefused(static fn () => (new TtsTextPayload('Hi', 'v', null, 'pockettts'))->withText(''));
        $this->assertRefused(static fn () => (new SpeechTranscriptPayload('Hi', false, false))->withText(' '));
        $this->assertRefused(static fn () => (new TtsVoicePayload(7, 'v'))->withVoiceId(''));
    }

    public function testCheckedReplyChangesOnlyPluginFields(): void
    {
        $payload = new ReplyCheckedPayload('r', 7, ['message' => 'Hi', 'mood' => 9], ['mood']);

        self::assertSame(['message' => 'Hi', 'mood' => 5], $payload->withField('mood', 5)->reply);
        self::assertSame(['message' => 'Hi'], $payload->withField('mood', null)->reply);
        $this->assertRefused(static fn () => $payload->withField('message', 'Bye'));
    }

    /**
     * Checks that an action is refused.
     */
    private function assertRefused(callable $action): void
    {
        try {
            $action();
            self::fail('The change should have been refused.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    /**
     * Every deferred payload survives the queue: a row an older chim stored without newer fields still loads, with
     * defaults, and storing what it loaded gives the same row back.
     */
    public function testDeferredPayloadsRoundTripAndReadMissingFieldsAsDefaults(): void
    {
        foreach (array_unique(Hooks::DEFERRED_PAYLOADS) as $class) {
            $stored = $class::fromArray([])->toArray();
            self::assertSame($stored, $class::fromArray($stored)->toArray(), $class);
        }
    }
}
