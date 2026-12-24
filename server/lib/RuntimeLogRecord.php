<?php

/**
 * Projects dedicated runtime logs into diagnostic rows.
 *
 * The message text is kept after LogRedactor removes credentials, and is bounded.
 * Lines without a record header (PHP stack traces, multi-line messages) are
 * continuations that the reader attaches to the record above them as detail.
 */
declare(strict_types=1);

namespace Chim\Lib;

use DateTimeImmutable;
use DateTimeZone;

final class RuntimeLogRecord
{
    public const DIRECTORY = '/opt/chim-runtime/log';

    public const FILES = [
        'application' => 'php-errors.log',
        'php' => 'php-errors.log',
        'php-fpm' => 'php-fpm.log',
        'apache-error' => 'apache-error.log',
        'apache-access' => 'apache-access.log',
        'notify-server' => 'notify-server.out',
        'worker-supervisor' => 'worker-supervisor.out',
    ];

    /**
     * Returns the folder this server's runtime logs are in: the folder of PHP's error_log when that is an absolute
     * php-errors.log path (Logger writes there), else DIRECTORY. A second runtime on the same machine (a lab or
     * test server with its own log folder) so reads its own lines, never the main install's. Without DIRECTORY
     * (a DwemerDistro install, whose bin/distro-deploy.sh keeps these logs in the installation's log/ folder),
     * a command-line run without that error_log reads the installation's log/ folder.
     */
    public static function directory(): string
    {
        $file = (string) ini_get('error_log');
        if (str_starts_with($file, '/') && basename($file) === self::FILES['application']) {
            return dirname($file);
        }

        return is_dir(self::DIRECTORY) ? self::DIRECTORY : dirname(__DIR__) . '/log';
    }

