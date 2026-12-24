<?php

/**
 * Installs plugins from the game mod: the sync request, the file upload and the install request (sync protocol 1).
 *
 * chim.dll lists the plugin folders the game has, each with the hash of
 * its file list. sync() decides each plugin's state and names the folders
 * chim needs (full sync: a mod plugin missing from the list is switched
 * off). For each needed folder the game sends its file list, then the files
 * chim lacks in 1 MiB chunks, then asks for the install. Partial uploads
 * live in <store>/.incoming/<id>-<folder hash>/ and finished copies in
 * <store>/<id>/<folder hash>/, outside chim's code tree.
 *
 * The file list is what the game generates: one "<sha256>  <path>" line per
 * file, sorted by path in byte order, LF line ends. Its SHA-256 is the folder
 * hash. Authors do not ship it; on the wire it travels as the reserved path
 * "checksums.sha256" (client/docs/plugins/sync.md in CHIM).
 *
 * Every failure the game must act on is a PluginSyncException carrying
 * the HTTP status and wire error code. The API script holds a database
 * advisory lock around sync(), install() and reportProblem(), so one runs at a time.
 *
 * Problems (PluginProblems): a problem the game found, in the
 * sync request or sent later with reportProblem(), is saved so Server Plugins
 * shows it. A folder refused while another copy stays active is remembered by
 * its folder hash, so later syncs answer the same status instead of asking for
 * the upload again; a changed folder, server API or active copy asks again.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\Entities\System\Plugin;
use Chim\Lib\GameProfile;
use Chim\Managers\PluginManager\Api\PluginApi;
use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

final class PluginSync
{
    public const PROTOCOL = 1;
    public const LIST_PATH = 'checksums.sha256';
    public const MAX_SYNC_BYTES = 65536;
    public const CHUNK_BYTES = 1048576;
    // The game client a sync without "host" comes from: CHIM's chim.dll for Skyrim.
    public const DEFAULT_HOST = 'chim';
    // core_config_setting key holding the "dll" version of the last accepted sync, shown on Home. Not a setting.
    public const REPORTED_DLL_KEY = 'internal.game.plugin_version';

    private const MAX_PLUGINS = 128;
    private const MAX_FILES = 5000;
    private const MAX_FILE_BYTES = 16777216;
    private const MAX_FOLDER_BYTES = 67108864;
    private const MAX_PATH_BYTES = 240;
    private const STALE_UPLOAD_SECONDS = 86400;
    private const HASH_PATTERN = '/^[0-9a-f]{64}$/';
    private const ID_PATTERN = PluginApi::ID_PATTERN;
    private const EMPTY_FILE_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    // The problems the game may report (the codes chim.dll already shows); missing_game_file may name the missing files.
    private const GAME_PROBLEMS = ['bad_manifest', 'bad_layout', 'too_large', 'missing_game_file', 'upload_failed'];
    // Refusals that depend on other plugins, not on the folder itself; those are asked for again every sync.
    private const NOT_REMEMBERED = ['missing_plugin', 'conflict'];

    /**
     * Keeps the manager that installs copies and the plugins folder of bundled plugins.
     */
    public function __construct(private readonly PluginManager $manager)
    {
    }

    /**
     * Answers a sync request: the state of every listed plugin, the folders chim needs, and the enabled settings
     * without their secrets.
     *
     * @param array<string, mixed> $request The decoded "plugins.sync" body.
     * @return array<string, mixed> The "plugins.synced" answer.
     * @throws PluginSyncException When the request breaks the protocol (400).
     */
    public function sync(array $request): array
    {
        $listed = self::readSyncRequest($request);
        $now = self::now();
        $this->sweepIncoming();
        $rows = [];
        foreach (Plugin::findAll() as $row) {
            $rows[$row->getId()] = $row;
        }
        $problems = $this->manager->problems();
        $saved = $problems->all();
        // Full sync: the problems of folders the game no longer lists go with them.
        $forget = array_values(array_diff(array_keys($saved), array_keys($listed)));

        $need = [];
        $status = [];
        foreach ($listed as $id => $entry) {
            $row = $rows[$id] ?? null;
            if ($row !== null) {
                Plugin::markSeen($id, $now);
            }
            if ($entry['error'] !== null || $entry['missing'] !== []) {
                // The game found a problem; a running copy keeps running.
                $state = $entry['missing'] !== [] ? 'missing_game_file' : 'failed';
                $reason = $entry['missing'] !== [] ? 'missing_game_file' : $entry['error'];
                $message = $entry['missing'] !== [] ? 'Needs ' . implode(', ', $entry['missing']) . '.' : '';
                $status[$id] = PluginStatus::make($state, $entry['version'], PluginManager::SOURCE_MOD, $reason, $message);
                // Saved so Server Plugins shows it, even for a plugin that was never installed.
                $problems->save($id, PluginProblems::FROM_GAME, '', $status[$id]);
                continue;
            }
            $refused = $saved[$id] ?? null;
            if ($refused !== null && !self::isStillRefused($refused, $entry['folder_hash'], $row)) {
                // The game listed the folder without its problem, or the folder, server API or active copy changed.
                $forget[] = $id;
                $refused = null;
            }
            if ($row !== null && in_array($row->getSource(), PluginManager::LINKED_SOURCES, true)) {
                // A folder linked in dev mode or an assistant draft runs instead of the game's copy.
                $status[$id] = PluginStatus::of($row);
                continue;
            }
            if ($row !== null && $row->getSource() === PluginManager::SOURCE_MOD && $row->getFolderHash() === $entry['folder_hash']) {
                // The active copy is the game's copy: no upload, and back on if it was only absent.
                $status[$id] = $this->manager->resume($id);
                continue;
            }
            if ($row !== null && $row->getSource() !== PluginManager::SOURCE_MOD && $row->getState() !== PluginState::Missing->value
                && version_compare($entry['version'], $row->getVersion()) < 0) {
                // A newer bundled copy wins over the mod copy; on a tie the mod copy wins.
                $status[$id] = PluginStatus::of($row);
                continue;
            }
            if ($refused !== null) {
                // Refused before and unchanged since: the same answer, without another upload.
                $status[$id] = $refused['status'];
                continue;
            }

            $need[] = $id;
            $this->openUpload($id, $entry['folder_hash']);
            // While an upgrade waits, the old copy keeps running; the game sees the new one as pending.
            $status[$id] = PluginStatus::make('pending', $entry['version'], PluginManager::SOURCE_MOD, 'upload_needed');
        }

        $problems->forget($forget);

        // Full sync: a mod plugin the game no longer has is switched off; its data stays.
        foreach ($rows as $id => $row) {
            if (!isset($listed[$id]) && $row->getSource() === PluginManager::SOURCE_MOD) {
                $this->manager->markAbsent($id);
            }
        }

        $settings = [];
        $removed = [];
        foreach (Plugin::findAll() as $row) {
            $id = $row->getId();
            $enabled = $row->getState() === PluginState::Enabled->value;
            // Mod plugins switched off because the game no longer has them, so the game can send
            // CHIM_PluginRemoved once per id and time; their data stays until the user deletes it.
            if ($row->getSource() === PluginManager::SOURCE_MOD && $row->getState() === PluginState::Disabled->value
                && $row->getStateReason() === 'absent') {
                $removed[] = ['id' => $id, 'version' => $row->getVersion(), 'since' => $row->getUpdatedAt()->format(DATE_ATOM)];
            }
            if (!isset($status[$id]) && $enabled && $row->getSource() !== PluginManager::SOURCE_MOD) {
                $status[$id] = PluginStatus::of($row);
            }
            if ($enabled) {
                // "Secret" settings never reach the game.
                $settings[$id] = (object) $this->manager->publicSettingsOf($id);
            }
        }

        return [
            'type' => 'plugins.synced',
            'sync' => self::PROTOCOL,
            'need' => $need,
            'status' => (object) $status,
            'settings' => (object) $settings,
            'removed' => $removed,
            'plugin_api' => PluginApi::VERSION,
        ];
    }

    /**
     * Receives the file list or one chunk of one file of a needed folder.
     *
     * The file list comes first, at offset 0 in one request: chim checks it
     * against the folder hash, copies the files the active copy already has
     * with the same hash, and answers with the files still needed. A file
     * chunk must start where the received part ends; a file is complete when
     * its content has the listed hash.
     *
     * @return array<string, mixed>
     * @throws PluginSyncException With the wire error the game acts on.
     */
    public function upload(string $id, string $folderHash, string $path, int $offset, string $body): array
    {
        $incoming = $this->incomingFolder($id, $folderHash);
        if (!is_dir($incoming)) {
            throw new PluginSyncException(404, 'not_requested', "The last sync did not ask for {$id} {$folderHash}.");
        }
        @touch($incoming);
        if ($path === self::LIST_PATH) {
            return $this->receiveList($id, $folderHash, $incoming, $offset, $body);
        }

        $files = $this->readStoredList($incoming);
        if (!isset($files[$path])) {
            throw new PluginSyncException(404, 'not_requested', "\"{$path}\" is not in the file list.");
        }
        $target = $incoming . '/files/' . $path;
        if (is_file($target) && hash_file('sha256', $target) === $files[$path]) {
            return ['type' => 'plugins.upload', 'path' => $path, 'received' => filesize($target), 'complete' => true];
        }
        $received = is_file($target) ? (int) filesize($target) : 0;
        if ($offset !== $received) {
            throw new PluginSyncException(409, 'offset_mismatch', "Expected offset {$received}.", $received);
        }
        if ($body === '' || strlen($body) > self::CHUNK_BYTES) {
            throw new PluginSyncException(413, 'too_large', 'A chunk holds 1 to ' . self::CHUNK_BYTES . ' bytes.', $received);
        }
        if ($received + strlen($body) > self::MAX_FILE_BYTES) {
            throw new PluginSyncException(413, 'too_large', 'A file may hold at most 16 MiB.', $received);
        }

        if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0775, true) && !is_dir(dirname($target))) {
            throw new PluginSyncException(500, 'store_unwritable', 'Cannot write to the plugin store.');
        }
        if (file_put_contents($target, $body, FILE_APPEND | LOCK_EX) === false) {
            throw new PluginSyncException(500, 'store_unwritable', 'Cannot write to the plugin store.');
        }
        $received += strlen($body);
        clearstatcache(true, $target);
        if (hash_file('sha256', $target) === $files[$path]) {
            return ['type' => 'plugins.upload', 'path' => $path, 'received' => $received, 'complete' => true];
        }
        if (strlen($body) < self::CHUNK_BYTES) {
            // A short chunk is the last one, so the file is whole and wrong.
            @unlink($target);
            throw new PluginSyncException(422, 'hash_mismatch', "\"{$path}\" does not match its hash; send it again from 0.", 0);
        }

        return ['type' => 'plugins.upload', 'path' => $path, 'received' => $received, 'complete' => false];
    }

    /**
     * Installs an uploaded folder: checks every file, moves the copy into the store and switches the plugin to it.
     *
     * @return array<string, mixed> The "plugins.installed" answer; a refused install is still a 200 answer.
     * @throws PluginSyncException When the folder was not requested or is not complete.
     */
    public function install(string $id, string $folderHash): array
    {
        $incoming = $this->incomingFolder($id, $folderHash);
        if (!is_dir($incoming)) {
            throw new PluginSyncException(404, 'not_requested', "The last sync did not ask for {$id} {$folderHash}.");
        }
        $files = $this->readStoredList($incoming);
        $missing = [];
        foreach ($files as $path => $hash) {
            $file = $incoming . '/files/' . $path;
            if ($hash === self::EMPTY_FILE_HASH && !is_file($file)) {
                $this->writeFile($file, '');
            }
            if (!is_file($file) || hash_file('sha256', $file) !== $hash) {
                $missing[] = $path;
            }
        }
        if ($missing !== []) {
            throw new PluginSyncException(409, 'files_incomplete', 'Still needed: ' . implode(', ', array_slice($missing, 0, 5)) . '.');
        }

        $copy = $this->manager->storeDirectory() . '/' . $id . '/' . $folderHash;
        PluginManager::removeTree($copy);
        if (!is_dir(dirname($copy)) && !@mkdir(dirname($copy), 0775, true) && !is_dir(dirname($copy))) {
            throw new PluginSyncException(500, 'store_unwritable', 'Cannot write to the plugin store.');
        }
        if (!@rename($incoming . '/files', $copy)) {
            throw new PluginSyncException(500, 'store_unwritable', 'Cannot move the copy into the plugin store.');
        }
        PluginManager::removeTree($incoming);

        try {
            $status = $this->manager->installCopy($id, $copy, PluginManager::SOURCE_MOD, $folderHash);
        } catch (Throwable $exception) {
            $status = PluginStatus::make('failed', '0.0.0', PluginManager::SOURCE_MOD, 'install_failed', $exception->getMessage());
        }
        $row = Plugin::find($id);
        if (in_array($status['state'], ['failed', 'incompatible'], true) && $row?->getStorePath() !== $copy) {
            // The refused copy is not active, so it goes; its folder hash is remembered so the next sync does not ask again.
            PluginManager::removeTree($copy);
            if (!in_array($status['reason'], self::NOT_REMEMBERED, true)) {
                $this->manager->problems()->save($id, PluginProblems::FROM_SERVER, $folderHash, $status, self::activeCopyKey($row));
            }
        }

        return ['type' => 'plugins.installed', 'id' => $id, 'status' => $status];
    }

    /**
     * Saves a problem the game found with one plugin folder after the sync, such as a failed upload.
     *
     * Problems found while scanning travel in the sync request and are saved
     * there; this covers the rest. The problem shows on Server Plugins until
     * the game lists the folder without it, the plugin installs, or the mod
     * is gone from the next sync.
     *
     * @param array<string, mixed> $request The decoded "plugins.problem" body.
     * @return array<string, mixed> The "plugins.problem_saved" answer with the status saved.
     * @throws PluginSyncException When the request breaks the protocol (400).
     */
    public function reportProblem(array $request): array
    {
        $refuse = static fn (string $message) => new PluginSyncException(400, 'bad_request', $message);
        if (($request['type'] ?? null) !== 'plugins.problem' || ($request['sync'] ?? null) !== self::PROTOCOL) {
            throw $refuse('Expected type "plugins.problem" and sync ' . self::PROTOCOL . '.');
        }
        $id = $request['id'] ?? null;
        if (!is_string($id) || strlen($id) > 64 || preg_match(self::ID_PATTERN, $id) !== 1) {
            throw $refuse('"id" must be a plugin id.');
        }
        $reason = $request['reason'] ?? null;
        if (!is_string($reason) || !in_array($reason, self::GAME_PROBLEMS, true)) {
            throw $refuse('"reason" must be one of ' . implode(', ', self::GAME_PROBLEMS) . '.');
        }
        $version = $request['version'] ?? '';
        if (!is_string($version) || strlen($version) > 64 || ($version !== '' && !VersionConstraint::isValidVersion($version))) {
            throw $refuse('"version" must be a SemVer version or "".');
        }
        $hash = $request['folder_hash'] ?? '';
        if (!is_string($hash) || ($hash !== '' && preg_match(self::HASH_PATTERN, $hash) !== 1)) {
            throw $refuse('"folder_hash" must be 64 lowercase hex digits or "".');
        }
        $message = $request['message'] ?? '';
        $missing = $request['missing'] ?? [];
        if (!is_string($message) || !is_array($missing) || !array_is_list($missing)
            || array_filter($missing, static fn ($name): bool => !is_string($name)) !== []) {
            throw $refuse('"message" must be text and "missing" a list of names.');
        }
        if ($message === '' && $missing !== []) {
            $message = 'Needs ' . implode(', ', array_slice($missing, 0, 48)) . '.';
        }

        $state = $reason === 'missing_game_file' ? 'missing_game_file' : 'failed';
        $status = PluginStatus::make($state, $version, PluginManager::SOURCE_MOD, $reason, $message);
        $this->manager->problems()->save($id, PluginProblems::FROM_GAME, $hash, $status);

        return ['type' => 'plugins.problem_saved', 'id' => $id, 'status' => $status];
    }

    /**
     * Builds the file list of a folder exactly as the game does, and its folder hash.
     *
     * Skips any path with a segment that starts with "." and a top-level
     * checksums.sha256. Used by "bin/plugins.php pack" and the tests.
     *
     * @return array{list: string, folder_hash: string, files: int, size: int}
     */
    public static function describeFolder(string $directory): array
    {
        $root = rtrim(str_replace('\\', '/', $directory), '/');
        $hashes = [];
        $size = 0;
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
            if (!$file->isFile() || $path === self::LIST_PATH || preg_match('#(^|/)\.#', $path) === 1) {
                continue;
            }
            $hashes[$path] = (string) hash_file('sha256', $file->getPathname());
            $size += $file->getSize();
        }
        ksort($hashes, SORT_STRING);
        $list = '';
        foreach ($hashes as $path => $hash) {
            $list .= "{$hash}  {$path}\n";
        }

        return ['list' => $list, 'folder_hash' => hash('sha256', $list), 'files' => count($hashes), 'size' => $size];
    }

    /**
     * Checks the file list against the folder hash, stores it, copies what the active copy has, and names the rest.
     *
     * @return array<string, mixed>
     * @throws PluginSyncException When the list is refused.
     */
    private function receiveList(string $id, string $folderHash, string $incoming, int $offset, string $body): array
    {
        if ($offset !== 0) {
            throw new PluginSyncException(409, 'offset_mismatch', 'The file list is sent whole, from offset 0.', 0);
        }
        if (hash('sha256', $body) !== $folderHash) {
            throw new PluginSyncException(422, 'hash_mismatch', 'The file list does not hash to the folder hash.', 0);
        }
        $files = self::parseList($body);
        $this->writeFile($incoming . '/' . self::LIST_PATH, $body);

        // Files the active copy already holds with the same hash are copied, not sent again.
        $active = Plugin::find($id)?->getStorePath();
        $needFiles = [];
        foreach ($files as $path => $hash) {
            $target = $incoming . '/files/' . $path;
            if (is_file($target) && hash_file('sha256', $target) === $hash) {
                continue;
            }
            $source = $active === null ? null : $active . '/' . $path;
            if ($hash === self::EMPTY_FILE_HASH) {
                $this->writeFile($target, '');
            } elseif ($source !== null && is_file($source) && hash_file('sha256', $source) === $hash) {
                $this->writeFile($target, (string) file_get_contents($source));
            } else {
                @unlink($target);
                $needFiles[] = $path;
            }
        }

        return ['type' => 'plugins.upload', 'id' => $id, 'folder_hash' => $folderHash, 'need_files' => $needFiles];
    }

    /**
     * Parses and checks a file list: valid hashes and paths, byte order, no duplicates, within the limits.
     *
     * @return array<string, string> Path => SHA-256.
     * @throws PluginSyncException When the list breaks a rule (bad_layout or too_large).
     */
    private static function parseList(string $list): array
    {
        if ($list === '' || !str_ends_with($list, "\n") || str_contains($list, "\r")) {
            throw new PluginSyncException(400, 'bad_layout', 'The file list must be LF-terminated lines.');
        }
        $files = [];
        $lowerPaths = [];
        $previous = null;
        foreach (explode("\n", substr($list, 0, -1)) as $line) {
            if (preg_match('/^([0-9a-f]{64})  (.+)$/', $line, $match) !== 1) {
                throw new PluginSyncException(400, 'bad_layout', 'Each line is "<sha256>  <path>".');
            }
            $path = $match[2];
            $segments = explode('/', $path);
            $badSegment = array_filter($segments, static fn (string $segment): bool => $segment === '' || $segment === '..' || $segment[0] === '.');
            if (strlen($path) > self::MAX_PATH_BYTES || $badSegment !== [] || $path === self::LIST_PATH
                || preg_match('/[\x00-\x1f\x7f\\\\:]/', $path) === 1 || !mb_check_encoding($path, 'UTF-8')) {
                throw new PluginSyncException(400, 'bad_layout', "Bad path \"{$path}\".");
            }
            if ($previous !== null && strcmp($previous, $path) >= 0) {
                throw new PluginSyncException(400, 'bad_layout', 'Paths must be unique and sorted in byte order.');
            }
            $lower = strtolower($path);
            if (isset($lowerPaths[$lower])) {
                throw new PluginSyncException(400, 'bad_layout', "\"{$path}\" differs from another path only in case.");
            }
            $lowerPaths[$lower] = true;
            $files[$path] = $match[1];
            $previous = $path;
        }
        if (count($files) > self::MAX_FILES) {
            throw new PluginSyncException(413, 'too_large', 'A plugin may hold at most ' . self::MAX_FILES . ' files.');
        }
        if (!isset($files[ManifestReader::FILE_NAME])) {
            throw new PluginSyncException(400, 'bad_manifest', 'The file list has no plugin.json.');
        }

        return $files;
    }

    /**
     * Checks a sync request and returns its plugins by id.
     *
     * @param array<string, mixed> $request
     * @return array<string, array{version: string, folder_hash: string, size: int, missing: list<string>, error: string|null}>
     * @throws PluginSyncException When it breaks the protocol.
     */
    private static function readSyncRequest(array $request): array
    {
        $refuse = static fn (string $message) => new PluginSyncException(400, 'bad_request', $message);
        if (($request['type'] ?? null) !== 'plugins.sync' || ($request['sync'] ?? null) !== self::PROTOCOL) {
            throw $refuse('Expected type "plugins.sync" and sync ' . self::PROTOCOL . '.');
        }
        if (!is_string($request['dll'] ?? null) || strlen($request['dll']) > 64) {
            throw $refuse('"dll" must be the plugin version, at most 64 characters.');
        }
        if (isset($request['profile_name']) && !is_string($request['profile_name'])) {
            throw $refuse('"profile_name" must be text.');
        }
        // The game and the game client ("host") that sync; a game client from before these fields is Skyrim's chim.
        $game = $request['game'] ?? GameProfile::DEFAULT_GAME;
        $host = $request['host'] ?? self::DEFAULT_HOST;
        if (!is_string($game) || !in_array($game, GameProfile::KNOWN_GAMES, true)) {
            throw $refuse('"game" must be one of ' . implode(', ', GameProfile::KNOWN_GAMES) . '.');
        }
        if (!is_string($host) || preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $host) !== 1) {
            throw $refuse('"host" must be a short lowercase game client id, such as "' . self::DEFAULT_HOST . '".');
        }
        $served = GameProfile::current();
        if ($game !== $served->key()) {
            throw new PluginSyncException(409, 'wrong_game', "This chim serves {$served->name()} ({$served->key()}); the game that "
                . "connected is {$game}. Point that game at a chim set up for it.");
        }
        $plugins = $request['plugins'] ?? null;
        if (!is_array($plugins) || !array_is_list($plugins) || count($plugins) > self::MAX_PLUGINS) {
            throw $refuse('"plugins" must be a list of at most ' . self::MAX_PLUGINS . ' entries.');
        }

        $listed = [];
        foreach ($plugins as $entry) {
            $id = is_array($entry) ? ($entry['id'] ?? null) : null;
            if (!is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1 || strlen($id) > 64 || isset($listed[$id])) {
                throw $refuse('Every entry needs a unique plugin "id".');
            }
            $error = $entry['error'] ?? null;
            $missing = $entry['missing'] ?? [];
            $hash = $entry['folder_hash'] ?? '';
            $version = $entry['version'] ?? '';
            if (!is_string($version) || strlen($version) > 64 || ($version !== '' && !VersionConstraint::isValidVersion($version))) {
                throw $refuse("\"{$id}\": \"version\" must be a SemVer version or \"\".");
            }
            if ($error !== null && (!is_string($error) || preg_match('/^[a-z_]{1,40}$/', $error) !== 1)) {
                throw $refuse("\"{$id}\": \"error\" must be null or a reason code.");
            }
            if (!is_array($missing) || !array_is_list($missing) || array_filter($missing, static fn ($name): bool => !is_string($name)) !== []) {
                throw $refuse("\"{$id}\": \"missing\" must be a list of names.");
            }
            if ($error === null && (!is_string($hash) || preg_match(self::HASH_PATTERN, $hash) !== 1 || $version === '')) {
                throw $refuse("\"{$id}\": \"folder_hash\" must be 64 lowercase hex digits and \"version\" set.");
            }
            $size = $entry['size'] ?? 0;
            if ($error === null && (!is_int($size) || $size > self::MAX_FOLDER_BYTES)) {
                // Over the folder limit is the game's too_large; chim reports it the same way.
                $error = 'too_large';
            }
            $listed[$id] = [
                'version' => $version,
                'folder_hash' => is_string($hash) ? $hash : '',
                'size' => is_int($size) ? $size : 0,
                'missing' => array_slice($missing, 0, 48),
                'error' => $error,
            ];
        }

        return $listed;
    }

    /**
     * Tells whether a remembered refusal still answers for the listed folder: same folder, server API and active copy.
     *
     * @param array<string, mixed> $problem A saved PluginProblems record.
     */
    private static function isStillRefused(array $problem, string $folderHash, ?Plugin $row): bool
    {
        return ($problem['from'] ?? null) === PluginProblems::FROM_SERVER
            && ($problem['folder_hash'] ?? null) === $folderHash
            && ($problem['against'] ?? null) === self::activeCopyKey($row)
            && is_array($problem['status'] ?? null);
    }

    /**
     * Names what a refusal was decided against: the server's plugin API and the active copy, if any.
     */
    private static function activeCopyKey(?Plugin $row): string
    {
        $copy = $row === null ? 'none' : $row->getVersion() . '@' . ($row->getFolderHash() ?? $row->getSource());

        return PluginApi::VERSION . '|' . $copy;
    }

    /**
     * Prepares the folder that receives one needed copy, so its uploads are accepted.
     */
    private function openUpload(string $id, string $folderHash): void
    {
        $incoming = $this->incomingFolder($id, $folderHash);
        if (!is_dir($incoming) && !@mkdir($incoming, 0775, true) && !is_dir($incoming)) {
            throw new PluginSyncException(500, 'store_unwritable', 'Cannot write to the plugin store ' . $this->manager->storeDirectory() . '.');
        }
        @touch($incoming);
    }

    /**
     * Deletes partial uploads nobody touched for a day.
     */
    private function sweepIncoming(): void
    {
        foreach (glob($this->manager->storeDirectory() . '/.incoming/*', GLOB_ONLYDIR) ?: [] as $folder) {
            if (time() - (int) filemtime($folder) > self::STALE_UPLOAD_SECONDS) {
                PluginManager::removeTree($folder);
            }
        }
    }

    /**
     * Returns the stored file list of an upload.
     *
     * @return array<string, string> Path => SHA-256.
     * @throws PluginSyncException When the file list has not been sent yet.
     */
    private function readStoredList(string $incoming): array
    {
        $list = @file_get_contents($incoming . '/' . self::LIST_PATH);
        if (!is_string($list)) {
            throw new PluginSyncException(409, 'list_needed', 'Send the file list (path=' . self::LIST_PATH . ') first.', 0);
        }

        return self::parseList($list);
    }

    /**
     * Returns the folder that receives one copy.
     */
    private function incomingFolder(string $id, string $folderHash): string
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1 || preg_match(self::HASH_PATTERN, $folderHash) !== 1) {
            throw new PluginSyncException(404, 'not_requested', 'Unknown plugin id or folder hash.');
        }

        return $this->manager->storeDirectory() . '/.incoming/' . $id . '-' . $folderHash;
    }

    /**
     * Writes a whole file, creating its folders.
     *
     * @throws PluginSyncException When the store cannot be written.
     */
    private function writeFile(string $file, string $content): void
    {
        $folder = dirname($file);
        if ((!is_dir($folder) && !@mkdir($folder, 0775, true) && !is_dir($folder)) || file_put_contents($file, $content) === false) {
            throw new PluginSyncException(500, 'store_unwritable', 'Cannot write to the plugin store.');
        }
    }

    /**
     * Returns the current time in UTC.
     */
    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
