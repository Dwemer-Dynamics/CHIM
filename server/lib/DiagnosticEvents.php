<?php

/**
 * Appends a bounded, sanitized diagnostic journal outside the application tree.
 *
 * The installation provisions the fixed directory /var/log/chim-diagnostics.
 * The operator provisions it (see install.txt). This class never creates that
 * directory, never accepts a path, and never throws: a missing or unwritable
 * directory skips the event and the caller continues. The environment variable
 * CHIM_DIAGNOSTICS=off skips every event; the test bootstrap sets it.
 *
 * Reader interface (not implemented here): read only `events.jsonl` and
 * `events.jsonl.1` through `events.jsonl.3`. Each line is one JSON object with
 * `timestamp` (UTC), `event`, `severity`, `component`, `reason`, and `message`. Optional fields are only
 * `request_id`, `message_id`, `chain_id`, `session_id`, `llm_log_id`, and,
 * for the codes that define them, `role`, `version`, `worker`, and `count`.
 * Ignore a partial last line. Do not read `events.lock`, `state.json`,
 * `incident`, or `identity-*.txt`; those are internal. Do not delete or
 * replace `events.lock` while any server process may be running.
 */
declare(strict_types=1);

namespace Chim\Lib;

use JsonException;
use Throwable;

final class DiagnosticEvents
{
    public const DIRECTORY = '/var/log/chim-diagnostics';
    public const MAX_BYTES = 8388608;
    public const GENERATIONS = 3;
    public const REPEAT_SECONDS = 60;

    public const ROLE_HTTP = 'http';
    public const ROLE_NOTIFY = 'notify';
    public const ROLE_WORKER = 'worker';

    public const STARTUP_IDENTITY = 'startup.identity';
    public const STARTUP_IDENTITY_UNAVAILABLE = 'startup.identity_unavailable';
    public const DB_UNAVAILABLE = 'db.unavailable';
    public const DB_RECOVERED = 'db.recovered';
    public const DB_BOOT_FAILED = 'db.boot_failed';
    public const DB_BOOT_RECOVERED = 'db.boot_recovered';
    public const MIGRATION_FAILED = 'migration.failed';
    public const MIGRATION_RECOVERED = 'migration.recovered';
    public const MIGRATION_APPLIED = 'migration.applied';
    public const NOTIFY_UNAVAILABLE = 'notify.unavailable';
    public const NOTIFY_RECOVERED = 'notify.recovered';
    public const LLM_CONFIG = 'llm.config';
    public const LLM_TIMEOUT = 'llm.timeout';
    public const LLM_PROVIDER = 'llm.provider';
    public const LLM_RECOVERED = 'llm.recovered';
    public const LLM_FAILOVER = 'llm.failover';
    public const NOTIFY_STOPPED = 'notify.stopped';
    public const NOTIFY_RPC_TIMEOUT = 'notify.rpc_timeout';
    public const DIALOGUE_UNAVAILABLE = 'dialogue.unavailable';
    public const DIALOGUE_RECOVERED = 'dialogue.recovered';
    public const RECHAT_UNAVAILABLE = 'rechat.unavailable';
    public const RECHAT_RECOVERED = 'rechat.recovered';
    public const TTS_CONFIG = 'tts.config';
    public const TTS_TIMEOUT = 'tts.timeout';
    public const TTS_PROVIDER = 'tts.provider';
    public const TTS_RECOVERED = 'tts.recovered';
    public const STT_CONFIG = 'stt.config';
    public const STT_RECOVERED = 'stt.recovered';
    public const STT_PROVIDER = 'stt.provider';
    public const ITT_CONFIG = 'itt.config';
    public const ITT_PROVIDER = 'itt.provider';
    public const ITT_RECOVERED = 'itt.recovered';
    public const DELIVERY_UNAVAILABLE = 'delivery.unavailable';
    public const DELIVERY_RECOVERED = 'delivery.recovered';
    public const ACTION_RECEIPT_UNAVAILABLE = 'action_receipt.unavailable';
    public const ACTION_RECEIPT_RECOVERED = 'action_receipt.recovered';
    public const WORKER_FAILED = 'worker.failed';
    public const WORKER_RECOVERED = 'worker.recovered';
    public const SAVE_UNAVAILABLE = 'save.unavailable';
    public const SAVE_RECOVERED = 'save.recovered';
    public const LOAD_UNAVAILABLE = 'load.unavailable';
    public const LOAD_RECOVERED = 'load.recovered';

