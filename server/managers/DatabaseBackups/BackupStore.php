<?php

/**
 * The folder of database backups: one subfolder per backup, each with database.dump and manifest.json.
 *
 * The folder is "database_backup_directory" in config/config.inc.php. It lives outside the release tree, so an
 * update never replaces it. Listing reads directory entries and the small manifest.json files only; it never opens a
 * dump, so the Control Panel page stays cheap however large the backups are. A subfolder is published by renaming a
 * finished temporary folder, so a listed backup is always complete. Deleting removes the two known files and then the
 * empty folder; nothing here deletes recursively.
 *
 * A protected backup carries an empty .protected file: retention skips it and delete refuses it. A download is a
 * single-use token kept as a small file in .tokens for five minutes. An upload arrives in chunks into a hidden
 * .upload-* folder and becomes a backup only after BackupImporter has checked it.
 */
declare(strict_types=1);

namespace Chim\Managers\DatabaseBackups;

use RuntimeException;

final class BackupStore
{
    public const DEFAULT_DIRECTORY = '/var/lib/chim/db-backups';

    public const DUMP_FILE = 'database.dump';

    public const MANIFEST_FILE = 'manifest.json';

    public const KINDS = ['manual', 'scheduled', 'uploaded', 'pre-restore', 'pre-reset', 'pre-update'];

    /**
     * Kinds that retention here prunes; manual and uploaded backups are only deleted by a person. Pre-update backups
     * are written and pruned by bin/chim-lifecycle (backup_keep_pre_update).
     */
    public const PRUNED_KINDS = ['scheduled', 'pre-restore', 'pre-reset'];

    public const PROTECT_FILE = '.protected';

    public const TOKEN_SECONDS = 300;

    /** Restore and reset confirmations last longer than downloads, so a person can read the preview. */
    public const CONFIRM_TOKEN_SECONDS = 900;

    public const DEFAULT_UPLOAD_MAX_BYTES = 2 * 1024 * 1024 * 1024;

    /** Unfinished uploads older than this are removed when a new upload starts. */
    public const UPLOAD_STALE_SECONDS = 86400;

    /** Newest backups listed; older ones stay on disk and are still pruned by retention. */
    public const LIST_LIMIT = 200;

    private const MANIFEST_MAX_BYTES = 65536;

    private const ID = '/\A(\d{8}T\d{6}Z)-(manual|scheduled|uploaded|pre-restore|pre-reset|pre-update)-([0-9a-f]{8})\z/';

    private const HEX32 = '/\A[0-9a-f]{32}\z/';

    private const HEX64 = '/\A[0-9a-f]{64}\z/';

    private const TOKEN_DIRECTORY = '.tokens';

    private const JOB_DIRECTORY = '.jobs';

    private const UPLOAD_PREFIX = '.upload-';

    private const UPLOAD_DATA = 'data';

    private const UPLOAD_META = 'meta.json';

