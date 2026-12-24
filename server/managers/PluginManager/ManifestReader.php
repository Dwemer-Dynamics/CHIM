<?php

/**
 * Reads and checks the plugin.json of one plugin folder.
 *
 * Every rule is checked and every problem is reported together, so an author
 * can fix a manifest in one pass. Unknown fields are refused to catch typos;
 * a newer API that adds fields also raises the "api" range authors declare.
 *
 * The plugin API has one declaration per job: the "actions", "workers" and "event_types" objects name what the
 * plugin offers (there is no "provides" list), routes, services and prompt sections are declared by registering
 * them, and there is one optional "page" served from the plugin's web/ folder.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Lib\GameProfile;
use Chim\Managers\ActionsManager\ContentActionFile;
use Chim\Managers\ContextManager\EventTypeDefinition;
use Chim\Managers\PluginManager\Api\PluginApi;
use Chim\Managers\PluginManager\Api\Hooks;
use InvalidArgumentException;
use JsonException;

final class ManifestReader
{
    public const FILE_NAME = 'plugin.json';

    private const MAX_BYTES = 65536;
    private const ID_PATTERN = PluginApi::ID_PATTERN;
    private const MAX_ID_LENGTH = PluginApi::MAX_ID_LENGTH;
    private const CLASS_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)+$/';
    // "skse" would read as the script extender list in "requires" ("game_files" and "script_extender" cannot match ID_PATTERN). "sync", "upload", "scan", "catalog",
    // "releases" and "drafts" are routes under /api/v1/plugins, which api/v1/plugins.php matches before a plugin id;
    // "drafts" is also the plugin store folder that holds assistant drafts.
    private const RESERVED_IDS = ['skse', 'sync', 'upload', 'scan', 'catalog', 'releases', 'drafts'];
    // Game files (.esm, .esp, .esl) and script extender plugins in "requires", which only the game checks.
    private const MAX_REQUIRED_GAME_FILES = 32;
    private const MAX_REQUIRED_SCRIPT_EXTENDER = 16;
    private const SETTING_NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';
    public const ROUTE_PATTERN = '#^(GET|POST|PUT|PATCH|DELETE) (?:[a-z0-9_-]+|\{[a-zA-Z][a-zA-Z0-9_]*\})(?:/(?:[a-z0-9_-]+|\{[a-zA-Z][a-zA-Z0-9_]*\}))*$#';

    // "$schema" only lets editors find the JSON Schema; chim ignores its value.
    private const ALLOWED_FIELDS = [
        '$schema', 'id', 'name', 'version', 'description', 'authors', 'license', 'homepage',
        'api', 'php', 'requires', 'suggests', 'conflicts', 'entry', 'autoload',
        'hooks', 'settings', 'event_types', 'page', 'actions', 'workers', 'content', 'image', 'load_script',
        'game_events', 'games', 'npc_tab', 'ingame_page',
    ];
    // The highest game API level "requires.game_api_level" may ask for; the game checks the level itself.
    private const MAX_GAME_API_LEVEL = 1000;
    // Content files a plugin ships under assets/, by kind.
    private const CONTENT_KINDS = ['lore', 'bios', 'world_rules', 'actions', 'prompt_fragments', 'narrators', 'scripts', 'triggers', 'asks'];
    private const CONTENT_PATH_PATTERN = '#\Aassets/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+\.json\z#';
    public const MAX_CONTENT_BYTES = 2097152;
    // The optional picture the Server Plugins page shows, a small image file under assets/.
    private const IMAGE_PATH_PATTERN = '#\Aassets/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+\.(?:png|jpe?g|webp|gif)\z#i';
    public const MAX_IMAGE_BYTES = 1048576;
    public const MAX_LORE_ARTICLES = 500;
    // What one entry of the "workers" object may hold, and the interval range, and "kind".
    private const WORKER_FIELDS = ['interval_seconds', 'kind'];
    // A "scheduled" worker does bounded runs when the supervisor plans them; a "persistent" one is kept running.
    public const WORKER_KINDS = ['scheduled', 'persistent'];
    private const MIN_WORKER_INTERVAL = 5;
    private const MAX_WORKER_INTERVAL = 86400;
    // The name of a service a plugin offers with PluginRegistrar::service().
    public const SERVICE_PATTERN = '/\A[a-z][a-z0-9_]{0,63}\z/';
    // The name of a worker in the "workers" object, and of an action in the "actions" object.
    public const WORKER_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
    public const ACTION_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{0,63}$/';
    private const SETTING_TYPES = [
        'string', 'text', 'integer', 'number', 'boolean', 'enum', 'llm_connector', 'decision_connector', 'tts_connector',
        'stt_connector', 'vision_connector', 'secret',
    ];
    // "min", "max" and "step" are for integer and number settings, "max_length" for string, text and secret ones,
    // "options" and "option_labels" for enum ones; the rest apply to every type.
    private const SETTING_FIELDS = [
        'type', 'default', 'label', 'description', 'options', 'min', 'max', 'group', 'step', 'max_length', 'option_labels',
        'visible_if', 'ingame', 'renamed_from',
    ];
    private const MAX_SETTING_LABEL = 60;
    private const MAX_SETTING_DESCRIPTION = 300;
    private const MAX_SETTING_GROUP = 40;
    private const MAX_SETTING_OPTIONS = 200;
    private const MAX_SETTING_OPTION = 40;
    private const MAX_RENAMED_FROM = 8;
    // The page a plugin may ship for the in-game Plugins window: an HTML file in its ingame/ folder, which the game
    // loads from the mod folder.
    public const INGAME_FOLDER = 'ingame';
    private const INGAME_PAGE_PATTERN = '#\Aingame/(?:[A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*\.html?\z#';

    // The plugin's web folder, served at /ui/plugin/<id>/web/<path> when it exists. The one "page" opens a file in it.
    public const WEB_FOLDER = 'web';
    private const PAGE_FIELDS = ['url', 'title', 'icon', 'frame'];
    // The plugin's tab in the core NPC editor: a page in web/, shown inside the editor for the open NPC.
    private const NPC_TAB_FIELDS = ['url', 'title', 'icon'];
    private const MAX_NPC_TAB_TITLE = 30;
    // What chim draws around the page: "shell" puts it inside the page shell, "none" leaves the whole document to it.
    public const PAGE_FRAMES = ['shell', 'none'];
    // Plain relative path segments: no "..", hidden names, empty segments or backslashes.
    private const PLAIN_PATH_PATTERN = '#^[A-Za-z0-9_-][A-Za-z0-9._-]*(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$#D';
    public const DEFAULT_PAGE_ICON = '🧩';

    // What one entry of "event_types" may hold, and what one of its payload fields may hold.
    private const EVENT_TYPE_FIELDS = ['description', 'fields', 'roles', 'visible_to_npcs', 'lifetime_hours', 'text_template'];
    private const EVENT_FIELD_FIELDS = ['type', 'required', 'description', 'options'];
    private const EVENT_NAME_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';
    private const EVENT_ROLE_PATTERN = '/^[a-z][a-z_]{0,31}$/';
    // Caps on what a plugin may declare, so a manifest cannot grow the reference or the checks without bound.
    private const MAX_EVENT_TYPES = 16;
    private const MAX_EVENT_FIELDS = 16;
    private const MAX_EVENT_OPTIONS = 32;
    private const MAX_EVENT_ROLES = 8;
    // What one entry of the "actions" object may hold, and the caps on actions.
    private const ACTION_FIELDS = ['cooldown_seconds', 'cooldown_scope', 'available_to', 'confirmation', 'game'];
    // Whether an action's cooldown counts per acting NPC or across every NPC.
    public const ACTION_COOLDOWN_SCOPES = ['actor', 'all'];
    public const ACTION_AUDIENCES = ['npc', 'follower', 'narrator'];
    // "ask" shows the player Allow and Cancel first, as for content actions (ActionMetadata::CONFIRM_ASK).
    public const ACTION_CONFIRMATIONS = ['none', 'ask'];
    public const MAX_ACTIONS = 64;
    private const MAX_ACTION_COOLDOWN = 86400;
    private const SCRIPT_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/';

    /**
     * Reads the manifest of the plugin in $directory.
     *
     * The id must equal the folder name, or $folderId for a copy in the
     * plugin store, whose folder is named after its hash.
     *
     * @throws InvalidManifestException When the file is missing, unreadable or breaks a rule.
     */
    public function read(string $directory, ?string $folderId = null): PluginManifest
    {
        $directory = rtrim($directory, '/\\');
        $folderId ??= basename($directory);
        $data = $this->decode($directory);
        $problems = [];

        foreach (array_keys($data) as $field) {
            if (!in_array($field, self::ALLOWED_FIELDS, true)) {
                $problems[] = "Unknown field \"{$field}\".";
            }
        }

        $id = $this->requiredString($data, 'id', 64, $problems);
        if ($id !== '' && (preg_match(self::ID_PATTERN, $id) !== 1 || strlen($id) > self::MAX_ID_LENGTH)) {
            $problems[] = '"id" must be lowercase words joined by hyphens, such as "time-awareness".';
        } elseif (in_array($id, self::RESERVED_IDS, true)) {
            $problems[] = "\"id\" cannot be \"{$id}\"; that name is reserved.";
        } elseif ($id !== '' && $id !== $folderId) {
            $problems[] = "\"id\" is \"{$id}\" but the folder is \"{$folderId}\"; they must match.";
        }

        $name = $this->requiredString($data, 'name', 100, $problems);
        $version = $this->requiredString($data, 'version', 64, $problems);
        if ($version !== '' && !VersionConstraint::isValidVersion($version)) {
            $problems[] = '"version" must be a SemVer version such as "1.0.0".';
        }
        $description = $this->optionalString($data, 'description', 500, $problems) ?? '';
        $this->optionalString($data, 'license', 100, $problems);
        $homepage = $this->optionalString($data, 'homepage', 500, $problems);
        if (isset($data['authors']) && !is_array($data['authors'])) {
            $problems[] = '"authors" must be a list.';
        }

        $api = $this->requiredString($data, 'api', 200, $problems);
        $this->checkRange($api, 'api', $problems);
        $php = $this->optionalString($data, 'php', 200, $problems);
        $this->checkRange($php, 'php', $problems);

        // A plugin that ships only content (no PHP) has no entry class and needs no autoload.
        $entry = $this->optionalString($data, 'entry', 255, $problems) ?? '';
        if (array_key_exists('entry', $data) && preg_match(self::CLASS_PATTERN, $entry) !== 1) {
            $problems[] = '"entry" must be a fully qualified class name with a namespace.';
        }
        $autoload = $entry === '' && !array_key_exists('autoload', $data) ? []
            : $this->autoload($data['autoload'] ?? null, $directory, $entry, $problems);

        $hooks = $this->stringList($data, 'hooks', $problems);
        foreach ($hooks as $hook) {
            if (Hooks::kindOf($hook) === null) {
                $problems[] = "\"hooks\" lists \"{$hook}\", which is not a hook of plugin API " . PluginApi::VERSION . '.';
            }
        }

        $gameApiLevel = $this->gameApiLevel($data['requires'] ?? null, $problems);
        $requires = $this->rangeMap($data, 'requires', $id, $problems);
        // Optional plugins, used when present and in range; they never block an install or a switch-on.
        $suggests = $this->rangeMap($data, 'suggests', $id, $problems);
        foreach (array_keys(array_intersect_key($suggests, $requires)) as $both) {
            $problems[] = "\"{$both}\" is in both \"requires\" and \"suggests\"; keep it in one.";
        }
        $conflicts = $this->rangeMap($data, 'conflicts', $id, $problems);

        $settings = $this->settings($data['settings'] ?? [], $problems);
        $eventTypes = $this->eventTypes($data['event_types'] ?? [], $settings, $problems);
        $web = $this->web($directory);
        $page = $this->page($data['page'] ?? null, $directory, $web, $problems);
        $npcTab = $this->npcTab($data['npc_tab'] ?? null, $directory, $web, $problems);
        $actions = $this->actions($data['actions'] ?? [], $problems);
        [$workerIntervals, $persistentWorkers, $workerNames] = $this->workers($data['workers'] ?? [], $problems);
        $content = $this->content($data['content'] ?? [], $directory, $id, $settings, $problems);
        $image = $this->image($data['image'] ?? null, $directory, $problems);
        $ingamePage = $this->ingamePage($data['ingame_page'] ?? null, $directory, $problems);
        // The game calls <load_script>.OnChimGameLoaded() once per game load (game API level 1); chim only checks the name.
        if (array_key_exists('load_script', $data)
            && (!is_string($data['load_script']) || preg_match(self::SCRIPT_PATTERN, $data['load_script']) !== 1)) {
            $problems[] = '"load_script" must be a Papyrus script name: a letter or _, then up to 63 letters, digits or _.';
        }
        $games = $this->games($data, $problems);
        $gameEvents = $this->stringList($data, 'game_events', $problems);
        foreach (array_diff($gameEvents, array_keys(CoreEvents::GAME_EVENTS)) as $unknown) {
            $problems[] = "\"game_events\" lists \"{$unknown}\"; use " . implode(', ', array_keys(CoreEvents::GAME_EVENTS)) . '.';
        }
        if (!array_key_exists('entry', $data) && ($hooks !== [] || $actions !== [] || $workerNames !== [])) {
            $problems[] = '"entry" is required for a plugin with "hooks", "actions" or "workers".';
        }
        $migrationProblems = PluginMigrator::problemsIn($directory);
        array_push($problems, ...$migrationProblems);
        // What the plugin offers, taken from the keys of its objects, so chim knows it without loading any code.
        $provides = array_filter([
            'actions' => array_map('strval', array_keys($actions)),
            'workers' => $workerNames,
            'context_event_types' => array_map('strval', array_keys($eventTypes)),
        ]);

        if ($problems !== []) {
            throw new InvalidManifestException($directory, $problems);
        }

        return new PluginManifest(
            $directory,
            $id,
            $name,
            $version,
            $description,
            $api,
            $php,
            $entry,
            $autoload,
            array_values(array_unique($hooks)),
            $requires,
            $conflicts,
            $provides,
            $settings,
            $eventTypes,
            $page,
            $actions,
            $workerIntervals,
            $content,
            $web,
            $homepage,
            $image,
            $suggests,
            $persistentWorkers,
            $gameApiLevel,
            array_values(array_unique($gameEvents)),
            $games,
            $npcTab,
            $ingamePage
        );
    }

    /**
     * Checks "games": the games the plugin is made for, a non-empty list of unique known game keys.
     *
     * Returns ["skyrim"] when the manifest has none, so every plugin made before the field keeps working.
     *
     * @param array<string, mixed> $data
     * @param list<string> $problems
     * @return list<string>
     */
    private function games(array $data, array &$problems): array
    {
        if (!array_key_exists('games', $data)) {
            return [GameProfile::DEFAULT_GAME];
        }
        $games = $data['games'];
        if (!is_array($games) || $games === [] || !array_is_list($games)
            || array_filter($games, static fn (mixed $game): bool => !is_string($game)) !== []
            || count(array_unique($games)) !== count($games)) {
            $problems[] = '"games" must be a list of unique game keys: ' . implode(', ', GameProfile::KNOWN_GAMES) . '.';
            return [GameProfile::DEFAULT_GAME];
        }
        foreach (array_diff($games, GameProfile::KNOWN_GAMES) as $unknown) {
            $problems[] = "\"games\" lists \"{$unknown}\"; use " . implode(', ', GameProfile::KNOWN_GAMES) . '.';
        }

        return array_values($games);
    }

    /**
     * Checks "requires.game_api_level": the lowest CHIM_API.GetApiLevel() the game must have, which the game checks.
     *
     * Returns the level, or null when the manifest asks for none.
     *
     * @param list<string> $problems
     */
    private function gameApiLevel(mixed $requires, array &$problems): ?int
    {
        if (!is_array($requires) || !array_key_exists('game_api_level', $requires)) {
            return null;
        }
        $level = $requires['game_api_level'];
        if (!is_int($level) || $level < 0 || $level > self::MAX_GAME_API_LEVEL) {
            $problems[] = '"requires.game_api_level" must be a whole number from 0 to ' . self::MAX_GAME_API_LEVEL . '.';
            return null;
        }

        return $level;
    }

    /**
     * Checks "content": JSON files under assets/ with content chim shows while the plugin is enabled.
     *
     * "lore" names {"articles": [{"topic", "basic_text", "basic_tags", "advanced_text", "advanced_tags"}, ...]},
     * at most 500 articles and 2 MiB. Each article is checked against the Oghma rules when it is stored.
     * "bios" names {"npcs": [...]}, at most 2000 NPC biographies and 2 MiB, each checked here by
     * PluginBioPack::read(). "world_rules" names {"rules": [...]}, at most 500 World Oghma rules and 2 MiB, each
     * checked here by PluginWorldRules::read() against the plugin's $id. "prompt_fragments" names
     * {"fragments": [...]}, at most 8 Markdown prompt sections, each checked here by PluginPromptFragments::read().
     * "narrators" names {"narrators": [...]}, at most 8 private narrators, each checked here by
     * PluginNarrators::read().
     * "scripts" names {"scripts": [...]}, saved NPC scripts, and "triggers" names
     * {"triggers": [...]}, the triggers that start them, as many as the plugin wants; both are checked here by PluginScripts, the triggers
     * against the plugin's own scripts.
     * "asks" names {"asks": [...]}, at most 32 questions the game may ask a model, each checked here by
     * PluginAsks::read() against the declared $settings.
     *
     * @param array<string, array<string, mixed>> $settings
     * @param list<string> $problems
     * @return array<string, string> Kind => path relative to the plugin folder.
     */
    private function content(mixed $content, string $directory, string $id, array $settings, array &$problems): array
    {
        if (!is_array($content) || ($content !== [] && array_is_list($content))) {
            $problems[] = '"content" must map content kinds to files.';
            return [];
        }
        $checked = [];
        $scripts = [];
        $triggers = null;
        foreach ($content as $kind => $path) {
            $where = "\"content.{$kind}\"";
            if (!in_array($kind, self::CONTENT_KINDS, true)) {
                $problems[] = "\"content\" has unknown kind \"{$kind}\"; use " . implode(', ', self::CONTENT_KINDS) . '.';
                continue;
            }
            if (!is_string($path) || preg_match(self::CONTENT_PATH_PATTERN, $path) !== 1 || str_contains($path, '..')) {
                $problems[] = "{$where} must be a .json file under assets/.";
                continue;
            }
            $file = $directory . DIRECTORY_SEPARATOR . $path;
            if (!is_file($file) || filesize($file) > self::MAX_CONTENT_BYTES) {
                $problems[] = "{$where} names a missing file or one larger than 2 MiB.";
                continue;
            }
            if ($kind === 'bios') {
                $before = count($problems);
                PluginBioPack::read($file, $where, $problems);
                if (count($problems) === $before) {
                    $checked['bios'] = $path;
                }
                continue;
            }
            if ($kind === 'actions') {
                // Data-only actions run by the plugin's own Papyrus script (ContentActionFile).
                $before = count($problems);
                ContentActionFile::read($file, $where, $id, $problems);
                if (count($problems) === $before) {
                    $checked['actions'] = $path;
                }
                continue;
            }
            if ($kind === 'asks') {
                $before = count($problems);
                PluginAsks::read($file, $where, $directory, $settings, $problems);
                if (count($problems) === $before) {
                    $checked['asks'] = $path;
                }
                continue;
            }
            if ($kind === 'narrators') {
                $before = count($problems);
                PluginNarrators::read($file, $where, $problems);
                if (count($problems) === $before) {
                    $checked['narrators'] = $path;
                }
                continue;
            }
            if ($kind === 'scripts') {
                $before = count($problems);
                $scripts = PluginScripts::readScripts($file, $where, $problems);
                if (count($problems) === $before) {
                    $checked['scripts'] = $path;
                }
                continue;
            }
            if ($kind === 'triggers') {
                // Checked after the loop, against this plugin's scripts.
                $triggers = [$file, $where, $path];
                continue;
            }
            if ($kind === 'world_rules') {
                $before = count($problems);
                PluginWorldRules::read($file, $where, $id, $problems);
                if (count($problems) === $before) {
                    $checked['world_rules'] = $path;
                }
                continue;
            }
            if ($kind === 'prompt_fragments') {
                $before = count($problems);
                PluginPromptFragments::read($directory, $path, $where, $id, $problems);
                if (count($problems) === $before) {
                    $checked['prompt_fragments'] = $path;
                }
                continue;
            }
            $data = json_decode((string) file_get_contents($file), true, 16);
            $articles = is_array($data) ? ($data['articles'] ?? null) : null;
            if (!is_array($articles) || !array_is_list($articles) || count($articles) > self::MAX_LORE_ARTICLES) {
                $problems[] = "{$where} must hold {\"articles\": [...]} with at most " . self::MAX_LORE_ARTICLES . ' articles.';
                continue;
            }
            $checked[(string) $kind] = $path;
        }
        if ($triggers !== null) {
            $before = count($problems);
            PluginScripts::readTriggers($triggers[0], $triggers[1], $scripts, $problems);
            if (count($problems) === $before) {
                $checked['triggers'] = $triggers[2];
            }
        }

        return $checked;
    }

    /**
     * Loads the JSON object from the file, refusing oversized or malformed files.
     *
     * @return array<string, mixed>
     */
    private function decode(string $directory): array
    {
        $file = $directory . DIRECTORY_SEPARATOR . self::FILE_NAME;
        if (!is_file($file)) {
            throw new InvalidManifestException($directory, [self::FILE_NAME . ' is missing.']);
        }
        if (filesize($file) > self::MAX_BYTES) {
            throw new InvalidManifestException($directory, [self::FILE_NAME . ' is larger than 64 KB.']);
        }

        try {
            $data = json_decode((string) file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidManifestException($directory, ['It is not valid JSON: ' . $exception->getMessage() . '.']);
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new InvalidManifestException($directory, ['It must contain a JSON object.']);
        }

        return $data;
    }

    /**
     * Returns a required, non-empty string field, or '' after noting the problem.
     *
     * @param array<string, mixed> $data
     * @param list<string> $problems
     */
    private function requiredString(array $data, string $field, int $maxLength, array &$problems): string
    {
        $value = $data[$field] ?? null;
        if (!is_string($value) || trim($value) === '' || strlen($value) > $maxLength) {
            $problems[] = "\"{$field}\" is required: a text of at most {$maxLength} characters.";
            return '';
        }

        return $value;
    }

    /**
     * Returns an optional string field, or null when it is absent or wrong.
     *
     * @param array<string, mixed> $data
     * @param list<string> $problems
     */
    private function optionalString(array $data, string $field, int $maxLength, array &$problems): ?string
    {
        if (!array_key_exists($field, $data)) {
            return null;
        }
        if (!is_string($data[$field]) || strlen($data[$field]) > $maxLength) {
            $problems[] = "\"{$field}\" must be a text of at most {$maxLength} characters.";
            return null;
        }

        return $data[$field];
    }

    /**
     * Notes a problem when a version range cannot be read.
     *
     * @param list<string> $problems
     */
    private function checkRange(?string $range, string $field, array &$problems): void
    {
        if ($range === null || $range === '') {
            return;
        }
        try {
            VersionConstraint::parse($range);
        } catch (InvalidArgumentException) {
            $problems[] = "\"{$field}\" is not a version range such as \"^1.0\".";
        }
    }

    /**
     * Returns an optional list of unique strings.
     *
     * @param array<string, mixed> $data
     * @param list<string> $problems
     * @return list<string>
     */
    private function stringList(array $data, string $field, array &$problems): array
    {
        $value = $data[$field] ?? [];
        if (!is_array($value) || !array_is_list($value) || array_filter($value, 'is_string') !== $value) {
            $problems[] = "\"{$field}\" must be a list of texts.";
            return [];
        }

        return $value;
    }

    /**
     * Checks the PSR-4 map: each prefix ends with a backslash and points to a folder inside the plugin.
     *
     * @param list<string> $problems
     * @return array<string, string> Prefix => absolute directory.
     */
    private function autoload(mixed $autoload, string $directory, string $entry, array &$problems): array
    {
        $map = is_array($autoload) ? ($autoload['psr-4'] ?? null) : null;
        if (!is_array($autoload) || array_keys($autoload) !== ['psr-4'] || !is_array($map) || $map === [] || array_is_list($map)) {
            $problems[] = '"autoload" must be {"psr-4": {"Vendor\\\\Name\\\\": "src/"}}.';
            return [];
        }

        $result = [];
        foreach ($map as $prefix => $path) {
            $prefix = (string) $prefix;
            $resolved = is_string($path) ? realpath($directory . DIRECTORY_SEPARATOR . $path) : false;
            $root = realpath($directory);
            if (preg_match('/^(?:[A-Za-z_][A-Za-z0-9_]*\\\\)+$/', $prefix) !== 1) {
                $problems[] = "Autoload prefix \"{$prefix}\" must be a namespace ending with a backslash.";
            } elseif (str_starts_with($prefix, 'Chim\\')) {
                $problems[] = "Autoload prefix \"{$prefix}\" is reserved for chim itself.";
            } elseif ($resolved === false || !is_dir($resolved) || $root === false
                || ($resolved !== $root && !str_starts_with($resolved, $root . DIRECTORY_SEPARATOR))) {
                $problems[] = "Autoload folder for \"{$prefix}\" must exist inside the plugin folder.";
            } else {
                $result[$prefix] = $resolved;
            }
        }

        $covered = array_filter(array_keys($map), static fn ($prefix): bool => str_starts_with($entry, (string) $prefix));
        if ($entry !== '' && $covered === []) {
            $problems[] = '"entry" must be inside one of the autoload namespaces.';
        }

        return $result;
    }

    /**
     * Checks a map of plugin id => version range, used by "requires", "suggests" and "conflicts".
     *
     * @param array<string, mixed> $data
     * @param list<string> $problems
     * @return array<string, string>
     */
    private function rangeMap(array $data, string $field, string $ownId, array &$problems): array
    {
        $value = $data[$field] ?? [];
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $problems[] = "\"{$field}\" must map plugin ids to version ranges.";
            return [];
        }

        $result = [];
        if ($field === 'requires') {
            // Game files, script extender plugins and the game API level are checked by the game during its scan;
            // chim only checks their form (game_api_level in gameApiLevel()).
            $this->gameRequirements($value['game_files'] ?? null, 'game_files', self::MAX_REQUIRED_GAME_FILES, $problems);
            $this->gameRequirements($value['script_extender'] ?? null, 'script_extender', self::MAX_REQUIRED_SCRIPT_EXTENDER, $problems);
            if (array_key_exists('skse', $value)) {
                $problems[] = '"requires.skse" is not a field; list SKSE plugins in "requires.script_extender".';
            }
            unset($value['game_files'], $value['script_extender'], $value['skse'], $value['game_api_level']);
        }
        foreach ($value as $id => $range) {
            $id = (string) $id;
            if (preg_match(self::ID_PATTERN, $id) !== 1 || $id === $ownId) {
                $problems[] = "\"{$field}\" names \"{$id}\", which is not another plugin id.";
            } elseif (!is_string($range)) {
                $problems[] = "\"{$field}\" must give a version range for \"{$id}\".";
            } else {
                $this->checkRange($range, "{$field}.{$id}", $problems);
                $result[$id] = $range;
            }
        }

        return $result;
    }

    /**
     * Checks "requires.game_files" or "requires.script_extender": a list of names the game must have loaded.
     *
     * @param list<string> $problems
     */
    private function gameRequirements(mixed $names, string $key, int $max, array &$problems): void
    {
        if ($names === null) {
            return;
        }
        if (!is_array($names) || !array_is_list($names) || count($names) > $max) {
            $problems[] = "\"requires.{$key}\" must be a list of at most {$max} names.";
            return;
        }
        foreach ($names as $name) {
            $valid = is_string($name) && $name !== '' && strlen($name) <= 255
                && ($key !== 'game_files' || preg_match('/\.(esp|esm|esl)$/i', $name) === 1);
            if (!$valid) {
                $problems[] = "\"requires.{$key}\" lists " . json_encode($name) . ', which is not a '
                    . ($key === 'game_files' ? 'game file name ending in .esp, .esm or .esl.' : 'script extender plugin name.');
            }
        }
    }

    /**
     * Checks the declared settings: name, type, default of that type, and the fields each type takes.
     *
     * Besides "type" and "default" a setting may give "label" (at most 60 characters), "description" (at most 300),
     * "group" (its section in the settings form, at most 40), "ingame" (false leaves it out of the in-game form),
     * "visible_if" and "renamed_from" (checked against the other settings in relatedSettings()); integer and number
     * settings "min", "max" and "step"; string, text and secret settings "max_length" (1 to 8000); enum settings
     * "options" (1 to 200 texts of at most 40 characters) and "option_labels".
     *
     * @param list<string> $problems
     * @return array<string, array<string, mixed>>
     */
    private function settings(mixed $settings, array &$problems): array
    {
        if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            $problems[] = '"settings" must map setting names to declarations.';
            return [];
        }

        $result = [];
        foreach ($settings as $name => $setting) {
            $name = (string) $name;
            $where = "Setting \"{$name}\"";
            if (preg_match(self::SETTING_NAME_PATTERN, $name) !== 1) {
                $problems[] = "{$where} must be named in lowercase snake_case.";
                continue;
            }
            if (!is_array($setting) || !in_array($setting['type'] ?? null, self::SETTING_TYPES, true)) {
                $problems[] = "{$where} needs a \"type\": " . implode(', ', self::SETTING_TYPES) . '.';
                continue;
            }
            $before = count($problems);
            foreach (array_keys($setting) as $field) {
                if (!in_array($field, self::SETTING_FIELDS, true)) {
                    $problems[] = "{$where} has unknown field \"{$field}\".";
                }
            }
            $type = $setting['type'];
            // A secret, such as an API key, is typed in by the user; a value in the manifest would not be secret.
            if ($type === 'secret' && ($setting['default'] ?? '') !== '') {
                $problems[] = "{$where} is a secret: its \"default\" must be \"\".";
                continue;
            }
            if (!array_key_exists('default', $setting)) {
                $problems[] = "{$where} needs a \"default\".";
                continue;
            }
            $this->settingText($setting, 'label', self::MAX_SETTING_LABEL, $where, $problems);
            $this->settingText($setting, 'description', self::MAX_SETTING_DESCRIPTION, $where, $problems);
            $this->settingText($setting, 'group', self::MAX_SETTING_GROUP, $where, $problems);
            if (array_key_exists('ingame', $setting) && !is_bool($setting['ingame'])) {
                $problems[] = "{$where} must give \"ingame\" as true or false.";
            }
            $numeric = in_array($type, ['integer', 'number'], true);
            $bound = static fn (mixed $value): bool => $type === 'integer' ? is_int($value) : is_int($value) || is_float($value);
            if (array_key_exists('min', $setting) || array_key_exists('max', $setting)) {
                if (!$numeric || (array_key_exists('min', $setting) && !$bound($setting['min']))
                    || (array_key_exists('max', $setting) && !$bound($setting['max']))
                    || (isset($setting['min'], $setting['max']) && $setting['min'] > $setting['max'])) {
                    $problems[] = "{$where}: \"min\" and \"max\" are for integer and number settings, as numbers of that type with min at most max.";
                }
            }
            if (array_key_exists('step', $setting) && (!$numeric || !$bound($setting['step']) || $setting['step'] <= 0)) {
                $problems[] = "{$where}: \"step\" is for integer and number settings, as a number of that type above 0.";
            }
            if (array_key_exists('max_length', $setting)) {
                $maxLength = $setting['max_length'];
                if (!isset(PluginSettings::DEFAULT_MAX_LENGTH[$type]) || !is_int($maxLength) || $maxLength < 1
                    || $maxLength > PluginSettings::MAX_MAX_LENGTH) {
                    $problems[] = "{$where}: \"max_length\" is for string, text and secret settings, as a whole number from 1 to "
                        . PluginSettings::MAX_MAX_LENGTH . '.';
                }
            }
            $this->settingOptions($setting, $where, $problems);
            if (count($problems) !== $before) {
                continue;
            }
            if (PluginSettings::problem($setting['default'], $setting) !== null) {
                $limit = PluginSettings::maxLength($setting);
                $problems[] = "{$where} has a default that is not a {$type}" . ($limit !== null ? " of at most {$limit} characters" : '') . '.';
                continue;
            }
            $result[$name] = $setting;
        }
        $this->relatedSettings($result, $problems);

        return $result;
    }

    /**
     * Notes a problem when an optional text field of a setting is not a non-empty text of at most $maxLength characters.
     *
     * @param array<string, mixed> $setting
     * @param list<string> $problems
     */
    private function settingText(array $setting, string $field, int $maxLength, string $where, array &$problems): void
    {
        if (!array_key_exists($field, $setting)) {
            return;
        }
        $value = $setting[$field];
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $maxLength) {
            $problems[] = "{$where} must give \"{$field}\" as a text of 1 to {$maxLength} characters.";
        }
    }

    /**
     * Checks "options" and "option_labels": an enum needs 1 to 200 unique texts of at most 40 characters, and each
     * option label (at most 60 characters) names one of them; other types take neither.
     *
     * @param array<string, mixed> $setting
     * @param list<string> $problems
     */
    private function settingOptions(array $setting, string $where, array &$problems): void
    {
        $options = $setting['options'] ?? null;
        if ($setting['type'] !== 'enum') {
            if (array_key_exists('options', $setting) || array_key_exists('option_labels', $setting)) {
                $problems[] = "{$where}: \"options\" and \"option_labels\" are for enum settings.";
            }
            return;
        }
        $valid = is_array($options) && $options !== [] && array_is_list($options) && count($options) <= self::MAX_SETTING_OPTIONS
            && count(array_unique($options, SORT_REGULAR)) === count($options)
            && array_filter($options, static fn (mixed $option): bool => is_string($option) && $option !== ''
                && mb_strlen($option) <= self::MAX_SETTING_OPTION) === $options;
        if (!$valid) {
            $problems[] = "{$where} needs \"options\": a list of 1 to " . self::MAX_SETTING_OPTIONS . ' unique texts of at most '
                . self::MAX_SETTING_OPTION . ' characters.';
            return;
        }
        if (!array_key_exists('option_labels', $setting)) {
            return;
        }
        $labels = $setting['option_labels'];
        if (!is_array($labels) || ($labels !== [] && array_is_list($labels))) {
            $problems[] = "{$where} must give \"option_labels\" as an object from option to label.";
            return;
        }
        foreach ($labels as $option => $label) {
            if (!in_array((string) $option, $options, true)) {
                $problems[] = "{$where}: \"option_labels\" names \"{$option}\", which is not one of its options.";
            } elseif (!is_string($label) || trim($label) === '' || mb_strlen($label) > self::MAX_SETTING_LABEL) {
                $problems[] = "{$where}: the label of \"{$option}\" must be a text of 1 to " . self::MAX_SETTING_LABEL . ' characters.';
            }
        }
    }

    /**
     * Checks the fields that name other settings: "visible_if" and "renamed_from".
     *
     * "visible_if" is {"setting": <name>, "equals": <value>} or {"setting": <name>, "in": [<values>]}: the setting
     * shows only while another declared boolean or enum setting has that value. It cannot name itself or a setting
     * that has its own "visible_if" (one level only), and a setting shown in game cannot depend on one hidden there.
     * "renamed_from" lists up to 8 old names of the setting, which are no longer declared and belong to it alone.
     *
     * @param array<string, array<string, mixed>> $settings The settings checked so far; a refused one is removed.
     * @param list<string> $problems
     */
    private function relatedSettings(array &$settings, array &$problems): void
    {
        $oldNames = [];
        $refused = [];
        foreach ($settings as $name => $setting) {
            $where = "Setting \"{$name}\"";
            $before = count($problems);
            if (array_key_exists('visible_if', $setting)) {
                $rule = $setting['visible_if'];
                $target = is_array($rule) && is_string($rule['setting'] ?? null) ? $settings[$rule['setting']] ?? null : null;
                $keys = is_array($rule) ? array_keys($rule) : [];
                sort($keys);
                if ($target === null || !in_array($keys, [['equals', 'setting'], ['in', 'setting']], true)) {
                    $problems[] = "{$where} must give \"visible_if\" as {\"setting\": \"<another setting>\", \"equals\": <value>}"
                        . ' or {"setting": "<another setting>", "in": [<values>]}.';
                } elseif ($rule['setting'] === $name || array_key_exists('visible_if', $target)
                    || !in_array($target['type'], ['boolean', 'enum'], true)) {
                    $problems[] = "{$where}: \"visible_if\" must name another boolean or enum setting that has no \"visible_if\" itself.";
                } elseif (($setting['ingame'] ?? true) !== false && ($target['ingame'] ?? true) === false) {
                    $problems[] = "{$where} is shown in game, so the setting its \"visible_if\" names must be too.";
                } else {
                    $values = array_key_exists('equals', $rule) ? [$rule['equals']] : $rule['in'];
                    $fit = is_array($values) && $values !== [] && array_is_list($values)
                        && array_filter($values, static fn (mixed $value): bool => PluginSettings::fits($value, $target)) === $values;
                    if (!$fit) {
                        $problems[] = "{$where}: the values in its \"visible_if\" must be values \"{$rule['setting']}\" can take.";
                    }
                }
            }
            if (array_key_exists('renamed_from', $setting)) {
                $old = $setting['renamed_from'];
                $valid = is_array($old) && $old !== [] && array_is_list($old) && count($old) <= self::MAX_RENAMED_FROM
                    && count(array_unique($old, SORT_REGULAR)) === count($old)
                    && array_filter($old, static fn (mixed $key): bool => is_string($key) && preg_match(self::SETTING_NAME_PATTERN, $key) === 1
                        && !array_key_exists($key, $settings)) === $old;
                if (!$valid) {
                    $problems[] = "{$where} must give \"renamed_from\" as a list of 1 to " . self::MAX_RENAMED_FROM
                        . ' old setting names that are no longer declared.';
                } else {
                    foreach ($old as $key) {
                        if (isset($oldNames[$key])) {
                            $problems[] = "{$where} and \"{$oldNames[$key]}\" both list \"{$key}\" in \"renamed_from\".";
                        }
                        $oldNames[$key] = $name;
                    }
                }
            }
            if (count($problems) !== $before) {
                $refused[] = $name;
            }
        }
        foreach ($refused as $name) {
            unset($settings[$name]);
        }
    }

    /**
     * Checks "ingame_page": an .html or .htm file in the plugin's ingame/ folder, the page the in-game Plugins window
     * shows for the plugin instead of its settings form. The game loads it from the plugin's mod folder; chim only
     * checks that it is there and stays inside the folder.
     *
     * Returns the path relative to the plugin folder, or null when the manifest has none.
     *
     * @param list<string> $problems
     */
    private function ingamePage(mixed $page, string $directory, array &$problems): ?string
    {
        if ($page === null) {
            return null;
        }
        $root = realpath($directory);
        $file = is_string($page) && preg_match(self::INGAME_PAGE_PATTERN, $page) === 1 && $root !== false
            ? realpath($root . DIRECTORY_SEPARATOR . $page)
            : false;
        $folder = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . self::INGAME_FOLDER);
        if ($file === false || $folder === false || !is_file($file) || !str_starts_with($file, $folder . DIRECTORY_SEPARATOR)) {
            $problems[] = '"ingame_page" must name an .html file in the plugin\'s ingame/ folder, such as "ingame/index.html".';
            return null;
        }

        return $page;
    }

    /**
     * Checks "image": a PNG, JPEG, WebP or GIF file under assets/, at most 1 MiB, that the Server Plugins
     * page shows as the plugin's picture.
     *
     * Returns the path relative to the plugin folder, or null when the manifest has no image.
     *
     * @param list<string> $problems
     */
    private function image(mixed $image, string $directory, array &$problems): ?string
    {
        if ($image === null) {
            return null;
        }
        $root = realpath($directory);
        $file = is_string($image) && preg_match(self::IMAGE_PATH_PATTERN, $image) === 1 && !str_contains($image, '..') && $root !== false
            ? realpath($root . DIRECTORY_SEPARATOR . $image)
            : false;
        if ($file === false || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || filesize($file) > self::MAX_IMAGE_BYTES) {
            $problems[] = '"image" must name a .png, .jpg, .jpeg, .webp or .gif file under assets/ of at most 1 MiB.';
            return null;
        }

        return $image;
    }

    /**
     * Returns "web" when the plugin has a web/ folder, whose files are served at /ui/plugin/<id>/web/, or null.
     */
    private function web(string $directory): ?string
    {
        $root = realpath($directory);
        $folder = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . self::WEB_FOLDER);

        return $folder !== false && is_dir($folder) && str_starts_with($folder, $root . DIRECTORY_SEPARATOR) ? self::WEB_FOLDER : null;
    }

    /**
     * Checks "page": the plugin's one page, which Server Plugins opens, served from its web/ folder.
     *
     * {"title", "url", "icon", "frame"}: the title (1 to 60 characters) is required; url names a file or folder in
     * web/ ("web/" by default, which serves its index file); icon is one emoji; frame is "shell" (the default: the
     * page sits inside chim's page shell) or "none" (the page is the whole document). Returns the checked page with
     * its url as the path below web/ ("" for the folder itself), or null when there is none.
     *
     * @param list<string> $problems
     * @return array{title: string, url: string, frame: string, icon: string}|null
     */
    private function page(mixed $page, string $directory, ?string $web, array &$problems): ?array
    {
        if ($page === null) {
            return null;
        }
        if (!is_array($page) || array_is_list($page)) {
            $problems[] = '"page" must be an object with a "title" and, optionally, "url", "icon" and "frame".';
            return null;
        }
        $before = count($problems);
        foreach (array_keys($page) as $field) {
            if (!in_array($field, self::PAGE_FIELDS, true)) {
                $problems[] = "\"page\" has unknown field \"{$field}\".";
            }
        }
        $title = $page['title'] ?? null;
        if (!is_string($title) || trim($title) === '' || mb_strlen($title) > 60) {
            $problems[] = '"page" needs a "title" of 1 to 60 characters.';
        }
        $webFolder = $web === null ? false : realpath($directory . DIRECTORY_SEPARATOR . $web);
        $url = $this->pageUrl($page['url'] ?? self::WEB_FOLDER . '/', $web, $webFolder);
        if ($url === null) {
            $problems[] = '"page" needs a "url" inside the plugin\'s web/ folder, such as "web/index.php".';
        }
        $frame = $page['frame'] ?? 'shell';
        if (!in_array($frame, self::PAGE_FRAMES, true)) {
            $problems[] = '"page" must give "frame" as ' . implode(' or ', self::PAGE_FRAMES) . '.';
        }
        $icon = $page['icon'] ?? self::DEFAULT_PAGE_ICON;
        if (!is_string($icon) || $icon === '' || mb_strlen($icon) > 8 || preg_match('/[\p{L}\p{N}\s]/u', $icon) === 1) {
            $problems[] = '"page" must give "icon" as one emoji.';
        }
        if (count($problems) !== $before) {
            return null;
        }

        return ['title' => $title, 'url' => $url, 'frame' => $frame, 'icon' => $icon];
    }

    /**
     * Checks "npc_tab": the plugin's tab in the core NPC editor, a page from its web/ folder.
     *
     * {"title", "url", "icon"}: the title (1 to 30 characters) and url (a file or folder in web/) are required; icon is
     * one emoji. Returns the checked tab with its url as the path below web/, or null when there is none.
     *
     * @param list<string> $problems
     * @return array{title: string, url: string, icon: string}|null
     */
    private function npcTab(mixed $tab, string $directory, ?string $web, array &$problems): ?array
    {
        if ($tab === null) {
            return null;
        }
        if (!is_array($tab) || array_is_list($tab)) {
            $problems[] = '"npc_tab" must be an object with a "title", a "url" and, optionally, an "icon".';
            return null;
        }
        $before = count($problems);
        foreach (array_keys($tab) as $field) {
            if (!in_array($field, self::NPC_TAB_FIELDS, true)) {
                $problems[] = "\"npc_tab\" has unknown field \"{$field}\".";
            }
        }
        $title = $tab['title'] ?? null;
        if (!is_string($title) || trim($title) === '' || mb_strlen($title) > self::MAX_NPC_TAB_TITLE) {
            $problems[] = '"npc_tab" needs a "title" of 1 to ' . self::MAX_NPC_TAB_TITLE . ' characters.';
        }
        $webFolder = $web === null ? false : realpath($directory . DIRECTORY_SEPARATOR . $web);
        $url = $this->pageUrl($tab['url'] ?? null, $web, $webFolder);
        if ($url === null) {
            $problems[] = '"npc_tab" needs a "url" inside the plugin\'s web/ folder, such as "web/npc.php".';
        }
        $icon = $tab['icon'] ?? self::DEFAULT_PAGE_ICON;
        if (!is_string($icon) || $icon === '' || mb_strlen($icon) > 8 || preg_match('/[\p{L}\p{N}\s]/u', $icon) === 1) {
            $problems[] = '"npc_tab" must give "icon" as one emoji.';
        }
        if (count($problems) !== $before) {
            return null;
        }

        return ['title' => trim($title), 'url' => $url, 'icon' => $icon];
    }

    /**
     * Turns a page "url" such as "web/index.php" into its path below the web folder, or null when it is not inside it.
     *
     * "web" and "web/" name the folder itself (""), which serves its index file.
     *
     * @param string|false $webFolder The web folder's real path, or false when there is none.
     */
    private function pageUrl(mixed $url, ?string $web, string|false $webFolder): ?string
    {
        if (!is_string($url) || $web === null || $webFolder === false) {
            return null;
        }
        $url = rtrim($url, '/');
        if ($url === $web) {
            return '';
        }
        $below = str_starts_with($url, $web . '/') ? substr($url, strlen($web) + 1) : null;
        if ($below === null || preg_match(self::PLAIN_PATH_PATTERN, $below) !== 1) {
            return null;
        }
        $target = realpath($webFolder . DIRECTORY_SEPARATOR . $below);
        if ($target === false || !str_starts_with($target, $webFolder . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $below;
    }

    /**
     * Checks "actions": every action the plugin offers, by wire name, with its behaviour, and fills in the defaults.
     *
     * An action registered with action() must have an entry here; {} keeps every default. cooldown_seconds is 0 to
     * 86,400, cooldown_scope actor (the default) or all, available_to a non-empty list of npc, follower and narrator,
     * confirmation none or ask, and game.script a game script name.
     *
     * @param list<string> $problems
     * @return array<string, array{cooldown_seconds: int, cooldown_scope: string, available_to: list<string>, confirmation: string, script: ?string}>
     */
    private function actions(mixed $actions, array &$problems): array
    {
        if (!is_array($actions) || ($actions !== [] && array_is_list($actions))) {
            $problems[] = '"actions" must map action wire names to declarations.';
            return [];
        }
        if (count($actions) > self::MAX_ACTIONS) {
            $problems[] = '"actions" may declare at most ' . self::MAX_ACTIONS . ' actions.';
            return [];
        }
        $checked = [];
        foreach ($actions as $name => $declaration) {
            $name = (string) $name;
            $where = "Action \"{$name}\"";
            if (preg_match(self::ACTION_PATTERN, $name) !== 1) {
                $problems[] = "{$where} must start with a letter and hold only letters, digits and underscores.";
                continue;
            }
            if (!is_array($declaration) || ($declaration !== [] && array_is_list($declaration))) {
                $problems[] = "{$where} must be an object.";
                continue;
            }
            foreach (array_keys($declaration) as $field) {
                if (!in_array($field, self::ACTION_FIELDS, true)) {
                    $problems[] = "{$where} has unknown field \"{$field}\".";
                }
            }
            $cooldown = $declaration['cooldown_seconds'] ?? 0;
            if (!is_int($cooldown) || $cooldown < 0 || $cooldown > self::MAX_ACTION_COOLDOWN) {
                $problems[] = "{$where} needs \"cooldown_seconds\" from 0 to " . self::MAX_ACTION_COOLDOWN . '.';
            }
            $scope = $declaration['cooldown_scope'] ?? 'actor';
            if (!in_array($scope, self::ACTION_COOLDOWN_SCOPES, true)) {
                $problems[] = "{$where} needs \"cooldown_scope\" to be one of: " . implode(', ', self::ACTION_COOLDOWN_SCOPES) . '.';
            }
            $audience = $declaration['available_to'] ?? ['npc', 'follower'];
            if (!is_array($audience) || $audience === [] || !array_is_list($audience)
                || array_diff($audience, self::ACTION_AUDIENCES) !== [] || count(array_unique($audience)) !== count($audience)) {
                $problems[] = "{$where} needs \"available_to\" as a list of unique values from: " . implode(', ', self::ACTION_AUDIENCES) . '.';
                $audience = ['npc', 'follower'];
            }
            $confirmation = $declaration['confirmation'] ?? 'none';
            if (!in_array($confirmation, self::ACTION_CONFIRMATIONS, true)) {
                $problems[] = "{$where} needs \"confirmation\" to be one of: " . implode(', ', self::ACTION_CONFIRMATIONS) . '.';
            }
            $script = null;
            if (array_key_exists('game', $declaration)) {
                $game = $declaration['game'];
                if (!is_array($game) || array_keys($game) !== ['script'] || !is_string($game['script'])
                    || preg_match(self::SCRIPT_PATTERN, $game['script']) !== 1) {
                    $problems[] = "{$where} needs \"game\" as {\"script\": \"<Papyrus script name>\"}.";
                } else {
                    $script = $game['script'];
                }
            }
            $checked[$name] = [
                'cooldown_seconds' => is_int($cooldown) ? $cooldown : 0,
                'cooldown_scope' => is_string($scope) && in_array($scope, self::ACTION_COOLDOWN_SCOPES, true) ? $scope : 'actor',
                'available_to' => array_values($audience),
                'confirmation' => is_string($confirmation) ? $confirmation : 'none',
                'script' => $script,
            ];
        }

        return $checked;
    }

    /**
     * Checks "workers": every background worker the plugin adds, by name, with its run settings.
     *
     * A worker registered with worker() must have an entry here; {} keeps the defaults. A worker with
     * interval_seconds (5 to 86,400) runs on that interval, whatever its last run found; others keep the supervisor's
     * usual wait. "kind" is "scheduled" (the default) or "persistent", a worker the supervisor keeps running in its
     * own process and restarts when it exits; it takes no interval_seconds.
     *
     * @param list<string> $problems
     * @return array{0: array<string, int>, 1: list<string>, 2: list<string>} Worker name => interval in seconds, the
     *     persistent workers, and every checked worker name.
     */
    private function workers(mixed $workers, array &$problems): array
    {
        if (!is_array($workers) || ($workers !== [] && array_is_list($workers))) {
            $problems[] = '"workers" must map worker names to settings.';
            return [[], [], []];
        }
        $intervals = [];
        $persistent = [];
        $names = [];
        foreach ($workers as $name => $declaration) {
            $name = (string) $name;
            $where = "Worker \"{$name}\"";
            if (preg_match(self::WORKER_PATTERN, $name) !== 1 || strlen($name) > 64) {
                $problems[] = "{$where} must be lowercase words joined by hyphens.";
                continue;
            }
            if (!is_array($declaration) || array_diff(array_keys($declaration), self::WORKER_FIELDS) !== []) {
                $problems[] = "{$where} may hold only \"interval_seconds\" and \"kind\".";
                continue;
            }
            $kind = $declaration['kind'] ?? 'scheduled';
            if (!in_array($kind, self::WORKER_KINDS, true)) {
                $problems[] = "{$where} needs \"kind\" to be one of: " . implode(', ', self::WORKER_KINDS) . '.';
                continue;
            }
            $interval = $declaration['interval_seconds'] ?? null;
            if ($kind === 'persistent') {
                if ($interval !== null) {
                    $problems[] = "{$where} is persistent, so it takes no \"interval_seconds\".";
                    continue;
                }
                $persistent[] = $name;
                $names[] = $name;
                continue;
            }
            if ($interval !== null && (!is_int($interval) || $interval < self::MIN_WORKER_INTERVAL || $interval > self::MAX_WORKER_INTERVAL)) {
                $problems[] = "{$where} needs \"interval_seconds\" from " . self::MIN_WORKER_INTERVAL . ' to ' . self::MAX_WORKER_INTERVAL . '.';
                continue;
            }
            if ($interval !== null) {
                $intervals[$name] = $interval;
            }
            $names[] = $name;
        }

        return [$intervals, $persistent, $names];
    }

    /**
     * Checks "event_types": the context event types the plugin adds, each with its payload fields.
     *
     * Each type is switched on or off for prompts by the boolean setting include_<name>. chim adds that setting
     * (on by default) when the manifest leaves it out; one the manifest declares must be a boolean. Only checked
     * declarations are returned, in a fixed shape.
     *
     * @param array<string, array<string, mixed>> $settings The checked settings; the derived switches are added here.
     * @param list<string> $problems
     * @return array<string, array{description: string, fields: array<string, array<string, mixed>>, roles: list<string>, visible_to_npcs: bool, lifetime_hours: int|float|null, text_template: string|null}>
     */
    private function eventTypes(mixed $eventTypes, array &$settings, array &$problems): array
    {
        if (!is_array($eventTypes) || ($eventTypes !== [] && array_is_list($eventTypes))) {
            $problems[] = '"event_types" must map event type names to declarations.';
            return [];
        }
        if (count($eventTypes) > self::MAX_EVENT_TYPES) {
            $problems[] = '"event_types" may declare at most ' . self::MAX_EVENT_TYPES . ' event types.';
            return [];
        }

        $result = [];
        foreach ($eventTypes as $name => $declaration) {
            $name = (string) $name;
            $where = "Event type \"{$name}\"";
            $before = count($problems);
            if (preg_match(self::EVENT_NAME_PATTERN, $name) !== 1) {
                $problems[] = "{$where} must be named in lowercase snake_case, at most 32 characters.";
                continue;
            }
            if (!is_array($declaration) || ($declaration !== [] && array_is_list($declaration))) {
                $problems[] = "{$where} must be an object with a \"description\".";
                continue;
            }
            foreach (array_keys($declaration) as $field) {
                if (!in_array($field, self::EVENT_TYPE_FIELDS, true)) {
                    $problems[] = "{$where} has unknown field \"{$field}\".";
                }
            }
            $description = $declaration['description'] ?? null;
            if (!is_string($description) || trim($description) === '' || strlen($description) > 500) {
                $problems[] = "{$where} needs a \"description\": a text of at most 500 characters.";
            }
            $roles = $declaration['roles'] ?? [];
            if (!is_array($roles) || !array_is_list($roles) || count($roles) > self::MAX_EVENT_ROLES
                || array_filter($roles, static fn (mixed $role): bool => is_string($role) && preg_match(self::EVENT_ROLE_PATTERN, $role) === 1) !== $roles) {
                $problems[] = "{$where} must give \"roles\" as a list of at most " . self::MAX_EVENT_ROLES . ' lowercase words, such as "actor".';
            }
            if (array_key_exists('visible_to_npcs', $declaration) && !is_bool($declaration['visible_to_npcs'])) {
                $problems[] = "{$where} must give \"visible_to_npcs\" as true or false.";
            }
            $lifetime = $declaration['lifetime_hours'] ?? null;
            if ($lifetime !== null && ((!is_int($lifetime) && !is_float($lifetime)) || $lifetime <= 0 || $lifetime > EventTypeDefinition::MAX_LIFETIME_HOURS)) {
                $problems[] = "{$where} must give \"lifetime_hours\" as a number above 0 and at most " . EventTypeDefinition::MAX_LIFETIME_HOURS . '.';
            }
            $switch = EventTypeDefinition::includeSettingName($name);
            if (!array_key_exists($switch, $settings)) {
                $settings[$switch] = [
                    'type' => 'boolean',
                    'default' => true,
                    'label' => 'Show "' . PluginSettings::labelOf($name) . '" Events In Prompts',
                    'group' => PluginSettings::EVENT_SWITCH_GROUP,
                ];
            } elseif (($settings[$switch]['type'] ?? null) !== 'boolean') {
                $problems[] = "{$where} has a setting \"{$switch}\", its switch for prompts, that is not a boolean.";
            }
            $fields = $this->eventFields($declaration['fields'] ?? [], $where, $problems);
            // The Markdown line the server writes when the game sends no "text".
            $template = $declaration['text_template'] ?? null;
            if ($template !== null && is_array($roles)) {
                EventTypeDefinition::checkTextTemplate($template, array_keys($fields), $roles, $where, $problems);
            }
            if (count($problems) === $before) {
                $result[$name] = [
                    'description' => $description,
                    'fields' => $fields,
                    'roles' => $roles,
                    'visible_to_npcs' => $declaration['visible_to_npcs'] ?? true,
                    'lifetime_hours' => $lifetime,
                    'text_template' => $template,
                ];
            }
        }
        return $result;
    }

    /**
     * Checks the payload fields of one declared event type: name, type, and options for enums.
     *
     * "text" is not declared: every plugin event carries it as its
     * narrative line, and chim checks it itself.
     *
     * @param list<string> $problems
     * @return array<string, array<string, mixed>> Field name => checked declaration.
     */
    private function eventFields(mixed $fields, string $where, array &$problems): array
    {
        if (!is_array($fields) || ($fields !== [] && array_is_list($fields)) || count($fields) > self::MAX_EVENT_FIELDS) {
            $problems[] = "{$where} must give \"fields\" as an object of at most " . self::MAX_EVENT_FIELDS . ' field declarations.';
            return [];
        }

        $result = [];
        foreach ($fields as $name => $field) {
            $name = (string) $name;
            $whereField = "{$where}, field \"{$name}\"";
            if (preg_match(self::EVENT_NAME_PATTERN, $name) !== 1 || $name === EventTypeDefinition::TEXT_FIELD) {
                $problems[] = "{$whereField} must be named in lowercase snake_case, and \"text\" is always there already.";
                continue;
            }
            if (!is_array($field) || !in_array($field['type'] ?? null, EventTypeDefinition::FIELD_TYPES, true)) {
                $problems[] = "{$whereField} needs a \"type\": " . implode(', ', EventTypeDefinition::FIELD_TYPES) . '.';
                continue;
            }
            $before = count($problems);
            foreach (array_keys($field) as $key) {
                if (!in_array($key, self::EVENT_FIELD_FIELDS, true)) {
                    $problems[] = "{$whereField} has unknown field \"{$key}\".";
                }
            }
            if (array_key_exists('required', $field) && !is_bool($field['required'])) {
                $problems[] = "{$whereField} must give \"required\" as true or false.";
            }
            if (array_key_exists('description', $field) && (!is_string($field['description']) || strlen($field['description']) > 300)) {
                $problems[] = "{$whereField} must give \"description\" as a text of at most 300 characters.";
            }
            $options = $field['options'] ?? [];
            $validOptions = is_array($options) && array_is_list($options) && count($options) <= self::MAX_EVENT_OPTIONS
                && array_filter($options, static fn (mixed $option): bool => is_string($option) && $option !== '' && strlen($option) <= 64) === $options;
            if ($field['type'] === 'enum' && (!$validOptions || $options === [])) {
                $problems[] = "{$whereField} needs \"options\": a list of 1 to " . self::MAX_EVENT_OPTIONS . ' texts.';
            } elseif ($field['type'] !== 'enum' && array_key_exists('options', $field)) {
                $problems[] = "{$whereField} has \"options\" but is not an enum.";
            }
            if (count($problems) === $before) {
                $result[$name] = $field;
            }
        }

        return $result;
    }
}
