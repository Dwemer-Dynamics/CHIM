<?php

/**
 * Serves /api/v1/plugins: what the configuration UI needs to manage server plugins.
 *
 * Routes ($pluginPath holds the segments after /plugins, already URL-decoded):
 * - GET   /plugins                     describes every installed plugin, plus "problems": what the game
 *                                         reported about plugin mod folders, each {id, version,
 *                                         reason, message, at}.
 *                                         "database_guard" is {guarded, role, message, sql}: whether plugin SQL runs
 *                                         as the limited chim_plugins role (PluginSchemas::status()).
 *                                         "game_problem" is null, or why the configured game is not served.
 * - GET   /plugins?fields=summary      {"plugins": [...]}: a short entry per installed plugin for the in-game Plugins
 *                                         window (PluginManager::summaries()), without README, tables or settings.
 * - POST  /plugins/scan                reads the plugins folder; new plugins are installed disabled.
 * - GET   /plugins/catalog?topic=      lists public GitHub repositories tagged chim4-plugin (topic=chim, the
 *                                         default) or chim-plugin (topic=legacy, CHIM (Legacy) plugins, not compatible with CHIM),
 *                                         each cached for six hours; nothing is downloaded or installed. Each entry
 *                                         has "latest": its newest GitHub release tag, or null.
 * - GET   /plugins/releases            {"releases": {"owner/repo": tag or null}}: the newest GitHub release tag of
 *                                         each installed plugin whose manifest homepage is a GitHub repository.
 * - GET   /plugins/{id}                describes one plugin, with the connectors its connector settings may pick
 *                                         ("connectors": llm, decision, tts, stt and vision).
 * - GET   /plugins/{id}/image          the picture its manifest "image" names, or 404.
 * - GET   /plugins/{id}/logs?severity=&limit=  its newest server log lines, newest first, and its failure record
 *                                         (pluginLogs()).
 * - GET   /plugins/{id}/settings?for=game|web  its settings form (pluginSettingsAnswer()): the plugin, its
 *                                         settings in sections, and the connectors its connector settings may pick.
 *                                         for=game leaves out the settings declared "ingame": false.
 * - PATCH /plugins/{id}/settings?for=  saves a JSON object of name => value, only the keys sent; null resets one to
 *                                         its default (clears a secret). Nothing is saved unless every value passes:
 *                                         400 {"error", "fields": {name: message}}. 200 answers the form as GET does,
 *                                         plus "changed": the settings whose value the save changed.

 * - POST  /plugins/{id}/enable         switches it on.
 * - POST  /plugins/{id}/disable        switches it off.
 * - POST  /plugins/{id}/upgrade        runs a waiting upgrade; it stays disabled.
 * - POST  /plugins/{id}/uninstall      removes a disabled one; body {"delete_data": true} also deletes its data,
 *                                         and {"delete_data": true, "delete_backups": true} also its schema backups.
 *
 * Content-only plugin drafts the assistant builds (PluginDrafts):
 * - GET    /plugins/drafts                lists the drafts.
 * - POST   /plugins/drafts                creates one from {"id", "name", "description"}.
 * - GET    /plugins/drafts/{id}           describes one, with "problems" (every manifest and content problem).
 * - PUT    /plugins/drafts/{id}/files     writes {"path", "content"}: plugin.json or a .json/.md file under assets/.
 * - GET    /plugins/drafts/{id}/check     {"ok", "problems"}, read with ManifestReader like an installed plugin.
 * - POST   /plugins/drafts/{id}/enable    runs it in place (source "studio"), switched on.
 * - POST   /plugins/drafts/{id}/disable   switches it off.
 * - POST   /plugins/drafts/{id}/from-library  copies {"scripts": [saved script names], "triggers": [trigger ids],
 *                                        "include_dependencies"?: true} of the assistant into content.scripts/triggers.
 * - POST   /plugins/drafts/{id}/to-library    saves {"scripts"?: [names], "replace"?: false} of the draft as the
 *                                        assistant's own saved scripts.
 * - GET    /plugins/drafts/{id}/export    a mod-manager ZIP (CHIM/Plugins/<id>/... at its root) as a download.
 * - DELETE /plugins/drafts/{id}           uninstalls it (data kept) and deletes the draft.
 *
 * Every answer describes the plugin as it is afterwards, except scan
 * (one outcome per plugin) and uninstall ({"uninstalled": id}). Like the
 * rest of this local API, there is no authentication.
 *
 * PATCH /plugins/{id}/settings and POST /plugins/scan, /plugins/{id}/enable, /disable and /uninstall come only from
 * a page of this server or the game: SameOriginRequest with X-Chim-Request: plugins, a JSON Content-Type and an
 * Origin (or Referer) equal to the address the request was sent to, from any machine. Otherwise 403
 * {"error": "invalid_origin"}.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\System\Plugin;
use Chim\Lib\GameProfile;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Lib\ServerLogReader;
use Chim\Managers\PluginManager\PluginDrafts;
use Chim\Managers\PluginManager\PluginManager;
use Chim\Managers\PluginManager\PluginSchemas;
use Chim\Managers\PluginManager\PluginState;
use Chim\Managers\PluginManager\PluginSettings;
use Chim\Managers\PluginManager\SettingsInvalidException;

require_once __DIR__ . '/../../vendor/autoload.php';

const PLUGINS_MAX_BODY_BYTES = 65536;
// A draft file is at most 2 MiB; its JSON body escapes some characters, so the body may be larger.
const PLUGINS_DRAFT_MAX_BODY_BYTES = 4194304;
const PLUGINS_ACTIONS = ['enable', 'disable', 'upgrade', 'uninstall'];
// The X-Chim-Request value of the settings, scan, enable, disable and uninstall writes (SameOriginRequest).
const PLUGINS_MARKER = 'plugins';
const PLUGINS_MARKED_ACTIONS = ['enable', 'disable', 'uninstall'];
// Plugin browser lists by ?topic= value => GitHub topic; each has its own cache file, plugin-catalog-<GitHub topic>.json.
const PLUGINS_CATALOG_TOPICS = ['chim' => 'chim4-plugin', 'legacy' => 'chim-plugin'];
const PLUGINS_CATALOG_DIR = __DIR__ . '/../../cache';
const PLUGINS_CATALOG_TTL = 21600;
const PLUGINS_CATALOG_RETRY = 300;

/** @var list<string> $pluginPath */
$pluginMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pluginId = $pluginPath[0] ?? null;
$pluginAction = $pluginPath[1] ?? null;

