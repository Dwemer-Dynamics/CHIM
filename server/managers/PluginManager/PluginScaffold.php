<?php

/**
 * Writes the skeleton of a new two-half plugin for "php bin/plugins.php new".
 *
 * The skeleton is a mod folder: the server half under CHIM/Plugins/<id>/ (manifest with
 * homepage and image stubs, entry class, README and a cover placeholder), an optional Papyrus game half under
 * Scripts/Source/, and a build.ps1 that checks the folder with "pack", can compile the Papyrus scripts (-Compile)
 * and copies the mod into an MO2 mods folder, optionally zipped (-Zip). Each part chosen with --with adds its
 * manifest entries and one working handler, so the result loads as it is, and nothing more: a section-only plugin
 * is a manifest and an entry class. The notes table (migrations/) and its save.loaded cleanup come only with the
 * parts that keep notes (event, page, worker). The page part is the plugin's one page, served from web/ inside
 * chim's page shell, for its own UI: Server Plugins and the in-game Plugins window draw the settings from the
 * manifest. Setting labels and groups are in Title Case, so "pack" prints no label warnings. The npc_tab part is the plugin's tab in the NPC editor: web/npc.php loads
 * and saves a per-NPC note through the plugin's own routes. Nothing is written into chim's own plugins/ folder or the
 * plugin store.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Lib\GameProfile;
use Chim\Managers\PluginManager\Api\PluginApi;
use Chim\Managers\PluginManager\Api\Hooks;
use InvalidArgumentException;
use RuntimeException;

final class PluginScaffold
{
    // The parts "--with" accepts, in the order the manifest lists what they add.
    public const PARTS = ['section', 'action', 'page', 'npc_tab', 'event', 'worker', 'papyrus'];

    public const SCHEMA_URL = 'https://raw.githubusercontent.com/Dwemer-Dynamics/CHIM/dev/client/docs/plugins/plugin.schema.json';
    // Where the server half sits inside a game mod, as the game syncs it (the same folder for every game).
    private const PLUGINS_PATH = 'CHIM/Plugins';

    private readonly string $pascal;
    private readonly string $snake;
    private readonly string $name;
    /** @var list<string> */
    private readonly array $parts;

    /**
     * Checks the id and the parts; papyrus brings event along, because its script sends the "noticed" event.
     *
     * @param list<string> $parts Any of PARTS.
     * @throws InvalidArgumentException When the id or a part is not acceptable.
     */
    public function __construct(private readonly string $id, array $parts)
    {
        if (preg_match(PluginApi::ID_PATTERN, $id) !== 1 || strlen($id) > PluginApi::MAX_ID_LENGTH) {
            throw new InvalidArgumentException("'{$id}' is not a plugin id: use lowercase words joined by hyphens, such as my-mod.");
        }
        $unknown = array_diff($parts, self::PARTS);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown --with part ' . implode(', ', $unknown) . '. Use ' . implode(', ', self::PARTS) . '.');
        }
        if (in_array('papyrus', $parts, true)) {
            $parts[] = 'event';
        }
        $this->parts = array_values(array_intersect(self::PARTS, $parts));
        $words = explode('-', $id);
        $this->pascal = implode('', array_map('ucfirst', $words));
        $this->snake = implode('_', $words);
        $this->name = implode(' ', array_map('ucfirst', $words));
    }

    /**
     * Returns the parts the skeleton will have, papyrus's event included.
     *
     * @return list<string>
     */
    public function parts(): array
    {
        return $this->parts;
    }

    /**
     * Writes the skeleton into <$targetDirectory>/<id>/ and returns the paths written, relative to that folder.
     *
     * The target folder must not hold a folder of that id yet, so nothing an author wrote is overwritten.
     *
     * @return list<string>
     * @throws RuntimeException When the folder exists or a file cannot be written.
     */
    public function write(string $targetDirectory): array
    {
        $root = rtrim($targetDirectory, '/\\') . DIRECTORY_SEPARATOR . $this->id;
        if (file_exists($root)) {
            throw new RuntimeException("{$root} already exists; choose another folder or id.");
        }

        $written = [];
        foreach ($this->files() as $path => $content) {
            $file = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
            $folder = dirname($file);
            if (!is_dir($folder) && !mkdir($folder, 0775, true) && !is_dir($folder)) {
                throw new RuntimeException("Cannot create {$folder}.");
            }
            if (file_put_contents($file, $content) === false) {
                throw new RuntimeException("Cannot write {$file}.");
            }
            $written[] = $path;
        }

        return $written;
    }

    /**
     * Returns the server half's folder inside the skeleton, relative to the skeleton root.
     */
    public function pluginPath(): string
    {
        return self::PLUGINS_PATH . '/' . $this->id;
    }

    /**
     * Builds every file of the skeleton, by path relative to its root.
     *
     * @return array<string, string>
     */
    private function files(): array
    {
        $server = $this->pluginPath();
        $files = [
            "{$server}/plugin.json" => json_encode($this->manifest(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
            "{$server}/src/{$this->pascal}Plugin.php" => $this->entryClass(),
            // A placeholder picture for the Server Plugins card (manifest "image"); replace it with your own.
            "{$server}/assets/cover.png" => (string) base64_decode(self::COVER_PNG),
            "{$server}/README.md" => $this->readme(),
            'build.ps1' => $this->fill(self::BUILD_SCRIPT),
        ];
        if ($this->keepsNotes()) {
            $files["{$server}/migrations/0001_init.sql"] = $this->fill(self::MIGRATION);
            $files["{$server}/migrations/0001_init.down.sql"] = $this->fill(self::MIGRATION_DOWN);
        }
        if ($this->has('action')) {
            $files["{$server}/src/{$this->pascal}Action.php"] = $this->fill(self::ACTION_CLASS);
        }
        if ($this->has('worker')) {
            $files["{$server}/src/{$this->pascal}Worker.php"] = $this->fill(self::WORKER_CLASS);
        }
        if ($this->has('page')) {
            $files["{$server}/web/index.php"] = $this->fill(self::WEB_INDEX);
            $files["{$server}/web/style.css"] = $this->fill(self::WEB_STYLE);
        }
        if ($this->has('npc_tab')) {
            $files["{$server}/web/npc.php"] = $this->fill(self::WEB_NPC_TAB);
        }
        if ($this->has('papyrus')) {
            $files["Scripts/Source/{$this->pascal}Chim.psc"] = $this->fill(self::PAPYRUS_SCRIPT);
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * Builds plugin.json: identity and autoload, then the hooks, settings and objects of each part.
     *
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        $hooks = $this->keepsNotes() ? [Hooks::SAVE_LOADED] : [];
        $settings = [];
        $extra = [];

        if ($this->has('section') || $this->has('action')) {
            $hooks[] = Hooks::DIALOGUE_CONTEXT_SECTIONS;
        }
        if ($this->has('section')) {
            $settings['prompt_line'] = [
                'type' => 'string',
                'default' => "TODO: one line every NPC prompt shows for {$this->name}.",
                'label' => 'Line Added To NPC Prompts',
                'group' => 'Prompts',
            ];
        }
        if ($this->has('papyrus')) {
            // chim.dll calls the script's global OnChimGameLoaded() after every load; it registers the mod events.
            $extra['load_script'] = "{$this->pascal}Chim";
        }
        if ($this->has('action')) {
            $action = ['cooldown_seconds' => 60, 'available_to' => ['npc', 'follower'], 'confirmation' => 'none'];
            if ($this->has('papyrus')) {
                $action['game'] = ['script' => "{$this->pascal}Chim"];
                $hooks[] = Hooks::PLUGIN_ACTION_COMPLETED;
            }
            $extra['actions'] = [$this->actionName() => $action];
        }
        if ($this->has('page')) {
            // The one page Server Plugins opens: web/index.php inside chim's page shell.
            $extra['page'] = ['title' => $this->name, 'url' => 'web/index.php', 'icon' => '🧩'];
        }
        if ($this->has('npc_tab')) {
            // The tab chim's NPC editor shows for the open NPC: web/npc.php?character_id=<id>.
            $extra['npc_tab'] = ['title' => mb_substr($this->name, 0, 30), 'url' => 'web/npc.php', 'icon' => '🧩'];
        }
        if ($this->has('event')) {
            $hooks[] = Hooks::GAME_EVENT_RECORDED;
            // chim adds the include_noticed switch for prompts by itself.
            $extra['event_types'] = ['noticed' => [
                'description' => "Something {$this->name} noticed in the game.",
                'fields' => ['what' => ['type' => 'string', 'description' => 'What was noticed, in a few words.']],
                'roles' => ['witness'],
                'lifetime_hours' => 24,
            ]];
        }
        if ($this->has('worker')) {
            $settings['keep_days'] = ['type' => 'integer', 'default' => 30, 'label' => 'Keep Notes For (Real Days)', 'group' => 'Notes'];
            $extra['workers'] = ["{$this->id}-tidy" => ['interval_seconds' => 3600]];
        }

        $manifest = [
            '$schema' => self::SCHEMA_URL,
            'id' => $this->id,
            'name' => $this->name,
            'version' => '0.1.0',
            'description' => "TODO: one sentence about what {$this->name} does.",
            'authors' => [['name' => 'TODO: your name']],
            'license' => 'MIT',
            // Server Plugins shows Download and the latest release when homepage is the plugin's GitHub repository.
            'homepage' => "https://github.com/TODO/{$this->id}",
            'image' => 'assets/cover.png',
            'api' => self::apiRange(),
            'entry' => "{$this->pascal}\\{$this->pascal}Plugin",
            'autoload' => ['psr-4' => ["{$this->pascal}\\" => 'src/']],
            'hooks' => $hooks,
        ];
        if ($settings !== []) {
            $manifest['settings'] = $settings;
        }

        return $manifest + $extra;
    }

    /**
     * Builds the entry class: register() and one handler per part, joined from the snippets below.
     */
    private function entryClass(): string
    {
        $uses = [
            'Chim\\Managers\\PluginManager\\Api\\PluginInterface',
            'Chim\\Managers\\PluginManager\\Api\\PluginRegistrar',
        ];
        $registrations = [];
        $methods = [];
        $constants = '';

        if ($this->keepsNotes()) {
            $uses[] = 'Chim\\Managers\\PluginManager\\Api\\Hooks';
            $uses[] = 'Chim\\Managers\\PluginManager\\Api\\Payload\\SaveEvent';
            $registrations[] = '        $registrar->on(Hooks::SAVE_LOADED, fn (SaveEvent $save) => $this->forgetFuture($context, $save));';
            $methods[] = self::FORGET_METHOD;
        }
        if ($this->has('section')) {
            $uses[] = 'Chim\\Managers\\PluginManager\\Api\\Payload\\ContextSectionsPayload';
            $registrations[] = "        \$registrar->promptSection('{{SNAKE}}', fn (ContextSectionsPayload \$turn) => \$this->sectionLines(\$context, \$turn), after: 'world');";
            $methods[] = $this->keepsNotes() ? self::SECTION_METHOD : self::SECTION_METHOD_PLAIN;
        }
        if ($this->has('event')) {
            $uses[] = 'Chim\\Managers\\PluginManager\\Api\\Hooks';
            $uses[] = 'Chim\\Managers\\PluginManager\\Api\\Payload\\GameEventRecordedEvent';
            $registrations[] = '        $registrar->on(Hooks::GAME_EVENT_RECORDED, fn (GameEventRecordedEvent $event) => $this->recordNote($context, $event));';
            $methods[] = self::EVENT_METHOD;
            $constants = "    // The context event the game half sends; plugin.json declares it as \"noticed\".\n"
                . "    private const NOTICED_EVENT = 'plugin.{{ID}}.noticed';\n\n";
        }
        if ($this->has('action')) {
            $registrations[] = '        $registrar->action(new {{PASCAL}}Action($context));';
        }
        if ($this->has('action') && $this->has('papyrus')) {
            $uses[] = 'Chim\\Lib\\Logger';
            $uses[] = 'Chim\\Managers\\PluginManager\\Api\\Hooks';
            $uses[] = 'Chim\\Managers\\PluginManager\\Api\\Payload\\ActionCompletedPayload';
            $registrations[] = '        $registrar->filter(Hooks::PLUGIN_ACTION_COMPLETED, fn (ActionCompletedPayload $done) => $this->afterAction($context, $done));';
            $methods[] = self::ACTION_COMPLETED_METHOD;
        }
        if ($this->has('page')) {
            $uses[] = 'Chim\\Managers\\PluginManager\\Api\\PluginRoute';
            $uses[] = 'Chim\\Managers\\PluginManager\\Api\\Payload\\ApiResponse';
            $registrations[] = "        \$registrar->route('GET', 'notes', fn (PluginRoute \$route) => new ApiResponse(200, ['notes' => \$this->recentNotes(\$context, 20)]));";
            $methods[] = self::RECENT_METHOD;
        }
        if ($this->has('npc_tab')) {
            $uses[] = 'Chim\\Managers\\PluginManager\\Api\\PluginRoute';
            $uses[] = 'Chim\\Managers\\PluginManager\\Api\\Payload\\ApiResponse';
            $registrations[] = "        \$registrar->route('GET', 'npc/{characterId}', fn (PluginRoute \$route) => new ApiResponse(200, ['note' => (string) (\$context->npcData((int) \$route->parameters['characterId'])['note'] ?? '')]));";
            $registrations[] = "        \$registrar->route('PUT', 'npc/{characterId}', fn (PluginRoute \$route) => \$this->saveNpcNote(\$context, \$route));";
            $methods[] = self::NPC_NOTE_METHOD;
        }
        if ($this->has('worker')) {
            $registrations[] = '        $registrar->worker(new {{PASCAL}}Worker($context));';
        }
        if ($methods !== []) {
            $uses[] = 'Chim\\Managers\\PluginManager\\Api\\PluginContext';
        }
        $uses = array_values(array_unique($uses));
        sort($uses, SORT_STRING);
        $register = $registrations === []
            ? "        // TODO: attach your handlers here.\n"
            : "        \$context = \$registrar->context();\n\n" . implode("\n", $registrations) . "\n";

        $source = "<?php\n\n"
            . "/**\n"
            . " * {{NAME}}: the server half of the {{ID}} plugin, written by \"php bin/plugins.php new\".\n"
            . " *\n"
            . " * TODO: say what the plugin does. Every handler below works as it is; delete the ones you do not\n"
            . " * need together with their entries in plugin.json.\n"
            . " */\n"
            . "declare(strict_types=1);\n\n"
            . "namespace {{PASCAL}};\n\n"
            . implode('', array_map(static fn (string $class): string => "use {$class};\n", $uses)) . "\n"
            . "final class {{PASCAL}}Plugin implements PluginInterface {\n"
            . $constants
            . "    /**\n"
            . "     * Attaches every handler. register() runs once per PHP process and must not read the database.\n"
            . "     */\n"
            . "    public function register(PluginRegistrar \$registrar): void {\n"
            . $register
            . "    }\n"
            . implode('', $methods)
            . "}\n";

        return $this->fill($source);
    }

    /**
     * Builds the README of the skeleton, naming the parts it has.
     */
    private function readme(): string
    {
        $lines = [];
        if ($this->keepsNotes()) {
            $lines[] = '- Keeps notes in its own table, `notes` in its schema `plugin_{{SNAKE}}` (`migrations/0001_init.sql`), and removes the notes a loaded save made untrue.';
        }
        $describe = [
            'section' => '- Adds a `{{SNAKE}}` section to every NPC prompt with `promptSection()`: the `prompt_line` setting'
                . ($this->keepsNotes() ? ' and the newest notes.' : '.'),
            'action' => '- Offers NPCs the `{{ACTION}}` action' . ($this->has('papyrus') ? ', which runs in the game (`{{PASCAL}}Chim.OnChimAction`).' : '.'),
            'page' => '- Shows its page from `web/index.php` inside chim\'s page shell (Server Plugins → Open) and answers `GET /api/v1/plugin/{{ID}}/notes`.',
            'npc_tab' => '- Adds a `{{NAME}}` tab to chim\'s NPC editor (`web/npc.php`), which loads and saves a note per NPC through `GET` and `PUT /api/v1/plugin/{{ID}}/npc/<character id>`.',
            'event' => '- Records the `plugin.{{ID}}.noticed` context event as a note.',
            'worker' => '- Runs the `{{ID}}-tidy` worker every hour to delete notes older than `keep_days`.',
            'papyrus' => '- Game half: `Scripts/Source/{{PASCAL}}Chim.psc` sends `plugin.{{ID}}.noticed`.',
        ];
        foreach ($this->parts as $part) {
            $lines[] = $describe[$part];
        }

        return $this->fill("# {{NAME}}\n\nTODO: what {{NAME}} does for players.\n\n" . implode("\n", $lines) . "\n\n"
            . 'Needs CHIM with chim plugin API ' . substr(self::apiRange(), 1) . " or newer.\n\n"
            . "Build: `.\\build.ps1 -ModFolder <MO2 mods folder>\\{{NAME}} [-Compile -CompilerPath <" . GameProfile::current()->name()
            . ">\\Papyrus Compiler\\PapyrusCompiler.exe] [-Zip {{ID}}.zip]`.\n"
            . "Before you publish, set `homepage` in `plugin.json` to your GitHub repository and replace `assets/cover.png`.\n");
    }

    /**
     * Returns the skeleton's "api" range: the running API's major.minor, such as ^1.0.0.
     */
    public static function apiRange(): string
    {
        [$major, $minor] = explode('.', PluginApi::VERSION);

        return "^{$major}.{$minor}.0";
    }

    /**
     * Tells whether the skeleton keeps notes in its own table: the event, page and worker parts read or write them.
     */
    private function keepsNotes(): bool
    {
        return $this->has('event') || $this->has('page') || $this->has('worker');
    }

    /**
     * Tells whether the skeleton has a part.
     */
    private function has(string $part): bool
    {
        return in_array($part, $this->parts, true);
    }

    /**
     * Returns the wire name of the skeleton's action, such as MyModAction.
     */
    private function actionName(): string
    {
        return "{$this->pascal}Action";
    }

    /**
     * Replaces the {{…}} names in a template with this plugin's id, names and action.
     */
    private function fill(string $template): string
    {
        return strtr($template, [
            '{{ID}}' => $this->id,
            '{{NAME}}' => $this->name,
            '{{PASCAL}}' => $this->pascal,
            '{{SNAKE}}' => $this->snake,
            '{{ACTION}}' => $this->actionName(),
            '{{PLUGIN_PATH}}' => $this->pluginPath(),
        ]);
    }

    private const FORGET_METHOD = <<<'PHP'

    /**
     * Deletes the notes a loaded save made untrue: those written after the loaded moment of that playthrough.
     */
    private function forgetFuture(PluginContext $context, SaveEvent $save): void {
        $database = $context->database();
        $database->execute(
            'DELETE FROM ' . $database->table('notes') . ' WHERE playthrough_id = ? AND gamets > ?',
            [$save->playthroughId, $save->gamets],
        );
    }

PHP;

    private const SECTION_METHOD = <<<'PHP'

    /**
     * Returns the {{SNAKE}} prompt section's lines for one turn: the setting's line and the newest notes.
     *
     * @return list<string>
     */
    private function sectionLines(PluginContext $context, ContextSectionsPayload $turn): array {
        $lines = [(string) $context->setting('prompt_line')];
        $database = $context->database();
        $notes = $database->fetchAll(
            'SELECT note FROM ' . $database->table('notes') . ' WHERE playthrough_id = ? AND gamets <= ? ORDER BY gamets DESC LIMIT 3',
            [$turn->playthroughId, $turn->gamets],
        );
        foreach ($notes as $row) {
            $lines[] = 'Noticed: ' . $row['note'];
        }

        return $lines;
    }

PHP;

    private const SECTION_METHOD_PLAIN = <<<'PHP'

    /**
     * Returns the {{SNAKE}} prompt section's lines for one turn: the setting's line, or none when it is empty.
     *
     * @return list<string>
     */
    private function sectionLines(PluginContext $context, ContextSectionsPayload $turn): array {
        $line = trim((string) $context->setting('prompt_line'));

        return $line === '' ? [] : [$line];
    }

PHP;

    private const ACTION_CLASS = <<<'PHP'
<?php

/**
 * The {{ACTION}} action of {{NAME}}: an NPC may choose it in dialogue.
 *
 * TODO: describe what the action does. The server counts the uses in the plugin's global store and hands the
 * count to the game half, if the manifest names a game script.
 */
declare(strict_types=1);

namespace {{PASCAL}};

use Chim\Managers\PluginManager\Api\ActionCall;
use Chim\Managers\PluginManager\Api\ActionContract;
use Chim\Managers\PluginManager\Api\ActionOutcome;
use Chim\Managers\PluginManager\Api\ActionProvider;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;

final class {{ACTION}} implements ActionProvider {
    /**
     * Keeps the plugin's services for when the action runs.
     */
    public function __construct(private readonly PluginContext $context) {
    }

    /**
     * Returns the wire name the model writes; it must match the manifest "actions" key.
     */
    public function name(): string {
        return '{{ACTION}}';
    }

    /**
     * Declares a server action without arguments.
     */
    public function declaration(): ActionContract {
        return ActionContract::server('{{ACTION}}');
    }

    /**
     * Returns the line the prompt's action list shows; core applies the manifest's cooldown and audience first.
     */
    public function description(ContextSectionsPayload $context): ?string {
        return 'TODO: when the NPC should choose {{ACTION}}.';
    }

    /**
     * Counts the use and accepts the action; the data reaches OnChimAction as argsJson.
     */
    public function execute(ActionCall $call): ActionOutcome {
        $uses = (int) $this->context->globalStore()->get('uses', 0) + 1;
        $this->context->globalStore()->set('uses', $uses);

        return ActionOutcome::accepted(null, ['uses' => $uses]);
    }
}

PHP;

    private const EVENT_METHOD = <<<'PHP'

    /**
     * Stores a "noticed" event as a note. Runs later in the plugin-events worker, at least once per event.
     */
    private function recordNote(PluginContext $context, GameEventRecordedEvent $event): void {
        if ($event->eventType !== self::NOTICED_EVENT) {
            return;
        }
        // The event id makes a second delivery of the same event harmless.
        $database = $context->database();
        $database->execute(
            'INSERT INTO ' . $database->table('notes') . ' (event_id, playthrough_id, gamets, note) VALUES (?, ?, ?, ?)'
                . ' ON CONFLICT (event_id) DO NOTHING',
            [$event->eventId, $event->playthroughId, $event->gamets, (string) ($event->payload['text'] ?? '')],
        );
    }

PHP;

    private const ACTION_COMPLETED_METHOD = <<<'PHP'

    /**
     * Hears how the game ran {{ACTION}} and lets the NPC say one line about it when it worked.
     */
    private function afterAction(PluginContext $context, ActionCompletedPayload $done): ActionCompletedPayload {
        if ($done->action !== '{{ACTION}}') {
            return $done;
        }
        if ($done->status !== 'succeeded') {
            $context->log(Logger::INFO, "{{ACTION}} ended as {$done->status}: {$done->detail}");

            return $done;
        }

        return $done->followUp('Say, in one short sentence, that you did it.');
    }

PHP;

    private const RECENT_METHOD = <<<'PHP'

    /**
     * Returns the newest notes of every playthrough, for the notes route.
     *
     * @return list<array<string, mixed>>
     */
    private function recentNotes(PluginContext $context, int $limit): array {
        $database = $context->database();

        return $database->fetchAll(
            'SELECT playthrough_id, gamets, note FROM ' . $database->table('notes') . ' ORDER BY id DESC LIMIT ' . max(1, min($limit, 200)),
        );
    }

PHP;

    private const NPC_NOTE_METHOD = <<<'PHP'

    /**
     * Saves the NPC tab's note into this plugin's data on the NPC, keeping the plugin's other keys there.
     */
    private function saveNpcNote(PluginContext $context, PluginRoute $route): ApiResponse {
        $note = $route->json()['note'] ?? null;
        if (!is_string($note) || mb_strlen($note) > 500) {
            return new ApiResponse(400, ['error' => 'Send {"note": "..."} with at most 500 characters.']);
        }
        $characterId = (int) $route->parameters['characterId'];
        $data = $context->npcData($characterId);
        $data['note'] = trim($note);
        if (!$context->setNpcData($characterId, $data)) {
            return new ApiResponse(409, ['error' => 'The NPC is missing, or a save was loaded meanwhile. Reload the tab and try again.']);
        }

        return new ApiResponse(200, ['note' => $data['note']]);
    }

PHP;

    private const WORKER_CLASS = <<<'PHP'
<?php

/**
 * The {{ID}}-tidy worker of {{NAME}}: deletes notes older than the keep_days setting.
 *
 * plugin.json runs it every hour (workers.{{ID}}-tidy.interval_seconds), whatever pendingUnits() says.
 */
declare(strict_types=1);

namespace {{PASCAL}};

use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;

final class {{PASCAL}}Worker implements WorkerInterface {
    /**
     * Keeps the plugin's services for each run.
     */
    public function __construct(private readonly PluginContext $context) {
    }

    /**
     * Returns the name in the manifest "workers" object.
     */
    public function name(): string {
        return '{{ID}}-tidy';
    }

    /**
     * Describes the worker for the worker list.
     */
    public function description(): string {
        return 'Deletes {{NAME}} notes older than keep_days.';
    }

    /**
     * Reports no waiting work: the interval alone starts this worker.
     */
    public function pendingUnits(): int {
        return 0;
    }

    /**
     * Deletes the old notes in one statement and reports how many went.
     */
    public function run(WorkerLimits $limits): WorkerReport {
        $days = max(1, (int) $this->context->setting('keep_days'));
        $database = $this->context->database();
        $report = new WorkerReport($this->name());
        $report->unitsDone = $database->execute(
            'DELETE FROM ' . $database->table('notes') . " WHERE created_at < now() - make_interval(days => ?)",
            [$days],
        );

        return $report->finish(0);
    }
}

PHP;

    private const MIGRATION = <<<'SQL'
-- {{NAME}} notes: one row per thing noticed in a playthrough. event_id is set when a context event wrote it.
-- Migrations run in the plugin's own schema, plugin_{{SNAKE}}, so plain names land there.
CREATE TABLE notes (
    id BIGSERIAL PRIMARY KEY,
    event_id BIGINT UNIQUE,
    playthrough_id TEXT NOT NULL,
    gamets BIGINT NOT NULL,
    note TEXT NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX notes_recent ON notes (playthrough_id, gamets DESC);

SQL;

    private const MIGRATION_DOWN = <<<'SQL'
DROP TABLE IF EXISTS notes;

SQL;

    private const WEB_INDEX = <<<'PHP'
<?php

/**
 * {{NAME}}'s page at /ui/plugin/{{ID}}/web/, written by "php bin/plugins.php new".
 *
 * chim runs this file with $web (PluginWebRequest) and $context (the plugin's context, as its routes get),
 * and puts what it prints inside its page shell, under the page head, because the manifest "page" has the frame
 * "shell". It keeps a message in globalStore() from a form POST, lists the newest notes and answers ?format=json with
 * JSON. The plugin's settings are not drawn here: Server Plugins and the in-game Plugins window draw them from
 * plugin.json. TODO: replace it with your page.
 */
declare(strict_types=1);

use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginWebRequest;

/** @var PluginWebRequest $web */
/** @var PluginContext $context */

// A form POST saves the message, then sends the browser back here so a reload does not post it again.
if ($web->method() === 'POST') {
    $message = trim((string) ($_POST['message'] ?? ''));
    $context->globalStore()->set('message', mb_substr($message, 0, 200));
    header('Location: ' . $web->baseUrl, true, 303);
    return;
}

$message = (string) $context->globalStore()->get('message', '');
if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['message' => $message, 'version' => $web->version]);
    return;
}
$database = $context->database();
$notes = $database->fetchAll('SELECT playthrough_id, gamets, note FROM ' . $database->table('notes') . ' ORDER BY id DESC LIMIT 20');
$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= $h($web->baseUrl) ?>style.css">
<section class="{{ID}}-page">
    <p class="version">Installed version <?= $h($web->version) ?></p>
    <form method="post" class="message-form">
        <label for="message">Message</label>
        <input id="message" name="message" maxlength="200" value="<?= $h($message) ?>">
        <button type="submit">Save</button>
    </form>
    <p>Saved message: <strong data-message><?= $h($message === '' ? '(none)' : $message) ?></strong></p>
    <table>
        <thead><tr><th scope="col">Playthrough</th><th scope="col">Game time</th><th scope="col">Note</th></tr></thead>
        <tbody>
        <?php foreach ($notes as $row): ?>
            <tr><td><?= $h((string) $row['playthrough_id']) ?></td><td><?= $h((string) $row['gamets']) ?></td><td><?= $h((string) $row['note']) ?></td></tr>
        <?php endforeach; ?>
        <?php if ($notes === []): ?>
            <tr><td colspan="3">No notes yet.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</section>

PHP;

    private const WEB_NPC_TAB = <<<'PHP'
<?php

/**
 * {{NAME}}'s tab in chim's NPC editor, at /ui/plugin/{{ID}}/web/npc.php?character_id=<id>, written by
 * "php bin/plugins.php new".
 *
 * chim shows it inside its page shell for the open NPC. The editor's own Save does not save it: the script below loads
 * and saves the note through the plugin's routes (GET and PUT npc/<character id>). It calls them under $web->apiBase,
 * a path on the address the browser already uses, so the tab works from any machine that reaches chim. TODO: replace
 * the note with your own per-NPC data.
 */
declare(strict_types=1);

use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginWebRequest;

/** @var PluginWebRequest $web */
/** @var PluginContext $context */

$characterId = (int) ($_GET['character_id'] ?? 0);
$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
if ($characterId < 1) {
    echo '<p class="muted">Open an NPC in the NPC editor to use this tab.</p>';
    return;
}
?>
<section class="{{ID}}-npc" data-api-base="<?= $h($web->apiBase) ?>" data-character-id="<?= $characterId ?>">
    <label for="{{ID}}-note">Note</label>
    <textarea id="{{ID}}-note" maxlength="500" rows="3"></textarea>
    <button type="button" data-save>Save</button>
    <span data-status role="status"></span>
</section>
<script>
(() => {
    const root = document.querySelector('.{{ID}}-npc');
    const url = root.dataset.apiBase + 'npc/' + root.dataset.characterId;
    const note = root.querySelector('textarea');
    const status = root.querySelector('[data-status]');
    fetch(url, {headers: {Accept: 'application/json'}})
        .then((response) => response.json())
        .then((data) => { note.value = data.note || ''; })
        .catch(() => { status.textContent = 'Could not load the note.'; });
    root.querySelector('[data-save]').addEventListener('click', async () => {
        const response = await fetch(url, {
            method: 'PUT',
            headers: {'Content-Type': 'application/json', Accept: 'application/json'},
            body: JSON.stringify({note: note.value}),
        });
        const answer = await response.json().catch(() => ({}));
        status.textContent = response.ok ? 'Saved.' : 'Not saved: ' + (answer.error || response.status);
    });
})();
</script>

PHP;

    private const WEB_STYLE = <<<'CSS'
/* {{NAME}}'s page styles. The page sits inside chim's page shell, so it styles only its own section. */
.{{ID}}-page .version { color: var(--chim-text-muted, #a7adb8); }
.{{ID}}-page .message-form { display: flex; gap: 8px; align-items: center; }
.{{ID}}-page input { flex: 1; min-width: 0; }
.{{ID}}-page table { width: 100%; border-collapse: collapse; }
.{{ID}}-page th, .{{ID}}-page td { padding: 4px 8px; text-align: left; }

CSS;

    private const PAPYRUS_SCRIPT = <<<'PSC'
Scriptname {{PASCAL}}Chim extends Quest
{Game half of {{NAME}}, written by "php bin/plugins.php new". Attach it to a start-game-enabled
quest in your ESP. It tells CHIM what the player noticed and runs the {{ACTION}} action.}

; Called by chim.dll after every game load and new game while the plugin is enabled (plugin.json "load_script").
; Mod event registrations do not survive a load, so this is the one place that registers them. Give the quest
; the editor ID {{PASCAL}}Quest, or change the name here.
Function OnChimGameLoaded() Global
    {{PASCAL}}Chim handler = Quest.GetQuest("{{PASCAL}}Quest") as {{PASCAL}}Chim
    If handler
        handler.RegisterForModEvent("CHIM_PluginsReady", "OnChimPluginsReady")
    EndIf
EndFunction

; After each later sync, logs when the server half stopped running, so a broken install is easy to spot.
Event OnChimPluginsReady(String eventName, String strArg, Float numArg, Form sender)
    If !CHIM_API.IsPluginEnabled("{{ID}}", "0.1.0")
        Debug.Trace("[{{PASCAL}}] server plugin not enabled, status " + CHIM_API.GetPluginStatus("{{ID}}"))
    EndIf
EndEvent

; Records that akWitness noticed something; NPCs nearby see it in their prompts. what must not hold quotes.
Function Notice(Actor akWitness, String what)
    Actor[] actors = new Actor[1]
    actors[0] = akWitness
    String[] roles = new String[1]
    roles[0] = "witness"
    CHIM_API.SendContextEvent("plugin.{{ID}}.noticed", actors, roles, "{\"text\":\"" + akWitness.GetDisplayName() + " noticed " + what + ".\",\"what\":\"" + what + "\"}")
EndFunction

; Called by chim.dll for the plugin's actions whose manifest names this script (actions.*.game.script).
Function OnChimAction(String requestId, String asAction, Actor akActor, ObjectReference akTarget, Float value, String argsJson) Global
    If asAction != "{{ACTION}}"
        CHIM_API.CompleteRequest(requestId, "skipped", "unknown action")
        Return
    EndIf
    ; TODO: do the action in the game. argsJson holds the server's data, for example {"uses":3}.
    Debug.Notification(akActor.GetDisplayName() + " did {{ACTION}}.")
    CHIM_API.CompleteRequest(requestId, "succeeded", "")
EndFunction

PSC;

    // assets/cover.png: a plain 320x160 placeholder for the Server Plugins card, until the author adds a picture.
    private const COVER_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAUAAAACgCAIAAADywSLLAAABeElEQVR42u3TQQkAMAwAsXop7FcJMzYNEz0T+7QEouDgIlcBTYUEYGDAwICBwcCAgQEDAwYGAwMGBgwMBgYMDBgYMDAYGDAwYGDAwGBgwMCAgcHAgIEBAwMGBgMDBgYMDBgYDAwYGDAwGBgwMGBgwMBgYMDAgIHBwCqAgQEDAwYGAwMGBgwMGBgMDBgYMDAYGDAwYGDAwGBgwMCAgQEDw4iB9z1AUwYGAwMGBgwMBgYMDBgYMDAYGDAwYGAwMGBgwMCAgcHAgIEBAwMGBgMDBgYMDAYGDAwYGDAwGBgwMGBgwMBgYMDAgIHBwICBAQMDBgYDAwYG/gycq4CmDAwGBgwMGBgMDBgYMDBgYDAwYGDAwGBgwMCAgQEDg4EBAwMGBgwMBgYMDBgYDAwYGDAwYGAwMGBgwMCAgcHAgIEBA4OBAQMDBgYMDAYGDAwYGAysAhgYMDBgYDAwYGDAwICBwcCAgQEDg4EBAwMGBgwMBgYMDBgYMDCM8ADxX0G9pg8AVwAAAABJRU5ErkJggg==';

    private const BUILD_SCRIPT = <<<'PS1'
# Builds the {{NAME}} mod: checks the server half with chim's "pack" in WSL, then copies the mod into an MO2 mod folder.
# Usage: .\build.ps1 -ModFolder "<MO2 folder>\mods\{{NAME}}" [-Distro DwemerAI4Skyrim3] [-Chim /opt/chim]
#          [-Compile -CompilerPath "<Skyrim>\Papyrus Compiler\PapyrusCompiler.exe" -ImportDirs "<CHIM_API.psc folder>;<Skyrim>\Data\Source\Scripts"]
#          [-Zip "{{ID}}.zip"]
# -Compile compiles Scripts\Source\*.psc into Scripts\ with the Creation Kit's PapyrusCompiler. -ImportDirs lists the
# folders that hold CHIM_API.psc, the Skyrim and SKSE script sources and TESV_Papyrus_Flags.flg. Without -Compile, the
# .pex files already in Scripts\ are copied. -Zip writes a release zip of the built mod folder (Data-relative layout for
# MO2 and Vortex).
param(
    [Parameter(Mandatory = $true)][string]$ModFolder,
    [string]$Distro = 'DwemerAI4Skyrim3',
    [string]$Chim = '/opt/chim',
    [switch]$Compile,
    [string]$CompilerPath = '',
    [string]$ImportDirs = '',
    [string]$Zip = ''
)
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$server = Join-Path $root '{{PLUGIN_PATH}}'

# pack reads the folder the way the game will, checks every PHP file with php -l and prints its folder hash; a problem stops the build.
$wslPath = (& wsl.exe -d $Distro -- wslpath -a ($server -replace '\\', '/')).Trim()
& wsl.exe -d $Distro -- php "$Chim/bin/plugins.php" pack $wslPath
if ($LASTEXITCODE -ne 0) { throw "pack refused {{PLUGIN_PATH}}" }

if ($Compile) {
    if ($CompilerPath -eq '' -or -not (Test-Path -LiteralPath $CompilerPath)) { throw '-Compile needs -CompilerPath, the path of PapyrusCompiler.exe' }
    $outDir = Join-Path $root 'Scripts'
    $imports = (@((Join-Path $root 'Scripts\Source')) + ($ImportDirs -split ';' | Where-Object { $_ -ne '' })) -join ';'
    foreach ($psc in Get-ChildItem -Path (Join-Path $root 'Scripts\Source') -Filter *.psc -File -ErrorAction SilentlyContinue) {
        & $CompilerPath $psc.FullName '-f=TESV_Papyrus_Flags.flg' "-i=$imports" "-o=$outDir"
        if ($LASTEXITCODE -ne 0) { throw "PapyrusCompiler failed on $($psc.Name)" }
    }
}

$target = Join-Path $ModFolder '{{PLUGIN_PATH}}'
if (Test-Path $target) { Remove-Item -LiteralPath $target -Recurse -Force }
New-Item -ItemType Directory -Force -Path $target | Out-Null
Copy-Item -Path (Join-Path $server '*') -Destination $target -Recurse -Force
foreach ($pex in Get-ChildItem -Path (Join-Path $root 'Scripts') -Filter *.pex -File -ErrorAction SilentlyContinue) {
    New-Item -ItemType Directory -Force -Path (Join-Path $ModFolder 'Scripts') | Out-Null
    Copy-Item -LiteralPath $pex.FullName -Destination (Join-Path $ModFolder 'Scripts') -Force
}
Get-ChildItem -Path $root -Filter *.esp -File | Copy-Item -Destination $ModFolder -Force
"Copied to $ModFolder"

if ($Zip -ne '') {
    # MO2's own meta.ini is not part of the mod.
    Compress-Archive -Path (Get-ChildItem -LiteralPath $ModFolder | Where-Object Name -ne 'meta.ini').FullName -DestinationPath $Zip -Force
    "Zipped to $Zip"
}

PS1;
}
