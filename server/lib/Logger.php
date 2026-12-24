<?php

/**
 * Writes lightweight application logs through PHP's error_log facility.
 *
 * One line per entry: `[time] [LEVEL] [Classifier] [file:line] message`, followed
 * by ` [request_id=<id>]` while a request context is set. Every message passes
 * LogRedactor (credentials) and is cut to MAX_MESSAGE_BYTES, so no caller can
 * write a key or an unbounded payload. The level comes from the CHIM_LOG_LEVEL
 * environment variable, else 'log_level' in config/config.inc.php, else info.
 */
declare(strict_types=1);

namespace Chim\Lib;

final class Logger
{
    public const ERROR = 1;
    public const WARN = 2;
    public const INFO = 3;
    public const DEBUG = 4;

    /** The longest message written, in bytes, after redaction. */
    public const MAX_MESSAGE_BYTES = 4096;

    private const NAMES = ['error' => self::ERROR, 'warn' => self::WARN, 'warning' => self::WARN, 'info' => self::INFO, 'debug' => self::DEBUG];
    private const CONFIG_FILE = __DIR__ . '/../config/config.inc.php';

    // Null until the first entry, when the configured level is read once.
    private static ?int $level = null;
    // Depth of nested withoutLogging() calls; while above zero, log() writes nothing.
    private static int $suppressed = 0;
    private static ?string $requestId = null;

    /**
     * Sets the maximum verbosity. Lower numbered levels are always included.
     */
    public static function setLevel(int $level): void
    {
        self::validateLevel($level);
        self::$level = $level;
    }

    /**
     * Returns the level in effect, reading the configured one the first time.
     */
    public static function level(): int
    {
        return self::$level ??= self::configuredLevel();
    }

    /**
     * Turns a level name (error, warn, info, debug) into its level, or null when it is not one.
     */
    public static function parseLevel(mixed $name): ?int
    {
        return is_string($name) ? (self::NAMES[strtolower(trim($name))] ?? null) : null;
    }

    /**
     * Tags every later entry of this request with its ID, or stops tagging with null.
     *
     * Only an ID of letters, digits, dots, colons, dashes and underscores (1-80) is kept.
     */
    public static function setRequestId(?string $requestId): void
    {
        self::$requestId = $requestId !== null && preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D', $requestId) === 1 ? $requestId : null;
    }

    /**
     * Returns the ID of the request being handled, or null when none is set.
     */
    public static function requestId(): ?string
    {
        return self::$requestId;
    }

    /**
     * Runs an operation during which log() writes nothing, then restores logging, also on an exception.
     *
     * For callers that reuse code whose log lines may hold user-entered values (such as endpoints)
     * and must not write them. Calls may be nested. The scope is synchronous only: work deferred
     * past the return, such as a generator or a suspended Fiber, is not covered. Messages PHP itself
     * sends to the error log (warnings, notices) are not affected.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public static function withoutLogging(callable $operation): mixed
    {
        self::$suppressed++;
        try {
            return $operation();
        } finally {
            self::$suppressed--;
        }
    }

    /**
     * Logs a value with a level, mandatory classifier, timestamp, and caller line.
     */
    public static function log(int $level, string $classifier, mixed $data): void
    {
        self::validateLevel($level);
        $classifier = trim($classifier);
        if ($classifier === '') {
            throw new \InvalidArgumentException('A log classifier is required.');
        }

        if ($level > self::level() || self::$suppressed > 0) {
            return;
        }

        // Frame 0 is the Logger::log() call itself, so its file and line are where the caller logged.
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0] ?? [];
        $callerFile = is_string($caller['file'] ?? null)
            ? basename($caller['file'])
            : 'unknown';
        $callerLine = is_int($caller['line'] ?? null) ? $caller['line'] : 0;
        // A huge value is cut before redaction so the patterns never scan megabytes.
        $message = self::bound(LogRedactor::redact(substr(self::formatData($data), 0, self::MAX_MESSAGE_BYTES * 16)));

        $entry = sprintf(
            '[%s] [%s] [%s] [%s:%d] %s%s',
            date('Y-m-d H:i:s'),
            self::levelName($level),
            $classifier,
            $callerFile,
            $callerLine,
            $message,
            self::$requestId === null ? '' : ' [request_id=' . self::$requestId . ']'
        );

        error_log($entry);
    }

    /**
     * Reads the level once: CHIM_LOG_LEVEL, else 'log_level' in the config file, else info.
     */
    private static function configuredLevel(): int
    {
        $fromEnvironment = self::parseLevel(getenv('CHIM_LOG_LEVEL'));
        if ($fromEnvironment !== null) {
            return $fromEnvironment;
        }
        if (is_file(self::CONFIG_FILE)) {
            try {
                $config = include self::CONFIG_FILE;
            } catch (\Throwable) {
                $config = null;
            }
            $fromConfig = is_array($config) ? self::parseLevel($config['log_level'] ?? null) : null;
            if ($fromConfig !== null) {
                return $fromConfig;
            }
        }

        return self::INFO;
    }

    /**
     * Names a failure for a log line without its message, which may quote a prompt, a reply or a provider body.
     *
     * Gives the class and where it was thrown, the reason code the message starts with
     * (`oghma_catalog_not_imported: ...` gives `oghma_catalog_not_imported`) and the SQLSTATE of a database error
     * found in the exception or one it wraps.
     */
    public static function failureSummary(\Throwable $exception): string
    {
        $summary = $exception::class . ' at ' . basename($exception->getFile()) . ':' . $exception->getLine();
        if (preg_match('/\A([a-z][a-z0-9]*(?:_[a-z0-9]+)+)(?::|\z)/', $exception->getMessage(), $match) === 1) {
            $summary .= ', reason ' . $match[1];
        }
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof \Doctrine\DBAL\Exception\DriverException && is_string($current->getSQLState())) {
                return $summary . ', SQLSTATE ' . $current->getSQLState();
            }
        }

        return $summary;
    }

    private static function validateLevel(int $level): void
    {
        if (!in_array($level, [self::ERROR, self::WARN, self::INFO, self::DEBUG], true)) {
            throw new \InvalidArgumentException('Unknown log level.');
        }
    }

    private static function levelName(int $level): string
    {
        return match ($level) {
            self::ERROR => 'ERROR',
            self::WARN => 'WARN ',
            self::INFO =>  'INFO ',
            self::DEBUG => 'DEBUG',
        };
    }

    /** Cuts a message to MAX_MESSAGE_BYTES on a character boundary, saying how much was left out. */
    private static function bound(string $message): string
    {
        if (strlen($message) <= self::MAX_MESSAGE_BYTES) {
            return $message;
        }
        $omitted = strlen($message) - self::MAX_MESSAGE_BYTES;

        return mb_strcut($message, 0, self::MAX_MESSAGE_BYTES, 'UTF-8') . " … [{$omitted} more bytes]";
    }

    private static function formatData(mixed $data): string
    {
        if (is_string($data)) {
            return $data;
        }

        if (is_scalar($data) || $data === null) {
            return var_export($data, true);
        }

        if (is_resource($data)) {
            return '[resource:' . get_resource_type($data) . ']';
        }

        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
