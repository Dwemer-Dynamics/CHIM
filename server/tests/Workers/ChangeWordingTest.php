<?php

/**
 * Tests which sentences of a profile text count as telling a change.
 */
declare(strict_types=1);

namespace Chim\Tests\Workers;

use Chim\Workers\DynamicBiography\ChangeWording;
use PHPUnit\Framework\TestCase;

final class ChangeWordingTest extends TestCase
{
    /**
     * Sentences that compare with another time are found; plain descriptions are not.
     */
    public function testFindsSentencesThatTellAChange(): void
    {
        $changes = [
            'She still eschews slang.',
            'Her laugh comes slower now.',
            'She no longer fears the quiet.',
            'The restlessness that once drove her is gone.',
            'Her tone is warmer than before.',
            'Her flattery has slowly softened.',
            'She is learning to trust silence.',
            'In recent hours, her words carry warmth.',
        ];
        $plain = [
            'She speaks courteously, with warm and sincere flattery.',
            'She uses the filler word "hmm" when she thinks.',
            'She has a scar and knows every inn.',
            'She answers at once.',
        ];

        $this->assertSame($changes, ChangeWording::sentences(implode(' ', [...$changes, ...$plain])));
    }

    /**
     * What the author wrote, and the NPC's own quoted phrases, are never reported.
     */
    public function testLeavesTheOriginalAndQuotedPhrasesAlone(): void
    {
        $original = 'She still believes in everyone.';
        $text = "{$original}\n- Greeting: \"Well, now, you are no longer a stranger!\"\nShe still sings.";

        $this->assertSame(['She still sings.'], ChangeWording::sentences($text, $original));
        $this->assertSame([], ChangeWording::sentences(''));
    }
}