    public const MESSAGE_QUEUED = 'delivery.queued';
    public const MESSAGE_ANNOUNCED = 'delivery.announced';
    public const MESSAGE_FETCHED = 'delivery.fetched';
    public const MESSAGE_EXPIRED = 'delivery.expired';
    public const MESSAGE_NO_CLIENT = 'delivery.no_client';
    public const DIALOGUE_RECEIPT = 'dialogue.receipt_recorded';
    public const ACTION_RECEIPT = 'action_receipt.recorded';
    public const ACTION_REFUSED = 'action_receipt.refused';
    public const TTS_TEXT_ONLY = 'tts.text_only';
    public const SAVE_RECORDED = 'save.recorded';
    public const LOAD_ACCEPTED = 'load.accepted';

    private const OUTCOMES = [
        self::MESSAGE_QUEUED => 'info',
        self::MESSAGE_ANNOUNCED => 'info',
        self::MESSAGE_FETCHED => 'info',
        self::MESSAGE_EXPIRED => 'info',
        self::MESSAGE_NO_CLIENT => 'warn',
        self::DIALOGUE_RECEIPT => 'info',
        self::ACTION_RECEIPT => 'info',
        self::ACTION_REFUSED => 'warn',
        self::TTS_TEXT_ONLY => 'warn',
        self::SAVE_RECORDED => 'info',
        self::LOAD_ACCEPTED => 'info',
        self::LLM_FAILOVER => 'warn',
    ];

    /** @var array<string, string> Closed set of codes and the only sentences that may be stored. */
    public const MESSAGES = [
        self::MESSAGE_QUEUED => 'The server queued the message.',
        self::MESSAGE_ANNOUNCED => 'The server announced the message to a connected game.',
        self::MESSAGE_FETCHED => 'The game fetched the completed message.',
        self::MESSAGE_EXPIRED => 'Undelivered messages expired.',
        self::MESSAGE_NO_CLIENT => 'The message is stored. Notification will retry when a game is connected.',
        self::DIALOGUE_RECEIPT => 'The server recorded the game playback receipt.',
        self::ACTION_RECEIPT => 'The server recorded the game action receipt.',
        self::ACTION_REFUSED => 'The server refused the game action receipt.',
        self::TTS_TEXT_ONLY => 'Audio could not be prepared. The reply continues as text.',
        self::SAVE_RECORDED => 'The server recorded the save.',
        self::LOAD_ACCEPTED => 'The server accepted the loaded save.',
        self::STARTUP_IDENTITY => 'The server reported its build.',
        self::STARTUP_IDENTITY_UNAVAILABLE => 'The server build identity could not be read.',
        self::DB_UNAVAILABLE => 'The database could not be opened.',
        self::DB_RECOVERED => 'The database could be opened again.',
        self::DB_BOOT_FAILED => 'Database configuration or initialization failed.',
        self::DB_BOOT_RECOVERED => 'Database configuration and initialization succeeded.',
        self::MIGRATION_FAILED => 'Pending database migrations did not finish.',
        self::MIGRATION_RECOVERED => 'Pending database migrations finished after a failure.',
        self::MIGRATION_APPLIED => 'The operator applied pending database migrations.',
        self::NOTIFY_UNAVAILABLE => 'The notification server could not be reached.',
        self::NOTIFY_RECOVERED => 'The notification server could be reached again.',
        self::NOTIFY_STOPPED => 'The notification server stopped after a socket error.',
        self::NOTIFY_RPC_TIMEOUT => 'A game call through the notification server got no answer in time.',
        self::LLM_FAILOVER => 'The primary language model failed. The backup connector was tried.',
        self::LLM_CONFIG => 'The language model connector is not configured.',
        self::LLM_TIMEOUT => 'The language model request timed out.',
        self::LLM_PROVIDER => 'The language model provider request failed.',
        self::LLM_RECOVERED => 'The language model provider could be used again.',
        self::DIALOGUE_UNAVAILABLE => 'Dialogue generation failed.',
        self::DIALOGUE_RECOVERED => 'Dialogue generation completed after a failure.',
        self::RECHAT_UNAVAILABLE => 'Rechat generation failed.',
        self::RECHAT_RECOVERED => 'Rechat generation completed after a failure.',
        self::TTS_CONFIG => 'The speech connector is not configured.',
        self::TTS_TIMEOUT => 'The speech request timed out.',
        self::TTS_PROVIDER => 'The speech provider request failed.',
        self::TTS_RECOVERED => 'Speech could be generated again.',
        self::STT_CONFIG => 'Speech input is not configured.',
        self::STT_PROVIDER => 'The speech input provider failed.',
        self::STT_RECOVERED => 'Speech input could be used again.',
        self::ITT_CONFIG => 'The vision connector is not configured.',
        self::ITT_PROVIDER => 'The vision provider request failed.',
        self::ITT_RECOVERED => 'The vision provider could be used again.',
        self::DELIVERY_UNAVAILABLE => 'A completed message could not be announced.',
        self::DELIVERY_RECOVERED => 'A completed message was announced after a failure.',
        self::ACTION_RECEIPT_UNAVAILABLE => 'An action receipt could not be stored.',
        self::ACTION_RECEIPT_RECOVERED => 'An action receipt was stored after a failure.',
        self::WORKER_FAILED => 'A background worker run failed.',
        self::WORKER_RECOVERED => 'A background worker run finished after a failure.',
        self::SAVE_UNAVAILABLE => 'The save could not be recorded.',
        self::SAVE_RECOVERED => 'A save was recorded after a failure.',
        self::LOAD_UNAVAILABLE => 'The loaded save could not be restored.',
        self::LOAD_RECOVERED => 'A loaded save was restored after a failure.',
    ];