try {
    Database::boot();
    $manager = PluginManager::createDefault();

    if ($pluginId === null) {
        if (allowsPluginsMethod($pluginMethod, ['GET']) && ($_GET['fields'] ?? null) === 'summary') {
            sendJsonResponse(200, ['plugins' => $manager->summaries()]);
        } elseif ($pluginMethod === 'GET') {
            sendJsonResponse(200, [
                'plugins' => $manager->describeAll(),
                'problems' => $manager->problems()->gameProblems(),
                'database_guard' => PluginSchemas::status(),
                'game_problem' => GameProfile::problem(),
            ]);
        }
    } elseif ($pluginId === 'scan' && $pluginAction === null) {
        if (allowsPluginsMethod($pluginMethod, ['POST']) && !refusesUnmarkedPluginWrite()) {
            sendJsonResponse(200, ['scanned' => (object) $manager->scan()]);
        }
    } elseif ($pluginId === 'catalog' && $pluginAction === null) {
        if (allowsPluginsMethod($pluginMethod, ['GET'])) {
            $topic = $_GET['topic'] ?? 'chim';
            if (!is_string($topic) || !isset(PLUGINS_CATALOG_TOPICS[$topic])) {
                throw new InvalidArgumentException('"topic" must be ' . implode(' or ', array_keys(PLUGINS_CATALOG_TOPICS)) . '.');
            }
            sendJsonResponse(200, pluginsCatalog($topic));
        }
    } elseif ($pluginId === 'releases' && $pluginAction === null) {
        if (allowsPluginsMethod($pluginMethod, ['GET'])) {
            $repos = [];
            foreach ($manager->describeAll() as $item) {
                $homepage = is_string($item['homepage'] ?? null) ? trim($item['homepage']) : '';
                if (preg_match('#^https://github\.com/([A-Za-z0-9_.-]{1,39}/[A-Za-z0-9_.-]{1,100}?)(?:\.git)?/?(?:[?\#].*)?$#i', $homepage, $match) === 1) {
                    $repos[] = $match[1];
                }
            }
            sendJsonResponse(200, ['releases' => (object) pluginsLatestReleases($repos)]);
        }
    } elseif ($pluginId === 'drafts') {
        handlePluginDrafts(new PluginDrafts($manager), $pluginMethod, array_slice($pluginPath, 1));
    } elseif ($pluginAction === 'image' && count($pluginPath) === 2) {
        if (allowsPluginsMethod($pluginMethod, ['GET'])) {
            sendPluginImage($manager, $pluginId);
        }
    } elseif ($pluginAction === 'logs' && count($pluginPath) === 2) {
        if (allowsPluginsMethod($pluginMethod, ['GET'])) {
            header('Cache-Control: no-store');
            sendJsonResponse(200, pluginLogs($pluginId, $_GET));
        }
    } elseif ($pluginAction === null && count($pluginPath) === 1) {
        if (allowsPluginsMethod($pluginMethod, ['GET'])) {
            sendJsonResponse(200, ['plugin' => $manager->describe($pluginId), 'connectors' => pluginConnectorChoices()]);
        }
    } elseif ($pluginAction === 'settings' && count($pluginPath) === 2) {
        if (allowsPluginsMethod($pluginMethod, ['GET', 'PATCH'])) {
            $forGame = pluginsFormTarget($_GET);
            if ($pluginMethod === 'GET') {
                sendJsonResponse(200, pluginSettingsAnswer($manager, $pluginId, $forGame));
            } elseif (refusesUnmarkedPluginWrite()) {
                return;
            } else {
                $changed = $manager->saveSettings($pluginId, readPluginsBody(true));
                sendJsonResponse(200, pluginSettingsAnswer($manager, $pluginId, $forGame) + ['changed' => $changed]);
            }
        }
    } elseif (in_array($pluginAction, PLUGINS_ACTIONS, true) && count($pluginPath) === 2) {
        if (!allowsPluginsMethod($pluginMethod, ['POST'])) {
            return;
        }
        if (in_array($pluginAction, PLUGINS_MARKED_ACTIONS, true) && refusesUnmarkedPluginWrite()) {
            return;
        }
        if ($pluginAction === 'uninstall') {
            $body = readPluginsBody(false);
            $deleteData = $body['delete_data'] ?? false;
            $deleteBackups = $body['delete_backups'] ?? false;
            if (!is_bool($deleteData) || !is_bool($deleteBackups)) {
                throw new InvalidArgumentException('"delete_data" and "delete_backups" must be true or false.');
            }
            $manager->uninstall($pluginId, $deleteData, $deleteBackups);
            sendJsonResponse(200, ['uninstalled' => $pluginId, 'data_deleted' => $deleteData, 'backups_deleted' => $deleteBackups]);
        } else {
            $manager->{$pluginAction}($pluginId);
            sendJsonResponse(200, ['plugin' => $manager->describe($pluginId)]);
        }
    } else {
        sendJsonResponse(404, ['error' => 'Route not found']);
    }
} catch (JsonException $exception) {
    sendJsonResponse(400, ['error' => 'The request body is not valid JSON: ' . $exception->getMessage()]);
} catch (SettingsInvalidException $exception) {
    $count = count($exception->fields);
    sendJsonResponse(400, [
        'error' => 'Nothing was saved: ' . $count . ($count === 1 ? ' setting is' : ' settings are') . ' not valid.',
        'fields' => (object) $exception->fields,
    ]);
} catch (InvalidArgumentException $exception) {
    $status = str_starts_with($exception->getMessage(), 'Unknown plugin') ? 404 : 400;
    sendJsonResponse($status, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'PluginsApi', $exception->getMessage());
    sendJsonResponse(500, ['error' => $exception->getMessage()]);
}

