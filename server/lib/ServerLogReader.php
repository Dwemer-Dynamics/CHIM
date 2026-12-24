<?php

/**
 * Reads the retained server diagnostic generations without writing anything.
 *
 * Current file plus the three rotated names are the only files opened. A page
 * walks them newest first, stops at the row limit (200 by default, at most 500),
 * at the time-range start, or at 512 KiB of reads, and never returns a line that
 * is not a validated record. A cursor that no longer matches those generations
 * asks the caller to refresh. tail() reads only the bytes appended to the current
 * file since a page, bounded the same way, for the page's live mode.
 * Every accepted line passes LogRedactor before it is filtered or returned.
 */
declare(strict_types=1);

namespace Chim\Lib;

use JsonException;
use Throwable;

final class ServerLogReader
{
    public const FILE_BASENAME = 'events.jsonl';
    public const GENERATION_COUNT = 4;
    public const MAX_ROWS = 200;
    public const MAX_LIMIT = 500;
    public const MAX_MULTI_SOURCES = 8;
    public const MAX_READ_BYTES = 524288;
    // Longest line read. Logger caps a message at 4 KiB but adds its header, PHP's timestamp and a request tag around it.
    public const MAX_EVENT_BYTES = 8192;

    private const HEAD_BYTES = 64;
    private const WINDOW_BYTES = 65536;
    private const SEVERITIES = ['error', 'warn', 'info', 'debug'];
    private const JOURNAL_SOURCES = ['server', 'notify', 'workers'];
    private const VIEWS = [
        'core' => ['chim.log', 'CHIM'],
        'service' => ['service.log', 'Service'],
        'delivery' => ['output_to_plugin.log', 'Plugin delivery'],
        'llm' => ['output_from_llm.log', 'Model outcomes'],
        'stt' => ['stt.log', 'Speech to text'],
        'vision' => ['vision.log', 'Vision'],
        'application' => ['php-errors.log', 'Application'],
        'php' => ['php-errors.log', 'PHP errors'],
        'php-fpm' => ['php-fpm.log', 'PHP-FPM'],
        'apache-error' => ['apache-error.log', 'Apache errors'],
        'apache-access' => ['apache-access.log', 'Apache access'],
        'notify-server' => ['notify-server.out', 'Notification server'],
        'worker-supervisor' => ['worker-supervisor.out', 'Worker supervisor'],
    ];
    private const OPTIONAL_IDS = ['request_id', 'chain_id', 'session_id'];

    /**
     * Returns the folder of a source: this server's runtime log folder (RuntimeLogRecord::directory()) for the
     * runtime logs, else the fixed path shared with the diagnostic writer.
     */
    public static function defaultDirectory(string $source = 'server'): string
    {
        return isset(RuntimeLogRecord::FILES[$source]) ? RuntimeLogRecord::directory() : DiagnosticEvents::DIRECTORY;
    }

    /**
     * Returns the file name of one retained generation. Zero is the current file.
     */
    public static function generationName(int $index, string $source = 'server'): string
    {
        if ($index < 0 || $index >= self::GENERATION_COUNT) {
            throw new \InvalidArgumentException('Unknown server log generation.');
        }

        return (RuntimeLogRecord::FILES[$source] ?? self::FILE_BASENAME) . ($index === 0 ? '' : '.' . $index);
    }

    /** Lists selectable views without revealing runtime paths. */
    public static function discover(): array
    {
        $sources = [['id' => 'server', 'filename' => self::FILE_BASENAME, 'label' => 'All server events']];
        foreach (self::VIEWS as $id => [$filename, $label]) {
            $sources[] = ['id' => $id, 'filename' => $filename, 'label' => $label];
        }
        return $sources;
    }

    /** Routes each journal event to exactly one view. */
    public static function journalView(array $row): string
    {
        if ($row['event'] === DiagnosticEvents::DIALOGUE_RECEIPT) {
            return 'delivery';
        }
        return match ($row['component']) {
            'startup', 'notify', 'worker' => 'service',
            'delivery', 'action_receipt' => 'delivery',
            'llm' => 'llm',
            'stt' => 'stt',
            'itt' => 'vision',
            default => 'core',
        };
    }