    private const HTTP_METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'CONNECT', 'TRACE'];

    private const LEVELS = [
        'emerg' => 'error', 'alert' => 'error', 'crit' => 'error', 'error' => 'error',
        'fatal error' => 'error', 'parse error' => 'error', 'core error' => 'error',
        'warning' => 'warn', 'warn' => 'warn', 'debug' => 'debug',
    ];

    public const MAX_MESSAGE_BYTES = 2048;
    public const MAX_DETAIL_BYTES = 4096;

    private const APPLICATION_COMPONENTS = [
        'dialogueapi' => 'dialogue', 'dialoguespokenapi' => 'dialogue', 'messagehandler' => 'delivery',
        'workersupervisor' => 'worker', 'llmwrapper' => 'llm', 'tts' => 'tts',
        'savestateapi' => 'save', 'speechtranscribeapi' => 'stt', 'visiondescribeapi' => 'itt',
    ];

    /** Projects one recognized record header. Continuation lines and payload fields are omitted. */
    public static function read(string $source, string $line): ?array
    {
        if ($source === 'notify-server') {
            return self::notifyLine($line);
        }
        if ($source === 'worker-supervisor') {
            return self::supervisorLine($line);
        }
        if ($source === 'apache-access') {
            if (preg_match('~^[^\s]+ \[([^]\r\n]{23,35})\] ([A-Z]{1,20}) (\S+) ([1-5][0-9]{2})(?:\s|$)~D', $line, $match) !== 1) {
                return null;
            }
            $status = (int) $match[4];
            $severity = 'info';
            if ($status >= 500) {
                $severity = 'error';
            } elseif ($status >= 400) {
                $severity = 'warn';
            }
            $method = in_array($match[2], self::HTTP_METHODS, true) ? $match[2] : 'Request';
            return self::row($match[1], 'd/M/Y:H:i:s O', $severity, 'apache', 'apache.request', 'http_' . $status,
                $method . ' ' . $match[3] . ' ' . $status);
        }

        if ($source === 'apache-error') {
            if (preg_match('~^\[([A-Za-z0-9 .:]{18,40})\] \[(?:[a-zA-Z0-9_-]+:)?([a-z]+)\]~', $line, $match) !== 1) {
                return null;
            }
            $level = self::LEVELS[$match[2]] ?? 'info';
            $reason = preg_match('~\bAH([0-9]{5}):~', $line, $code) === 1 ? 'ah' . $code[1] : $level;
            return self::row($match[1], 'D M j H:i:s.u Y', $level, 'apache', 'apache.' . $level, $reason,
                self::after($line, $match[0]) ?: 'Apache reported ' . self::levelLabel($level) . '.');
        }

        if (preg_match('~^\[([A-Za-z0-9_/+ :\-]{18,55})\] (.*)$~D', $line, $match) !== 1) {
            return null;
        }
        $timestamp = $match[1];
        $format = preg_match('~ [A-Za-z0-9_+/\-]+$~D', $timestamp) === 1
            ? 'd-M-Y H:i:s T' : 'd-M-Y H:i:s';
        $entry = ltrim($match[2]);

        if (preg_match('~^\[[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9:]{8}\] \[(ERROR|WARN |INFO |DEBUG)\] \[([A-Za-z0-9_.:-]{1,80})\] \[([A-Za-z0-9_.-]+:[0-9]+)\]~', $entry, $app) === 1) {
            if ($source !== 'application') {
                return null;
            }
            $level = strtolower(trim($app[1]));
            $component = self::APPLICATION_COMPONENTS[strtolower($app[2])] ?? self::componentToken($app[2]);
            // Logger appends " [request_id=<id>]" while a game request is being handled.
            $requestId = null;
            if (preg_match('~ \[request_id=([A-Za-z0-9_.:-]{1,80})\]$~D', $entry, $tag) === 1) {
                $requestId = $tag[1];
                $entry = substr($entry, 0, -strlen($tag[0]));
            }
            $row = self::row($timestamp, $format, $level, $component, 'application.' . $level, $app[3],
                self::after($entry, $app[0]) ?: 'Chim recorded ' . self::levelLabel($level) . '.');
            if ($row !== null && $requestId !== null) {
                $row['request_id'] = $requestId;
            }
            return $row;
        }
        if ($source === 'php' && preg_match('~^PHP (Fatal error|Parse error|Core error|Warning|Notice|Deprecated|Strict Standards):~i', $entry, $php) === 1) {
            $kind = strtolower($php[1]);
            $level = self::LEVELS[$kind] ?? 'info';
            $reason = str_replace(' ', '_', $kind);
            return self::row($timestamp, $format, $level, self::isDevRun($entry) ? 'dev-run' : 'php', 'php.' . $reason, $reason,
                self::after($entry, $php[0]) ?: 'PHP reported ' . self::levelLabel($level) . '.');
        }
        if ($source === 'php' && $entry !== '' && preg_match('~^PHP\s+(?:Stack trace:|[0-9]+[.)])~', $entry) !== 1) {
            return self::row($timestamp, $format, 'info', 'php', 'php.message', 'runtime',
                self::after($entry, '') ?: 'PHP wrote a runtime log entry.');
        }
        if ($source === 'php-fpm' && preg_match('~^(ALERT|ERROR|WARNING|NOTICE|DEBUG):~', $entry, $fpm) === 1) {
            $kind = strtolower($fpm[1]);
            return self::row($timestamp, $format, self::LEVELS[$kind] ?? 'info', 'php-fpm', 'php-fpm.' . $kind, $kind,
                self::after($entry, $fpm[0]) ?: 'PHP-FPM reported ' . self::levelLabel(self::LEVELS[$kind] ?? 'info') . '.');
        }
        return null;
    }

    /**
     * Returns the redacted text of a line that continues the record above it, or null.
     *
     * Only the PHP log carries continuations: stack traces, "thrown in" lines and
     * multi-line messages that have no [timestamp] header of their own.
     */
    public static function continuation(string $source, string $line): ?string
    {
        if (!in_array($source, ['php', 'application'], true) || trim($line) === '' || preg_match('~^\[[^\]]{18,55}\] ~', $line) === 1) {
            return null;
        }

        return self::clean($line, self::MAX_DETAIL_BYTES);
    }

    /** Returns redacted, bounded, single-line text with control characters turned into spaces. */
    public static function clean(string $text, int $maxBytes): string
    {
        $text = LogRedactor::redact($text);
        $text = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', ' ', $text) ?? '';
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        if (strlen($text) > $maxBytes) {
            $text = mb_strcut($text, 0, $maxBytes - 3, 'UTF-8') . '…';
        }

        return rtrim($text);
    }

    /** The redacted message that follows a parsed header, or '' when nothing follows. */
    private static function after(string $line, string $header): string
    {
        return self::clean(trim(substr($line, strlen($header))), self::MAX_MESSAGE_BYTES);
    }

    /** A logger component name as the lowercase token the route allows. */
    private static function componentToken(string $name): string
    {
        $token = substr(strtolower(preg_replace('/[^A-Za-z0-9_-]/', '', $name) ?? ''), 0, 32);

        return preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $token) === 1 ? $token : 'application';
    }

    /**
     * Reads one notification server line: "[Y-m-d H:i:s.v P] message".
     *
     * The routine "HTTP connection accepted" heartbeat is debug; failures, refusals and
     * timeouts are warnings, and a stopped server is an error.
     */
    private static function notifyLine(string $line): ?array
    {
        if (preg_match('~^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3} [+-]\d{2}:\d{2})\] (.+)$~D', $line, $match) !== 1) {
            return null;
        }
        $message = self::clean($match[2], self::MAX_MESSAGE_BYTES);
        $level = 'info';
        if (preg_match('~\b(stopp|fatal|could not (bind|listen))~i', $message) === 1) {
            $level = 'error';
        } elseif (preg_match('~\b(fail|error|refus|timed out|timeout|disconnect|dropp|invalid)~i', $message) === 1) {
            $level = 'warn';
        } elseif (preg_match('~^HTTP connection accepted$~', $message) === 1) {
            $level = 'debug';
        }

        return self::row($match[1], 'Y-m-d H:i:s.v P', $level, 'notify', 'notify.' . $level, $level, $message);
    }

    /**
     * Reads one worker supervisor line. Its CLI log has Logger's own header without PHP's timestamp:
     * "[Y-m-d H:i:s] [LEVEL] [Classifier] [file:line] message", in the server's local time.
     */
    private static function supervisorLine(string $line): ?array
    {
        if (preg_match('~^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] \[(ERROR|WARN |INFO |DEBUG)\] \[([A-Za-z0-9_.:-]{1,80})\] \[([A-Za-z0-9_.-]+:[0-9]+)\] ?(.*)$~D', $line, $match) !== 1) {
            return null;
        }
        $level = strtolower(trim($match[2]));

        return self::row($match[1], 'Y-m-d H:i:s', $level, self::componentToken($match[3]), 'worker.' . $level, $match[4],
            self::clean($match[5], self::MAX_MESSAGE_BYTES) ?: 'The worker supervisor recorded ' . self::levelLabel($level) . '.');
    }

    /**
     * Returns whether a PHP message came from a script or test run rather than this installation:
     * code given with php -r ("Command line code"), or PHP files that all lie outside the install directory.
     */
    private static function isDevRun(string $entry): bool
    {
        if (str_contains($entry, 'Command line code')) {
            return true;
        }
        if (preg_match_all('~(/[^\s:\'"()]+\.php)\b~', $entry, $paths) < 1) {
            return false;
        }
        $root = rtrim(str_replace('\\', '/', dirname(__DIR__)), '/') . '/';
        foreach ($paths[1] as $path) {
            if (str_starts_with($path, $root)) {
                return false;
            }
        }

        return true;
    }

    /** Converts source timestamps to UTC and builds a row from projected fields. */
    private static function row(
        string $timestamp, string $format, string $severity, string $component, string $event, string $reason, string $message
    ): ?array {
        $date = DateTimeImmutable::createFromFormat('!' . $format, $timestamp, self::systemTimezone());
        if ($date === false || DateTimeImmutable::getLastErrors() !== false) {
            return null;
        }
        return [
            'timestamp' => $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'severity' => $severity, 'component' => $component, 'event' => $event, 'reason' => $reason, 'message' => $message,
        ];
    }

    /** Apache and PHP-FPM daemon timestamps can omit their host timezone. */
    private static function systemTimezone(): DateTimeZone
    {
        static $timezone = null;
        if ($timezone === null) {
            $localtime = realpath('/etc/localtime');
            $prefix = '/usr/share/zoneinfo/';
            $name = is_string($localtime) && str_starts_with($localtime, $prefix)
                ? substr($localtime, strlen($prefix)) : date_default_timezone_get();
            try {
                $timezone = new DateTimeZone($name);
            } catch (\Exception) {
                $timezone = new DateTimeZone(date_default_timezone_get());
            }
        }
        return $timezone;
    }

    /** Converts the known severity into a fixed description. */
    private static function levelLabel(string $level): string
    {
        return match ($level) {
            'warn' => 'a warning',
            'info' => 'a notice',
            'debug' => 'a debug entry',
            default => 'an error',
        };
    }
}
