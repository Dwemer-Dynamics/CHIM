<?php

/**
 * Checks and answers /api/v1/edit/database-backups, apart from HTTP.
 *
 * Every JSON route, the read included, must be machine-local and carry same-origin JSON with
 * X-Chim-Request: database-backups. The read lists manifests and names the current schema version; it never opens a
 * dump and never starts a backup. The one plain GET is a download, which needs a single-use token that only a marked
 * POST can make. Only explicit POSTs make, upload, protect or delete a backup.
 *
 * A restore is two steps: a preview that reads the manifest and issues a single-use 15-minute token, then a request
 * that confirms with that token and the word RESTORE. The request is queued for bin/chim-dbadmin, which runs as root
 * and does the work; the page follows the job through GET .../jobs/{job_id}. Deleting a kept previous database is
 * queued the same way.
 *
 * Maintenance runs as the application role, with no helper: POST .../maintenance/check reads statistics on request,
 * and POST .../maintenance/{vacuum_analyze|compact_catalog|drop_test_schemas} runs one action.
 *
 * A factory reset is a preview (POST .../reset/preview, row counts and a single-use token) and a request confirmed with
 * that token and the word RESET. The request first makes a verified pre-reset backup and deletes nothing unless it
 * succeeds; then DatabaseReset clears the game data in one transaction.
 */
declare(strict_types=1);