    /** @var array<string, list<string>> Recovery code to the failure codes it closes. */
    private const RECOVERIES = [
        self::DB_RECOVERED => [self::DB_UNAVAILABLE],
        self::DB_BOOT_RECOVERED => [self::DB_BOOT_FAILED],
        self::MIGRATION_RECOVERED => [self::MIGRATION_FAILED],
        self::NOTIFY_RECOVERED => [self::NOTIFY_UNAVAILABLE, self::NOTIFY_STOPPED, self::NOTIFY_RPC_TIMEOUT],
        self::LLM_RECOVERED => [self::LLM_CONFIG, self::LLM_TIMEOUT, self::LLM_PROVIDER],
        self::DIALOGUE_RECOVERED => [self::DIALOGUE_UNAVAILABLE],
        self::RECHAT_RECOVERED => [self::RECHAT_UNAVAILABLE],
        self::TTS_RECOVERED => [self::TTS_CONFIG, self::TTS_TIMEOUT, self::TTS_PROVIDER],
        self::STT_RECOVERED => [self::STT_CONFIG, self::STT_PROVIDER],
        self::ITT_RECOVERED => [self::ITT_CONFIG, self::ITT_PROVIDER],
        self::DELIVERY_RECOVERED => [self::DELIVERY_UNAVAILABLE],
        self::ACTION_RECEIPT_RECOVERED => [self::ACTION_RECEIPT_UNAVAILABLE],
        self::WORKER_RECOVERED => [self::WORKER_FAILED],
        self::SAVE_RECOVERED => [self::SAVE_UNAVAILABLE],
        self::LOAD_RECOVERED => [self::LOAD_UNAVAILABLE],
    ];

    private const REQUEST_ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';
    private const SESSION_ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
    private const CHAIN_ID = self::SESSION_ID;
    private const VERSION = '/^[0-9A-Za-z][0-9A-Za-z._+-]{0,63}$/';
    private const WORKER = '/^[a-z0-9][a-z0-9-]{0,39}$/';
    private const STATE_KEY = '/^[a-z0-9][a-z0-9_.:-]{0,80}$/';

    private static int $lastSinkWarning = 0;
    private static bool $fixture = false;
    private static ?string $fixtureDirectory = null;
    private static ?int $maxBytesOverride = null;
    private static ?int $repeatOverride = null;

    /**
     * Points the journal at a disposable directory for tests, or clears that override.
     *
     * Production calls never use this. Passing null for every argument restores the fixed sibling.
     */
    public static function useFixture(?string $directory, ?int $maxBytes = null, ?int $repeatSeconds = null): void
    {
        self::$fixture = $directory !== null || $maxBytes !== null || $repeatSeconds !== null;
        self::$fixtureDirectory = $directory;
        self::$maxBytesOverride = $maxBytes;
        self::$repeatOverride = $repeatSeconds;
    }

    /**
     * Records a selected lifecycle or degraded outcome using the same allowlist as failures.
     *
     * @param array<string, mixed> $correlation
     */
    public static function record(string $code, array $correlation = []): void
    {
        if (!isset(self::OUTCOMES[$code])) {
            return;
        }
        $directory = self::directory();
        if ($directory !== null) {
            self::withLock($directory, static function (string $dir) use ($code, $correlation): void {
                self::append($dir, $code, self::sanitize($code, $correlation));
            });
        }
    }

