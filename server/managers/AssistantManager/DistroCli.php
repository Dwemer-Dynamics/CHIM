<?php

/**
 * Runs the read-only DwemerDistro Core commands the assistant may use, as the web server user.
 *
 * Only `ddistro <read command> ... --json` from a fixed allowlist runs, with an argument vector (no
 * shell), no stdin, a fixed PATH, a time limit and an output cap. Every command here is one Core
 * documents as runnable by any user; nothing changes distro state. The JSON envelope
 * {schema_version: 1, ok, data|error} is checked and the text is redacted before the model sees it.
 */
declare(strict_types=1);

namespace Chim\Managers\AssistantManager;

use Chim\Lib\LogRedactor;
use InvalidArgumentException;
use RuntimeException;

final class DistroCli
{
    public const BINARY = '/usr/local/bin/ddistro';
    private const TIMEOUT_SECONDS = 25;
    private const MAX_OUTPUT_BYTES = 1048576;
    public const PRODUCTS = ['herika', 'lorkhan', 'stobe', 'dialectic', 'reign', 'chim'];

    /** @var (\Closure(list<string>): array{exit: int, stdout: string})|null Replaces the process in tests. */
    private static ?\Closure $runner = null;

    /**
     * Replaces the process runner (tests only); null restores the real one.
     *
     * @param (\Closure(list<string>): array{exit: int, stdout: string})|null $runner
     */
    public static function useRunner(?\Closure $runner): void
    {
        self::$runner = $runner;
    }

    /**
     * Returns whether the Core command is installed and runnable.
     */
    public static function available(): bool
    {
        return self::$runner !== null || (is_file(self::BINARY) && is_executable(self::BINARY));
    }

    /**
     * Runs one allowlisted read and returns the decoded data object.
     *
     * @param list<string> $arguments The command words after `ddistro`, already validated by the caller.
     * @return array<string, mixed>
     * @throws RuntimeException When Core is missing, fails or answers an error envelope.
     */
    public static function read(array $arguments): array
    {
        self::assertAllowed($arguments);
        if (!self::available()) {
            throw new RuntimeException('ddistro_unavailable');
        }
        $argv = [self::BINARY, ...$arguments, '--json'];
        $result = self::$runner !== null ? (self::$runner)($argv) : self::run($argv);
        $decoded = json_decode($result['stdout'], true, 64);
        if (!is_array($decoded) || ($decoded['schema_version'] ?? null) !== 1 || !array_key_exists('ok', $decoded)) {
            throw new RuntimeException('ddistro_bad_output');
        }
        if ($decoded['ok'] !== true) {
            $code = is_array($decoded['error'] ?? null) && is_string($decoded['error']['code'] ?? null) ? $decoded['error']['code'] : 'failed';
            throw new RuntimeException('ddistro_error:' . preg_replace('/[^a-z0-9_]/', '', strtolower($code)));
        }

        return is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
    }

    /**
     * Returns data as compact, redacted JSON text no longer than $maxChars, for the model.
     *
     * @param array<string, mixed> $data
     */
    public static function forModel(array $data, int $maxChars = 12000): string
    {
        $text = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
        $text = LogRedactor::redact($text);

        return mb_strlen($text, 'UTF-8') > $maxChars ? mb_substr($text, 0, $maxChars, 'UTF-8') . '…(clipped)' : $text;
    }

    /**
     * Refuses any command shape that is not one of the documented any-user reads.
     *
     * @param list<string> $arguments
     */
    private static function assertAllowed(array $arguments): void
    {
        $first = $arguments[0] ?? '';
        $allowed = match ($first) {
            'status', 'health', 'inventory', 'capabilities', 'version' => count($arguments) <= 2,
            'logs' => count($arguments) <= 10,
            'service' => in_array($arguments[1] ?? '', ['status', 'list'], true) && count($arguments) <= 3,
            'operations' => ($arguments[1] ?? '') === 'targets' && count($arguments) === 2,
            default => false,
        };
        foreach ($arguments as $argument) {
            if (!is_string($argument) || preg_match('/^[A-Za-z0-9_.:\-+ ]{1,200}$/', $argument) !== 1) {
                $allowed = false;
            }
        }
        if (!$allowed) {
            throw new InvalidArgumentException('That distro read is not allowed.');
        }
    }

    /**
     * Runs the command without a shell and returns its exit status and bounded standard output.
     *
     * @param list<string> $argv
     * @return array{exit: int, stdout: string}
     */
    private static function run(array $argv): array
    {
        $process = proc_open(
            $argv,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            '/',
            ['PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C.UTF-8']
        );
        if (!is_resource($process)) {
            throw new RuntimeException('ddistro_unavailable');
        }
        stream_set_blocking($pipes[1], false);
        $output = '';
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;
        while (true) {
            $chunk = fread($pipes[1], 65536);
            if (is_string($chunk) && $chunk !== '') {
                $output .= $chunk;
                if (strlen($output) > self::MAX_OUTPUT_BYTES) {
                    proc_terminate($process);
                    fclose($pipes[1]);
                    proc_close($process);
                    throw new RuntimeException('ddistro_output_too_large');
                }
                continue;
            }
            if (feof($pipes[1])) {
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process);
                fclose($pipes[1]);
                proc_close($process);
                throw new RuntimeException('ddistro_timeout');
            }
            usleep(20000);
        }
        fclose($pipes[1]);
        $exit = proc_close($process);

        return ['exit' => $exit, 'stdout' => $output];
    }
}
