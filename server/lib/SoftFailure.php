<?php

/**
 * Logs a failure that the caller deliberately survives (an optional read, a best-effort write,
 * a fallback), so it is no longer invisible.
 *
 * A game call that failed (game closed, paused, older plugin, no answer in time) is expected
 * during normal play and is logged at DEBUG. Anything else is logged at WARN with the exception
 * class and a short excerpt of its message, which Logger redacts and bounds.
 */
declare(strict_types=1);

namespace Chim\Lib;

use Chim\Managers\GameRpc\GameRpcException;
use Throwable;

final class SoftFailure
{
    private const MESSAGE_CHARS = 300;

    /**
     * Writes one line: "<what> failed, continuing (<class>): <message excerpt>".
     */
    public static function log(string $classifier, string $what, Throwable $exception): void
    {
        $level = $exception instanceof GameRpcException ? Logger::DEBUG : Logger::WARN;
        $message = trim(preg_replace('/\s+/', ' ', $exception->getMessage()) ?? '');
        if (mb_strlen($message, 'UTF-8') > self::MESSAGE_CHARS) {
            $message = mb_substr($message, 0, self::MESSAGE_CHARS, 'UTF-8') . ' …';
        }
        Logger::log($level, $classifier, "{$what} failed, continuing (" . $exception::class . ')' . ($message === '' ? '' : ": {$message}"));
    }
}