    private const TEMPORARY_PREFIX = '.partial-';

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * Builds the store from the application settings.
     *
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config): self
    {
        $directory = $config['database_backup_directory'] ?? '';
        if (!is_string($directory) || trim($directory) === '') {
            $directory = self::DEFAULT_DIRECTORY;
        }

        return new self(rtrim(trim($directory), '/'));
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * Says whether backups can be written, and why not when they cannot.
     *
     * @return array{ready: bool, reason: ?string}
     */
    public function readiness(): array
    {
        if (!str_starts_with($this->directory, '/')) {
            return ['ready' => false, 'reason' => 'not_absolute'];
        }
        if (!is_dir($this->directory)) {
            return ['ready' => false, 'reason' => 'missing'];
        }
        if (!is_writable($this->directory) || !is_executable($this->directory)) {
            return ['ready' => false, 'reason' => 'not_writable'];
        }

        return ['ready' => true, 'reason' => null];
    }

    public static function isId(string $id): bool
    {
        return preg_match(self::ID, $id) === 1;
    }

    /**
     * Makes a new backup id, such as 20261202T221530Z-manual-1a2b3c4d.
     */
    public static function newId(string $kind, ?\DateTimeImmutable $now = null): string
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Unknown backup kind.');
        }
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $now->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z') . '-' . $kind . '-' . bin2hex(random_bytes(4));
    }

    /**
     * Creates the private temporary folder a new backup is written into.
     */
    public function createTemporary(string $id): string
    {
        $path = $this->directory . '/' . self::TEMPORARY_PREFIX . $id;
        if (!@mkdir($path, 0750)) {
            throw new RuntimeException('The backup folder could not be written.');
        }

        return $path;
    }

    /**
     * Publishes a finished temporary folder under its final id.
     */
    public function publish(string $temporary, string $id): string
    {
        $final = $this->directory . '/' . $id;
        if (!self::isId($id) || file_exists($final) || !@rename($temporary, $final)) {
            throw new RuntimeException('The finished backup could not be saved.');
        }

        return $final;
    }

    /**
     * Removes a temporary or published backup folder: its two known files, then the empty folder.
     */
    public function discard(string $path): void
    {
        foreach ([self::DUMP_FILE, self::MANIFEST_FILE, self::PROTECT_FILE] as $file) {
            if (is_file($path . '/' . $file)) {
                @unlink($path . '/' . $file);
            }
        }
        @rmdir($path);
    }

    /**
     * Lists backups, newest first, from their manifests.
     *
     * A folder whose manifest is missing or unreadable is listed as unreadable, without its details.
     *
     * @return list<array<string, mixed>>
     */
    public function list(int $limit = self::LIST_LIMIT): array
    {
        $entries = @scandir($this->directory, SCANDIR_SORT_DESCENDING);
        if ($entries === false) {
            return [];
        }
        $backups = [];
        foreach ($entries as $entry) {
            if (count($backups) >= $limit) {
                break;
            }
            if (!self::isId($entry) || !is_dir($this->directory . '/' . $entry)) {
                continue;
            }
            $backups[] = $this->summary($entry);
        }

        return $backups;
    }

    /**
     * Deletes the oldest backups of one kind beyond $keep. Manual backups are never pruned.
     *
     * @return list<string> The ids deleted.
     */
    public function prune(string $kind, int $keep): array
    {
        if (!in_array($kind, self::PRUNED_KINDS, true) || $keep < 1) {
            return [];
        }
        $entries = @scandir($this->directory, SCANDIR_SORT_DESCENDING);
        if ($entries === false) {
            return [];
        }
        $seen = 0;
        $deleted = [];
        foreach ($entries as $entry) {
            if (preg_match(self::ID, $entry, $match) !== 1 || $match[2] !== $kind) {
                continue;
            }
            if (is_file($this->directory . '/' . $entry . '/' . self::PROTECT_FILE)) {
                continue;
            }
            $seen++;
            if ($seen > $keep) {
                $this->discard($this->directory . '/' . $entry);
                if (!file_exists($this->directory . '/' . $entry)) {
                    $deleted[] = $entry;
                }
            }
        }

        return $deleted;
    }

    /**
     * Reads one backup's manifest, checked against its folder name.
     *
     * @return array<string, mixed>|null
     */
    public function manifest(string $id): ?array
    {
        if (!self::isId($id)) {
            return null;
        }
        $file = $this->directory . '/' . $id . '/' . self::MANIFEST_FILE;
        if (!is_file($file) || is_link($file) || filesize($file) > self::MANIFEST_MAX_BYTES) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw)) {
            return null;
        }
        try {
            $manifest = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return BackupManifest::valid($manifest, $id) ? $manifest : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(string $id): array
    {
        $manifest = $this->manifest($id);
        if ($manifest === null) {
            preg_match(self::ID, $id, $match);

            return ['id' => $id, 'kind' => $match[2], 'readable' => false];
        }

        return ['id' => $id, 'readable' => true, 'protected' => $this->isProtected($id)] + BackupManifest::publicFields($manifest);
    }

    /**
     * The folder of one published backup, or null when there is none.
     */
    public function folder(string $id): ?string
    {
        $path = $this->directory . '/' . $id;

        return self::isId($id) && is_dir($path) && !is_link($path) ? $path : null;
    }

    public function isProtected(string $id): bool
    {
        return self::isId($id) && is_file($this->directory . '/' . $id . '/' . self::PROTECT_FILE);
    }

    /**
     * Protects or unprotects one backup. Returns false when the backup does not exist.
     */
    public function setProtected(string $id, bool $protected): bool
    {
        $folder = $this->folder($id);
        if ($folder === null) {
            return false;
        }
        $marker = $folder . '/' . self::PROTECT_FILE;
        if ($protected) {
            if (!is_file($marker) && @file_put_contents($marker, '') === false) {
                throw new RuntimeException('The backup could not be protected.');
            }
        } elseif (is_file($marker) && !@unlink($marker)) {
            throw new RuntimeException('The backup could not be unprotected.');
        }

        return true;
    }

    /**
     * Deletes one backup: 'deleted', 'missing' or 'protected'.
     */
    public function delete(string $id): string
    {
        $folder = $this->folder($id);
        if ($folder === null) {
            return 'missing';
        }
        if ($this->isProtected($id)) {
            return 'protected';
        }
        $this->discard($folder);
        if (file_exists($folder)) {
            throw new RuntimeException('The backup could not be deleted completely.');
        }

        return 'deleted';
    }

    /**
     * Makes a single-use download token for one backup, valid for TOKEN_SECONDS.
     */
    public function createDownloadToken(string $id): ?string
    {
        return $this->createToken($id, 'download');
    }

    /**
     * Makes a single-use token of one purpose ('download' or 'restore') for one backup. Download tokens last
     * TOKEN_SECONDS, restore confirmations CONFIRM_TOKEN_SECONDS.
     */
    public function createToken(string $id, string $purpose): ?string
    {
        if ($this->folder($id) === null) {
            return null;
        }
        $directory = $this->directory . '/' . self::TOKEN_DIRECTORY;
        if (!is_dir($directory) && !@mkdir($directory, 0750) && !is_dir($directory)) {
            throw new RuntimeException('The download could not be prepared.');
        }
        $now = time();
        foreach (glob($directory . '/*.json') ?: [] as $file) {
            if (filemtime($file) < $now - self::CONFIRM_TOKEN_SECONDS) {
                @unlink($file);
            }
        }
        $token = bin2hex(random_bytes(32));
        PgTools::writeFile($directory . '/' . hash('sha256', $token) . '.json', json_encode(
            ['id' => $id, 'purpose' => $purpose, 'expires' => $now + ($purpose === 'download' ? self::TOKEN_SECONDS : self::CONFIRM_TOKEN_SECONDS)],
            JSON_THROW_ON_ERROR
        ));

        return $token;
    }

    /**
     * Uses up a download token and returns the backup id it names, or null when it is unknown, used or expired.
     */
    public function consumeDownloadToken(string $token): ?string
    {
        return $this->consumeToken($token, 'download');
    }

    /**
     * Uses up a token of one purpose and returns the backup id it names, or null when it is unknown, used or expired.
     */
    public function consumeToken(string $token, string $purpose): ?string
    {
        if (preg_match(self::HEX64, $token) !== 1) {
            return null;
        }
        $file = $this->directory . '/' . self::TOKEN_DIRECTORY . '/' . hash('sha256', $token) . '.json';
        $raw = is_file($file) ? @file_get_contents($file, false, null, 0, 1024) : false;
        if (!is_string($raw) || !@unlink($file)) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !is_string($data['id'] ?? null) || ($data['purpose'] ?? null) !== $purpose
            || !is_int($data['expires'] ?? null) || $data['expires'] < time()) {
            return null;
        }

        return $this->folder($data['id']) !== null ? $data['id'] : null;
    }

    /**
     * Makes a single-use factory-reset token that remembers whether the logs are included.
     */
    public function createResetToken(bool $includeLogs): string
    {
        $directory = $this->directory . '/' . self::TOKEN_DIRECTORY;
        if (!is_dir($directory) && !@mkdir($directory, 0750) && !is_dir($directory)) {
            throw new RuntimeException('The reset could not be prepared.');
        }
        $token = bin2hex(random_bytes(32));
        PgTools::writeFile($directory . '/' . hash('sha256', $token) . '.json', json_encode(
            ['id' => '', 'purpose' => 'reset', 'include_logs' => $includeLogs, 'expires' => time() + self::CONFIRM_TOKEN_SECONDS],
            JSON_THROW_ON_ERROR
        ));

        return $token;
    }

    /**
     * Uses up a reset token and returns whether the logs are included, or null when it is unknown, used or expired.
     */
    public function consumeResetToken(string $token): ?bool
    {
        if (preg_match(self::HEX64, $token) !== 1) {
            return null;
        }
        $file = $this->directory . '/' . self::TOKEN_DIRECTORY . '/' . hash('sha256', $token) . '.json';
        $raw = is_file($file) ? @file_get_contents($file, false, null, 0, 1024) : false;
        if (!is_string($raw) || !@unlink($file)) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || ($data['purpose'] ?? null) !== 'reset' || !is_bool($data['include_logs'] ?? null)
            || !is_int($data['expires'] ?? null) || $data['expires'] < time()) {
            return null;
        }

        return $data['include_logs'];
    }

    /**
     * Queues one request for the privileged helper and returns its job id.
     *
     * @param array<string, string> $fields The action's target, such as ['backup_id' => ...].
     */
    public function queueJob(string $action, array $fields): string
    {
        $directory = $this->directory . '/' . self::JOB_DIRECTORY;
        if (!is_dir($directory) && !@mkdir($directory, 0750) && !is_dir($directory)) {
            throw new RuntimeException('The job folder could not be created.');
        }
        $jobId = bin2hex(random_bytes(16));
        PgTools::writeFile($directory . '/' . $jobId . '.request.json', json_encode(
            ['format' => 1, 'job_id' => $jobId, 'action' => $action] + $fields + ['requested_at' => gmdate('Y-m-d\TH:i:s\Z')],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        ));

        return $jobId;
    }

    /**
     * Runs $work while holding the job lock, so checking for a running job and queueing a new one cannot interleave
     * with another request doing the same.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function withJobLock(callable $work): mixed
    {
        $lock = @fopen($this->directory . '/.jobs.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('The job lock could not be taken.');
        }
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Reads one job: its request and, once the helper has started it, its status.
     *
     * @return array<string, mixed>|null
     */
    public function job(string $jobId): ?array
    {
        if (preg_match(self::HEX32, $jobId) !== 1) {
            return null;
        }
        $base = $this->directory . '/' . self::JOB_DIRECTORY . '/' . $jobId;
        $request = self::smallJson($base . '.request.json');
        if ($request === null) {
            return null;
        }
        $status = self::smallJson($base . '.status.json');
        $job = [
            'job_id' => $jobId,
            'action' => is_string($request['action'] ?? null) ? $request['action'] : '',
            'target' => is_string($request['backup_id'] ?? null) ? $request['backup_id'] : (is_string($request['database'] ?? null) ? $request['database'] : ''),
            'requested_at' => is_string($request['requested_at'] ?? null) ? $request['requested_at'] : '',
            'state' => 'pending',
        ];
        if ($status !== null) {
            foreach (['state', 'phase', 'message', 'started_at', 'finished_at', 'kept_database', 'safety_backup_id'] as $field) {
                if (is_string($status[$field] ?? null)) {
                    $job[$field] = $status[$field];
                }
            }
        }

        return $job;
    }

    /**
     * The newest jobs, newest first, read from the small request and status files.
     *
     * @return list<array<string, mixed>>
     */
    public function recentJobs(int $limit = 10): array
    {
        $files = glob($this->directory . '/' . self::JOB_DIRECTORY . '/*.request.json') ?: [];
        usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
        $jobs = [];
        foreach (array_slice($files, 0, $limit) as $file) {
            $job = $this->job(substr(basename($file), 0, -strlen('.request.json')));
            if ($job !== null) {
                $jobs[] = $job;
            }
        }

        return $jobs;
    }

    /**
     * Withdraws a job the helper has not started. Returns false when it has started or does not exist.
     */
    public function cancelJob(string $jobId): bool
    {
        $job = $this->job($jobId);
        if ($job === null || $job['state'] !== 'pending') {
            return false;
        }

        return @unlink($this->directory . '/' . self::JOB_DIRECTORY . '/' . $jobId . '.request.json');
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function smallJson(string $file): ?array
    {
        if (!is_file($file) || is_link($file) || filesize($file) > 65536) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    /**
     * Starts a chunked upload of $bytes bytes and returns its id.
     *
     * @throws \InvalidArgumentException When the size is outside the allowed range or the disk lacks room.
     */
    public function startUpload(int $bytes, int $maxBytes): string
    {
        if ($bytes < 1024 || $bytes > $maxBytes) {
            throw new \InvalidArgumentException('The file must be between 1 KB and ' . intdiv($maxBytes, 1024 * 1024) . ' MB.');
        }
        $free = @disk_free_space($this->directory);
        if ($free !== false && $free < $bytes * 2 + 64 * 1024 * 1024) {
            throw new \InvalidArgumentException('There is not enough free disk space for this upload.');
        }
        foreach (glob($this->directory . '/' . self::UPLOAD_PREFIX . '*', GLOB_ONLYDIR) ?: [] as $stale) {
            if (filemtime($stale) < time() - self::UPLOAD_STALE_SECONDS) {
                $this->discardUpload(substr(basename($stale), strlen(self::UPLOAD_PREFIX)));
            }
        }
        $id = bin2hex(random_bytes(16));
        $folder = $this->directory . '/' . self::UPLOAD_PREFIX . $id;
        if (!@mkdir($folder, 0750)) {
            throw new RuntimeException('The upload could not be started.');
        }
        PgTools::writeFile($folder . '/' . self::UPLOAD_META, json_encode(['bytes' => $bytes], JSON_THROW_ON_ERROR));
        if (@file_put_contents($folder . '/' . self::UPLOAD_DATA, '') === false) {
            throw new RuntimeException('The upload could not be started.');
        }

        return $id;
    }

    /**
     * Appends one chunk at $offset, which must be exactly the bytes received so far. Returns the new total.
     *
     * @throws \InvalidArgumentException When the upload is unknown, the offset is wrong or the file grows too large.
     */
    public function appendUpload(string $uploadId, int $offset, string $chunk): int
    {
        [$folder, $expected] = $this->upload($uploadId);
        $stream = @fopen($folder . '/' . self::UPLOAD_DATA, 'c+b');
        if ($stream === false) {
            throw new RuntimeException('The upload could not be written.');
        }
        try {
            // The size check and the append happen under one lock, so a repeated chunk can never be appended twice.
            if (!flock($stream, LOCK_EX)) {
                throw new RuntimeException('The upload could not be written.');
            }
            $received = (int) fstat($stream)['size'];
            if ($offset !== $received) {
                throw new \InvalidArgumentException('offset_mismatch:' . $received);
            }
            if ($received + strlen($chunk) > $expected) {
                throw new \InvalidArgumentException('The upload is larger than announced.');
            }
            fseek($stream, 0, SEEK_END);
            if (fwrite($stream, $chunk) !== strlen($chunk) || !fflush($stream)) {
                throw new RuntimeException('The upload could not be written.');
            }
        } finally {
            flock($stream, LOCK_UN);
            fclose($stream);
        }
        @touch($folder);

        return $received + strlen($chunk);
    }

    /**
     * Returns the complete upload's data file.
     *
     * @throws \InvalidArgumentException When the upload is unknown or incomplete.
     */
    public function completedUpload(string $uploadId): string
    {
        [$folder, $expected] = $this->upload($uploadId);
        $data = $folder . '/' . self::UPLOAD_DATA;
        clearstatcache(true, $data);
        if ((int) filesize($data) !== $expected) {
            throw new \InvalidArgumentException('The upload is not complete.');
        }

        return $data;
    }

    public function discardUpload(string $uploadId): void
    {
        if (preg_match(self::HEX32, $uploadId) !== 1) {
            return;
        }
        $folder = $this->directory . '/' . self::UPLOAD_PREFIX . $uploadId;
        foreach ([self::UPLOAD_DATA, self::UPLOAD_META] as $file) {
            if (is_file($folder . '/' . $file)) {
                @unlink($folder . '/' . $file);
            }
        }
        @rmdir($folder);
    }

    /**
     * @return array{0: string, 1: int} The upload folder and announced size.
     */
    private function upload(string $uploadId): array
    {
        $folder = $this->directory . '/' . self::UPLOAD_PREFIX . $uploadId;
        if (preg_match(self::HEX32, $uploadId) !== 1 || !is_dir($folder)) {
            throw new \InvalidArgumentException('unknown_upload');
        }
        $meta = json_decode((string) @file_get_contents($folder . '/' . self::UPLOAD_META, false, null, 0, 1024), true);
        if (!is_array($meta) || !is_int($meta['bytes'] ?? null)) {
            throw new \InvalidArgumentException('unknown_upload');
        }

        return [$folder, $meta['bytes']];
    }
}
