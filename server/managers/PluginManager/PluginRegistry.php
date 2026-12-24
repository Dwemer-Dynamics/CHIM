<?php

/**
 * The compiled list of enabled plugins that game requests read instead of scanning folders.
 *
 * PluginManager writes it to cache/plugins.php whenever a plugin is
 * enabled, disabled, upgraded or switched off after failures. A request only
 * includes this one PHP file (which OPcache keeps in memory) to know which
 * plugins handle which hooks, in which order, and with which settings.
 * Paths are kept relative to the plugins folder so the installation can move;
 * copies in the plugin store keep their absolute path.
 *
 * The file also holds a generation number, changed on every rebuild so the
 * worker supervisor sees a change, and the version, wire state and source of
 * every known plugin, which GET /api/v1/health reports without opening
 * the database.
 *
 * It also names the folders linked in dev mode, each with a
 * stamp of its manifest and migration files, so a request notices an edit
 * there with a few file checks and lets PluginManager rebuild.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Managers\ActionsManager\ContentActionFile;
use Chim\Managers\PluginManager\Api\PluginApi;
use RuntimeException;

final class PluginRegistry
{
    // Format 3 changed the compiled entries (one "page", no permissions or per-NPC settings), so an older file
    // is read as empty until it is rebuilt.
    private const FORMAT = 3;

    /**
     * @param array<string, array{name: string, version: string, directory: string, entry: string,
     *     autoload: array<string, string>, hooks: list<string>, provides: array<string, list<string>>,
     *     settings: array<string, mixed>, page?: ?array<string, string>}> $plugins
     *     Enabled plugins in load order: a plugin always comes after the ones it requires, and after the
     *     enabled ones it suggests.
     * @param array<string, array{version: string, state: string, source: string}> $known
     *     Every known plugin, enabled or not, as health reports it.
     * @param array<string, array{directory: string, stamp: string}> $devLinks
     *     Plugins linked in dev mode, enabled or not: their folder and its stamp when the registry was built.
     */
    private function __construct(
        private readonly array $plugins,
        private readonly array $known = [],
        private readonly int $generation = 0,
        private readonly array $devLinks = [],
    ) {
    }

    /**
     * Returns a registry without plugins.
     */
    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * Reads the compiled file; a missing, old or damaged file means no plugin runs.
     */
    public static function load(string $file): self
    {
        if (!is_file($file)) {
            return self::empty();
        }
        $data = include $file;
        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT || !is_array($data['plugins'] ?? null)) {
            return self::empty();
        }

        return new self(
            $data['plugins'],
            is_array($data['known'] ?? null) ? $data['known'] : [],
            is_int($data['generation'] ?? null) ? $data['generation'] : 0,
            is_array($data['dev_links'] ?? null) ? $data['dev_links'] : []
        );
    }

    /**
     * Tells whether the compiled file exists but was written in another format, such as by an older chim.
     */
    public static function isStale(string $file): bool
    {
        if (!is_file($file)) {
            return false;
        }
        $data = include $file;

        return !is_array($data) || ($data['format'] ?? null) !== self::FORMAT;
    }

    /**
     * Returns only the generation number of a compiled file, 0 when it has none.
     */
    public static function generationOf(string $file): int
    {
        return self::load($file)->generation;
    }

    /**
     * Builds the registry from enabled manifests, already sorted in load order, and their saved settings.
     *
     * @param list<PluginManifest> $manifests
     * @param array<string, array<string, mixed>> $savedSettings Plugin id => saved values.
     * @param array<string, array{version: string, state: string, source: string}> $known Every known plugin, for health.
     * @param array<string, string> $devFolders Plugin id => folder, for every plugin linked in dev mode.
     */
    public static function build(
        array $manifests,
        array $savedSettings,
        string $pluginsDirectory,
        array $known = [],
        array $devFolders = [],
    ): self {
        $root = rtrim((string) realpath($pluginsDirectory), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $relative = static fn (string $path): string => str_starts_with($path . DIRECTORY_SEPARATOR, $root)
            ? substr($path, strlen($root))
            : $path;

        $plugins = [];
        foreach ($manifests as $manifest) {
            $settings = PluginSettings::effective($manifest->settings, $savedSettings[$manifest->id] ?? []);
            $plugins[$manifest->id] = [
                'name' => $manifest->name,
                'version' => $manifest->version,
                'directory' => $relative((string) realpath($manifest->directory)),
                'entry' => $manifest->entry,
                'autoload' => array_map($relative, $manifest->autoload),
                'hooks' => $manifest->hooks,
                'provides' => $manifest->provides,
                'settings' => $settings,
                // The declared type of each setting, so llm() can check that a connector setting is one.
                'setting_types' => array_map(static fn (array $declaration): string => (string) ($declaration['type'] ?? ''), $manifest->settings),
                'event_types' => $manifest->eventTypes,
                'page' => $manifest->page,
                // The plugin's tab in the core NPC editor, a url below web/, or null.
                'npc_tab' => $manifest->npcTab,
                // The folder served at /ui/plugin/<id>/web/, relative to the plugin, or null.
                'web' => $manifest->web,
                // Cooldown, audience, confirmation and game script of each action, defaults filled in.
                'actions' => $manifest->actions,
                // Interval workers, and the plugins whose services this one may use.
                'worker_intervals' => $manifest->workerIntervals,
                'requires' => array_keys($manifest->requires),
                // Optional plugins whose services this one may use while they are enabled and in range.
                'suggests' => $manifest->suggests,
                // Workers the supervisor keeps running instead of planning bounded runs.
                'persistent_workers' => $manifest->persistentWorkers,
                // Core happenings announced to the game as mod events while this plugin is enabled.
                'game_events' => $manifest->gameEvents,
                // The NPC biographies of "content.bios" by NPC key, read once here so a request never opens the file.
                'npc_bios' => self::npcBios($manifest),
                // The World Oghma rules of "content.world_rules" and their panel labels, read once here as well.
                'world_rules' => self::readWorldRules($manifest),
                // The data-only actions of "content.actions", checked and read once here as well.
                'content_actions' => self::readContentActions($manifest),
                // The Markdown prompt sections of "content.prompt_fragments", their text read once here as well.
                'prompt_fragments' => self::readPromptFragments($manifest),
                // The private narrators of "content.narrators", read once here as well.
                'narrators' => self::readNarrators($manifest),
                // The saved NPC scripts and triggers of "content.scripts" and "content.triggers", read once here as well.
                'npc_scripts' => self::readNpcScripts($manifest),
                // The questions of "content.asks" with their prompt text, checked and read once here as well.
                'asks' => self::readAsks($manifest),
            ];
        }

        $devLinks = [];
        foreach ($devFolders as $id => $directory) {
            $devLinks[$id] = ['directory' => $directory, 'stamp' => self::devStamp($directory)];
        }

        return new self($plugins, $known, 0, $devLinks);
    }

    /**
     * Describes what a dev-mode rebuild depends on: the manifest's time and size, and the names of the migration files.
     *
     * PHP and Twig files are read fresh on every request anyway, so only these need a rebuild. A missing folder or
     * manifest gives a stamp of its own, so its return is noticed too.
     */
    public static function devStamp(string $directory): string
    {
        $manifest = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . ManifestReader::FILE_NAME;
        clearstatcache(true, $manifest);
        $parts = is_file($manifest) ? [(string) filemtime($manifest), (string) filesize($manifest)] : ['no manifest'];
        foreach (array_keys(PluginMigrator::files($directory)) as $migration) {
            $parts[] = $migration;
        }

        return hash('sha256', implode("\n", $parts));
    }

    /**
     * Returns the ids of the dev-mode plugins whose manifest or migrations changed since the registry was built.
     *
     * @return list<string>
     */
    public function changedDevLinks(): array
    {
        $changed = [];
        foreach ($this->devLinks as $id => $link) {
            if (self::devStamp((string) $link['directory']) !== $link['stamp']) {
                $changed[] = (string) $id;
            }
        }

        return $changed;
    }

    /**
     * Reads the plugin's "content.bios" file, already checked when its manifest was read; none without one.
     *
     * @return array<string, array<string, string>> NPC key => prompt key => text.
     */
    private static function npcBios(PluginManifest $manifest): array
    {
        if (!isset($manifest->content['bios'])) {
            return [];
        }
        $problems = [];

        return PluginBioPack::read($manifest->directory . DIRECTORY_SEPARATOR . $manifest->content['bios'], '"content.bios"', $problems);
    }

    /**
     * Reads the plugin's "content.world_rules" file, already checked when its manifest was read; none without one.
     *
     * @return array{rules: list<array<string, mixed>>, labels: array<string, string>}
     */
    private static function readWorldRules(PluginManifest $manifest): array
    {
        if (!isset($manifest->content['world_rules'])) {
            return ['rules' => [], 'labels' => []];
        }
        $problems = [];

        return PluginWorldRules::read($manifest->directory . DIRECTORY_SEPARATOR . $manifest->content['world_rules'], '"content.world_rules"', $manifest->id, $problems);
    }

    /**
     * Reads the plugin's "content.actions" file, already checked when its manifest was read; none without one.
     *
     * @return list<array<string, mixed>>
     */
    private static function readContentActions(PluginManifest $manifest): array
    {
        if (!isset($manifest->content['actions'])) {
            return [];
        }
        $problems = [];

        return ContentActionFile::read($manifest->directory . DIRECTORY_SEPARATOR . $manifest->content['actions'], '"content.actions"', $manifest->id, $problems);
    }

    /**
     * Reads the plugin's "content.asks" file, already checked when its manifest was read; none without one.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function readAsks(PluginManifest $manifest): array
    {
        if (!isset($manifest->content['asks'])) {
            return [];
        }
        $problems = [];

        return PluginAsks::read($manifest->directory . DIRECTORY_SEPARATOR . $manifest->content['asks'], '"content.asks"', $manifest->directory,
            $manifest->settings, $problems);
    }

    /**
     * Reads the plugin's "content.prompt_fragments" file and its Markdown files, already checked when its manifest was
     * read; none without one.
     *
     * @return list<array<string, mixed>>
     */
    private static function readPromptFragments(PluginManifest $manifest): array
    {
        if (!isset($manifest->content['prompt_fragments'])) {
            return [];
        }
        $problems = [];

        return PluginPromptFragments::read($manifest->directory, $manifest->content['prompt_fragments'], '"content.prompt_fragments"', $manifest->id, $problems);
    }

    /**
     * Returns the prompt fragments of every enabled plugin, by plugin id, in load order, with the plugin's name.
     *
     * An older compiled registry has none.
     *
     * @return array<string, array{name: string, fragments: list<array<string, mixed>>}>
     */
    public function promptFragments(): array
    {
        $fragments = [];
        foreach ($this->plugins as $id => $plugin) {
            if (($plugin['prompt_fragments'] ?? []) !== []) {
                $fragments[(string) $id] = ['name' => (string) $plugin['name'], 'fragments' => $plugin['prompt_fragments']];
            }
        }

        return $fragments;
    }

    /**
     * Reads the plugin's "content.narrators" file, already checked when its manifest was read; none without one.
     *
     * @return list<array<string, mixed>>
     */
    private static function readNarrators(PluginManifest $manifest): array
    {
        if (!isset($manifest->content['narrators'])) {
            return [];
        }
        $problems = [];

        return PluginNarrators::read($manifest->directory . DIRECTORY_SEPARATOR . $manifest->content['narrators'], '"content.narrators"', $problems);
    }

    /**
     * Returns the private narrators every enabled plugin ships, by plugin id, in load order. A registry compiled
     * before plugins could ship narrators has none.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function narrators(): array
    {
        $narrators = [];
        foreach ($this->plugins as $id => $plugin) {
            if (($plugin['narrators'] ?? []) !== []) {
                $narrators[(string) $id] = $plugin['narrators'];
            }
        }

        return $narrators;
    }

    /**
     * Reads the plugin's "content.scripts" and "content.triggers" files, already checked when its manifest was read.
     *
     * @return array{scripts: list<array<string, mixed>>, triggers: list<array<string, mixed>>}
     */
    private static function readNpcScripts(PluginManifest $manifest): array
    {
        $problems = [];
        $scripts = isset($manifest->content['scripts'])
            ? PluginScripts::readScripts($manifest->directory . DIRECTORY_SEPARATOR . $manifest->content['scripts'], '"content.scripts"', $problems)
            : [];
        $triggers = isset($manifest->content['triggers'])
            ? PluginScripts::readTriggers($manifest->directory . DIRECTORY_SEPARATOR . $manifest->content['triggers'], '"content.triggers"', $scripts, $problems)
            : [];

        return ['scripts' => $scripts, 'triggers' => $triggers];
    }

    /**
     * Returns the saved NPC scripts and triggers every enabled plugin ships, by plugin id, in load order. Every enabled
     * plugin is listed, so PluginScripts::sync() tells an enabled plugin that ships none from a disabled one.
     *
     * @return array<string, array{scripts: list<array<string, mixed>>, triggers: list<array<string, mixed>>}>
     */
    public function npcScripts(): array
    {
        $shipped = [];
        foreach ($this->plugins as $id => $plugin) {
            $shipped[(string) $id] = $plugin['npc_scripts'] ?? ['scripts' => [], 'triggers' => []];
        }

        return $shipped;
    }

    /**
     * Returns the data-only actions of every enabled plugin, by plugin id, in load order.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function contentActions(): array
    {
        $actions = [];
        foreach ($this->plugins as $id => $plugin) {
            if (($plugin['content_actions'] ?? []) !== []) {
                $actions[(string) $id] = $plugin['content_actions'];
            }
        }

        return $actions;
    }

    /**
     * Writes the registry as a PHP file, replacing the old one in a single step so no request reads half a file.
     *
     * The generation is the time of writing in milliseconds, so it differs from
     * the file it replaces even when OPcache still holds that one.
     *
     * @throws RuntimeException When the file cannot be written.
     */
    public function writeTo(string $file): void
    {
        $content = "<?php\n\n// Generated by chim's PluginManager. Do not edit: run bin/plugins.php instead.\n\nreturn "
            . var_export([
                'format' => self::FORMAT,
                'api' => PluginApi::VERSION,
                'generation' => (int) floor(microtime(true) * 1000),
                'plugins' => $this->plugins,
                'known' => $this->known,
                'dev_links' => $this->devLinks,
            ], true)
            . ";\n";

        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException("Cannot create {$directory}.");
        }
        $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($temporary, $content) === false || !rename($temporary, $file)) {
            @unlink($temporary);
            throw new RuntimeException("Cannot write the plugin registry {$file}.");
        }
        // Other processes notice the new file through OPcache's timestamp check, within opcache.revalidate_freq seconds.
        // This process forgets its cached copy at once, so a dev-mode refresh reads what it just wrote. OPcache is an
        // optional PHP extension, hence the check.
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($file, true);
        }
    }

    /**
     * Returns the version, wire state and source of every known plugin, by id.
     *
     * @return array<string, array{version: string, state: string, source: string}>
     */
    public function known(): array
    {
        return $this->known;
    }

    /**
     * Returns the ids of the enabled plugins, in load order.
     *
     * @return list<string>
     */
    public function ids(): array
    {
        return array_keys($this->plugins);
    }

    /**
     * Returns the ids of the enabled plugins that declared a hook, in load order.
     *
     * @return list<string>
     */
    public function idsFor(string $hook): array
    {
        $ids = [];
        foreach ($this->plugins as $id => $plugin) {
            if (in_array($hook, $plugin['hooks'], true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Returns the ids of the enabled plugins that listed a core happening in "game_events", in load order.
     *
     * An older compiled registry has none, so nothing is announced until it is rebuilt.
     *
     * @return list<string>
     */
    public function idsForGameEvent(string $gameEvent): array
    {
        $ids = [];
        foreach ($this->plugins as $id => $plugin) {
            if (in_array($gameEvent, $plugin['game_events'] ?? [], true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Returns the context event types the enabled plugins declared, with the settings their switches are read from.
     *
     * A registry compiled before event types existed has none, so its
     * plugins simply declare nothing until it is rebuilt.
     *
     * @return array<string, array{types: array<string, array<string, mixed>>, settings: array<string, mixed>}>
     *     Plugin id => its "event_types" declarations and its settings.
     */
    public function eventTypes(): array
    {
        $eventTypes = [];
        foreach ($this->plugins as $id => $plugin) {
            if (($plugin['event_types'] ?? []) !== []) {
                $eventTypes[$id] = ['types' => $plugin['event_types'], 'settings' => $plugin['settings'] ?? []];
            }
        }

        return $eventTypes;
    }

    /**
     * Returns the page and web folder of the enabled plugins, in load order, for the web UI's page and asset routes.
     *
     * Each entry has the plugin's name, version, settings, absolute folder
     * (bundled folders are stored relative to $pluginsDirectory), its one page
     * or null, and its web folder, relative to that folder, or null.
     *
     * @return array<string, array{name: string, version: string, directory: string, settings: array<string, mixed>,
     *     page: ?array{title: string, url: string, frame: string, icon: string}, web: ?string,
     *     npc_tab: ?array{title: string, url: string, icon: string}}>
     */
    public function pages(string $pluginsDirectory): array
    {
        $root = rtrim($pluginsDirectory, '/\\') . DIRECTORY_SEPARATOR;
        $pages = [];
        foreach ($this->plugins as $id => $plugin) {
            $directory = (string) $plugin['directory'];
            $pages[$id] = [
                'name' => (string) $plugin['name'],
                'version' => (string) $plugin['version'],
                'directory' => preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $directory) === 1 ? $directory : $root . $directory,
                'settings' => $plugin['settings'] ?? [],
                'page' => $plugin['page'] ?? null,
                'web' => $plugin['web'] ?? null,
                'npc_tab' => $plugin['npc_tab'] ?? null,
            ];
        }

        return $pages;
    }

    /**
     * Returns the biography texts the enabled plugins ship for one base NPC record, by prompt key.
     *
     * Plugins are read in load order and the first one with a text for a field gives it; $skip lists
     * plugins this process stopped. An older compiled registry has no biographies.
     *
     * @param array<string, mixed> $skip Plugin id => anything.
     * @return array<string, string>
     */
    public function npcBio(string $key, array $skip = []): array
    {
        $bio = [];
        foreach ($this->plugins as $id => $plugin) {
            if (!isset($skip[$id])) {
                $bio += $plugin['npc_bios'][$key] ?? [];
            }
        }

        return $bio;
    }

    /**
     * Tells whether any enabled plugin ships NPC biographies, so callers can skip looking an NPC up.
     */
    public function hasNpcBios(): bool
    {
        foreach ($this->plugins as $plugin) {
            if (($plugin['npc_bios'] ?? []) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the World Oghma rules the enabled plugins ship, by plugin id in load order, each with its plugin's name.
     *
     * A registry compiled before plugins could ship rules has none.
     *
     * @return array<string, array{name: string, rules: list<array<string, mixed>>, labels: array<string, string>}>
     */
    public function worldRules(): array
    {
        $rules = [];
        foreach ($this->plugins as $id => $plugin) {
            if (($plugin['world_rules']['rules'] ?? []) !== []) {
                $rules[(string) $id] = ['name' => (string) $plugin['name']] + $plugin['world_rules'];
            }
        }

        return $rules;
    }

    /**
     * Returns the compiled entry of one enabled plugin, or null.
     *
     * @return array{name: string, version: string, directory: string, entry: string,
     *     autoload: array<string, string>, hooks: list<string>, provides: array<string, list<string>>,
     *     settings: array<string, mixed>}|null
     */
    public function plugin(string $id): ?array
    {
        return $this->plugins[$id] ?? null;
    }
}
