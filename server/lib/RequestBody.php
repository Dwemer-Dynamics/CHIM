<?php

/**
 * Gives API scripts the body of the current HTTP request.
 *
 * Scripts read the body through here rather than from php://input, so the
 * router can hand them a body changed by a plugin (the api.request hook).
 */
declare(strict_types=1);

namespace Chim\Lib;

final class RequestBody
{
    private static ?string $replacement = null;
    private static ?int $maxBytes = null;

    /**
     * Returns the request body, or false when it cannot be read.
     *
     * After limit(), at most one byte more than the limit is read from the
     * connection, so the caller can tell an oversized body by its length. A body
     * replaced by a plugin is returned whole; the route checks its size.
     */
    public static function read(): string|false
    {
        if (self::$replacement !== null) {
            return self::$replacement;
        }

        return self::$maxBytes === null
            ? file_get_contents('php://input')
            : file_get_contents('php://input', false, null, 0, self::$maxBytes + 1);
    }

    /**
     * Bounds every later read of the real body, for a route whose body may be large binary data.
     */
    public static function limit(int $maxBytes): void
    {
        self::$maxBytes = $maxBytes;
    }

    /**
     * Makes read() return another body for the rest of this request.
     */
    public static function replace(string $body): void
    {
        self::$replacement = $body;
    }

    /**
     * Forgets a replaced body, so read() returns the real one again; used by tests.
     */
    public static function reset(): void
    {
        self::$replacement = null;
        self::$maxBytes = null;
    }
}