/**
 * Tells whether the route answers the method; otherwise answers 405 and returns false.
 *
 * @param list<string> $allowed
 */
function allowsPluginsMethod(string $method, array $allowed): bool
{
    if (in_array($method, $allowed, true)) {
        return true;
    }
    header('Allow: ' . implode(', ', $allowed));
    sendJsonResponse(405, ['error' => 'Method not allowed; use ' . implode(' or ', $allowed) . '.']);

    return false;
}

/**
 * Answers 403 {"error": "invalid_origin"} and returns true when a plugins write lacks the same-origin marker.
 *
 * The check (SameOriginRequest, X-Chim-Request: plugins) compares the Origin with the address the request was sent
 * to, so it works from any machine that reaches the server; it only stops other web sites.
 */
function refusesUnmarkedPluginWrite(): bool
{
    if (SameOriginRequest::check($_SERVER, PLUGINS_MARKER)) {
        return false;
    }
    sendJsonResponse(403, ['error' => 'invalid_origin']);

    return true;
}

/**
 * Tells whether a settings form is asked for the game (?for=game) rather than the web page (?for=web, the default).
 *
 * @param array<mixed> $query
 * @throws InvalidArgumentException When "for" is something else.
 */
function pluginsFormTarget(array $query): bool
{
    $target = $query['for'] ?? 'web';
    if (!in_array($target, ['web', 'game'], true)) {
        throw new InvalidArgumentException('"for" must be web or game.');
    }

    return $target === 'game';
}

