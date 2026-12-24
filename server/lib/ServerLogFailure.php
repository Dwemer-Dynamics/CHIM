<?php

/**
 * Reports that a server-log read cannot be answered with a page of records.
 *
 * The reason is a fixed word the edit route returns as its error. Nothing
 * about the log path or a log line is included.
 */
declare(strict_types=1);

namespace Chim\Lib;

final class ServerLogFailure extends \RuntimeException
{
    public const UNAVAILABLE = 'unavailable';
    public const NOT_CONFIGURED = 'not_configured';
    public const REFRESH = 'refresh';

    /**
     * Keeps the fixed reason the route answers with.
     */
    private function __construct(private readonly string $failureReason)
    {
        parent::__construct($failureReason);
    }

    /**
     * The log store cannot be read safely, or the shared lock could not be taken.
     */
    public static function unavailable(): self
    {
        return new self(self::UNAVAILABLE);
    }

    /** The operator has not provisioned the diagnostic journal directory. */
    public static function notConfigured(): self
    {
        return new self(self::NOT_CONFIGURED);
    }

    /**
     * A retained generation moved or was replaced, so the caller must load the newest page again.
     */
    public static function refresh(): self
    {
        return new self(self::REFRESH);
    }

    /**
     * Returns the fixed reason word.
     */
    public function reason(): string
    {
        return $this->failureReason;
    }
}
