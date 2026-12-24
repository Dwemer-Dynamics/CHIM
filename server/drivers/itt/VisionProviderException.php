<?php

/**
 * A vision call the provider refused or answered with nothing usable, with the facts needed to diagnose it.
 *
 * reason() is one short line safe to show the player (HTTP status, the provider's own error message
 * or what was wrong with the answer). details() goes into the vision row of core_media_request_log:
 * HTTP status, cURL error, provider error, finish reason and a short redacted excerpt of the answer.
 * Neither ever holds the image, the request or a key.
 */
declare(strict_types=1);

namespace Chim\Drivers\Itt;

use Chim\Lib\LogRedactor;
use RuntimeException;

final class VisionProviderException extends RuntimeException
{
    /** The longest excerpt of a provider answer kept in the log row, in bytes. */
    public const EXCERPT_BYTES = 600;
    private const REASON_BYTES = 200;

    private readonly string $reason;

    /**
     * @param array<string, mixed> $details
     */
    public function __construct(string $message, string $reason, private readonly array $details)
    {
        parent::__construct($message);
        $this->reason = self::clip($reason, self::REASON_BYTES);
    }

    public function reason(): string
    {
        return $this->reason;
    }

    /**
     * @return array<string, mixed>
     */
    public function details(): array
    {
        return $this->details;
    }

    /**
     * One line of a provider answer: whitespace folded, credentials redacted, cut to $bytes.
     */
    public static function clip(string $text, int $bytes = self::EXCERPT_BYTES): string
    {
        $line = trim(preg_replace('/\s+/', ' ', substr($text, 0, $bytes * 4)) ?? '');
        $line = LogRedactor::redact($line);

        return strlen($line) > $bytes ? mb_strcut($line, 0, $bytes) . '…' : $line;
    }
}