/**
 * Returns one plugin's settings form with the connectors each of its connector kinds may pick.
 *
 * @return array{plugin: array<string, mixed>, sections: list<array<string, mixed>>, connectors: object}
 */
function pluginSettingsAnswer(PluginManager $manager, string $id, bool $forGame): array
{
    $form = $manager->settingsForm($id, $forGame);
    $kinds = PluginSettings::connectorKinds($manager->manifest($id)?->settings ?? []);

    return $form + ['connectors' => (object) ($kinds === [] ? [] : array_intersect_key(pluginConnectorChoices(), array_flip($kinds)))];
}

/**
 * Reads the request body as a JSON object; an empty body is an empty object unless one is required.
 *
 * @return array<string, mixed>
 * @throws InvalidArgumentException When the body is missing, too large or not an object.
 * @throws JsonException When the body is not JSON.
 */
function readPluginsBody(bool $required, int $maxBytes = PLUGINS_MAX_BODY_BYTES): array
{
    $body = RequestBody::read();
    if ($body === false || trim($body) === '') {
        if ($required) {
            throw new InvalidArgumentException('The request body must be a JSON object.');
        }
        return [];
    }
    if (strlen($body) > $maxBytes) {
        throw new InvalidArgumentException('The request body is larger than ' . $maxBytes . ' bytes.');
    }
    $values = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($values) || !str_starts_with(ltrim($body), '{')) {
        throw new InvalidArgumentException('The request body must be a JSON object.');
    }

    return $values;
}

/**
 * Answers a /plugins/drafts route; $path holds the segments after /drafts.
 *
 * @param list<string> $path
 */
function handlePluginDrafts(PluginDrafts $drafts, string $method, array $path): void
{
    $id = $path[0] ?? null;
    $action = $path[1] ?? null;
    if ($id === null) {
        if (allowsPluginsMethod($method, ['GET', 'POST'])) {
            if ($method === 'GET') {
                sendJsonResponse(200, ['drafts' => $drafts->all()]);
                return;
            }
            $body = readPluginsBody(true);
            $description = $body['description'] ?? '';
            if (!is_string($body['id'] ?? null) || !is_string($body['name'] ?? null) || !is_string($description)) {
                throw new InvalidArgumentException('Send {"id": "guard-remarks", "name": "Guard Remarks", "description": "..."} as text.');
            }
            sendJsonResponse(201, ['draft' => $drafts->create($body['id'], $body['name'], $description)]);
        }
    } elseif ($action === null && count($path) === 1) {
        if (allowsPluginsMethod($method, ['GET', 'DELETE'])) {
            if ($method === 'DELETE') {
                $drafts->delete($id);
                sendJsonResponse(200, ['deleted' => $id]);
                return;
            }
            sendJsonResponse(200, ['draft' => $drafts->describe($id), 'problems' => $drafts->problems($id)]);
        }
    } elseif ($action === 'files' && count($path) === 2) {
        if (allowsPluginsMethod($method, ['PUT'])) {
            $body = readPluginsBody(true, PLUGINS_DRAFT_MAX_BODY_BYTES);
            if (!is_string($body['path'] ?? null) || !is_string($body['content'] ?? null)) {
                throw new InvalidArgumentException('Send {"path": "assets/lore.json", "content": "<the whole file as text>"}.');
            }
            sendJsonResponse(200, $drafts->put($id, $body['path'], $body['content']));
        }
    } elseif ($action === 'check' && count($path) === 2) {
        if (allowsPluginsMethod($method, ['GET'])) {
            $problems = $drafts->problems($id);
            sendJsonResponse(200, ['ok' => $problems === [], 'problems' => $problems]);
        }
    } elseif (in_array($action, ['enable', 'disable'], true) && count($path) === 2) {
        if (allowsPluginsMethod($method, ['POST'])) {
            sendJsonResponse(200, ['draft' => $action === 'enable' ? $drafts->enable($id) : $drafts->disable($id)]);
        }
    } elseif ($action === 'from-library' && count($path) === 2) {
        if (allowsPluginsMethod($method, ['POST'])) {
            $body = readPluginsBody(true);
            $withDependencies = $body['include_dependencies'] ?? true;
            if (!is_bool($withDependencies)) {
                throw new InvalidArgumentException('"include_dependencies" must be true or false.');
            }
            sendJsonResponse(200, $drafts->fromLibrary($id, $body['scripts'] ?? null, $body['triggers'] ?? null, $withDependencies));
        }
    } elseif ($action === 'to-library' && count($path) === 2) {
        if (allowsPluginsMethod($method, ['POST'])) {
            $body = readPluginsBody(false);
            $replace = $body['replace'] ?? false;
            if (!is_bool($replace)) {
                throw new InvalidArgumentException('"replace" must be true or false.');
            }
            sendJsonResponse(200, $drafts->toLibrary($id, $body['scripts'] ?? null, $replace));
        }
    } elseif ($action === 'export' && count($path) === 2) {
        if (allowsPluginsMethod($method, ['GET'])) {
            $file = $drafts->export($id);
            try {
                http_response_code(200);
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="' . $id . '.zip"');
                header('Content-Length: ' . (string) filesize($file));
                header('Cache-Control: no-store');
                readfile($file);
            } finally {
                @unlink($file);
            }
        }
    } else {
        sendJsonResponse(404, ['error' => 'Route not found']);
    }
}

