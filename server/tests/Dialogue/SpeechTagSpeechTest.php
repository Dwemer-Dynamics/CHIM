<?php

/**
 * Tests the speech-tag pass: the fixed instruction, clean display text, and the one NPC sound.
 *
 * No connector or provider is called. The stream checks compare split updates with the whole message.
 */
declare(strict_types=1);

namespace Chim\Tests\Dialogue;

use Chim\Managers\CharacterManager\SpeechTagSpeech;
use PHPUnit\Framework\TestCase;

final class SpeechTagSpeechTest extends TestCase
{
    /** @var list<string> */
    private const SOUNDS = ['breathe', 'clear_throat', 'cough', 'laugh', 'sigh', 'yawn'];

    /** A connector that performs no sounds adds no instruction and does not change the message. */
    public function testUnsupportedSoundsLeaveTheMessageByteForByte(): void
    {
        $message = '  Hello [laugh] there. ';

        self::assertSame('', SpeechTagSpeech::instruction([]));
        self::assertSame([], SpeechTagSpeech::approvedSounds(null));
        self::assertSame($message, SpeechTagSpeech::display($message, []));

        $stream = SpeechTagSpeech::begin([]);
        self::assertSame('  Hello ', $stream->push('  Hello '));
        self::assertSame('[laugh] there. ', $stream->push('[laugh] there. '));
        self::assertSame('', $stream->finish());
        self::assertNull($stream->takeNpcSound($message));
    }

    /** The instruction names only the approved sounds and asks for one opening tag. */
    public function testInstructionIsFixedToTheApprovedSounds(): void
    {
        $instruction = SpeechTagSpeech::instruction(['laugh', 'sigh']);

        self::assertStringContainsString('exactly one of these tags and no other bracketed tag: [laugh], [sigh]', $instruction);
        self::assertStringContainsString('Put that tag at the very start, then the words.', $instruction);
        self::assertStringNotContainsString('emotion', strtolower($instruction));
        self::assertStringNotContainsString('whisper', $instruction);
        self::assertSame(
            ['laugh', 'sigh'],
            SpeechTagSpeech::canonicalTags([' Laugh ', 'sigh', 'sigh', 'not a tag', '[cough]', ''])
        );
        self::assertCount(8, SpeechTagSpeech::canonicalTags([
            'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine',
        ]));
    }

    /** An approved opening tag is separated from prose, including unrecognized bracketed words. */
    public function testOpeningSoundIsNpcOnlyAndBracketedWordsStay(): void
    {
        $message = '[LAUGH] [whisper] Hello there.';
        $clean = SpeechTagSpeech::display($message, self::SOUNDS);
        $stream = SpeechTagSpeech::begin(self::SOUNDS);
        $stream->push($message);
        $stream->finish();

        self::assertSame('[whisper] Hello there.', $clean);
        self::assertSame('laugh', $stream->takeNpcSound($clean));
        self::assertNull($stream->takeNpcSound('How are you?'));
        self::assertNull($stream->takeNpcSound(' '));
    }

    /** A tag with no words does not become a voice request, and a later line can still take the sound. */
    public function testEmptyWordsDoNotUseTheSound(): void
    {
        $stream = SpeechTagSpeech::begin(self::SOUNDS);
        $stream->push('[laugh]');
        $stream->finish();

        self::assertSame('', SpeechTagSpeech::display('[laugh]', self::SOUNDS));
        self::assertNull($stream->takeNpcSound(''));
        self::assertNull($stream->takeNpcSound('   '));
        self::assertNull($stream->takeNpcSound('[sighs]'));
        self::assertNull($stream->takeNpcSound('*sighs*.'));
        self::assertSame('laugh', $stream->takeNpcSound('Hello.'));
    }

    /** Narration stays untagged. The first NPC words after it receive the opening sound once. */
    public function testNarrationDoesNotReceiveTheOpeningSound(): void
    {
        $clean = SpeechTagSpeech::display('[sigh] *She turns.* Hello.', self::SOUNDS);
        $stream = SpeechTagSpeech::begin(self::SOUNDS);
        $stream->push('[sigh] *She turns.* Hello.');
        $stream->finish();

        self::assertSame('*She turns.* Hello.', $clean);
        self::assertSame('sigh', $stream->takeNpcSound('Hello.'));
        self::assertNull($stream->takeNpcSound('She turns.'));
    }

    /** Split updates, including a tag cut in half, match the whole message with its tags removed. */
    public function testStreamedFragmentsMatchTheWholeMessage(): void
    {
        $samples = [
            'Hello there.',
            'Hello  there.',
            '  Hello [laugh] there. ',
            '[laugh] Hello there. How are you?',
            '[whisper] [sad] Hello there.',
            'Hello [sad] there.',
            '[laugh] Visit [the ruined tower] at dawn.',
            'The sign says [the ruined tower',
            'Hello [sad].',
            'Hello [sad]there',
            '[laugh][sigh] Hello.',
            'Look, a [bracket] in the line.',
            'Hello [',
            'Hello [not-closed',
        ];
        self::assertSame('Visit [the ruined tower] at dawn.', SpeechTagSpeech::display(
            '[laugh] Visit [the ruined tower] at dawn.', self::SOUNDS
        ));
        self::assertSame('Read [the notice', SpeechTagSpeech::display('Read [the notice', self::SOUNDS));
        foreach ($samples as $message) {
            $whole = SpeechTagSpeech::display($message, self::SOUNDS);
            $stream = SpeechTagSpeech::begin(self::SOUNDS);
            $joined = '';
            $length = strlen($message);
            for ($index = 0; $index < $length; $index += 2) {
                $joined .= $stream->push(substr($message, $index, 2));
            }
            $joined .= $stream->finish();
            self::assertSame($whole, $joined, $message);
        }
    }

    /** A discarded pass can read the same message again, and the second attempt keeps its own sound. */
    public function testResetReadsTheMessageAgain(): void
    {
        $stream = SpeechTagSpeech::begin(self::SOUNDS);
        $stream->push('[laugh] Hel');
        $stream->reset();
        self::assertSame('Hello.', $stream->push('[sigh] Hello.') . $stream->finish());
        self::assertSame('sigh', $stream->takeNpcSound('Hello.'));
    }
}