namespace Chim\Managers\DatabaseBackups;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\ReleaseDatabase;
use Chim\Lib\LocalAccess;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughDeletedEvent;
use Chim\Managers\PluginManager\PluginHost;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class DatabaseBackupEditor
{
    public const MARKER = 'database-backups';

    public const MAX_BODY_BYTES = 2048;

    /** Raw bytes per upload chunk; base64 makes the JSON body about a third larger. */
    public const CHUNK_BYTES = 3 * 1024 * 1024;

    public const MAX_CHUNK_BODY_BYTES = 4 * 1024 * 1024 + 4096;

    private const UPLOAD_ID = '/\A[0-9a-f]{32}\z/';

    private const TOKEN = '/\A[0-9a-f]{64}\z/';

    private const KEPT_SUFFIX = '/_rp_[0-9a-f]{12}\z/';

    public const RESTORE_WORD = 'RESTORE';

    /**
     * Returns why a JSON request is refused before any work, or null when it may go on.
     *
     * @param array<string, mixed> $server
     */
    public static function refusal(array $server, string $method): ?string
    {
        if ($method === '' || !LocalAccess::allows($server)) {
            return 'forbidden';
        }

        return SameOriginRequest::check($server, self::MARKER) ? null : 'invalid_origin';
    }

    /**
     * Returns why a download is refused before any work, or null. A browser navigation cannot add the marker header,
     * so the token stands in for it; a cross-site navigation is still refused.
     *
     * @param array<string, mixed> $server
     */
    public static function downloadRefusal(array $server): ?string
    {
        if (!LocalAccess::allows($server)) {
            return 'forbidden';
        }
        $site = $server['HTTP_SEC_FETCH_SITE'] ?? null;

        return $site === null || $site === 'same-origin' ? null : 'invalid_origin';
    }

    /**
     * Reads the path after /edit/database-backups.
     *
     * @param list<string> $key
     * @return array{kind: string, id?: string, upload_id?: string, token?: string}|null
     */
    public static function readPath(array $key): ?array
    {
        if ($key === []) {
            return ['kind' => 'collection'];
        }
        if ($key === ['uploads']) {
            return ['kind' => 'upload-start'];
        }
        if ($key === ['restore']) {
            return ['kind' => 'restore'];
        }
        if ($key === ['reset', 'preview']) {
            return ['kind' => 'reset-preview'];
        }
        if ($key === ['reset']) {
            return ['kind' => 'reset'];
        }
        if (count($key) === 2 && $key[0] === 'maintenance'
            && in_array($key[1], ['check', 'vacuum_analyze', 'compact_catalog', 'drop_test_schemas'], true)) {
            return ['kind' => 'maintenance', 'action' => $key[1]];
        }
        if (count($key) >= 2 && $key[0] === 'jobs' && preg_match(self::UPLOAD_ID, $key[1]) === 1) {
            if (count($key) === 2) {
                return ['kind' => 'job', 'job_id' => $key[1]];
            }
            if (count($key) === 3 && $key[2] === 'cancel') {
                return ['kind' => 'job-cancel', 'job_id' => $key[1]];
            }
        }
        if (count($key) === 3 && $key[0] === 'kept' && preg_match('/\Achim(?:_[a-z0-9]+){0,5}\z/', $key[1]) === 1
            && preg_match(self::KEPT_SUFFIX, $key[1]) === 1 && $key[2] === 'discard') {
            return ['kind' => 'kept-discard', 'database' => $key[1]];
        }
        if (count($key) === 2 && $key[0] === 'download' && preg_match(self::TOKEN, $key[1]) === 1) {
            return ['kind' => 'download', 'token' => $key[1]];
        }
        if ($key[0] === 'uploads' && isset($key[1]) && preg_match(self::UPLOAD_ID, $key[1]) === 1) {
            if (count($key) === 2) {
                return ['kind' => 'upload-chunk', 'upload_id' => $key[1]];
            }
            if (count($key) === 3 && ($key[2] === 'finish' || $key[2] === 'cancel')) {
                return ['kind' => 'upload-' . $key[2], 'upload_id' => $key[1]];
            }
        }
        if (count($key) === 2 && BackupStore::isId($key[0]) && in_array($key[1], ['protect', 'delete', 'download-token', 'restore-preview'], true)) {
            return ['kind' => $key[1], 'id' => $key[0]];
        }

        return null;
    }

    /**
     * @param array{kind: string} $path
     * @return list<string>
     */
    public static function methods(array $path): array
    {
        return match ($path['kind']) {
            'collection' => ['GET', 'POST'],
            'download', 'job' => ['GET'],
            default => ['POST'],
        };
    }

    public static function bodyLimit(array $path): int
    {
        if ($path['kind'] === 'upload-chunk') {
            return self::MAX_CHUNK_BODY_BYTES;
        }

        return $path['kind'] === 'maintenance' ? 8192 : self::MAX_BODY_BYTES;
    }

    /**
     * Reads the JSON body one path takes.
     *
     * @param array{kind: string, id?: string} $path
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the body is the wrong shape.
     * @throws \JsonException When the body is not JSON.
     */
    public static function readBody(string|false $raw, array $path): array
    {
        if ($raw === false || $raw === '') {
            throw new InvalidArgumentException('The backup request must be a JSON object.');
        }
        if (strlen($raw) > self::bodyLimit($path)) {
            throw new InvalidArgumentException('too_large');
        }
        $document = json_decode($raw, false, 4, JSON_THROW_ON_ERROR);
        if (!$document instanceof \stdClass) {
            throw new InvalidArgumentException('The backup request must be a JSON object.');
        }
        $fields = get_object_vars($document);

        return match ($path['kind']) {
            'collection' => self::createBody($fields),
            'protect' => ['protected' => self::onlyField($fields, 'protected', 'is_bool', 'protected must be true or false.')],
            'delete' => self::deleteBody($fields, $path['id']),
            'upload-start' => ['bytes' => self::onlyField($fields, 'bytes', static fn ($value) => is_int($value) && $value > 0, 'bytes must be a positive whole number.')],
            'upload-chunk' => self::chunkBody($fields),
            'restore' => self::restoreBody($fields),
            'maintenance' => self::maintenanceBody($fields, $path['action']),
            'reset-preview' => ['include_logs' => self::onlyField($fields, 'include_logs', 'is_bool', 'include_logs must be true or false.')],
            'reset' => self::resetBody($fields),
            'kept-discard' => self::confirmBody($fields, $path['database'], 'A delete must confirm the exact database name.'),
            default => self::emptyBody($fields),
        };
    }

    /**
     * Answers one checked JSON request.
     *
     * @param array<string, mixed> $config
     * @param array{kind: string, id?: string, upload_id?: string} $path
     * @param array<string, mixed>|null $command Null on GET.
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function answer(array $config, array $path, ?array $command): array
    {
        $store = BackupStore::fromConfig($config);
        if ($path['kind'] === 'collection' && $command === null) {
            return self::collection($config, $store);
        }
        if ($path['kind'] === 'maintenance') {
            return self::maintenance($path['action'], $command ?? []);
        }
        if ($path['kind'] === 'job') {
            $job = $store->job($path['job_id']);
            return $job === null ? ['status' => 404, 'body' => ['error' => 'not_found']] : ['status' => 200, 'body' => ['job' => $job]];
        }
        if (!$store->readiness()['ready']) {
            return ['status' => 503, 'body' => ['error' => 'not_ready']];
        }

        switch ($path['kind']) {
            case 'collection':
                Database::boot();
                try {
                    $manifest = (new BackupRunner($config, $store))->run('manual', $command['label'], $command['include_request_logs']);
                } catch (BackupBusy) {
                    return ['status' => 409, 'body' => ['error' => 'busy']];
                }
                return ['status' => 201, 'body' => ['backup' => self::summary($store, $manifest)]];
            case 'protect':
                return $store->setProtected($path['id'], $command['protected'])
                    ? ['status' => 200, 'body' => ['id' => $path['id'], 'protected' => $command['protected']]]
                    : ['status' => 404, 'body' => ['error' => 'not_found']];
            case 'delete':
                $outcome = $store->delete($path['id']);
                return match ($outcome) {
                    'deleted' => ['status' => 200, 'body' => ['id' => $path['id'], 'deleted' => true]],
                    'protected' => ['status' => 409, 'body' => ['error' => 'protected']],
                    default => ['status' => 404, 'body' => ['error' => 'not_found']],
                };
            case 'download-token':
                $token = $store->createDownloadToken($path['id']);
                return $token === null
                    ? ['status' => 404, 'body' => ['error' => 'not_found']]
                    : ['status' => 200, 'body' => ['token' => $token, 'expires_in' => BackupStore::TOKEN_SECONDS,
                        'filename' => $path['id'] . BackupArchive::PLUGIN]];
            case 'upload-start':
                $max = (int) ($config['database_backup_upload_max_bytes'] ?? BackupStore::DEFAULT_UPLOAD_MAX_BYTES);
                $uploadId = $store->startUpload($command['bytes'], $max > 0 ? $max : BackupStore::DEFAULT_UPLOAD_MAX_BYTES);
                return ['status' => 201, 'body' => ['upload_id' => $uploadId, 'chunk_bytes' => self::CHUNK_BYTES]];
            case 'upload-chunk':
                try {
                    $received = $store->appendUpload($path['upload_id'], $command['offset'], $command['data']);
                } catch (InvalidArgumentException $exception) {
                    return self::uploadRefusal($exception);
                }
                return ['status' => 200, 'body' => ['received' => $received]];
            case 'upload-finish':
                try {
                    $manifest = (new BackupImporter($store))->import($path['upload_id']);
                } catch (BackupBusy) {
                    return ['status' => 409, 'body' => ['error' => 'busy']];
                } catch (InvalidArgumentException $exception) {
                    return self::uploadRefusal($exception);
                }
                return ['status' => 201, 'body' => ['backup' => self::summary($store, $manifest)]];
            case 'restore-preview':
                return self::restorePreview($config, $store, $path['id']);
            case 'restore':
                if (!RestoreHelper::ready($config)) {
                    return ['status' => 503, 'body' => ['error' => 'helper_missing']];
                }
                $queued = $store->withJobLock(static function () use ($store, $command): array {
                    if (self::activeJob($store) !== null) {
                        return ['status' => 409, 'body' => ['error' => 'job_running']];
                    }
                    $id = $store->consumeToken($command['preview_token'], 'restore');
                    if ($id === null || $store->manifest($id) === null) {
                        return ['status' => 409, 'body' => ['error' => 'preview_expired']];
                    }
                    return ['status' => 202, 'body' => ['job' => $store->job($store->queueJob('restore', ['backup_id' => $id]))]];
                });
                if ($queued['status'] === 202) {
                    RestoreHelper::start($config);
                }
                return $queued;
            case 'kept-discard':
                if (!RestoreHelper::ready($config)) {
                    return ['status' => 503, 'body' => ['error' => 'helper_missing']];
                }
                if (!in_array($path['database'], self::keptDatabases(), true)) {
                    return ['status' => 404, 'body' => ['error' => 'not_found']];
                }
                $database = $path['database'];
                $queued = $store->withJobLock(static function () use ($store, $database): array {
                    if (self::activeJob($store) !== null) {
                        return ['status' => 409, 'body' => ['error' => 'job_running']];
                    }
                    return ['status' => 202, 'body' => ['job' => $store->job($store->queueJob('discard', ['database' => $database]))]];
                });
                if ($queued['status'] === 202) {
                    RestoreHelper::start($config);
                }
                return $queued;
            case 'reset-preview':
                Database::boot();
                $preview = (new DatabaseReset(Database::getEntityManager()->getConnection()))->preview($command['include_logs']);
                return ['status' => 200, 'body' => $preview + [
                    'include_logs' => $command['include_logs'],
                    'kept' => self::RESET_KEPT,
                    'preview_token' => $store->createResetToken($command['include_logs']),
                    'expires_in' => BackupStore::CONFIRM_TOKEN_SECONDS,
                ]];
            case 'reset':
                return self::reset($config, $store, $command['preview_token']);
            case 'job-cancel':
                return $store->cancelJob($path['job_id'])
                    ? ['status' => 200, 'body' => ['cancelled' => true]]
                    : ['status' => 409, 'body' => ['error' => 'job_started']];
            case 'upload-cancel':
                $store->discardUpload($path['upload_id']);
                return ['status' => 200, 'body' => ['cancelled' => true]];
        }

        return ['status' => 404, 'body' => ['error' => 'not_found']];
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function collection(array $config, BackupStore $store): array
    {
        $readiness = $store->readiness();
        Database::boot();
        $current = Database::getEntityManager()->getConnection()->fetchOne(
            'SELECT max(version) FROM public.doctrine_migration_versions'
        );
        $max = (int) ($config['database_backup_upload_max_bytes'] ?? BackupStore::DEFAULT_UPLOAD_MAX_BYTES);

        return ['status' => 200, 'body' => [
            'ready' => $readiness['ready'],
            'reason' => $readiness['reason'],
            'directory' => $store->directory(),
            'schema_version' => is_string($current) ? $current : '',
            'list_limit' => BackupStore::LIST_LIMIT,
            'keep_scheduled' => max(1, (int) ($config['database_backup_keep_scheduled'] ?? 7)),
            'upload_max_bytes' => $max > 0 ? $max : BackupStore::DEFAULT_UPLOAD_MAX_BYTES,
            'backups' => $readiness['reason'] === 'missing' ? [] : $store->list(),
            'restore_ready' => RestoreHelper::ready($config),
            'kept_databases' => self::keptDatabases(),
            'jobs' => $readiness['reason'] === 'missing' ? [] : $store->recentJobs(5),
        ]];
    }

    /**
     * Reads one backup's manifest and says what restoring it would do, then issues the confirmation token.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function restorePreview(array $config, BackupStore $store, string $id): array
    {
        $manifest = $store->manifest($id);
        if ($manifest === null) {
            return ['status' => 404, 'body' => ['error' => 'not_found']];
        }
        $versions = ReleaseDatabase::versions();
        $later = count($versions) - $manifest['migration_count'];
        $relation = $later === 0 ? 'same' : 'older';
        if (!ReleaseDatabase::supportsBackup($manifest['migration_count'], $manifest['schema_version'])) {
            $relation = 'unsupported';
        }
        $body = [
            'backup' => self::summary($store, $manifest),
            'schema' => $relation,
            'migrations_to_apply' => $relation === 'older' ? $later : 0,
            'restore_ready' => RestoreHelper::ready($config),
        ];
        if ($relation !== 'unsupported' && $body['restore_ready']) {
            $body['preview_token'] = $store->createToken($id, 'restore');
            $body['expires_in'] = BackupStore::CONFIRM_TOKEN_SECONDS;
        }

        return ['status' => 200, 'body' => $body];
    }

    /**
     * The previous databases kept after restores, by name.
     *
     * @return list<string>
     */
    private static function keptDatabases(): array
    {
        Database::boot();
        $names = Database::getEntityManager()->getConnection()->fetchFirstColumn(
            "SELECT datname FROM pg_database WHERE datname ~ ('^' || current_database() || '_rp_[0-9a-f]{12}$') ORDER BY datname"
        );

        return array_values(array_filter($names, 'is_string'));
    }

    /**
     * The job the helper has not finished, if any.
     *
     * @return array<string, mixed>|null
     */
    private static function activeJob(BackupStore $store): ?array
    {
        foreach ($store->recentJobs(20) as $job) {
            if ($job['state'] === 'pending' || $job['state'] === 'running') {
                return $job;
            }
        }

        return null;
    }

    private static function summary(BackupStore $store, array $manifest): array
    {
        return ['id' => $manifest['id'], 'readable' => true, 'protected' => $store->isProtected($manifest['id'])]
            + BackupManifest::publicFields($manifest);
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function uploadRefusal(InvalidArgumentException $exception): array
    {
        $message = $exception->getMessage();
        if ($message === 'unknown_upload') {
            return ['status' => 404, 'body' => ['error' => 'unknown_upload']];
        }
        if (str_starts_with($message, 'offset_mismatch:')) {
            return ['status' => 409, 'body' => ['error' => 'offset_mismatch', 'received' => (int) substr($message, 16)]];
        }

        return ['status' => 422, 'body' => ['error' => 'rejected', 'reason' => $message]];
    }

    private static function createBody(array $fields): array
    {
        $names = array_keys($fields);
        sort($names);
        if ($names !== ['include_request_logs', 'label']) {
            throw new InvalidArgumentException('The request must have exactly label and include_request_logs.');
        }
        if (!is_bool($fields['include_request_logs'])) {
            throw new InvalidArgumentException('include_request_logs must be true or false.');
        }

        return ['label' => BackupManifest::label($fields['label']), 'include_request_logs' => $fields['include_request_logs']];
    }

    private static function deleteBody(array $fields, string $id): array
    {
        if (array_keys($fields) !== ['confirm'] || $fields['confirm'] !== $id) {
            throw new InvalidArgumentException('A delete must confirm the exact backup ID.');
        }

        return [];
    }

    private static function chunkBody(array $fields): array
    {
        $names = array_keys($fields);
        sort($names);
        if ($names !== ['data', 'offset'] || !is_int($fields['offset']) || $fields['offset'] < 0 || !is_string($fields['data'])) {
            throw new InvalidArgumentException('A chunk must have exactly offset and data.');
        }
        $data = base64_decode($fields['data'], true);
        if ($data === false || $data === '' || strlen($data) > self::CHUNK_BYTES) {
            throw new InvalidArgumentException('A chunk must be base64 data of at most ' . self::CHUNK_BYTES . ' bytes.');
        }

        return ['offset' => $fields['offset'], 'data' => $data];
    }

    /**
     * Makes a verified manual backup before another destructive change, such as deleting a save.
     *
     * Answers null with the backup's id when it was made, or a refusal the caller sends as is: 503 not_ready when the
     * backup folder is missing or not writable, and 409 job_running or busy while a restore job or another backup runs.
     * The caller must delete nothing unless the id comes back.
     *
     * @param array<string, mixed> $config The application settings (config/config.inc.php).
     * @return array{id: ?string, refusal: ?array{status: int, body: array<string, mixed>}}
     */
    public static function safetyBackup(array $config, string $label): array
    {
        $store = BackupStore::fromConfig($config);
        if (!$store->readiness()['ready']) {
            return ['id' => null, 'refusal' => ['status' => 503, 'body' => ['error' => 'not_ready']]];
        }
        if (self::activeJob($store) !== null) {
            return ['id' => null, 'refusal' => ['status' => 409, 'body' => ['error' => 'job_running']]];
        }
        Database::boot();
        try {
            $manifest = (new BackupRunner($config, $store))->run('manual', $label, false);
        } catch (BackupBusy) {
            return ['id' => null, 'refusal' => ['status' => 409, 'body' => ['error' => 'busy']]];
        }

        return ['id' => (string) $manifest['id'], 'refusal' => null];
    }

    /** What a factory reset keeps, shown in the preview. */
    private const RESET_KEPT = [
        'Settings, profiles and presets', 'LLM, TTS, STT and ITT connectors and API key references', 'Registered NPCs and their biographies',
        'Character Creator recipes', 'Oghma articles and custom knowledge', 'The location catalog, item descriptions and actions', 'Prompts and plugins',
        'Backups on this server',
    ];

    /**
     * Makes the verified pre-reset backup, then clears the game data. Nothing is deleted when the backup fails.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function reset(array $config, BackupStore $store, string $token): array
    {
        if (self::activeJob($store) !== null) {
            return ['status' => 409, 'body' => ['error' => 'job_running']];
        }
        $includeLogs = $store->consumeResetToken($token);
        if ($includeLogs === null) {
            return ['status' => 409, 'body' => ['error' => 'preview_expired']];
        }
        Database::boot();
        try {
            $safety = (new BackupRunner($config, $store))->run('pre-reset', 'Before resetting game data', true);
        } catch (BackupBusy) {
            return ['status' => 409, 'body' => ['error' => 'busy']];
        }
        $store->prune('pre-reset', max(1, (int) ($config['database_backup_keep_safety'] ?? 5)));
        $deleted = (new DatabaseReset(Database::getEntityManager()->getConnection()))->reset($includeLogs);
        // As after a single save delete, plugins remove their own rows of each deleted playthrough.
        $deletedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM);
        foreach ($deleted['playthrough_ids'] as $playthroughId) {
            PluginHost::shared()->defer(Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent($playthroughId, $deletedAt));
        }
        unset($deleted['playthrough_ids']);

        return ['status' => 200, 'body' => $deleted + [
            'safety_backup_id' => $safety['id'],
            'include_logs' => $includeLogs,
            'message' => 'Game data cleared: ' . $deleted['total'] . ' rows deleted. The safety backup made just before it, in Database, can restore it.',
        ]];
    }

    private static function resetBody(array $fields): array
    {
        $names = array_keys($fields);
        sort($names);
        if ($names !== ['confirm', 'preview_token'] || !is_string($fields['preview_token'])
            || preg_match(self::TOKEN, $fields['preview_token']) !== 1) {
            throw new InvalidArgumentException('A reset must have exactly preview_token and confirm.');
        }
        if ($fields['confirm'] !== 'RESET') {
            throw new InvalidArgumentException('Type RESET to confirm Reset Game Data.');
        }

        return ['preview_token' => $fields['preview_token']];
    }

    private static function restoreBody(array $fields): array
    {
        $names = array_keys($fields);
        sort($names);
        if ($names !== ['confirm', 'preview_token'] || !is_string($fields['preview_token'])
            || preg_match(self::TOKEN, $fields['preview_token']) !== 1) {
            throw new InvalidArgumentException('A restore must have exactly preview_token and confirm.');
        }
        if ($fields['confirm'] !== self::RESTORE_WORD) {
            throw new InvalidArgumentException('Type ' . self::RESTORE_WORD . ' to confirm the restore.');
        }

        return ['preview_token' => $fields['preview_token']];
    }

    /**
     * Runs one maintenance request as the application role.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function maintenance(string $action, array $command): array
    {
        Database::boot();
        $maintenance = new DatabaseMaintenance(Database::getEntityManager()->getConnection());
        if ($action === 'check') {
            return ['status' => 200, 'body' => ['report' => $maintenance->check()]];
        }
        $result = $maintenance->run($action, $command['schemas'] ?? []);
        if ($result === null) {
            return ['status' => 409, 'body' => ['error' => 'maintenance_running']];
        }

        return ['status' => 200, 'body' => ['result' => $result]];
    }

    private static function maintenanceBody(array $fields, string $action): array
    {
        if ($action !== 'drop_test_schemas') {
            return self::emptyBody($fields);
        }
        $names = array_keys($fields);
        sort($names);
        if ($names !== ['confirm', 'schemas'] || $fields['confirm'] !== 'DROP' || !is_array($fields['schemas'])
            || $fields['schemas'] === [] || count($fields['schemas']) > 200) {
            throw new InvalidArgumentException('A schema cleanup must list the schemas and confirm with DROP.');
        }
        foreach ($fields['schemas'] as $schema) {
            if (!is_string($schema) || preg_match(DatabaseMaintenance::TEST_SCHEMA, $schema) !== 1) {
                throw new InvalidArgumentException('Only leftover chim_test_ schemas can be dropped.');
            }
        }

        return ['schemas' => array_values(array_unique($fields['schemas']))];
    }

    private static function confirmBody(array $fields, string $expected, string $message): array
    {
        if (array_keys($fields) !== ['confirm'] || $fields['confirm'] !== $expected) {
            throw new InvalidArgumentException($message);
        }

        return [];
    }

    private static function emptyBody(array $fields): array
    {
        if ($fields !== []) {
            throw new InvalidArgumentException('This request takes an empty JSON object.');
        }

        return [];
    }

    private static function onlyField(array $fields, string $name, callable $valid, string $message): mixed
    {
        if (array_keys($fields) !== [$name] || !$valid($fields[$name])) {
            throw new InvalidArgumentException($message);
        }

        return $fields[$name];
    }
}
