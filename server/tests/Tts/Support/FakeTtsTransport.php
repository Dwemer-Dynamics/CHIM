<?php

/**
 * Replaces the network in TTS driver tests with scripted replies and records what was sent.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts\Support;

use Chim\Drivers\Tts\Http\TTSHttpConnectionInterface;
use Chim\Drivers\Tts\Http\TTSHttpRequest;
use Chim\Drivers\Tts\Http\TTSHttpTransportInterface;

final class FakeTtsTransport implements TTSHttpTransportInterface
{
    /** @var array<int, TTSHttpRequest> */
    public array $requests = [];
    public ?FakeTtsConnection $lastConnection = null;

    /** @var array<int, array{chunks: array<int, string>, status: int, contentType: string, error: ?string, stall: bool, headers: array<string, string>}> */
    private array $replies = [];

    /**
     * Creates a transport whose connections deliver the given chunks, one chunk per read.
     *
     * When the chunks run out the transfer ends, unless it is set to stall, in
     * which case it stays open without sending anything.
     *
     * @param array<int, string> $chunks
     * @param array<string, string> $headers Further reply headers, such as Content-Disposition.
     */
    public function __construct(
        array $chunks = [],
        int $statusCode = 200,
        string $contentType = 'audio/wav',
        ?string $error = null,
        bool $stallAtEnd = false,
        array $headers = [],
    ) {
        $this->replies[] = [
            'chunks' => $chunks,
            'status' => $statusCode,
            'contentType' => $contentType,
            'error' => $error,
            'stall' => $stallAtEnd,
            'headers' => $headers,
        ];
    }

    /**
     * Queues another reply, used by the next request; the last reply is repeated once the queue runs out.
     *
     * @param array<int, string> $chunks
     */
    public function thenReply(array $chunks, int $statusCode = 200, string $contentType = 'application/json'): self
    {
        $this->replies[] = [
            'chunks' => $chunks,
            'status' => $statusCode,
            'contentType' => $contentType,
            'error' => null,
            'stall' => false,
            'headers' => [],
        ];

        return $this;
    }

    /**
     * Records the request and returns a scripted connection.
     */
    public function open(TTSHttpRequest $request): TTSHttpConnectionInterface
    {
        $this->requests[] = $request;
        $reply = count($this->replies) > 1 ? array_shift($this->replies) : $this->replies[0];
        $this->lastConnection = new FakeTtsConnection(
            $reply['chunks'],
            $reply['status'],
            $reply['contentType'],
            $reply['error'],
            $reply['stall'],
            $reply['headers']
        );

        return $this->lastConnection;
    }

    /**
     * Returns the decoded JSON body of the last request.
     *
     * @return array<string, mixed>
     */
    public function lastBody(): array
    {
        return json_decode(end($this->requests)->body, true, 512, JSON_THROW_ON_ERROR);
    }
}
