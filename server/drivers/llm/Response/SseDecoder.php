<?php

/**
 * Splits a server-sent events stream into event payloads, whatever the network chunk boundaries are.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Response;

final class SseDecoder
{
    private string $buffer = '';
    /** @var array<int, string> */
    private array $dataLines = [];

    /**
     * Consumes received bytes and returns the data of every event they complete.
     *
     * Comment lines, which providers send as keep-alives, are ignored, as are the
     * event, id, and retry fields that LLM providers do not need.
     *
     * @return array<int, string>
     */
    public function feed(string $bytes): array
    {
        $this->buffer .= $bytes;
        $events = [];

        while (($lineEnd = strpos($this->buffer, "\n")) !== false) {
            $line = rtrim(substr($this->buffer, 0, $lineEnd), "\r");
            $this->buffer = substr($this->buffer, $lineEnd + 1);

            if ($line === '') {
                $this->dispatchEvent($events);
            } elseif (str_starts_with($line, 'data:')) {
                $value = substr($line, 5);
                $this->dataLines[] = str_starts_with($value, ' ') ? substr($value, 1) : $value;
            }
        }

        return $events;
    }

    /**
     * Returns the last event when the stream ended without a closing blank line.
     *
     * @return array<int, string>
     */
    public function finish(): array
    {
        $events = $this->feed("\n");
        $this->dispatchEvent($events);

        return $events;
    }

    /**
     * Adds the collected data lines as one event, joined by newlines as the SSE format requires.
     *
     * @param array<int, string> $events
     */
    private function dispatchEvent(array &$events): void
    {
        if ($this->dataLines !== []) {
            $events[] = implode("\n", $this->dataLines);
            $this->dataLines = [];
        }
    }
}
