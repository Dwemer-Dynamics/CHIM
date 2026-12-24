<?php

/**
 * Opens real HTTP connections for LLM drivers using cURL.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Http;

use Fiber;

final class CurlTransport implements HttpTransportInterface
{
    public function __construct(private readonly bool $yieldWhilePending = false)
    {
    }

    /**
     * Starts the request and returns the running connection.
     */
    public function open(HttpRequest $request): HttpConnectionInterface
    {
        if (!$this->yieldWhilePending) {
            return CurlConnection::start($request);
        }

        // Optional prompt work gets one nonblocking poll per resume, including during connection setup.
        $connection = CurlConnection::start(new HttpRequest(
            $request->url, $request->getHeaders(), $request->body, $request->connectTimeout,
            $request->totalTimeout, $request->maxResponseBytes, sendBeforeReturning: false,
        ));
        try {
            while (!$connection->poll()) {
                Fiber::suspend();
            }
            return $connection;
        } finally {
            // Dropping an unfinished fiber at prompt submission must release its socket.
            if (!$connection->isFinished()) {
                $connection->close();
            }
        }
    }
}