/**
 * Returns the newest server log lines about one plugin, newest first, with its failure record.
 *
 * The lines come from the logs Server Logs reads (PHP application log and worker supervisor log) through
 * ServerLogReader, so each log is read newest first, at most 512 KiB, and redacted the same way. Older lines are out
 * of reach. A line belongs to the plugin when its classifier is Plugin:<id> (context->log()), when it names the id as
 * 'id', "id", plugin=id or plugin id, or when it is an npc_trigger_* line of a trigger the plugin owns.
 * severity is a comma list of error, warn, info, debug; limit is 1-500 lines (200 by default).
 *
 * @param array<mixed> $query
 * @return array{plugin: array<string, mixed>, items: list<array<string, int|string>>, unreadable: list<string>}
 */
function pluginLogs(string $id, array $query): array
{
    $plugin = Plugin::find($id) ?? throw new InvalidArgumentException("Unknown plugin '{$id}'.");
    foreach ($query as $key => $value) {
        if (!in_array($key, ['severity', 'limit'], true) || !is_string($value)) {
            throw new InvalidArgumentException('Only "severity" and "limit" may be given.');
        }
    }
    $limit = $query['limit'] ?? '200';
    if (preg_match('/^[1-9][0-9]{0,2}$/D', $limit) !== 1 || (int) $limit > ServerLogReader::MAX_LIMIT) {
        throw new InvalidArgumentException('"limit" must be 1-' . ServerLogReader::MAX_LIMIT . '.');
    }
    // Each read keeps up to 500 candidate lines; the checks below drop the ones that only mention the id in passing.
    $common = ['sources' => 'application,worker-supervisor', 'limit' => (string) ServerLogReader::MAX_LIMIT]
        + (isset($query['severity']) ? ['severity' => $query['severity']] : []);
    $reads = [ServerLogReader::multi($common + ['q' => $id])];
    $triggers = Database::getEntityManager()->getConnection()->fetchFirstColumn(
        'SELECT DISTINCT trigger_id::text FROM core_npc_script_trigger WHERE plugin_id = ? LIMIT 1000',
        [$id]
    );
    if ($triggers !== []) {
        $reads[] = ServerLogReader::multi($common + ['q' => 'npc_trigger_']);
    }

    // The Logger classifier Plugin:<id> as RuntimeLogRecord turns it into a component token.
    $component = substr(strtolower(preg_replace('/[^A-Za-z0-9_-]/', '', 'Plugin:' . $id) ?? ''), 0, 32);
    $quoted = preg_quote($id, '/');
    $names = '/([\'"])' . $quoted . '\1|\bplugin[=: ]' . $quoted . '(?![a-z0-9_-])/i';
    $owned = array_flip($triggers);
    $items = [];
    $unreadable = [];
    foreach ($reads as $read) {
        foreach ($read['sources'] as $source => $page) {
            if (isset($page['error'])) {
                $unreadable[$source] = $source;
                continue;
            }
            foreach ($page['items'] as $row) {
                $text = $row['message'] . ' ' . $row['reason'];
                $mine = $row['component'] === $component || preg_match($names, $text) === 1
                    || (preg_match('/\btrigger=([0-9a-f-]{36})\b/', $text, $trigger) === 1 && isset($owned[$trigger[1]]));
                if ($mine) {
                    // A line found by both reads is kept once.
                    $items[$source . "\0" . json_encode($row)] = $row + ['log' => $source];
                }
            }
        }
    }
    $items = array_values($items);
    usort($items, static fn (array $a, array $b): int => strcmp($b['timestamp'], $a['timestamp']));
    $lastErrorAt = $plugin->getLastErrorAt()?->format(DATE_ATOM);

    return [
        'plugin' => [
            'id' => $id,
            'state' => $plugin->getState(),
            'failure_count' => $plugin->getFailureCount(),
            'failures_since' => $plugin->getFailuresSince()?->format(DATE_ATOM),
            'last_error' => $plugin->getLastError(),
            'last_error_at' => $lastErrorAt,
            // Switching off after errors records its reason as the last error, at that moment.
            'switched_off_at' => $plugin->getState() === PluginState::AutoDisabled->value ? $lastErrorAt : null,
        ],
        'items' => array_slice($items, 0, (int) $limit),
        'unreadable' => array_values($unreadable),
    ];
}