    /**
     * Records one allowlisted failure, suppressing repeats of the same failure until it recovers or the interval passes.
     *
     * @param array<string, mixed> $correlation
     */
    public static function failure(string $code, array $correlation = []): void
    {
        if (!isset(self::MESSAGES[$code]) || isset(self::RECOVERIES[$code]) || $code === self::MIGRATION_APPLIED
            || $code === self::STARTUP_IDENTITY || $code === self::STARTUP_IDENTITY_UNAVAILABLE || isset(self::OUTCOMES[$code])) {
            return;
        }
        $directory = self::directory();
        if ($directory === null) {
            return;
        }
        self::withLock($directory, static function (string $dir) use ($code, $correlation): void {
            $fields = self::sanitize($code, $correlation);
            $key = self::stateKey($code, $fields);
            $state = self::readState($dir);
            $now = time();
            $last = $state['open'][$key] ?? null;
            if (is_int($last) && self::repeatSeconds() > 0 && ($now - $last) < self::repeatSeconds()) {
                $previous = $state['suppressed'][$key] ?? 0;
                if ($previous < 100000) {
                    $state['suppressed'][$key] = $previous + 1;
                    self::writeState($dir, $state);
                }
                return;
            }
            if (($state['suppressed'][$key] ?? 0) > 0) {
                $fields['suppressed_count'] = $state['suppressed'][$key];
            }
            if (!self::append($dir, $code, $fields)) {
                return;
            }
            unset($state['suppressed'][$key]);
            $state['open'][$key] = $now;
            self::writeState($dir, $state);
        });
    }

    /**
     * Records that an earlier failure of this recovery's family has cleared, once.
     *
     * @param array<string, mixed> $correlation
     */
    public static function recover(string $code, array $correlation = []): void
    {
        if (!isset(self::RECOVERIES[$code])) {
            return;
        }
        $directory = self::directory();
        if ($directory === null) {
            return;
        }
        $marker = $directory . DIRECTORY_SEPARATOR . 'incident';
        clearstatcache(true, $marker);
        if (!is_file($marker)) {
            return;
        }
        // State is replaced atomically. Ignore incidents from other components without taking the writer lock.
        $fields = self::sanitize($code, $correlation);
        if (self::openKeys($code, $fields, self::readState($directory)['open']) === []) {
            return;
        }
        self::withLock($directory, static function (string $dir) use ($code, $fields): void {
            $state = self::readState($dir);
            $keys = self::openKeys($code, $fields, $state['open']);
            if ($keys === []) {
                self::syncIncident($dir, $state['open']);
                return;
            }
            $suppressed = 0;
            foreach ($keys as $key) {
                $suppressed += $state['suppressed'][$key] ?? 0;
            }
            if ($suppressed > 0) {
                $fields['suppressed_count'] = min(100000, $suppressed);
            }
            if (!self::append($dir, $code, $fields)) {
                return;
            }
            foreach ($keys as $key) {
                unset($state['open'][$key], $state['suppressed'][$key]);
            }
            self::writeState($dir, $state);
        });
    }

    /**
     * Records the running build for one process role, without repeating the same HTTP build.
     */
    public static function startup(string $role): void
    {
        if (!in_array($role, [self::ROLE_HTTP, self::ROLE_NOTIFY, self::ROLE_WORKER], true)) {
            return;
        }
        $directory = self::directory();
        if ($directory === null) {
            return;
        }
        $version = ServerBuild::version();
        $known = $version !== ServerBuild::UNKNOWN_VERSION && preg_match(self::VERSION, $version) === 1;
        $code = $known ? self::STARTUP_IDENTITY : self::STARTUP_IDENTITY_UNAVAILABLE;
        $stamp = $directory . DIRECTORY_SEPARATOR . 'identity-' . $role . '.txt';
        if ($role === self::ROLE_HTTP) {
            $current = self::readExclusive($stamp, 65);
            if ($current === $version) {
                return;
            }
        }
        self::withLock($directory, static function (string $dir) use ($role, $version, $known, $code): void {
            $stampPath = $dir . DIRECTORY_SEPARATOR . 'identity-' . $role . '.txt';
            if ($role === self::ROLE_HTTP) {
                $current = self::readExclusive($stampPath, 65);
                if ($current === $version) {
                    return;
                }
            }
            $key = 'startup:' . $role . ':' . $code;
            $state = self::readState($dir);
            $now = time();
            $last = $state['seen'][$key] ?? null;
            if ($role !== self::ROLE_HTTP && is_int($last) && self::repeatSeconds() > 0 && ($now - $last) < self::repeatSeconds()) {
                return;
            }
            $fields = ['role' => $role];
            if ($known) {
                $fields['version'] = $version;
            }
            if (!self::append($dir, $code, $fields)) {
                return;
            }
            $state['seen'][$key] = $now;
            self::writeState($dir, $state);
            self::replaceShared($stampPath, $version);
        });
    }

