<?php

/**
 * Tests that PlayerLineDelivery accepts dialogue.compliance "obey" only on a direct player line.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Managers\ContextManager\PlayerLineDelivery;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlayerLineDeliveryTest extends TestCase
{
    public function testObeyIsAcceptedOnStandardAndVoiceLines(): void
    {
        foreach (['standard', 'voice'] as $mode) {
            $fields = PlayerLineDelivery::fromDialogue(['text' => 'Follow me.', 'input_mode' => $mode, 'compliance' => 'obey']);
            $this->assertSame('obey', $fields['compliance'], $mode);
        }
        $this->assertNull(PlayerLineDelivery::fromDialogue(['text' => 'Follow me.', 'input_mode' => 'standard'])['compliance']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function refusedDialogues(): array
    {
        return [
            'other value' => [['text' => 'x', 'input_mode' => 'standard', 'compliance' => 'Obey']],
            'explicit null' => [['text' => 'x', 'input_mode' => 'standard', 'compliance' => null]],
            'not a string' => [['text' => 'x', 'input_mode' => 'standard', 'compliance' => true]],
            'soulgaze' => [['input_mode' => 'soulgaze', 'compliance' => 'obey']],
            'action result' => [['text' => 'x', 'input_mode' => 'action_result', 'compliance' => 'obey']],
            'missing input mode' => [['text' => 'x', 'compliance' => 'obey']],
        ];
    }

    /**
     * @param array<string, mixed> $dialogue
     */
    #[DataProvider('refusedDialogues')]
    public function testOtherValuesAndInputModesAreRefused(array $dialogue): void
    {
        $this->expectException(InvalidArgumentException::class);
        PlayerLineDelivery::fromDialogue($dialogue);
    }
}