/**
 * Sends the picture a plugin's manifest "image" names, whatever its state, or a 404.
 *
 * The manifest reader already checked the path: an image file under assets/ inside the folder, at most 1 MiB. The
 * ETag is the file's SHA-256, so the browser fetches it again only after it changed.
 */
function sendPluginImage(PluginManager $manager, string $id): void
{
    $manifest = $manager->manifest($id);
    $root = $manifest === null || $manifest->image === null ? false : realpath($manifest->directory);
    $file = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . $manifest->image);
    if ($file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) {
        sendJsonResponse(404, ['error' => 'This plugin has no image.']);
        return;
    }
    $types = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif'];
    $etag = '"' . hash_file('sha256', $file) . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: no-cache');
    header('X-Content-Type-Options: nosniff');
    if (in_array($etag, array_map('trim', explode(',', (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''))), true)) {
        http_response_code(304);
        return;
    }
    http_response_code(200);
    header('Content-Type: ' . ($types[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
    readfile($file);
}

/**
 * Returns one plugin browser list: public, unarchived GitHub repositories with the topic of $topic
 * (PLUGINS_CATALOG_TOPICS), as CHIM (Legacy) listed chim-plugin. Legacy chim-plugin repositories do not work with CHIM.
 *
 * Each entry has "image": the repository's own GitHub social preview picture, or null when it has none (GitHub's
 * generated cards are not used). Each list is cached in cache/plugin-catalog-<GitHub topic>.json for six hours. A failed
 * GitHub search keeps the last list and is retried after five minutes, so opening the page never waits on GitHub
 * more than once per retry window. Every answer adds "latest" to each entry from pluginsLatestReleases(), which
 * keeps its own six-hour cache per repository.
 *
 * @return array{plugins: list<array{repo: string, name: string, description: string, url: string, image: ?string, latest: ?string}>, fetched_at: int, error: ?string}
 */
function pluginsCatalog(string $topic): array
{
    $cacheFile = PLUGINS_CATALOG_DIR . '/plugin-catalog-' . PLUGINS_CATALOG_TOPICS[$topic] . '.json';
    $cached = is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;
    $cache = is_array($cached) && is_array($cached['plugins'] ?? null)
        ? $cached + ['fetched_at' => 0, 'attempted_at' => 0, 'error' => null]
        : ['plugins' => [], 'fetched_at' => 0, 'attempted_at' => 0, 'error' => null];
    $now = time();
    if ($now - (int) $cache['fetched_at'] < PLUGINS_CATALOG_TTL || $now - (int) $cache['attempted_at'] < PLUGINS_CATALOG_RETRY) {
        return ['plugins' => withLatestReleases($cache['plugins']), 'fetched_at' => (int) $cache['fetched_at'], 'error' => $cache['error']];
    }

    $cache['attempted_at'] = $now;
    $handle = curl_init('https://api.github.com/search/repositories?' . http_build_query(
        ['q' => 'topic:' . PLUGINS_CATALOG_TOPICS[$topic] . ' archived:false fork:false', 'sort' => 'updated', 'order' => 'desc', 'per_page' => 100],
        '',
        '&',
        PHP_QUERY_RFC3986
    ));
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_MAXFILESIZE => 2097152,
        CURLOPT_USERAGENT => 'CHIM-Server Plugin Browser',
        CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'],
    ]);
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($handle);
    curl_close($handle);
    $data = is_string($body) ? json_decode($body, true) : null;

    if ($status !== 200 || !is_array($data) || !is_array($data['items'] ?? null)) {
        Logger::log(Logger::WARN, 'PluginsApi', 'Plugin catalog search failed: HTTP ' . $status . ($curlError !== '' ? ' ' . $curlError : ''));
        $cache['error'] = 'GitHub could not be reached.';
    } else {
        $plugins = [];
        foreach ($data['items'] as $item) {
            $repo = is_array($item) ? ($item['full_name'] ?? null) : null;
            if (!is_string($repo) || preg_match('#^[A-Za-z0-9_.-]{1,39}/[A-Za-z0-9_.-]{1,100}$#', $repo) !== 1 || !empty($item['private'])) {
                continue;
            }
            $plugins[] = [
                'repo' => $repo,
                'name' => (string) ($item['name'] ?? $repo),
                'description' => mb_substr(trim((string) ($item['description'] ?? '')), 0, 300),
                'url' => 'https://github.com/' . $repo,
            ];
        }
        // A repository page that could not be read keeps the picture it had in the last list.
        $previous = array_column(array_filter($cache['plugins'], 'is_array'), 'image', 'repo');
        $images = pluginsCatalogImages(array_column($plugins, 'repo'));
        foreach ($plugins as &$plugin) {
            $repo = $plugin['repo'];
            if (isset($images[$repo])) {
                $plugin['image'] = $images[$repo] !== '' ? $images[$repo] : null;
            } else {
                $plugin['image'] = is_string($previous[$repo] ?? null) ? $previous[$repo] : null;
            }
        }
        unset($plugin);
        $cache = ['plugins' => $plugins, 'fetched_at' => $now, 'attempted_at' => $now, 'error' => null];
    }
    @file_put_contents($cacheFile, json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);

    return ['plugins' => withLatestReleases($cache['plugins']), 'fetched_at' => (int) $cache['fetched_at'], 'error' => $cache['error']];
}