    /**
     * Records the operator migration run: a recovery when a failure is still open, otherwise one applied event.
     */
    public static function migrationFinished(int $count): void
    {
        if ($count < 1 || $count > 100000) {
            return;
        }
        $directory = self::directory();
        if ($directory === null) {
            return;
        }
        self::withLock($directory, static function (string $dir) use ($count): void {
            $state = self::readState($dir);
            $fields = ['count' => $count];
            if (isset($state['open'][self::MIGRATION_FAILED])) {
                if (($state['suppressed'][self::MIGRATION_FAILED] ?? 0) > 0) {
                    $fields['suppressed_count'] = $state['suppressed'][self::MIGRATION_FAILED];
                }
                if (!self::append($dir, self::MIGRATION_RECOVERED, $fields)) {
                    return;
                }
                unset($state['open'][self::MIGRATION_FAILED], $state['suppressed'][self::MIGRATION_FAILED]);
                self::writeState($dir, $state);
                return;
            }
            $now = time();
            $last = $state['seen'][self::MIGRATION_APPLIED] ?? null;
            if (is_int($last) && self::repeatSeconds() > 0 && ($now - $last) < self::repeatSeconds()) {
                return;
            }
            if (!self::append($dir, self::MIGRATION_APPLIED, $fields)) {
                return;
            }
            $state['seen'][self::MIGRATION_APPLIED] = $now;
            self::writeState($dir, $state);
        });
    }

    /**
     * Returns the provisioned directory, or null when events must be skipped.
     */
    private static function directory(): ?string
    {
        if (self::$fixture) {
            return self::$fixtureDirectory !== null && is_dir(self::$fixtureDirectory) ? self::$fixtureDirectory : null;
        }
        // The test run sets CHIM_DIAGNOSTICS=off so its fake failures never reach the installed journal.
        if (getenv('CHIM_DIAGNOSTICS') === 'off') {
            return null;
        }
        $resolved = realpath(self::DIRECTORY);

        return $resolved === self::DIRECTORY && is_dir($resolved) ? $resolved : null;
    }

    /**
     * Holds the stable cross-user lock for one journal update and always releases it.
     *
     * @param callable(string): void $update
     */
    private static function withLock(string $directory, callable $update): void
    {
        $handle = null;
        try {
            $handle = self::openShared($directory . DIRECTORY_SEPARATOR . 'events.lock');
            if (!is_resource($handle)) {
                self::sinkWarning();
                return;
            }
            for ($attempt = 0; $attempt < 5; $attempt++) {
                if (@flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                    $update($directory);
                    return;
                }
                if (!$wouldBlock) {
                    self::sinkWarning();
                    return;
                }
                usleep(1000);
            }
            self::sinkWarning(busy: true);
        } catch (Throwable) {
            self::sinkWarning();
        } finally {
            if (is_resource($handle)) {
                @flock($handle, LOCK_UN);
                @fclose($handle);
            }
        }
    }

    /** Emits only a fixed process-local warning when a provisioned sink fails. */
    private static function sinkWarning(bool $busy = false): void
    {
        $now = time();
        if ($now - self::$lastSinkWarning >= self::REPEAT_SECONDS) {
            self::$lastSinkWarning = $now;
            @error_log($busy ? '[chim] The diagnostic journal is busy. An entry was skipped.'
                : '[chim] Diagnostic journal is unavailable. Check its directory and file permissions.');
        }
    }

    /**
     * Opens a journal file without following a symlink, hard link, or special file.
     *
     * A missing file is created exclusively and made group-writable. An existing regular file is opened in place.
     *
     * @return resource|null
     */
    private static function openShared(string $path, bool $append = false)
    {
        clearstatcache(true, $path);
        $before = @lstat($path);
        if ($before !== false && !self::isExclusiveRegular($before)) {
            return null;
        }
        $umask = umask(0007);
        try {
            $handle = @fopen($path, $before === false ? 'x+b' : 'r+b');
        } finally {
            umask($umask);
        }
        if (!is_resource($handle)) {
            return null;
        }
        $opened = @fstat($handle);
        if (!is_array($opened) || !self::matchesExclusivePath($path, $opened)
            || ($append && @fseek($handle, 0, SEEK_END) !== 0)) {
            fclose($handle);
            return null;
        }

        return $handle;
    }

    /**
     * Accepts only a regular file that has no second directory entry.
     *
     * @param array<string, mixed> $stat
     */
    private static function isExclusiveRegular(array $stat): bool
    {
        $mode = $stat['mode'] ?? null;
        $links = $stat['nlink'] ?? null;

        return is_int($mode) && is_int($links) && ($mode & 0170000) === 0100000 && $links === 1;
    }

