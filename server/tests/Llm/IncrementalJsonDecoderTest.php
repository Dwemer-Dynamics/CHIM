<?php

/**
 * Tests that JSON replies are decoded correctly however the model output is split.
 */
declare(strict_types=1);

namespace Chim\Tests\Llm;

use Chim\Drivers\Llm\Exception\ResponseParseException;
use Chim\Drivers\Llm\Response\IncrementalJsonDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IncrementalJsonDecoderTest extends TestCase
{
    /**
     * Splitting the reply at every possible byte must give the same fields as decoding it whole.
     */
    public function testEverySplitPositionProducesTheSameFields(): void
    {
        $json = (string) file_get_contents(__DIR__ . '/fixtures/dialogue.json');
        $expected = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        for ($split = 0; $split <= strlen($json); $split++) {
            $decoder = new IncrementalJsonDecoder();
            $decoder->feed(substr($json, 0, $split));
            $fields = $decoder->takeCompletedFields();
            $fragments = $decoder->takeStringFragments();
            $decoder->feed(substr($json, $split));
            $decoder->finish();

            $fields += $decoder->takeCompletedFields();
            foreach ($decoder->takeStringFragments() as $name => $text) {
                $fragments[$name] = ($fragments[$name] ?? '') . $text;
            }

            $this->assertSame($expected, $fields, "Split at byte {$split}");
            $this->assertSame($expected['message'], $fragments['message'], "Fragments split at byte {$split}");
        }
    }

    /**
     * Feeding one byte at a time must report the message progressively and keep it intact.
     */
    public function testByteByByteFeedingStreamsTheMessage(): void
    {
        $json = (string) file_get_contents(__DIR__ . '/fixtures/dialogue.json');
        $decoder = new IncrementalJsonDecoder();
        $pieces = [];

        foreach (str_split($json) as $byte) {
            $decoder->feed($byte);
            $piece = $decoder->takeStringFragments()['message'] ?? '';
            if ($piece !== '') {
                $pieces[] = $piece;
            }
        }

        $this->assertGreaterThan(20, count($pieces));
        $this->assertSame('He said "run" — so we ran. Café 😀 ñandú \\ end', implode('', $pieces));
        $this->assertTrue($decoder->isComplete());
    }

    /**
     * A field is reported only once its value is closed, never while a string is still open.
     */
    public function testFieldIsReportedOnlyWhenComplete(): void
    {
        $decoder = new IncrementalJsonDecoder();
        $decoder->feed('{"character": "Xa');
        $this->assertSame([], $decoder->takeCompletedFields());
        $this->assertSame(['character' => 'Xa'], $decoder->takeStringFragments());

        $decoder->feed('na", "message": "Hel');
        $this->assertSame(['character' => 'Xana'], $decoder->takeCompletedFields());
        $this->assertSame(['character' => 'na', 'message' => 'Hel'], $decoder->takeStringFragments());
    }

    /**
     * Nested objects, arrays, numbers, booleans, and null are decoded as whole values.
     */
    public function testNestedAndScalarValues(): void
    {
        $decoder = new IncrementalJsonDecoder();
        $json = '{"a": {"b": [1, "x}]\\"", {"c": null}]}, "n": -1.5e2, "t": true, "f": false, "z": null, "e": []}';
        foreach (str_split($json, 3) as $piece) {
            $decoder->feed($piece);
        }
        $decoder->finish();

        $this->assertSame(
            ['a' => ['b' => [1, 'x}]"', ['c' => null]]], 'n' => -150.0, 't' => true, 'f' => false, 'z' => null, 'e' => []],
            $decoder->takeCompletedFields()
        );
    }

    /**
     * A Markdown code block around the JSON is accepted.
     */
    public function testMarkdownCodeBlockIsAccepted(): void
    {
        $decoder = new IncrementalJsonDecoder();
        $decoder->feed("```json\n{\"a\": 1}\n```\n");
        $decoder->finish();

        $this->assertSame(['a' => 1], $decoder->takeCompletedFields());
    }

    /**
     * Lists malformed replies together with a part of the expected error message.
     *
     * @return array<string, array{string, string}>
     */
    public static function malformedReplies(): array
    {
        return [
            'text before object' => ['Sure! {"a": 1}', 'before the JSON object'],
            'text after object' => ['{"a": 1} done', 'after the end'],
            'trailing comma' => ['{"a": 1,}', 'expected a field name'],
            'missing colon' => ['{"a" 1}', "expected ':'"],
            'bad literal' => ['{"a": tru}', 'invalid value of field "a"'],
            'duplicate field' => ['{"a": 1, "a": 2}', 'appears more than once'],
            'mismatched bracket' => ['{"a": [1}', "mismatched '}'"],
            'unquoted value' => ['{"a": hello}', "unexpected 'h'"],
            'bad escape' => ['{"a": "x\\qy"}', 'invalid value of field "a"'],
            'raw newline in string' => ["{\"a\": \"x\ny\"}", 'invalid value of field "a"'],
            'lone surrogate' => ['{"a": "\\ud83dxxxxxx"}', 'invalid value of field "a"'],
            'top-level array' => ['[1, 2]', 'before the JSON object'],
        ];
    }

    /**
     * Malformed replies are rejected with an explanation instead of being partly accepted.
     */
    #[DataProvider('malformedReplies')]
    public function testMalformedRepliesAreRejected(string $json, string $expectedMessage): void
    {
        $decoder = new IncrementalJsonDecoder();

        $this->expectException(ResponseParseException::class);
        $this->expectExceptionMessageIsOrContains($expectedMessage);

        $decoder->feed($json);
        $decoder->finish();
    }

    /**
     * A reply that stops in the middle of the object is reported as truncated.
     */
    public function testTruncatedReplyIsRejected(): void
    {
        $decoder = new IncrementalJsonDecoder();
        $decoder->feed('{"character": "Xana", "message": "Hello');

        $this->expectException(ResponseParseException::class);
        $this->expectExceptionMessageIsOrContains('ended before the JSON object was complete');
        $decoder->finish();
    }

    /**
     * An empty reply is reported as missing JSON.
     */
    public function testEmptyReplyIsRejected(): void
    {
        $decoder = new IncrementalJsonDecoder();
        $decoder->feed("  \n");

        $this->expectException(ResponseParseException::class);
        $this->expectExceptionMessageIsOrContains('did not contain a JSON object');
        $decoder->finish();
    }
}
