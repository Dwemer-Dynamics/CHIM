<?php

/**
 * Runs the PostgreSQL client programs a backup needs, and writes small files safely.
 *
 * Programs run with a fixed argument list (no shell), a minimal environment and a time limit. A database password
 * travels only in the child's environment.
 */
declare(strict_types=1);

namespace Chim\Managers\DatabaseBackups;

use RuntimeException;

final class PgTools
{
    private const PROGRAM_DIRECTORIES = ['/usr/bin', '/usr/local/bin'];

    public const TIMEOUT_SECONDS = 900;

    private const OUTPUT_MAX_BYTES = 8 * 1024 * 1024;

    /**
     * Returns the absolute path of a PostgreSQL client program.
     */
    public static function program(string $name): string
    {
        foreach (self::PROGRAM_DIRECTORIES as $directory) {
            if (is_executable($directory . '/' . $name)) {
                return $directory . '/' . $name;
            }
        }
        throw new RuntimeException("{$name} is not installed.");
    }

    /**
     * Runs one program and returns its standard output (at most 8 MiB) when $captureOutput is set. It is stopped after
     * $timeoutSeconds.
     *
     * @param list<string> $command
     * @throws RuntimeException When it cannot start, times out or exits non-zero.
     */
    public static function execute(
        array $command,
        string $name,
        ?string $password = null,
        bool $captureOutput = false,
        int $timeoutSeconds = self::TIMEOUT_SECONDS,
    ): string
    {
        $environment = ['PATH' => implode(':', self::PROGRAM_DIRECTORIES) . ':/bin', 'LANG' => 'C', 'PGCONNECT_TIMEOUT' => '10'];
        if ($password !== null) {
            $environment['PGPASSWORD'] = $password;
        }
        // Temporary streams, never pipes, so a chatty program can never block on a full pipe.
        $errorStream = fopen('php://temp', 'w+');
        $outputStream = $captureOutput ? fopen('php://temp', 'w+') : null;
        if ($errorStream === false || $outputStream === false) {
            throw new RuntimeException("{$name} could not be started.");
        }
        $output = $outputStream ?? ['file', '/dev/null', 'w'];
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $errorStream], $pipes, null, $environment);
        if (!is_resource($process)) {
            throw new RuntimeException("{$name} could not be started.");
        }
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);
        if ($status['running']) {
            proc_terminate($process);
            proc_close($process);
            throw new RuntimeException("{$name} took longer than {$timeoutSeconds} seconds.");
        }
        proc_close($process);
        rewind($errorStream);
        $message = trim((string) stream_get_contents($errorStream, 2000));
        fclose($errorStream);
        $text = '';
        if ($outputStream !== null) {
            rewind($outputStream);
            $text = (string) stream_get_contents($outputStream, self::OUTPUT_MAX_BYTES);
            fclose($outputStream);
        }
        if ($status['exitcode'] !== 0) {
            // Messages name objects and settings, never the password, which travels in the environment.
            throw new RuntimeException("{$name} failed (exit {$status['exitcode']}): " . $message);
        }

        return $text;
    }

    /**
     * Writes a new private file and flushes it to disk; refuses to replace an existing one.
     */
    public static function writeFile(string $file, string $contents): void
    {
        $stream = @fopen($file, 'x');
        if ($stream === false) {
            throw new RuntimeException('A backup file could not be written.');
        }
        try {
            if (fwrite($stream, $contents) !== strlen($contents) || !fflush($stream) || !fsync($stream)) {
                throw new RuntimeException('A backup file could not be written.');
            }
        } finally {
            fclose($stream);
        }
        @chmod($file, 0640);
    }
}