/**
 * Adds "latest" (the newest GitHub release tag, or null) to each plugin browser entry.
 *
 * @param list<array<string, mixed>> $plugins
 * @return list<array<string, mixed>>
 */
function withLatestReleases(array $plugins): array
{
    $plugins = array_values(array_filter($plugins, 'is_array'));
    $latest = pluginsLatestReleases(array_map(static fn (array $plugin): string => (string) ($plugin['repo'] ?? ''), $plugins));
    foreach ($plugins as &$plugin) {
        $plugin['latest'] = $latest[strtolower((string) ($plugin['repo'] ?? ''))] ?? null;
    }
    unset($plugin);

    return $plugins;
}

/**
 * Returns each repository's newest GitHub release tag, from where github.com/<repo>/releases/latest redirects.
 *
 * That page redirects to releases/tag/<tag> for the newest full release (drafts and pre-releases excluded) and to
 * releases when there is none. These are page requests, not API calls, so they do not count against the 60
 * unauthenticated API requests an hour. Each repository is cached in cache/plugin-catalog-releases.json for six
 * hours; one that could not be read keeps its last tag and is retried after five minutes. Only repositories whose
 * cached answer is due are asked, eight at a time, within eight seconds in all.
 *
 * @param list<string> $repos "owner/name" values.
 * @return array<string, ?string> Lowercase "owner/name" => newest release tag, or null when it has none or is unknown.
 */
