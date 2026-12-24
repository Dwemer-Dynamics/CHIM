<?php

/**
 * Manages server plugins from the command line.
 *
 *   php bin/plugins.php help
 *   php bin/plugins.php list
 *   php bin/plugins.php scan
 *   php bin/plugins.php enable <id>
 *   php bin/plugins.php disable <id>
 *   php bin/plugins.php upgrade <id>
 *   php bin/plugins.php rebuild
 *   php bin/plugins.php events
 *   php bin/plugins.php retry-events [<id>]
 *   php bin/plugins.php settings <id> [<name>=<json value> ...]
 *   php bin/plugins.php uninstall <id> [--delete-data [--delete-backups]]
 *   php bin/plugins.php pack <folder>
 *   php bin/plugins.php new <id> [--with section,action,page,npc_tab,event,worker,papyrus] [<target folder>]
 *   php bin/plugins.php link <folder>
 *   php bin/plugins.php unlink <id>
 *
 * "scan" reads the plugins/ folder: new plugins are installed but stay
 * disabled until enabled. "rebuild" only rewrites cache/plugins.php from
 * the enabled plugins. "events" counts the deferred events waiting for
 * each plugin and those given up after too many failures; "retry-events"
 * makes the given-up ones deliverable again. "settings" prints the saved
 * settings (a secret only as set or not), or changes the ones given, such as min_hours=30 or label='"Hi"'.
 * "uninstall" removes a disabled plugin; --delete-data also drops its
 * tables and deletes its stored and NPC data, and --delete-backups also the
 * schema backups made before its migrations. "pack" reads a plugin
 * folder without touching chim: it checks the manifest, runs "php -l" on
 * every PHP file (any syntax error fails it), and prints the file list and
 * folder hash the game will send when it syncs that folder. "pack" and
 * "link" also warn, without failing, about hooks the manifest declares
 * that the entry class never registers, hooks it registers that the
 * manifest leaves out, and setting labels, groups and option labels that
 * are not in Title Case. "list"
 * also shows where each plugin came from (mod, bundled, dev) and why it
 * is in its state.
 *
 * The author kit: "new" writes a working two-half plugin
 * skeleton into <target folder>/<id>/ (the current folder by default), never
 * into chim's plugins/ folder or the plugin store. "link" runs an
 * plugin straight from an author's folder, such as one under /mnt/c
 * (source "dev"): it installs and enables it at once, sync and scan leave it
 * alone, and the next request after a change to its manifest or migration
 * files links it again. "unlink" goes back to the bundled copy or waits for
 * the game's copy. "new" and "help" print plain text for people; every other
 * command prints JSON lines. Every command exits with 0 on success and 1 on
 * failure.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\PluginEvent;
use Chim\Managers\PluginManager\PluginHookCheck;
use Chim\Managers\PluginManager\PluginManager;
use Chim\Managers\PluginManager\PluginScaffold;
use Chim\Managers\PluginManager\PluginSettings;
use Chim\Managers\PluginManager\PluginSync;
use Chim\Managers\PluginManager\ManifestReader;

require __DIR__ . '/../vendor/autoload.php';

$command = $argv[1] ?? 'list';
$id = $argv[2] ?? '';
const PLUGINS_CLI_HELP = <<<'TEXT'
Manage CHIM server plugins. Run inside the DwemerDistro WSL, for example:
  php /opt/chim/bin/plugins.php <command>

Plugin authors:
  new <id> [--with section,action,page,npc_tab,event,worker,papyrus] [<folder>]
                         Write a new plugin skeleton into <folder>/<id>/ (the current folder by default).
  link <plugin folder>
                         Run a plugin straight from your folder (dev mode); edits show on the next request.
  unlink <id>            Stop running the linked folder.
  pack <plugin folder>
                         Check a folder the way the game will (manifest, php -l and hooks) and print its folder hash.

Managing installed plugins:
  list                   Show every installed plugin, its state, source and last error.
  enable <id>            Switch a plugin on.
  disable <id>           Switch a plugin off; it stays off until you enable it again.
  settings <id> [<name>=<json value> ...]
                         Show a plugin's settings, or change some, such as keep_days=30 or label='"Hi"'.
  uninstall <id> [--delete-data [--delete-backups]]
                         Remove a disabled plugin; --delete-data also deletes its tables and stored data,
                         --delete-backups also its schema backups.
  events                 Count the deferred events waiting for each plugin, and those given up.
  retry-events [<id>]    Make given-up events deliverable again.

Advanced:
  scan                   Read chim's own plugins/ folder (bundled or hand-copied plugins).
  upgrade <id>           Run a waiting upgrade of a scanned plugin.
  rebuild                Rewrite cache/plugins.php from the enabled plugins.
  help                   Show this help.

Problems are in the chim log on [Plugins] lines, and on the Server Plugins page.

TEXT;
// Prints one result line as JSON.
$print = static function (array $line): void {
    echo json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
};

try {
    if (in_array($command, ['help', '--help', '-h'], true)) {
        echo PLUGINS_CLI_HELP;
        exit(0);
    }

    if ($command === 'pack') {
        // No database: an author can run this anywhere chim's code is.
        if ($id === '' || !is_dir($id)) {
            throw new InvalidArgumentException('Usage: php bin/plugins.php pack <plugin folder>');
        }
        $manifest = (new ManifestReader())->read($id);
        // Every PHP file must parse: a syntax error in a file loaded later (a worker, a web page) would otherwise
        // install enabled and only fail at run time.
        $lintErrors = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($id, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            // Paths with a segment starting with "." are skipped, as the game skips them.
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($id)));
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php' || preg_match('#(^|/)\.#', $path) === 1) {
                continue;
            }
            $output = [];
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file->getPathname()) . ' 2>&1', $output, $status);
            if ($status !== 0) {
                $lintErrors[] = trim(implode(' ', array_filter($output, static fn (string $line): bool => !str_starts_with($line, 'Errors parsing'))));
            }
        }
        if ($lintErrors !== []) {
            throw new InvalidArgumentException('PHP syntax errors: ' . implode(' | ', $lintErrors));
        }
        // A hook registered but not declared stops the plugin at load, so the package would never run.
        $hookCheck = PluginHookCheck::check($manifest);
        if ($hookCheck['errors'] !== []) {
            throw new InvalidArgumentException('Undeclared hooks: ' . implode(' | ', $hookCheck['errors']));
        }
        $folder = PluginSync::describeFolder($id);
        echo $folder['list'];
        $print([
            'id' => $manifest->id,
            'version' => $manifest->version,
            'folder_hash' => $folder['folder_hash'],
            'files' => $folder['files'],
            'size' => $folder['size'],
            // Hooks declared but never registered, and setting labels not in Title Case. They never fail pack.
            'warnings' => [...$hookCheck['warnings'], ...PluginSettings::labelWarnings($manifest->settings)],
        ]);
        exit(0);
    }

    if ($command === 'new') {
        // No database either: the skeleton goes wherever the author works, never where chim runs plugins from.
        $parts = [];
        $target = null;
        $arguments = array_slice($argv, 3);
        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];
            if ($argument === '--with' || str_starts_with($argument, '--with=')) {
                $list = $argument === '--with' ? ($arguments[++$index] ?? '') : substr($argument, 7);
                $parts = array_merge($parts, array_filter(array_map('trim', explode(',', $list))));
            } elseif ($target === null && !str_starts_with($argument, '--')) {
                $target = $argument;
            } else {
                throw new InvalidArgumentException("Unexpected argument '{$argument}'.");
            }
        }
        if ($id === '' || str_starts_with($id, '--')) {
            throw new InvalidArgumentException('Usage: php bin/plugins.php new <id> [--with ' . implode(',', PluginScaffold::PARTS) . '] [<target folder>]');
        }
        $target = realpath($target ?? (string) getcwd());
        if ($target === false || !is_dir($target)) {
            throw new InvalidArgumentException('The target folder does not exist.');
        }
        $manager = PluginManager::createDefault();
        foreach ([realpath($manager->pluginsDirectory()), realpath($manager->storeDirectory())] as $refused) {
            if (is_string($refused) && ($target === $refused || str_starts_with($target . DIRECTORY_SEPARATOR, $refused . DIRECTORY_SEPARATOR))) {
                throw new InvalidArgumentException("Write the skeleton outside {$refused}; link it from there instead.");
            }
        }
        $scaffold = new PluginScaffold($id, $parts);
        $files = $scaffold->write($target);
        $folder = $target . DIRECTORY_SEPARATOR . $id;
        $parts = $scaffold->parts() === [] ? 'no extra parts' : implode(', ', $scaffold->parts());
        echo "Created {$id} in {$folder} (" . count($files) . " files; {$parts}).
"
            . "Next: try it on this server with
"
            . '  php ' . __FILE__ . ' link ' . $folder . DIRECTORY_SEPARATOR . $scaffold->pluginPath() . "
"
            . "Then build the Skyrim mod from Windows with build.ps1 in that folder (see its README.md).
";
        exit(0);
    }

    Database::boot();
    $manager = PluginManager::createDefault();

    if (in_array($command, ['enable', 'disable', 'upgrade', 'settings', 'uninstall', 'link', 'unlink'], true) && $id === '') {
        throw new InvalidArgumentException("Usage: php bin/plugins.php {$command} <id>");
    }

    switch ($command) {
        case 'list':
            foreach ($manager->all() as $plugin) {
                $print([
                    'id' => $plugin->getId(),
                    'name' => $plugin->getName(),
                    'version' => $plugin->getVersion(),
                    'state' => $plugin->getState(),
                    'source' => $plugin->getSource(),
                    'reason' => $plugin->getStateReason(),
                    'user_disabled' => $plugin->isUserDisabled(),
                    'folder_hash' => $plugin->getFolderHash(),
                    'last_error' => $plugin->getLastError(),
                ]);
            }
            break;
        case 'scan':
            foreach ($manager->scan() as $pluginId => $outcome) {
                $print(['id' => $pluginId, 'result' => $outcome]);
            }
            break;
        case 'enable':
            $manager->enable($id);
            $print(['id' => $id, 'state' => 'enabled']);
            break;
        case 'disable':
            $manager->disable($id);
            $print(['id' => $id, 'state' => 'disabled']);
            break;
        case 'upgrade':
            $manager->upgrade($id);
            $print(['id' => $id, 'result' => 'upgraded; enable it again to run it']);
            break;
        case 'rebuild':
            $manager->rebuildRegistry();
            $print(['result' => 'registry rebuilt', 'file' => $manager->registryFile()]);
            break;
        case 'events':
            foreach (PluginEvent::countByPlugin() as $pluginId => $counts) {
                $print(['id' => $pluginId] + $counts);
            }
            break;
        case 'retry-events':
            $count = PluginEvent::retryFailed($id === '' ? null : $id, new DateTimeImmutable('now', new DateTimeZone('UTC')));
            $print(['id' => $id === '' ? null : $id, 'events_retried' => $count]);
            break;
        case 'settings':
            $values = [];
            foreach (array_slice($argv, 3) as $assignment) {
                [$name, $json] = array_pad(explode('=', $assignment, 2), 2, null);
                if ($json === null) {
                    throw new InvalidArgumentException("Write settings as name=value, not '{$assignment}'.");
                }
                $values[$name] = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            }
            if ($values !== []) {
                $manager->changeSettings($id, $values);
            }
            // A secret is never printed; only whether one is saved.
            $print(['id' => $id, 'settings' => $manager->publicSettingsOf($id), 'secrets_set' => (object) $manager->secretsSetOf($id)]);
            break;
        case 'link':
            // $id is the folder here: the plugin folder itself, named after the plugin id.
            $status = $manager->link($id);
            $linked = (new ManifestReader())->read($id);
            $print(['folder' => realpath($id), 'state' => $status['state'], 'version' => $status['version'], 'source' => $status['source'],
                'warnings' => [...PluginHookCheck::warnings($linked), ...PluginSettings::labelWarnings($linked->settings)]]);
            break;
        case 'unlink':
            $status = $manager->unlink($id);
            $print(['id' => $id, 'state' => $status['state'], 'source' => $status['source'], 'reason' => $status['reason']]);
            break;
        case 'uninstall':
            $deleteData = in_array('--delete-data', array_slice($argv, 3), true);
            $deleteBackups = in_array('--delete-backups', array_slice($argv, 3), true);
            $manager->uninstall($id, $deleteData, $deleteBackups);
            $print(['id' => $id, 'result' => ($deleteData ? 'uninstalled, data deleted' : 'uninstalled, data kept')
                . ($deleteBackups ? ', backups deleted' : '')]);
            break;
        default:
            throw new InvalidArgumentException(
                "Unknown command '{$command}'. Run 'php bin/plugins.php help' to see the commands."
            );
    }
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode(['error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE) . PHP_EOL);
    exit(1);
}
exit(0);