    /**
     * Checks the fixed source and optional filters.
     *
     * @param array<mixed> $query
     * severity is one level or a comma list of levels. q is up to 80 printable
     * characters and matches the event, reason, message, detail, component and IDs.
     * since is a UTC instant (Y-m-d\TH:i:s\Z); older entries end the read.
     * limit is 1-500 rows. after is the tail token of an earlier read.
     *
     * @return array{source: string, severity: string, component: string, q: string, id: string, cursor: ?string, since: string, limit: int, after: ?string}
     */
    public static function parseQuery(array $query): array
    {
        $allowed = ['source' => true, 'severity' => true, 'component' => true, 'q' => true, 'cursor' => true, 'id' => true,
            'since' => true, 'limit' => true, 'after' => true];
        foreach ($query as $key => $value) {
            if (!is_string($key) || !isset($allowed[$key]) || !is_string($value)) {
                throw new \InvalidArgumentException('Invalid server log query.');
            }
        }
        $source = $query['source'] ?? null;
        if ($source === null || (!in_array($source, self::JOURNAL_SOURCES, true) && !isset(self::VIEWS[$source]))) {
            throw new \InvalidArgumentException('Invalid server log query.');
        }

        $severity = $query['severity'] ?? '';
        if ($severity !== '') {
            $levels = explode(',', $severity);
            if (count($levels) > count(self::SEVERITIES) || array_diff($levels, self::SEVERITIES) !== []) {
                throw new \InvalidArgumentException('Invalid server log query.');
            }
            // One canonical order, so the cursor of an equal filter always matches.
            $severity = implode(',', array_values(array_intersect(self::SEVERITIES, $levels)));
            if ($severity === implode(',', self::SEVERITIES)) {
                $severity = '';
            }
        }
        $component = $query['component'] ?? '';
        if ($component !== '' && self::isComponent($component) === false) {
            throw new \InvalidArgumentException('Invalid server log query.');
        }
        $term = $query['q'] ?? '';
        if ($term !== '' && (!mb_check_encoding($term, 'UTF-8') || mb_strlen($term, 'UTF-8') > 80
            || preg_match('/[\x00-\x1F\x7F]/', $term) === 1)) {
            throw new \InvalidArgumentException('Invalid server log query.');
        }
        $term = preg_replace('/ +/', ' ', mb_strtolower(trim($term), 'UTF-8')) ?? '';
        $id = $query['id'] ?? '';
        if ($id !== '' && (isset(RuntimeLogRecord::FILES[$source]) || preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D', $id) !== 1)) {
            throw new \InvalidArgumentException('Invalid correlation ID.');
        }
        $cursor = array_key_exists('cursor', $query) ? $query['cursor'] : null;
        if ($cursor !== null && preg_match('/^[A-Za-z0-9_-]{1,1024}$/', $cursor) !== 1) {
            throw new \InvalidArgumentException('Invalid server log query.');
        }
        $since = $query['since'] ?? '';
        if ($since !== '' && (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $since) !== 1 || !self::isTimestamp($since))) {
            throw new \InvalidArgumentException('Invalid server log query.');
        }
        $limit = $query['limit'] ?? (string) self::MAX_ROWS;
        if (preg_match('/^[1-9][0-9]{0,2}$/D', $limit) !== 1 || (int) $limit > self::MAX_LIMIT) {
            throw new \InvalidArgumentException('Invalid server log query.');
        }
        $after = $query['after'] ?? null;
        if ($after !== null && ($cursor !== null || preg_match('/^[A-Za-z0-9_-]{1,512}$/', $after) !== 1)) {
            throw new \InvalidArgumentException('Invalid server log query.');
        }

        return ['source' => $source, 'severity' => $severity, 'component' => $component, 'q' => $term, 'id' => strtolower($id),
            'cursor' => $cursor, 'since' => $since, 'limit' => (int) $limit, 'after' => $after];
    }

    /**
     * Reads several sources in one request, for the page's merged "All logs" view.
     *
     * sources is a comma list of up to MAX_MULTI_SOURCES distinct source IDs. severity,
     * component, q, since and limit apply to each. c_<source> continues one source from
     * its cursor and t_<source> reads one source's appended entries from its tail token;
     * when any of those is given, only the sources named by them are read. Each source
     * answers its own page, or {"error": reason} when that one log cannot be read.
     *
     * @param array<mixed> $query
     * @param (callable(string): string)|null $directoryOf
     * @return array{sources: array<string, array<string, mixed>>}
     */
    public static function multi(array $query, ?callable $directoryOf = null): array
    {
        $directoryOf ??= static fn (string $source): string => self::defaultDirectory($source);
        $list = $query['sources'] ?? null;
        if (!is_string($list) || preg_match('/^[a-z][a-z0-9-]{0,31}(,[a-z][a-z0-9-]{0,31}){0,' . (self::MAX_MULTI_SOURCES - 1) . '}$/D', $list) !== 1) {
            throw new \InvalidArgumentException('Invalid server log query.');
        }
        $sources = explode(',', $list);
        if (count(array_unique($sources)) !== count($sources)) {
            throw new \InvalidArgumentException('Invalid server log query.');
        }
        $common = [];
        $positions = [];
        foreach ($query as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                throw new \InvalidArgumentException('Invalid server log query.');
            }
            if (in_array($key, ['severity', 'component', 'q', 'since', 'limit'], true)) {
                $common[$key] = $value;
            } elseif (preg_match('/^([ct])_([a-z][a-z0-9-]{0,31})$/D', $key, $match) === 1 && in_array($match[2], $sources, true)) {
                $positions[$match[2]][$match[1] === 'c' ? 'cursor' : 'after'] = $value;
            } elseif ($key !== 'sources') {
                throw new \InvalidArgumentException('Invalid server log query.');
            }
        }
        $read = $positions === [] ? $sources : array_keys($positions);
        // Every source's query is checked before any file is opened.
        $filters = [];
        foreach ($read as $source) {
            $filters[$source] = self::parseQuery(['source' => $source] + $common + ($positions[$source] ?? []));
        }
        $answers = [];
        foreach ($filters as $source => $one) {
            try {
                $answers[$source] = self::page($directoryOf($source), $one);
            } catch (ServerLogFailure $failure) {
                $answers[$source] = ['error' => $failure->reason()];
            }
        }

