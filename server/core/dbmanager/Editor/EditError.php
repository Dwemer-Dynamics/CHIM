<?php

/**
 * Reports why an edit request cannot be carried out, with the HTTP status that fits it.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Editor;

use RuntimeException;

final class EditError extends RuntimeException
{
    /**
     * Keeps the message for the caller and the status the API answers with.
     */
    private function __construct(string $message, private readonly int $status)
    {
        parent::__construct($message);
    }

    /**
     * The request is malformed or a value does not fit its field.
     */
    public static function invalid(string $message): self
    {
        return new self($message, 400);
    }

    /**
     * The entity or the record does not exist.
     */
    public static function notFound(string $message): self
    {
        return new self($message, 404);
    }

    /**
     * The entity exists but does not allow this operation, such as editing a log.
     */
    public static function notAllowed(string $message): self
    {
        return new self($message, 405);
    }

    /**
     * The change clashes with stored data, such as a duplicate key or a missing referenced record.
     */
    public static function conflict(string $message): self
    {
        return new self($message, 409);
    }

    /**
     * A service the change depends on, such as the global key store, cannot be used now; nothing was written.
     */
    public static function unavailable(string $message): self
    {
        return new self($message, 503);
    }

    /**
     * Returns the HTTP status the API should answer with.
     */
    public function getStatus(): int
    {
        return $this->status;
    }
}
