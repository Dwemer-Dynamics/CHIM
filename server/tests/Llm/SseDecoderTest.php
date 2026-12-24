<?php

/**
 * Tests that server-sent event streams are split into events correctly.
 */
declare(strict_types=1);

namespace Chim\Tests\Llm;

use Chim\Drivers\Llm\Response\SseDecoder;
use PHPUnit\Framework\TestCase;

final class SseDecoderTest extends TestCase
{
    /**
     * Events split across network reads, CRLF line endings, and keep-alive comments are handled.
     */
    public function testFragmentedStreamWithKeepAlives(): void
    {
        $stream = ": OPENROUTER PROCESSING\r\n\r\ndata: {\"a\":1}\r\n\r\n: ping\n\ndata: [DONE]\n\n";
        $decoder = new SseDecoder();
        $events = [];

        foreach (str_split($stream, 1) as $byte) {
            array_push($events, ...$decoder->feed($byte));
        }

        $this->assertSame(['{"a":1}', '[DONE]'], $events);
    }

    /**
     * Several data lines in one event are joined with newlines, and other fields are ignored.
     */
    public function testMultiLineEvent(): void
    {
        $decoder = new SseDecoder();

        $this->assertSame(
            ["first\nsecond"],
            $decoder->feed("event: message\nid: 7\ndata: first\ndata:second\n\n")
        );
    }

    /**
     * An event without a closing blank line is returned when the stream ends.
     */
    public function testFinishReturnsUnterminatedEvent(): void
    {
        $decoder = new SseDecoder();

        $this->assertSame([], $decoder->feed('data: last'));
        $this->assertSame(['last'], $decoder->finish());
    }
}