    /**
     * Confirms the opened inode is still the exclusive regular file at this path.
     *
     * @param array<string, mixed> $opened
     */
    private static function matchesExclusivePath(string $path, array $opened): bool
    {
        if (!self::isExclusiveRegular($opened)) {
            return false;
        }
        clearstatcache(true, $path);
        $named = @lstat($path);

        return is_array($named) && self::isExclusiveRegular($named)
            && $opened['dev'] === $named['dev'] && $opened['ino'] === $named['ino'];
    }

    /**
     * Removes a file this process created when that inode is still the directory entry.
     *
     * @param array<string, mixed>|null $opened
     */
    private static function discardCreated(string $path, ?array $opened): void
    {
        if ($opened === null) {
            return;
        }
        clearstatcache(true, $path);
        $named = @lstat($path);
        if (!is_array($named)) {
            return;
        }
        $mode = $named['mode'] ?? null;
        if (!is_int($mode) || ($mode & 0170000) !== 0100000 || $named['dev'] !== $opened['dev'] || $named['ino'] !== $opened['ino']) {
            return;
        }
        @unlink($path);
    }

    /**
     * Appends one event line, rotating the current file after it reaches the size limit.
     *
     * @param array<string, int|string> $fields
     */
    private static function append(string $directory, string $code, array $fields): bool
    {
        [$component, $reason] = explode('.', $code, 2);
        $severity = self::OUTCOMES[$code] ?? match (true) {
            isset(self::RECOVERIES[$code]), $code === self::STARTUP_IDENTITY, $code === self::MIGRATION_APPLIED => 'info',
            $code === self::STARTUP_IDENTITY_UNAVAILABLE, $code === self::NOTIFY_UNAVAILABLE, $code === self::DELIVERY_UNAVAILABLE,
            $code === self::NOTIFY_RPC_TIMEOUT => 'warn',
            default => 'error',
        };
        $event = [
            'timestamp' => self::timestamp(),
            'event' => $code,
            'severity' => $severity,
            'component' => $component,
            'reason' => $reason,
            'message' => self::MESSAGES[$code],
        ] + $fields;
        try {
            $line = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        } catch (JsonException) {
            return false;
        }
        if (strlen($line) > 4096 || !self::rotate($directory, strlen($line))) {
            self::sinkWarning();
            return false;
        }
        $path = $directory . DIRECTORY_SEPARATOR . 'events.jsonl';
        $handle = self::openShared($path, true);
        if (!is_resource($handle)) {
            self::sinkWarning();
            return false;
        }
        $before = @fstat($handle);
        if (!is_array($before) || !self::matchesExclusivePath($path, $before)) {
            fclose($handle);
            self::sinkWarning();
            return false;
        }
        $written = @fwrite($handle, $line);
        if ($written !== strlen($line)) {
            if (is_array($before)) {
                @ftruncate($handle, $before['size']);
            }
            self::sinkWarning();
        }
        fclose($handle);

        return $written === strlen($line);
    }

    /**
     * Renames the current journal through three generations when it is full.
     *
     * The lock file is never renamed. If the oldest generation cannot be removed, the current file stays put.
     */
    private static function rotate(string $directory, int $incomingBytes): bool
    {
        $current = $directory . DIRECTORY_SEPARATOR . 'events.jsonl';
        clearstatcache(true, $current);
        $stat = @lstat($current);
        if ($stat === false) {
            return $incomingBytes <= self::maxBytes();
        }
        if (!self::isExclusiveRegular($stat) || $incomingBytes > self::maxBytes()) {
            return false;
        }
        if ($stat['size'] + $incomingBytes <= self::maxBytes()) {
            return true;
        }
        $oldest = $current . '.' . self::GENERATIONS;
        $oldestStat = @lstat($oldest);
        if ($oldestStat !== false && (($oldestStat['mode'] & 0170000) !== 0100000 || !@unlink($oldest))) {
            return false;
        }
        for ($generation = self::GENERATIONS - 1; $generation >= 1; $generation--) {
            $from = $current . '.' . $generation;
            $previous = @lstat($from);
            if ($previous !== false && (($previous['mode'] & 0170000) !== 0100000 || !@rename($from, $current . '.' . ($generation + 1)))) {
                return false;
            }
        }

        return @rename($current, $current . '.1');
    }

