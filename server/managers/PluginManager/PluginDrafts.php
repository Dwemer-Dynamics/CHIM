<?php

/**
 * Content-only plugin drafts the assistant builds through /api/v1/plugins/drafts.
 *
 * A draft is a plugin folder in the plugin store's "drafts" folder (<store>/drafts/<id>/). Only plugin.json and
 * JSON or Markdown files under assets/ can be written, so a draft never holds PHP: it ships "content" (lore, bios,
 * world rules, data-only actions, NPC scripts and triggers) and nothing else. check() reads it with ManifestReader, so every content kind and
 * rule the reader knows applies here too. enable() runs it in place, like a dev link, with source "studio"; export()
 * packs it as a mod-manager ZIP with CHIM/Plugins/<id>/ at its root, like build.ps1 -Zip. fromLibrary() copies the
 * assistant's saved NPC scripts and triggers into it, and toLibrary() saves its scripts back as the assistant's own.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\Plugin;
use Chim\Managers\NpcPlanManager\NpcScriptLibrary;
use Chim\Managers\PluginManager\Api\PluginApi;
use InvalidArgumentException;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use FilesystemIterator;
use RuntimeException;
use ZipArchive;

final class PluginDrafts
{
    public const FOLDER = 'drafts';
    // The files a draft may hold: the manifest, and JSON or Markdown files under assets/.
    private const PATH_PATTERN = '#\A(?:plugin\.json|assets/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-][A-Za-z0-9_.-]*\.(?:json|md))\z#';
    private const MAX_FILES = 64;
    // Manifest fields that need PHP, which a draft cannot ship.
    private const CODE_FIELDS = ['entry', 'autoload', 'hooks', 'actions', 'workers'];

    public function __construct(
        private readonly PluginManager $manager,
        private readonly ManifestReader $reader = new ManifestReader(),
    ) {
    }

    /**
     * Lists every draft with its name and, once enabled, its state.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $drafts = [];
        foreach (glob($this->root() . '/*', GLOB_ONLYDIR) ?: [] as $folder) {
            $id = basename($folder);
            if (preg_match(PluginApi::ID_PATTERN, $id) === 1) {
                $drafts[] = $this->describe($id);
            }
        }

        return $drafts;
    }

    /**
     * Describes one draft: id, name, files, whether it is installed as a studio plugin, and its state.
     *
     * @return array<string, mixed>
     */
    public function describe(string $id): array
    {
        $folder = $this->folder($id);
        $manifest = json_decode((string) @file_get_contents($folder . '/' . ManifestReader::FILE_NAME), true);
        $row = Plugin::find($id);
        $installed = $row !== null && $row->getSource() === PluginManager::SOURCE_STUDIO;

        return [
            'id' => $id,
            'name' => is_array($manifest) && is_string($manifest['name'] ?? null) ? $manifest['name'] : $id,
            'files' => $this->files($folder),
            'state' => $installed ? $row->getState() : 'draft',
            'last_error' => $installed ? $row->getLastError() : null,
        ];
    }

    /**
     * Creates a draft with a minimal content-only plugin.json.
     *
     * @throws InvalidArgumentException When the id is not a plugin id, or a draft or installed plugin already uses it.
     */
    public function create(string $id, string $name, string $description): array
    {
        if (preg_match(PluginApi::ID_PATTERN, $id) !== 1 || strlen($id) > PluginApi::MAX_ID_LENGTH || $id === self::FOLDER) {
            throw new InvalidArgumentException('"id" must be lowercase words joined by hyphens, such as "guard-remarks".');
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100 || mb_strlen($description) > 500) {
            throw new InvalidArgumentException('"name" (1-100 characters) is required; "description" is at most 500 characters.');
        }
        $folder = $this->root() . '/' . $id;
        if (is_dir($folder)) {
            throw new InvalidArgumentException("A draft '{$id}' already exists.");
        }
        $row = Plugin::find($id);
        if ($row !== null) {
            throw new InvalidArgumentException("An installed plugin already uses the id '{$id}'; pick another.");
        }
        if (!@mkdir($folder . '/assets', 0775, true) && !is_dir($folder . '/assets')) {
            throw new RuntimeException('Cannot write to the plugin store ' . $this->root() . '.');
        }
        $manifest = [
            '$schema' => PluginScaffold::SCHEMA_URL,
            'id' => $id,
            'name' => $name,
            'version' => '0.1.0',
            'description' => $description,
            'api' => PluginScaffold::apiRange(),
            'content' => new \stdClass(),
        ];
        $this->write($folder . '/' . ManifestReader::FILE_NAME, (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        return $this->describe($id);
    }

    /**
     * Writes one file of a draft and returns the draft with its check; an enabled draft that checks out is applied at once.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the path is not allowed, the content is too large or a JSON file does not parse.
     */
    public function put(string $id, string $path, string $content): array
    {
        $folder = $this->folder($id);
        if (preg_match(self::PATH_PATTERN, $path) !== 1 || str_contains($path, '..')) {
            throw new InvalidArgumentException('"path" must be plugin.json or a .json or .md file under assets/, such as assets/lore.json.');
        }
        if (strlen($content) > ManifestReader::MAX_CONTENT_BYTES) {
            throw new InvalidArgumentException('"content" is larger than 2 MiB.');
        }
        if (str_ends_with($path, '.json')) {
            try {
                json_decode($content, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException("{$path} is not valid JSON: {$exception->getMessage()}");
            }
        }
        if (!is_file($folder . '/' . $path) && count($this->files($folder)) >= self::MAX_FILES) {
            throw new InvalidArgumentException('A draft holds at most ' . self::MAX_FILES . ' files.');
        }
        $directory = dirname($folder . '/' . $path);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException("Cannot create {$path}.");
        }
        $this->write($folder . '/' . $path, $content);

        return ['written' => $path, 'problems' => $this->applied($id), 'draft' => $this->describe($id)];
    }

    /**
     * Copies the assistant's own saved scripts and the active playthrough's triggers (by trigger id) into the draft's
     * "content.scripts" and "content.triggers" files, then returns the draft with its check.
     *
     * The files are the ones plugin.json names, or assets/scripts.json and assets/triggers.json, which it then names.
     * A script replaces the draft's entry of the same name; a trigger the draft already holds is not added twice. A
     * saved script never runs another one; chains go through script_finished triggers. A trigger's script and the script
     * its script_finished filter watches are taken in with $withDependencies, otherwise the copy is refused. Names stay
     * as they are: inside the plugin a script is named without "<plugin id>.", which chim puts in front when it runs.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException When nothing is chosen, a script or trigger is unknown or a plugin's, or a needed script is left out.
     */
    public function fromLibrary(string $id, mixed $scripts, mixed $triggers, bool $withDependencies = true): array
    {
        $folder = $this->folder($id);
        $scripts ??= [];
        $triggers ??= [];
        if (!is_array($scripts) || !array_is_list($scripts) || !is_array($triggers) || !array_is_list($triggers) || $scripts === [] && $triggers === []) {
            throw new InvalidArgumentException('Send {"scripts": [saved script names], "triggers": [trigger ids]} with at least one of them (npc_script list and npc_trigger list list them).');
        }
        Database::boot();
        $connection = Database::getEntityManager()->getConnection();
        $library = new NpcScriptLibrary($connection);
        $chosen = [];
        // Reads one of the assistant's saved scripts as a "content.scripts" entry.
        $take = static function (mixed $name) use ($library, &$chosen): string {
            $script = $library->show($name);
            if ($script['plugin'] !== null) {
                throw new InvalidArgumentException("{$script['name']} comes with the plugin {$script['plugin']}; only the assistant's own saved scripts can go into a draft.");
            }
            $chosen[mb_strtolower($script['name'])] = ['name' => $script['name'], 'description' => $script['description'], 'params' => $script['params'], 'program' => $script['program']];

            return $script['name'];
        };
        foreach ($scripts as $name) {
            $take($name);
        }
        $entries = [];
        $added = [];
        if ($triggers !== []) {
            $playthrough = Playthrough::findActiveId() ?? throw new InvalidArgumentException('Triggers belong to a loaded game; load it first.');
            foreach ($triggers as $triggerId) {
                $row = is_string($triggerId) && preg_match('/\A[0-9a-f-]{36}\z/i', trim($triggerId)) === 1 ? $connection->fetchAssociative(
                    'SELECT t.event, t.filter, t.args, t.once, t.cooldown_minutes, t.plugin_id, d.name FROM core_npc_script_trigger t JOIN core_npc_script_def d USING (def_id) '
                    . 'WHERE t.trigger_id = ? AND t.playthrough_id = ?',
                    [strtolower(trim($triggerId)), $playthrough]
                ) : false;
                if ($row === false) {
                    throw new InvalidArgumentException('triggers: ' . json_encode($triggerId) . ' is not a trigger of this playthrough; npc_trigger list lists them.');
                }
                if ($row['plugin_id'] !== null) {
                    throw new InvalidArgumentException("Trigger {$triggerId} comes with the plugin {$row['plugin_id']}; only the assistant's own triggers can go into a draft.");
                }
                // The stored filter holds what adding resolved (a place's id, an NPC's character id, a game condition);
                // the plugin ships only what npc_trigger add takes, and each playthrough resolves it again.
                $filter = array_diff_key(json_decode((string) $row['filter'], true) ?: [], array_flip(['condition', 'location_id', 'character_id']));
                $needed = [(string) $row['name']];
                if ($row['event'] === 'script_finished' && isset($filter['script'])) {
                    $needed[] = (string) $filter['script'];
                }
                foreach ($needed as $name) {
                    if (isset($chosen[mb_strtolower($name)])) {
                        continue;
                    }
                    if (!$withDependencies) {
                        throw new InvalidArgumentException("Trigger {$triggerId} needs the saved script \"{$name}\", which is not in scripts. Add it, or send include_dependencies true.");
                    }
                    $added[] = $take($name);
                }
                if (isset($filter['script'])) {
                    $filter['script'] = $chosen[mb_strtolower((string) $filter['script'])]['name'];
                }
                $entries[] = ['script' => $chosen[mb_strtolower((string) $row['name'])]['name'], 'event' => (string) $row['event'], 'filter' => (object) $filter,
                    'args' => (object) (json_decode((string) $row['args'], true) ?: []), 'cooldown_minutes' => (int) $row['cooldown_minutes'], 'once' => (bool) $row['once']];
            }
        }

        $manifest = json_decode((string) @file_get_contents($folder . '/' . ManifestReader::FILE_NAME));
        if (!$manifest instanceof \stdClass) {
            throw new InvalidArgumentException('plugin.json is not a JSON object; write it again first.');
        }
        $manifest->content = $manifest->content ?? new \stdClass();
        if (!$manifest->content instanceof \stdClass) {
            throw new InvalidArgumentException('plugin.json "content" must be an object.');
        }
        $json = static fn (mixed $value): string => (string) json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) . "\n";
        $files = ['scripts' => array_values($chosen)] + ($entries === [] ? [] : ['triggers' => $entries]);
        foreach ($files as $kind => $new) {
            $path = is_string($manifest->content->{$kind} ?? null) && preg_match(self::PATH_PATTERN, $manifest->content->{$kind}) === 1
                && str_ends_with($manifest->content->{$kind}, '.json') && !str_contains($manifest->content->{$kind}, '..')
                ? $manifest->content->{$kind} : "assets/{$kind}.json";
            $old = json_decode((string) @file_get_contents($folder . '/' . $path), true);
            $kept = is_array($old) && is_array($old[$kind] ?? null) && array_is_list($old[$kind]) ? $old[$kind] : [];
            if ($kind === 'scripts') {
                // A script of the same name is replaced by the library's copy.
                $names = array_keys($chosen);
                $kept = array_filter($kept, static fn (mixed $entry): bool => !is_array($entry) || !is_string($entry['name'] ?? null) || !in_array(mb_strtolower($entry['name']), $names, true));
            } else {
                $held = array_map(static fn (mixed $entry): string => json_encode($entry, JSON_UNESCAPED_UNICODE), $kept);
                $new = array_filter($new, static fn (array $entry): bool => !in_array(json_encode(json_decode(json_encode($entry), true), JSON_UNESCAPED_UNICODE), $held, true));
            }
            $this->write($folder . '/' . $path, $json([$kind => [...array_values($kept), ...array_values($new)]]));
            $manifest->content->{$kind} = $path;
        }
        $this->write($folder . '/' . ManifestReader::FILE_NAME, $json($manifest));

        return ['scripts' => array_column(array_values($chosen), 'name'), 'added_dependencies' => $added, 'triggers' => count($entries),
            'problems' => $this->applied($id), 'draft' => $this->describe($id)];
    }

    /**
     * Saves the scripts of the draft's "content.scripts" file (all, or those named) as the assistant's own saved
     * scripts, under the same names, so it can change them and copy them back with fromLibrary(). Triggers stay in the
     * draft; npc_trigger add adds the assistant's own.
     *
     * @return array{saved: list<array{name: string, params: list<string>, replaced: bool}>}
     * @throws InvalidArgumentException When the draft has no scripts file, a name is unknown, or a save refuses (a name taken without replace).
     */
    public function toLibrary(string $id, mixed $names, bool $replace = false): array
    {
        $folder = $this->folder($id);
        $manifest = json_decode((string) @file_get_contents($folder . '/' . ManifestReader::FILE_NAME), true);
        $path = is_array($manifest) ? ($manifest['content']['scripts'] ?? null) : null;
        $data = is_string($path) && preg_match(self::PATH_PATTERN, $path) === 1 && !str_contains($path, '..')
            ? json_decode((string) @file_get_contents($folder . '/' . $path), true) : null;
        $scripts = is_array($data) && is_array($data['scripts'] ?? null) ? array_filter($data['scripts'], 'is_array') : [];
        if ($scripts === []) {
            throw new InvalidArgumentException("The draft {$id} ships no scripts (plugin.json \"content.scripts\").");
        }
        $byName = [];
        foreach ($scripts as $script) {
            $byName[mb_strtolower((string) ($script['name'] ?? ''))] = $script;
        }
        $names ??= array_keys($byName);
        if (!is_array($names) || !array_is_list($names)) {
            throw new InvalidArgumentException('"scripts" must be a list of the draft\'s script names.');
        }
        Database::boot();
        $library = new NpcScriptLibrary(Database::getEntityManager()->getConnection());
        $saved = [];
        foreach ($names as $name) {
            $script = is_string($name) ? ($byName[mb_strtolower(trim($name))] ?? null) : null;
            if ($script === null) {
                throw new InvalidArgumentException('scripts: ' . json_encode($name) . " is not a script of the draft; it has " . implode(', ', array_column($scripts, 'name')) . '.');
            }
            $saved[] = $library->save($script['name'] ?? null, $script['description'] ?? null, $script['params'] ?? null, $script['program'] ?? null, $replace);
        }

        return ['saved' => $saved];
    }

    /**
     * Returns the draft's problems after a write; an enabled draft that checks out is linked again to use its new files.
     *
     * @return list<string>
     */
    private function applied(string $id): array
    {
        $problems = $this->problems($id);
        $row = Plugin::find($id);
        if ($problems === [] && $row !== null && $row->getSource() === PluginManager::SOURCE_STUDIO
            && $row->getState() === PluginState::Enabled->value) {
            // Content is read when the plugin is linked, so an enabled draft is linked again to use the new file.
            $this->manager->link($this->folder($id), PluginManager::SOURCE_STUDIO);
        }

        return $problems;
    }

    /**
     * Returns every problem of a draft: the manifest reader's (manifest and each content file), and fields that need PHP.
     *
     * @return list<string>
     */
    public function problems(string $id): array
    {
        $folder = $this->folder($id);
        $problems = [];
        try {
            $this->reader->read($folder, $id);
        } catch (InvalidManifestException $exception) {
            $problems = $exception->problems;
        }
        $data = json_decode((string) @file_get_contents($folder . '/' . ManifestReader::FILE_NAME), true);
        foreach (is_array($data) ? array_intersect(self::CODE_FIELDS, array_keys($data)) : [] as $field) {
            $problems[] = "\"{$field}\" needs PHP; a draft is content-only, so remove it.";
        }

        return array_values($problems);
    }

    /**
     * Runs a draft in place (source "studio"), switched on, and returns the draft.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the draft has problems, another plugin uses the id, or linking fails.
     */
    public function enable(string $id): array
    {
        $folder = $this->folder($id);
        $problems = $this->problems($id);
        if ($problems !== []) {
            throw new InvalidArgumentException('Fix the draft first: ' . implode(' ', $problems));
        }
        $row = Plugin::find($id);
        if ($row !== null && $row->getSource() !== PluginManager::SOURCE_STUDIO) {
            throw new InvalidArgumentException("An installed plugin already uses the id '{$id}' (source {$row->getSource()}).");
        }
        $this->manager->link($folder, PluginManager::SOURCE_STUDIO);
        // Linking keeps the user's earlier "off"; enabling a draft is that user's "on".
        if (Plugin::find($id)?->getState() !== PluginState::Enabled->value) {
            $this->manager->enable($id);
        }

        return $this->describe($id);
    }

    /**
     * Switches an enabled draft off; it stays installed, so enable() switches it on again.
     *
     * @return array<string, mixed>
     */
    public function disable(string $id): array
    {
        $this->folder($id);
        $row = Plugin::find($id);
        if ($row !== null && $row->getSource() === PluginManager::SOURCE_STUDIO && $row->getState() === PluginState::Enabled->value) {
            $this->manager->disable($id);
        }

        return $this->describe($id);
    }

    /**
     * Packs a draft that checks out into a ZIP file for a mod manager (CHIM/Plugins/<id>/... at its root) and returns its path.
     *
     * The caller sends and deletes the file.
     *
     * @throws InvalidArgumentException When the draft has problems.
     */
    public function export(string $id): string
    {
        $folder = $this->folder($id);
        $problems = $this->problems($id);
        if ($problems !== []) {
            throw new InvalidArgumentException('Fix the draft first: ' . implode(' ', $problems));
        }
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('This PHP has no zip extension.');
        }
        $file = (string) tempnam(sys_get_temp_dir(), 'chim-draft-');
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create the ZIP file.');
        }
        foreach ($this->files($folder) as $path) {
            $zip->addFile($folder . '/' . $path, "CHIM/Plugins/{$id}/{$path}");
        }
        $zip->close();

        return $file;
    }

    /**
     * Deletes a draft: uninstalls its studio plugin (its data is kept) and removes the folder.
     */
    public function delete(string $id): void
    {
        $folder = $this->folder($id);
        $row = Plugin::find($id);
        if ($row !== null && $row->getSource() === PluginManager::SOURCE_STUDIO) {
            if ($row->getState() === PluginState::Enabled->value) {
                $this->manager->disable($id);
            }
            $this->manager->uninstall($id, false);
        }
        PluginManager::removeTree($folder);
    }

    /**
     * Returns the folder that holds every draft.
     */
    private function root(): string
    {
        return $this->manager->storeDirectory() . '/' . self::FOLDER;
    }

    /**
     * Returns an existing draft's folder.
     *
     * @throws InvalidArgumentException When there is no such draft ("Unknown plugin draft", answered as 404).
     */
    private function folder(string $id): string
    {
        $folder = $this->root() . '/' . $id;
        if (preg_match(PluginApi::ID_PATTERN, $id) !== 1 || !is_dir($folder)) {
            throw new InvalidArgumentException("Unknown plugin draft '{$id}'.");
        }

        return $folder;
    }

    /**
     * Lists a draft's files, relative to its folder, sorted.
     *
     * @return list<string>
     */
    private function files(string $folder): array
    {
        $files = [];
        $root = rtrim(str_replace('\\', '/', $folder), '/');
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * Writes a file whole, through a temporary file, so a reader never sees half of it.
     */
    private function write(string $file, string $content): void
    {
        $temporary = $file . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($temporary, $content) !== strlen($content) || !@rename($temporary, $file)) {
            @unlink($temporary);
            throw new RuntimeException('Cannot write ' . basename($file) . ' in the plugin store.');
        }
    }
}