function pluginsLatestReleases(array $repos): array
{
    $cacheFile = PLUGINS_CATALOG_DIR . '/plugin-catalog-releases.json';
    $cached = is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;
    $cache = is_array($cached) ? $cached : [];
    $now = time();
    $due = [];
    foreach ($repos as $repo) {
        $key = strtolower($repo);
        if (preg_match('#^[a-z0-9_.-]{1,39}/[a-z0-9_.-]{1,100}$#', $key) !== 1 || isset($due[$key])) {
            continue;
        }
        $entry = is_array($cache[$key] ?? null) ? $cache[$key] : [];
        if ($now - (int) ($entry['fetched_at'] ?? 0) >= PLUGINS_CATALOG_TTL && $now - (int) ($entry['attempted_at'] ?? 0) >= PLUGINS_CATALOG_RETRY) {
            $due[$key] = $repo;
        }
    }

    if ($due !== []) {
        $multi = curl_multi_init();
        curl_multi_setopt($multi, CURLMOPT_MAX_TOTAL_CONNECTIONS, 8);
        $handles = [];
        foreach ($due as $key => $repo) {
            $handle = curl_init('https://github.com/' . $repo . '/releases/latest');
            curl_setopt_array($handle, [
                CURLOPT_NOBODY => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_USERAGENT => 'CHIM-Server Plugin Browser',
            ]);
            curl_multi_add_handle($multi, $handle);
            $handles[$key] = $handle;
        }
        $deadline = microtime(true) + 8;
        do {
            curl_multi_exec($multi, $running);
            if ($running > 0) {
                curl_multi_select($multi, 0.25);
            }
        } while ($running > 0 && microtime(true) < $deadline);

        foreach ($handles as $key => $handle) {
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $location = (string) curl_getinfo($handle, CURLINFO_REDIRECT_URL);
            $tag = $status === 302 && preg_match('#/releases/tag/([^/?\#]+)$#', $location, $match) === 1 ? rawurldecode($match[1]) : '';
            if (preg_match('/^[^\x00-\x20\x7F]{1,100}$/u', $tag) === 1) {
                $cache[$key] = ['latest' => $tag, 'fetched_at' => $now, 'attempted_at' => $now];
            } elseif (($status === 302 && strtolower((string) parse_url($location, PHP_URL_PATH)) === '/' . $key . '/releases') || $status === 404) {
                // No full release yet, or the repository is gone or private.
                $cache[$key] = ['latest' => null, 'fetched_at' => $now, 'attempted_at' => $now];
            } else {
                // Not read: keep the last tag.
                $cache[$key] = ['attempted_at' => $now] + (is_array($cache[$key] ?? null) ? $cache[$key] : ['latest' => null, 'fetched_at' => 0]);
            }
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
        }
        curl_multi_close($multi);
        @file_put_contents($cacheFile, json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    $latest = [];
    foreach ($repos as $repo) {
        $key = strtolower($repo);
        $tag = is_array($cache[$key] ?? null) ? ($cache[$key]['latest'] ?? null) : null;
        $latest[$key] = is_string($tag) ? $tag : null;
    }

    return $latest;
}

/**
 * Finds each repository's own social preview picture from the og:image tag of its GitHub page.
 *
 * Without a token GitHub's APIs do not say whether a repository has one, but its page does: an uploaded picture is
 * served from repository-images.githubusercontent.com, a generated card from opengraph.githubassets.com. Pages are
 * read eight at a time, only up to the end of their head (at most 64 KiB), within eight seconds in all. These are
 * page requests, not API calls, so they do not count against the 60 unauthenticated API requests an hour.
 *
 * @param list<string> $repos "owner/name" values.
 * @return array<string, string> Repo => picture URL, "" when the page has none; missing when the page was not read.
 */
function pluginsCatalogImages(array $repos): array
{
    $multi = curl_multi_init();
    curl_multi_setopt($multi, CURLMOPT_MAX_TOTAL_CONNECTIONS, 8);
    $handles = [];
    $bodies = [];
    foreach ($repos as $repo) {
        $bodies[$repo] = '';
        $handle = curl_init('https://github.com/' . $repo);
        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_USERAGENT => 'CHIM-Server Plugin Browser',
            CURLOPT_HTTPHEADER => ['Accept: text/html'],
            // Stops reading once the head has arrived; the aborted transfer keeps what was read.
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$bodies, $repo): int {
                $bodies[$repo] .= $chunk;
                return strlen($bodies[$repo]) >= 65536 || str_contains($bodies[$repo], '</head>') ? 0 : strlen($chunk);
            },
        ]);
        curl_multi_add_handle($multi, $handle);
        $handles[$repo] = $handle;
    }
    $deadline = microtime(true) + 8;
    do {
        curl_multi_exec($multi, $running);
        if ($running > 0) {
            curl_multi_select($multi, 0.25);
        }
    } while ($running > 0 && microtime(true) < $deadline);

    $images = [];
    foreach ($handles as $repo => $handle) {
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($status === 200 && preg_match('#<meta\s[^>]*property="og:image"[^>]*\scontent="([^"]+)"#', $bodies[$repo], $match) === 1) {
            $images[$repo] = preg_match('#^https://repository-images\.githubusercontent\.com/\d+/[A-Za-z0-9-]+$#D', $match[1]) === 1 ? $match[1] : '';
        }
        curl_multi_remove_handle($multi, $handle);
        curl_close($handle);
    }
    curl_multi_close($multi);

    return $images;
}

/**
 * Returns the connectors a plugin's connector settings may pick, by kind: chat connectors that can write dialogue,
 * decision connectors, voice, speech-to-text and vision connectors.
 *
 * @return array<'llm'|'decision'|'tts'|'stt'|'vision', list<array{id: int, label: string}>>
 */
function pluginConnectorChoices(): array
{
    $choices = EntityEditor::createDefault()->globalConnectorChoices();
    $pick = static fn (array $rows): array => array_values(array_map(
        static fn (array $row): array => ['id' => (int) $row['id'], 'label' => (string) ($row['label'] ?? '')],
        $rows
    ));

    $vision = Database::getEntityManager()->getConnection()->fetchAllAssociative('SELECT id, label FROM core_itt_connector ORDER BY label, id');

    return [
        'llm' => $pick(array_filter($choices['llm'] ?? [], static fn (array $row): bool => ($row['decision_only'] ?? false) !== true)),
        'decision' => $pick(array_filter($choices['llm'] ?? [], static fn (array $row): bool => ($row['decision_only'] ?? false) === true)),
        'tts' => $pick($choices['player.tts_connector_id'] ?? []),
        'stt' => $pick($choices['stt.connector_id'] ?? []),
        'vision' => $pick($vision),
    ];
}
