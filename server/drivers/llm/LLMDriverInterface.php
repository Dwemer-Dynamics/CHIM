<?php

/**
 * Defines the operations every LLM driver provides to LLMWrapper.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm;

use Chim\Drivers\Llm\Exception\DriverException;

interface LLMDriverInterface
{
    /**
     * Sends the request and returns a handle without waiting for the reply.
     *
     * @throws DriverException When the request cannot be built or the connection fails.
     */
    public function open(LLMRequest $request): StreamHandle;

    /**
     * Reads whatever reply data has arrived and reports what became available.
     *
     * Can be called repeatedly, also long after open(). On failure the connection
     * is released before the exception is thrown.
     *
     * @throws DriverException On network, provider, timeout, or response validation failures.
     */
    public function process(StreamHandle $stream): StreamResult;

    /**
     * Releases the connection. Safe to call in any state, any number of times.
     */
    public function close(StreamHandle $stream): void;

    /**
     * Sends a request and waits for the complete, non-streamed reply.
     *
     * @throws DriverException When the request fails or the reply is invalid.
     */
    public function fastRequest(LLMRequest $request): LLMResponse;

    /**
     * Returns the driver name stored in the connector, such as "openrouterjson".
     */
    public function getName(): string;
}