    /**
     * Copies only allowlisted correlation values for this code.
     *
     * @param array<string, mixed> $correlation
     * @return array<string, int|string>
     */
    private static function sanitize(string $code, array $correlation): array
    {
        $fields = [];
        $requestId = $correlation['request_id'] ?? null;
        if (is_string($requestId) && preg_match(self::REQUEST_ID, $requestId) === 1) {
            $fields['request_id'] = strtolower($requestId);
        }
        $chainId = $correlation['chain_id'] ?? null;
        if (is_string($chainId) && preg_match(self::CHAIN_ID, $chainId) === 1) {
            $fields['chain_id'] = strtolower($chainId);
        }
        $sessionId = $correlation['session_id'] ?? null;
        if (is_string($sessionId) && preg_match(self::SESSION_ID, $sessionId) === 1) {
            $fields['session_id'] = strtolower($sessionId);
        }
        foreach (['message_id', 'llm_log_id'] as $key) {
            $value = $correlation[$key] ?? null;
            if (is_int($value) && $value > 0 && $value <= 2147483647) {
                $fields[$key] = $value;
            }
        }
        if ($code === self::WORKER_FAILED || $code === self::WORKER_RECOVERED) {
            $worker = $correlation['worker'] ?? null;
            if (is_string($worker) && preg_match(self::WORKER, $worker) === 1) {
                $fields['worker'] = $worker;
            }
        }
        // Connector failures are told apart per connector, so one connector's outage neither hides nor closes another's.
        if (self::perConnector($code)) {
            $connectorId = $correlation['connector_id'] ?? null;
            if (is_int($connectorId) && $connectorId > 0 && $connectorId <= 2147483647) {
                $fields['connector_id'] = $connectorId;
            }
        }
        if (in_array($code, [self::MIGRATION_APPLIED, self::MIGRATION_RECOVERED, self::MESSAGE_EXPIRED], true) && is_int($correlation['count'] ?? null)
            && $correlation['count'] >= 0 && $correlation['count'] <= 100000) {
            $fields['count'] = $correlation['count'];
        }

        return $fields;
    }

    /**
     * Distinguishes one worker's failure from another's while keeping every other code as its own key.
     *
     * @param array<string, int|string> $fields
     */
    private static function stateKey(string $code, array $fields): string
    {
        if (($code === self::WORKER_FAILED || $code === self::WORKER_RECOVERED) && isset($fields['worker'])) {
            return self::WORKER_FAILED . ':' . $fields['worker'];
        }
        if (isset($fields['connector_id']) && self::perConnector($code)) {
            return $code . ':' . $fields['connector_id'];
        }

        return $code;
    }

    /**
     * Returns whether a code belongs to a connector family (LLM, TTS, STT, vision) that is keyed per connector.
     */
    private static function perConnector(string $code): bool
    {
        return preg_match('/^(llm|tts|stt|itt)\./', $code) === 1;
    }

