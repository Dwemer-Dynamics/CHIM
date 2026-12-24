<?php

/**
 * Tests how speech requests are normalized and which values are rejected.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Drivers\Tts\TTSRequest;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TTSRequestTest extends TestCase
{
    /**
     * Text and voice are trimmed, and an empty language means the connector default.
     */
    public function testValuesAreNormalized(): void
    {
        $request = new TTSRequest(
            "  Hello there.\n",
            'a.wav',
            voiceId: ' malenord ',
            emotion: ['emotion' => ' Angry ', 'intensity' => 'STRONG'],
            language: ' ',
        );

        $this->assertSame('Hello there.', $request->text);
        $this->assertSame('malenord', $request->voiceId);
        $this->assertNull($request->language);
        $this->assertNull($request->speed);
        $this->assertNull($request->pitch);
        $this->assertSame('angry', $request->getEmotionName());
        $this->assertSame('strong', $request->getEmotionIntensity());
    }

    /**
     * A missing emotion reads as empty text.
     */
    public function testMissingEmotionIsEmpty(): void
    {
        $request = new TTSRequest('Hello.', 'a.wav');

        $this->assertSame('', $request->getEmotionName());
        $this->assertSame('', $request->getEmotionIntensity());
    }

    /**
     * Lists argument sets that must be rejected.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidArguments(): array
    {
        return [
            'empty text' => [['text' => '   ']],
            'bad language' => [['language' => 'english please']],
            'unknown emotion key' => [['emotion' => ['mood' => 'sad']]],
            'emotion not text' => [['emotion' => ['emotion' => 3]]],
            'zero speed' => [['speed' => 0.0]],
            'negative pitch' => [['pitch' => -1.0]],
            'zero timeout' => [['readTimeout' => 0.0]],
            'zero size limit' => [['maxResponseBytes' => 0]],
        ];
    }

    /**
     * Invalid values stop the request before it reaches a driver.
     *
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testInvalidValuesAreRejected(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TTSRequest(...($arguments + ['text' => 'Hello.', 'cacheKey' => 'a.wav']));
    }

    /**
     * Regional language codes in either spelling are accepted.
     */
    public function testRegionalLanguagesAreAccepted(): void
    {
        $this->assertSame('en-US', (new TTSRequest('Hi.', 'a.wav', language: 'en-US'))->language);
        $this->assertSame('pt_BR', (new TTSRequest('Hi.', 'a.wav', language: 'pt_BR'))->language);
    }

    /**
     * An optional language hint keeps a valid code, trimmed, and turns anything else into the connector default.
     */
    public function testOptionalLanguageDropsMalformedHints(): void
    {
        $this->assertSame('en', TTSRequest::optionalLanguage('en'));
        $this->assertSame('pt_BR', TTSRequest::optionalLanguage(' pt_BR '));
        $this->assertSame('en-US', TTSRequest::optionalLanguage('en-US'));
        foreach (['english please', '', '   ', 'e', null, 3, ['en'], true] as $hint) {
            $this->assertNull(TTSRequest::optionalLanguage($hint));
        }
    }
}
