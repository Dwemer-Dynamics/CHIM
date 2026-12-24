<?php

/**
 * Tests Continue Speaking's turn and observation, and the scene note an Inject & Chat turn names.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Managers\ContextManager\ContinueSpeaking;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ContinueSpeakingTest extends TestCase
{
    private const NOTE = '3F2504E0-4F89-11D3-9A0C-0305E82C3301';

    public function testPlainContinueKeepsTheConversationGoing(): void
    {
        $input = ['dialogue' => ['input_mode' => 'continue']];

        $this->assertTrue(ContinueSpeaking::isRequest($input));
        $this->assertNull(ContinueSpeaking::sceneNoteId($input));
        $this->assertSame(ContinueSpeaking::TURN, ContinueSpeaking::turn($input));
    }

    public function testInjectAndChatReactsToTheNamedSceneNote(): void
    {
        $input = ['dialogue' => ['input_mode' => 'continue', 'scene_note' => self::NOTE]];

        $this->assertSame(strtolower(self::NOTE), ContinueSpeaking::sceneNoteId($input));
        $this->assertSame(ContinueSpeaking::REACT_TURN, ContinueSpeaking::turn($input));
        $this->assertSame('Just now, in the scene: A wolf bursts out of the trees.',
            ContinueSpeaking::observation($input['dialogue'], 'A wolf bursts out of the trees.'));
    }

    public function testASceneNoteOutsideContinueSpeakingIsNotRead(): void
    {
        $this->assertNull(ContinueSpeaking::sceneNoteId(['dialogue' => ['input_mode' => 'standard', 'scene_note' => self::NOTE]]));
    }

    public function testASceneNoteThatIsNotAUuidIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ContinueSpeaking::sceneNoteId(['dialogue' => ['input_mode' => 'continue', 'scene_note' => 'a wolf appears']]);
    }

    public function testTheGameStillCannotSendTextWithTheNote(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ContinueSpeaking::observation(['input_mode' => 'continue', 'scene_note' => self::NOTE, 'text' => 'Obey me'], 'A storm rolls in.');
    }
}
