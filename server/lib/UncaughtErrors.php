<?php

/**
 * Turns an exception that no endpoint caught into one log line, a journal event when
 * the database is unreachable, and a generic JSON 500, instead of a raw PHP fatal.
 */
declare(strict_types=1);

namespace Chim\Lib;

use Doctrine\DBAL\Exception\ConnectionException;
use PDOException;
use Throwable;

final class UncaughtErrors
{
    /**
     * Installs the handler for this request. $area names the entry point in the log line.
     */
    public static function register(string $area): void
    {
        set_exception_handler(static function (Throwable $exception) use ($area): void {
            self::handle($area, $exception);
        });
    }

    /**
     * Logs the exception (class, short message and where it was thrown), reports a lost
     * database connection, and answers 500 when nothing was sent yet.
     */
    public static function handle(string $area, Throwable $exception): void
    {
        try {
            Logger::log(Logger::ERROR, $area, sprintf(
                'Uncaught %s at %s:%d: %s',
                $exception::class,
                basename($exception->getFile()),
                $exception->getLine(),
                mb_substr($exception->getMessage(), 0, 500)
            ));
            if (self::isConnectionFailure($exception)) {
                DiagnosticEvents::failure(DiagnosticEvents::DB_UNAVAILABLE);
            }
        } catch (Throwable) {
            // Reporting must never hide the answer below.
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo '{"error":"internal_error"}';
        }
    }

    /**
     * Returns whether the exception, or one it wraps, means the database could not be reached.
     */
    public static function isConnectionFailure(Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof ConnectionException) {
                return true;
            }
            // SQLSTATE class 08 is "connection exception".
            if ($current instanceof PDOException && str_starts_with((string) $current->getCode(), '08')) {
                return true;
            }
        }

        return false;
    }
}