        return ['sources' => $answers];
    }

    /**
     * Turns one decoded writer object into a public row, or null when it must not be shown.
     *
     * This is the record seam. Unknown fields are ignored. A wrong type, an
     * over-long string, or a control character rejects the whole record.
     *
     * @param array<mixed> $record
     * @return array<string, int|string>|null
     */
    public static function acceptRecord(array $record): ?array
    {
        if (count($record) > 24) {
            return null;
        }
        $timestamp = $record['timestamp'] ?? null;
        $severity = $record['severity'] ?? null;
        $component = $record['component'] ?? null;
        $event = $record['event'] ?? null;
        $reason = self::plainText($record['reason'] ?? null, 512);
        $message = self::plainText($record['message'] ?? null, 3072);
        if (!is_string($timestamp) || self::isTimestamp($timestamp) === false
            || !is_string($severity) || !in_array($severity, self::SEVERITIES, true)
            || !is_string($component) || self::isComponent($component) === false
            || !is_string($event) || preg_match('/^[a-z][a-z0-9_.:-]{0,79}$/', $event) !== 1
            || $reason === null || $message === null) {
            return null;
        }

        $row = [
            'timestamp' => $timestamp,
            'severity' => $severity,
            'component' => $component,
            'event' => $event,
            'reason' => LogRedactor::redact($reason),
            'message' => LogRedactor::redact($message),
        ];
        foreach (self::OPTIONAL_IDS as $key) {
            if (!array_key_exists($key, $record)) {
                continue;
            }
            if (!is_string($record[$key]) || preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $record[$key]) !== 1) {
                return null;
            }
            $row[$key] = $record[$key];
        }
        foreach (['message_id', 'llm_log_id', 'connector_id', 'count', 'suppressed_count'] as $key) {
            if (!array_key_exists($key, $record)) {
                continue;
            }
            $value = $record[$key];
            if (!is_int($value) || $value < 0 || $value > 2147483647) {
                return null;
            }
            $row[$key] = $value;
        }
        foreach (['worker', 'role', 'version'] as $key) {
            if (!array_key_exists($key, $record)) {
                continue;
            }
            $value = $record[$key];
            if (!is_string($value) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,63}$/', $value) !== 1) {
                return null;
            }
            $row[$key] = $value;
        }

        return $row;
    }

    /**
     * Reads one page from a log directory. The directory is not created.
     *
     * @param array{source: string, severity: string, component: string, q: string, id: string, cursor: ?string, since?: string, limit?: int, after?: ?string} $filters
     * @return array{items: list<array<string, int|string>>, next_cursor: ?string, tail?: ?string}
     */
    public static function page(string $directory, array $filters): array
    {
        $filters += ['since' => '', 'limit' => self::MAX_ROWS, 'after' => null];
        if ($filters['after'] !== null) {
            return self::tail($directory, $filters);
        }
        $position = $filters['cursor'] === null ? null : self::decodeCursor($filters['cursor'], $filters);
        $directory = self::realDirectory($directory);
        $handles = [];
        $from = $position['index'] ?? 0;
        try {
            $slots = [];
            $identityBytes = 0;
            for ($index = $from; $index < self::GENERATION_COUNT; $index++) {
                $slots[$index] = self::inspectSlot($directory, $index, $filters['source']);
                if ($slots[$index] !== null) {
                    $handles[] = $slots[$index]['handle'];
                    $identityBytes += $slots[$index]['identity']['b'];
                }
            }
            if (isset(RuntimeLogRecord::FILES[$filters['source']]) && $position === null && array_filter($slots) === []) {
                throw ServerLogFailure::notConfigured();
            }
            if ($position !== null) {
                self::assertCursorMatches($slots, $position);
            }
            // The closing check reads each fingerprint once more, so the line budget stays inside 512 KiB.
            $budget = self::MAX_READ_BYTES - ($identityBytes * 2);
            if ($budget < self::MAX_EVENT_BYTES) {
                throw ServerLogFailure::unavailable();
            }
            $collected = self::collect($slots, $from, $position['offset'] ?? null, $budget, $filters);
            $remainder = self::remainder($slots, $collected['index'], $collected['end']);
            if ($remainder !== null && $position !== null
                && $remainder[0] === $position['index'] && $remainder[1] === $position['offset']) {
                throw ServerLogFailure::unavailable();
            }
            self::recheck($directory, $slots, $from, $remainder, $filters['source']);
            if ($collected['ended']) {
                $remainder = null;
            }
            $next = $remainder === null ? null : self::encodeCursor($remainder[0], $remainder[1], $filters, $slots);
            $answer = ['items' => $collected['items'], 'next_cursor' => $next];
            if ($position === null) {
                // Live mode continues from the end of the current file as it was read here.
                // It starts at the end of the last complete line, so a line still being written is read whole later.
                $tailIdentity = null;
                if (isset($slots[0])) {
                    $tailIdentity = $slots[0]['identity'];
                    $tailIdentity['s'] = self::lastLineEnd($slots[0]['handle'], $tailIdentity['s']);
                }
                $answer['tail'] = self::encodeTail($filters['source'], $tailIdentity);
            }

            return $answer;
        } finally {
            foreach ($handles as $handle) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }

    /**
     * Resolves the log directory and refuses a link or anything that is not a directory.
     */
    private static function realDirectory(string $directory): string
    {
        if ($directory === '' || str_contains($directory, "\0")) {
            throw ServerLogFailure::unavailable();
        }
        clearstatcache(true, $directory);
        if (!file_exists($directory) && !is_link($directory)) {
            throw ServerLogFailure::notConfigured();
        }
        if (is_link($directory) || !is_dir($directory) || !is_readable($directory)
            || (PHP_OS_FAMILY !== 'Windows' && !is_executable($directory))) {
            throw ServerLogFailure::unavailable();
        }
        $real = realpath($directory);
        if ($real === false || ($directory === RuntimeLogRecord::directory() && $real !== $directory)) {
            throw ServerLogFailure::unavailable();
        }

        return $real;
    }

    /**
     * Opens one generation when it exists. A link or special file refuses the read.
     *
     * @return array{handle: resource, identity: array{s: int, t: int, n: int, h: string, z: string, b: int}}|null
     */
    private static function inspectSlot(string $directory, int $index, string $source): ?array
    {
        $name = self::generationName($index, $source);
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw ServerLogFailure::unavailable();
        }
        if (!file_exists($path)) {
            return null;
        }
        [$handle] = self::openRegular($directory, $name);
        try {
            self::lockShared($handle);
            return ['handle' => $handle, 'identity' => self::fingerprint($handle)];
        } catch (Throwable $exception) {
            flock($handle, LOCK_UN);
            fclose($handle);
            throw $exception;
        }
    }

    /**
     * Opens a regular file that stays inside the log directory. The caller closes it.
     *
     * @return array{0: resource, 1: array<string, mixed>}
     */
    private static function openRegular(string $directory, string $basename): array
    {
        if (preg_match('/^[A-Za-z0-9._-]+$/', $basename) !== 1) {
            throw ServerLogFailure::unavailable();
        }
        $path = $directory . DIRECTORY_SEPARATOR . $basename;
        clearstatcache(true, $path);
        $named = @lstat($path);
        if ($named === false || ($named['mode'] & 0170000) !== 0100000 || $named['nlink'] !== 1) {
            throw ServerLogFailure::unavailable();
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw ServerLogFailure::unavailable();
        }
        $stat = @fstat($handle);
        clearstatcache(true, $path);
        $current = @lstat($path);
        if ($stat === false || $current === false || ($current['mode'] & 0170000) !== 0100000
            || $stat['dev'] !== $current['dev'] || $stat['ino'] !== $current['ino'] || $current['nlink'] !== 1) {
            fclose($handle);
            throw ServerLogFailure::unavailable();
        }
        $real = @realpath($path);
        $prefix = rtrim(str_replace('\\', '/', $directory), '/') . '/';
        $resolved = $real === false ? '' : str_replace('\\', '/', $real);
        $inside = PHP_OS_FAMILY === 'Windows'
            ? strncasecmp($resolved, $prefix, strlen($prefix)) === 0
            : str_starts_with($resolved, $prefix);
        $name = $inside ? substr($resolved, strlen($prefix)) : '';
        $sameName = PHP_OS_FAMILY === 'Windows' ? strcasecmp($name, $basename) === 0 : $name === $basename;
        if (!$inside || !$sameName) {
            fclose($handle);
            throw ServerLogFailure::unavailable();
        }

        return [$handle, $stat];
    }

    /**
     * Waits briefly for a shared lock, then refuses the read rather than blocking the request.
     *
     * @param resource $handle
     */
    private static function lockShared($handle): void
    {
        $deadline = microtime(true) + 0.25;
        do {
            if (flock($handle, LOCK_SH | LOCK_NB)) {
                return;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);

        throw ServerLogFailure::unavailable();
    }

    /**
     * Builds the identity used to notice a rotation: size, time, inode, and the head and tail.
     *
     * @param resource $handle
     * @return array{s: int, t: int, n: int, h: string, z: string, b: int}
     */
    private static function fingerprint($handle): array
    {
        $stat = fstat($handle);
        if (!is_array($stat)) {
            throw ServerLogFailure::unavailable();
        }
        $size = (int) $stat['size'];
        $sample = min(self::HEAD_BYTES, $size);
        $head = self::readAt($handle, 0, $sample, false);
        $tail = self::readAt($handle, $size - $sample, $sample, false);

        return [
            's' => $size,
            't' => (int) $stat['mtime'],
            'n' => (int) $stat['ino'],
            'h' => substr(hash('sha256', $head), 0, 16),
            'z' => substr(hash('sha256', $tail), 0, 16),
            'b' => strlen($head) + strlen($tail),
        ];
    }

    /**
     * Reads an exact range. A short read during a page means the generation changed.
     *
     * @param resource $handle
     */
    private static function readAt($handle, int $offset, int $length, bool $rotationOnShort = true): string
    {
        if ($length === 0) {
            return '';
        }
        if ($offset < 0 || fseek($handle, $offset) !== 0) {
            throw ServerLogFailure::unavailable();
        }
        $buf = @fread($handle, $length);
        if (!is_string($buf) || strlen($buf) !== $length) {
            throw $rotationOnShort ? ServerLogFailure::refresh() : ServerLogFailure::unavailable();
        }

        return $buf;
    }

    /**
     * Walks newest first until the row cap or the byte budget is spent.
     *
     * @param array<int, array{handle: resource, identity: array{s: int, t: int, n: int, h: string, z: string, b: int}}|null> $slots
     * @param array{source: string, severity: string, component: string, q: string, id: string, cursor: ?string, since?: string, limit?: int, after?: ?string} $filters
     * @return array{items: list<array<string, int|string>>, index: int, end: ?int, ended: bool}
     */
    private static function collect(array $slots, int $index, ?int $end, int $budget, array $filters): array
    {
        $items = [];
        $stop = false;
        $ended = false;
        $limit = $filters['limit'];
        $since = $filters['since'];
        // Continuation lines (stack traces) read so far, newest first, for the record above them.
        $pending = [];
        while ($index < self::GENERATION_COUNT && count($items) < $limit && !$stop) {
            $slot = $slots[$index] ?? null;
            if ($slot === null) {
                if ($end !== null && $end !== 0) {
                    throw ServerLogFailure::refresh();
                }
                $index++;
                $end = null;
                continue;
            }
            $size = $slot['identity']['s'];
            if ($end === null) {
                $end = $size;
            }
            if ($end < 0 || $end > $size) {
                throw ServerLogFailure::refresh();
            }
            if ($end === 0) {
                $index++;
                $end = null;
                continue;
            }
            // Leave one byte for the boundary peek whenever this window will not start at byte zero.
            $room = $end <= $budget && $end <= self::WINDOW_BYTES ? $budget : $budget - 1;
            $window = min(self::WINDOW_BYTES, $end, $room);
            if ($window < 1 || ($window < $end && $window < self::MAX_EVENT_BYTES)) {
                $stop = true;
                break;
            }
            $start = $end - $window;
            $buf = self::readAt($slot['handle'], $start, $window);
            $budget -= strlen($buf);
            // A window that begins on a newline already holds a whole line; do not treat that line as a fragment.
            $aligned = $start === 0;
            if (!$aligned) {
                $previous = self::readAt($slot['handle'], $start - 1, 1);
                $budget -= 1;
                $aligned = $previous === "\n";
            }
            $lines = self::completeLines($buf, $start, $aligned);
            if ($lines === []) {
                if ($start === 0 || $window >= self::MAX_EVENT_BYTES) {
                    $end = $start;
                    continue;
                }
                $stop = true;
                break;
            }
            $boundary = $end;
            for ($line = count($lines) - 1; $line >= 0; $line--) {
                $boundary = $lines[$line][0];
                $row = self::acceptLine($lines[$line][1], $filters['source']);
                if ($row === null) {
                    $continued = RuntimeLogRecord::continuation($filters['source'], $lines[$line][1]);
                    if ($continued === null) {
                        $pending = [];
                    } elseif (count($pending) < 64) {
                        $pending[] = $continued;
                    }
                    continue;
                }
                if ($pending !== []) {
                    $row['detail'] = self::detail(array_reverse($pending));
                    $pending = [];
                }
                if ($since !== '' && substr($row['timestamp'], 0, 19) < substr($since, 0, 19)) {
                    $ended = true;
                    $stop = true;
                    break;
                }
                if (self::matches($row, $filters)) {
                    $items[] = $row;
                    if (count($items) >= $limit) {
                        break;
                    }
                }
            }
            if ($ended) {
                break;
            }
            if ($boundary >= $end) {
                throw ServerLogFailure::unavailable();
            }
            $end = $boundary;
            if ($end === 0) {
                $index++;
                $end = null;
            }
        }

        return ['items' => $items, 'index' => $index, 'end' => $end, 'ended' => $ended];
    }

    /** Joins continuation lines, oldest first, within the detail bound. */
    private static function detail(array $lines): string
    {
        $text = implode("\n", $lines);
        if (strlen($text) > RuntimeLogRecord::MAX_DETAIL_BYTES) {
            $text = mb_strcut($text, 0, RuntimeLogRecord::MAX_DETAIL_BYTES - 3, 'UTF-8') . '…';
        }

        return $text;
    }

    /**
     * Reads the entries appended to the current file since an earlier read, newest first.
     *
     * Only the current generation is opened, from the token's offset to the end,
     * at most 512 KiB. When more than that was appended, or more rows than the
     * limit matched, gap is true and the oldest of the new entries are skipped. A
     * rotated or truncated file answers refresh (409), so the caller reads a new page.
     *
     * @param array{source: string, severity: string, component: string, q: string, id: string, cursor: ?string, since: string, limit: int, after: ?string} $filters
     * @return array{items: list<array<string, int|string>>, next_cursor: null, tail: string, gap: bool}
     */
    public static function tail(string $directory, array $filters): array
    {
        $token = self::decodeTail((string) $filters['after'], $filters['source']);
        $directory = self::realDirectory($directory);
        $slot = self::inspectSlot($directory, 0, $filters['source']);
        if ($slot === null) {
            if ($token['n'] === 0) {
                return ['items' => [], 'next_cursor' => null, 'tail' => self::encodeTail($filters['source'], null), 'gap' => false];
            }
            throw ServerLogFailure::refresh();
        }
        try {
            $identity = $slot['identity'];
            if ($token['n'] !== 0 && ($identity['n'] !== $token['n'] || $identity['s'] < $token['o']
                || ($token['o'] >= self::HEAD_BYTES && $identity['h'] !== $token['h']))) {
                throw ServerLogFailure::refresh();
            }
            $from = $token['n'] === 0 ? 0 : $token['o'];
            $gap = false;
            if ($identity['s'] - $from > self::MAX_READ_BYTES) {
                $from = $identity['s'] - self::MAX_READ_BYTES;
                $gap = true;
            }
            $buf = self::readAt($slot['handle'], $from, $identity['s'] - $from);
            $cut = strrpos($buf, "\n");
            $consumed = $cut === false ? 0 : $cut + 1;
            $body = substr($buf, 0, $consumed);
            // A window that starts inside a line skips to the first whole one; one that starts right after a newline keeps it.
            if ($gap && $from > 0 && self::readAt($slot['handle'], $from - 1, 1) !== "\n") {
                $first = strpos($body, "\n");
                $body = $first === false ? '' : substr($body, $first + 1);
            }
            $rows = [];
            foreach ($body === '' ? [] : explode("\n", rtrim($body, "\n")) as $line) {
                $line = rtrim($line, "\r");
                $row = self::acceptLine($line, $filters['source']);
                if ($row === null) {
                    $continued = RuntimeLogRecord::continuation($filters['source'], $line);
                    $last = count($rows) - 1;
                    if ($continued !== null && $last >= 0) {
                        $rows[$last]['detail'] = self::detail(array_filter([$rows[$last]['detail'] ?? '', $continued], 'strlen'));
                    }
                    continue;
                }
                $rows[] = $row;
            }
            $items = [];
            foreach (array_reverse($rows) as $row) {
                if (!self::matches($row, $filters)) {
                    continue;
                }
                if (count($items) >= $filters['limit']) {
                    $gap = true;
                    break;
                }
                $items[] = $row;
            }
            $next = $identity;
            $next['s'] = $from + $consumed;

            return ['items' => $items, 'next_cursor' => null, 'tail' => self::encodeTail($filters['source'], $next), 'gap' => $gap];
        } finally {
            flock($slot['handle'], LOCK_UN);
            fclose($slot['handle']);
        }
    }

    /**
     * Returns the offset just after the last newline at or before $size, reading at most MAX_EVENT_BYTES.
     *
     * When no newline is found in that window the size itself is returned, so a read never goes backwards.
     *
     * @param resource $handle
     */
    private static function lastLineEnd($handle, int $size): int
    {
        if ($size === 0) {
            return 0;
        }
        $length = min($size, self::MAX_EVENT_BYTES);
        $buf = self::readAt($handle, $size - $length, $length, false);
        $cut = strrpos($buf, "\n");
        if ($cut === false) {
            return $length === $size ? 0 : $size;
        }

        return $size - $length + $cut + 1;
    }

    /**
     * Packs where live mode continues: the current file's inode, head and offset.
     *
     * @param array{s: int, n: int, h: string}|null $identity Null when the file does not exist yet.
     */
    private static function encodeTail(string $source, ?array $identity): string
    {
        $json = json_encode([
            'v' => 1,
            'src' => $source,
            'n' => $identity['n'] ?? 0,
            'o' => $identity['s'] ?? 0,
            'h' => $identity['h'] ?? str_repeat('0', 16),
        ], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * @return array{n: int, o: int, h: string}
     */
    private static function decodeTail(string $token, string $source): array
    {
        $padded = $token . str_repeat('=', (4 - strlen($token) % 4) % 4);
        $json = base64_decode(strtr($padded, '-_', '+/'), true);
        try {
            $payload = $json === false ? null : json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $payload = null;
        }
        if (!is_array($payload) || array_is_list($payload)
            || array_diff(array_keys($payload), ['v', 'src', 'n', 'o', 'h']) !== []
            || ($payload['v'] ?? null) !== 1 || ($payload['src'] ?? null) !== $source
            || !is_int($payload['n'] ?? null) || $payload['n'] < 0
            || !is_int($payload['o'] ?? null) || $payload['o'] < 0
            || !is_string($payload['h'] ?? null) || preg_match('/^[0-9a-f]{16}$/', $payload['h']) !== 1) {
            throw new \InvalidArgumentException('Invalid server log tail.');
        }

        return ['n' => $payload['n'], 'o' => $payload['o'], 'h' => $payload['h']];
    }

    /**
     * Splits a window into complete lines, oldest first. A leading fragment is left for the next window.
     *
     * @return list<array{0: int, 1: string}>
     */
    private static function completeLines(string $buf, int $start, bool $aligned): array
    {
        $body = $buf;
        $bodyStart = $start;
        if (!$aligned) {
            $break = strpos($body, "\n");
            if ($break === false) {
                return [];
            }
            $bodyStart += $break + 1;
            $body = substr($body, $break + 1);
        }
        if ($body === '') {
            return [];
        }
        $terminated = str_ends_with($body, "\n");
        if ($terminated) {
            $body = substr($body, 0, -1);
            if ($body === '') {
                return [[$bodyStart, '']];
            }
        } else {
            $cut = strrpos($body, "\n");
            if ($cut === false) {
                return [];
            }
            $body = substr($body, 0, $cut);
        }
        if ($body === '') {
            return [];
        }

        $lines = [];
        $offset = $bodyStart;
        foreach (explode("\n", $body) as $part) {
            $rawLength = strlen($part);
            if (str_ends_with($part, "\r")) {
                $part = substr($part, 0, -1);
            }
            $lines[] = [$offset, $part];
            $offset += $rawLength + 1;
        }

        return $lines;
    }

    /**
     * Accepts one physical line, or null when it is empty, too long, or not a valid record.
     *
     * @return array<string, int|string>|null
     */
    private static function acceptLine(string $line, string $source): ?array
    {
        if ($line === '' || strlen($line) > self::MAX_EVENT_BYTES) {
            return null;
        }
        if (isset(RuntimeLogRecord::FILES[$source])) {
            return RuntimeLogRecord::read($source, $line);
        }
        try {
            $decoded = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            return null;
        }

        return self::acceptRecord($decoded);
    }

    /**
     * Applies the optional severity, component and event-or-id search.
     *
     * @param array<string, int|string> $row
     * @param array{source: string, severity: string, component: string, q: string, id: string, cursor: ?string, since?: string, limit?: int, after?: ?string} $filters
     */
    private static function matches(array $row, array $filters): bool
    {
        if (($filters['source'] === 'notify' && !in_array($row['component'], ['notify', 'delivery'], true))
            || ($filters['source'] === 'workers' && $row['component'] !== 'worker')) {
            return false;
        }
        if (isset(self::VIEWS[$filters['source']]) && !isset(RuntimeLogRecord::FILES[$filters['source']])
            && self::journalView($row) !== $filters['source']) {
            return false;
        }
        if ($filters['id'] !== '') {
            $ids = array_intersect_key($row, array_flip([...self::OPTIONAL_IDS, 'message_id', 'llm_log_id']));
            if (!in_array($filters['id'], array_map(static fn ($value): string => strtolower((string) $value), $ids), true)) {
                return false;
            }
        }
        if ($filters['severity'] !== '' && !in_array($row['severity'], explode(',', $filters['severity']), true)) {
            return false;
        }
        if ($filters['component'] !== '' && $row['component'] !== $filters['component']) {
            return false;
        }
        if ($filters['q'] === '') {
            return true;
        }
        // "tts config" also finds the event tts.config.
        $dotted = str_replace(' ', '.', $filters['q']);
        if (str_contains(strtolower($row['event']), $dotted)) {
            return true;
        }
        foreach (['component', 'reason', 'message', 'detail', ...self::OPTIONAL_IDS, 'message_id', 'llm_log_id', 'worker'] as $key) {
            if (isset($row[$key]) && str_contains(mb_strtolower((string) $row[$key], 'UTF-8'), $filters['q'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Finds the next unread position, skipping generations that have nothing left.
     *
     * @param array<int, array{handle: resource, identity: array{s: int, t: int, n: int, h: string, z: string, b: int}}|null> $slots
     * @return array{0: int, 1: int}|null
     */
    private static function remainder(array $slots, int $index, ?int $end): ?array
    {
        while ($index < self::GENERATION_COUNT) {
            $size = $slots[$index]['identity']['s'] ?? 0;
            $offset = $end ?? $size;
            $end = null;
            if (($slots[$index] ?? null) !== null && $offset > 0) {
                if ($offset > $size) {
                    throw ServerLogFailure::refresh();
                }

                return [$index, $offset];
            }
            $index++;
        }

        return null;
    }

    /**
     * Checks the open generations again and refuses the page when one of them changed.
     *
     * A file this page already started may grow by appending. A file not started
     * must still match, and a file appearing in an empty slot means the caller should refresh.
     *
     * @param array<int, array{handle: resource, identity: array{s: int, t: int, n: int, h: string, z: string, b: int}}|null> $slots
     * @param array{0: int, 1: int}|null $remainder
     */
    private static function recheck(string $directory, array $slots, int $from, ?array $remainder, string $source): void
    {
        $active = $remainder[0] ?? self::GENERATION_COUNT;
        $activeOffset = $remainder[1] ?? 0;
        for ($index = $from; $index < self::GENERATION_COUNT; $index++) {
            $previous = $slots[$index] ?? null;
            if ($previous === null) {
                // The slot was empty at the start. A file appearing there is a rotation.
                $path = $directory . DIRECTORY_SEPARATOR . self::generationName($index, $source);
                clearstatcache(true, $path);
                if (is_link($path)) {
                    throw ServerLogFailure::unavailable();
                }
                if (file_exists($path)) {
                    throw ServerLogFailure::refresh();
                }
                continue;
            }
            // Detect renames of any named slot while retaining the already opened generation.
            $path = $directory . DIRECTORY_SEPARATOR . self::generationName($index, $source);
            clearstatcache(true, $path);
            $named = @lstat($path);
            if ($named === false || ($named['mode'] & 0170000) !== 0100000
                || (int) $named['ino'] !== $previous['identity']['n']) {
                throw ServerLogFailure::refresh();
            }
            $fresh = self::fingerprint($previous['handle']);
            $strict = $index > $active || ($index === $active && $activeOffset >= $previous['identity']['s']);
            self::assertStable($previous['identity'], $fresh, $strict);
        }
    }

    /**
     * Compares a stored generation with the file open now.
     *
     * @param array{s: int, t: int, n: int, h: string, z: string, b?: int} $before
     * @param array{s: int, t: int, n: int, h: string, z: string, b?: int} $after
     */
    private static function assertStable(array $before, array $after, bool $strict): void
    {
        if ($before['h'] !== $after['h'] || $before['n'] !== $after['n']) {
            throw ServerLogFailure::refresh();
        }
        if ($strict) {
            if ($before['s'] !== $after['s'] || $before['t'] !== $after['t'] || $before['z'] !== $after['z']) {
                throw ServerLogFailure::refresh();
            }

            return;
        }
        if ($after['s'] < $before['s'] || ($after['s'] === $before['s'] && $before['z'] !== $after['z'])) {
            throw ServerLogFailure::refresh();
        }
    }

    /**
     * Refuses a cursor whose saved generations no longer describe the files.
     *
     * @param array<int, array{handle: resource, identity: array{s: int, t: int, n: int, h: string, z: string, b: int}}|null> $slots
     * @param array{index: int, offset: int, generations: list<array{s: int, t: int, n: int, h: string, z: string}|null>} $position
     */
    private static function assertCursorMatches(array $slots, array $position): void
    {
        foreach ($position['generations'] as $delta => $expected) {
            $slot = $slots[$position['index'] + $delta] ?? null;
            if ($expected === null || $slot === null) {
                if ($expected !== null || $slot !== null) {
                    throw ServerLogFailure::refresh();
                }
                continue;
            }
            $strict = $delta > 0 || $position['offset'] >= $expected['s'];
            if ($delta === 0 && $position['offset'] > $slot['identity']['s']) {
                throw ServerLogFailure::refresh();
            }
            self::assertStable($expected, $slot['identity'], $strict);
        }
    }

    /**
     * Packs the resume position so a client cannot point it at another path.
     *
     * @param array{source: string, severity: string, component: string, q: string, id: string, cursor: ?string, since?: string, limit?: int, after?: ?string} $filters
     * @param array<int, array{handle: resource, identity: array{s: int, t: int, n: int, h: string, z: string, b: int}}|null> $slots
     */
    private static function encodeCursor(int $index, int $offset, array $filters, array $slots): string
    {
        $generations = [];
        for ($slot = $index; $slot < self::GENERATION_COUNT; $slot++) {
            if (($slots[$slot] ?? null) === null) {
                $generations[] = null;
                continue;
            }
            $identity = $slots[$slot]['identity'];
            $generations[] = [
                's' => $identity['s'],
                't' => $identity['t'],
                'n' => $identity['n'],
                'h' => $identity['h'],
                'z' => $identity['z'],
            ];
        }
        $json = json_encode([
            'v' => 1,
            'i' => $index,
            'o' => $offset,
            'src' => $filters['source'],
            'sev' => $filters['severity'],
            'cmp' => $filters['component'],
            'q' => $filters['q'],
            'id' => $filters['id'],
            'si' => $filters['since'],
            'g' => $generations,
        ], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * Unpacks a cursor and checks that it belongs to this same filtered read.
     *
     * @param array{source: string, severity: string, component: string, q: string, id: string, cursor: ?string, since?: string, limit?: int, after?: ?string} $filters
     * @return array{index: int, offset: int, generations: list<array{s: int, t: int, n: int, h: string, z: string}|null>}
     */
    private static function decodeCursor(string $cursor, array $filters): array
    {
        $padded = $cursor . str_repeat('=', (4 - strlen($cursor) % 4) % 4);
        $json = base64_decode(strtr($padded, '-_', '+/'), true);
        if ($json === false || strlen($json) > 1024) {
            throw new \InvalidArgumentException('Invalid server log cursor.');
        }
        try {
            $payload = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new \InvalidArgumentException('Invalid server log cursor.');
        }
        if (!is_array($payload) || array_is_list($payload)
            || array_diff(array_keys($payload), ['v', 'i', 'o', 'src', 'sev', 'cmp', 'q', 'id', 'si', 'g']) !== []
            || ($payload['v'] ?? null) !== 1
            || !is_int($payload['i'] ?? null) || $payload['i'] < 0 || $payload['i'] >= self::GENERATION_COUNT
            || !is_int($payload['o'] ?? null) || $payload['o'] < 0
            || ($payload['src'] ?? 'server') !== $filters['source']
            || ($payload['sev'] ?? null) !== $filters['severity']
            || ($payload['cmp'] ?? null) !== $filters['component']
            || ($payload['q'] ?? null) !== $filters['q']
            || ($payload['id'] ?? '') !== $filters['id']
            || ($payload['si'] ?? '') !== $filters['since']
            || !is_array($payload['g'] ?? null) || !array_is_list($payload['g'])
            || count($payload['g']) !== self::GENERATION_COUNT - $payload['i']) {
            throw new \InvalidArgumentException('Invalid server log cursor.');
        }

        $generations = [];
        foreach ($payload['g'] as $generation) {
            $generations[] = self::generationIdentity($generation);
        }

        return ['index' => $payload['i'], 'offset' => $payload['o'], 'generations' => $generations];
    }

    /**
     * Checks one stored generation identity from a cursor.
     *
     * @return array{s: int, t: int, n: int, h: string, z: string}|null
     */
    private static function generationIdentity(mixed $generation): ?array
    {
        if ($generation === null) {
            return null;
        }
        if (!is_array($generation) || array_is_list($generation)
            || array_diff(array_keys($generation), ['s', 't', 'n', 'h', 'z']) !== []
            || !is_int($generation['s'] ?? null) || $generation['s'] < 0
            || !is_int($generation['t'] ?? null) || $generation['t'] < 0
            || !is_int($generation['n'] ?? null) || $generation['n'] < 0
            || !is_string($generation['h'] ?? null) || preg_match('/^[0-9a-f]{16}$/', $generation['h']) !== 1
            || !is_string($generation['z'] ?? null) || preg_match('/^[0-9a-f]{16}$/', $generation['z']) !== 1) {
            throw new \InvalidArgumentException('Invalid server log cursor.');
        }

        return [
            's' => $generation['s'],
            't' => $generation['t'],
            'n' => $generation['n'],
            'h' => $generation['h'],
            'z' => $generation['z'],
        ];
    }

    /**
     * Returns whether a component token is the lowercase form the route allows.
     */
    private static function isComponent(string $component): bool
    {
        return preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $component) === 1;
    }

    /**
     * Returns whether a timestamp is a real UTC instant in the form the writer stores.
     */
    private static function isTimestamp(string $value): bool
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(\.\d{1,6})?Z$/', $value, $match) !== 1) {
            return false;
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $match[1], new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();
        if ($parsed === false || ($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0) {
            return false;
        }

        return $parsed->format('Y-m-d\TH:i:s') === $match[1];
    }

    /**
     * Returns bounded text with no control characters, or null when the value cannot be shown.
     */
    private static function plainText(mixed $value, int $maxBytes): ?string
    {
        if (!is_string($value) || strlen($value) > $maxBytes || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return null;
        }

        return $value;
    }
}
