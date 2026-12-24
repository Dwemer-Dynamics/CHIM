<?php

/**
 * Tests the reply format of a typed choice: one whole-number weight per option key, and nothing else.
 */
declare(strict_types=1);

namespace Chim\Tests\DecisionManager;

use Chim\Drivers\Llm\Exception\ResponseParseException;
use Chim\Drivers\Llm\Response\TypedChoiceParser;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TypedChoiceParserTest extends TestCase
{
    /**
     * The schema is strict, flat, and asks for one integer per option key, plus "none" when allowed.
     */
    public function testSchemaIsStrictWithOneIntegerPerKey(): void
    {
        $parser = new TypedChoiceParser(2, true);
        $schema = $parser->getJsonSchema();

        $this->assertSame(['o1', 'o2', 'none'], $parser->keys());
        $this->assertSame('typed_choice', $schema['name']);
        $this->assertTrue($schema['strict']);
        $this->assertSame(['o1', 'o2', 'none'], $schema['schema']['required']);
        $this->assertFalse($schema['schema']['additionalProperties']);
        $this->assertSame('integer', $schema['schema']['properties']['o2']['type']);
        $this->assertSame(['o1', 'o2', 'o3'], (new TypedChoiceParser(3))->keys());
    }

    /**
     * A complete reply parses, also in pieces and inside a code block.
     */
    public function testCompleteReplyParses(): void
    {
        $parser = new TypedChoiceParser(2, true);
        foreach (str_split("```json\n{\"o1\": 20, \"o2\": 70, \"none\": 10}\n```", 7) as $piece) {
            $parser->feed($piece);
        }

        $this->assertSame(['o1' => 20, 'o2' => 70, 'none' => 10], $parser->finish());
    }

    /**
     * Unknown keys, missing keys, weights out of range, wrong types and all-zero weights are refused.
     */
    public function testUnusableRepliesAreRefused(): void
    {
        foreach ([
            'unknown key' => '{"o1": 20, "o2": 70, "o3": 10}',
            'none not allowed' => '{"o1": 20, "o2": 70, "none": 10}',
            'missing key' => '{"o1": 20}',
            'too high' => '{"o1": 20, "o2": 101}',
            'negative' => '{"o1": -1, "o2": 70}',
            'not whole' => '{"o1": 20.5, "o2": 70}',
            'text' => '{"o1": "20", "o2": 70}',
            'all zero' => '{"o1": 0, "o2": 0}',
            'truncated' => '{"o1": 20, "o2"',
        ] as $case => $reply) {
            $parser = new TypedChoiceParser(2);
            try {
                $parser->feed($reply);
                $parser->finish();
                $this->fail("The reply with {$case} was accepted.");
            } catch (ResponseParseException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * A copy reads its own reply from scratch, as every request gets its own copy of the parser.
     */
    public function testCopyStartsEmpty(): void
    {
        $parser = new TypedChoiceParser(1, true);
        $parser->feed('{"o1": 50, "extra": 1, ');
        $copy = clone $parser;
        $copy->feed('{"o1": 60, "none": 40}');

        $this->assertSame(['o1' => 60, 'none' => 40], $copy->finish());
    }

    /**
     * A choice has 1 to 12 options.
     */
    public function testOptionCountIsLimited(): void
    {
        $this->assertCount(12, (new TypedChoiceParser(TypedChoiceParser::MAX_OPTIONS))->keys());
        foreach ([0, 13] as $count) {
            try {
                new TypedChoiceParser($count);
                $this->fail("{$count} options were accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * A caller may opt in to up to 32 options; the limit itself is bounded, and the default stays 12.
     */
    public function testOptedInOptionCountIsLimitedToThirtyTwo(): void
    {
        $keys = (new TypedChoiceParser(32, true, TypedChoiceParser::EXTENDED_MAX_OPTIONS))->keys();
        $this->assertCount(33, $keys);
        $this->assertSame('o32', $keys[31]);
        $this->assertSame(TypedChoiceParser::NONE, $keys[32]);
        foreach ([[33, 32], [13, 12], [5, 11], [5, 33]] as [$count, $limit]) {
            try {
                new TypedChoiceParser($count, false, $limit);
                $this->fail("{$count} options under a limit of {$limit} were accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
