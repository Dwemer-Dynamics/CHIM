<?php

/**
 * Replaces the network in driver tests with scripted replies and records what was sent.
 */
declare(strict_types=1);

namespace Chim\Tests\Llm\Support;

use Chim\Drivers\Llm\Http\HttpConnectionInterface;
use Chim\Drivers\Llm\Http\HttpRequest;
use Chim\Drivers\Llm\Http\HttpTransportInterface;

final class FakeTransport implements HttpTransportInterface
{
    /** @var array<int, HttpRequest> */
    public array $requests = [];
    public ?FakeConnection $lastConnection = null;

    /**
     * Creates a transport whose connections deliver the given chunks, one chunk per read.
     *
     * When the chunks run out the transfer ends, unless it is set to stall, in
     * which case it stays open without sending anything. A scripted error can be
     * marked as a network time limit.
     *
     * @param array<int, string> $chunks
     */
    public function __construct(
        private readonly array $chunks,
        private readonly int $statusCode = 200,
        private readonly ?string $error = null,
        private readonly bool $stallAtEnd = false,
        private readonly bool $timedOut = false,
    ) {
    }

    /**
     * Creates a transport that delivers a file in pieces of the given size.
     */
    public static function fromFile(string $path, int $chunkSize, int $statusCode = 200): self
    {
        return new self(str_split((string) file_get_contents($path), $chunkSize), $statusCode);
    }

    /**
     * Records the request and returns a scripted connection.
     */
    public function open(HttpRequest $request): HttpConnectionInterface
    {
        $this->requests[] = $request;
        $this->lastConnection = new FakeConnection(
            $this->chunks,
            $this->statusCode,
            $this->error,
            $this->stallAtEnd,
            $this->timedOut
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
