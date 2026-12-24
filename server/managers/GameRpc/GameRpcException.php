<?php

/**
 * Base error of a call to the game through notify-server's /rpc endpoint.
 */
declare(strict_types=1);

namespace Chim\Managers\GameRpc;

use RuntimeException;

class GameRpcException extends RuntimeException
{
    /** notForwarded is set only for broker refusals known to precede game dispatch. */
    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, public readonly bool $notForwarded = false)
    {
        parent::__construct($message, $code, $previous);
    }
}
