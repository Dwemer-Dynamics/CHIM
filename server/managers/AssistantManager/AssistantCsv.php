<?php

/** Builds short-lived CSV attachments for the Assistant web chat, outside the web root. */
declare(strict_types=1);

namespace Chim\Managers\AssistantManager;

use Chim\Core\Entities\System\AssistantStore;
use InvalidArgumentException;
use RuntimeException;

final class AssistantCsv
{
    private const MAX_ROWS = 50000;
    private const MAX_BYTES = 16 * 1024 * 1024;
    private const LIFETIME = 900;

    /**
     * Publish the token only after the whole report has been written successfully.
     *
     * @return array{token: string, rows: int, expires: int}
     */
    public static function create(string $conversation, string $sql, int $timeoutSeconds): array
    {
        if (!preg_match('/\A(?:SELECT|WITH)\b/i', $sql)) {
            throw new InvalidArgumentException('CSV export needs a single read-only SELECT.');
        }
        $directory = self::directory();
        if ((!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))
            || is_link($directory) || (fileperms($directory) & 0077) !== 0) {
            throw new RuntimeException('CSV storage is unavailable.');
        }
        self::sweep();
        $token = bin2hex(random_bytes(16));
        $path = self::path($conversation, $token);
        $stream = @fopen($path, 'xb');
        if ($stream === false) {
            throw new RuntimeException('Could not create the CSV.');
        }
        $complete = false;
        $size = 3;
        try {
            if (fwrite($stream, "\xEF\xBB\xBF") !== 3) {
                throw new RuntimeException('Could not write the CSV.');
            }
            // The first row is the header, so the final index counts only data rows.
            $index = 0;
            foreach (AssistantStore::exportRows($sql, $timeoutSeconds) as $index => $row) {
                if ($index > self::MAX_ROWS) {
                    throw new InvalidArgumentException('CSV exceeds 50,000 rows. Narrow the query or split the report.');
                }
                $written = fputcsv($stream, array_map(self::cell(...), $row), ',', '"', '', "\r\n");
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Could not write the CSV.');
                }
                $size += $written;
                if ($size > self::MAX_BYTES) {
                    throw new InvalidArgumentException('CSV exceeds 16 MiB. Narrow the query or split the report.');
                }
            }
            $complete = fflush($stream) && fstat($stream)['size'] === $size;
            if (!$complete) {
                throw new RuntimeException('Could not finish the CSV.');
            }
        } finally {
            fclose($stream);
            if (!$complete) {
                @unlink($path);
            }
        }

        return ['token' => $token, 'rows' => $index, 'expires' => filemtime($path) + self::LIFETIME];
    }

    /** Use the Adventure export's spreadsheet rules for headings as well as data. */
    private static function cell(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_resource($value)) {
            throw new InvalidArgumentException('Encode binary columns as text before exporting.');
        }
        $text = (string) $value;
        if (preg_match('/\A-?\d+(?:\.\d+)?\z/', $text)) {
            return $text;
        }

        return preg_match("/\A(?:'|[\t\r\n]|[\s\x{FEFF}]*[=+@-])/u", $text) ? "'" . $text : $text;
    }

    /** Resolve only fresh attachments issued for this conversation. */
    public static function download(string $conversation, mixed $token): ?string
    {
        if (!is_string($token) || !preg_match('/\A[a-f0-9]{32}\z/', $token)) {
            return null;
        }
        $path = self::path($conversation, $token);
        if (is_link(self::directory()) || is_link($path) || !is_file($path)) {
            return null;
        }
        if (@filemtime($path) <= time() - self::LIFETIME) {
            @unlink($path);
            return null;
        }

        return $path;
    }

    /** Reclaim old reports on later visits, even if nobody asks for another export. */
    public static function sweep(): void
    {
        $directory = self::directory();
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }
        foreach (glob($directory . '/*.csv') ?: [] as $path) {
            if (!is_link($path) && @filemtime($path) <= time() - self::LIFETIME) {
                @unlink($path);
            }
        }
    }

    /** Separate installations sharing the same temporary directory. */
    private static function directory(): string
    {
        return sys_get_temp_dir() . '/chim-csv-' . hash('sha256', __DIR__);
    }

    /** Bind each token to the chat that requested it. */
    private static function path(string $conversation, string $token): string
    {
        return self::directory() . '/' . hash('sha256', $conversation . ':' . $token) . '.csv';
    }
}