    /**
     * Lists open failure keys closed by this recovery.
     *
     * @param array<string, int|string> $fields
     * @param array<string, int> $open
     * @return list<string>
     */
    private static function openKeys(string $code, array $fields, array $open): array
    {
        $keys = [];
        foreach (self::RECOVERIES[$code] as $failure) {
            $key = self::stateKey($failure, $fields);
            if (isset($open[$key])) {
                $keys[] = $key;
            }
            // A connector's recovery also closes the same failure recorded without a connector.
            // A recovery that names no connector closes the failure for every connector, as before.
            if (self::perConnector($failure)) {
                foreach (array_keys($open) as $openKey) {
                    if ($openKey === $failure || (!isset($fields['connector_id']) && str_starts_with($openKey, $failure . ':'))) {
                        $keys[] = $openKey;
                    }
                }
            }
            if ($code === self::WORKER_RECOVERED && isset($fields['worker']) && isset($open[self::WORKER_FAILED])) {
                $keys[] = self::WORKER_FAILED;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Reads the small rate-limit state, treating a missing or unusable file as empty.
     *
     * @return array{open: array<string, int>, seen: array<string, int>, suppressed: array<string, int>}
     */
    private static function readState(string $directory): array
    {
        $path = $directory . DIRECTORY_SEPARATOR . 'state.json';
        $raw = self::readExclusive($path, 65537);
        $decoded = is_string($raw) && strlen($raw) <= 65536 ? json_decode($raw, true) : null;
        $open = [];
        $seen = [];
        if (is_array($decoded)) {
            foreach (['open', 'seen'] as $bucket) {
                if (!is_array($decoded[$bucket] ?? null)) {
                    continue;
                }
                foreach ($decoded[$bucket] as $key => $moment) {
                    if (is_string($key) && preg_match(self::STATE_KEY, $key) === 1 && is_int($moment)) {
                        if ($bucket === 'open') {
                            $open[$key] = $moment;
                        } else {
                            $seen[$key] = $moment;
                        }
                    }
                }
            }
        }

        $counts = is_array($decoded['suppressed'] ?? null) ? $decoded['suppressed'] : [];
        $counts = array_filter(array_intersect_key($counts, $open), static fn ($count): bool =>
            is_int($count) && $count > 0 && $count <= 100000);

        return ['open' => $open, 'seen' => $seen, 'suppressed' => $counts];
    }

    /**
     * Replaces the state file and the incident marker in the same locked update.
     *
     * @param array{open: array<string, int>, seen: array<string, int>, suppressed: array<string, int>} $state
     */
    private static function writeState(string $directory, array $state): void
    {
        // Keep the state below the read cap, retaining the most recently reported incidents.
        arsort($state['open'], SORT_NUMERIC);
        arsort($state['seen'], SORT_NUMERIC);
        $state['open'] = array_slice($state['open'], 0, 128, true);
        $state['seen'] = array_slice($state['seen'], 0, 128, true);
        $state['suppressed'] = array_intersect_key($state['suppressed'], $state['open']);
        try {
            $payload = json_encode($state, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            self::syncIncident($directory, $state['open']);
            return;
        }
        self::replaceShared($directory . DIRECTORY_SEPARATOR . 'state.json', $payload);
        self::syncIncident($directory, $state['open']);
    }

    /**
     * Reads at most $limit bytes from a regular file that is not a hard link.
     *
     * A symlink or special file is not opened.
     */
    private static function readExclusive(string $path, int $limit): string|false
    {
        clearstatcache(true, $path);
        $before = @lstat($path);
        if (!is_array($before) || !self::isExclusiveRegular($before)) {
            return false;
        }
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            return false;
        }
        $opened = @fstat($handle);
        if (!is_array($opened) || !self::matchesExclusivePath($path, $opened)) {
            fclose($handle);
            return false;
        }
        $raw = @stream_get_contents($handle, $limit);
        $opened = @fstat($handle);
        $matched = is_string($raw) && is_array($opened) && self::matchesExclusivePath($path, $opened);
        fclose($handle);

        return $matched ? $raw : false;
    }

    /**
     * Replaces one shared file under the caller's lock.
     *
     * Bytes are written to a newly created exclusive temporary file in the same directory, then renamed into place.
     * An existing symlink, hard link, or special file, including state.json.tmp, is never opened for writing.
     */
    private static function replaceShared(string $path, string $payload): void
    {
        $temporary = dirname($path) . DIRECTORY_SEPARATOR . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $umask = umask(0007);
        try {
            $handle = @fopen($temporary, 'xb');
        } finally {
            umask($umask);
        }
        if (!is_resource($handle)) {
            return;
        }
        $opened = @fstat($handle);
        if (!is_array($opened) || !self::matchesExclusivePath($temporary, $opened)) {
            fclose($handle);
            self::discardCreated($temporary, is_array($opened) ? $opened : null);
            return;
        }
        $written = @fwrite($handle, $payload);
        if ($written !== strlen($payload) || !@fflush($handle)) {
            fclose($handle);
            self::discardCreated($temporary, $opened);
            return;
        }
        $opened = @fstat($handle);
        $matched = is_array($opened) && self::matchesExclusivePath($temporary, $opened);
        fclose($handle);
        if (!$matched || !is_array($opened) || !@rename($temporary, $path)) {
            self::discardCreated($temporary, is_array($opened) ? $opened : null);
        }
    }

    /**
     * Leaves a marker while any failure is open so a healthy request can skip the lock.
     *
     * @param array<string, int> $open
     */
    private static function syncIncident(string $directory, array $open): void
    {
        $path = $directory . DIRECTORY_SEPARATOR . 'incident';
        if ($open === []) {
            clearstatcache(true, $path);
            if (is_file($path)) {
                @unlink($path);
            }
            return;
        }
        $handle = self::openShared($path);
        if (is_resource($handle)) {
            fclose($handle);
        }
    }

    /**
     * Returns the current UTC time with milliseconds.
     */
    private static function timestamp(): string
    {
        $now = microtime(true);
        $seconds = (int) $now;
        $milliseconds = (int) round(($now - $seconds) * 1000);
        if ($milliseconds === 1000) {
            $seconds++;
            $milliseconds = 0;
        }

        return gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%03dZ', $milliseconds);
    }

    /**
     * Returns the configured rotation size.
     */
    private static function maxBytes(): int
    {
        return self::$maxBytesOverride ?? self::MAX_BYTES;
    }

    /**
     * Returns how long a repeated failure stays quiet.
     */
    private static function repeatSeconds(): int
    {
        return self::$repeatOverride ?? self::REPEAT_SECONDS;
    }
}
